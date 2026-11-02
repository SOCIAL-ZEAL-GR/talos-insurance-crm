<?php
declare(strict_types=1);
namespace Talos;
const DATA_BRIDGES = [
    "bluebyte_backup" => "BlueByte · αυτόματο backup",
    "bluebyte_xml" => "BlueByte · αναφορές XML",
    "generic" => "Γενική γέφυρα CSV / XML",
];
function bridgeAccess(string $oid): array
{
    return setting("bridge_access", $oid, []) ?: [];
}
function bridgeAllowed(string $oid, string $bridge): bool
{
    return in_array($bridge, bridgeAccess($oid)["enabled"] ?? [], true);
}
function bridgeGuard(string $oid, string $bridge): void
{
    if (!bridgeAllowed($oid, $bridge)) {
        throw new \DomainException(
            "Η γέφυρα δεν έχει ενεργοποιηθεί για αυτό το γραφείο από την πλατφόρμα.",
        );
    }
}
function bridgePresetAllowed(string $oid, string $preset): bool
{
    return bridgeAllowed(
        $oid,
        $preset === "bluebyte_xml" ? "bluebyte_xml" : "generic",
    );
}
function bridgeSqlPresets(): array
{
    return setting("sql_bridge_presets", "platform", []) ?: [];
}
function bridgeTenantManifest(string $oid): array
{
    $grant = bridgeAccess($oid);
    $preset = bridgeSqlPresets()[$grant["mapping_preset"] ?? ""] ?? [];
    $manifest = [
        "office_id" => $oid,
        "backup_name" => $grant["backup_name"] ?? "",
        "source_id" => $grant["source_id"] ?? "bluebyte",
        "approved_schema_sha256" => $preset["approved_schema_sha256"] ?? "",
        "mapping" => $preset["mapping"] ?? null,
    ];
    if (!$preset && blueByteRecognized($oid)) {
        $manifest = array_replace($manifest, blueByteManifest($oid));
    }
    return $manifest;
}
function validateSqlBridgePreset(array $p): array
{
    if (
        !preg_match('/^[a-z0-9_-]{1,40}$/D', $p["id"] ?? "") ||
        empty($p["name"]) ||
        mb_strlen($p["name"]) > 100 ||
        !preg_match('/^[a-f0-9]{64}$/D', $p["approved_schema_sha256"] ?? "")
    ) {
        throw new \DomainException(
            "Χρειάζεται ID, όνομα και SHA-256 της ελεγμένης δομής.",
        );
    }
    $m = $p["mapping"] ?? [];
    if (
        !isset($m["customers"], $m["policies"]) ||
        array_diff(array_keys($m), [
            "customers",
            "policies",
            "addresses",
            "coverages",
            "lookups",
        ])
    ) {
        throw new \DomainException("Μη έγκυρη δομή αντιστοίχισης SQL.");
    }
    $id = fn($x) => is_string($x) &&
        preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $x);
    $table = fn($x) => is_string($x) &&
        preg_match(
            '/^[A-Za-z_][A-Za-z0-9_]{0,127}\.[A-Za-z_][A-Za-z0-9_]{0,127}$/D',
            $x,
        );
    $targets = [
        "customers" => [
            "external_id",
            "full_name",
            "email",
            "phone",
            "mobile",
            "address",
            "city",
        ],
        "policies" => [
            "external_id",
            "customer_external_id",
            "number",
            "starts_on",
            "expires_on",
            "gross_premium",
            "net_premium",
            "insurer",
            "branch",
            "insured_object",
        ],
        "addresses" => [
            "customer_external_id",
            "email",
            "phone",
            "mobile",
            "address",
            "city",
        ],
        "coverages" => [
            "policy_external_id",
            "label",
            "sum_insured",
            "deductible",
            "terms",
        ],
    ];
    foreach ($targets as $kind => $allowed) {
        if (!isset($m[$kind])) {
            continue;
        }
        $spec = $m[$kind];
        if (
            !$table($spec["table"] ?? null) ||
            empty($spec["columns"]) ||
            array_diff(array_keys($spec), [
                "table",
                "columns",
                "key_column",
                "filters",
            ]) ||
            array_diff(array_keys($spec["columns"]), $allowed)
        ) {
            throw new \DomainException(
                "Μη έγκυρος πίνακας ή πεδία αντιστοίχισης.",
            );
        }
        foreach ($spec["columns"] as $column) {
            if (!$id($column)) {
                throw new \DomainException(
                    "Χρειάζονται ονόματα στηλών, όχι εκφράσεις SQL.",
                );
            }
        }
        if (isset($spec["key_column"]) && !$id($spec["key_column"])) {
            throw new \DomainException("Μη έγκυρο κλειδί SQL.");
        }
        foreach ($spec["filters"] ?? [] as $filter) {
            if (
                array_diff(array_keys($filter), ["column", "equals"]) ||
                !$id($filter["column"] ?? null) ||
                !isset($filter["equals"]) ||
                !is_scalar($filter["equals"]) ||
                strlen((string) $filter["equals"]) > 180
            ) {
                throw new \DomainException(
                    "Υποστηρίζονται μόνο ακριβή φίλτρα στήλης = τιμή.",
                );
            }
        }
    }
    foreach ($m["lookups"] ?? [] as $field => $lookup) {
        if (
            !in_array($field, ["insurer", "branch"], true) ||
            !$table($lookup["table"] ?? null) ||
            !$id($lookup["key"] ?? null) ||
            !$id($lookup["label"] ?? null) ||
            array_diff(array_keys($lookup), ["table", "key", "label"])
        ) {
            throw new \DomainException(
                "Μη έγκυρη αντιστοίχιση ασφαλιστικής ή κλάδου.",
            );
        }
    }
    foreach (
        [
            "customers" => ["external_id", "full_name"],
            "policies" => [
                "external_id",
                "customer_external_id",
                "number",
                "expires_on",
                "gross_premium",
            ],
        ]
        as $kind => $required
    ) {
        if (array_diff($required, array_keys($m[$kind]["columns"]))) {
            throw new \DomainException(
                "Λείπουν υποχρεωτικά πεδία της αντιστοίχισης.",
            );
        }
    }
    return [
        "id" => $p["id"],
        "name" => $p["name"],
        "approved_schema_sha256" => $p["approved_schema_sha256"],
        "mapping" => $m,
    ];
}
function bridgeAdminAction(string $action): never
{
    if (!isPlatform()) {
        throw new \DomainException(
            "Η ενεργοποίηση γεφυρών γίνεται μόνο από την πλατφόρμα.",
        );
    }
    need("integrations.edit");
    if ($action === "bridge-preset-import") {
        $f = $_FILES["mapping_file"] ?? null;
        if (!$f || $f["error"] !== UPLOAD_ERR_OK || $f["size"] > 256 * 1024) {
            throw new \DomainException(
                "Επιλέξτε αντιστοίχιση JSON έως 256 KB.",
            );
        }
        $p = validateSqlBridgePreset(
            json_decode(
                file_get_contents($f["tmp_name"]),
                true,
                24,
                JSON_THROW_ON_ERROR,
            ),
        );
        $all = bridgeSqlPresets();
        if (count($all) >= 30 && !isset($all[$p["id"]])) {
            throw new \DomainException("Όριο 30 SQL presets.");
        }
        $all[$p["id"]] = $p;
        setSetting("sql_bridge_presets", $all);
        audit("bridge.preset.imported", $p["id"], [
            "schema_sha256" => $p["approved_schema_sha256"],
        ]);
        flash(
            "Η ελεγμένη αντιστοίχιση καταχωρίστηκε. Κάθε backup ελέγχεται έναντι της ίδιας δομής.",
        );
        redirect("integrations");
    }
    $oid = required("office_id", 32);
    if (!one("SELECT id FROM offices WHERE id=?", [$oid])) {
        throw new \DomainException("Δεν βρέθηκε το γραφείο.");
    }
    $lock = sourceLock($oid);
    try {
        if ($action === "bridge-office-save") {
            $enabled = [];
            foreach (DATA_BRIDGES as $key => $label) {
                if (isset($_POST["enable_" . $key])) {
                    $enabled[] = $key;
                }
            }
            $active = required("active_bridge", 40);
            if (!isset(DATA_BRIDGES[$active])) {
                throw new \DomainException("Μη διαθέσιμη γέφυρα.");
            }
            $backup = input("backup_name", 180);
            if (
                $active === "bluebyte_backup" &&
                in_array($active, $enabled, true) &&
                $backup === ""
            ) {
                throw new \DomainException(
                    "Συμπληρώστε το ακριβές όνομα της βάσης μέσα στο backup.",
                );
            }
            if (
                str_contains($backup, "/") ||
                str_contains($backup, "\\") ||
                str_contains($backup, "\0") ||
                ($backup !== "" && !preg_match('/\.bak$/i', $backup))
            ) {
                throw new \DomainException(
                    "Δώστε ακριβές όνομα .bak, χωρίς διαδρομή.",
                );
            }
            $source = input("bridge_source_id", 150) ?: "bluebyte";
            if (!preg_match('/^[A-Za-z0-9_:.-]{1,150}$/D', $source)) {
                throw new \DomainException("Μη έγκυρο σταθερό όνομα πηγής.");
            }
            $mapping = input("mapping_preset", 40);
            if ($mapping !== "" && !isset(bridgeSqlPresets()[$mapping])) {
                throw new \DomainException("Μη διαθέσιμο SQL preset.");
            }
            $adapter =
                $active === "bluebyte_xml"
                    ? "bluebyte_xml"
                    : ($active === "generic"
                        ? required("generic_preset", 40)
                        : "");
            if ($adapter !== "") {
                selectedImportPreset($oid, $adapter);
            }
            if ($active === "generic" && $adapter === "bluebyte_xml") {
                throw new \DomainException("Επιλέξτε γενικό preset CSV/XML.");
            }
            $old = setting("drive_source", $oid, []) ?: [];
            $folder = input("drive_folder", 500);
            $folder = $folder !== "" ? driveFolderId($folder) : "";
            $pattern = required("source_pattern", 150);
            if (str_contains($pattern, "/") || str_contains($pattern, "\\")) {
                throw new \DomainException(
                    "Το φίλτρο ονόματος δεν περιλαμβάνει διαδρομή.",
                );
            }
            $interval = boundedInt("interval_minutes", 5, 1440);
            $cred = setting("drive_source_credentials", $oid, []) ?: [];
            $f = $_FILES["service_account"] ?? null;
            if ($f && $f["error"] !== UPLOAD_ERR_NO_FILE) {
                if ($f["error"] !== UPLOAD_ERR_OK || $f["size"] > 65536) {
                    throw new \DomainException(
                        "JSON Service Account έως 64 KB.",
                    );
                }
                $sa = validateServiceAccount(file_get_contents($f["tmp_name"]));
                $cred = [
                    "email" => $sa["client_email"],
                    "cipher" => secretSeal(
                        json_encode($sa, JSON_THROW_ON_ERROR),
                        "drive:" . $oid,
                    ),
                ];
            }
            $grant = [
                "enabled" => $enabled,
                "active" => $active,
                "backup_name" => $backup,
                "source_id" => $source,
                "mapping_preset" => $mapping,
                "updated_at" => now(),
            ];
            $cfg = $old + ["auto_apply" => false, "canonical_source" => ""];
            $cfg = array_replace($cfg, [
                "folder_id" => $folder,
                "pattern" => $pattern,
                "interval_minutes" => $interval,
                "import_preset" => $adapter,
                "enabled" =>
                    in_array($active, $enabled, true) &&
                    isset($_POST["periodic"]),
            ]);
            if ($cfg["enabled"] && (!$folder || empty($cred["cipher"]))) {
                throw new \DomainException(
                    "Για περιοδικό έλεγχο χρειάζεται φάκελος και κλειδί Drive.",
                );
            }
            if (!in_array($active, $enabled, true)) {
                $cfg["enabled"] = false;
                $cfg["auto_apply"] = false;
            }
            transaction(function () use ($oid, $grant, $cfg, $cred) {
                setSetting("bridge_access", $grant, $oid);
                auditOfficeEvent($oid,"bridge.access.saved",["enabled"=>$grant["enabled"],"active"=>$grant["active"]]);
                setSetting("drive_source", $cfg, $oid);
                setSetting("drive_source_credentials", $cred, $oid);
                audit("bridge.office.configured", $oid, [
                    "enabled" => $grant["enabled"],
                    "active" => $grant["active"],
                ]);
            });
            if (
                ($old["folder_id"] ?? "") !== $folder ||
                ($old["import_preset"] ?? "") !== $adapter
            ) {
                setSetting("drive_source_state", [], $oid);
            }
            flash(
                "Η γέφυρα και η πηγή αποθηκεύτηκαν για το επιλεγμένο γραφείο. Δεν ξεκίνησε εισαγωγή.",
            );
        } elseif (
            in_array(
                $action,
                ["bridge-source-check", "bridge-source-queue"],
                true,
            )
        ) {
            $grant = bridgeAccess($oid);
            bridgeGuard($oid, $grant["active"] ?? "");
            if (!sourceEligible($oid)) {
                throw new \DomainException(
                    "Το γραφείο χρειάζεται ενεργή πρόσβαση εισαγωγών στο πακέτο του.",
                );
            }
            $cfg = setting("drive_source", $oid, []);
            if (empty($cfg["folder_id"])) {
                throw new \DomainException("Συνδέστε πρώτα φάκελο Drive.");
            }
            if ($action === "bridge-source-check") {
                $client = sourceClient($oid);
                $candidate = sourceCandidates($client, $cfg)[0];
                $m = $client->metadata($candidate["id"]);
                sourceVerifiedMetadata($m, $cfg["folder_id"]);
                sourceState($oid, [
                    "connection_checked_at" => now(),
                    "candidate" => [
                        "name" => $m["name"],
                        "bytes" => (int) $m["size"],
                        "modified_at" => $m["modifiedTime"],
                    ],
                    "message" =>
                        "Η πρόσβαση στον φάκελο επιβεβαιώθηκε. Δεν ξεκίνησε εισαγωγή.",
                ]);
                flash("Η σύνδεση λειτουργεί. Βρέθηκε " . $m["name"] . ".");
            } else {
                need("jobs.run");
                $creds = setting("drive_source_credentials", $oid, []);
                if (empty($creds["cipher"])) {
                    throw new \DomainException(
                        "Λείπει το κλειδί Drive του γραφείου.",
                    );
                }
                importProgress(
                    $oid,
                    "queued",
                    "Η πλατφόρμα προγραμμάτισε έλεγχο της πηγής.",
                    null,
                    null,
                    "",
                    true,
                );
                sourceState($oid, [
                    "pending" => true,
                    "status" => "queued",
                    "queued_at" => now(),
                    "message" => "Αναμονή εκτέλεσης worker για το γραφείο.",
                ]);
                flash("Η εργασία προστέθηκε στην ουρά του γραφείου.");
            }
            audit($action, $oid);
        } else {
            throw new \DomainException("Μη διαθέσιμη ενέργεια γέφυρας.");
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    bridgeFeedbackFinish(
        $oid,
        (string) ($_SESSION["flash"] ?? "Η ενέργεια ολοκληρώθηκε."),
    );
}
function bridgeAdminPanel(): string
{
    need("integrations.view");
    $runtime = is_file(ROOT . "/config/bridge.php");
    $notice = $_SESSION["bridge_notice"] ?? null;
    unset($_SESSION["bridge_notice"]);
    $s =
        ($notice
            ? '<div id="bridge-result" class="mail-feedback" role="status" tabindex="-1" data-state="' .
                e($notice["tone"]) .
                '"><p>' .
                e($notice["message"]) .
                "</p></div>"
            : "") .
        box(
            "Γέφυρες δεδομένων · κεντρική διαχείριση",
            "<p>Η πλατφόρμα ενεργοποιεί γέφυρες ανά γραφείο και συνδέει τη σωστή πηγή. Κάθε γραφείο βλέπει μόνο τις δικές του εργασίες και δεδομένα.</p>" .
                table(
                    ["Γέφυρα", "Πηγή", "Μηχανισμός"],
                    [
                        [
                            "BlueByte",
                            "BCK ή ZIP με BCK",
                            $runtime
                                ? "Δηλωμένος SQL worker · η σύνδεση επιβεβαιώνεται στην εκτέλεση"
                                : "Απαιτείται εφάπαξ εγκατάσταση ξεχωριστού SQL worker στον host",
                        ],
                        [
                            "BlueByte αναφορές",
                            "cuslst10 / rpolis06 / explis03 XML",
                            "Preset αναφορών με έλεγχο κωδικών και συσχετίσεων",
                        ],
                        [
                            "Γενική",
                            "CSV / XML / ZIP",
                            "Αποθηκευμένη αντιστοίχιση στηλών ανά γραφείο",
                        ],
                    ],
                ),
        );
    $offices = rows("SELECT id,name FROM offices ORDER BY name");
    $selected = (string) ($_GET["office"] ?? ($offices[0]["id"] ?? ""));
    $office = null;
    $data = [];
    foreach ($offices as $o) {
        $grant = bridgeAccess($o["id"]);
        $state = setting("drive_source_state", $o["id"], []) ?: [];
        $labels = [];
        foreach ($grant["enabled"] ?? [] as $key) {
            $labels[] = DATA_BRIDGES[$key] ?? $key;
        }
        $data[] = [
            e($o["name"]),
            e(implode(" · ", $labels) ?: "Δεν έχει ενεργοποιηθεί"),
            e(DATA_BRIDGES[$grant["active"] ?? ""] ?? "—"),
            e(bridgeStatusLabel($state["status"] ?? "")),
            linkTo("Διαχείριση σύνδεσης", "integrations", [
                "office" => $o["id"],
            ]),
        ];
        if ($o["id"] === $selected) {
            $office = $o;
        }
    }
    $s .= table(
        [
            "Γραφείο",
            "Ενεργές γέφυρες",
            "Επιλεγμένη πηγή",
            "Κατάσταση",
            "Διαχείριση",
        ],
        $data,
    );
    if (!$office) {
        return $s;
    }
    $s .= opsBridgeSummary($selected);
    if(can('integrations.edit'))$s.=box('Επεξεργασία κανόνων BlueByte ανά γραφείο',form('bluebyte-rule-save','<input type="hidden" name="office_id" value="'.e($selected).'">'.blueByteFilterForm($selected,true).'<p>Η αποθήκευση αλλάζει τον κανόνα για την επόμενη αξιολόγηση. Δεν τρέχει import, δεν διαγράφει ιστορικό και δεν επανενεργοποιεί την αρχική εισαγωγή όταν έχει ήδη ολοκληρωθεί.</p>'));
    $grant = bridgeAccess($selected);
    $cfg = setting("drive_source", $selected, []) ?: [];
    $cred = setting("drive_source_credentials", $selected, []) ?: [];
    $state = setting("drive_source_state", $selected, []) ?: [];
    $body =
        "<p>Ενεργοποίηση για <strong>" .
        e($office["name"]) .
        "</strong>. Οι ρυθμίσεις αφορούν αποκλειστικά αυτό το γραφείο.</p>";
    foreach (DATA_BRIDGES as $key => $label) {
        $body .= check(
            "enable_" . $key,
            $label,
            in_array($key, $grant["enabled"] ?? [], true),
        );
    }
    $presets = ["" => "Πρώτη αντιστοίχιση · εξαγωγή δομής"];
    foreach (bridgeSqlPresets() as $key => $p) {
        $presets[$key] = $p["name"];
    }
    $generic = [];
    foreach (importPresets($selected) as $key => $p) {
        if ($key !== "bluebyte_xml") {
            $generic[$key] = $p["name"];
        }
    }
    $body .=
        '<div class="tl-formgrid">' .
        select(
            "active_bridge",
            "Γέφυρα για την αυτόματη πηγή",
            DATA_BRIDGES,
            $grant["active"] ?? "bluebyte_backup",
        ) .
        select(
            "generic_preset",
            "Preset όταν επιλέγεται γενική γέφυρα",
            $generic,
            $cfg["import_preset"] ?? "standard",
        ) .
        field(
            "backup_name",
            "BlueByte · ακριβές όνομα βάσης μέσα στο backup",
            $grant["backup_name"] ??
                (mb_strtoupper($office["name"]) === "PAPANAGNOS"
                    ? "01_01048_papanagnos.bak"
                    : ""),
        ) .
        field(
            "bridge_source_id",
            "BlueByte · σταθερό όνομα πηγής",
            $grant["source_id"] ?? "bluebyte",
        ) .
        select(
            "mapping_preset",
            "BlueByte · ελεγμένη αντιστοίχιση SQL",
            $presets,
            $grant["mapping_preset"] ?? "",
        ) .
        field("drive_folder", "Φάκελος Google Drive", $cfg["folder_id"] ?? "") .
        field(
            "source_pattern",
            "Όνομα αρχείου ή φίλτρο",
            $cfg["pattern"] ?? "BBFiles*",
        ) .
        field(
            "interval_minutes",
            "Έλεγχος ανά λεπτά (5–1440)",
            $cfg["interval_minutes"] ?? 60,
            "number",
        ) .
        field(
            "service_account",
            "JSON Service Account · κενό για διατήρηση υπάρχοντος",
            "",
            "file",
        ) .
        "</div><p>Συνδεδεμένος λογαριασμός: " .
        e($cred["email"] ?? "Δεν έχει συνδεθεί") .
        ". Το ιδιωτικό κλειδί δεν εμφανίζεται.</p>" .
        check(
            "periodic",
            "Περιοδικός έλεγχος ενεργός",
            !empty($cfg["enabled"]),
        ) .
        '<input type="hidden" name="office_id" value="' .
        e($selected) .
        '">';
    if (can("integrations.edit")) {
        $s .= box(
            "Ενεργοποίηση και πηγή · " . $office["name"],
            form(
                "bridge-office-save",
                $body,
                "",
                "Αποθήκευση γέφυρας γραφείου",
                true,
            ),
        );
    }
    $progress = importProgressForDisplay($selected);
    $status = uiDetails([
        "Ενεργοποίηση" => empty($grant["enabled"])
            ? "Δεν έχει ενεργοποιηθεί"
            : "Ενεργοποιημένη",
        "Τελευταίο στάδιο" =>
            $progress["message"] ??
            ($state["message"] ?? "Δεν έχει ξεκινήσει εργασία"),
        "Τελευταία εκτέλεση (UTC)" => $progress["updated_at"] ?? null,
        "Λήψη αρχείου (UTC)" => $state["downloaded_at"] ?? null,
    ]);
    if (can("integrations.edit")) {
        $hidden =
            '<input type="hidden" name="office_id" value="' .
            e($selected) .
            '">';
        $status .=
            '<div class="tl-actions">' .
            form(
                "bridge-source-check",
                $hidden,
                "",
                "Έλεγχος σύνδεσης φακέλου",
            ) .
            (can("jobs.run")
                ? form(
                    "bridge-source-queue",
                    $hidden,
                    "",
                    "Προγραμματισμός ελέγχου και εισαγωγής",
                )
                : "") .
            sourceSchemaDownloadButton($selected, true) .
            "</div>";
    }
    $s .=
        box("Κατάσταση σύνδεσης · " . $office["name"], $status) .
        importProgressPanel($selected);
    if (can("integrations.edit")) {
        $s .= box(
            "Ελεγμένα SQL presets",
            "<p>Η πρώτη ανάγνωση παράγει τη δομή της βάσης. Η αντιστοίχιση δημιουργείται μετά τον έλεγχο των πραγματικών πεδίων και συνδέεται με το SHA-256 της δομής. Δεν ενεργοποιούνται υποθετικές αντιστοιχίσεις.</p>" .
                form(
                    "bridge-preset-import",
                    field(
                        "mapping_file",
                        "Αρχείο ελεγμένης αντιστοίχισης JSON",
                        "",
                        "file",
                        true,
                    ),
                    "",
                    "Καταχώριση SQL preset",
                    true,
                ),
        );
    }
    return $s;
}
function bridgeOfficePanel(): string
{
    $g = bridgeAccess(officeId());
    $names = [];
    foreach ($g["enabled"] ?? [] as $key) {
        $names[] = DATA_BRIDGES[$key] ?? $key;
    }
    return box(
        "Γέφυρες του γραφείου",
        "<p>" .
            e(
                implode(" · ", $names) ?:
                "Δεν έχει ενεργοποιηθεί γέφυρα από την πλατφόρμα.",
            ) .
            "</p><p>" .
            linkTo("Πηγή δεδομένων, πορεία και εισαγωγές", "imports") .
            "</p>",
    );
}

function bridgeAdminSchema(): never
{
    need("integrations.edit");
    if (!isPlatform()) {
        throw new \DomainException("Απαιτείται πλατφόρμα.");
    }
    $oid = (string) ($_GET["office"] ?? "");
    if (!one("SELECT id FROM offices WHERE id=?", [$oid])) {
        throw new \DomainException("Μη διαθέσιμο γραφείο.");
    }
    $p = sourceDirectory($oid) . "/bluebyte-schema.json";
    if (!is_file($p)) {
        throw new \DomainException("Δεν έχει αναγνωστεί η δομή της βάσης.");
    }
    audit("bridge.schema.download", $oid);
    header("Content-Type: application/json");
    header('Content-Disposition: attachment; filename="bluebyte-schema.json"');
    readfile($p);
    exit();
}

function bridgeFeedbackFinish(
    string $oid,
    string $message,
    string $tone = "saved",
): never {
    $_SESSION["bridge_notice"] = [
        "message" => $message,
        "tone" => in_array($tone, ["saved", "failed"], true) ? $tone : "failed",
    ];
    unset($_SESSION["flash"]);
    $args = preg_match('/^[a-f0-9]{32}$/D', $oid) ? ["office" => $oid] : [];
    header(
        "Location: " . url("integrations", $args) . "#bridge-result",
        true,
        303,
    );
    exit();
}

function bridgeStatusLabel(string $status): string
{
    return [
        "queued" => "Αναμονή worker",
        "checking" => "Έλεγχος πηγής",
        "downloading" => "Λήψη αρχείου",
        "unchanged" => "Χωρίς αλλαγή αρχείου",
        "awaiting_sql_export" => "Αναμονή ενεργοποίησης SQL worker",
        "needs_mapping" => "Αναμονή πρώτης αντιστοίχισης",
        "ready" => "Έτοιμο για έγκριση",
        "applied" => "Εφαρμόστηκε",
        "blocked" => "Αποκλεισμένη έκδοση",
        "identical" => "Ήδη εφαρμοσμένο",
        "failed" => "Αποτυχία εργασίας",
    ][$status] ?? "Χωρίς εκτέλεση";
}
