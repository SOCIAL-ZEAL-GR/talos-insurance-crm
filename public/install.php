<?php
declare(strict_types=1);
require __DIR__ . "/../app/Installer.php";
use function Talos\{e, preflight, install};
header("Cache-Control: no-store");
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
if (is_file(__DIR__ . "/../config/local.php")) {
    http_response_code(403);
    exit("Ο εγκαταστάτης είναι κλειδωμένος.");
}
ini_set("session.use_strict_mode", "1");
session_name("talos_install");
session_set_cookie_params([
    "httponly" => true,
    "secure" => ($_SERVER["HTTPS"] ?? "") === "on",
    "samesite" => "Strict",
]);
$sessionDir = __DIR__ . "/../storage/setup-sessions";
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0700, true);
}
session_save_path($sessionDir);
session_start();
$_SESSION["csrf"] ??= bin2hex(random_bytes(32));
$error = "";
$done = false;
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    try {
        $path = __DIR__ . "/../config/setup.token";
        $token = is_file($path) ? trim(file_get_contents($path)) : "";
        if (
            !$token ||
            !hash_equals($token, (string) ($_POST["setup_token"] ?? "")) ||
            !hash_equals($_SESSION["csrf"], (string) ($_POST["csrf"] ?? ""))
        ) {
            throw new DomainException(
                "Μη έγκυρο κλειδί εγκατάστασης. Δημιουργήστε το από το CLI.",
            );
        }
        install($_POST);
        $done = true;
    } catch (Throwable $ex) {
        $error =
            $ex instanceof DomainException
                ? $ex->getMessage()
                : "Η εγκατάσταση δεν ολοκληρώθηκε. Ελέγξτε τη σύνδεση και τα server logs. Αν δημιουργήθηκε config/local.php, χρησιμοποιήστε το CLI για διάγνωση.";
    }
}

$body = "";
foreach (preflight() as $name => $ok) {
    $body .=
        '<div class="check">' .
        e($name) .
        "<strong>" .
        ($ok ? "✓" : "✕") .
        "</strong></div>";
}
if ($error) {
    $body .= '<p class="error">' . e($error) . "</p>";
}
if ($done) {
    $body .=
        '<p>Η εγκατάσταση ολοκληρώθηκε και κλείδωσε.</p><a href="index.php">Σύνδεση</a>';
} else {
    $body .=
        '<p>Δημιουργήστε κλειδί με <code>php bin/console.php setup-token</code>.</p><form method="post"><input type="hidden" name="csrf" value="' .
        e($_SESSION["csrf"]) .
        '">';
    foreach (
        [
            "setup_token" => "Κλειδί εγκατάστασης",
            "app_url" => "Πλήρες URL χωρίς τελικό /",
            "db_host" => "Database host",
            "db_port" => "Database port",
            "db_name" => "Database name",
            "db_user" => "Database user",
            "db_password" => "Database password",
            "admin_name" => "Όνομα διαχειριστή",
            "admin_email" => "Email διαχειριστή",
            "admin_password" => "Προσωπικός κωδικός 12+ χαρακτήρων",
        ]
        as $k => $label
    ) {
        $type =
            str_contains($k, "password") || $k === "setup_token"
                ? "password"
                : ($k === "admin_email"
                    ? "email"
                    : "text");
        $value =
            $k === "db_host" ? "127.0.0.1" : ($k === "db_port" ? "3306" : "");
        $body .=
            "<label>" .
            e($label) .
            '<input name="' .
            $k .
            '" type="' .
            $type .
            '" value="' .
            $value .
            '" required autocomplete="off"></label>';
    }
    $body .=
        '<label>Περιβάλλον<select name="environment"><option value="staging">Staging</option><option value="production">Production</option><option value="development">Development (HTTP μόνο τοπικά)</option></select></label><button>Έλεγχος και εγκατάσταση</button></form>';
}
echo '<!doctype html><html lang="el"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Εγκατάσταση TALOS</title><link rel="stylesheet" href="assets/app.css"><body class="auth"><main class="authcard"><div class="brand">TALOS</div><h1>Εγκατάσταση</h1><p>Ο document root πρέπει να δείχνει στον φάκελο public. Η βάση πρέπει να είναι κενή.</p>' .
    $body .
    "</main></body></html>";
