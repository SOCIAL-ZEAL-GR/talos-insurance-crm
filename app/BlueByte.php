<?php
declare(strict_types=1);
namespace Talos;
const BLUEBYTE_SCHEMA = "37f4fad508bcf1d51361fd3f910430fd4a3d9cff20d3be9c4a52b3b14fa44619";
const BLUEBYTE_ENGINE = "bluebyte.native.v1";
const BLUEBYTE_ADAPTER_REVISION = 2;
/** The reviewed adapter is selected only for an already granted matching source. */
function blueByteRecognized(string $oid): bool
{
    if (
        !bridgeAllowed($oid, "bluebyte_backup") ||
        (bridgeAccess($oid)["active"] ?? "") !== "bluebyte_backup"
    ) {
        return false;
    }
    $path = sourceDirectory($oid) . "/bluebyte-schema.json";
    if (!is_readable($path) || filesize($path) > 8 * 1024 * 1024) {
        return false;
    }
    $meta = json_decode((string) file_get_contents($path), true);
    return ($meta["schema_sha256"] ?? "") === BLUEBYTE_SCHEMA;
}
function blueByteFilter(string $oid): array
{
    return array_replace(
        [
            "mode" => "bootstrap",
            "field" => "Group2",
            "value" => "TALOS",
            "period_from" => date("Y") . "-01-01",
            "period_to" => date("Y") . "-12-31",
            "include_future" => true,
        ],
        setting("bluebyte_contact_filter", $oid, []) ?: [],
    );
}
function blueByteFilterForm(string $oid, bool $platformEditor = false): string
{
    if (!$platformEditor && !blueByteRecognized($oid)) {
        return "";
    }
    $f = blueByteFilter($oid);
    $options = [
        "active_policy" => "Ενεργό ή εκδομένο μελλοντικό συμβόλαιο",
        "source_tag" => "Σήμανση πελάτη στη BlueByte",
    ];
    if (!setting("bluebyte_native_started", $oid, false)) {
        $options =
            ["bootstrap" => "Αρχική επιλογή περιόδου · μία φορά"] + $options;
    }
    return "<fieldset><legend>BlueByte · Φίλτρο νέων επαφών</legend>" .
        select(
            "bb_mode",
            "Κανόνας ένταξης νέων πελατών",
            $options,
            $f["mode"],
        ) .
        field("bb_period_from", "Αρχική περίοδος από", $f["period_from"], "date", true) .
        field("bb_period_to", "Αρχική περίοδος έως", $f["period_to"], "date", true) .
        "<p>Αρχική επιλογή: έναρξη, έκδοση ή καταχώριση μέσα στην περίοδο Ή λήξη από την αρχική ημερομηνία και μετά. Το «έως» δεν είναι ανώτατο όριο όλων των λήξεων. Η επιλογή μελλοντικών εφαρμόζεται μόνο στον κανόνα ενεργών NEW/REN. Οι ήδη εισαγμένοι κωδικοί διατηρούνται πάντοτε.</p>" .
        check(
            "bb_future",
            "Συμπερίληψη εκδομένων συμβολαίων με μελλοντική έναρξη",
            (bool) $f["include_future"],
        ) .
        select(
            "bb_field",
            "Προαιρετική χειροκίνητη εξαίρεση",
            [
                "Group2" => "Ομάδα-2",
                "Group1" => "Ομάδα-1",
                "Category" => "Κατηγορία",
            ],
            $f["field"],
        ) .
        field(
            "bb_value",
            "Τιμή σήμανσης · κενό για απενεργοποίηση",
            $f["value"],
        ) .
        "<p>Το φίλτρο ελέγχεται σε κάθε νέα έκδοση. Οι ήδη εισαγμένοι πελάτες και όλο το ιστορικό τους διατηρούνται, ακόμη και μετά από λήξη ή απουσία από την πηγή.</p></fieldset>";
}
function blueByteSaveFilter(string $oid, bool $platformEditor = false): void
{
    if ((!$platformEditor && !blueByteRecognized($oid)) || !isset($_POST["bb_mode"])) {
        return;
    }
    $f = blueByteFilter($oid);
    $mode = input("bb_mode", 30);
    $field = input("bb_field", 20);
    $value = input("bb_value", 15);
    if (
        !in_array($mode, ["bootstrap", "active_policy", "source_tag"], true) ||
        !in_array($field, ["Group1", "Group2", "Category"], true) ||
        ($mode === "bootstrap" &&
            setting("bluebyte_native_started", $oid, false)) ||
        ($mode === "source_tag" && $value === "")
    ) {
        throw new \DomainException(
            "Ελέγξτε τον κανόνα και τη σήμανση επαφών BlueByte.",
        );
    }
    $from=validDate(isset($_POST['bb_period_from'])?input('bb_period_from',10):$f['period_from']);
    $to=validDate(isset($_POST['bb_period_to'])?input('bb_period_to',10):$f['period_to']);
    if($from>$to)throw new \DomainException('Η αρχική περίοδος πρέπει να έχει σωστή σειρά ημερομηνιών.');
    setSetting(
        "bluebyte_contact_filter",
        array_replace($f, [
            "mode" => $mode,
            "field" => $field,
            "value" => $value,
            "include_future" => isset($_POST["bb_future"]),
            "period_from" => $from,
            "period_to" => $to,
        ]),
        $oid,
    );
}
function blueByteManifest(string $oid): array
{
    $source = one(
        "SELECT id FROM import_sources WHERE office_id=? AND name=?",
        [$oid, bridgeAccess($oid)["source_id"] ?? "bluebyte"],
    );
    $retained = [];
    if ($source) {
        $prefix = $source["id"] . ":";
        foreach (
            rows(
                "SELECT external_id FROM customers WHERE office_id=? AND external_id LIKE ?",
                [$oid, $prefix . "%"],
            )
            as $c
        ) {
            $retained[] = substr($c["external_id"], strlen($prefix));
        }
    }
    $filter = blueByteFilter($oid);
    $asOf = (new \DateTimeImmutable(
        "now",
        new \DateTimeZone("Europe/Athens"),
    ))->format("Y-m-d");
    $rule = hash("sha256", json_encode([BLUEBYTE_ENGINE, $filter, $asOf, BLUEBYTE_ADAPTER_REVISION]));
    return [
        "engine" => BLUEBYTE_ENGINE,
        "approved_schema_sha256" => BLUEBYTE_SCHEMA,
        "contact_filter" => $filter,
        "retain_ids" => $retained,
        "as_of" => $asOf,
        "rule_sha256" => $rule,
        "source_timezone" => "Europe/Athens",
    ];
}
/** Only known install identity is allowed the first unattended application requested by owner. */
function blueByteFirstRunAuthorized(string $oid): bool
{
    return $oid === "47e611179588ce0f8a4862c0ddc74b7f" &&
        blueByteRecognized($oid);
}
function blueByteResumeDue(string $oid, array $state): bool
{
    return blueByteFirstRunAuthorized($oid) &&
        !setting("bluebyte_native_started", $oid, false) &&
        empty($state["pending"]) &&
        (in_array($state["status"] ?? "", ["needs_mapping", "unchanged"], true) ||
         (($state["status"] ?? "") === "failed" &&
          ($state["message"] ?? "") === "Συμπληρώστε ποσό με έως δύο δεκαδικά, χωρίς διαχωριστικό χιλιάδων."));
}
function blueByteReprocessAllowed(array $source, array $v): bool
{
    $bb = $v["data"]["bluebyte"] ?? null;
    if (
        !$bb ||
        ($bb["engine"] ?? "") !== BLUEBYTE_ENGINE ||
        empty($source["office_id"])
    ) {
        return false;
    }
    $old = json_decode($source["mapping"] ?? "{}", true) ?: [];
    $rule = blueByteManifest($source["office_id"])["rule_sha256"];
    return $v["generated_at"] === $source["last_generated_at"] &&
        ($bb["rule_sha256"] ?? "") === $rule &&
        ($old["rule_sha256"] ?? "") !== $rule;
}
/** Additive storage is installed before the data transaction; no customer table is reset. */
function ensureBlueByteStorage(): void
{
    q(
        "CREATE TABLE IF NOT EXISTS source_records (office_id CHAR(32) NOT NULL, source_id CHAR(32) NOT NULL, kind VARCHAR(24) NOT NULL, external_id VARCHAR(180) NOT NULL, customer_id CHAR(32) NULL, policy_code VARCHAR(150) NOT NULL DEFAULT '', effective_on DATE NULL, expires_on DATE NULL, issued_on DATE NULL, registered_on DATE NULL, data LONGTEXT NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY(office_id,source_id,kind,external_id), KEY source_customer(customer_id,kind), KEY source_policy(office_id,source_id,policy_code), FOREIGN KEY(office_id) REFERENCES offices(id), FOREIGN KEY(source_id) REFERENCES import_sources(id), FOREIGN KEY(customer_id) REFERENCES customers(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    );
    $column = one(
        "SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='policies' AND COLUMN_NAME='gross_cents'",
    );
    if (($column["IS_NULLABLE"] ?? "") === "NO") {
        q("ALTER TABLE policies MODIFY gross_cents BIGINT NULL");
    }
}
function blueByteHistoryTableExists(): bool
{
    return (bool) one(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='source_records'",
    );
}
function blueBytePrepareHistory(
    string $oid,
    string $output,
    string $raw,
): string {
    $v = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    $bb = $v["bluebyte"] ?? null;
    if (!$bb) {
        return $raw;
    }
    if (
        ($bb["engine"] ?? "") !== BLUEBYTE_ENGINE ||
        ($bb["schema_sha256"] ?? "") !== BLUEBYTE_SCHEMA
    ) {
        throw new \DomainException("Μη αναγνωρισμένη έκδοση BlueByte adapter.");
    }
    $file = $output . ".history.ndjson";
    $manifest = $bb["history"] ?? [];
    if (
        !is_file($file) ||
        filesize($file) !== ($manifest["bytes"] ?? -1) ||
        filesize($file) > 512 * 1024 * 1024 ||
        !hash_equals(
            (string) ($manifest["sha256"] ?? ""),
            hash_file("sha256", $file),
        )
    ) {
        throw new \DomainException(
            "Ο έλεγχος ακεραιότητας ιστορικού BlueByte απέτυχε.",
        );
    }
    $token = uid();
    $destination = sourceDirectory($oid) . "/history-" . $token . ".ndjson";
    if (!rename($file, $destination)) {
        throw new \RuntimeException("Could not retain verified history");
    }
    chmod($destination, 0600);
    $v["bluebyte"]["history"]["token"] = $token;
    return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}
function blueByteHistoryPath(string $oid, array $bb): string
{
    $h = $bb["history"] ?? [];
    $token = $h["token"] ?? "";
    if (
        !preg_match('/^[a-f0-9]{32}$/D', $token) ||
        !preg_match('/^[a-f0-9]{64}$/D', $h["sha256"] ?? "")
    ) {
        throw new \DomainException("Μη έγκυρη αναφορά ιστορικού BlueByte.");
    }
    $path = sourceDirectory($oid) . "/history-" . $token . ".ndjson";
    if (
        !is_file($path) ||
        filesize($path) !== ($h["bytes"] ?? -1) ||
        !hash_equals($h["sha256"], hash_file("sha256", $path))
    ) {
        throw new \DomainException(
            "Το ιδιωτικό ιστορικό BlueByte δεν συμφωνεί με την προεπισκόπηση.",
        );
    }
    return $path;
}
/** Streams history into the SAME transaction as customers/contracts and checkpoint. */
function applyBlueByteHistory(
    string $oid,
    string $sid,
    array $bb,
    array $map,
    ?callable $progress,
): array {
    $path = blueByteHistoryPath($oid, $bb);
    $f = fopen($path, "rb");
    $count = 0;
    $seen = [];
    $byKind = [];
    $statement = db()->prepare(
        "INSERT INTO source_records(office_id,source_id,kind,external_id,customer_id,policy_code,effective_on,expires_on,issued_on,registered_on,data,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE customer_id=VALUES(customer_id),policy_code=VALUES(policy_code),effective_on=VALUES(effective_on),expires_on=VALUES(expires_on),issued_on=VALUES(issued_on),registered_on=VALUES(registered_on),data=VALUES(data),updated_at=VALUES(updated_at)",
    );
    try {
        while (($line = fgets($f, 262146)) !== false) {
            if (!str_ends_with($line, "\n")) {
                throw new \DomainException(
                    "Υπερβολικά μεγάλη ή ατελής γραμμή ιστορικού.",
                );
            }
            $r = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
            $kind = $r["kind"] ?? "";
            $key = (string) ($r["external_id"] ?? "");
            if (
                !in_array(
                    $kind,
                    [
                        "customer",
                        "address",
                        "policy",
                        "endorsement",
                        "coverage",
                        "endorsement_coverage",
                        "object",
                    ],
                    true,
                ) ||
                $key === "" ||
                strlen($key) > 180 ||
                strlen((string) ($r["policy_code"] ?? "")) > 150 ||
                isset($seen[$kind . ":" . $key])
            ) {
                throw new \DomainException(
                    "Διπλή ή μη έγκυρη ιστορική εγγραφή BlueByte.",
                );
            }
            $seen[$kind . ":" . $key] = true;
            $dates = [];
            foreach (
                ["effective_on", "expires_on", "issued_on", "registered_on"]
                as $field
            ) {
                $dates[] = validDate($r[$field] ?? "", true);
            }
            $statement->execute([
                $oid,
                $sid,
                $kind,
                $key,
                $map[(string) ($r["customer_external_id"] ?? "")] ?? null,
                (string) ($r["policy_code"] ?? ""),
                ...$dates,
                json_encode(
                    $r["data"],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                ),
                now(),
            ]);
            $count++;
            $byKind[$kind] = ($byKind[$kind] ?? 0) + 1;
            if ($progress && $count % 500 === 0) {
                $progress($count, (int) $bb["history"]["records"]);
            }
        }
    } finally {
        fclose($f);
    }
    if (
        $count !== ($bb["history"]["records"] ?? -1) ||
        $byKind != ($bb["history"]["counts"] ?? [])
    ) {
        throw new \DomainException(
            "Οι μετρήσεις ιστορικού δεν συμφωνούν. Δεν εφαρμόστηκε η εισαγωγή.",
        );
    }
    return ["history_records" => $count, "history_counts" => $byKind];
}
/** Display source decimal money without a float cast, including refund values. */
function blueByteSourceMoney(mixed $value): string
{
    if ($value === null || $value === "") {
        return "Άγνωστο";
    }
    if (!preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/D', (string) $value, $m)) {
        return (string) $value;
    }
    $whole = ltrim($m[2], "0") ?: "0";
    $fraction = str_pad($m[3] ?? "", 2, "0");
    $sign = ($whole === "0" && $fraction === "00") ? "" : $m[1];
    return $sign . preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole) . "," . $fraction . " €";
}
function blueByteMoneyWarnings(array $bb): string
{
    $labels = [
        "gross_premium_exceeds_storage" => "Μικτά ασφάλιστρα εκτός ορίου αποθήκευσης",
        "net_premium_exceeds_storage" => "Καθαρά ασφάλιστρα εκτός ορίου αποθήκευσης",
        "coverage_amount_exceeds_storage" => "Ασφαλιζόμενα κεφάλαια εκτός ορίου αποθήκευσης",
    ];
    $items = "";
    foreach ($labels as $key => $label) {
        if (!empty($bb["quality"][$key])) {
            $items .= "<li>" . e($label) . ": " . (int) $bb["quality"][$key] . "</li>";
        }
    }
    return $items === "" ? "" : "<details><summary>Ποσά προς έλεγχο</summary><p>Η αρχική τιμή διατηρείται στο ιδιωτικό ιστορικό πηγής. Στην κύρια εικόνα εμφανίζεται ως άγνωστη, χωρίς αποκοπή ή στρογγυλοποίηση.</p><ul>" . $items . "</ul></details>";
}
function blueByteProfilePanel(array $customer): string
{
    $record = one(
        "SELECT data FROM source_records WHERE office_id=? AND customer_id=? AND kind='customer' ORDER BY updated_at DESC LIMIT 1",
        [officeId(), $customer["id"]],
    );
    if (!$record) {
        return "";
    }
    $p = json_decode($record["data"], true);
    $body = uiDetails([
        "Κωδικός BlueByte" => $p["Code"] ?? null,
        "Ονοματεπώνυμο πηγής" => $p["Description"] ?? null,
        "ΑΦΜ" => $p["TaxationNo"] ?? null,
        "Ημερομηνία γέννησης" => $p["BirthDate"] ?? null,
        "Ημερομηνία εγγραφής πηγής" => $p["RegDate"] ?? null,
        "Email" => $p["Email"] ?? null,
        "Email 2" => $p["Email2"] ?? null,
    ]);
    $data = [];
    foreach (
        rows(
            "SELECT data FROM source_records WHERE office_id=? AND customer_id=? AND kind='address' ORDER BY external_id",
            [officeId(), $customer["id"]],
        )
        as $r
    ) {
        $a = json_decode($r["data"], true);
        $data[] = array_map(fn($k) => e((string) ($a[$k] ?? "")), [
            "AddressType",
            "Address",
            "City",
            "ZipCode",
            "PhoneNo",
            "PhoneNo2",
            "Mobile",
        ]);
    }
    $body .= table(
        [
            "Είδος",
            "Διεύθυνση",
            "Πόλη",
            "ΤΚ",
            "Τηλέφωνο",
            "Τηλέφωνο 2",
            "Κινητό",
        ],
        $data,
    );
    if (can("notes.view") && !empty($p["Notes"])) {
        $body .=
            "<details><summary>Σημειώσεις BlueByte</summary><p>" .
            nl2br(e($p["Notes"])) .
            "</p></details>";
    }
    return box("BlueByte · Στοιχεία πηγής και όλες οι διευθύνσεις", $body);
}
function blueByteHistoryPanel(array $customer, ?array $policy = null): string
{
    if (isPortal() || !can("policies.view") || !blueByteHistoryTableExists()) {
        return "";
    }
    $profile = $policy ? "" : blueByteProfilePanel($customer);
    $where = "office_id=? AND customer_id=?";
    $args = [officeId(), $customer["id"]];
    if ($policy && !empty($policy["external_id"])) {
        $pos = strpos($policy["external_id"], ":");
        if ($pos === false) {
            return "";
        }
        $where .= " AND source_id=? AND policy_code=?";
        $args[] = substr($policy["external_id"], 0, $pos);
        $args[] = substr($policy["external_id"], $pos + 1);
    }
    $page = max(1, min(100000, (int) ($_GET["history_page"] ?? 1)));
    $offset = ($page - 1) * 20;
    $where .= " AND kind IN ('policy','endorsement')";
    $total = (int) q(
        "SELECT COUNT(*) FROM source_records WHERE " . $where,
        $args,
    )->fetchColumn();
    if (!$total) {
        return $profile;
    }
    $data = [];
    foreach (
        rows(
            "SELECT * FROM source_records WHERE " .
                $where .
                " ORDER BY COALESCE(effective_on,issued_on) DESC,external_id DESC LIMIT 20 OFFSET " .
                $offset,
            $args,
        )
        as $r
    ) {
        $p = json_decode($r["data"], true);
        $description =
            $p["PolicyTypeDescription"] ??
            ($r["kind"] === "endorsement" ? "Πρόσθετη πράξη" : "Πράξη");
        $details = "<details><summary>Στοιχεία πηγής</summary><dl>";
        foreach ($p as $key => $value) {
            if (!is_array($value) && $value !== null && $value !== "") {
                $details .=
                    "<dt>" .
                    e($key) .
                    "</dt><dd>" .
                    e((string) $value) .
                    "</dd>";
            }
        }
        $details .= "</dl></details>";
        $data[] = [
            e($r["external_id"]),
            e($description),
            e($p["Policy"] ?? ""),
            e($r["effective_on"]),
            e(uiDate($r["expires_on"])),
            e(blueByteSourceMoney($p["GrossPremium"] ?? null)),
            isset($p["ChGrossPremium"]) ? e(blueByteSourceMoney($p["ChGrossPremium"])) : "",
            $details,
        ];
    }
    $route = $policy ? "policy" : "customer";
    $id = $policy["id"] ?? $customer["id"];
    $nav =
        ($page > 1
            ? linkTo("Προηγούμενες πράξεις", $route, [
                "id" => $id,
                "history_page" => $page - 1,
                "tab" => $policy ? "history" : "source_history",
            ])
            : "") .
        " " .
        ($offset + 20 < $total
            ? linkTo("Επόμενες πράξεις", $route, [
                "id" => $id,
                "history_page" => $page + 1,
                "tab" => $policy ? "history" : "source_history",
            ])
            : "");
    return $profile .
        box(
            "BlueByte · Συμβόλαια, πρόσθετες πράξεις & ιστορικό",
            "<p>" .
                e((string) $total) .
                " εγγραφές πηγής. Τα ποσά αρχικού συμβολαίου και μεταβολής διατηρούνται χωριστά. Η ένδειξη ισχύος προκύπτει από την πηγή και χρειάζεται έλεγχο στις επισημασμένες πράξεις.</p>" .
                table(
                    [
                        "Κωδικός",
                        "Είδος",
                        "Αριθμός",
                        "Έναρξη",
                        "Λήξη",
                        "Μικτά πηγής",
                        "Μεταβολή Π.Π.",
                        "Τεκμηρίωση",
                    ],
                    $data,
                ) .
                "<p>" .
                $nav .
                "</p>",
        );
}
