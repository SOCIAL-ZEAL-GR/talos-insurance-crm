<?php
declare(strict_types=1);
namespace Talos;
function importPresets(string $oid): array
{
    return [
        "bluebyte_xml" => [
            "name" => "BlueByte · XML αναφορών",
            "source_id" => "bluebyte",
            "format" => "bluebyte_xml",
        ],
        "standard" =>
            [
                "name" => "TALOS · τυποποιημένο CSV/XML",
                "source_id" => "standard",
            ] + importPresetDefault(),
    ] + (setting("import_presets", $oid, []) ?: []);
}
function selectedImportPreset(string $oid, string $key): array
{
    $all = importPresets($oid);
    if (!isset($all[$key])) {
        throw new \DomainException("Δεν βρέθηκε preset σε αυτό το γραφείο.");
    }
    return $all[$key];
}
function adapterFiles(string $path, string $name): array
{
    if (filesize($path) > 20 * 1024 * 1024) {
        throw new \DomainException("Το σύνολο CSV/XML υπερβαίνει τα 20 MB.");
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (in_array($ext, ["csv", "xml"], true)) {
        return [["name" => basename($name), "raw" => file_get_contents($path)]];
    }
    if ($ext !== "zip") {
        throw new \DomainException("Επιλέξτε CSV, XML ή ZIP με CSV/XML.");
    }
    $zip = new \ZipArchive();
    if ($zip->open($path) !== true) {
        throw new \DomainException("Μη έγκυρο ZIP.");
    }
    $files = [];
    $bytes = 0;
    try {
        if ($zip->numFiles > 30) {
            throw new \DomainException("Υπερβολικά στοιχεία ZIP.");
        }
        $seen = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            $n = $s["name"];
            if (
                str_contains($n, "\\") ||
                str_contains($n, "\0") ||
                preg_match('#(^/|(^|/)\.\.(/|$)|:)#', $n)
            ) {
                throw new \DomainException("Μη ασφαλής διαδρομή ZIP.");
            }
            if (str_ends_with($n, "/")) {
                continue;
            }
            if (
                !in_array(
                    strtolower(pathinfo($n, PATHINFO_EXTENSION)),
                    ["csv", "xml"],
                    true,
                )
            ) {
                throw new \DomainException(
                    "Το ZIP αυτού του preset πρέπει να περιέχει μόνο CSV/XML.",
                );
            }
            $zip->getExternalAttributesIndex($i, $ops, $attributes);
            if (
                (($attributes >> 16) & 0170000) === 0120000 ||
                !empty($s["encryption_method"])
            ) {
                throw new \DomainException(
                    "Δεν επιτρέπονται σύνδεσμοι ή κρυπτογραφημένα στοιχεία ZIP.",
                );
            }
            $key = strtolower($n);
            if (isset($seen[$key])) {
                throw new \DomainException("Διπλό όνομα αρχείου ZIP.");
            }
            $seen[$key] = true;
            $bytes += (int) $s["size"];
            if ($bytes > 20 * 1024 * 1024 || count($files) >= 10) {
                throw new \DomainException(
                    "ZIP: όριο 10 αρχείων / 20 MB αποσυμπιεσμένα.",
                );
            }
            $raw = $zip->getFromIndex($i);
            if (
                $raw === false ||
                strlen($raw) !== $s["size"] ||
                sprintf("%u", crc32($raw)) !== sprintf("%u", $s["crc"])
            ) {
                throw new \DomainException("Αποτυχία ακεραιότητας ZIP.");
            }
            $files[] = ["name" => basename($n), "raw" => $raw];
        }
        return $files;
    } finally {
        $zip->close();
    }
}
function presetAction(string $action): never
{
    if (isPlatform() || isPortal() || !user()["folders_all"]) {
        throw new \DomainException("Απαιτείται πλήρης πρόσβαση γραφείου.");
    }
    guardFeature("imports");
    $oid = officeId();
    if ($action === "import-preset-save") {
        need("imports.configure");
        bridgeGuard($oid, "generic");
        $id = input("preset_id", 40);
        if (
            !preg_match('/^[a-z0-9_-]{1,40}$/D', $id) ||
            in_array($id, ["standard", "bluebyte_xml"], true)
        ) {
            throw new \DomainException(
                "Χρησιμοποιήστε νέο ID preset με λατινικά γράμματα, αριθμούς και παύλες.",
            );
        }
        $all = setting("import_presets", $oid, []) ?: [];
        if (!isset($all[$id]) && count($all) >= 20) {
            throw new \DomainException("Όριο 20 προσαρμοσμένων presets.");
        }
        $p = [
            "name" => required("preset_name", 100),
            "source_id" => required("preset_source", 150),
            "format" => "flat",
            "delimiter" => input("delimiter", 3),
            "encoding" => input("encoding", 20),
            "date_format" => input("date_format", 10),
            "decimal" => input("decimal", 1),
            "mapping" => [],
        ];
        if (
            !in_array($p["delimiter"], [";", ",", "TAB"], true) ||
            !in_array($p["encoding"], ["UTF-8", "Windows-1253"], true) ||
            !in_array($p["date_format"], ["Y-m-d", "d/m/Y", "d.m.Y"], true) ||
            !in_array($p["decimal"], [".", ","], true)
        ) {
            throw new \DomainException("Μη έγκυρες επιλογές preset.");
        }
        foreach (IMPORT_FIELDS as $key => $label) {
            $p["mapping"][$key] = input("map_" . $key, 150);
        }
        if (
            empty($p["mapping"]["customer_id"]) ||
            empty($p["mapping"]["full_name"])
        ) {
            throw new \DomainException(
                "Αντιστοιχίστε τουλάχιστον κωδικό και όνομα πελάτη.",
            );
        }
        $all[$id] = $p;
        setSetting("import_presets", $all, $oid);
        sourceAudit($oid, "import.preset.saved", $id);
        flash("Η αντιστοίχιση αποθηκεύτηκε για το γραφείο.");
        redirect("imports", ["preset" => $id]);
    }
    need("imports.run");
    $lock = sourceLock($oid);
    try {
        $presetId = required("preset", 40);
        $preset = selectedImportPreset($oid, $presetId);
        bridgeGuard(
            $oid,
            $presetId === "bluebyte_xml" ? "bluebyte_xml" : "generic",
        );
        $source = $preset["source_id"];
        $generated = required("export_version", 40);
        // No invented export date. Validate full timestamp through the canonical validator later.
        if (
            !preg_match(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/D',
                $generated,
            )
        ) {
            throw new \DomainException(
                "Δώστε ώρα έκδοσης με ζώνη, π.χ. 2026-11-01T10:00:00+02:00.",
            );
        }
        $dir = sourceDirectory($oid) . "/file-job";
        if (is_dir($dir)) {
            throw new \DomainException(
                "Υπάρχει ήδη σύνολο αρχείων στην ουρά. Περιμένετε την εκτέλεση του worker.",
            );
        }
        $upload = $_FILES["import_files"] ?? [];
        $names = $upload["name"] ?? [];
        if (!is_array($names) || !$names || count($names) > 10) {
            throw new \DomainException("Επιλέξτε έως 10 αρχεία CSV/XML ή ZIP.");
        }
        $temp = sourceDirectory($oid) . "/job-" . uid();
        mkdir($temp, 0700);
        try {
            $files = [];
            $total = 0;
            foreach ($names as $i => $name) {
                $total += (int) $upload["size"][$i];
                if (
                    $upload["error"][$i] !== UPLOAD_ERR_OK ||
                    $total > 20 * 1024 * 1024 ||
                    !in_array(
                        strtolower(pathinfo($name, PATHINFO_EXTENSION)),
                        ["csv", "xml", "zip"],
                        true,
                    )
                ) {
                    throw new \DomainException(
                        "Αποτυχία upload: μόνο CSV/XML/ZIP, συνολικά έως 20 MB.",
                    );
                }
                $target = $temp . "/file-" . $i;
                if (!move_uploaded_file($upload["tmp_name"][$i], $target)) {
                    throw new \RuntimeException(
                        "Could not save import upload.",
                    );
                }
                chmod($target, 0600);
                $files[] = ["path" => "file-" . $i, "name" => basename($name)];
            }
            $job = [
                "preset" => $preset,
                "preset_id" => $presetId,
                "source_id" => $source,
                "generated_at" => $generated,
                "files" => $files,
                "queued_at" => now(),
            ];
            file_put_contents(
                $temp . "/job.json",
                json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            );
            chmod($temp . "/job.json", 0600);
            if (!rename($temp, $dir)) {
                throw new \RuntimeException("Could not queue import.");
            }
            importProgress(
                $oid,
                "queued",
                "Τα αρχεία αποθηκεύτηκαν. Αναμονή ελέγχου από τον worker.",
                null,
                null,
                "",
                true,
            );
            sourceAudit($oid, "import.files.queued", null, [
                "files" => count($files),
                "preset" => $presetId,
            ]);
        } finally {
            if (is_dir($temp)) {
                foreach (glob($temp . "/*") as $p) {
                    unlink($p);
                }
                rmdir($temp);
            }
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    flash("Το σύνολο προστέθηκε στην ουρά. Η πορεία ενημερώνεται αυτόματα.");
    redirect("imports");
}
function runScheduledFileImports(): array
{
    if (PHP_SAPI !== "cli") {
        throw new \DomainException("Απαιτείται CLI.");
    }
    if (is_file(storage("maintenance.lock"))) {
        return [];
    }
    $results = [];
    foreach (rows("SELECT id FROM offices") as $office) {
        $oid = $office["id"];
        $dir = sourceDirectory($oid) . "/file-job";
        if (!is_file($dir . "/job.json")) {
            continue;
        }
        try {
            $lock = sourceLock($oid);
        } catch (\DomainException) {
            continue;
        }
        try {
            if (!sourceEligible($oid)) {
                throw new \DomainException(
                    "Η πρόσβαση εισαγωγών του γραφείου δεν είναι ενεργή.",
                );
            }
            $job = json_decode(
                file_get_contents($dir . "/job.json"),
                true,
                32,
                JSON_THROW_ON_ERROR,
            );
            bridgeGuard(
                $oid,
                ($job["preset_id"] ?? "") === "bluebyte_xml"
                    ? "bluebyte_xml"
                    : "generic",
            );
            importProgress($oid, "reading", "Ανάγνωση αρχείων του συνόλου.");
            $files = [];
            foreach ($job["files"] as $f) {
                if (!preg_match('/^file-[0-9]+$/D', $f["path"])) {
                    throw new \RuntimeException("Invalid private job.");
                }
                $files = array_merge(
                    $files,
                    adapterFiles($dir . "/" . $f["path"], $f["name"]),
                );
            }
            $v = normalizeImportFiles(
                $files,
                $job["preset"],
                $job["source_id"],
                $job["generated_at"],
                fn(...$args) => importProgress($oid, ...$args),
            );
            importProgress(
                $oid,
                "validating",
                "Έλεγχος κωδικών, ποσών και συσχετίσεων.",
            );
            $run = previewImportForOffice($v["raw"], $oid);
            $r = one(
                "SELECT status,report FROM import_runs WHERE id=? AND office_id=?",
                [$run, $oid],
            );
            $report = json_decode($r["report"], true) + [
                "warnings" => $v["warnings"],
                "preset" => $job["preset_id"],
                "rows" => $v["rows"],
            ];
            update(
                "import_runs",
                [
                    "report" => json_encode(
                        $report,
                        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                    ),
                ],
                $run,
            );
            $stage = match ($r["status"]) {
                "blocked" => "blocked",
                "identical" => "unchanged",
                default => "ready",
            };
            importProgress(
                $oid,
                $stage,
                $r["status"] === "ready"
                    ? "Ο έλεγχος ολοκληρώθηκε: " .
                        $report["customers"] .
                        " πελάτες, " .
                        $report["policies"] .
                        " συμβόλαια. Περιμένει έγκριση στον πίνακα εισαγωγών."
                    : ($r["status"] === "blocked"
                        ? "Η έκδοση είναι παλαιότερη ή συγκρούεται. Δεν ενημερώθηκε η βάση."
                        : "Το ίδιο περιεχόμενο έχει ήδη εφαρμοστεί."),
            );
            $results[$oid] = $stage;
        } catch (\Throwable $e) {
            $message =
                $e instanceof \DomainException
                    ? $e->getMessage()
                    : "Η ανάγνωση αρχείων δεν ολοκληρώθηκε. Ελέγξτε το ιστορικό.";
            importProgress($oid, "failed", $message);
            sourceAudit($oid, "import.files.failed", null, [
                "type" => get_class($e),
            ]);
            $results[$oid] = "failed";
        } finally {
            foreach (glob($dir . "/*") as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
            rmdir($dir);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
    return $results;
}
function importPresetPanel(): string
{
    if (!user()["folders_all"]) {
        return "";
    }
    $oid = officeId();
    $presets = array_filter(
        importPresets($oid),
        fn($p, $key) => bridgePresetAllowed($oid, $key),
        ARRAY_FILTER_USE_BOTH,
    );
    if (!$presets) {
        return box(
            "Εισαγωγές με γέφυρα",
            "<p>Η πλατφόρμα πρέπει να ενεργοποιήσει τη γέφυρα BlueByte XML ή CSV/XML για αυτό το γραφείο.</p>",
        );
    }
    $options = [];
    foreach ($presets as $key => $p) {
        $options[$key] = $p["name"] . " · πηγή: " . $p["source_id"];
    }
    $selected = (string) ($_GET["preset"] ?? "bluebyte_xml");
    if (!isset($presets[$selected])) {
        $selected = array_key_first($presets);
    }
    $body =
        "<p>Για BlueByte επιλέξτε μαζί τα XML πελατών, συμβολαίων και λήξεων. Εναλλακτικά, CSV/XML με τις στήλες του αποθηκευμένου preset. Ο πρώτος έλεγχος δεν αλλάζει το πελατολόγιο.</p>" .
        select("preset", "Preset / αντιστοίχιση πηγής", $options, $selected) .
        field(
            "export_version",
            "Ημερομηνία/ώρα έκδοσης των δεδομένων με ζώνη (YYYY-MM-DDTHH:MM:SS+02:00)",
            "",
            "text",
            true,
        ) .
        '<label class="tl-field">Αρχεία (έως 10 / 20 MB συνολικά)<input type="file" name="import_files[]" accept=".csv,.xml,.zip" multiple required></label>';
    $s = box(
        "Εισαγωγή CSV / XML με preset",
        form(
            "import-files-queue",
            $body,
            "",
            "Προγραμματισμός ελέγχου αρχείων",
            true,
        ),
    );
    $s .=
        '<p>Υποδείγματα: <a href="' .
        e(basePath() . "/assets/import-samples/customers-policies.csv") .
        '" download>CSV</a> · <a href="' .
        e(basePath() . "/assets/import-samples/customers-policies.xml") .
        '" download>XML</a>. Οι ημερομηνίες και τα ποσά ακολουθούν το preset. Οι κωδικοί είναι υποχρεωτικοί.</p>';
    if (!can("imports.configure") || !bridgeAllowed($oid, "generic")) {
        return $s;
    }
    $custom = setting("import_presets", $oid, []) ?: [];
    $edit = $custom[$selected] ?? importPresetDefault();
    $list = "";
    foreach ($custom as $key => $p) {
        $list .=
            "<li>" .
            linkTo($p["name"], "imports", ["preset" => $key]) .
            "</li>";
    }
    $body =
        "<p>Αποθηκεύεται μόνο στο συγκεκριμένο γραφείο. Γράψτε την ακριβή επικεφαλίδα CSV ή το όνομα του πεδίου XML για κάθε στοιχείο. Κενή αντιστοίχιση σημαίνει ότι το πεδίο δεν αποστέλλεται και δεν αντικαθιστά το υπάρχον.</p><ul>" .
        $list .
        '</ul><div class="tl-formgrid">' .
        field(
            "preset_id",
            "ID preset",
            isset($custom[$selected]) ? $selected : "",
        ) .
        field("preset_name", "Όνομα preset", $edit["name"] ?? "") .
        field(
            "preset_source",
            "Σταθερό όνομα πηγής",
            $edit["source_id"] ?? "",
        ) .
        select(
            "delimiter",
            "Διαχωριστικό CSV",
            [";" => "Ελληνικό ερωτηματικό ;", "," => "Κόμμα ,", "TAB" => "Tab"],
            $edit["delimiter"],
        ) .
        select(
            "encoding",
            "Κωδικοποίηση CSV",
            ["UTF-8" => "UTF-8", "Windows-1253" => "Windows-1253"],
            $edit["encoding"],
        ) .
        select(
            "date_format",
            "Μορφή ημερομηνιών",
            [
                "Y-m-d" => "2026-11-01",
                "d/m/Y" => "01/11/2026",
                "d.m.Y" => "01.11.2026",
            ],
            $edit["date_format"],
        ) .
        select(
            "decimal",
            "Δεκαδικά ποσών",
            ["." => "Τελεία: 1234.56", "," => "Κόμμα: 1234,56"],
            $edit["decimal"],
        );
    foreach (IMPORT_FIELDS as $key => $label) {
        $body .= field("map_" . $key, $label, $edit["mapping"][$key] ?? "");
    }
    return $s .
        box(
            "Αποθηκευμένη αντιστοίχιση στηλών",
            form(
                "import-preset-save",
                $body . "</div>",
                "",
                "Αποθήκευση preset",
            ),
        );
}
