<?php
declare(strict_types=1);
require __DIR__ . "/../app/bootstrap.php";
use function Talos\{
    config,
    setting,
    setSetting,
    one,
    q,
    uid,
    now,
    previewImportForOffice,
    applyImportForOffice,
    runOfficeSource,
    sourceDirectory,
    sourceState,
    sourceDisplayState,
    sourceSchemaDownloadReady,
    importProgressForDisplay,
    driveFolderId,
    validateServiceAccount,
    driveAssertion,
    inspectBlueByte,
    sourcePayload,
};
if (
    PHP_SAPI !== "cli" ||
    getenv("TALOS_ALLOW_TESTS") !== "1" ||
    config()["environment"] !== "development"
) {
    exit(2);
}
$office = $argv[1];
$other = $argv[2];
$checks = [];
function testSource(string $label, bool $ok): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException($label);
    }
    $checks[] = $label;
}
function rejectsSource(callable $f): bool
{
    try {
        $f();
        return false;
    } catch (Throwable) {
        return true;
    }
}
class FixtureDrive implements Talos\SourceDriveClient
{
    public string $path;
    public string $name = "talos-export.json";
    public string $folder = "folder-fixture-123";
    public int $version = 1;
    public bool $changed = false;
    public bool $foreign = false;
    public int $downloads = 0;
    function files(string $folder): array
    {
        return [$this->metadata("drive-file-fixture-123")];
    }
    function metadata(string $id): array
    {
        clearstatcache(true, $this->path);
        return [
            "id" => $id,
            "name" => $this->name,
            "mimeType" => "application/octet-stream",
            "size" => (string) filesize($this->path),
            "modifiedTime" => "2026-10-31T19:00:00Z",
            "version" => (string) $this->version,
            "md5Checksum" => md5_file($this->path),
            "parents" => [$this->foreign ? "another-folder" : $this->folder],
            "capabilities" => ["canDownload" => true],
        ];
    }
    function download(string $id, string $destination, int $limit): void
    {
        if (filesize($this->path) > $limit) {
            throw new RuntimeException("fixture too big");
        }
        copy($this->path, $destination);
        $this->downloads++;
        if ($this->changed) {
            $this->version++;
        }
    }
}
function fixtureBck(string $path, int $millis): void
{
    $files = [
        'c:\\demo\\report.rpt' => str_repeat("synthetic-report", 30),
        "c:\\demo\\database.bak" =>
            "TAPE" . str_repeat("synthetic-database", 60),
    ];
    $stamp = 1600000000;
    $list = "";
    foreach ($files as $name => $data) {
        $list .= $name . "\t" . $stamp . "=" . strlen($data) . "\r\n";
    }
    $f = fopen($path, "wb");
    fwrite(
        $f,
        pack("V", 15) .
            "BlueByte Backup" .
            pack("V2", $millis % 4294967296, intdiv($millis, 4294967296)),
    );
    foreach (["FILE:LIST" => $list] + $files as $name => $data) {
        fwrite(
            $f,
            pack("V", strlen($name)) . $name . pack("V", $stamp) . "EC2\0",
        );
        if ($name === "FILE:LIST") {
            $c = gzcompress($data);
            fwrite($f, pack("V", strlen($c)) . $c);
        } else {
            fwrite($f, pack("V", 4294967296 - strlen($data)) . $data);
        }
        fwrite($f, pack("V", 0));
    }
    fwrite($f, pack("V", 0));
    fclose($f);
}
$dir = sourceDirectory($office);
$rawPath = $dir . "/fixture.json";
$client = new FixtureDrive();
$client->path = $rawPath;
$cfg = [
    "folder_id" => $client->folder,
    "pattern" => "*",
    "enabled" => false,
    "interval_minutes" => 60,
    "auto_apply" => false,
    "canonical_source" => "",
];
setSetting("drive_source", $cfg, $office);
setSetting("drive_source_state", [], $office);
$export = [
    "schema_version" => "talos.export.v1",
    "source_id" => "sync-fixture",
    "generated_at" => gmdate("Y-m-d\TH:i:s\Z", time() - 240),
    "customers" => [
        ["external_id" => "SYNC-C1", "full_name" => "Sync Synthetic Customer"],
    ],
    "policies" => [],
];
file_put_contents($rawPath, json_encode($export));
$r = runOfficeSource($office, $client);
testSource(
    "source normalized export waits for first approval",
    $r["status"] === "ready" &&
        one("SELECT id FROM customers WHERE office_id=? AND name=?", [
            $office,
            "Sync Synthetic Customer",
        ]) === null,
);
applyImportForOffice($r["last_run_id"], $office);
$row = one("SELECT id FROM customers WHERE office_id=? AND name=?", [
    $office,
    "Sync Synthetic Customer",
]);
testSource(
    "source reviewed import applies to correct office",
    !empty($row["id"]),
);
$source = one("SELECT * FROM import_sources WHERE office_id=? AND name=?", [
    $office,
    "sync-fixture",
]);
$baseline = $source["last_generated_at"];
$r = runOfficeSource($office, $client);
testSource(
    "same drive version does not download again",
    $r["status"] === "unchanged" && $client->downloads === 1,
);
testSource(
    "unchanged file still shows actual manually applied import outcome",
    sourceDisplayState($office, $r)["status"] === "applied",
);
$cfg["canonical_source"] = "sync-fixture";
$cfg["auto_apply"] = true;
setSetting("drive_source", $cfg, $office);
$export["generated_at"] = gmdate("Y-m-d\TH:i:s\Z", time() - 120);
$export["customers"][0]["full_name"] = "Sync Updated Customer";
file_put_contents($rawPath, json_encode($export));
$client->version++;
$r = runOfficeSource($office, $client);
testSource(
    "newer normalized export automatically applies after approval",
    $r["status"] === "applied" &&
        one("SELECT name FROM customers WHERE id=?", [$row["id"]])["name"] ===
            "Sync Updated Customer",
);
$verified = $r["sha256"];
$export["generated_at"] = gmdate("Y-m-d\TH:i:s\Z", time() - 600);
$export["customers"][0]["full_name"] = "SHOULD NOT APPLY";
file_put_contents($rawPath, json_encode($export));
$client->version++;
$r = runOfficeSource($office, $client);
testSource(
    "older business timestamp rejected despite newer drive version",
    $r["status"] === "blocked" &&
        $r["sha256"] === $verified &&
        one("SELECT name FROM customers WHERE id=?", [$row["id"]])["name"] ===
            "Sync Updated Customer",
);
$client->foreign = true;
$r = runOfficeSource($office, $client);
testSource(
    "foreign folder item cannot replace office data",
    $r["status"] === "failed",
);
$client->foreign = false;
$client->changed = true;
$r = runOfficeSource($office, $client);
testSource(
    "file changing during download keeps verified checkpoint",
    $r["status"] === "failed" && $r["sha256"] === $verified,
);
$client->changed = false;
$bck = $dir . "/fixture.bck";
fixtureBck($bck, (time() - 60) * 1000);
$probe = inspectBlueByte($bck);
testSource(
    "BlueByte EC2 raw and compressed blocks inspected",
    $probe["reports"] === 1 &&
        count($probe["databases"]) === 1 &&
        $probe["databases"][0]["sql_server_backup"],
);
$client->path = $bck;
$client->name = "BBFiles-fixture.bck";
$client->version++;
$before = (int) q("SELECT COUNT(*) FROM customers WHERE office_id=?", [
    $office,
])->fetchColumn();
$r = runOfficeSource($office, $client);
testSource(
    "physical backup never reported as business import",
    $r["status"] === "awaiting_sql_export" &&
        (int) q("SELECT COUNT(*) FROM customers WHERE office_id=?", [
            $office,
        ])->fetchColumn() === $before,
);
$downloadCount = $client->downloads;
$r = runOfficeSource($office, $client);
testSource(
    "unchanged backup preserves waiting SQL outcome without another download",
    $r["status"] === "unchanged" &&
        sourceDisplayState($office, $r)["status"] === "awaiting_sql_export" &&
        importProgressForDisplay($office)["stage"] === "needs_bridge" &&
        $client->downloads === $downloadCount,
);
$schemaPath = $dir . "/bluebyte-schema.json";
file_put_contents(
    $schemaPath,
    json_encode([
        "columns" => [],
        "foreign_keys" => [],
        "primary_keys" => [],
        "schema_sha256" => str_repeat("f", 64),
    ]),
);
chmod($schemaPath, 0600);
sourceState($office, [
    "status" => "needs_mapping",
    "message" => "Schema ready; first mapping required",
]);
sourceState($office, [
    "status" => "queued",
    "pending" => true,
    "message" => "Queued for recheck",
]);
$r = runOfficeSource($office, $client);
testSource(
    "queue and unchanged check retain pending mapping without redownloading",
    $r["status"] === "unchanged" &&
        ($r["processing_status"] ?? "") === "needs_mapping" &&
        sourceDisplayState($office, $r)["status"] === "needs_mapping" &&
        sourceSchemaDownloadReady($office, $r) &&
        importProgressForDisplay($office)["stage"] === "needs_mapping" &&
        $client->downloads === $downloadCount,
);
$legacy = $r;
unset($legacy["processing_status"], $legacy["processing_message"]);
setSetting("drive_source_state", $legacy, $office);
testSource(
    "rc6 overwritten unchanged state recovers mapping from private schema and backup report",
    sourceDisplayState($office, $legacy)["status"] === "needs_mapping" &&
        sourceSchemaDownloadReady($office, $legacy),
);
$client->version++;
$r = runOfficeSource($office, $client);
testSource(
    "same bytes with changed metadata also preserve pending mapping",
    $r["status"] === "unchanged" &&
        sourceDisplayState($office, $r)["status"] === "needs_mapping",
);
$zipPath = $dir . "/fixture.zip";
$z = new ZipArchive();
$z->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFile($bck, "backup.bck");
$z->close();
$client->path = $zipPath;
$client->name = "backup.zip";
$client->version++;
$r = runOfficeSource($office, $client);
testSource(
    "ZIP wrapping identical BCK does not re-import or reject as older",
    $r["status"] === "unchanged",
);
testSource(
    "identical inner backup preserves schema download and mapping wait",
    sourceSchemaDownloadReady($office, $r) &&
        importProgressForDisplay($office)["stage"] === "needs_mapping",
);
unlink($schemaPath);
$oldBck = $dir . "/older.bck";
fixtureBck($oldBck, (time() - 600) * 1000);
$client->path = $oldBck;
$client->name = "older.bck";
$client->version++;
$r = runOfficeSource($office, $client);
testSource(
    "older BlueByte header cannot replace newer verified archive",
    $r["status"] === "failed" &&
        $r["last_backup_created_at"] === $probe["archive_created_at"],
);
unlink($oldBck);
$noFooter = $dir . "/no-footer.bck";
file_put_contents($noFooter, substr(file_get_contents($bck), 0, -4));
testSource(
    "BlueByte end marker required",
    rejectsSource(fn() => inspectBlueByte($noFooter)),
);
unlink($noFooter);
$bad = $dir . "/truncated.bck";
file_put_contents($bad, substr(file_get_contents($bck), 0, -20));
testSource(
    "truncated BlueByte backup rejected",
    rejectsSource(fn() => inspectBlueByte($bad)),
);
$zipBad = $dir . "/bad.zip";
$z = new ZipArchive();
$z->open($zipBad, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString("../payload.json", "{}");
$z->close();
testSource(
    "ZIP traversal blocked",
    rejectsSource(fn() => sourcePayload($zipBad, "bad.zip", $dir)),
);
$cred = setting("drive_source_credentials", $office, []);
$sa = validateServiceAccount(
    Talos\secretOpen($cred["cipher"], "drive:" . $office),
);
$jwt = driveAssertion($sa);
$parts = explode(".", $jwt);
$decode = fn($s) => base64_decode(strtr($s, "-_", "+/"));
$claims = json_decode($decode($parts[1]), true);
$private = openssl_pkey_get_private($sa["private_key"]);
$pub = openssl_pkey_get_details($private)["key"];
testSource(
    "Google assertion verified RS256 readonly scope",
    openssl_verify(
        $parts[0] . "." . $parts[1],
        $decode($parts[2]),
        $pub,
        OPENSSL_ALGO_SHA256,
    ) === 1 &&
        $claims["scope"] === "https://www.googleapis.com/auth/drive.readonly" &&
        $claims["aud"] === "https://oauth2.googleapis.com/token",
);
testSource(
    "file URL cannot be used as source folder",
    rejectsSource(
        fn() => driveFolderId("https://drive.google.com/file/d/example/view"),
    ),
);
$sourceOther = previewImportForOffice(json_encode($export), $other);
testSource(
    "cross-office import application rejected",
    rejectsSource(fn() => applyImportForOffice($sourceOther, $office)),
);
$cfg["auto_apply"] = false;
setSetting("drive_source", $cfg, $office);
sourceState($office, ["pending" => false]);
foreach ([$rawPath, $bck, $zipPath, $bad, $zipBad] as $p) {
    if (is_file($p)) {
        unlink($p);
    }
}
echo json_encode(
    ["status" => "passed", "checks" => $checks],
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
);
