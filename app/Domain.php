<?php
declare(strict_types=1);
namespace Talos;
/** Domain operations live here so UI, CLI and future APIs use the same rules. */
function login(string $mail, string $password): bool
{
    $mail = email($mail);
    $security = platformPolicy("security");
    $fingerprint = hash_hmac(
        "sha256",
        $mail . "|" . ($_SERVER["REMOTE_ADDR"] ?? "cli"),
        config()["app_key"],
    );
    $r = one("SELECT * FROM login_attempts WHERE fingerprint=?", [
        $fingerprint,
    ]);
    if ($r && $r["blocked_until"] && $r["blocked_until"] > now()) {
        throw new \DomainException(
            "Πολλές προσπάθειες. Δοκιμάστε σε 15 λεπτά.",
        );
    }
    $u = one("SELECT * FROM users WHERE email=?", [$mail]);
    if (
        !$u ||
        !$u["active"] ||
        !password_verify($password, $u["password_hash"] ?? '$2y$12$invalid')
    ) {
        $attempts =
            ($r && strtotime($r["updated_at"] . " UTC") > time() - 900
                ? (int) $r["attempts"]
                : 0) + 1;
        q(
            "INSERT INTO login_attempts(fingerprint,attempts,blocked_until,updated_at) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE attempts=VALUES(attempts),blocked_until=VALUES(blocked_until),updated_at=VALUES(updated_at)",
            [
                $fingerprint,
                $attempts,
                $attempts >= (int) $security["login_attempts"]
                    ? gmdate(
                        "Y-m-d H:i:s",
                        time() + (int) $security["block_minutes"] * 60,
                    )
                    : null,
                now(),
            ],
        );
        return false;
    }
    q("DELETE FROM login_attempts WHERE fingerprint=?", [$fingerprint]);
    session_regenerate_id(true);
    unset($_SESSION['workspace_test']);
    $_SESSION["user_id"] = $u["id"];
    $_SESSION["session_version"] = (int) $u["session_version"];
    $_SESSION["csrf"] = bin2hex(random_bytes(32));
    audit("login");
    return true;
}
function inviteUser(string $id): array
{
    $u = one("SELECT * FROM users WHERE id=?", [$id]);
    if (!$u || $u["office_id"] !== user()["office_id"]) {
        throw new \DomainException("Μη διαθέσιμος χρήστης.");
    }
    $outbox = transaction(function () use ($u) {
        $outbox = queueInvitationRecord($u);
        audit("invitation.created", $u["id"]);
        return $outbox;
    });
    return dispatchMessage($outbox);
}
function activate(string $token, string $password): void
{
    if (
        !preg_match('/^[a-f0-9]{64}$/D', $token) ||
        strlen($password) < (int) platformPolicy("security")["password_min"] ||
        strlen($password) > 200
    ) {
        throw new \DomainException(
            "Χρειάζεται έγκυρη πρόσκληση και κωδικός 12–200 χαρακτήρων.",
        );
    }
    transaction(function () use ($token, $password) {
        $i = one("SELECT * FROM invitations WHERE token_hash=? FOR UPDATE", [
            hash("sha256", $token),
        ]);
        if (
            !$i ||
            $i["used_at"] ||
            $i["revoked_at"] ||
            $i["expires_at"] < now()
        ) {
            throw new \DomainException(
                "Η πρόσκληση δεν είναι διαθέσιμη ή έληξε.",
            );
        }
        update(
            "users",
            [
                "password_hash" => password_hash($password, PASSWORD_DEFAULT),
                "active" => 1,
            ],
            $i["user_id"],
        );
        q("UPDATE users SET session_version=session_version+1 WHERE id=?", [
            $i["user_id"],
        ]);
        update("invitations", ["used_at" => now()], $i["id"]);
    });
}
function enqueue(
    string $to,
    string $subject,
    string $body,
    ?string $office = null,
): string {
    email($to);
    $id = uid();
    insert("outbox", [
        "id" => $id,
        "office_id" => $office,
        "recipient" => $to,
        "subject" => $subject,
        "body" => $body,
        "status" => "queued",
        "attempts" => 0,
        "created_at" => now(),
    ]);
    return $id;
}
function sendOutbox(int $limit = 25, ?string $office = null): array
{
    $result = [
        "submitted" => 0,
        "blocked" => 0,
        "failed" => 0,
        "unknown" => 0,
        "queued" => 0,
        "cancelled" => 0,
        "unchanged" => 0,
    ];
    $where = "status=?";
    $args = ["queued"];
    if ($office !== null) {
        $where .= " AND office_id=?";
        $args[] = $office;
    }
    foreach (
        rows(
            "SELECT id FROM outbox WHERE " .
                $where .
                " ORDER BY created_at LIMIT " .
                max(1, min(100, $limit)),
            $args,
        )
        as $r
    ) {
        $status = dispatchMessage($r["id"])["status"];
        $result[$status] = ($result[$status] ?? 0) + 1;
    }
    setSetting("mail_worker_heartbeat", ["at" => now(), "result" => $result]);
    return $result;
}
function wallet(string $office, string $kind): int
{
    return (int) q(
        "SELECT COALESCE(SUM(delta),0) FROM wallet_ledger WHERE office_id=? AND kind=?",
        [$office, $kind],
    )->fetchColumn();
}
function confirmOrder(string $id, string $reference): void
{
    need("orders.approve");
    if (!isPlatform()) {
        throw new \DomainException("Απαιτείται πλατφόρμα.");
    }
    transaction(function () use ($id, $reference) {
        $r = one("SELECT * FROM orders WHERE id=? FOR UPDATE", [$id]);
        if (!$r || $r["status"] !== "pending") {
            throw new \DomainException(
                "Η παραγγελία δεν αναμένει επιβεβαίωση.",
            );
        }
        $o = one("SELECT * FROM offices WHERE id=? FOR UPDATE", [
            $r["office_id"],
        ]);
        if (in_array($r["kind"], ["sms", "ai"], true)) {
            insert("wallet_ledger", [
                "id" => uid(),
                "office_id" => $r["office_id"],
                "kind" => $r["kind"],
                "delta" => $r["quantity"],
                "source_key" => "order:" . $id,
                "created_at" => now(),
            ]);
        }
        if ($r["kind"] === "plan") {
            $base = max(today(), $o["subscription_end"] ?? today());
            $end = addPeriod($base, $r["cycle"] === "annual" ? 12 : 1);
            update(
                "offices",
                [
                    "plan_id" => $r["plan_id"],
                    "subscription_end" => $end,
                    "status" => "active",
                ],
                $o["id"],
            );
            setSetting(
                "entitlements",
                json_decode($r["plan_snapshot"], true),
                $o["id"],
            );
        }
        update(
            "orders",
            ["status" => "paid", "paid_at" => now(), "reference" => $reference],
            $id,
        );
        audit("order.confirmed", $id, ["amount_cents" => $r["amount_cents"]]);
    });
}
function entitlements(): array
{
    return setting("entitlements", officeId(), ["features" => []]) ?: [
            "features" => [],
        ];
}
function enabled(string $feature): bool
{
    $o = one("SELECT * FROM offices WHERE id=?", [officeId()]);
    return $o &&
        $o["status"] === "active" &&
        (!$o["subscription_end"] ||
            date(
                "Y-m-d",
                strtotime(
                    $o["subscription_end"] .
                        " +" .
                        (int) platformPolicy("registration")["grace_days"] .
                        " days",
                ),
            ) >= today()) &&
        in_array($feature, entitlements()["features"] ?? [], true);
}
function guardFeature(string $feature): void
{
    if (!enabled($feature)) {
        throw new \DomainException(
            "Η λειτουργία δεν περιλαμβάνεται στην ενεργή συνδρομή του γραφείου.",
        );
    }
}
function saveUpload(
    string $customer,
    ?string $policy = null,
    string $category = "document",
): string {
    customerAccess($customer);
    if ($policy) {
        $p = scoped("policies", $policy);
        if ($p["customer_id"] !== $customer) {
            throw new \DomainException("Το συμβόλαιο ανήκει σε άλλο πελάτη.");
        }
    }
    $f = $_FILES["file"] ?? null;
    if (!$f || $f["error"] !== UPLOAD_ERR_OK || $f["size"] > 10 * 1024 * 1024) {
        throw new \DomainException("Επιλέξτε PDF, JPG ή PNG έως 10 MB.");
    }
    $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($f["tmp_name"]);
    $types = [
        "application/pdf" => "pdf",
        "image/jpeg" => "jpg",
        "image/png" => "png",
    ];
    if (!isset($types[$mime])) {
        throw new \DomainException("Μη επιτρεπόμενος τύπος αρχείου.");
    }
    $id = uid();
    $stored = $id . "." . $types[$mime];
    ensureFolders(officeId());
    $dest = storage("offices/" . officeId() . "/documents/" . $stored);
    if (!move_uploaded_file($f["tmp_name"], $dest)) {
        throw new \RuntimeException("Η μεταφόρτωση απέτυχε.");
    }
    chmod($dest, 0600);
    try {
        insert("documents", [
            "id" => $id,
            "office_id" => officeId(),
            "customer_id" => $customer,
            "policy_id" => $policy,
            "name" => mb_substr(basename($f["name"]), 0, 190),
            "stored_name" => $stored,
            "mime" => $mime,
            "bytes" => $f["size"],
            "shared" => isPortal() ? 1 : 0,
            "category" => $category,
            "uploaded_by" => user()["id"],
            "created_at" => now(),
        ]);
    } catch (\Throwable $e) {
        unlink($dest);
        throw $e;
    }
    audit("document.uploaded", $id);
    return $id;
}
function download(string $id): never
{
    $d = scoped("documents", $id);
    if (isPortal()) {
        if (!$d["shared"]) {
            throw new \DomainException("Το έγγραφο δεν είναι κοινοποιημένο.");
        }
    } else {
        need("files.view");
    }
    if (!preg_match('/^[a-f0-9]{32}\.(pdf|png|jpg)$/D', $d["stored_name"])) {
        throw new \RuntimeException("Μη έγκυρο αρχείο.");
    }
    $path = storage(
        "offices/" . officeId() . "/documents/" . $d["stored_name"],
    );
    if (!is_file($path)) {
        throw new \DomainException("Το αρχείο δεν είναι διαθέσιμο.");
    }
    audit("document.downloaded", $id);
    header("Content-Type: " . $d["mime"]);
    header(
        "Content-Disposition: attachment; filename*=UTF-8''" .
            rawurlencode($d["name"]),
    );
    header("Content-Length: " . filesize($path));
    readfile($path);
    exit();
}
function metricData(bool $platform, string $from, string $to): array
{
    $map = [];
    for (
        $d = new \DateTimeImmutable($from);
        $d->format("Y-m-d") <= $to;
        $d = $d->modify("+1 day")
    ) {
        $map[$d->format("Y-m-d")] = ["sales" => 0, "received" => 0];
    }
    if ($platform) {
        // Boundaries and grouping use the office timezone, including DST changes.
        $tz = new \DateTimeZone(date_default_timezone_get());
        $utc = new \DateTimeZone("UTC");
        $start = (new \DateTimeImmutable($from . " 00:00:00", $tz))
            ->setTimezone($utc)
            ->format("Y-m-d H:i:s");
        $end = (new \DateTimeImmutable($to . " 00:00:00", $tz))
            ->modify("+1 day")
            ->setTimezone($utc)
            ->format("Y-m-d H:i:s");
        foreach (
            rows(
                "SELECT created_at,paid_at,amount_cents,status FROM orders WHERE (created_at>=? AND created_at<?) OR (paid_at>=? AND paid_at<?)",
                [$start, $end, $start, $end],
            )
            as $r
        ) {
            $day = (new \DateTimeImmutable($r["created_at"], $utc))
                ->setTimezone($tz)
                ->format("Y-m-d");
            if ($r["status"] !== "cancelled" && isset($map[$day])) {
                $map[$day]["sales"] += (int) $r["amount_cents"];
            }
            if ($r["status"] === "paid" && $r["paid_at"]) {
                $day = (new \DateTimeImmutable($r["paid_at"], $utc))
                    ->setTimezone($tz)
                    ->format("Y-m-d");
                if (isset($map[$day])) {
                    $map[$day]["received"] += (int) $r["amount_cents"];
                }
            }
        }
        return $map;
    } else {
        [$scope, $args] = customerClause();
        $a = rows(
            "SELECT starts_on d,SUM(gross_cents) total FROM policies WHERE office_id=? AND starts_on BETWEEN ? AND ?" .
                $scope .
                " GROUP BY starts_on",
            [officeId(), $from, $to, ...$args],
        );
        [$paymentScope, $paymentArgs] = customerClause("p.customer_id");
        $b = rows(
            "SELECT pe.received_on d,SUM(pe.amount_cents) total FROM payment_entries pe JOIN payments p ON p.id=pe.payment_id WHERE pe.office_id=? AND pe.received_on BETWEEN ? AND ?" .
                $paymentScope .
                " GROUP BY pe.received_on",
            [officeId(), $from, $to, ...$paymentArgs],
        );
    }
    foreach ($a as $r) {
        if (isset($map[$r["d"]])) {
            $map[$r["d"]]["sales"] = (int) $r["total"];
        }
    }
    foreach ($b as $r) {
        if (isset($map[$r["d"]])) {
            $map[$r["d"]]["received"] = (int) $r["total"];
        }
    }
    return $map;
}

