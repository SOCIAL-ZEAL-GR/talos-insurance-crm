<?php
declare(strict_types=1);
namespace Talos;
require_once __DIR__ . "/bootstrap.php";
function preflight(): array
{
    $checks = [
        "PHP 8.3+" => version_compare(PHP_VERSION, "8.3", ">="),
        "PDO MySQL" => extension_loaded("pdo_mysql"),
        "mbstring" => extension_loaded("mbstring"),
        "fileinfo" => extension_loaded("fileinfo"),
        "OpenSSL" => extension_loaded("openssl"),
        "ZIP" => extension_loaded("zip"),
        "ctype" => extension_loaded("ctype"),
        "config writable" => is_writable(ROOT . "/config"),
        "storage writable" => is_writable(ROOT . "/storage"),
    ];
    return $checks;
}
function migrate(): void
{
    foreach (glob(ROOT . "/database/migrations/*.sql") as $file) {
        $version = basename($file);
        $sql = file_get_contents($file);
        $hash = hash("sha256", $sql);
        try {
            $old = one("SELECT * FROM schema_migrations WHERE version=?", [
                $version,
            ]);
        } catch (\PDOException) {
            $old = null;
        }
        if ($old) {
            if (!hash_equals($old["checksum"], $hash)) {
                throw new \RuntimeException(
                    "Έχει αλλοιωθεί ήδη εφαρμοσμένο migration.",
                );
            }
            continue;
        }
        foreach (preg_split('/;\s*(?:\n|$)/', $sql) as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== "") {
                db()->exec(
                    preg_replace(
                        "/CREATE TABLE (?!IF)/",
                        "CREATE TABLE IF NOT EXISTS ",
                        $stmt,
                    ),
                );
            }
        }
        insert("schema_migrations", [
            "version" => $version,
            "checksum" => $hash,
            "applied_at" => now(),
        ]);
    }
}
function install(array $v): void
{
    if (is_file(ROOT . "/config/local.php")) {
        throw new \DomainException("Η εγκατάσταση έχει ήδη ολοκληρωθεί.");
    }
    if (in_array(false, preflight(), true)) {
        throw new \DomainException("Δεν πέρασαν οι προέλεγχοι.");
    }
    $app = rtrim($v["app_url"] ?? "", "/");
    $parts = parse_url($app);
    $env = $v["environment"] ?? "staging";
    if (
        !in_array($env, ["development", "staging", "production"], true) ||
        !isset($parts["host"]) ||
        isset($parts["user"]) ||
        isset($parts["query"]) ||
        isset($parts["fragment"]) ||
        !in_array($parts["scheme"] ?? "", ["https", "http"], true)
    ) {
        throw new \DomainException("Μη έγκυρο URL/περιβάλλον.");
    }
    if ($env !== "development" && ($parts["scheme"] ?? "") !== "https") {
        throw new \DomainException("Staging και production απαιτούν HTTPS.");
    }
    $mail = email($v["admin_email"] ?? "");
    $pass = $v["admin_password"] ?? "";
    if (strlen($pass) < 12 || strlen($pass) > 200) {
        throw new \DomainException("Ο κωδικός χρειάζεται 12–200 χαρακτήρες.");
    }
    foreach (["db_host", "db_name", "db_user"] as $key) {
        if (!preg_match('/^[a-zA-Z0-9_.:-]{1,150}$/D', $v[$key] ?? "")) {
            throw new \DomainException("Μη έγκυρο πεδίο " . $key);
        }
    }
    $dsn =
        "mysql:host=" .
        $v["db_host"] .
        ";port=" .
        ((int) ($v["db_port"] ?? 3306)) .
        ";dbname=" .
        $v["db_name"] .
        ";charset=utf8mb4";
    $test = new \PDO($dsn, $v["db_user"], $v["db_password"] ?? "", [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
    ]);
    $tables = $test->query("SHOW TABLES")->fetchAll();
    if ($tables) {
        throw new \DomainException("Χρησιμοποιήστε κενή βάση δεδομένων.");
    }
    $c = [
        "environment" => $env,
        "app_url" => $app,
        "installation_id" => uid(),
        "app_key" => bin2hex(random_bytes(32)),
        "dsn" => $dsn,
        "db_user" => $v["db_user"],
        "db_password" => $v["db_password"] ?? "",
        "storage_path" => realpath(ROOT . "/storage"),
        "mail" => ["transport" => "disabled", "from" => $mail],
        "test_recipients" => [$mail],
        "backup_key" => base64_encode(random_bytes(32)),
        "trusted_proxy_https" => false,
    ];
    $lock = fopen(ROOT . "/config/install.mutex", "c");
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new \DomainException("Άλλη εγκατάσταση εκτελείται.");
    }
    if (is_file(ROOT . "/config/local.php")) {
        throw new \DomainException("Η εγκατάσταση έχει ολοκληρωθεί.");
    }
    $tmp = ROOT . "/config/local.php.tmp";
    file_put_contents(
        $tmp,
        "<?php\n// Private installation configuration. Never publish or commit this file.\nreturn " .
            var_export($c, true) .
            ";\n",
        LOCK_EX,
    );
    chmod($tmp, 0600);
    rename($tmp, ROOT . "/config/local.php");
    migrate();
    $rid = uid();
    insert("roles", [
        "id" => $rid,
        "office_id" => null,
        "name" => "Πλήρης διαχείριση TALOS",
        "all_access" => 1,
        "permissions" => "[]",
        "created_at" => now(),
    ]);
    insert("users", [
        "id" => uid(),
        "office_id" => null,
        "role_id" => $rid,
        "name" => $v["admin_name"] ?? "Διαχειριστής",
        "email" => $mail,
        "password_hash" => password_hash($pass, PASSWORD_DEFAULT),
        "kind" => "platform",
        "active" => 1,
        "created_at" => now(),
    ]);
    $features = [
        "customers",
        "policies",
        "renewals",
        "payments",
        "coverage",
        "products",
        "needs",
        "analytics",
        "imports",
        "files",
        "portal",
        "mail",
        "users",
        "roles",
        "integrations",
        "purchases",
        "settings",
        "audit",
        "requests",
        "tasks",
    ];
    foreach (["Basic", "Medium", "Gold"] as $name) {
        insert("plans", [
            "id" => uid(),
            "name" => $name,
            "monthly_cents" => 0,
            "annual_cents" => 0,
            "features" => json_encode($features),
            "active" => 0,
        ]);
    }
    setSetting("identity", ["name" => "TALOS", "support_email" => $mail]);
    setSetting("catalog_configured", false);
    file_put_contents(ROOT . "/config/installed.lock", now());
    chmod(ROOT . "/config/installed.lock", 0600);
    @unlink(ROOT . "/config/setup.token");
    flock($lock, LOCK_UN);
    fclose($lock);
}
