<?php
declare(strict_types=1);
require __DIR__ . "/../app/bootstrap.php";
use function Talos\{
    config,
    one,
    q,
    setting,
    sourceDirectory,
    blueBytePrepareHistory,
    previewImportForOffice,
    applyImportForOffice,
    uid,
};
if (
    PHP_SAPI !== "cli" ||
    getenv("TALOS_ALLOW_TESTS") !== "1" ||
    config()["environment"] !== "development"
) {
    exit(2);
}
$oid = $argv[1];
$other = $argv[2];
$fixture = $argv[3];
$checks = [];
function testNative(string $label, bool $ok): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}
$raw = blueBytePrepareHistory($oid, $fixture, file_get_contents($fixture));
$v = json_decode($raw, true);
$run = previewImportForOffice($raw, $oid);
applyImportForOffice($run, $oid);
$source = one("SELECT * FROM import_sources WHERE office_id=? AND name=?", [
    $oid,
    "native-fixture",
]);
$prefix = $source["id"] . ":";
$c = one("SELECT * FROM customers WHERE office_id=? AND external_id=?", [
    $oid,
    $prefix . "1",
]);
$expired = one("SELECT * FROM customers WHERE office_id=? AND external_id=?", [
    $oid,
    $prefix . "2",
]);
$p = one("SELECT * FROM policies WHERE office_id=? AND external_id=?", [
    $oid,
    $prefix . "10",
]);
testNative(
    "native SQL adapter writes customers contracts and private history",
    !empty($c["id"]) &&
        !empty($expired["id"]) &&
        (int) q(
            "SELECT COUNT(*) FROM source_records WHERE office_id=? AND source_id=?",
            [$oid, $source["id"]],
        )->fetchColumn() === $v["bluebyte"]["history"]["records"],
);
testNative(
    "native verified past endorsement changes premium and coverage without future change",
    (int) $p["gross_cents"] === 12000 &&
        (int) $p["net_cents"] === 10000 &&
        (int) one("SELECT sum_cents FROM coverages WHERE policy_id=? AND label='Liability'", [
            $p["id"],
        ])["sum_cents"] === 20000000,
);
testNative(
    "missing source premium stays NULL rather than invented zero",
    one(
        "SELECT gross_cents FROM policies WHERE office_id=? AND external_id=?",
        [$oid, $prefix . "20"],
    )["gross_cents"] === null,
);
testNative(
    "large source coverage stored without truncation and negative zero normalized",
    (int) one("SELECT sum_cents FROM coverages WHERE policy_id=? AND label='LARGE'", [$p["id"]])["sum_cents"] === 12345678901234 &&
    (int) one("SELECT sum_cents FROM coverages WHERE policy_id=? AND label='ZERO'", [$p["id"]])["sum_cents"] === 0 &&
    one("SELECT sum_cents FROM coverages WHERE policy_id=? AND label='OVERFLOW'", [$p["id"]])["sum_cents"] === null
);
testNative(
    "unrepresentable source amount retained exactly in private history",
    (int) q("SELECT COUNT(*) FROM source_records WHERE office_id=? AND customer_id=? AND kind='coverage' AND data LIKE ?", [$oid,$c["id"],'%99999999999999999.99%'])->fetchColumn() === 1
);
testNative(
    "native secondary contacts remain usable",
    $c["email"] === "native1@example.test" && $c["mobile"] === "6941234567",
);
testNative(
    "bootstrap switches to automatic current or future admission",
    setting("bluebyte_contact_filter", $oid, [])["mode"] === "active_policy",
);
$again = previewImportForOffice($raw, $oid);
testNative(
    "native identical snapshot does not duplicate history",
    one("SELECT status FROM import_runs WHERE id=?", [$again])["status"] ===
        "identical",
);
testNative(
    "native history is tenant isolated",
    (int) q(
        "SELECT COUNT(*) FROM source_records WHERE office_id=? AND source_id=?",
        [$other, $source["id"]],
    )->fetchColumn() === 0,
);
$next = $v;
$next["generated_at"] = gmdate("Y-m-d\TH:i:s\Z", time() - 3600);
$next["customers"] = [$v["customers"][0]];
$next["policies"] = array_values(
    array_filter($v["policies"], fn($p) => $p["customer_external_id"] === "1"),
);
$next["coverages"] = array_values(
    array_filter($v["coverages"], fn($p) => $p["policy_external_id"] === "10"),
);
$newToken = uid();
$newPath = sourceDirectory($oid) . "/history-" . $newToken . ".ndjson";
$f = fopen($newPath, "wb");
$byKind = [];
$count = 0;
$original =
    sourceDirectory($oid) .
    "/history-" .
    $v["bluebyte"]["history"]["token"] .
    ".ndjson";
