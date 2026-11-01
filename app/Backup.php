<?php
declare(strict_types=1);
namespace Talos;
/** Private, checksummed backup. Includes files and rows, excludes secrets/config. */
function backupCreate(): string
{
    $dir = storage("backups");
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    $name = "talos-" . gmdate("Ymd-His") . "-" . substr(uid(), 0, 8) . ".zip";
    $path = $dir . "/" . $name;
    $zip = new \ZipArchive();
    if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
        throw new \RuntimeException("Backup archive unavailable.");
    }
    $d = db();
    $d->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
    $d->beginTransaction();
    $dump = [];
    $streams = [];
    $historyTemp = null;
    try {
        foreach (q("SHOW TABLES")->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            if (!preg_match('/^[a-z_]+$/D', $t)) {
                throw new \RuntimeException("Unexpected table");
            }
            if ($t === "source_records") {
                $historyTemp = tempnam($dir, "history-backup-");
                chmod($historyTemp, 0600);
                $fh = fopen($historyTemp, "wb");
                $count = 0;
                $d->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                $query = $d->query("SELECT * FROM source_records");
                try {
                    while ($row = $query->fetch(\PDO::FETCH_ASSOC)) {
                        $line =
                            json_encode(
                                $row,
                                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                            ) . "\n";
                        if (fwrite($fh, $line) !== strlen($line)) {
                            throw new \RuntimeException(
                                "Backup history write failed",
                            );
                        }
                        $count++;
                    }
                } finally {
                    $query->closeCursor();
                    $d->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                    fclose($fh);
                }
                $dump[$t] = [];
                $streams[$t] = [
                    "file" => "database/source_records.ndjson",
                    "rows" => $count,
                ];
            } else {
                $dump[$t] = rows("SELECT * FROM `" . $t . "`");
            }
        }
        $d->commit();
    } catch (\Throwable $e) {
        $d->rollBack();
        throw $e;
    }
    $payload = json_encode(
        [
            "format" => "talos.backup.v1",
            "version" => VERSION,
            "installation_id" => config()["installation_id"],
            "created_at" => now(),
            "tables" => $dump,
            "stream_tables" => $streams,
        ],
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
    );
    unset($dump);
    $zip->addFromString("database.json", $payload);
    $manifest = ["database.json" => hash("sha256", $payload)];
    if ($historyTemp) {
        $zip->addFile($historyTemp, "database/source_records.ndjson");
        $manifest["database/source_records.ndjson"] = hash_file(
            "sha256",
            $historyTemp,
        );
    }
    $root = storage("offices");
    if (is_dir($root)) {
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $root,
                    \FilesystemIterator::SKIP_DOTS,
                ),
            )
            as $f
        ) {
            if (!$f->isFile() || $f->isLink()) {
                continue;
            }
            $rel = "offices/" . substr($f->getPathname(), strlen($root) + 1);
            if (
                !preg_match(
                    '#^offices/[a-f0-9]{32}/documents/[a-f0-9]{32}\.(pdf|jpg|png)$#D',
                    $rel,
                )
            ) {
                continue;
            }
            $zip->addFile($f->getPathname(), $rel);
            $manifest[$rel] = hash_file("sha256", $f->getPathname());
        }
    }
    $zip->addFromString(
        "checksums.json",
        json_encode($manifest, JSON_THROW_ON_ERROR),
    );
    $password = config()["backup_key"];
    $zip->setPassword($password);
    foreach ([...array_keys($manifest), "checksums.json"] as $entry) {
        if (
            !$zip->setEncryptionName($entry, \ZipArchive::EM_AES_256, $password)
        ) {
            throw new \RuntimeException(
                "Η κρυπτογράφηση backup δεν υποστηρίζεται.",
            );
        }
    }
    $zip->close();
    if ($historyTemp) {
        unlink($historyTemp);
    }
    unset($payload);
    chmod($path, 0600);
    // Verify before advertising a successful backup. A separate host copy is required.
    backupRead($path);
    return $path;
}
function backupRead(string $path): array
{
    $zip = new \ZipArchive();
    if ($zip->open($path) !== true) {
        throw new \DomainException("Μη έγκυρο backup.");
    }
    $zip->setPassword(config()["backup_key"]);
    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $total += $stat["size"];
        if ($total > 500 * 1024 * 1024) {
            $zip->close();
            throw new \DomainException("Το backup υπερβαίνει το όριο 500 MB.");
        }
    }
    $manifest = json_decode(
        $zip->getFromName("checksums.json") ?: "",
        true,
        32,
        JSON_THROW_ON_ERROR,
    );
    foreach ($manifest as $name => $hash) {
        if (
            $name !== "database.json" &&
            $name !== "database/source_records.ndjson" &&
            !preg_match(
                '#^offices/[a-f0-9]{32}/documents/[a-f0-9]{32}\.(pdf|jpg|png)$#D',
                $name,
            )
        ) {
            throw new \DomainException("Μη έγκυρη διαδρομή backup.");
        }
        $stream = $zip->getStream($name);
        $context = hash_init("sha256");
        if ($stream === false) {
            throw new \DomainException("Λείπει αρχείο backup.");
        }
        hash_update_stream($context, $stream);
        fclose($stream);
        if (!hash_equals($hash, hash_final($context))) {
            throw new \DomainException("Αποτυχία ελέγχου αποτυπώματος backup.");
        }
    }
    if (!isset($manifest["database.json"])) {
        throw new \DomainException("Λείπει η βάση.");
    }
    $dump = json_decode(
        $zip->getFromName("database.json"),
        true,
        64,
        JSON_THROW_ON_ERROR,
    );
    if (($dump["format"] ?? "") !== "talos.backup.v1") {
        throw new \DomainException("Μη αναγνωρισμένο backup.");
    }
    foreach ($dump["stream_tables"] ?? [] as $table => $meta) {
        if (
            $table !== "source_records" ||
            ($meta["file"] ?? "") !== "database/source_records.ndjson" ||
            !isset($manifest[$meta["file"]]) ||
            !is_int($meta["rows"] ?? null) ||
            $meta["rows"] < 0 ||
            !array_key_exists($table, $dump["tables"]) ||
            $dump["tables"][$table] !== []
        ) {
            throw new \DomainException("Μη έγκυρο streamed ιστορικό backup.");
        }
    }
    $zip->close();
    return ["dump" => $dump, "manifest" => $manifest];
}
function restoreStaging(string $path, string $confirm): void
{
    if (
        config()["environment"] === "production" ||
        !hash_equals(config()["installation_id"], $confirm)
    ) {
        throw new \DomainException(
            "Η αυτόματη επαναφορά επιτρέπεται μόνο σε development/staging με ID εγκατάστασης.",
        );
    }
    if (!is_file(storage("maintenance.lock"))) {
        throw new \DomainException(
            "Ενεργοποιήστε συντήρηση πριν από επαναφορά.",
        );
    }
    $b = backupRead($path);
    $dump = $b["dump"];
    if (!hash_equals(config()["installation_id"], $dump["installation_id"])) {
        throw new \DomainException(
            "Η επαναφορά baseline αφορά την ίδια εγκατάσταση staging.",
        );
    }
    $actual = q("SHOW TABLES")->fetchAll(\PDO::FETCH_COLUMN);
    $tables = $dump["tables"];
    if (
        array_diff($actual, array_keys($tables)) ||
        array_diff(array_keys($tables), $actual)
    ) {
        throw new \DomainException(
            "Διαφορετική δομή βάσης. Χρησιμοποιήστε την ίδια έκδοση.",
        );
    }
    $current = array_column(
        rows("SELECT version,checksum FROM schema_migrations ORDER BY version"),
        "checksum",
        "version",
    );
    $restored = array_column(
        $tables["schema_migrations"] ?? [],
        "checksum",
        "version",
    );
    ksort($current);
    ksort($restored);
    if ($current !== $restored) {
        throw new \DomainException(
            "Το baseline έχει διαφορετικά migrations. Επαναφέρετε πρώτα τη συμβατή έκδοση κώδικα.",
        );
    }
    foreach ($tables as $table => $rs) {
        $columns = array_column(
            rows("SHOW COLUMNS FROM `" . $table . "`"),
            "Field",
        );
        foreach ($rs as $r) {
            if (array_diff(array_keys($r), $columns)) {
                throw new \DomainException("Μη έγκυρες στήλες backup.");
            }
        }
    }
    $zip = new \ZipArchive();
    $zip->open($path);
    $zip->setPassword(config()["backup_key"]);
    foreach ($b["manifest"] as $name => $hash) {
        if (
            $name === "database.json" ||
            $name === "database/source_records.ndjson"
        ) {
            continue;
        }
        $dest = storage($name);
        if (!is_dir(dirname($dest))) {
            mkdir(dirname($dest), 0700, true);
        }
        $content = $zip->getFromName($name);
        $tmp = $dest . ".restore";
        file_put_contents($tmp, $content, LOCK_EX);
        chmod($tmp, 0600);
        rename($tmp, $dest);
    }
    db()->exec("SET FOREIGN_KEY_CHECKS=0");
    try {
        transaction(function () use ($tables, $dump, $zip) {
            foreach (array_keys($tables) as $t) {
                q("DELETE FROM `" . $t . "`");
            }
            foreach ($tables as $t => $rs) {
                foreach ($rs as $r) {
                    insert($t, $r);
                }
            }
            foreach ($dump["stream_tables"] ?? [] as $table => $meta) {
                $columns = array_column(
                    rows("SHOW COLUMNS FROM source_records"),
                    "Field",
                );
                $stream = $zip->getStream($meta["file"]);
                $count = 0;
                if ($stream === false) {
                    throw new \DomainException(
                        "Δεν διαβάστηκε το ιστορικό backup.",
                    );
                }
                try {
                    while (($line = fgets($stream, 524290)) !== false) {
                        if (!str_ends_with($line, "\n")) {
                            throw new \DomainException(
                                "Ατελής εγγραφή ιστορικού backup.",
                            );
                        }
                        $row = json_decode(
                            $line,
                            true,
                            32,
                            JSON_THROW_ON_ERROR,
                        );
                        if (
                            !is_array($row) ||
                            array_diff(array_keys($row), $columns)
                        ) {
                            throw new \DomainException(
                                "Μη έγκυρες στήλες ιστορικού backup.",
                            );
                        }
                        insert("source_records", $row);
                        $count++;
                    }
                } finally {
                    fclose($stream);
                }
                if ($count !== $meta["rows"]) {
                    throw new \DomainException(
                        "Η μέτρηση ιστορικού backup δεν συμφωνεί.",
                    );
                }
            }
            q("UPDATE users SET session_version=session_version+1");
        });
    } finally {
        db()->exec("SET FOREIGN_KEY_CHECKS=1");
        $zip->close();
    }
}
