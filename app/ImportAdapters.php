<?php
declare(strict_types=1);
namespace Talos;
const IMPORT_FIELDS = [
    "customer_id" => "Κωδικός πελάτη",
    "full_name" => "Ονοματεπώνυμο / επωνυμία",
    "email" => "Email",
    "phone" => "Τηλέφωνο",
    "mobile" => "Κινητό",
    "address" => "Διεύθυνση",
    "city" => "Πόλη",
    "policy_id" => "Σταθερός κωδικός εγγραφής συμβολαίου",
    "number" => "Αριθμός συμβολαίου",
    "insurer" => "Ασφαλιστική",
    "branch" => "Κλάδος",
    "insured_object" => "Ασφαλισμένο αντικείμενο",
    "starts_on" => "Έναρξη",
    "expires_on" => "Λήξη",
    "gross_premium" => "Μικτά ασφάλιστρα",
    "net_premium" => "Καθαρά ασφάλιστρα",
    "coverage_name" => "Κάλυψη",
    "sum_insured" => "Ασφαλισμένο κεφάλαιο",
    "deductible" => "Απαλλαγή",
    "terms" => "Όροι",
];
function importPresetDefault(): array
{
    return [
        "format" => "flat",
        "delimiter" => ";",
        "encoding" => "UTF-8",
        "date_format" => "Y-m-d",
        "decimal" => ".",
        "mapping" => array_combine(
            array_keys(IMPORT_FIELDS),
            array_keys(IMPORT_FIELDS),
        ),
    ];
}
function importXml(string $raw): \DOMDocument
{
    if (!class_exists("DOMDocument")) {
        throw new \DomainException(
            "Για XML χρειάζεται η επέκταση PHP XML/DOM.",
        );
    }
    // Reject all DTDs, not merely network entities. No LIBXML_NOENT or XInclude.
    if (
        strlen($raw) > 20 * 1024 * 1024 ||
        preg_match("/<!DOCTYPE|<!ENTITY/i", $raw)
    ) {
        throw new \DomainException(
            "Το XML είναι υπερβολικό ή περιέχει μη επιτρεπόμενο DTD.",
        );
    }
    $old = libxml_use_internal_errors(true);
    try {
        $doc = new \DOMDocument();
        if (!$doc->loadXML($raw, LIBXML_NONET | LIBXML_NOBLANKS)) {
            throw new \DomainException("Μη έγκυρη δομή XML.");
        }
        return $doc;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($old);
    }
}
function importCsvRows(string $raw, array $preset): array
{
    if (($preset["encoding"] ?? "UTF-8") === "Windows-1253") {
        $raw = sourceCp1253($raw);
    }
    if (!mb_check_encoding($raw, "UTF-8")) {
        throw new \DomainException(
            "Το αρχείο δεν είναι UTF-8. Επιλέξτε τη σωστή κωδικοποίηση στο preset.",
        );
    }
    $raw = preg_replace('/^\xEF\xBB\xBF/', "", $raw);
    $delimiter = $preset["delimiter"] ?? ";";
    if ($delimiter === "TAB") {
        $delimiter = "\t";
    }
    if (!in_array($delimiter, [",", ";", "\t"], true)) {
        throw new \DomainException("Μη επιτρεπόμενο διαχωριστικό CSV.");
    }
    $f = fopen("php://temp", "w+");
    fwrite($f, $raw);
    rewind($f);
    try {
        $headers = fgetcsv($f, 0, $delimiter, '"', "");
        if (!$headers || count($headers) > 100) {
            throw new \DomainException(
                "Λείπουν ή είναι υπερβολικές οι στήλες CSV.",
            );
        }
        $headers = array_map(fn($x) => trim((string) $x), $headers);
        if (
            in_array("", $headers, true) ||
            count(array_unique($headers)) !== count($headers)
        ) {
            throw new \DomainException(
                "Το CSV έχει κενές ή διπλές επικεφαλίδες.",
            );
        }
        $rows = [];
        $line = 1;
        while (($values = fgetcsv($f, 0, $delimiter, '"', "")) !== false) {
            $line++;
            if ($values === [null]) {
                continue;
            }
            if (count($values) !== count($headers)) {
                throw new \DomainException(
                    "CSV: διαφορετικό πλήθος στηλών στη γραμμή " . $line . ".",
                );
            }
            if (count($rows) >= 50000) {
                throw new \DomainException(
                    "Το αρχείο υπερβαίνει τις 50.000 εγγραφές.",
                );
            }
            $rows[] = array_combine(
                $headers,
                array_map(fn($x) => trim((string) $x), $values),
            );
        }
        return $rows;
    } finally {
        fclose($f);
    }
}
function importFlatXmlRows(string $raw): array
{
    $doc = importXml($raw);
    $root = $doc->documentElement;
    if ($root->tagName !== "records" || $root->namespaceURI) {
        throw new \DomainException(
            "Το γενικό XML χρειάζεται ρίζα records και στοιχεία record. Για αναφορές BlueByte επιλέξτε το αντίστοιχο preset.",
        );
    }
    $rows = [];
    foreach ($root->childNodes as $record) {
        if (!($record instanceof \DOMElement)) {
            continue;
        }
        if ($record->tagName !== "record") {
            throw new \DomainException("Μη αναμενόμενο στοιχείο XML.");
        }
        $row = [];
        foreach ($record->childNodes as $field) {
            if (!($field instanceof \DOMElement)) {
                continue;
            }
            if ($field->childElementCount || isset($row[$field->tagName])) {
                throw new \DomainException(
                    "Το record XML χρειάζεται μοναδικά, απλά πεδία.",
                );
            }
            $row[$field->tagName] = trim($field->textContent);
        }
        $rows[] = $row;
        if (count($rows) > 50000) {
            throw new \DomainException(
                "Το XML υπερβαίνει τις 50.000 εγγραφές.",
            );
        }
    }
    return $rows;
}
function importAmount(string $s, string $decimal = "."): string
{
    $s = trim($s);
    if ($s === "") {
        return "";
    }
    $pattern =
        $decimal === ","
            ? '/^-?[0-9]+(?:,[0-9]{1,2})?$/D'
            : '/^-?[0-9]+(?:\.[0-9]{1,2})?$/D';
    if (!preg_match($pattern, $s)) {
        throw new \DomainException(
            "Μη έγκυρο ποσό. Αφαιρέστε διαχωριστικά χιλιάδων και σύμβολα νομίσματος.",
        );
    }
    $s = str_replace(",", ".", $s);
    [$whole, $fraction] = array_pad(explode(".", $s, 2), 2, "");
    return $whole . "." . str_pad($fraction, 2, "0");
}
function importDate(string $s, string $format): string
{
    $s = trim($s);
    if ($s === "") {
        return "";
    }
    if (!in_array($format, ["Y-m-d", "d/m/Y", "d.m.Y"], true)) {
        throw new \DomainException("Μη επιτρεπόμενη μορφή ημερομηνίας.");
    }
    $d = \DateTimeImmutable::createFromFormat("!" . $format, $s);
    $errors = \DateTimeImmutable::getLastErrors();
    if (
        !$d ||
        ($errors && ($errors["warning_count"] || $errors["error_count"])) ||
        $d->format($format) !== $s
    ) {
        throw new \DomainException("Μη έγκυρη ημερομηνία: " . $s);
    }
    return $d->format("Y-m-d");
}
/** Equal IDs merge only identical values or missing fields; conflicting records stop the batch. */
function importMerge(array &$items, string $id, array $row, string $kind): void
{
    if ($id === "" || strlen($id) > 150) {
        throw new \DomainException("Λείπει σταθερός κωδικός " . $kind . ".");
    }
    if (!isset($items[$id])) {
        $items[$id] = $row;
        return;
    }
    foreach ($row as $k => $value) {
        if ($value === null || $value === "") {
            continue;
        }
        $before = $items[$id][$k] ?? "";
        if ($before !== "" && $before !== null && $before !== $value) {
            throw new \DomainException(
                "Συγκρουόμενα στοιχεία για τον ίδιο κωδικό " .
                    $kind .
                    ". Δεν έγινε εισαγωγή.",
            );
        }
        $items[$id][$k] = $value;
    }
}
function importFlatBundle(
    array $files,
    array $preset,
    string $source,
    string $generated,
    ?callable $progress = null,
): array {
    $customers = [];
    $policies = [];
    $coverages = [];
    $rowNo = 0;
    $warnings = [];
    foreach ($files as $file) {
        $ext = strtolower(pathinfo($file["name"], PATHINFO_EXTENSION));
        $rows = match ($ext) {
            "csv" => importCsvRows($file["raw"], $preset),
            "xml" => importFlatXmlRows($file["raw"]),
            default => throw new \DomainException(
                "Το preset δέχεται CSV ή XML records/record.",
            ),
        };
        $mapping = $preset["mapping"];
        foreach ($rows as $row) {
            $rowNo++;
            $v = [];
            foreach (IMPORT_FIELDS as $key => $label) {
                $column = trim($mapping[$key] ?? "");
                if ($column !== "" && array_key_exists($column, $row)) {
                    $v[$key] = trim((string) $row[$column]);
                }
            }
            try {
                $cid = $v["customer_id"] ?? "";
                $name = $v["full_name"] ?? "";
                if (!$name) {
                    throw new \DomainException(
                        "Λείπει το ονοματεπώνυμο / η επωνυμία.",
                    );
                }
                $c = ["external_id" => $cid, "full_name" => $name];
                foreach (
                    ["email", "phone", "mobile", "address", "city"]
                    as $key
                ) {
                    if (array_key_exists($key, $v)) {
                        $c[$key] = $v[$key];
                    }
                }
                importMerge($customers, $cid, $c, "πελάτη");
                if (!empty($v["policy_id"]) || !empty($v["number"])) {
                    $pid = $v["policy_id"] ?? "";
                    $p = [
                        "external_id" => $pid,
                        "customer_external_id" => $cid,
                        "number" => $v["number"] ?? "",
                        "expires_on" => importDate(
                            $v["expires_on"] ?? "",
                            $preset["date_format"],
                        ),
                        "gross_premium" => importAmount(
                            $v["gross_premium"] ?? "",
                            $preset["decimal"],
                        ),
                    ];
                    foreach (["insurer", "branch", "insured_object"] as $key) {
                        if (array_key_exists($key, $v)) {
                            $p[$key] = $v[$key];
                        }
                    }
                    if (isset($v["starts_on"])) {
                        $p["starts_on"] = importDate(
                            $v["starts_on"],
                            $preset["date_format"],
                        );
                    }
                    if (isset($v["net_premium"])) {
                        $p["net_premium"] = importAmount(
                            $v["net_premium"],
                            $preset["decimal"],
                        );
                    }
                    importMerge($policies, $pid, $p, "συμβολαίου");
                    if (!empty($v["coverage_name"])) {
                        $cv = [
                            "policy_external_id" => $pid,
                            "label" => $v["coverage_name"],
                            "sum_insured" => importAmount(
                                $v["sum_insured"] ?? "",
                                $preset["decimal"],
                            ),
                            "deductible" => $v["deductible"] ?? "",
                            "terms" => $v["terms"] ?? "",
                        ];
                        $key = $pid . ":" . hash("sha256", $cv["label"]);
                        importMerge($coverages, $key, $cv, "κάλυψης");
                    }
                } elseif (!empty($v["coverage_name"])) {
                    throw new \DomainException("Κάλυψη χωρίς συμβόλαιο.");
                }
            } catch (\DomainException $e) {
                throw new \DomainException(
                    "Αρχείο " .
                        $file["name"] .
                        ", εγγραφή " .
                        $rowNo .
                        ": " .
                        $e->getMessage(),
                );
            }
            if ($progress && $rowNo % 100 === 0) {
                $progress(
                    "mapping",
                    "Αντιστοίχιση εγγραφών CSV/XML.",
                    $rowNo,
                    null,
                    "εγγραφές",
                );
            }
        }
    }
    if (!$policies) {
        $warnings[] =
            "Εισαγωγή μόνο επαφών. Δεν ενημερώνονται συμβόλαια ή καλύψεις.";
    }
    $data = [
        "schema_version" => "talos.export.v1",
        "source_id" => $source,
        "generated_at" => $generated,
        "customers" => array_values($customers),
        "policies" => array_values($policies),
    ];
    if ($coverages) {
        $data["coverages"] = array_values($coverages);
    }
    return ["data" => $data, "warnings" => $warnings, "rows" => $rowNo];
}
function crystalOwnFields(\DOMElement $pair): array
{
    $fields = [];
    foreach (
        $pair->getElementsByTagNameNS(
            "urn:crystal-reports:schemas",
            "FormattedReportObject",
        )
        as $obj
    ) {
        if (!$obj->hasAttribute("FieldName")) {
            continue;
        }
        $owner = $obj->parentNode;
        while ($owner && $owner->localName !== "FormattedAreaPair") {
            $owner = $owner->parentNode;
        }
        if ($owner !== $pair) {
            continue;
        }
        $values = $obj->getElementsByTagNameNS(
            "urn:crystal-reports:schemas",
            "Value",
        );
        if (!$values->length) {
            continue;
        }
        $key = strtolower(trim($obj->getAttribute("FieldName"), "{}"));
        $val = trim($values->item(0)->textContent);
        if (isset($fields[$key]) && $fields[$key] !== $val) {
            throw new \DomainException(
                "Η αναφορά έχει πολλαπλές τιμές για το ίδιο πεδίο.",
            );
        }
        $fields[$key] = $val;
    }
    return $fields;
}
function crystalGroups(\DOMDocument $doc): array
{
    if (
        $doc->documentElement->namespaceURI !== "urn:crystal-reports:schemas" ||
        $doc->documentElement->localName !== "FormattedReport"
    ) {
        throw new \DomainException(
            "Χρειάζεται XML αναφοράς Crystal Reports / BlueByte.",
        );
    }
    $groups = [];
    foreach (
        $doc->getElementsByTagNameNS(
            "urn:crystal-reports:schemas",
            "FormattedAreaPair",
        )
        as $pair
    ) {
        $own = crystalOwnFields($pair);
        $context = [];
        $p = $pair->parentNode;
        while ($p) {
            if (
                $p instanceof \DOMElement &&
                $p->localName === "FormattedAreaPair"
            ) {
                $context += crystalOwnFields($p);
            }
            $p = $p->parentNode;
        }
        $groups[] = [
            "own" => $own,
            "fields" => $own + $context,
            "type" => $pair->getAttribute("Type"),
        ];
    }
    return $groups;
}
function importBlueByteXml(
    array $files,
    string $source,
    string $generated,
    ?callable $progress = null,
): array {
    $groups = [];
    $customers = [];
    $policies = [];
    $warnings = [
        "Οι XML αναφορές μπορεί να είναι φιλτραρισμένες. Οι εγγραφές που απουσιάζουν διατηρούνται. Δεν εισάγονται αναλυτικές καλύψεις, εξοφλήσεις ή αποδοχές από αυτά τα reports.",
    ];
    foreach ($files as $file) {
        if (strtolower(pathinfo($file["name"], PATHINFO_EXTENSION)) !== "xml") {
            throw new \DomainException(
                "Το preset BlueByte αναφορών δέχεται μόνο XML.",
            );
        }
        $groups = array_merge($groups, crystalGroups(importXml($file["raw"])));
    }
    foreach ($groups as $g) {
        $f = $g["own"];
        if (empty($f["fcustomr.code"]) || empty($f["fcustomr.description"])) {
            continue;
        }
        $c = [
            "external_id" => $f["fcustomr.code"],
            "full_name" => $f["fcustomr.description"],
        ];
        foreach (
            [
                "email" => "fcustomr.email",
                "phone" => "fcusaddr.phoneno",
                "mobile" => "fcusaddr.mobile",
                "address" => "fcusaddr.address",
                "city" => "fcusaddr.city",
            ]
            as $key => $field
        ) {
            if (isset($f[$field])) {
                $c[$key] = $f[$field];
            }
        }
        importMerge($customers, $c["external_id"], $c, "πελάτη");
    }
    $names = [];
    foreach ($customers as $cid => $c) {
        $names[$c["full_name"]][] = (string) $cid;
    }
    // Reports with a real PolicyCode are authoritative; expiry reports enrich only exact matches.
    usort(
        $groups,
        fn($a, $b) => ((int) isset($b["own"]["fpolicy.policycode"])) <=>
            ((int) isset($a["own"]["fpolicy.policycode"])),
    );
    $identities = [];
    $read = 0;
    foreach ($groups as $g) {
        $f = $g["fields"];
        $own = $g["own"];
        if (empty($own["fpolicy.policy"])) {
            continue;
        }
        $cid = $f["fcustomr.code"] ?? "";
        if ($cid === "") {
            $matched = $names[$f["fcustomr.description"] ?? ""] ?? [];
            if (count($matched) !== 1) {
                throw new \DomainException(
                    "Αναφορά συμβολαίων χωρίς κωδικό πελάτη: χρειάζεται ακριβώς μία επιβεβαιωμένη αντιστοίχιση από την αναφορά πελατών. Αμφίβολα ονόματα δεν συγχωνεύονται.",
                );
            }
            $cid = $matched[0];
        }
        if (!isset($customers[$cid])) {
            throw new \DomainException(
                "Λείπουν τα στοιχεία πελάτη για συμβόλαιο της αναφοράς.",
            );
        }
        $expires = importDate(
            substr($f["fpolicy.expdate"] ?? "", 0, 10),
            "Y-m-d",
        );
        $identity = json_encode([
            $cid,
            $f["fpolicy.policy"],
            $f["finscomp.description"] ?? "",
            $f["fbranch.description"] ?? "",
            $expires,
        ]);
        $pid =
            $own["fpolicy.policycode"] ??
            ($identities[$identity] ??
                "report:" . substr(hash("sha256", $identity), 0, 40));
        if (isset($identities[$identity]) && $identities[$identity] !== $pid) {
            throw new \DomainException(
                "Πολλαπλοί κωδικοί για το ίδιο συμβόλαιο/περίοδο. Απαιτείται έλεγχος της πηγής.",
            );
        }
        $identities[$identity] = $pid;
        $p = [
            "external_id" => $pid,
            "customer_external_id" => $cid,
            "number" => $f["fpolicy.policy"],
            "expires_on" => $expires,
            "gross_premium" => importAmount($f["fpolicy.grosspremium"] ?? ""),
            "net_premium" => importAmount($f["fpolicy.netpremium"] ?? ""),
        ];
        foreach (
            [
                "insurer" => "finscomp.description",
                "branch" => "fbranch.description",
                "insured_object" => "fpolicy.characteristic",
                "starts_on" => "fpolicy.effectivedate",
            ]
            as $key => $field
        ) {
            if (!empty($f[$field])) {
                $p[$key] =
                    $key === "starts_on"
                        ? importDate(substr($f[$field], 0, 10), "Y-m-d")
                        : $f[$field];
            }
        }
        importMerge($policies, (string) $pid, $p, "συμβολαίου");
        $read++;
        if ($progress) {
            $progress(
                "mapping",
                "Ανάγνωση συμβολαίων BlueByte XML.",
                $read,
                null,
                "εγγραφές",
            );
        }
    }
    if (!$customers) {
        throw new \DomainException(
            "Δεν βρέθηκαν πελάτες με σταθερό κωδικό στα XML.",
        );
    }
    if (!$policies) {
        $warnings[] = "Το σύνολο περιέχει μόνο επαφές.";
    }
    $warnings[] =
        "Συμβόλαια χωρίς PolicyCode χρησιμοποιούν ταυτότητα αναφοράς. Για αλλαγή ταυτότητας ή μετάβαση σε SQL απαιτείται έλεγχος αντιστοίχισης.";
    return [
        "data" => [
            "schema_version" => "talos.export.v1",
            "source_id" => $source,
            "generated_at" => $generated,
            "customers" => array_values($customers),
            "policies" => array_values($policies),
        ],
        "warnings" => $warnings,
        "rows" => $read,
    ];
}
function normalizeImportFiles(
    array $files,
    array $preset,
    string $source,
    string $generated,
    ?callable $progress = null,
): array {
    $total = 0;
    foreach ($files as $f) {
        $total += strlen($f["raw"]);
    }
    if (!$files || count($files) > 10 || $total > 20 * 1024 * 1024) {
        throw new \DomainException(
            "Επιλέξτε έως 10 αρχεία, συνολικά έως 20 MB.",
        );
    }
    $converted =
        ($preset["format"] ?? "flat") === "bluebyte_xml"
            ? importBlueByteXml($files, $source, $generated, $progress)
            : importFlatBundle($files, $preset, $source, $generated, $progress);
    $raw = json_encode(
        $converted["data"],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
    );
    $validated = validateExport($raw);
    return $converted + ["raw" => $raw, "validated" => $validated];
}
