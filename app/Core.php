<?php
declare(strict_types=1);
namespace Talos;
function uid(): string
{
    return bin2hex(random_bytes(16));
}
function now(): string
{
    return gmdate("Y-m-d H:i:s");
}
function today(): string
{
    return date("Y-m-d");
}
function q(string $sql, array $params = []): \PDOStatement
{
    $s = db()->prepare($sql);
    $s->execute($params);
    return $s;
}
function one(string $sql, array $p = []): ?array
{
    return q($sql, $p)->fetch() ?: null;
}
function rows(string $sql, array $p = []): array
{
    return q($sql, $p)->fetchAll();
}
function insert(string $table, array $data): void
{
    $columns = array_keys($data);
    q(
        "INSERT INTO " .
            $table .
            " (" .
            implode(",", $columns) .
            ") VALUES (" .
            implode(",", array_fill(0, count($data), "?")) .
            ")",
        array_values($data),
    );
}
function update(string $table, array $data, string $id): void
{
    q(
        "UPDATE " .
            $table .
            " SET " .
            implode(",", array_map(fn($k) => $k . "=?", array_keys($data))) .
            " WHERE id=?",
        [...array_values($data), $id],
    );
}
function transaction(callable $fn): mixed
{
    $d = db();
    $d->beginTransaction();
    try {
        $v = $fn();
        $d->commit();
        return $v;
    } catch (\Throwable $e) {
        if ($d->inTransaction()) {
            $d->rollBack();
        }
        throw $e;
    }
}
function e(mixed $v): string
{
    return htmlspecialchars(
        (string) ($v ?? ""),
        ENT_QUOTES | ENT_SUBSTITUTE,
        "UTF-8",
    );
}
function basePath(): string
{
    return rtrim(
        (string) (parse_url(config()["app_url"], PHP_URL_PATH) ?: ""),
        "/",
    );
}
function url(string $page = "overview", array $args = []): string
{
    return basePath() .
        "/index.php?" .
        http_build_query(["page" => $page] + $args);
}
function redirect(string $page = "overview", array $args = []): never
{
    header("Location: " . url($page, $args), true, 303);
    exit();
}
function input(string $key, int $max = 5000): string
{
    $v = trim((string) ($_POST[$key] ?? ""));
    if (mb_strlen($v) > $max) {
        throw new \DomainException("Το πεδίο " . $key . " είναι πολύ μεγάλο.");
    }
    return $v;
}
function required(string $key, int $max = 180): string
{
    $v = input($key, $max);
    if ($v === "") {
        throw new \DomainException("Συμπληρώστε το πεδίο " . $key . ".");
    }
    return $v;
}
function email(string $v): string
{
    $v = mb_strtolower(trim($v));
    if (!filter_var($v, FILTER_VALIDATE_EMAIL) || strlen($v) > 190) {
        throw new \DomainException("Μη έγκυρο email.");
    }
    return $v;
}
function validDate(string $v, bool $optional = false): ?string
{
    if ($optional && $v === "") {
        return null;
    }
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/D', $v, $parts)) {
        $v = $parts[3].'-'.$parts[2].'-'.$parts[1];
    }
    $d = \DateTimeImmutable::createFromFormat("!Y-m-d", $v);
    if (!$d || $d->format("Y-m-d") !== $v) {
        throw new \DomainException("Μη έγκυρη ημερομηνία.");
    }
    return $v;
}
function cents(string $v, bool $nullable = false): ?int
{
    if ($v === "" && $nullable) {
        return null;
    }
    // Greek grouped currency is unambiguous only with a decimal comma.
    // Do not strip arbitrary punctuation (1.23,45 must remain invalid).
    if (preg_match('/^\d{1,3}(?:\.\d{3})+,\d{1,2}$/D', $v)) {
        $v = str_replace(".", "", $v);
    }
    $v = str_replace(",", ".", $v);
    if (!preg_match('/^\d{1,17}(?:\.\d{1,2})?$/D', $v)) {
        throw new \DomainException(
            "Χρησιμοποιήστε μορφή 1.234,56 ή 1234.56, με έως δύο δεκαδικά.",
        );
    }
    [$a, $b] = array_pad(explode(".", $v, 2), 2, "");
    // Compare decimal strings before casting: SQL decimal(19,2) can exceed
    // signed BIGINT cents. Never multiply through a floating-point overflow.
    $digits = ltrim($a . str_pad($b, 2, "0"), "0") ?: "0";
    $limit = (string) PHP_INT_MAX;
    if (strlen($digits) > strlen($limit) ||
        (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
        throw new \DomainException("Το ποσό υπερβαίνει το ασφαλές όριο αποθήκευσης σε λεπτά.");
    }
    return (int) $digits;
}
function money(?int $v): string
{
    if ($v === null) {
        return "Άγνωστο";
    }
    // Keep the last cent exact even for large insured limits and INT_MIN.
    $digits = str_pad(ltrim((string) $v, "-"), 3, "0", STR_PAD_LEFT);
    $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', substr($digits, 0, -2));
    return ($v < 0 ? "-" : "") . $whole . "," . substr($digits, -2) . " €";
}
function amount(?int $v): string
{
    return $v === null ? "" : substr(money($v), 0, -strlen(" €"));
}
function flash(string $v): void
{
    $_SESSION["flash"] = $v;
}
function csrf(): string
{
    return '<input type="hidden" name="csrf" value="' .
        e($_SESSION["csrf"]) .
        '">';
}
function checkCsrf(): void
{
    if (
        !hash_equals($_SESSION["csrf"] ?? "", (string) ($_POST["csrf"] ?? ""))
    ) {
        throw new \DomainException("Η φόρμα έληξε. Ανανεώστε τη σελίδα.");
    }
}
function authenticatedActor(): ?array
{
    if (empty($_SESSION["user_id"])) {
        return null;
    }
    $u = one(
        "SELECT u.*,r.all_access,r.permissions,r.office_id role_office,r.name role_name FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.id=?",
        [$_SESSION["user_id"]],
    );
    if (
        !$u ||
        !$u["active"] ||
        (int) $u["session_version"] !== ($_SESSION["session_version"] ?? 0)
    ) {
        unset($_SESSION["user_id"]);
        return null;
    }
    return $u;
}
function currentUser(): ?array
{
    $actor = authenticatedActor();
    if (!$actor) {
        unset($_SESSION['workspace_test']);
        return null;
    }
    return workspaceEffectiveUser($actor);
}
function user(): array
{
    $u = currentUser();
    if (!$u) {
        redirect("login");
    }
    return $u;
}
function isPlatform(): bool
{
    return user()["kind"] === "platform";
}
function isPortal(): bool
{
    return user()["kind"] === "insured";
}
function officeId(): string
{
    $u = user();
    if (!$u["office_id"]) {
        throw new \DomainException("Δεν υπάρχει πεδίο γραφείου.");
    }
    return $u["office_id"];
}
function can(string $permission, ?array $u = null): bool
{
    $u ??= user();
    if (!$u["active"] || $u["kind"] === "insured") {
        return false;
    }
    if (
        $u["kind"] === "office" &&
        (!$u["office_id"] || $u["role_office"] !== $u["office_id"])
    ) {
        return false;
    }
    if ($u["kind"] === "platform" && $u["role_office"] !== null) {
        return false;
    }
    return (bool) $u["all_access"] ||
        in_array(
            $permission,
            json_decode($u["permissions"] ?? "[]", true) ?: [],
            true,
        );
}
function need(string $p): void
{
    if (!can($p)) {
        throw new \DomainException("Δεν έχετε δικαίωμα για αυτή την ενέργεια.");
    }
}
function catalog(): array
{
    $platform = [
        "overview" => ["view"],
        "analytics" => ["view", "export"],
        "offices" => ["view", "create", "edit"],
        "workspaces" => ["view", "test"],
        "users" => ["view", "create", "edit", "disable", "assign"],
        "roles" => ["view", "create", "edit", "delete"],
        "subscriptions" => ["view", "edit"],
        "orders" => ["view", "approve", "cancel"],
        "plans" => ["view", "edit"],
        "usage" => ["view"],
        "integrations" => ["view", "edit"],
        "jobs" => ["view", "run"],
        "audit" => ["view", "export"],
        "backups" => ["view", "create"],
        "settings" => ["view", "edit"],
        "announcements" => ["view", "edit"],
        "releases" => ["view", "create"],
    ];
    $office = [
        "overview" => ["view"],
        "customers" => ["view", "create", "edit", "export"],
        "policies" => ["view", "create", "edit", "export"],
        "renewals" => ["view"],
        "payments" => ["view", "create", "approve"],
        "coverage" => ["view", "edit"],
        "products" => ["view", "edit"],
        "needs" => ["view", "edit"],
        "analytics" => ["view", "export"],
        "imports" => ["view", "run", "configure"],
        "files" => ["view", "upload", "share"],
        "notes" => ["view", "create"],
        "mail" => ["view", "prepare", "send", "configure"],
        "portal" => ["view", "invite", "revoke"],
        "users" => ["view", "create", "edit", "disable", "assign"],
        "roles" => ["view", "create", "edit", "delete"],
        "integrations" => ["view", "edit"],
        "purchases" => ["view", "create"],
        "settings" => ["view", "edit"],
        "audit" => ["view"],
        "requests" => ["view", "create", "reply", "manage"],
        "tasks" => ["view", "create", "edit", "assign", "generate"],
    ];
    return isPlatform() ? $platform : $office;
}
function scoped(string $table, string $id): array
{
    if (
        !in_array(
            $table,
            [
                "customers",
                "policies",
                "payments",
                "documents",
                "requests",
                "needs",
                "products",
                "import_runs",
                "import_sources",
            ],
            true,
        )
    ) {
        throw new \LogicException("Unknown scope");
    }
    $r = one("SELECT * FROM " . $table . " WHERE id=? AND office_id=?", [
        $id,
        officeId(),
    ]);
    if (!$r) {
        throw new \DomainException("Η εγγραφή δεν είναι διαθέσιμη.");
    }
    if (isset($r["customer_id"])) {
        customerAccess($r["customer_id"]);
    } elseif ($table === "customers") {
        customerAccess($r["id"]);
    }
    return $r;
}
function customerAccess(string $id): void
{
    $u = user();
    if (
        !$u["office_id"] ||
        !one("SELECT id FROM customers WHERE id=? AND office_id=?", [
            $id,
            $u["office_id"],
        ])
    ) {
        throw new \DomainException("Μη διαθέσιμος φάκελος.");
    }
    if ($u["kind"] === "insured" && $u["customer_id"] !== $id) {
        throw new \DomainException("Μη διαθέσιμος φάκελος.");
    }
    if (
        $u["kind"] === "office" &&
        !$u["folders_all"] &&
        !one(
            "SELECT user_id FROM user_customers WHERE user_id=? AND customer_id=?",
            [$u["id"], $id],
        )
    ) {
        throw new \DomainException("Δεν έχετε πρόσβαση στον φάκελο.");
    }
}
function customerClause(string $column = "customer_id"): array
{
    $u = user();
    if ($u["kind"] === "insured") {
        return [" AND " . $column . "=?", [$u["customer_id"]]];
    }
    if (!$u["folders_all"]) {
        return [
            " AND " .
            $column .
            " IN (SELECT customer_id FROM user_customers WHERE user_id=?)",
            [$u["id"]],
        ];
    }
    return ["", []];
}
function audit(string $action, ?string $id = null, array $details = []): void
{
    $u = currentUser();
    $actor = authenticatedActor();
    if (!empty($_SESSION['workspace_test']) && $u && $actor) {
        $details['workspace_test'] = ['effective_user_id'=>$u['id'], 'kind'=>$u['kind'], 'mode'=>workspaceDemoMode()?'demo':'read_only'];
    }
    insert("audit_log", [
        "office_id" => $u["office_id"] ?? null,
        "actor_id" => $actor["id"] ?? null,
        "action" => $action,
        "entity_id" => $id,
        "details" => json_encode(
            $details,
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ),
        "created_at" => now(),
    ]);
}
function setting(
    string $key,
    string $scope = "platform",
    mixed $default = null,
): mixed {
    $r = one("SELECT value FROM settings WHERE scope_id=? AND name=?", [
        $scope,
        $key,
    ]);
    return $r ? json_decode($r["value"], true) : $default;
}
function setSetting(string $key, mixed $v, string $scope = "platform"): void
{
    q(
        "INSERT INTO settings(scope_id,name,value) VALUES(?,?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)",
        [
            $scope,
            $key,
            json_encode($v, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ],
    );
}
function storage(string $path = ""): string
{
    return rtrim(config()["storage_path"], "/") .
        ($path !== "" ? "/" . $path : "");
}
function ensureFolders(string $office): void
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $office)) {
        throw new \LogicException("Invalid office");
    }
    foreach (
        [
            "documents",
            "sources/incoming",
            "sources/processed",
            "sources/quarantine",
            "exports",
            "logs",
            "backups",
        ]
        as $d
    ) {
        $p = storage("offices/" . $office . "/" . $d);
        if (!is_dir($p) && !mkdir($p, 0700, true) && !is_dir($p)) {
            throw new \RuntimeException("Αδυναμία δημιουργίας φακέλου.");
        }
    }
}
function pageTitle(string $key): string
{
    return labels()[$key] ?? $key;
}
function labels(): array
{
    return [
        "overview" => "Επισκόπηση",
        "workspaces" => "Δοκιμή περιβαλλόντων",
        "analytics" => "Στατιστικά",
        "offices" => "Ασφαλιστικά γραφεία",
        "users" => "Χρήστες",
        "roles" => "Ρόλοι & δικαιώματα",
        "subscriptions" => "Συνδρομές & εισπράξεις",
        "plans" => "Πακέτα & εργαλεία",
        "usage" => "Υπόλοιπα & κατανάλωση",
        "integrations" => "Συνδέσεις & API",
        "jobs" => "Εργασίες & αποστολές",
        "audit" => "Καταγραφές & έλεγχοι",
        "backups" => "Αντίγραφα ασφαλείας",
        "settings" => "Ρυθμίσεις",
        "announcements" => "Ανακοινώσεις",
        "releases" => "Εκδόσεις",
        "customers" => "Πελατολόγιο",
        "policies" => "Συμβόλαια",
        "renewals" => "Ανανεώσεις",
        "payments" => "Πληρωμές",
        "coverage" => "Καλύψεις & ποσά",
        "products" => "Προϊόντα & χαρτοφυλάκιο",
        "needs" => "Έλεγχος αναγκών",
        "imports" => "Εισαγωγές & συγχρονισμοί",
        "files" => "Φάκελοι & έγγραφα",
        "mail" => "Επικοινωνία & email",
        "portal" => "Προσβάσεις ασφαλισμένων",
        "purchases" => "Συνδρομή & αγορές",
        "requests" => "Αιτήματα & επικοινωνία",
        "tasks" => "Εργασίες",
        "profile" => "Στοιχεία & προτιμήσεις",
        "acceptances" => "Ενημερώσεις & αποδοχές",
    ];
}
