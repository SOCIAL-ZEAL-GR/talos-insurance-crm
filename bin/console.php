#!/usr/bin/env php
<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit();
}
require __DIR__ . "/../app/Installer.php";
require __DIR__ . "/../app/Backup.php";
use function Talos\{
    preflight,
    install,
    migrate,
    config,
    storage,
    sendOutbox,
    backupCreate,
    backupRead,
    restoreStaging,
    now,
    rows,
    insert,
    uid,
};
$command = $argv[1] ?? "help";
try {
    switch ($command) {
        case "preflight":
            foreach (preflight() as $k => $v) {
                echo ($v ? "PASS " : "FAIL ") . $k . PHP_EOL;
            }
            exit(in_array(false, preflight(), true) ? 1 : 0);
        case "setup-token":
            if (is_file(__DIR__ . "/../config/local.php")) {
                throw new RuntimeException("Already installed.");
            }
            $path = __DIR__ . "/../config/setup.token";
            if (!is_file($path)) {
                file_put_contents($path, bin2hex(random_bytes(32)), LOCK_EX);
                chmod($path, 0600);
            }
            echo "Setup token: " . trim(file_get_contents($path)) . PHP_EOL;
            break;
        case "install":
            if (empty($argv[2])) {
                throw new RuntimeException(
                    "Usage: install /private/installation.json",
                );
            }
            $v = json_decode(
                file_get_contents($argv[2]),
                true,
                32,
                JSON_THROW_ON_ERROR,
            );
            install($v);
            echo "Installed. Installer locked.\n";
            break;
        case "migrate":
            migrate();
            echo "Migrations verified and applied.\n";
            break;
        case "reminders":
            echo "Queued " .
                Talos\queueRenewalReminders((int) ($argv[2] ?? 10)) .
                " service reminders.\n";
            break;
        case "worker":
            echo json_encode(
                sendOutbox(),
                JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
            ) . PHP_EOL;
            break;
        case "backup":
            echo backupCreate() . PHP_EOL;
            break;
        case "verify-backup":
            $b = backupRead($argv[2] ?? "");
            echo "Verified backup; tables=" .
                count($b["dump"]["tables"]) .
                "; files=" .
                (count($b["manifest"]) - 1) .
                PHP_EOL;
            break;
        case "restore-staging":
            restoreStaging($argv[2] ?? "", $argv[3] ?? "");
            echo "Staging baseline restored. All sessions invalidated. Maintenance remains enabled.\n";
            break;
        case "maintenance-on":
            file_put_contents(storage("maintenance.lock"), now());
            echo "Maintenance enabled.\n";
            break;
        case "maintenance-off":
            @unlink(storage("maintenance.lock"));
            echo "Maintenance disabled.\n";
            break;
        case "status":
            echo json_encode(
                [
                    "version" => Talos\VERSION,
                    "environment" => config()["environment"],
                    "installation_id" => config()["installation_id"],
                    "database" => true,
                    "mail_transport" =>
                        config()["mail"]["transport"] ?? "disabled",
                    "maintenance" => is_file(storage("maintenance.lock")),
                ],
                JSON_PRETTY_PRINT,
            ) . PHP_EOL;
            break;
        case "verify-release":
            $manifest = __DIR__ . "/../MANIFEST.sha256";
            if (!is_file($manifest)) {
                throw new RuntimeException("Manifest absent.");
            }
            $count = 0;
            foreach (
                file($manifest, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)
                as $line
            ) {
                [$hash, $rel] = explode("  ", $line, 2);
                if (
                    str_contains($rel, "..") ||
                    str_starts_with($rel, "/") ||
                    !is_file(__DIR__ . "/../" . $rel) ||
                    !hash_equals(
                        $hash,
                        hash_file("sha256", __DIR__ . "/../" . $rel),
                    )
                ) {
                    throw new RuntimeException("Release mismatch: " . $rel);
                }
                $count++;
            }
            echo "Verified " . $count . " release files." . PHP_EOL;
            break;
        default:
            echo "TALOS CLI\npreflight | setup-token | install CONFIG.json | status | migrate | worker | backup | verify-backup PATH | maintenance-on | maintenance-off | restore-staging PATH INSTALLATION_ID | verify-release\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: " . $e->getMessage() . PHP_EOL);
    exit(1);
}

