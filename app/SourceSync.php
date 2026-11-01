<?php
declare(strict_types=1);
namespace Talos;
function sourceAudit(
    string $oid,
    string $action,
    ?string $id = null,
    array $details = [],
): void {
    $u = PHP_SAPI === "cli" ? null : currentUser();
    insert("audit_log", [
        "office_id" => $oid,
        "actor_id" => $u["id"] ?? null,
        "action" => $action,
        "entity_id" => $id,
        "details" => json_encode(
            $details,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        ),
        "created_at" => now(),
    ]);
}
function sourceDirectory(string $oid): string
{
    if (
        !preg_match('/^[a-f0-9]{32}$/D', $oid) ||
        !one("SELECT id FROM offices WHERE id=?", [$oid])
    ) {
        throw new \DomainException("Μη διαθέσιμο γραφείο.");
    }
    $dir = storage("offices/" . $oid . "/source-cache");
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
        throw new \RuntimeException("Private source directory unavailable.");
    }
    return $dir;
}
function sourceLock(string $oid)
{
    $f = fopen(sourceDirectory($oid) . "/sync.lock", "c");
    if (!$f || !flock($f, LOCK_EX | LOCK_NB)) {
        if ($f) {
            fclose($f);
        }
        throw new \DomainException("Υπάρχει ήδη εργασία πηγής σε εξέλιξη.");
    }
    return $f;
}
/** File checks and business import outcomes are separate states. */
function sourceProcessingResult(string $oid, array $state): array
{
    if (!empty($state["last_run_id"])) {
        $run = one(
            "SELECT status FROM import_runs WHERE id=? AND office_id=?",
            [$state["last_run_id"], $oid],
        );
        if (
            in_array(
                $run["status"] ?? "",
                ["ready", "applied", "identical"],
                true,
            )
        ) {
            $status = $run["status"];
            return [
                "status" => $status,
                "message" => match ($status) {
                    "ready"
                        => "Η εισαγωγή περιμένει έλεγχο και εφαρμογή από το γραφείο.",
                    "applied"
                        => "Η ελεγμένη εισαγωγή έχει εφαρμοστεί στη βάση TALOS.",
                    default
                        => "Το περιεχόμενο έχει ήδη εφαρμοστεί. Δεν έγινε δεύτερη εισαγωγή.",
                },
            ];
        }
    }
    foreach (["processing_status", "status"] as $key) {
        if (
            in_array(
                $state[$key] ?? "",
                [
                    "needs_mapping",
                    "awaiting_sql_export",
                    "ready",
                    "applied",
                    "identical",
                ],
                true,
            )
        ) {
            return [
                "status" => $state[$key],
                "message" =>
                    $key === "processing_status"
                        ? $state["processing_message"] ?? ""
                        : $state["message"] ?? "",
            ];
        }
    }
    // rc5/rc6 could overwrite needs_mapping with unchanged. The private schema
    // and BCK report establish completed discovery, never a completed import.
    $schema = sourceDirectory($oid) . "/bluebyte-schema.json";
    clearstatcache(true, $schema);
    if (
        ($state["status"] ?? "") === "unchanged" &&
        empty($state["last_run_id"]) &&
        ($state["report"]["kind"] ?? "") === "bluebyte_backup" &&
        is_file($schema) &&
        is_readable($schema) &&
        filesize($schema) > 0
    ) {
        return [
            "status" => "needs_mapping",
            "message" =>
                "Η δομή BlueByte έχει εξαχθεί. Εκκρεμεί η ελεγμένη αντιστοίχιση πεδίων· δεν έχει γίνει εισαγωγή πελατολογίου.",
        ];
    }
    return [];
}
function sourceDisplayState(string $oid, array $state): array
{
    if (($state["status"] ?? "") !== "unchanged") {
        return $state;
    }
    $result = sourceProcessingResult($oid, $state);
    if ($result) {
        $state["transport_status"] = "unchanged";
        $state["status"] = $result["status"];
        $state["message"] =
            "Το ελεγμένο αρχείο δεν έχει αλλάξει. " . $result["message"];
    }
    return $state;
}
function sourceState(string $oid, array $change): array
{
    $old = setting("drive_source_state", $oid, []) ?: [];
    $v = array_replace($old, $change);
    // Capture a waiting outcome before queue/check/download replaces the
    // transport status. A repeated check must not discard this checkpoint.
    $result = sourceProcessingResult($oid, $old);
    if (
        in_array(
            $change["status"] ?? "",
            [
                "needs_mapping",
                "awaiting_sql_export",
                "ready",
                "applied",
                "identical",
            ],
            true,
        )
    ) {
        $result = [
            "status" => $change["status"],
            "message" => $change["message"] ?? "",
        ];
    }
    if ($result) {
        $v["processing_status"] = $result["status"];
        $v["processing_message"] = $result["message"];
    }
    setSetting("drive_source_state", $v, $oid);
    if (isset($change["status"])) {
        $stage = match ($change["status"]) {
            "awaiting_sql_export" => "needs_bridge",
            "applied" => "completed",
            "identical" => "unchanged",
            default => $change["status"],
        };
        importProgress(
            $oid,
            $stage,
            $change["message"] ?? ($v["message"] ?? ""),
            $stage === "completed" ? 1 : null,
            $stage === "completed" ? 1 : null,
            "εργασία",
        );
    }
    return $v;
}
function sourceEligible(string $oid): bool
{
    $o = one("SELECT status,subscription_end FROM offices WHERE id=?", [$oid]);
    $ent = setting("entitlements", $oid, []);
    return $o &&
        $o["status"] === "active" &&
        (!$o["subscription_end"] ||
            date(
                "Y-m-d",
                strtotime(
                    $o["subscription_end"] .
                        " +" .
                        (int) platformPolicy("registration")["grace_days"] .
                        " days",
                ),
            ) >= today()) &&
        in_array("imports", $ent["features"] ?? [], true);
}
function sourceClient(string $oid): SourceDriveClient
{
    $v = setting("drive_source_credentials", $oid, []);
    if (empty($v["cipher"])) {
        throw new \DomainException(
            "Δεν έχουν συνδεθεί διαπιστευτήρια Google Drive.",
        );
    }
    $sa = validateServiceAccount(secretOpen($v["cipher"], "drive:" . $oid));
    return new GoogleSourceClient($sa);
}
function sourceCandidates(SourceDriveClient $client, array $cfg): array
{
    $folder = driveFolderId($cfg["folder_id"]);
    $items = $client->files($folder);
    $pattern =
        "/^" .
        str_replace(
            ["\\*", "\\?"],
            [".*", "."],
            preg_quote($cfg["pattern"] ?? "*", "/"),
        ) .
        '$/iu';
    $valid = [];
    foreach ($items as $item) {
        if (
            !in_array($folder, $item["parents"] ?? [], true) ||
            !preg_match(
                empty($cfg["import_preset"])
                    ? '/\.(bck|zip|json)$/i'
                    : '/\.(csv|xml|zip)$/i',
                $item["name"] ?? "",
            ) ||
            !preg_match($pattern, $item["name"])
        ) {
            continue;
        }
        if (
            ($item["mimeType"] ?? "") ===
            "application/vnd.google-apps.shortcut"
        ) {
            continue;
        }
        $valid[] = $item;
    }
    usort(
        $valid,
        fn($a, $b) => strcmp(
            $b["modifiedTime"] ?? "",
            $a["modifiedTime"] ?? "",
        ) ?:
        strcmp($a["id"], $b["id"]),
    );
    if (!$valid) {
        throw new \DomainException(
            "Δεν βρέθηκε .bck, .zip ή .json που να ταιριάζει στο όνομα αρχείου του φακέλου.",
        );
    }
    if (
        count($valid) > 1 &&
        ($valid[0]["modifiedTime"] ?? "") === ($valid[1]["modifiedTime"] ?? "")
    ) {
        throw new \DomainException(
            "Δύο αρχεία έχουν ίδια ώρα τροποποίησης. Περιορίστε το φίλτρο ονόματος για σαφή επιλογή.",
        );
    }
    return $valid;
}
function sourceVerifiedMetadata(array $m, string $folder): void
{
    if (
        empty($m["id"]) ||
        empty($m["name"]) ||
        !in_array($folder, $m["parents"] ?? [], true) ||
        empty($m["capabilities"]["canDownload"]) ||
        !ctype_digit((string) ($m["size"] ?? "")) ||
        (int) $m["size"] < 1 ||
        (int) $m["size"] > SOURCE_MAX_BYTES ||
        empty($m["modifiedTime"])
    ) {
        throw new \DomainException(
            "Το αρχείο δεν είναι λήψιμο, βρίσκεται εκτός φακέλου ή υπερβαίνει τα 512 MB.",
        );
    }
}
function runOfficeSource(string $oid, ?SourceDriveClient $client = null): array
{
    $lock = sourceLock($oid);
    $tmp = null;
    $payload = null;
    try {
        if (!sourceEligible($oid)) {
            throw new \DomainException(
                "Η πηγή απαιτεί ενεργό γραφείο και διαθέσιμη λειτουργία εισαγωγών.",
            );
        }
        $cfg = setting("drive_source", $oid, []);
        if (empty($cfg["folder_id"])) {
            throw new \DomainException("Δεν έχει οριστεί φάκελος πηγής.");
        }
        $previous = setting("drive_source_state", $oid, []) ?: [];
        $preset = empty($cfg["import_preset"])
            ? null
            : selectedImportPreset($oid, $cfg["import_preset"]);
        $signature = hash(
            "sha256",
            json_encode([$preset, sourceBridgeSignature($oid)]),
        );
        if (!empty($cfg["import_preset"])) {
            bridgeGuard(
                $oid,
                $cfg["import_preset"] === "bluebyte_xml"
                    ? "bluebyte_xml"
                    : "generic",
            );
        }
        $reprocess = ($previous["processing_signature"] ?? "") !== $signature;
        importProgress(
            $oid,
            "checking",
            "Έλεγχος φακέλου και έκδοσης.",
            null,
            null,
            "",
            (importProgressRead($oid)["stage"] ?? "") !== "queued",
        );
        $start = now();
        sourceState($oid, [
            "status" => "checking",
            "checked_at" => $start,
            "pending" => false,
            "message" => "Γίνεται έλεγχος του ιδιωτικού φακέλου.",
        ]);
        $client ??= sourceClient($oid);
        $candidate = sourceCandidates($client, $cfg)[0];
        $meta = $client->metadata($candidate["id"]);
        sourceVerifiedMetadata($meta, $cfg["folder_id"]);
        if (
            !empty($previous["remote_modified_at"]) &&
            strtotime($meta["modifiedTime"]) <
                strtotime($previous["remote_modified_at"])
        ) {
            return sourceState($oid, [
                "status" => "blocked",
                "message" =>
                    "Το αρχείο Drive έχει προγενέστερη τροποποίηση από την τελευταία ελεγμένη έκδοση. Δεν έγινε λήψη ή ενημέρωση.",
            ]);
        }
        $cache = sourceDirectory($oid) . "/current.bin";
        $sameMetadata =
            ($previous["remote_id"] ?? "") === $meta["id"] &&
            ($previous["remote_version"] ?? "") ===
                ($meta["version"] ?? null) &&
            ($previous["remote_modified_at"] ?? "") === $meta["modifiedTime"] &&
            ($previous["remote_md5"] ?? "") === ($meta["md5Checksum"] ?? "");
        if (
            !$reprocess &&
            $sameMetadata &&
            !empty($previous["sha256"]) &&
            is_file($cache) &&
            hash_equals($previous["sha256"], hash_file("sha256", $cache))
        ) {
            return sourceState($oid, [
                "status" => "unchanged",
                "message" =>
                    "Το τελευταίο ελεγμένο αρχείο δεν έχει αλλάξει. Δεν ξεκίνησε νέα επεξεργασία· η κατάσταση εισαγωγής φαίνεται στον πίνακα εργασιών.",
            ]);
        }
        $tmp = tempnam(sourceDirectory($oid), "incoming-");
        chmod($tmp, 0600);
        sourceState($oid, [
            "status" => "downloading",
            "message" => "Γίνεται λήψη και έλεγχος ακεραιότητας.",
        ]);
        if ($client instanceof GoogleSourceClient) {
            $client->onDownloadProgress(
                fn($bytes) => importProgress(
                    $oid,
                    "downloading",
                    "Λήψη αρχείου από το Google Drive.",
                    $bytes,
                    (int) $meta["size"],
                    "bytes",
                ),
            );
        }
        if (
            $sameMetadata &&
            $reprocess &&
            is_file($cache) &&
            !empty($previous["sha256"]) &&
            hash_equals($previous["sha256"], hash_file("sha256", $cache))
        ) {
            if (!copy($cache, $tmp)) {
                throw new \RuntimeException("Could not reuse verified cache.");
            }
            importProgress(
                $oid,
                "verifying",
                "Χρησιμοποιείται το ήδη ελεγμένο αντίγραφο.",
            );
        } else {
            $client->download(
                $meta["id"],
                $tmp,
                $preset ? 20 * 1024 * 1024 : SOURCE_MAX_BYTES,
            );
        }
        importProgress(
            $oid,
            "verifying",
            "Έλεγχος μεγέθους, έκδοσης και ακεραιότητας.",
        );
        clearstatcache(true, $tmp);
        if (
            filesize($tmp) !== (int) $meta["size"] ||
            (!empty($meta["md5Checksum"]) &&
                !hash_equals(
                    strtolower($meta["md5Checksum"]),
                    hash_file("md5", $tmp),
                ))
        ) {
            throw new \DomainException(
                "Το μέγεθος ή το checksum της λήψης δεν συμφωνεί με το Drive.",
            );
        }
        $after = $client->metadata($meta["id"]);
        sourceVerifiedMetadata($after, $cfg["folder_id"]);
        foreach (
            ["id", "size", "modifiedTime", "version", "md5Checksum"]
            as $k
        ) {
            if ((string) ($after[$k] ?? "") !== (string) ($meta[$k] ?? "")) {
                throw new \DomainException(
                    "Το αρχείο άλλαξε κατά τη λήψη. Το προηγούμενο σημείο συγχρονισμού διατηρήθηκε.",
                );
            }
        }
        $sha = hash_file("sha256", $tmp);
        if (!$reprocess && ($previous["sha256"] ?? "") === $sha) {
            unlink($tmp);
            $tmp = null;
            return sourceState($oid, [
                "status" => "unchanged",
                "remote_version" => $meta["version"] ?? null,
                "remote_modified_at" => $meta["modifiedTime"],
                "remote_md5" => $meta["md5Checksum"] ?? "",
                "message" =>
                    "Το περιεχόμενο είναι ίδιο, παρότι άλλαξαν τα στοιχεία μεταφόρτωσης.",
            ]);
        }
        importProgress(
            $oid,
            "unpacking",
            "Έλεγχος και αποσυμπίεση περιεχομένου.",
        );
        $payload = $preset
            ? ["path" => $tmp, "temporary" => false]
            : sourcePayload($tmp, $meta["name"], sourceDirectory($oid));
        $payloadSha = hash_file("sha256", $payload["path"]);
        if (
            !$reprocess &&
            ($previous["payload_sha256"] ?? "") === $payloadSha
        ) {
            if (!rename($tmp, $cache)) {
                throw new \RuntimeException("Could not commit source cache.");
            }
            $tmp = null;
            return sourceState($oid, [
                "status" => "unchanged",
                "sha256" => $sha,
                "payload_sha256" => $payloadSha,
                "remote_id" => $meta["id"],
                "remote_name" => $meta["name"],
                "remote_version" => $meta["version"] ?? null,
                "remote_modified_at" => $meta["modifiedTime"],
                "remote_md5" => $meta["md5Checksum"] ?? "",
                "bytes" => (int) $meta["size"],
                "downloaded_at" => now(),
                "verified_at" => now(),
                "message" =>
                    "Το περιεχόμενο μετά την αποσυμπίεση είναι ίδιο. Δεν ξεκίνησε νέα επεξεργασία.",
            ]);
        }
        if (!sourceEligible($oid)) {
            throw new \DomainException(
                "Η πρόσβαση εισαγωγών του γραφείου άλλαξε. Η εφαρμογή σταμάτησε.",
            );
        }
        $probe = fopen($payload["path"], "rb");
        $head = fread($probe, 32);
        fclose($probe);
        $run = null;
        if (substr($head, 4, 15) === "BlueByte Backup") {
            $report = inspectBlueByte(
                $payload["path"],
                fn($done, $total) => importProgress(
                    $oid,
                    "unpacking",
                    "Έλεγχος περιεχομένων BlueByte backup.",
                    $done,
                    $total,
                    "bytes",
                ),
            );
            if (
                !blueByteRecognized($oid) &&
                !empty($previous["last_backup_created_at"]) &&
                !empty($report["archive_created_at"]) &&
                ($report["archive_created_at"] <
                    $previous["last_backup_created_at"] ||
                    ($report["archive_created_at"] ===
                        $previous["last_backup_created_at"] &&
                        $payloadSha !== ($previous["payload_sha256"] ?? "")))
            ) {
                throw new \DomainException(
                    "Το backup είναι παλαιότερο ή έχει ίδια ώρα με διαφορετικό περιεχόμενο. Δεν αντικαταστάθηκε η ελεγμένη έκδοση.",
                );
            }
            $bridge = runSourceBridge($oid, $payload["path"], $report);
            if ($bridge && !empty($bridge["raw"])) {
                $accepted = acceptSourceExport(
                    $oid,
                    $bridge["raw"],
                    $cfg,
                    $bridge["warnings"] ?? [],
                    blueByteFirstRunAuthorized($oid),
                );
                $run = $accepted["run"];
                $status = $accepted["status"];
                $message = $accepted["message"];
                $report = array_replace($report, $accepted["report"]);
                $report["kind"] = "bluebyte_backup";
            } else {
                $status = !empty($bridge["needs_mapping"])
                    ? "needs_mapping"
                    : "awaiting_sql_export";
                $message = !empty($bridge["needs_mapping"])
                    ? "Η γέφυρα άνοιξε το αντίγραφο και εξήγαγε τη δομή. Απαιτείται η πρώτη ελεγμένη αντιστοίχιση πεδίων BlueByte."
                    : (!empty($bridge["not_enabled"])
                        ? "Η πλατφόρμα πρέπει να ενεργοποιήσει τη γέφυρα BlueByte για αυτό το γραφείο. Το backup διατηρείται ελεγμένο."
                        : "Το backup ελέγχθηκε. Η γέφυρα BlueByte χρειάζεται αρχική σύνδεση με ξεχωριστό SQL Server από τον διαχειριστή της εγκατάστασης. Δεν ενημερώθηκε το πελατολόγιο.");
            }
        } else {
            if (filesize($payload["path"]) > 20 * 1024 * 1024) {
                throw new \DomainException(
                    "Το αρχείο δεδομένων υπερβαίνει τα 20 MB.",
                );
            }
            $conversion = $preset
                ? normalizeImportFiles(
                    adapterFiles($payload["path"], $meta["name"]),
                    $preset,
                    $preset["source_id"],
                    (new \DateTimeImmutable($meta["modifiedTime"]))->format(
                        "Y-m-d\TH:i:sP",
                    ),
                    fn(...$args) => importProgress($oid, ...$args),
                )
                : null;
            $raw = $conversion["raw"] ?? file_get_contents($payload["path"]);
            $accepted = acceptSourceExport(
                $oid,
                $raw,
                $cfg,
                $conversion["warnings"] ?? [],
            );
            $run = $accepted["run"];
            $status = $accepted["status"];
            $message = $accepted["message"];
            $report = $accepted["report"];
            if ($status === "blocked") {
                return sourceState($oid, [
                    "status" => "blocked",
                    "message" => $message,
                    "last_run_id" => $run,
                    "report" => $report,
                ]);
            }
        }
        if (!rename($tmp, $cache)) {
            throw new \RuntimeException("Could not commit source cache.");
        }
        $tmp = null;
        $state = sourceState($oid, [
            "status" => $status,
            "processing_signature" => hash(
                "sha256",
                json_encode([$preset, sourceBridgeSignature($oid)]),
            ),
            "message" => $message,
            "remote_id" => $meta["id"],
            "remote_name" => $meta["name"],
            "remote_version" => $meta["version"] ?? null,
            "remote_modified_at" => $meta["modifiedTime"],
            "remote_md5" => $meta["md5Checksum"] ?? "",
            "sha256" => $sha,
            "payload_sha256" => $payloadSha,
            "bytes" => (int) $meta["size"],
            "downloaded_at" => now(),
            "verified_at" => now(),
            "archive_created_at" => $report["archive_created_at"] ?? null,
            "last_backup_created_at" =>
                $report["archive_created_at"] ??
                ($previous["last_backup_created_at"] ?? null),
            "last_run_id" => $run,
            "report" => $report,
        ]);
        sourceAudit($oid, "source.checked", $run, [
            "status" => $status,
            "sha256" => $sha,
        ]);
        return $state;
    } catch (\Throwable $e) {
        $code = substr(uid(), 0, 10);
        $msg =
            $e instanceof \DomainException
                ? $e->getMessage()
                : "Η εργασία δεν ολοκληρώθηκε. Κωδικός: " . $code;
        error_log("TALOS source " . $code . " " . get_class($e));
        sourceState($oid, [
            "status" => "failed",
            "checked_at" => now(),
            "pending" => false,
            "message" => $msg,
        ]);
        sourceAudit($oid, "source.failed", null, ["code" => $code]);
        return setting("drive_source_state", $oid, []);
    } finally {
        if ($tmp && is_file($tmp)) {
            unlink($tmp);
        }
        if (!empty($payload["temporary"]) && is_file($payload["path"])) {
            unlink($payload["path"]);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function runScheduledSources(array $skip = []): array
{
    if (PHP_SAPI !== "cli") {
        throw new \DomainException("Απαιτείται εργασία PHP CLI.");
    }
    if (is_file(storage("maintenance.lock"))) {
        return ["status" => "maintenance"];
    }
    $f = fopen(storage("source-worker.lock"), "c");
    if (!$f || !flock($f, LOCK_EX | LOCK_NB)) {
        throw new \DomainException("Ο worker πηγών εκτελείται ήδη.");
    }
    $results = [];
    try {
        setSetting("source_worker_heartbeat", ["at" => now()]);
        foreach (
            rows(
                "SELECT scope_id,value FROM settings WHERE name='drive_source'",
            )
            as $r
        ) {
            if (in_array($r["scope_id"], $skip, true)) {
                continue;
            }
            $cfg = json_decode($r["value"], true);
            $state = setting("drive_source_state", $r["scope_id"], []) ?: [];
            $resume = blueByteResumeDue($r["scope_id"], $state);
            if ($resume) {
                $oid = $r["scope_id"];
                $nativeFilter = blueByteFilter($oid);
                setSetting("bluebyte_contact_filter", $nativeFilter, $oid);
                $cfg["auto_apply"] = true;
                $cfg["enabled"] = true;
                $cfg["canonical_source"] =
                    bridgeAccess($oid)["source_id"] ?? "bluebyte";
                setSetting("drive_source", $cfg, $oid);
                sourceAudit($oid, "bluebyte.native.resume", null, [
                    "engine" => BLUEBYTE_ENGINE,
                ]);
            }
            $due =
                $resume ||
                !empty($state["pending"]) ||
                (!empty($cfg["enabled"]) &&
                    (empty($state["checked_at"]) ||
                        time() - strtotime($state["checked_at"] . " UTC") >=
                            60 * (int) ($cfg["interval_minutes"] ?? 60)));
            if ($due) {
                try {
                    $results[$r["scope_id"]] = runOfficeSource($r["scope_id"])[
                        "status"
                    ];
                } catch (\Throwable) {
                    $results[$r["scope_id"]] = "busy_or_failed";
                }
            }
        }
        return $results;
    } finally {
        flock($f, LOCK_UN);
        fclose($f);
    }
}

/** All adapters use exactly the same validation, approval and transactional application. */
function acceptSourceExport(
    string $oid,
    string $raw,
    array $cfg,
    array $warnings = [],
    bool $firstApproval = false,
): array {
    importProgress(
        $oid,
        "validating",
        "Έλεγχος κωδικών, εκδόσεων και συσχετίσεων.",
    );
    try {
        $validated = validateExport($raw);
    } catch (\JsonException) {
        throw new \DomainException(
            "Η πηγή δεν αναγνωρίστηκε. Επιλέξτε το σωστό preset CSV/XML ή τη γέφυρα BlueByte.",
        );
    }
    if (
        !empty($cfg["canonical_source"]) &&
        $validated["data"]["source_id"] !== $cfg["canonical_source"]
    ) {
        throw new \DomainException(
            "Το όνομα της πηγής δεν συμφωνεί με την επιλεγμένη πηγή γραφείου.",
        );
    }
    $run = previewImportForOffice($raw, $oid);
    $r = one(
        "SELECT status,report FROM import_runs WHERE id=? AND office_id=?",
        [$run, $oid],
    );
    $status = $r["status"];
    $report = json_decode($r["report"], true) + [
        "kind" => "talos_json",
        "warnings" => $warnings,
    ];
    if (isset($validated["data"]["bluebyte"])) {
        $report["business_generated_at"] = $validated["generated_at"];
    }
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
    $message = match ($status) {
        "blocked"
            => "Η έκδοση είναι παλαιότερη ή ίδιας ώρας με διαφορετικά δεδομένα. Δεν έγινε ενημέρωση.",
        "identical" => "Η έκδοση έχει ήδη εφαρμοστεί.",
        default => "Ο έλεγχος ολοκληρώθηκε: " .
            $report["customers"] .
            " πελάτες, " .
            $report["policies"] .
            " συμβόλαια. Περιμένει έγκριση στον πίνακα εισαγωγών.",
    };
    if ($status === "ready" && !empty($cfg["auto_apply"])) {
        $source = one(
            "SELECT * FROM import_sources WHERE office_id=? AND name=?",
            [$oid, $cfg["canonical_source"] ?? ""],
        );
        if ((!$source || !$source["last_generated_at"]) && !$firstApproval) {
            throw new \DomainException(
                "Η πρώτη εισαγωγή της πηγής απαιτεί έλεγχο και χειροκίνητη έγκριση.",
            );
        }
        applyImportForOffice(
            $run,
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
        $status = "applied";
        $message = "Η νεότερη έκδοση εφαρμόστηκε επιτυχώς στη βάση TALOS.";
        $report = json_decode(
            one("SELECT report FROM import_runs WHERE id=?", [$run])["report"],
            true,
        );
    }
    return compact("run", "status", "message", "report");
}
