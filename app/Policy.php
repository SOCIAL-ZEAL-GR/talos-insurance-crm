<?php
declare(strict_types=1);
namespace Talos;
/** Settings saved in the database are effective policies, not display-only fields. */
function platformPolicy(string $section): array
{
    $defaults = [
        "security" => [
            "session_minutes" => 30,
            "login_attempts" => 5,
            "block_minutes" => 15,
            "password_min" => 12,
        ],
        "registration" => [
            "mode" => "invite",
            "trial_days" => 14,
            "grace_days" => 0,
            "invite_hours" => 72,
        ],
        "billing" => [
            "currency" => "EUR",
            "invoice_prefix" => "TALOS",
            "provider" => "",
            "tax_note" => "",
        ],
        "links" => [
            "terms" => "",
            "privacy" => "",
            "help" => "",
            "status" => "",
        ],
        "backups" => ["retention_days" => 30, "offsite_note" => ""],
    ];
    return array_replace(
        $defaults[$section] ?? [],
        setting("policy_" . $section, "platform", []) ?: [],
    );
}
function secretSeal(string $plain, string $scope): string
{
    $iv = random_bytes(12);
    $tag = "";
    $encrypted = openssl_encrypt(
        $plain,
        "aes-256-gcm",
        hash("sha256", config()["app_key"], true),
        OPENSSL_RAW_DATA,
        $iv,
        $tag,
        "talos:smtp:" . $scope,
    );
    if ($encrypted === false) {
        throw new \RuntimeException("Η ασφαλής αποθήκευση απέτυχε.");
    }
    return base64_encode($iv . $tag . $encrypted);
}
function secretOpen(string $encoded, string $scope): string
{
    if ($encoded === "") {
        return "";
    }
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 28) {
        throw new \RuntimeException("Μη έγκυρο μυστικό SMTP.");
    }
    $plain = openssl_decrypt(
        substr($raw, 28),
        "aes-256-gcm",
        hash("sha256", config()["app_key"], true),
        OPENSSL_RAW_DATA,
        substr($raw, 0, 12),
        substr($raw, 12, 16),
        "talos:smtp:" . $scope,
    );
    if ($plain === false) {
        throw new \RuntimeException("Αδυναμία ανάγνωσης του μυστικού SMTP.");
    }
    return $plain;
}
function mailConfig(string $scope = "platform", bool $secret = false): array
{
    $legacy = config()["mail"] ?? [];
    $base = [
        "transport" => "disabled",
        "from" => "",
        "sender_name" => "TALOS",
        "reply_to" => "",
        "host" => "",
        "port" => 587,
        "encryption" => "starttls",
        "username" => "",
        "password_cipher" => "",
        "inherit" => false,
    ];
    $value = setting("mail_config", $scope, null);
    if ($value === null && $scope === "platform") {
        $value = $legacy;
    }
    if (
        $scope !== "platform" &&
        ($value === null || !empty($value["inherit"]))
    ) {
        return mailConfig("platform", $secret) + ["inherited" => true];
    }
    $c = array_replace($base, $value ?? []);
    if ($secret) {
        $c["password"] = !empty($c["password_cipher"])
            ? secretOpen($c["password_cipher"], $scope)
            : (string) ($c["password"] ?? "");
    } else {
        $c["has_password"] =
            !empty($c["password_cipher"]) || !empty($c["password"]);
        unset($c["password"], $c["password_cipher"]);
    }
    return $c;
}
function stagingRecipients(): array
{
    return setting(
        "staging_recipients",
        "platform",
        config()["test_recipients"] ?? [],
    ) ?:
        [];
}
function saveMailSettings(string $scope): void
{
    $inherit = $scope !== "platform" && isset($_POST["inherit"]);
    $old = setting("mail_config", $scope, []) ?: [];
    if ($inherit) {
        $old["inherit"] = true;
        setSetting("mail_config", $old, $scope);
        return;
    }
    $transport = input("transport", 20);
    if (!in_array($transport, ["disabled", "smtp", "mail"], true)) {
        throw new \DomainException("Μη έγκυρος τρόπος αποστολής.");
    }
    $from = input("from", 190);
    if ($from !== "") {
        $from = email($from);
    }
    if ($transport !== "disabled" && $from === "") {
        throw new \DomainException("Συμπληρώστε email αποστολέα.");
    }
    $reply = input("reply_to", 190);
    if ($reply !== "") {
        $reply = email($reply);
    }
    $host = input("host", 253);
    $port = (int) input("port");
    $tls = input("encryption", 20);
    $username = input("username", 190);
    if (
        $transport === "smtp" &&
        (!preg_match('/^[a-zA-Z0-9.-]{1,253}$/D', $host) ||
            $port < 1 ||
            $port > 65535 ||
            !in_array($tls, ["starttls", "tls"], true) ||
            $username === "")
    ) {
        throw new \DomainException(
            "Ελέγξτε SMTP host, θύρα, κρυπτογράφηση και username.",
        );
    }
    $password = (string) ($_POST["smtp_password"] ?? "");
    if (strlen($password) > 1000) {
        throw new \DomainException("Ο κωδικός SMTP είναι πολύ μεγάλος.");
    }
    $cipher = $old["password_cipher"] ?? "";
    if (
        $cipher === "" &&
        $scope === "platform" &&
        !empty(config()["mail"]["password"])
    ) {
        $cipher = secretSeal(config()["mail"]["password"], $scope);
    }
    if (isset($_POST["clear_password"])) {
        $cipher = "";
    }
    if ($password !== "") {
        $cipher = secretSeal($password, $scope);
    }
    if ($transport === "smtp" && $cipher === "") {
        throw new \DomainException("Συμπληρώστε κωδικό SMTP.");
    }
    $next = [
        "inherit" => false,
        "transport" => $transport,
        "from" => $from,
        "sender_name" => input("sender_name", 180),
        "reply_to" => $reply,
        "host" => $host,
        "port" => $port ?: 587,
        "encryption" => $tls ?: "starttls",
        "username" => $username,
        "password_cipher" => $cipher,
    ];
    if ($scope === "platform") {
        $raw = input("allowed_recipients", 5000);
        $allowed = [];
        foreach (
            preg_split("/[\s,;]+/u", $raw, -1, PREG_SPLIT_NO_EMPTY)
            as $to
        ) {
            $allowed[] = email($to);
        }
        $allowed = array_values(array_unique($allowed));
        if (
            config()["environment"] !== "production" &&
            $transport !== "disabled" &&
            !$allowed
        ) {
            throw new \DomainException(
                "Στο staging χρειάζεται τουλάχιστον ένα επιτρεπόμενο email δοκιμής.",
            );
        }
        transaction(function () use ($next, $scope, $allowed) {
            setSetting("mail_config", $next, $scope);
            setSetting("staging_recipients", $allowed);
        });
    } else {
        setSetting("mail_config", $next, $scope);
    }
}
