<?php
declare(strict_types=1);
// One entry point, a private configuration directory, and tenant-aware services.
namespace Talos;
const VERSION = "1.1.0";
const ROOT = __DIR__ . "/..";
require_once __DIR__ . "/Core.php";
require_once __DIR__ . "/TestWorkspaces.php";
require_once __DIR__ . "/ClientPortal.php";
require_once __DIR__ . "/Locale.php";
require_once __DIR__ . "/OperationsUi.php";
require_once __DIR__ . "/OfficeConnections.php";
date_default_timezone_set("Europe/Athens");
require_once __DIR__ . "/Policy.php";
require_once __DIR__ . "/Mail.php";
require_once __DIR__ . "/Settings.php";
require_once __DIR__ . "/MailFeedback.php";
require_once __DIR__ . "/Domain.php";
require_once __DIR__ . "/Import.php";
require_once __DIR__ . "/SourceArchive.php";
require_once __DIR__ . "/DriveSource.php";
require_once __DIR__ . "/SourceSync.php";
require_once __DIR__ . "/SourceViews.php";
require_once __DIR__ . "/ImportProgress.php";
require_once __DIR__ . "/ImportAdapters.php";
require_once __DIR__ . "/ImportPresetViews.php";
require_once __DIR__ . "/SourceBridge.php";
require_once __DIR__ . "/BridgeAdmin.php";
require_once __DIR__ . "/BlueByte.php";
require_once __DIR__ . "/Views.php";
require_once __DIR__ . "/WorkspaceUi.php";
require_once __DIR__ . "/ForecastUi.php";
require_once __DIR__ . "/Assistant.php";
require_once __DIR__ . "/PolicyUi.php";
require_once __DIR__ . "/Presentation.php";
require_once __DIR__ . "/Workflow.php";
require_once __DIR__ . "/ImportStatistics.php";
require_once __DIR__ . "/WorkflowUi.php";
require_once __DIR__ . "/Commerce.php";
require_once __DIR__ . "/Actions.php";
function config(): array
{
    static $config;
    if ($config === null) {
        $path = getenv("TALOS_CONFIG") ?: ROOT . "/config/local.php";
        if (!is_file($path)) {
            throw new \RuntimeException(
                "Δεν υπάρχει εγκατάσταση. Εκτελέστε τον εγκαταστάτη.",
            );
        }
        $config = require $path;
    }
    return $config;
}
function db(): \PDO
{
    static $db;
    if (!$db) {
        $c = config();
        $db = new \PDO($c["dsn"], $c["db_user"], $c["db_password"], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $db->exec("SET time_zone = '+00:00'");
    }
    return $db;
}
function initWeb(): void
{
    $c = config();
    date_default_timezone_set("Europe/Athens");
    if (is_file(rtrim($c["storage_path"], "/") . "/maintenance.lock")) {
        http_response_code(503);
        header("Retry-After: 300");
        exit("Το TALOS βρίσκεται σε προγραμματισμένη συντήρηση.");
    }

    $secure = str_starts_with($c["app_url"], "https://");
    if (
        $secure &&
        ($_SERVER["HTTPS"] ?? "") !== "on" &&
        !($c["trusted_proxy_https"] ?? false)
    ) {
        http_response_code(400);
        exit("Απαιτείται HTTPS.");
    }
    $sessionSeconds = (int) platformPolicy("security")["session_minutes"] * 60;
    session_name(
        "talos_" . substr(hash("sha256", $c["installation_id"]), 0, 12),
    );
    ini_set("session.use_strict_mode", "1");
    ini_set("session.use_only_cookies", "1");
    session_set_cookie_params([
        "httponly" => true,
        "secure" => $secure,
        "samesite" => "Lax",
        "path" => basePath() ?: "/",
    ]);
    $sessionDir = storage("sessions");
    if (!is_dir($sessionDir)) {
        mkdir($sessionDir, 0700, true);
    }
    session_save_path($sessionDir);
    ini_set("session.gc_probability", "1");
    ini_set("session.gc_divisor", "100");
    ini_set("session.gc_maxlifetime", (string) $sessionSeconds);
    session_start();
    $timezoneUser = currentUser();
    date_default_timezone_set(timezoneForScope($timezoneUser['office_id'] ?? 'platform'));
    header("Cache-Control: no-store");
    header("X-Content-Type-Options: nosniff");
    header("X-Frame-Options: DENY");
    header("Referrer-Policy: same-origin");
    header(
        "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'",
    );
    if (!isset($_SESSION["csrf"])) {
        $_SESSION["csrf"] = bin2hex(random_bytes(32));
    }
    if (
        isset($_SESSION["last_seen"]) &&
        time() - $_SESSION["last_seen"] > $sessionSeconds
    ) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION["csrf"] = bin2hex(random_bytes(32));
    }
    $_SESSION["last_seen"] = time();
}
