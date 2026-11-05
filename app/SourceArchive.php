<?php
declare(strict_types=1);
namespace Talos;
const SOURCE_MAX_BYTES = 512 * 1024 * 1024;
const SOURCE_EXPANDED_MAX = 2 * 1024 * 1024 * 1024;
function validateBackupSelector(string $value): string
{
    $value = trim($value);
    if ($value === '' || strlen($value) > 180 || !preg_match('/\.bak$/iD', $value)
        || strpbrk($value, "/\\:[]") !== false || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        throw new \DomainException('Δώστε όνομα ή φίλτρο .bak χωρίς διαδρομή, π.χ. *.01_01048_PAPANAGNOS.bak.');
    }
    return $value;
}
function backupNameMatches(string $name, string $selector): bool
{
    $selector = validateBackupSelector($selector);
    $pattern = str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($selector, '/'));
    return preg_match('/^' . $pattern . '$/iuD', $name) === 1;
}
function sourceCp1253(string $bytes): string
{
    static $points = [
        8364,
        65533,
        8218,
        402,
        8222,
        8230,
        8224,
        8225,
        65533,
        8240,
        65533,
        8249,
        65533,
        65533,
        65533,
        65533,
        65533,
        8216,
        8217,
        8220,
        8221,
        8226,
        8211,
        8212,
        65533,
        8482,
        65533,
        8250,
        65533,
        65533,
        65533,
        65533,
        160,
        901,
        902,
        163,
        164,
        165,
        166,
        167,
        168,
        169,
        65533,
        171,
        172,
        173,
        174,
        8213,
        176,
        177,
        178,
        179,
        900,
        181,
        182,
        183,
        904,
        905,
        906,
        187,
        908,
        189,
        910,
        911,
        912,
        913,
        914,
        915,
        916,
        917,
        918,
        919,
        920,
        921,
        922,
        923,
        924,
        925,
        926,
        927,
        928,
        929,
        65533,
        931,
        932,
        933,
        934,
        935,
        936,
        937,
        938,
        939,
        940,
        941,
        942,
        943,
        944,
        945,
        946,
        947,
        948,
        949,
        950,
        951,
        952,
        953,
        954,
        955,
        956,
        957,
        958,
        959,
        960,
        961,
        962,
        963,
        964,
        965,
        966,
        967,
        968,
        969,
        970,
        971,
        972,
        973,
        974,
        65533,
    ];
    $out = "";
    for ($i = 0; $i < strlen($bytes); $i++) {
        $n = ord($bytes[$i]);
        $out .= $n < 128 ? $bytes[$i] : mb_chr($points[$n - 128], "UTF-8");
    }
    return $out;
}
function sourceRead($f, int $length): string
{
    $s = "";
    while (strlen($s) < $length && !feof($f)) {
        $b = fread($f, $length - strlen($s));
        if ($b === false || $b === "") {
            break;
        }
        $s .= $b;
    }
    if (strlen($s) !== $length) {
        throw new \DomainException(
            "Το αρχείο είναι ελλιπές ή η δομή του δεν υποστηρίζεται.",
        );
    }
    return $s;
}
function sourceUInt($f): int
{
    return (int) unpack("V", sourceRead($f, 4))[1];
}
/** Read-only BlueByte Backup/EC2 inventory; never restores or executes SQL. */
function inspectBlueByte(string $path, ?callable $progress = null): array
{
    $f = fopen($path, "rb");
    if (!$f) {
        throw new \DomainException("Μη αναγνώσιμο backup.");
    }
    try {
        if (sourceUInt($f) !== 15 || sourceRead($f, 15) !== "BlueByte Backup") {
            throw new \DomainException(
                "Δεν αναγνωρίστηκε υπογραφή BlueByte Backup.",
            );
        }
        $header = unpack("Vlo/Vhi", sourceRead($f, 8));
        $millis = $header["lo"] + $header["hi"] * 4294967296;
        $stamp =
            $millis >= 946684800000 && $millis <= time() * 1000 + 300000
                ? gmdate("Y-m-d H:i:s", (int) floor($millis / 1000))
                : null;
        $entries = [];
        $expected = [];
        $total = 0;
        $list = "";
        $seen = [];
        $ended = false;
        $progressAt = 0.0;
        while (ftell($f) < filesize($path)) {
            if (count($entries) > 20000) {
                throw new \DomainException("Υπερβολικό πλήθος αρχείων backup.");
            }
            $n = sourceUInt($f);
            if ($n === 0 && ftell($f) === filesize($path)) {
                $ended = true;
                break;
            }
            if ($n < 1 || $n > 4096) {
                throw new \DomainException(
                    "Μη υποστηριζόμενη εγγραφή BlueByte.",
                );
            }
            $raw = sourceRead($f, $n);
            $name = sourceCp1253($raw);
            $key = strtolower($raw);
            if (isset($seen[$key]) || str_contains($raw, "\0")) {
                throw new \DomainException("Διπλή ή άκυρη εγγραφή backup.");
            }
            $seen[$key] = true;
            $mtime = sourceUInt($f);
            if (sourceRead($f, 4) !== "EC2\0") {
                throw new \DomainException(
                    "Μη υποστηριζόμενη συμπίεση BlueByte.",
                );
            }
            $bytes = 0;
            $head = "";
            $isList = $raw === "FILE:LIST";
            if (!$entries && !$isList) {
                throw new \DomainException(
                    "Λείπει ο κατάλογος περιεχομένων του backup.",
                );
            }
            while (($len = sourceUInt($f)) !== 0) {
                $plain = $len >= 2147483648;
                $length = $plain ? 4294967296 - $len : $len;
                if ($length < 1 || $length > 1024 * 1024) {
                    throw new \DomainException(
                        "Μη επιτρεπόμενο τμήμα συμπίεσης.",
                    );
                }
                $block = sourceRead($f, $length);
                $data = $plain ? $block : @gzuncompress($block, 1024 * 1024);
                if ($data === false) {
                    throw new \DomainException(
                        "Αποτυχία ελέγχου συμπίεσης backup.",
                    );
                }
                if ($progress && microtime(true) - $progressAt >= 0.5) {
                    $progress(ftell($f), filesize($path));
                    $progressAt = microtime(true);
                }
                $bytes += strlen($data);
                $total += strlen($data);
                if ($total > SOURCE_EXPANDED_MAX) {
                    throw new \DomainException(
                        "Το περιεχόμενο του backup υπερβαίνει τα 2 GB.",
                    );
                }
                if (strlen($head) < 32) {
                    $head .= substr($data, 0, 32 - strlen($head));
                }
                if ($isList) {
                    $list .= $data;
                    if (strlen($list) > 2 * 1024 * 1024) {
                        throw new \DomainException(
                            "Υπερβολικός κατάλογος backup.",
                        );
                    }
                }
            }
            if ($isList) {
                foreach (preg_split('/\r?\n/', trim($list)) as $line) {
                    if (
                        !preg_match('/^(.+)\t([0-9]+)=([0-9]+)$/D', $line, $m)
                    ) {
                        throw new \DomainException(
                            "Μη υποστηριζόμενος κατάλογος backup.",
                        );
                    }
                    $k = strtolower($m[1]);
                    if (isset($expected[$k])) {
                        throw new \DomainException(
                            "Διπλό αρχείο στον κατάλογο backup.",
                        );
                    }
                    $expected[$k] = [(int) $m[2], (int) $m[3]];
                }
            } elseif (
                !isset($expected[$key]) ||
                $expected[$key] !== [$mtime, $bytes]
            ) {
                throw new \DomainException(
                    "Το περιεχόμενο δεν συμφωνεί με τον κατάλογο backup.",
                );
            }
            $base = basename(str_replace("\\", "/", $name));
            $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            $entries[] = [
                "name" => $base,
                "extension" => $ext,
                "bytes" => $bytes,
                "sql_server_backup" =>
                    $ext === "bak" && substr($head, 0, 4) === "TAPE",
            ];
        }
        if (!$ended) {
            throw new \DomainException(
                "Λείπει ο τερματισμός του backup. Το αρχείο είναι ελλιπές.",
            );
        }
        if (count($entries) !== count($expected) + 1) {
            throw new \DomainException(
                "Το backup δεν περιέχει όλα τα δηλωμένα αρχεία.",
            );
        }
        $dbs = array_values(
            array_filter($entries, fn($e) => $e["sql_server_backup"]),
        );
        return [
            "kind" => "bluebyte_backup",
            "archive_created_at" => $stamp,
            "entries" => count($entries) - 1,
            "expanded_bytes" => $total,
            "reports" => count(
                array_filter($entries, fn($e) => $e["extension"] === "rpt"),
            ),
            "databases" => $dbs,
            "status" => "awaiting_sql_export",
        ];
    } finally {
        fclose($f);
    }
}
/** Unpack one supported payload; validate all entry paths and bounded sizes, never extractTo. */
function sourcePayload(
    string $path,
    string $name,
    string $temporaryDir,
    bool $allowBackup = true,
    string $backupSelector = '',
): array {
    $f = fopen($path, "rb");
    $magic = fread($f, 32);
    fclose($f);
    if (substr($magic, 0, 4) === "PK\x03\x04") {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \DomainException("Δεν ανοίγει το ZIP.");
        }
        try {
            $total = 0;
            $candidates = [];
            $databases = [];
            $names = [];
            if ($zip->numFiles > 10000) {
                throw new \DomainException("Υπερβολικό πλήθος αρχείων ZIP.");
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $s = $zip->statIndex($i);
                $n = str_replace("\\", "/", $s["name"]);
                if (
                    str_starts_with($n, "/") ||
                    str_contains($n, ":") ||
                    preg_match('#(^|/)\.\.(/|$)#', $n) ||
                    str_contains($n, "\0") ||
                    isset($names[strtolower($n)])
                ) {
                    throw new \DomainException(
                        "Μη ασφαλής ή διπλή διαδρομή ZIP.",
                    );
                }
                $names[strtolower($n)] = true;
                $ops = 0;
                $attr = 0;
                $zip->getExternalAttributesIndex($i, $ops, $attr);
                if ((($attr >> 16) & 0170000) === 0120000) {
                    throw new \DomainException(
                        "Το ZIP περιέχει συμβολικό σύνδεσμο.",
                    );
                }
                $total += (int) $s["size"];
                if ($total > SOURCE_EXPANDED_MAX) {
                    throw new \DomainException(
                        "Το ZIP υπερβαίνει το όριο αποσυμπίεσης.",
                    );
                }
                if (preg_match('/\.(json|bck)$/i', $n)) {
                    $candidates[] = $s;
                }
                if (preg_match('/\.bak$/i', $n)) {
                    if (!empty($s['encryption_method'])) {
                        throw new \DomainException('Κρυπτογραφημένο SQL backup ZIP δεν υποστηρίζεται.');
                    }
                    $databases[] = ['name' => basename($n), 'bytes' => (int)$s['size']];
                }
            }
            if ($databases) {
                if (!$allowBackup || $candidates) {
                    throw new \DomainException('Το ZIP με SQL .bak χρησιμοποιείται μόνο μέσω της γέφυρας backup και δεν αναμειγνύεται με JSON ή BCK.');
                }
                $backupSelector = validateBackupSelector($backupSelector);
                $matches = array_values(array_filter($databases, fn($d) => backupNameMatches($d['name'], $backupSelector)));
                if (count($matches) !== 1) {
                    throw new \DomainException('Το φίλτρο βάσης .bak πρέπει να αντιστοιχεί σε ακριβώς ένα αρχείο του ZIP. Βρέθηκαν: ' . count($matches) . '.');
                }
                // The CLI bridge validates and streams the selected .bak; do not expand it in the web process.
                return ['path' => $path, 'name' => $name, 'temporary' => false, 'kind' => 'bluebyte_sql_zip',
                    'report' => ['kind' => 'bluebyte_backup', 'format' => 'sql_zip', 'entries' => $zip->numFiles,
                        'expanded_bytes' => $total, 'reports' => 0, 'databases' => $databases,
                        'selected_database' => $matches[0]['name'], 'status' => 'awaiting_sql_export']];
            }
            if (count($candidates) !== 1) {
                throw new \DomainException(
                    "Το ZIP πρέπει να περιέχει ένα TALOS JSON ή ένα BlueByte .bck.",
                );
            }
            $s = $candidates[0];
            if (!$allowBackup && preg_match('/\.bck$/i', $s["name"])) {
                throw new \DomainException(
                    "Το ZIP περιέχει backup BlueByte, όχι TALOS JSON. Χρησιμοποιήστε τη σύνδεση Drive για λήψη/έλεγχο backup.",
                );
            }
            $limit = preg_match('/\.json$/i', $s["name"])
                ? 20 * 1024 * 1024
                : SOURCE_MAX_BYTES;
            if ($s["size"] > $limit || !empty($s["encryption_method"])) {
                throw new \DomainException(
                    "Το αρχείο ZIP είναι υπερβολικό ή κρυπτογραφημένο.",
                );
            }
            $in = $zip->getStream($s["name"]);
            if (!$in) {
                throw new \DomainException(
                    "Δεν διαβάζεται το περιεχόμενο ZIP.",
                );
            }
            $out = tempnam($temporaryDir, "payload-");
            chmod($out, 0600);
            $f = fopen($out, "wb");
            $h = hash_init("crc32b");
            $bytes = 0;
            try {
                while (!feof($in)) {
                    $b = fread($in, 1024 * 1024);
                    if ($b === false) {
                        throw new \DomainException("Αποτυχία ανάγνωσης ZIP.");
                    }
                    $bytes += strlen($b);
                    if ($bytes > $limit) {
                        throw new \DomainException("Υπέρβαση ορίου ZIP.");
                    }
                    if (fwrite($f, $b) !== strlen($b)) {
                        throw new \DomainException(
                            "Δεν υπάρχει επαρκής χώρος για αποσυμπίεση.",
                        );
                    }
                    hash_update($h, $b);
                }
            } catch (\Throwable $e) {
                if (is_file($out)) {
                    unlink($out);
                }
                throw $e;
            } finally {
                fclose($in);
                fclose($f);
            }
            if (
                $bytes !== (int) $s["size"] ||
                hash_final($h) !== sprintf("%08x", $s["crc"])
            ) {
                unlink($out);
                throw new \DomainException("Αποτυχία ακεραιότητας ZIP.");
            }
            return [
                "path" => $out,
                "name" => basename($s["name"]),
                "temporary" => true,
            ];
        } finally {
            $zip->close();
        }
    }
    return ["path" => $path, "name" => $name, "temporary" => false];
}
