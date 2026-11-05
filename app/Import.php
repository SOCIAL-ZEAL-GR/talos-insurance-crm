<?php
declare(strict_types=1);
namespace Talos;
/** A failed source validation must identify the record and money field. */
function importCents(string $value, bool $nullable, string $context): ?int
{
    try {
        return cents($value, $nullable);
    } catch (\DomainException $e) {
        $shown = preg_replace('/[\x00-\x1F\x7F]/u', '', mb_substr($value, 0, 80));
        throw new \DomainException($context . ": " . $e->getMessage() . " Τιμή πηγής: «" . $shown . "».", 0, $e);
    }
}
/** Only normalized TALOS JSON is executed. SQL dumps are never run as code. */
function validateExport(string $raw): array
{
    if (strlen($raw) > 20 * 1024 * 1024) {
        throw new \DomainException("Το import υπερβαίνει τα 20 MB.");
    }
    $v = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (
        ($v["schema_version"] ?? "") !== "talos.export.v1" ||
        empty($v["source_id"]) ||
        !preg_match('/(Z|[+-]\d\d:\d\d)$/D', $v["generated_at"] ?? "")
    ) {
        throw new \DomainException(
            "Χρειάζεται TALOS JSON v1 και generated_at με ζώνη ώρας.",
        );
    }
    if (strlen((string) $v["source_id"]) > 150) {
        throw new \DomainException(
            "Το source_id υπερβαίνει τους 150 χαρακτήρες.",
        );
    }
    if (isset($v["coverages"])) {
        foreach ($v["coverages"] as &$coverage) {
            $coverage["label"] =
                $coverage["name"] ??
                ($coverage["label"] ?? ($coverage["code"] ?? ""));
            $coverage["sum_insured"] =
                $coverage["limit_amount"] ?? ($coverage["sum_insured"] ?? null);
        }
    }
    unset($coverage);
    if (
        !preg_match(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(Z|[+-]\d{2}:\d{2})$/D',
            $v["generated_at"],
        )
    ) {
        throw new \DomainException("Μη έγκυρη ημερομηνία export.");
    }
    $generated = new \DateTimeImmutable($v["generated_at"]);
    if (
        $generated->format("Y-m-d\\TH:i:s") !==
        substr($v["generated_at"], 0, 19)
    ) {
        throw new \DomainException(
            "Η ημερομηνία export δεν υπάρχει στο ημερολόγιο.",
        );
    }
    if ($generated->getTimestamp() > time() + 300) {
        throw new \DomainException(
            "Η ημερομηνία του export βρίσκεται στο μέλλον.",
        );
    }
    $cs = [];
    $ps = [];
    foreach ($v["customers"] ?? [] as $c) {
        $key = (string) ($c["external_id"] ?? "");
        if (
            $key === "" ||
            strlen($key) > 150 ||
            isset($cs[$key]) ||
            empty($c["full_name"]) ||
            mb_strlen($c["full_name"]) > 180
        ) {
            throw new \DomainException(
                "Ελέγξτε ID, διπλότυπα και ονόματα πελατών.",
            );
        }
        if (!empty($c["email"])) {
            email($c["email"]);
        }
        $cs[$key] = $c;
    }
    foreach ($v["policies"] ?? [] as $p) {
        $key = (string) ($p["external_id"] ?? "");
        if (
            !$key ||
            strlen($key) > 150 ||
            isset($ps[$key]) ||
            empty($p["number"]) ||
            strlen($p["number"]) > 150 ||
            !isset($cs[$p["customer_external_id"] ?? ""])
        ) {
            throw new \DomainException("Ελέγξτε ID και συσχέτιση συμβολαίων.");
        }
        validDate($p["expires_on"] ?? "");
        validDate($p["starts_on"] ?? "", true);
        if (
            !(
                isset($v["bluebyte"]) &&
                array_key_exists("gross_premium", $p) &&
                $p["gross_premium"] === null
            )
        ) {
            importCents((string) ($p["gross_premium"] ?? ""), false, "Συμβόλαιο " . $key . " · gross_premium / μικτά ασφάλιστρα");
        }
        importCents((string) ($p["net_premium"] ?? ""), true, "Συμβόλαιο " . $key . " · net_premium / καθαρά ασφάλιστρα");
        $ps[$key] = $p;
    }
    if (!$cs) {
        throw new \DomainException("Το αρχείο δεν περιέχει πελάτες.");
    }
    foreach ($v["coverages"] ?? [] as $c) {
        if (!isset($ps[$c["policy_external_id"] ?? ""]) || empty($c["label"])) {
            throw new \DomainException("Μη έγκυρη κάλυψη.");
        }
        importCents((string) ($c["sum_insured"] ?? ""), true, "Συμβόλαιο " . $c["policy_external_id"] . " · κάλυψη «" . mb_substr((string) $c["label"], 0, 100) . "» · sum_insured / ασφαλιζόμενο κεφάλαιο");
    }
    return [
        "data" => $v,
        "generated_at" => $generated
            ->setTimezone(new \DateTimeZone("UTC"))
            ->format("Y-m-d H:i:s"),
        "sha256" => hash(
            "sha256",
            isset($v["bluebyte"])
                ? json_encode(
                    array_replace_recursive($v, [
                        "bluebyte" => ["history" => ["token" => ""]],
                    ]),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                )
                : $raw,
        ),
        "customers" => count($cs),
        "policies" => count($ps),
    ];
}
function importDecision(array $source, array $v): string
{
    if ($source["last_hash"] === $v["sha256"]) {
        return "identical";
    }
    if (blueByteReprocessAllowed($source, $v)) {
        return "ready";
    }
    if (
        $source["last_generated_at"] &&
        $v["generated_at"] <= $source["last_generated_at"]
    ) {
        return "blocked";
    }
    return "ready";
}
function previewImport(string $raw): string
{
    need("imports.run");
    $u = user();
    if (!$u["folders_all"]) {
        throw new \DomainException(
            "Το import απαιτεί πρόσβαση σε όλους τους φακέλους.",
        );
    }
    return previewImportForOffice($raw, officeId());
}
/** Internal service entrypoint: only authorized web wrapper or scheduled office worker calls this. */
function previewImportForOffice(string $raw, string $oid): string
{
    $v = validateExport($raw);
    assertBridgeSourceBinding($oid, (string)$v['data']['source_id'], isset($v['data']['bluebyte']));
    if (isset($v["data"]["bluebyte"])) {
        blueByteHistoryPath($oid, $v["data"]["bluebyte"]);
    }
    $name = mb_substr((string) $v["data"]["source_id"], 0, 150);
    $s = one("SELECT * FROM import_sources WHERE office_id=? AND name=?", [
        $oid,
        $name,
    ]);
    if (!$s) {
        $s = [
            "id" => uid(),
            "office_id" => $oid,
            "name" => $name,
            "mapping" => "{}",
            "last_generated_at" => null,
            "last_hash" => null,
            "updated_at" => now(),
        ];
        insert("import_sources", $s);
    }
    $id = uid();
    $decision = importDecision($s, $v);
    insert("import_runs", [
        "id" => $id,
        "office_id" => $oid,
        "source_id" => $s["id"],
        "file_hash" => $v["sha256"],
        "generated_at" => $v["generated_at"],
        "payload" => $raw,
        "report" => json_encode(
            [
                "customers" => $v["customers"],
                "policies" => $v["policies"],
                "decision" => $decision,
                ...isset($v["data"]["bluebyte"])
                    ? ["bluebyte" => $v["data"]["bluebyte"]]
                    : [],
            ],
            JSON_THROW_ON_ERROR,
        ),
        "status" => $decision,
        "created_at" => now(),
    ]);
    if($decision==="identical" && wfReady()){
        $snapshot=importStatSnapshot($oid,$s["id"]);
        $changes=[];foreach(["customers","policies"] as $key){$changes[$key."_new"]=0;$changes[$key."_updated"]=0;$changes[$key."_unchanged"]=count($v["data"][$key]);}
        if(array_key_exists("coverages",$v["data"])){$changes["coverages_new"]=0;$changes["coverages_updated"]=0;$changes["coverages_unchanged"]=count($v["data"]["coverages"]);}
        importStatSave($id,$oid,$s["id"],$snapshot,$snapshot,importStatInput($v["data"]),$changes,"identical");
    }
    sourceAudit($oid, "import.preview", $id, ["decision" => $decision]);
    return $id;
}
function applyImport(string $id): void
{
    need("imports.run");
    if (!user()["folders_all"]) {
        throw new \DomainException("Απαιτούνται όλοι οι φάκελοι.");
    }
    $oid = officeId();
    importProgress(
        $oid,
        "applying",
        "Ξεκινά η εφαρμογή της ελεγμένης εισαγωγής.",
        null,
        null,
        "",
        true,
    );
    session_write_close();
    try {
        applyImportForOffice(
            $id,
            $oid,
            fn($done, $total) => importProgress(
                $oid,
                "applying",
                "Ενημέρωση πελατών και συμβολαίων.",
                $done,
                $total,
                "εγγραφές",
            ),
        );
        importProgress(
            $oid,
            "completed",
            "Η εισαγωγή ολοκληρώθηκε και αποθηκεύτηκε στη βάση TALOS.",
            1,
            1,
            "εργασία",
        );
    } catch (\Throwable $e) {
        importProgress(
            $oid,
            "failed",
            $e instanceof \DomainException
                ? $e->getMessage()
                : "Η συναλλαγή απέτυχε. Δεν εφαρμόστηκαν αλλαγές.",
        );
        throw $e;
    }
}
/** Internal service entrypoint; web permission and scheduled entitlement checks precede it. */
function applyImportForOffice(
    string $id,
    string $oid,
    ?callable $progress = null,
): void {
    $checkRun = one(
        "SELECT payload FROM import_runs WHERE id=? AND office_id=?",
        [$id, $oid],
    );
    if (
        $checkRun &&
        isset(json_decode($checkRun["payload"], true)["bluebyte"])
    ) {
        ensureBlueByteStorage();
    }
    transaction(function () use ($id, $oid, $progress) {
        $r = one("SELECT * FROM import_runs WHERE id=? AND office_id=?", [
            $id,
            $oid,
        ]);
        if (!$r) {
            throw new \DomainException("Μη διαθέσιμη εισαγωγή.");
        }
        $s = one("SELECT * FROM import_sources WHERE id=? FOR UPDATE", [
            $r["source_id"],
        ]);
        if (!$s || $s["office_id"] !== $oid) {
            throw new \DomainException("Η πηγή ανήκει σε διαφορετικό γραφείο.");
        }
        $r = one("SELECT * FROM import_runs WHERE id=? FOR UPDATE", [$id]);
        if ($r["status"] !== "ready") {
            throw new \DomainException("Το import δεν είναι έτοιμο.");
        }
        $v = validateExport($r["payload"]);
        assertBridgeSourceBinding($oid, (string)$v['data']['source_id'], isset($v['data']['bluebyte']));
        if (importDecision($s, $v) !== "ready") {
            throw new \DomainException(
                "Το σημείο συγχρονισμού άλλαξε. Κάντε νέα προεπισκόπηση.",
            );
        }
        // Serialize portfolio snapshots within this office; source checkpoints remain unchanged.
        q("SELECT id FROM offices WHERE id=? FOR UPDATE",[$oid]);
        $statBefore=wfReady()?importStatSnapshot($oid,$s["id"]):null;
        $statInput=wfReady()?importStatInput($v["data"]):null;
        $prefix = $s["id"] . ":";
        $map = [];
        $pmap = [];
        $processed = 0;
        $total = count($v["data"]["customers"]) + count($v["data"]["policies"]);
        $stats = [
            "customers_new" => 0,
            "customers_updated" => 0,
            "customers_unchanged" => 0,
            "policies_new" => 0,
            "policies_updated" => 0,
            "policies_unchanged" => 0,
            "coverages" => count($v["data"]["coverages"] ?? []),
        ];
        if ($progress) {
            $progress(0, $total);
        }
        foreach ($v["data"]["customers"] as $c) {
            $external = $prefix . $c["external_id"];
            if (strlen($external) > 220) {
                throw new \DomainException(
                    "Το εξωτερικό ID είναι πολύ μεγάλο.",
                );
            }
            $old = one(
                "SELECT * FROM customers WHERE office_id=? AND external_id=?",
                [$oid, $external],
            );
            $cid = $old["id"] ?? uid();
            $map[$c["external_id"]] = $cid;
            $fields = ["name" => $c["full_name"], "updated_at" => now()];
            foreach (["email", "phone", "mobile", "address", "city"] as $key) {
                if (array_key_exists($key, $c)) {
                    $fields[$key] = $c[$key] === "" ? null : $c[$key];
                }
            }
            $changed = false;
            foreach ($fields as $key => $val) {
                if ($key !== "updated_at" && ($old[$key] ?? null) != $val) {
                    $changed = true;
                }
            }
            $stats[
                $old
                    ? ($changed
                        ? "customers_updated"
                        : "customers_unchanged")
                    : "customers_new"
            ]++;
            if ($old) {
                update("customers", $fields, $cid);
            } else {
                insert(
                    "customers",
                    [
                        "id" => $cid,
                        "office_id" => $oid,
                        "external_id" => $external,
                        "created_at" => now(),
                    ] + $fields,
                );
            }
            $processed++;
            if (
                $progress &&
                ($processed % 100 === 0 || $processed === $total)
            ) {
                $progress($processed, $total);
            }
        }
        foreach ($v["data"]["policies"] as $p) {
            $external = $prefix . $p["external_id"];
            if (strlen($external) > 220) {
                throw new \DomainException("Το ID είναι πολύ μεγάλο.");
            }
            $old = one(
                "SELECT * FROM policies WHERE office_id=? AND external_id=?",
                [$oid, $external],
            );
            $pid = $old["id"] ?? uid();
            $pmap[$p["external_id"]] = $pid;
            $fields = [
                "customer_id" => $map[$p["customer_external_id"]],
                "number" => $p["number"],
                "expires_on" => $p["expires_on"],
                "gross_cents" =>
                    isset($v["data"]["bluebyte"]) &&
                    $p["gross_premium"] === null
                        ? null
                        : cents((string) $p["gross_premium"]),
                "updated_at" => now(),
            ];
            foreach (["insurer", "branch", "insured_object"] as $key) {
                if (array_key_exists($key, $p)) {
                    $fields[$key === "insured_object" ? "description" : $key] =
                        $p[$key] === "" ? null : $p[$key];
                }
            }
            if (array_key_exists("starts_on", $p)) {
                $fields["starts_on"] = validDate($p["starts_on"], true);
            }
            if (array_key_exists("net_premium", $p)) {
                $fields["net_cents"] = cents((string) $p["net_premium"], true);
            }
            $changed = false;
            foreach ($fields as $key => $val) {
                if ($key !== "updated_at" && ($old[$key] ?? null) != $val) {
                    $changed = true;
                }
            }
            $stats[
                $old
                    ? ($changed
                        ? "policies_updated"
                        : "policies_unchanged")
                    : "policies_new"
            ]++;
            if ($old) {
                update("policies", $fields, $pid);
            } else {
                insert(
                    "policies",
                    [
                        "id" => $pid,
                        "office_id" => $oid,
                        "external_id" => $external,
                        "title" => $p["branch"] ?? "" ?: $p["number"],
                        "management" => "review",
                        "created_at" => now(),
                    ] + $fields,
                );
            }
            $processed++;
            if (
                $progress &&
                ($processed % 100 === 0 || $processed === $total)
            ) {
                $progress($processed, $total);
            }
        }
        $coverageBefore=[];
        if($statBefore!==null && $pmap && array_key_exists("coverages",$v["data"])) {
            $coverageBefore=importStatCoverages(rows("SELECT * FROM coverages WHERE source_id=? AND policy_id IN (".implode(",",array_fill(0,count($pmap),"?")).")",[$s["id"],...array_values($pmap)]));
        }
        // A coverage list explicitly present in the export replaces source-derived coverage.
        if (array_key_exists("coverages", $v["data"])) {
            foreach ($pmap as $pid) {
                q("DELETE FROM coverages WHERE policy_id=? AND source_id=?", [
                    $pid,
                    $s["id"],
                ]);
            }
            foreach ($v["data"]["coverages"] as $c) {
                insert("coverages", [
                    "id" => uid(),
                    "policy_id" => $pmap[$c["policy_external_id"]],
                    "source_id" => $s["id"],
                    "label" => $c["label"],
                    "sum_cents" => cents(
                        (string) ($c["sum_insured"] ?? ""),
                        true,
                    ),
                    "deductible" => $c["deductible"] ?? null,
                    "terms" => $c["terms"] ?? null,
                ]);
            }
        }
        if (isset($v["data"]["bluebyte"])) {
            $stats = array_replace(
                $stats,
                applyBlueByteHistory(
                    $oid,
                    $s["id"],
                    $v["data"]["bluebyte"],
                    $map,
                    $progress,
                ),
            );
        }
        update(
            "import_sources",
            [
                "last_generated_at" => $v["generated_at"],
                "last_hash" => $v["sha256"],
                "updated_at" => now(),
                ...isset($v["data"]["bluebyte"])
                    ? [
                        "mapping" => json_encode(
                            [
                                "engine" => BLUEBYTE_ENGINE,
                                "rule_sha256" =>
                                    $v["data"]["bluebyte"]["rule_sha256"],
                            ],
                            JSON_THROW_ON_ERROR,
                        ),
                    ]
                    : [],
            ],
            $s["id"],
        );
        update(
            "import_runs",
            [
                "status" => "applied",
                "applied_at" => now(),
                "payload" => "{}",
                "report" => json_encode(
                    array_replace(json_decode($r["report"], true), [
                        "summary" => $stats,
                    ]),
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
                ),
            ],
            $id,
        );
        if($statBefore!==null){
            $coverageAfter=($pmap && array_key_exists("coverages",$v["data"]))?importStatCoverages(rows("SELECT * FROM coverages WHERE source_id=? AND policy_id IN (".implode(",",array_fill(0,count($pmap),"?")).")",[$s["id"],...array_values($pmap)])):[];
            $coverageChanges=array_key_exists("coverages",$v["data"])?importStatCoverageChanges($coverageBefore,$coverageAfter):[];
            importStatSave($id,$oid,$s["id"],$statBefore,importStatSnapshot($oid,$s["id"]),$statInput,$stats+$coverageChanges);
        }
        sourceAudit($oid, "import.applied", $id, [
            "customers" => $v["customers"],
            "policies" => $v["policies"],
        ]);
        if (isset($v["data"]["bluebyte"])) {
            $filter = blueByteFilter($oid);
            if ($filter["mode"] === "bootstrap") {
                $filter["mode"] = "active_policy";
                setSetting("bluebyte_contact_filter", $filter, $oid);
            }
            setSetting("bluebyte_native_started", true, $oid);
        }
    });
}