foreach (file($original) as $line) {
    $row = json_decode($line, true);
    if ($row["customer_external_id"] === "1") {
        fwrite($f, $line);
        $count++;
        $byKind[$row["kind"]] = ($byKind[$row["kind"]] ?? 0) + 1;
    }
}
fclose($f);
chmod($newPath, 0600);
$next["bluebyte"]["history"] = array_replace($next["bluebyte"]["history"], [
    "token" => $newToken,
    "bytes" => filesize($newPath),
    "sha256" => hash_file("sha256", $newPath),
    "records" => $count,
    "counts" => $byKind,
]);
$run = previewImportForOffice(json_encode($next, JSON_THROW_ON_ERROR), $oid);
applyImportForOffice($run, $oid);
testNative(
    "native smaller snapshot retains expired card policy and history",
    one("SELECT id FROM customers WHERE id=?", [$expired["id"]]) !== null &&
        one("SELECT id FROM policies WHERE office_id=? AND external_id=?", [
            $oid,
            $prefix . "20",
        ]) !== null &&
        (int) q(
            "SELECT COUNT(*) FROM source_records WHERE customer_id=? AND kind='policy'",
            [$expired["id"]],
        )->fetchColumn() > 0,
);
$last = one("SELECT last_hash FROM import_sources WHERE id=?", [$source["id"]])[
    "last_hash"
];
file_put_contents($newPath, "tamper\n", FILE_APPEND);
clearstatcache(true, $newPath);
$failed = false;
try {
    previewImportForOffice(json_encode($next, JSON_THROW_ON_ERROR), $oid);
} catch (Throwable) {
    $failed = true;
}
testNative(
    "native history integrity failure keeps checkpoint",
    $failed &&
        one("SELECT last_hash FROM import_sources WHERE id=?", [$source["id"]])[
            "last_hash"
        ] === $last,
);
$target = "47e611179588ce0f8a4862c0ddc74b7f";
Talos\insert("offices", [
    "id" => $target,
    "name" => "Synthetic authorized deployment",
    "email" => "native-target@example.test",
    "created_at" => Talos\now(),
]);
Talos\ensureFolders($target);
Talos\setSetting(
    "bridge_access",
    [
        "enabled" => ["bluebyte_backup"],
        "active" => "bluebyte_backup",
        "backup_name" => "demo.bak",
        "source_id" => "native-fixture",
    ],
    $target,
);
file_put_contents(
    sourceDirectory($target) . "/bluebyte-schema.json",
    json_encode(["schema_sha256" => Talos\BLUEBYTE_SCHEMA]),
);
testNative(
    "reviewed schema automatically selects native adapter without uploading preset",
    (Talos\bridgeTenantManifest($target)["engine"] ?? "") ===
        Talos\BLUEBYTE_ENGINE,
);
testNative(
    "authorized first deployment resumes without manual queue",
    Talos\blueByteResumeDue($target, ["status" => "unchanged"]) &&
        !Talos\blueByteFirstRunAuthorized($other),
);
testNative(
    "authorized legacy money failure resumes after code upgrade",
    Talos\blueByteResumeDue($target, ["status"=>"failed","message"=>"Συμπληρώστε ποσό με έως δύο δεκαδικά, χωρίς διαχωριστικό χιλιάδων."]) &&
    !Talos\blueByteResumeDue($target, ["status"=>"failed","message"=>"Unrelated failure"])
);
$targetOutput = sourceDirectory($target) . "/fixture-output";
copy($original, $targetOutput . ".history.ndjson");
$targetRaw = blueBytePrepareHistory(
    $target,
    $targetOutput,
    json_encode($v, JSON_THROW_ON_ERROR),
);
$accepted = Talos\acceptSourceExport(
    $target,
    $targetRaw,
    ["auto_apply" => true, "canonical_source" => "native-fixture"],
    [],
    Talos\blueByteFirstRunAuthorized($target),
);
testNative(
    "authorized deployment automatically applies first native import",
    $accepted["status"] === "applied" &&
        (int) q("SELECT COUNT(*) FROM customers WHERE office_id=?", [
            $target,
        ])->fetchColumn() === 2,
);
testNative(
    "successful native deployment is not scheduled as a new first import",
    !Talos\blueByteResumeDue($target, ["status" => "unchanged"]),
);
if ($real = getenv("TALOS_BLUEBYTE_REAL_EXPORT")) {
    $base = sourceDirectory($oid) . "/real-fixture-" . uid();
    copy($real, $base);
    copy(getenv("TALOS_BLUEBYTE_REAL_HISTORY"), $base . ".history.ndjson");
    $raw = blueBytePrepareHistory($oid, $base, file_get_contents($base));
    $data = json_decode($raw, true);
    $run = previewImportForOffice($raw, $oid);
    applyImportForOffice($run, $oid);
    $s = one("SELECT id FROM import_sources WHERE office_id=? AND name=?", [
        $oid,
        $data["source_id"],
    ]);
    testNative(
        "real full-source audit yields 1073 imported contacts",
        (int) q(
            "SELECT COUNT(*) FROM customers WHERE office_id=? AND external_id LIKE ?",
            [$oid, $s["id"] . ":%"],
        )->fetchColumn() === 1073,
    );
    testNative(
        "real selected history is fully persisted",
        (int) q(
            "SELECT COUNT(*) FROM source_records WHERE office_id=? AND source_id=?",
            [$oid, $s["id"]],
        )->fetchColumn() === $data["bluebyte"]["history"]["records"],
    );
    testNative(
        "real main contract count matches normalized source exactly",
        (int) q(
            "SELECT COUNT(*) FROM policies WHERE office_id=? AND external_id LIKE ?",
            [$oid, $s["id"] . ":%"],
        )->fetchColumn() === count($data["policies"]),
    );
    testNative(
        "real unknown premiums survive as NULL",
        (int) q(
            "SELECT COUNT(*) FROM policies WHERE office_id=? AND external_id LIKE ? AND gross_cents IS NULL",
            [$oid, $s["id"] . ":%"],
        )->fetchColumn() > 0,
    );
    unlink($base);
}
echo json_encode(
    [
        "status" => "passed",
        "checks" => $checks,
        "native_customer_id" => $c["id"],
        "native_policy_id" => $p["id"],
    ],
    JSON_THROW_ON_ERROR,
);
