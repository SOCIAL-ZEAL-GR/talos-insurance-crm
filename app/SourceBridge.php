<?php
declare(strict_types=1);
namespace Talos;
/** Download is useful only after discovery has paused for an approved mapping. */
function sourceSchemaDownloadReady(string $oid, ?array $state = null): bool
{
    $state ??= setting("drive_source_state", $oid, []) ?: [];
    $state = sourceDisplayState($oid, $state);
    $path = sourceDirectory($oid) . "/bluebyte-schema.json";
    clearstatcache(true, $path);
    return ($state["status"] ?? "") === "needs_mapping" &&
        is_file($path) &&
        is_readable($path) &&
        filesize($path) > 0;
}
function sourceSchemaDownloadButton(string $oid, bool $platform = false): string
{
    if (!can($platform ? "integrations.edit" : "imports.configure")) {
        return "";
    }
    return '<a class="tl-button tl-primary" data-source-schema-download' .
        (sourceSchemaDownloadReady($oid) ? "" : " hidden") .
        ' href="' .
        e(
            $platform
                ? url("bridge-schema", ["office" => $oid])
                : url("import-schema"),
        ) .
        '">Λήψη δομής βάσης για πρώτη αντιστοίχιση</a>';
}
function sourceBridgeConfig(): ?array
{
    $path = ROOT . "/config/bridge.php";
    if (!is_file($path)) {
        return null;
    }
    $c = require $path;
    if (
        !is_array($c) ||
        empty($c["python"]) ||
        empty($c["configuration"]) ||
        !is_file($c["configuration"])
    ) {
        throw new \DomainException(
            "Η ιδιωτική ρύθμιση γέφυρας δεν είναι πλήρης.",
        );
    }
    return $c;
}
function sourceBridgeSignature(string $oid): string
{
    $c = sourceBridgeConfig();
    $tenantHash = hash(
        "sha256",
        json_encode([bridgeAccess($oid), bridgeTenantManifest($oid)]),
    );
    return $c
        ? hash_file("sha256", ROOT . "/config/bridge.php") .
                hash_file("sha256", $c["configuration"]) .
                $tenantHash
        : "not-configured" . $tenantHash;
}
/** Host-admin configured CLI only. No commands or connection strings are accepted from an office user. */
function runSourceBridge(string $oid, string $backup, array $inventory): ?array
{
    if (!bridgeAllowed($oid, "bluebyte_backup")) {
        return ["not_enabled" => true];
    }
    $cfg = sourceBridgeConfig();
    if (!$cfg) {
        return null;
    }
    if (PHP_SAPI !== "cli" || !function_exists("proc_open")) {
        throw new \DomainException(
            "Η γέφυρα απαιτεί CLI worker και ενεργό proc_open στο PHP CLI.",
        );
    }
    $dir = sourceDirectory($oid);
    $output = tempnam($dir, "converted-");
    chmod($output, 0600);
    $schema = $dir . "/bluebyte-schema.json";
    $tenant = tempnam($dir, "bridge-tenant-");
    chmod($tenant, 0600);
    file_put_contents(
        $tenant,
        json_encode(
            bridgeTenantManifest($oid),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ),
    );
    $command = [
        $cfg["python"],
        ROOT . "/bin/bridge/bluebyte_bridge.py",
        "--config",
        $cfg["configuration"],
        "--office",
        $oid,
        "--tenant",
        $tenant,
        "--input",
        $backup,
        "--output",
        $output,
        "--schema",
        $schema,
    ];
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]],
        $pipes,
        ROOT,
    );
    if (!is_resource($process)) {
        unlink($output);
        unlink($tenant);
        throw new \RuntimeException("Bridge process unavailable.");
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $pending = "";
    $stderr = "";
    $start = microtime(true);
    $exit = null;
    try {
        while (true) {
            $pending .= stream_get_contents($pipes[1]);
            $stderr .= stream_get_contents($pipes[2]);
            if (strlen($pending) > 65536 || strlen($stderr) > 65536) {
                throw new \RuntimeException("Bridge output exceeded limits.");
            }
            while (($pos = strpos($pending, "\n")) !== false) {
                $line = substr($pending, 0, $pos);
                $pending = substr($pending, $pos + 1);
                $v = json_decode($line, true);
                if (
                    !is_array($v) ||
                    !in_array(
                        $v["stage"] ?? "",
                        [
                            "unpacking",
                            "restoring",
                            "reading",
                            "mapping",
                            "validating",
                        ],
                        true,
                    )
                ) {
                    continue;
                }
                $messages = [
                    "unpacking" => "Αποσυμπίεση BlueByte backup.",
                    "restoring" =>
                        "Άνοιγμα απομονωμένου αντιγράφου SQL Server.",
                    "reading" => "Ανάγνωση δομής βάσης BlueByte.",
                    "mapping" => "Αντιστοίχιση πελατών και συμβολαίων.",
                    "validating" => "Έλεγχος export από τη γέφυρα.",
                ];
                importProgress(
                    $oid,
                    $v["stage"],
                    $messages[$v["stage"]],
                    isset($v["done"]) ? (int) $v["done"] : null,
                    isset($v["total"]) ? (int) $v["total"] : null,
                    (string) ($v["unit"] ?? ""),
                );
            }
            $status = proc_get_status($process);
            if (!$status["running"]) {
                $exit = $status["exitcode"];
                break;
            }
            if (microtime(true) - $start > 1800) {
                throw new \DomainException(
                    "Η γέφυρα ξεπέρασε το όριο των 30 λεπτών. Το πελατολόγιο δεν ενημερώθηκε.",
                );
            }
            usleep(100000);
        }
        $code = proc_close($process);
        $process = null;
        if ($exit === null || $exit === -1) {
            $exit = $code;
        }
        if ($exit === 3) {
            if (!is_file($schema)) {
                throw new \RuntimeException("Bridge returned no schema.");
            }
            return ["needs_mapping" => true];
        }
        if ($exit !== 0) {
            throw new \DomainException(
                "Η γέφυρα BlueByte δεν ολοκλήρωσε την ανάγνωση. Ελέγξτε τη σύνδεση SQL Server και την ιδιωτική ρύθμιση γέφυρας. Δεν έγινε εισαγωγή.",
            );
        }
        clearstatcache(true, $output);
        if (filesize($output) > 20 * 1024 * 1024) {
            throw new \DomainException(
                "Το export της γέφυρας υπερβαίνει τα 20 MB.",
            );
        }
        $raw = blueBytePrepareHistory(
            $oid,
            $output,
            file_get_contents($output),
        );
        validateExport($raw);
        return [
            "raw" => $raw,
            "warnings" => [
                "Πηγή: ελεγμένο αντίγραφο SQL Server. Πλήρες ιστορικό επιλεγμένων επαφών και συνδεδεμένες πρόσθετες πράξεις διατηρούνται χωριστά από την κύρια λίστα συμβολαίων.",
            ],
        ];
    } finally {
        foreach ([1, 2] as $i) {
            if (is_resource($pipes[$i])) {
                fclose($pipes[$i]);
            }
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        if (is_file($tenant)) {
            unlink($tenant);
        }
        if (is_file($output)) {
            unlink($output);
        }
        if (is_file($output . ".history.ndjson")) {
            unlink($output . ".history.ndjson");
        }
    }
}
function sourceSchemaDownload(): never
{
    need("imports.configure");
    guardFeature("imports");
    if (isPlatform() || isPortal() || !user()["folders_all"]) {
        throw new \DomainException("Απαιτείται πλήρης πρόσβαση γραφείου.");
    }
    $p = sourceDirectory(officeId()) . "/bluebyte-schema.json";
    if (!is_file($p)) {
        throw new \DomainException(
            "Δεν έχει ολοκληρωθεί η ανάγνωση της δομής BlueByte.",
        );
    }
    sourceAudit(officeId(), "source.schema.download");
    header("Content-Type: application/json");
    header('Content-Disposition: attachment; filename="bluebyte-schema.json"');
    readfile($p);
    exit();
}
