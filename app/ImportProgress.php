<?php
declare(strict_types=1);
namespace Talos;
/** Progress lives outside SQL transactions, so another PHP request can observe it. */
function importProgressPath(string $oid): string
{
    return sourceDirectory($oid) . "/progress.json";
}
function importProgressRead(string $oid): array
{
    $path = importProgressPath($oid);
    if (!is_file($path)) {
        return [];
    }
    $v = json_decode((string) file_get_contents($path), true);
    return is_array($v) ? $v : [];
}
function importProgress(
    string $oid,
    string $stage,
    string $message,
    ?int $done = null,
    ?int $total = null,
    string $unit = "",
    bool $start = false,
): void {
    $old = importProgressRead($oid);
    $terminal = in_array(
        $stage,
        [
            "completed",
            "ready",
            "unchanged",
            "failed",
            "blocked",
            "needs_bridge",
            "needs_mapping",
        ],
        true,
    );
    $history = $old["history"] ?? [];
    if ($start && !empty($old["job_id"])) {
        $history[] = array_intersect_key(
            $old,
            array_flip([
                "job_id",
                "stage",
                "message",
                "started_at",
                "updated_at",
                "done",
                "total",
                "unit",
            ]),
        );
        $history = array_slice($history, -15);
    }
    $events = $start ? [] : $old["events"] ?? [];
    if ($start || ($old["stage"] ?? "") !== $stage) {
        $events[] = ["stage" => $stage, "message" => $message, "at" => now()];
    }
    $v = [
        "job_id" => $start ? uid() : $old["job_id"] ?? uid(),
        "stage" => $stage,
        "message" => $message,
        "started_at" => $start ? now() : $old["started_at"] ?? now(),
        "updated_at" => now(),
        "done" => $done,
        "total" => $total,
        "unit" => $unit,
        "percent" =>
            $total && $done !== null
                ? min(100, max(0, (int) floor((100 * $done) / $total)))
                : null,
        "terminal" => $terminal,
        "events" => array_slice($events, -20),
        "history" => $history,
    ];
    $path = importProgressPath($oid);
    $tmp = tempnam(dirname($path), "progress-");
    if (!$tmp) {
        throw new \RuntimeException("Progress storage unavailable.");
    }
    try {
        chmod($tmp, 0600);
        if (
            file_put_contents(
                $tmp,
                json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ) === false ||
            !rename($tmp, $path)
        ) {
            throw new \RuntimeException("Could not save progress.");
        }
    } finally {
        if (is_file($tmp)) {
            unlink($tmp);
        }
    }
}
function importProgressForDisplay(string $oid, ?array $source = null): array
{
    $source ??= sourceDisplayState(
        $oid,
        setting("drive_source_state", $oid, []) ?: [],
    );
    $progress = importProgressRead($oid);
    if (
        ($source["status"] ?? "") === "needs_mapping" &&
        ($progress["stage"] ?? "") === "needs_bridge"
    ) {
        $progress["stage"] = "needs_mapping";
        $progress["terminal"] = true;
    }
    if (
        ($progress["stage"] ?? "") === "unchanged" &&
        ($source["transport_status"] ?? "") === "unchanged"
    ) {
        $progress["message"] = $source["message"];
        $progress["stage"] = match ($source["status"]) {
            "needs_mapping" => "needs_mapping",
            "awaiting_sql_export" => "needs_bridge",
            "ready" => "ready",
            default => "unchanged",
        };
        $progress["terminal"] = true;
        $progress["done"] = $progress["total"] = $progress["percent"] = null;
    }
    return $progress;
}
function importProgressEndpoint(bool $platform = false): never
{
    if ($platform) {
        need("integrations.view");
        if (!isPlatform()) {
            throw new \DomainException("Απαιτείται πλατφόρμα.");
        }
        $oid = (string) ($_GET["office"] ?? "");
        if (!one("SELECT id FROM offices WHERE id=?", [$oid])) {
            throw new \DomainException("Μη διαθέσιμο γραφείο.");
        }
    } else {
        need("imports.view");
        guardFeature("imports");
        if (isPlatform() || isPortal() || !user()["folders_all"]) {
            throw new \DomainException(
                "Απαιτείται πρόσβαση στους φακέλους του γραφείου.",
            );
        }
        $oid = officeId();
    }
    $source = sourceDisplayState(
        $oid,
        setting("drive_source_state", $oid, []) ?: [],
    );
    $progress = importProgressForDisplay($oid, $source);
    $schemaDownload =
        can($platform ? "integrations.edit" : "imports.configure") &&
        sourceSchemaDownloadReady($oid, $source);
    // Polling must not hold the browser session while a background task is running.
    session_write_close();
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode(
        [
            "progress" => (object) $progress,
            "controls" => ["schema_download" => $schemaDownload],
            "source" => array_intersect_key(
                $source,
                array_flip([
                    "status",
                    "message",
                    "checked_at",
                    "downloaded_at",
                    "transport_status",
                ]),
            ),
        ],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
    );
    exit();
}
function importProgressPanel(?string $office = null): string
{
    if (isPlatform()) {
        need("integrations.view");
        if (!$office) {
            return "";
        }
    } elseif (!user()["folders_all"]) {
        return "";
    }
    $oid = $office ?? officeId();
    $p = importProgressForDisplay($oid);
    $progress =
        '<section id="import-progress" data-url="' .
        e(
            isPlatform()
                ? url("bridge-progress", ["office" => $oid])
                : url("import-progress"),
        ) .
        '" aria-label="Πορεία εισαγωγής"><p data-progress-message role="status">' .
        e($p["message"] ?? "Δεν εκτελείται εισαγωγή.") .
        '</p><progress max="100"' .
        (!isset($p["job_id"]) ||
        (!empty($p["terminal"]) && ($p["stage"] ?? "") !== "completed") ||
        ($p["stage"] ?? "") === "queued"
            ? " hidden"
            : "") .
        (isset($p["percent"]) ? ' value="' . (int) $p["percent"] . '"' : "") .
        ' aria-label="Πρόοδος τρέχοντος σταδίου"></progress><p data-progress-count></p><p>Το ποσοστό αφορά το τρέχον στάδιο. Η επιτυχής λήψη δεν σημαίνει ολοκλήρωση εισαγωγής.</p><ol data-progress-events></ol><details><summary>Πρόσφατες εργασίες</summary><ul data-progress-history></ul></details><p data-progress-connection></p></section>';
    return box("Πορεία λήψης και εισαγωγής", $progress);
}
