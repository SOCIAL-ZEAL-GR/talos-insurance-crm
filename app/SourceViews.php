<?php
declare(strict_types=1);
namespace Talos;
function sourceAction(string $action): never
{
    if (isPlatform() || isPortal()) {
        throw new \DomainException(
            "Η πηγή συνδέεται μέσα από το συγκεκριμένο γραφείο.",
        );
    }
    if (!user()["folders_all"]) {
        throw new \DomainException(
            "Η πηγή απαιτεί πρόσβαση σε όλους τους φακέλους του γραφείου.",
        );
    }
    need("imports.view");
    if ($action === "source-save") {
        need("imports.configure");
        need("integrations.edit");
    } else {
        need("imports.run");
    }
    guardFeature("imports");
    $oid = officeId();
    try {
        $lock = sourceLock($oid);
    } catch (\DomainException $e) {
        $_SESSION["source_notice"] = $e->getMessage();
        header("Location: " . url("imports") . "#source-result", true, 303);
        exit();
    }
    try {
        if ($action === "source-save") {
            need("imports.configure");
            need("integrations.edit");
            $folder = driveFolderId(required("drive_folder", 500));
            $pattern = required("source_pattern", 150);
            if (str_contains($pattern, "/") || str_contains($pattern, "\\")) {
                throw new \DomainException(
                    "Το φίλτρο ονόματος δεν περιλαμβάνει διαδρομή. Χρησιμοποιήστε π.χ. BBFiles*.bck ή talos-export.zip.",
                );
            }
            $interval = boundedInt("interval_minutes", 5, 1440);
            $canonical = input("canonical_source", 150);
            $adapter = input("import_preset", 40);
            $grant = bridgeAccess($oid);
            $backup = array_key_exists('backup_name', $_POST)
                ? input('backup_name', 180) : ($grant['backup_name'] ?? '');
            if ($backup !== '') $backup = validateBackupSelector($backup);
            if ($adapter !== "") {
                selectedImportPreset($oid, $adapter);
                bridgeGuard(
                    $oid,
                    $adapter === "bluebyte_xml" ? "bluebyte_xml" : "generic",
                );
            }
            $auto = isset($_POST["auto_apply"]);
            if (
                $auto &&
                !one(
                    "SELECT id FROM import_sources WHERE office_id=? AND name=? AND last_generated_at IS NOT NULL",
                    [$oid, $canonical],
                )
            ) {
                throw new \DomainException(
                    "Πρώτα εφαρμόστε χειροκίνητα ένα ελεγμένο export της πηγής και μετά ενεργοποιήστε αυτόματη εφαρμογή.",
                );
            }
            $cred = setting("drive_source_credentials", $oid, []) ?: [];
            if (isset($_POST["clear_drive_key"])) {
                $cred = [];
            }
            $file = $_FILES["service_account"] ?? null;
            if ($file && $file["error"] !== UPLOAD_ERR_NO_FILE) {
                if ($file["error"] !== UPLOAD_ERR_OK || $file["size"] > 65536) {
                    throw new \DomainException(
                        "Επιλέξτε JSON Service Account έως 64 KB.",
                    );
                }
                $sa = validateServiceAccount(
                    file_get_contents($file["tmp_name"]),
                );
                $cred = [
                    "email" => $sa["client_email"],
                    "cipher" => secretSeal(
                        json_encode($sa, JSON_THROW_ON_ERROR),
                        "drive:" . $oid,
                    ),
                ];
            }
            if (isset($_POST["enabled"]) && empty($cred["cipher"])) {
                throw new \DomainException(
                    "Συνδέστε πρώτα το κλειδί Google Drive.",
                );
            }
            $old = setting("drive_source", $oid, []) ?: [];
            $cfg = [
                "folder_id" => $folder,
                "pattern" => $pattern,
                "interval_minutes" => $interval,
                "enabled" => isset($_POST["enabled"]),
                "auto_apply" => $auto,
                "canonical_source" => $canonical,
                "import_preset" => $adapter,
            ];
            blueByteSaveFilter($oid);
            // Office users may configure their database selector, never bridge grants or source identity.
            if ($backup !== ($grant['backup_name'] ?? '')) {
                setSetting('bridge_access', array_replace($grant, ['backup_name' => $backup]), $oid);
            }
            setSetting("drive_source_credentials", $cred, $oid);
            setSetting("drive_source", $cfg, $oid);
            $mode =
                $adapter === ""
                    ? "bluebyte_backup"
                    : ($adapter === "bluebyte_xml"
                        ? "bluebyte_xml"
                        : "generic");
            if (bridgeAllowed($oid, $mode)) {
                setSetting(
                    "bridge_access",
                    array_replace(bridgeAccess($oid), ["active" => $mode]),
                    $oid,
                );
            }
            if (
                ($old["folder_id"] ?? "") !== $folder ||
                ($old["pattern"] ?? "") !== $pattern ||
                ($old["import_preset"] ?? "") !== $adapter
            ) {
                setSetting("drive_source_state", [], $oid);
            }
            sourceState($oid, [
                "pending" => false,
                "message" =>
                    "Η πηγή αποθηκεύτηκε. Κάντε έλεγχο πρόσβασης και προγραμματίστε την πρώτη λήψη.",
            ]);
            sourceAudit($oid, "source.configured", null, [
                "key_updated" => $file && $file["error"] === UPLOAD_ERR_OK,
            ]);
        } elseif ($action === "source-check") {
            need("imports.run");
            $cfg = setting("drive_source", $oid, []);
            if (empty($cfg["folder_id"])) {
                throw new \DomainException(
                    "Αποθηκεύστε πρώτα τον φάκελο πηγής.",
                );
            }
            $client = sourceClient($oid);
            $files = sourceCandidates($client, $cfg);
            $chosen = $client->metadata($files[0]["id"]);
            sourceVerifiedMetadata($chosen, $cfg["folder_id"]);
            sourceState($oid, [
                "connection_checked_at" => now(),
                "candidate" => [
                    "name" => $chosen["name"],
                    "bytes" => (int) $chosen["size"],
                    "modified_at" => $chosen["modifiedTime"],
                ],
                "message" =>
                    "Η σύνδεση λειτουργεί. Βρέθηκε " .
                    $chosen["name"] .
                    " (" .
                    number_format(
                        (int) $chosen["size"] / 1024 / 1024,
                        1,
                        ",",
                        ".",
                    ) .
                    " MB). Δεν ξεκίνησε λήψη ή εισαγωγή.",
            ]);
            sourceAudit($oid, "source.connection.checked");
        } elseif ($action === "source-queue") {
            need("imports.run");
            $cfg = setting("drive_source", $oid, []);
            $cred = setting("drive_source_credentials", $oid, []);
            if (empty($cfg["folder_id"]) || empty($cred["cipher"])) {
                throw new \DomainException(
                    "Συνδέστε πρώτα φάκελο και διαπιστευτήρια Google Drive.",
                );
            }
            importProgress(
                $oid,
                "queued",
                "Αναμονή προγραμματισμένου worker.",
                null,
                null,
                "",
                true,
            );
            sourceState($oid, [
                "status" => "queued",
                "pending" => true,
                "queued_at" => now(),
                "message" =>
                    "Η εργασία καταχωρίστηκε. Περιμένει την προγραμματισμένη εργασία PHP source-worker.php· θα ελεγχθεί η πηγή και θα χρησιμοποιηθεί το τελευταίο ελεγμένο αντίγραφο αν δεν έχει αλλάξει.",
            ]);
            sourceAudit($oid, "source.queued");
        } else {
            throw new \DomainException("Μη διαθέσιμη ενέργεια πηγής.");
        }
    } catch (\Throwable $e) {
        if ($e instanceof \DomainException) {
            sourceState($oid, ["message" => $e->getMessage()]);
        } else {
            throw $e;
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    header("Location: " . url("imports") . "#source-result", true, 303);
    exit();
}
function sourcePanel(): string
{
    if (isPlatform() || isPortal()) {
        return "";
    }
    if (!user()["folders_all"]) {
        return "<p>Η διαχείριση πηγής δεδομένων απαιτεί πρόσβαση σε όλους τους φακέλους.</p>";
    }
    $oid = officeId();
    $cfg = setting("drive_source", $oid, []) ?: [];
    $cred = setting("drive_source_credentials", $oid, []) ?: [];
    $state = sourceDisplayState(
        $oid,
        setting("drive_source_state", $oid, []) ?: [],
    );
    $folder = $cfg["folder_id"] ?? "";
    if (!$folder) {
        $pref = setting("integration_preferences", $oid, []);
        try {
            $folder = driveFolderId($pref["source_url"] ?? "");
        } catch (\Throwable) {
        }
    }
    $body =
        '<p>Ιδιωτικός φάκελος Google Drive. Επιλέγεται το νεότερα τροποποιημένο αρχείο του φίλτρου και ελέγχεται η έκδοση περιεχομένου πριν από εφαρμογή.</p><div class="tl-formgrid">' .
        field("drive_folder", "Σύνδεσμος ή ID φακέλου Drive", $folder) .
        field(
            "source_pattern",
            "Όνομα αρχείου ή φίλτρο",
            $cfg["pattern"] ?? "*",
        ) .
        field(
            "interval_minutes",
            "Έλεγχος ανά λεπτά (5–1440)",
            $cfg["interval_minutes"] ?? 60,
            "number",
        ) .
        "</div>";
    $adapters = ["" => "BlueByte backup / TALOS JSON"];
    foreach (importPresets($oid) as $key => $preset) {
        if (bridgePresetAllowed($oid, $key)) {
            $adapters[$key] = $preset["name"];
        }
    }
    $body .= select(
        "import_preset",
        "Γέφυρα / τύπος αρχείου πηγής",
        $adapters,
        $cfg["import_preset"] ?? "",
    );
    $body .= field('backup_name', 'Βάση μέσα στο backup · όνομα ή φίλτρο .bak', bridgeAccess($oid)['backup_name'] ?? '')
        . '<small>Για ZIP με ημερομηνία/ώρα στο όνομα της βάσης, π.χ. *.01_01048_PAPANAGNOS.bak. Πρέπει να ταιριάζει ακριβώς ένα αρχείο. Το φίλτρο αφορά την εσωτερική βάση, όχι το ZIP στο Drive.</small>';
    $options = ["" => "Πρώτη εισαγωγή με έλεγχο"];
    foreach (
        rows(
            "SELECT name FROM import_sources WHERE office_id=? AND last_generated_at IS NOT NULL ORDER BY name",
            [$oid],
        )
        as $r
    ) {
        $options[$r["name"]] = $r["name"];
    }
    $body .=
        select(
            "canonical_source",
            "Ελεγμένη πηγή για αυτόματη εφαρμογή",
            $options,
            $cfg["canonical_source"] ?? "",
        ) .
        check(
            "enabled",
            "Περιοδικός έλεγχος ενεργός",
            !empty($cfg["enabled"]),
        ) .
        check(
            "auto_apply",
            "Αυτόματη εφαρμογή νεότερων δεδομένων μετά την πρώτη χειροκίνητη εισαγωγή",
            !empty($cfg["auto_apply"]),
        );
    $body .= blueByteFilterForm($oid);
    $body .=
        "<fieldset><legend>Πρόσβαση Google Drive</legend><p>Κοινοποιήστε μόνο τον φάκελο πηγής, ως Αναγνώστη, στο email του Service Account. Δεν απαιτείται δημόσια κοινοποίηση.</p>" .
        (!empty($cred["email"])
            ? "<p>Συνδεδεμένος λογαριασμός: <strong>" .
                e($cred["email"]) .
                "</strong></p>"
            : "<p>Δεν έχει συνδεθεί λογαριασμός υπηρεσίας.</p>") .
        field(
            "service_account",
            "Αρχείο JSON Service Account έως 64 KB",
            "",
            "file",
        ) .
        check("clear_drive_key", "Διαγραφή αποθηκευμένου κλειδιού Google") .
        "<small>Το ιδιωτικό κλειδί αποθηκεύεται κρυπτογραφημένο. Αν δεν επιλέξετε νέο αρχείο, διατηρείται το υπάρχον.</small></fieldset>";
    $s = box(
        "Συγχρονισμός φακέλου Google Drive",
        can("imports.configure") && can("integrations.edit")
            ? form("source-save", $body, "", "Αποθήκευση πηγής", true)
            : "<fieldset disabled>" . $body . "</fieldset>",
    );
    $effective = $state["status"] ?? "not_configured";
    if (!empty($state["last_run_id"])) {
        $r = one("SELECT status FROM import_runs WHERE id=? AND office_id=?", [
            $state["last_run_id"],
            $oid,
        ]);
        if (($r["status"] ?? "") === "applied" && $effective === "ready") {
            $effective = "applied";
            $state["message"] =
                "Η ελεγμένη εισαγωγή εφαρμόστηκε. Αναμένεται η επόμενη έκδοση της πηγής.";
        }
    }
    $labels = [
        "not_configured" => "Πηγή προς ρύθμιση",
        "queued" => "Αναμονή worker",
        "checking" => "Έλεγχος φακέλου",
        "downloading" => "Λήψη αρχείου",
        "unchanged" => "Χωρίς νέα έκδοση",
        "awaiting_sql_export" => "Γέφυρα BlueByte · αναμονή αρχικής σύνδεσης",
        "needs_mapping" => "Γέφυρα BlueByte · αναμονή πρώτης αντιστοίχισης",
        "ready" => "Αναμονή ελέγχου και εφαρμογής",
        "applied" => "Εφαρμόστηκε στη βάση TALOS",
        "blocked" => "Παλαιότερη ή συγκρουόμενη έκδοση",
        "identical" => "Ήδη εφαρμοσμένο περιεχόμενο",
        "failed" => "Η εργασία δεν ολοκληρώθηκε",
    ];
    $tone = match ($effective) {
        "failed" => "failed",
        "blocked" => "blocked",
        "awaiting_sql_export",
        "needs_mapping",
        "ready",
        "queued",
        "checking",
        "downloading"
            => "queued",
        "applied" => "submitted",
        "unchanged", "identical" => "saved",
        default => "idle",
    };
    $feedback =
        '<div id="source-result" class="mail-feedback" data-state="' .
        e($tone) .
        '" role="status" tabindex="-1"><h3>' .
        e($labels[$effective] ?? $effective) .
        "</h3><p>" .
        e(
            $_SESSION["source_notice"] ??
                ($state["message"] ??
                    "Αποθηκεύστε την πηγή και ελέγξτε την πρόσβαση."),
        ) .
        "</p></div>";
    unset($_SESSION["source_notice"]);
    $feedback .= uiDetails([
        "Τελευταίος έλεγχος (UTC)" => $state["checked_at"] ?? null,
        "Τελευταία επιτυχής λήψη (UTC)" => $state["downloaded_at"] ?? null,
        "Ελεγμένο αρχείο" => $state["remote_name"] ?? null,
        "Ώρα backup στην κεφαλίδα (UTC)" =>
            $state["archive_created_at"] ?? null,
        "Ώρα SQL backup (UTC)" =>
            $state["report"]["business_generated_at"] ?? null,
        "SHA-256" => $state["sha256"] ?? null,
    ]);
    if (!empty($state["candidate"])) {
        $feedback .=
            "<p>Αρχείο που βρέθηκε: " .
            e($state["candidate"]["name"]) .
            " · " .
            e(
                number_format(
                    $state["candidate"]["bytes"] / 1024 / 1024,
                    1,
                    ",",
                    ".",
                ),
            ) .
            " MB</p>";
    }
    $report = $state["report"] ?? [];
    if (($report["kind"] ?? "") === "bluebyte_backup") {
        $feedback .=
            "<p><strong>Περιεχόμενα backup:</strong> " .
            (int) $report["reports"] .
            " αναφορές, " .
            count($report["databases"]) .
            " βάσεις SQL Server, " .
            e(
                number_format(
                    $report["expanded_bytes"] / 1024 / 1024,
                    1,
                    ",",
                    ".",
                ),
            ) .
            " MB αποσυμπιεσμένα.</p><p>Η γέφυρα BlueByte διαβάζει τα δεδομένα σε ξεχωριστό SQL Server. Η πρώτη ενεργοποίηση και η αντιστοίχιση γίνονται από τον διαχειριστή εγκατάστασης. Η εισαγωγή ολοκληρώνεται μόνο όταν εμφανιστεί εφαρμογή στη βάση TALOS.</p>";
    }
    $actions = "";
    if (can("imports.run")) {
        $actions .=
            form("source-check", "", "", "Έλεγχος πρόσβασης φακέλου") .
            form("source-queue", "", "", "Προγραμματισμός λήψης και ελέγχου");
    }
    $actions .= sourceSchemaDownloadButton($oid);
    if ($actions !== "") {
        $feedback .=
            '<div class="tl-actions" data-source-actions>' .
            $actions .
            "</div>";
    }
    $feedback .=
        '<p><a class="tl-button" href="' .
        e(url("imports")) .
        '#source-result">Ανανέωση κατάστασης συγχρονισμού</a></p>';
    $heartbeat = setting("source_worker_heartbeat", "platform", []);
    $feedback .=
        "<p>Τελευταία εκτέλεση worker: " .
        e($heartbeat["at"] ?? "Δεν έχει καταγραφεί") .
        " UTC.</p><p>Στο Plesk προσθέστε προγραμματισμένη εργασία PHP για το <code>bin/source-worker.php</code>, π.χ. κάθε 5 λεπτά. Μεγάλα αρχεία κατεβαίνουν στον worker, όχι μέσα στο αίτημα της σελίδας.</p>";
    return $s . box("Κατάσταση συγχρονισμού", $feedback);
}