/** Schedule only service email; one reminder per policy expiry and channel. */
function queueRenewalReminders(int $days = 10): int
{
    $count = 0;
    foreach (rows('SELECT id FROM offices WHERE status=?', ['active']) as $office) {
        if (workspaceIsDemoOffice($office['id'])) continue;
        $localNow = new \DateTimeImmutable('today', new \DateTimeZone(timezoneForScope($office['id'])));
        $officeToday = $localNow->format('Y-m-d');
        $target = $localNow->modify('+'.max(1, min(90, $days)).' days')->format('Y-m-d');
    foreach (
        rows(
            "SELECT p.*,c.name customer_name,c.email,c.channel,o.subscription_end,o.status office_status FROM policies p JOIN customers c ON c.id=p.customer_id JOIN offices o ON o.id=p.office_id WHERE p.office_id=? AND p.expires_on=? AND p.management<>?",
            [$office["id"], $target, "cancelled"],
        )
        as $p
    ) {
        if (
            !$p["email"] ||
            $p["channel"] !== "email" ||
            $p["office_status"] !== "active" ||
            ($p["subscription_end"] && $p["subscription_end"] < $officeToday)
        ) {
            continue;
        }
        $ent = setting("entitlements", $p["office_id"], []);
        if (!in_array("mail", $ent["features"] ?? [], true)) {
            continue;
        }
        $count += transaction(function () use ($p) {
            $s = q(
                "INSERT IGNORE INTO reminder_log(policy_id,expires_on,channel,created_at) VALUES(?,?,?,?)",
                [$p["id"], $p["expires_on"], "email", now()],
            );
            if (!$s->rowCount()) {
                return 0;
            }
            enqueue(
                $p["email"],
                "Υπενθύμιση λήξης συμβολαίου",
                "Το συμβόλαιο " .
                    $p["number"] .
                    " λήγει στις " .
                    uiDate($p["expires_on"]) .
                    ". Επικοινωνήστε με το ασφαλιστικό γραφείο για έλεγχο ανανέωσης. Η υπενθύμιση δεν επιβεβαιώνει ανανέωση.",
                $p["office_id"],
            );
            return 1;
        });
    }
    }
    return $count;
}

/** Clamp month ends: 31 January plus one month is the last day of February. */
function addPeriod(string $date, int $months): string
{
    $d = new \DateTimeImmutable($date);
    $target = $d
        ->modify("first day of this month")
        ->modify("+" . $months . " months");
    return $target
        ->setDate(
            (int) $target->format("Y"),
            (int) $target->format("m"),
            min((int) $d->format("d"), (int) $target->format("t")),
        )
        ->format("Y-m-d");
}
