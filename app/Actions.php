<?php
declare(strict_types=1);
namespace Talos;
/** All writes require POST + CSRF in the entry point, then permissions here. */
function action(string $a): never
{
    if (in_array($a, ['workspace-start','workspace-stop','workspace-demo-create'], true)) workspaceAction($a);
    workspaceGuardAction($a);
    if ($a === "commerce-save") commerceSave();
    if (str_starts_with($a, "wf-") || in_array($a, ["request-create", "request-reply"], true)) wfAction($a);
    $id = input("id", 32);
    $u = user();
    if ($u["kind"] === "office") {
        if (
            !$u["folders_all"] &&
            in_array(
                $a,
                [
                    "user-save",
                    "user-invite",
                    "folder-access",
                    "role-save",
                    "role-delete",
                ],
                true,
            )
        ) {
            throw new \DomainException(
                "Η διαχείριση χρηστών και ρόλων απαιτεί πλήρη πρόσβαση φακέλων.",
            );
        }
        $group = explode("-", $a)[0];
        $features = [
            "customer" => "customers",
            "note" => "customers",
            "policy" => "policies",
            "coverage" => "coverage",
            "payment" => "payments",
            "document" => "files",
            "portal" => "portal",
            "import" => "imports",
            "needs" => "needs",
            "product" => "products",
            "mail" => "mail",
            "request" => "requests",
        ];
        if (isset($features[$group])) {
            guardFeature($features[$group]);
        }
    }

    if (in_array($a, ["source-save", "source-check", "source-queue"], true)) {
        sourceAction($a);
    }
    if (in_array($a, ["import-preset-save", "import-files-queue"], true)) {
        presetAction($a);
    }
    if (
        in_array(
            $a,
            [
                "settings-section-save",
                "mail-settings-save",
                "mail-test",
                "mail-dispatch",
                "mail-run",
                "mail-reconcile",
                "office-owner-invite",
            ],
            true,
        )
    ) {
        settingsAction($a);
    }
    if (
        in_array(
            $a,
            [
                "bridge-office-save",
                "bridge-preset-import",
                "bridge-source-check",
                "bridge-source-queue",
            ],
            true,
        )
    ) {
        bridgeAdminAction($a);
    }
    if(in_array($a,['bluebyte-rule-save','wordpress-save','wordpress-grant-save','wordpress-test'],true))operationsAction($a);
    switch ($a) {
        case "office-save":
            need("offices.create");
            if (!isPlatform()) {
                throw new \DomainException("Απαιτείται πλατφόρμα.");
            }
            $name = required("name");
            $mail = email(required("email"));
            $owner = required("owner");
            $outbox = transaction(function () use ($name, $mail, $owner) {
                $oid = uid();
                $days = (int) platformPolicy("registration")["trial_days"];
                insert("offices", [
                    "id" => $oid,
                    "name" => $name,
                    "email" => $mail,
                    "status" => "active",
                    "subscription_end" => date(
                        "Y-m-d",
                        strtotime("+" . $days . " days"),
                    ),
                    "created_at" => now(),
                ]);
                $rid = uid();
                insert("roles", [
                    "id" => $rid,
                    "office_id" => $oid,
                    "name" => "Πλήρης διαχείριση γραφείου",
                    "all_access" => 1,
                    "permissions" => "[]",
                    "created_at" => now(),
                ]);
                $uid = uid();
                $account = [
                    "id" => $uid,
                    "office_id" => $oid,
                    "name" => $owner,
                    "email" => $mail,
                    "kind" => "office",
                    "role_id" => $rid,
                    "active" => 0,
                    "created_at" => now(),
                ];
                insert("users", $account);
                setSetting(
                    "entitlements",
                    ["features" => array_keys(officeCatalog())],
                    $oid,
                );
                ensureFolders($oid);
                $outbox = queueInvitationRecord($account);
                audit("office.created", $oid);
                return $outbox;
            });
            flash(
                "Το γραφείο δημιουργήθηκε. " .
                    deliverySummary(dispatchMessage($outbox)),
            );
            redirect("offices");
        case "office-update":
            need("offices.edit");
            if (!isPlatform()) {
                throw new \DomainException("Απαιτείται πλατφόρμα.");
            }
            $office = one("SELECT id FROM offices WHERE id=?", [$id]);
            if (!$office) {
                throw new \DomainException("Μη διαθέσιμο γραφείο.");
            }
            $status = input("status");
            if (!in_array($status, ["active", "suspended"], true)) {
                throw new \DomainException("Μη έγκυρη κατάσταση.");
            }
            $features = array_values(
                array_intersect(
                    (array) ($_POST["features"] ?? []),
                    array_keys(officeCatalog()),
                ),
            );
            transaction(function () use ($id, $status, $features) {
                update(
                    "offices",
                    [
                        "status" => $status,
                        "subscription_end" => validDate(
                            input("subscription_end"),
                            true,
                        ),
                    ],
                    $id,
                );
                $ent = setting("entitlements", $id, []);
                $ent["features"] = $features;
                setSetting("entitlements", $ent, $id);
                audit("office.entitlements", $id, ["features" => $features]);
            });
            redirect("offices", ["id" => $id]);
        case "role-save":
            need($id ? "roles.edit" : "roles.create");
            $name = required("name", 120);
            $all = isset($_POST["all_access"]);
            $perms = array_values(
                array_filter(
                    (array) ($_POST["permissions"] ?? []),
                    "is_string",
                ),
            );
            $allowed = [];
            foreach (catalog() as $k => $values) {
                foreach ($values as $v) {
                    $allowed[] = $k . "." . $v;
                }
            }
            if (array_diff($perms, $allowed)) {
                throw new \DomainException("Άγνωστα δικαιώματα.");
            }
            if ($all && !$u["all_access"]) {
                throw new \DomainException(
                    "Δεν μπορείτε να δώσετε πλήρη πρόσβαση.",
                );
            }
            foreach ($perms as $p) {
                if (!can($p)) {
                    throw new \DomainException(
                        "Δεν μπορείτε να παραχωρήσετε δικαίωμα που δεν έχετε.",
                    );
                }
            }
            transaction(function () use ($id, $name, $all, $perms, $u) {
                $old = $id ? roleInScope($id) : null;
                if ($old) {
                    assertManageRole($old);
                }
                if ($old && $old["all_access"] && !$all) {
                    lockAdmins();
                    if (
                        q(
                            "SELECT COUNT(*) FROM users WHERE role_id=? AND active=1",
                            [$id],
                        )->fetchColumn() > 0
                    ) {
                        throw new \DomainException(
                            "Μεταφέρετε πρώτα τους διαχειριστές σε άλλο πλήρη ρόλο.",
                        );
                    }
                }
                if ($old && $u["role_id"] === $id) {
                    throw new \DomainException(
                        "Ο ενεργός χρήστης δεν αλλάζει τον δικό του ρόλο.",
                    );
                }
                $data = [
                    "name" => $name,
                    "all_access" => $all ? 1 : 0,
                    "permissions" => json_encode(
                        array_unique($perms),
                        JSON_THROW_ON_ERROR,
                    ),
                ];
                if ($id) {
                    update("roles", $data, $id);
                } else {
                    insert(
                        "roles",
                        [
                            "id" => uid(),
                            "office_id" => $u["office_id"],
                            "created_at" => now(),
                        ] + $data,
                    );
                }
                audit("role.saved", $id ?: null);
            });
            redirect("roles");
        case "role-delete":
            need("roles.delete");
            transaction(function () use ($id) {
                assertManageRole(roleInScope($id));
                if (
                    q("SELECT COUNT(*) FROM users WHERE role_id=?", [
                        $id,
                    ])->fetchColumn()
                ) {
                    throw new \DomainException("Ο ρόλος χρησιμοποιείται.");
                }
                q("DELETE FROM roles WHERE id=?", [$id]);
                audit("role.deleted", $id);
            });
            redirect("roles");
        case "user-save":
            need($id ? "users.edit" : "users.create");
            $name = required("name");
            $mail = email(required("email"));
            $rid = required("role_id", 32);
            $role = roleInScope($rid);
            $old = $id ? managedUser($id) : null;
            if (!$old || $old["role_id"] !== $rid) {
                need("users.assign");
                if ($role["all_access"] && !$u["all_access"]) {
                    throw new \DomainException("Μη επιτρεπόμενη ανάθεση.");
                }
                foreach (json_decode($role["permissions"], true) as $p) {
                    if (!can($p)) {
                        throw new \DomainException(
                            "Ο ρόλος υπερβαίνει τα δικαιώματά σας.",
                        );
                    }
                }
            }
            $active = $old ? (isset($_POST["active"]) ? 1 : 0) : 0;
            if ($old && (int) $old["active"] !== $active) {
                need("users.disable");
            }
            transaction(function () use (
                $id,
                $name,
                $mail,
                $rid,
                $old,
                $active,
                $u,
            ) {
                lockAdmins();
                if ($old) {
                    if (
                        $id === $u["id"] &&
                        (!$active || $rid !== $old["role_id"])
                    ) {
                        throw new \DomainException(
                            "Ο ενεργός χρήστης δεν ανακαλεί τη δική του πρόσβαση.",
                        );
                    }
                    protectLastAdmin($old, $active, $rid);
                    update(
                        "users",
                        [
                            "name" => $name,
                            "email" => $mail,
                            "role_id" => $rid,
                            "active" => $active,
                            "session_version" =>
                                (int) $old["session_version"] + 1,
                        ],
                        $id,
                    );
                } else {
                    insert("users", [
                        "id" => uid(),
                        "office_id" => $u["office_id"],
                        "role_id" => $rid,
                        "name" => $name,
                        "email" => $mail,
                        "kind" => $u["kind"],
                        "active" => 0,
                        "created_at" => now(),
                    ]);
                }
                audit("user.saved", $id ?: null);
            });
            redirect("users");
        case "user-invite":
            need("users.create");
            $target = managedUser($id);
            $delivery = inviteUser($target["id"]);
            flash(deliverySummary($delivery));
            redirect("users");
        case "folder-access":
            need("users.edit");
            need("users.assign");
            if (isPlatform()) {
                throw new \DomainException(
                    "Η πρόσβαση φακέλων ανήκει στο γραφείο.",
                );
            }
            $target = managedUser($id);
            if ($target["id"] === $u["id"]) {
                throw new \DomainException("Χρησιμοποιήστε άλλο διαχειριστή.");
            }
            $cids = (array) ($_POST["customers"] ?? []);
            foreach ($cids as $cid) {
                scoped("customers", (string) $cid);
            }
            transaction(function () use ($id, $cids) {
                q("DELETE FROM user_customers WHERE user_id=?", [$id]);
                foreach (array_unique($cids) as $cid) {
                    insert("user_customers", [
                        "user_id" => $id,
                        "customer_id" => $cid,
                    ]);
                }
                update(
                    "users",
                    ["folders_all" => isset($_POST["folders_all"]) ? 1 : 0],
                    $id,
                );
                audit("user.folders", $id);
            });
            redirect("users");
        case "customer-save":
            need($id ? "customers.edit" : "customers.create");
            if ($id) {
                scoped("customers", $id);
            }
            wfCrmGuard("customer", $id ? scoped("customers", $id) : null);
            $name = required("name");
            $mail = input("email", 190);
            if ($mail !== "") {
                $mail = email($mail);
            }
            $data = [
                "name" => $name,
                "email" => $mail ?: null,
                "phone" => input("phone", 80) ?: null,
                "mobile" => input("mobile", 80) ?: null,
                "city" => input("city", 120) ?: null,
                "address" => input("address", 1000) ?: null,
                "channel" => in_array(
                    input("channel"),
                    ["email", "phone", "sms"],
                    true,
                )
                    ? input("channel")
                    : "email",
                "communication_consent" => isset($_POST["consent"]) ? 1 : 0,
                "registered_on" => validDate(input("registered_on"), true),
                "updated_at" => now(),
            ];
            if ($id) {
                update("customers", $data, $id);
            } else {
                $id = uid();
                insert(
                    "customers",
                    [
                        "id" => $id,
                        "office_id" => officeId(),
                        "created_at" => now(),
                    ] + $data,
                );
                if (!$u["folders_all"]) {
                    insert("user_customers", [
                        "user_id" => $u["id"],
                        "customer_id" => $id,
                    ]);
                }
            }
            audit("customer.saved", $id);
            flash("Τα στοιχεία αποθηκεύτηκαν.");
            redirect("customer", ["id" => $id]);
        case "note-save":
            need("notes.create");
            scoped("customers", $id);
            insert("notes", [
                "id" => uid(),
                "office_id" => officeId(),
                "customer_id" => $id,
                "user_id" => $u["id"],
                "body" => required("body", 5000),
                "created_at" => now(),
            ]);
            audit("note.created", $id);
            redirect("customer", ["id" => $id]);
        case "policy-save":
            need($id ? "policies.edit" : "policies.create");
            $old = $id ? scoped("policies", $id) : null;
            wfCrmGuard("policy", $old);
            $cid = required("customer_id", 32);
            scoped("customers", $cid);
            if ($old && $old["customer_id"] !== $cid) {
                throw new \DomainException(
                    "Αλλαγή πελάτη απαιτεί ελεγχόμενη μεταφορά.",
                );
            }
            $status = input("management", 30);
            if (
                !in_array(
                    $status,
                    ["review", "active", "renewal", "cancelled"],
                    true,
                )
            ) {
                throw new \DomainException("Μη έγκυρη κατάσταση.");
            }
            $data = [
                "customer_id" => $cid,
                "number" => required("number", 150),
                "title" => required("title"),
                "description" => input("description"),
                "insurer" => input("insurer", 150),
                "branch" => input("branch", 100),
                "starts_on" => validDate(input("starts_on"), true),
                "expires_on" => validDate(required("expires_on")),
                "gross_cents" => cents(input("gross"), true),
                "net_cents" => cents(input("net"), true),
                "commission_bps" =>
                    input("commission") === ""
                        ? null
                        : cents(input("commission")),
                "management" => $status,
                "updated_at" => now(),
            ];
            if (
                $data["commission_bps"] !== null &&
                $data["commission_bps"] > 10000
            ) {
                throw new \DomainException("Ποσοστό έως 100%.");
            }
            if ($id) {
                update("policies", $data, $id);
            } else {
                $id = uid();
                insert(
                    "policies",
                    [
                        "id" => $id,
                        "office_id" => officeId(),
                        "created_at" => now(),
                    ] + $data,
                );
            }
            audit("policy.saved", $id);
            flash("Το συμβόλαιο αποθηκεύτηκε.");
            redirect("policy", ["id" => $id]);
        case "coverage-save":
            need("coverage.edit");
            scoped("policies", $id);
            insert("coverages", [
                "id" => uid(),
                "policy_id" => $id,
                "label" => required("label"),
                "sum_cents" => cents(input("sum"), true),
                "deductible" => input("deductible", 200),
                "terms" => input("terms"),
            ]);
            audit("coverage.created", $id);
            redirect("policy", ["id" => $id]);
        case "payment-create":
            need("payments.create");
            $cid = required("customer_id", 32);
            scoped("customers", $cid);
            $pid = input("policy_id", 32) ?: null;
            if ($pid && scoped("policies", $pid)["customer_id"] !== $cid) {
                throw new \DomainException("Λάθος συσχέτιση συμβολαίου.");
            }
            $value = cents(required("amount"));
            if ($value <= 0) {
                throw new \DomainException("Απαιτείται θετικό ποσό.");
            }
            $id = uid();
            insert("payments", [
                "id" => $id,
                "office_id" => officeId(),
                "customer_id" => $cid,
                "policy_id" => $pid,
                "amount_cents" => $value,
                "due_on" => validDate(required("due_on")),
                "created_at" => now(),
            ]);
            audit("payment.requested", $id);
            redirect("payments");
        case "payment-report":
            if (!isPortal()) {
                need("payments.create");
            }
            $r = scoped("payments", $id);
            if (
                !in_array(
                    $r["status"],
                    ["pending", "rejected", "partial"],
                    true,
                )
            ) {
                throw new \DomainException("Η δήλωση έχει ήδη καταχωριστεί.");
            }
            $value = cents(required("amount"));
            if ($value <= 0) {
                throw new \DomainException("Μη έγκυρο ποσό.");
            }
            $date = validDate(required("reported_on"));
            if ($date > today()) {
                throw new \DomainException(
                    "Η πληρωμή δεν μπορεί να είναι μελλοντική.",
                );
            }
            $doc = saveUpload($r["customer_id"], $r["policy_id"], "receipt");
            update(
                "payments",
                [
                    "status" => "reported",
                    "reported_cents" => $value,
                    "reported_on" => $date,
                    "method" => input("method", 30),
                    "reference" => input("reference", 190),
                    "document_id" => $doc,
                ],
                $id,
            );
            audit("payment.reported", $id);
            flash('Η δήλωση πληρωμής υποβλήθηκε για έλεγχο από το γραφείο.');
            redirect("payments");
        case "payment-review":
            need("payments.approve");
            transaction(function () use ($id, $u) {
                $r = scoped("payments", $id);
                $r = one("SELECT * FROM payments WHERE id=? FOR UPDATE", [$id]);
                if ($r["status"] === "paid") {
                    throw new \DomainException("Έχει ήδη επιβεβαιωθεί.");
                }
                if (input("decision") === "reject") {
                    update(
                        "payments",
                        ["status" => "rejected", "reviewed_by" => $u["id"]],
                        $id,
                    );
                    audit("payment.rejected", $id);
                    return;
                }
                $value = cents(required("received"));
                if (
                    $value <= 0 ||
                    $value >
                        (int) $r["amount_cents"] - (int) $r["received_cents"]
                ) {
                    throw new \DomainException(
                        "Η είσπραξη πρέπει να είναι θετική και έως το υπόλοιπο του αιτήματος.",
                    );
                }
                $date = validDate(required("received_on"));
                if ($date > today()) {
                    throw new \DomainException(
                        "Μελλοντική είσπραξη δεν επιβεβαιώνεται.",
                    );
                }
                $ref = required("reference", 190);
                insert("payment_entries", [
                    "id" => uid(),
                    "office_id" => officeId(),
                    "payment_id" => $id,
                    "amount_cents" => $value,
                    "received_on" => $date,
                    "reference" => $ref,
                    "document_id" => $r["document_id"],
                    "confirmed_by" => $u["id"],
                    "created_at" => now(),
                ]);
                $received = (int) $r["received_cents"] + $value;
                update(
                    "payments",
                    [
                        "status" =>
                            $received === (int) $r["amount_cents"]
                                ? "paid"
                                : "partial",
                        "received_cents" => $received,
                        "reported_cents" => null,
                        "received_on" => $date,
                        "reference" => $ref,
                        "reviewed_by" => $u["id"],
                    ],
                    $id,
                );
                audit("payment.confirmed", $id, ["amount_cents" => $value]);
            });
            redirect("payments");
        case "document-upload":
            need("files.upload");
            $cid = required("customer_id", 32);
            saveUpload($cid, input("policy_id", 32) ?: null);
            redirect("files");
        case "document-share":
            need("files.share");
            $d = scoped("documents", $id);
            update("documents", ["shared" => $d["shared"] ? 0 : 1], $id);
            audit("document.share", $id, ["shared" => !$d["shared"]]);
            redirect("files");
        case "portal-invite":
            need("portal.invite");
            $c = scoped("customers", $id);
            $mail = email($c["email"] ?? "");
            $target = one(
                "SELECT * FROM users WHERE customer_id=? AND office_id=?",
                [$id, officeId()],
            );
            if ($target && $target["active"]) {
                throw new \DomainException(
                    "Η πρόσβαση είναι ενεργή. Ανακαλέστε την πριν από επανέκδοση.",
                );
            }
            if (!$target) {
                $target = [
                    "id" => uid(),
                    "office_id" => officeId(),
                    "customer_id" => $id,
                    "name" => $c["name"],
                    "email" => $mail,
                    "kind" => "insured",
                    "active" => 0,
                    "created_at" => now(),
                ];
                insert("users", $target);
            } elseif ($target["email"] !== $mail) {
                update("users", ["email" => $mail], $target["id"]);
            }
            $delivery = inviteUser($target["id"]);
            flash(deliverySummary($delivery));
            redirect("portal");
        case "portal-revoke":
            need("portal.revoke");
            $c = scoped("customers", $id);
            transaction(function () use ($id) {
                $target = one(
                    "SELECT * FROM users WHERE customer_id=? AND office_id=? FOR UPDATE",
                    [$id, officeId()],
                );
                if ($target) {
                    q(
                        "UPDATE users SET active=0,session_version=session_version+1 WHERE id=?",
                        [$target["id"]],
                    );
                    q(
                        "UPDATE invitations SET revoked_at=? WHERE user_id=? AND revoked_at IS NULL",
                        [now(), $target["id"]],
                    );
                }
                audit("portal.revoked", $id);
            });
            redirect("portal");
        case "plan-save":
            need("plans.edit");
            if (!isPlatform()) {
                throw new \DomainException("Απαιτείται πλατφόρμα.");
            }
            $features = array_intersect(
                (array) ($_POST["features"] ?? []),
                array_keys(officeCatalog()),
            );
            $data = [
                "name" => required("name", 100),
                "monthly_cents" => cents(required("monthly")),
                "annual_cents" => cents(required("annual")),
                "features" => json_encode(array_values($features)),
                "active" => isset($_POST["active"]) ? 1 : 0,
            ];
            if ($id) {
                q("UPDATE plans SET version=version+1 WHERE id=?", [$id]);
                update("plans", $data, $id);
            } else {
                insert("plans", ["id" => uid()] + $data);
            }
            audit("plan.saved", $id ?: null);
            redirect("plans");
        case "order-create":
            need("purchases.create");
            $kind = input("kind");
            $plan = null;
            $snapshot = null;
            $cycle = null;
            if ($kind === "plan") {
                $plan = one("SELECT * FROM plans WHERE id=? AND active=1", [
                    required("plan_id", 32),
                ]);
                if (!$plan) {
                    throw new \DomainException(
                        "Το πακέτο δεν είναι διαθέσιμο.",
                    );
                }
                $cycle = input("cycle") === "annual" ? "annual" : "monthly";
                $value =
                    (int) $plan[
                        $cycle === "annual" ? "annual_cents" : "monthly_cents"
                    ];
                $qty = 1;
                $label = $plan["name"] . " · " . $cycle;
                $snapshot = json_encode([
                    "features" => json_decode($plan["features"], true),
                    "version" => $plan["version"],
                    "period_amount_cents" => $value,
                    "billing_cycle" => $cycle,
                ]);
            } elseif (in_array($kind, ["sms", "ai"], true)) {
                guardFeature("purchases");
                $tariff = setting("tariff_" . $kind, "platform");
                if (!$tariff || !$tariff["enabled"]) {
                    throw new \DomainException(
                        "Δεν έχει ενεργοποιηθεί τιμοκατάλογος.",
                    );
                }
                $qty = (int) $tariff["quantity"];
                $value = (int) $tariff["amount_cents"];
                $label = $qty . " " . $kind;
            } else {
                throw new \DomainException("Μη διαθέσιμη υπηρεσία.");
            }
            $id = uid();
            insert("orders", [
                "id" => $id,
                "office_id" => officeId(),
                "kind" => $kind,
                "label" => $label,
                "amount_cents" => $value,
                "quantity" => $qty,
                "plan_id" => $plan["id"] ?? null,
                "cycle" => $cycle,
                "plan_snapshot" => $snapshot,
                "created_at" => now(),
            ]);
            audit("order.created", $id);
            redirect("purchases");
        case "order-confirm":
            confirmOrder($id, required("reference", 190));
            redirect("subscriptions");
        case "order-cancel":
            need("orders.cancel");
            if (!isPlatform()) {
                throw new \DomainException("Μη επιτρεπόμενη ενέργεια.");
            }
            q("UPDATE orders SET status=? WHERE id=? AND status=?", [
                "cancelled",
                $id,
                "pending",
            ]);
            audit("order.cancelled", $id);
            redirect("subscriptions");
        case "import-preview":
            need("imports.run");
            guardFeature("imports");
            $f = $_FILES["file"] ?? null;
            if (
                !$f ||
                $f["error"] !== UPLOAD_ERR_OK ||
                $f["size"] > 20 * 1024 * 1024
            ) {
                throw new \DomainException(
                    "Επιλέξτε TALOS JSON ή ZIP έως 20 MB.",
                );
            }
            $payload = sourcePayload(
                $f["tmp_name"],
                $f["name"],
                sourceDirectory(officeId()),
                false,
            );
            try {
                if (filesize($payload["path"]) > 20 * 1024 * 1024) {
                    throw new \DomainException(
                        "Το αποσυμπιεσμένο TALOS JSON υπερβαίνει τα 20 MB.",
                    );
                }
                $run = previewImport(file_get_contents($payload["path"]));
            } finally {
                if ($payload["temporary"] && is_file($payload["path"])) {
                    unlink($payload["path"]);
                }
            }
            redirect("imports", ["id" => $run]);
        case "import-apply":
            guardFeature("imports");
            applyImport($id);
            redirect("imports");
        case "needs-save":
            need("needs.edit");
            if($id)scoped('needs',$id);
            $cid=required('customer_id',32);scoped('customers',$cid);
            $status=input('status',20)?:'open';
            if(!in_array($status,['open','in_progress','closed'],true))throw new \DomainException('Μη έγκυρη κατάσταση ανάγκης.');
            $data=['customer_id'=>$cid,'finding'=>required('finding'),'next_action'=>input('next_action'),'due_on'=>validDate(input('due_on'),true),'status'=>$status];
            if($id)update('needs',$data,$id);else insert('needs',['id'=>uid(),'office_id'=>officeId(),'created_at'=>now()]+$data);
            audit('needs.saved',$id?:$cid);redirect('needs');
        case "product-save":
            need("products.edit");
            if($id)scoped('products',$id);
            $data=['name'=>required('name'),'insurer'=>input('insurer',150),'branch'=>input('branch',100),'description'=>input('description')];
            if($id)update('products',$data,$id);else insert('products',['id'=>uid(),'office_id'=>officeId(),'created_at'=>now()]+$data);
            audit('product.saved',$id?:null);redirect('products');
        case "request-create":
            if (!isPortal()) {
                throw new \DomainException("Απαιτείται πύλη ασφαλισμένου.");
            }
            insert("requests", [
                "id" => uid(),
                "office_id" => officeId(),
                "customer_id" => $u["customer_id"],
                "topic" => required("topic", 100),
                "body" => required("body"),
                "status" => "open",
                "created_at" => now(),
                "updated_at" => now(),
            ]);
            audit("request.created");
            flash('Το αίτημά σας καταχωρίστηκε. Θα δείτε την απάντηση του γραφείου εδώ.');
            redirect("requests");
        case "request-reply":
            need("requests.reply");
            scoped("requests", $id);
            update(
                "requests",
                [
                    "reply" => required("reply"),
                    "status" => "answered",
                    "updated_at" => now(),
                ],
                $id,
            );
            audit("request.answered", $id);
            redirect("requests");
        case "mail-create":
            need("mail.prepare");
            $c = scoped("customers", required("customer_id", 32));
            if (
                !$c["communication_consent"] &&
                input("purpose") === "marketing"
            ) {
                throw new \DomainException(
                    "Δεν υπάρχει αποδοχή για προωθητική επικοινωνία.",
                );
            }
            enqueue(
                email($c["email"] ?? ""),
                required("subject", 190),
                required("body"),
                officeId(),
            );
            audit("mail.queued", $c["id"]);
            redirect("mail");
        case "announcement-save":
            need("announcements.edit");
            if (!isPlatform()) {
                throw new \DomainException("Απαιτείται πλατφόρμα.");
            }
            insert("announcements", [
                "id" => uid(),
                "title" => required("title"),
                "body" => required("body"),
                "published" => isset($_POST["published"]) ? 1 : 0,
                "expires_on" => validDate(input("expires_on"), true),
                "created_at" => now(),
            ]);
            redirect("announcements");
        case "settings-save":
            need("settings.edit");
            $scope = $u["office_id"] ?? "platform";
            setSetting(
                "identity",
                [
                    "name" => required("name"),
                    "support_email" => email(required("support_email")),
                    "banks" => input("banks", 4000),
                    "terms" => input("terms", 5000),
                    "terms_version" => input("terms_version", 80),
                ],
                $scope,
            );
            audit("settings.saved");
            redirect("settings");
        case "tariff-save":
            need("plans.edit");
            $kind = input("kind");
            if (!isPlatform() || !in_array($kind, ["sms", "ai"], true)) {
                throw new \DomainException("Μη επιτρεπόμενη ενέργεια.");
            }
            $qty = (int) input("quantity");
            if ($qty < 1 || $qty > 10000000) {
                throw new \DomainException("Μη έγκυρη ποσότητα.");
            }
            setSetting("tariff_" . $kind, [
                "quantity" => $qty,
                "amount_cents" => cents(required("amount")),
                "enabled" => isset($_POST["enabled"]),
            ]);
            redirect("plans");
        case "integration-save":
            need("integrations.edit");
            setSetting(
                "integration_preferences",
                [
                    "wordpress_url" => input("wordpress_url", 500),
                    "source_url" => input("source_url", 500),
                ],
                $u["office_id"] ?? "platform",
            );
            audit("integration.preferences");
            flash(
                "Αποθηκεύτηκαν προτιμήσεις. Η αποθήκευση URL δεν εκτελεί αποστολή ή αυτόματο συγχρονισμό.",
            );
            redirect("integrations");
        case "profile-save":
            if (!isPortal()) {
                throw new \DomainException("Απαιτείται ασφαλισμένος.");
            }
            update(
                "customers",
                [
                    "channel" => in_array(
                        input("channel"),
                        ["email", "phone", "sms"],
                        true,
                    )
                        ? input("channel")
                        : "email",
                    "communication_consent" => isset($_POST["consent"]) ? 1 : 0,
                    "updated_at" => now(),
                ],
                $u["customer_id"],
            );
            audit("profile.preferences");
            flash('Οι προτιμήσεις επικοινωνίας αποθηκεύτηκαν.');
            redirect("profile");
        case "acceptance-save":
            if (!isPortal()) {
                throw new \DomainException("Απαιτείται ασφαλισμένος.");
            }
            $v = setting("identity", officeId(), []);
            if (empty($v["terms"]) || empty($v["terms_version"])) {
                throw new \DomainException(
                    "Δεν υπάρχει δημοσιευμένη ενημέρωση.",
                );
            }
            q(
                "INSERT IGNORE INTO acceptances(id,customer_id,document_key,version,accepted_at) VALUES(?,?,?,?,?)",
                [
                    uid(),
                    $u["customer_id"],
                    "office_information",
                    $v["terms_version"],
                    now(),
                ],
            );
            audit("information.accepted");
            flash('Καταγράφηκε η παραλαβή της ενημέρωσης του γραφείου.');
            redirect("acceptances");
        default:
            throw new \DomainException("Άγνωστη ενέργεια.");
    }
}
function officeCatalog(): array
{
    return array_fill_keys(
        [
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
        ],
        true,
    );
}
function roleInScope(string $id): array
{
    $r = one("SELECT * FROM roles WHERE id=? AND office_id <=> ?", [
        $id,
        user()["office_id"],
    ]);
    if (!$r) {
        throw new \DomainException("Μη διαθέσιμος ρόλος.");
    }
    return $r;
}
function managedUser(string $id): array
{
    $u = one("SELECT * FROM users WHERE id=? AND office_id <=> ? AND kind=?", [
        $id,
        user()["office_id"],
        user()["kind"],
    ]);
    if (!$u) {
        throw new \DomainException("Μη διαθέσιμος χρήστης.");
    }
    assertManageRole(roleInScope($u["role_id"]));
    return $u;
}
function lockAdmins(): void
{
    q("SELECT id FROM users WHERE office_id <=> ? AND kind=? FOR UPDATE", [
        user()["office_id"],
        user()["kind"],
    ])->fetchAll();
}
function protectLastAdmin(array $old, int $active, string $role): void
{
    $r = roleInScope($role);
    if ($active && $r["all_access"]) {
        return;
    }
    $oldRole = roleInScope($old["role_id"]);
    if (!$old["active"] || !$oldRole["all_access"]) {
        return;
    }
    $count = q(
        "SELECT COUNT(*) FROM users u JOIN roles r ON r.id=u.role_id WHERE u.office_id <=> ? AND u.kind=? AND u.active=1 AND r.all_access=1",
        [user()["office_id"], user()["kind"]],
    )->fetchColumn();
    if ($count <= 1) {
        throw new \DomainException(
            "Πρέπει να παραμείνει ενεργός πλήρης διαχειριστής.",
        );
    }
}

/** A limited user manager cannot reset or edit a more privileged account. */
function assertManageRole(array $role): void
{
    if (user()["all_access"]) {
        return;
    }
    if ($role["all_access"]) {
        throw new \DomainException("Ο ρόλος υπερβαίνει τα δικαιώματά σας.");
    }
    foreach (json_decode($role["permissions"], true) ?: [] as $p) {
        if (!can($p)) {
            throw new \DomainException("Ο ρόλος υπερβαίνει τα δικαιώματά σας.");
        }
    }
}
