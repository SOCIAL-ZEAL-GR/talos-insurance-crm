<?php
// This file is CLI-only and refuses production. No real records are included.
declare(strict_types=1);
if (PHP_SAPI !== "cli" || getenv("TALOS_ALLOW_TESTS") !== "1") {
    exit(1);
}
require __DIR__ . "/../app/bootstrap.php";
use function Talos\{config, insert, uid, now, setSetting, ensureFolders};
if (config()["environment"] !== "development") {
    exit(1);
}
$pass = password_hash(getenv("TALOS_TEST_PASSWORD"), PASSWORD_DEFAULT);
$ids = [];
foreach (["A", "B"] as $letter) {
    $o = uid();
    insert("offices", [
        "id" => $o,
        "name" => "Γραφείο δοκιμής " . $letter,
        "email" => "office" . strtolower($letter) . "@example.test",
        "created_at" => now(),
    ]);
    $role = uid();
    insert("roles", [
        "id" => $role,
        "office_id" => $o,
        "name" => "Διαχειριστής γραφείου",
        "all_access" => 1,
        "permissions" => "[]",
        "created_at" => now(),
    ]);
    $u = uid();
    insert("users", [
        "id" => $u,
        "office_id" => $o,
        "role_id" => $role,
        "name" => "Office " . $letter,
        "email" => "office" . strtolower($letter) . "@example.test",
        "password_hash" => $pass,
        "kind" => "office",
        "active" => 1,
        "created_at" => now(),
    ]);
    $c = uid();
    insert("customers", [
        "id" => $c,
        "office_id" => $o,
        "name" => "Συνθετικός πελάτης " . $letter,
        "email" => "insured" . strtolower($letter) . "@example.test",
        "registered_on" => date("Y-m-d"),
        "created_at" => now(),
        "updated_at" => now(),
    ]);
    $p = uid();
    insert("policies", [
        "id" => $p,
        "office_id" => $o,
        "customer_id" => $c,
        "number" => "TEST-" . $letter,
        "title" => "Αυτοκίνητο " . $letter,
        "branch" => "Αυτοκίνητο",
        "insurer" => "Δοκιμαστική",
        "starts_on" => date("Y-m-01"),
        "expires_on" => date("Y-m-d", strtotime("+10 days")),
        "gross_cents" => 24000,
        "net_cents" => 20000,
        "commission_bps" => 1000,
        "created_at" => now(),
        "updated_at" => now(),
    ]);
    ensureFolders($o);
    setSetting(
        "entitlements",
        ["features" => array_keys(Talos\officeCatalog())],
        $o,
    );
    $ids[$letter] = [
        "office" => $o,
        "user" => $u,
        "role" => $role,
        "customer" => $c,
        "policy" => $p,
    ];
}
$restricted = uid();
insert("roles", [
    "id" => $restricted,
    "office_id" => $ids["A"]["office"],
    "name" => "Ανάγνωση πελατών",
    "all_access" => 0,
    "permissions" => json_encode([
        "overview.view",
        "customers.view",
        "policies.view",
        "files.view",
    ]),
    "created_at" => now(),
]);
$u = uid();
insert("users", [
    "id" => $u,
    "office_id" => $ids["A"]["office"],
    "role_id" => $restricted,
    "name" => "Reader",
    "email" => "reader@example.test",
    "password_hash" => $pass,
    "kind" => "office",
    "active" => 1,
    "folders_all" => 0,
    "created_at" => now(),
]);
insert("user_customers", [
    "user_id" => $u,
    "customer_id" => $ids["A"]["customer"],
]);
$ids["reader"] = $u;
echo json_encode($ids, JSON_THROW_ON_ERROR);
