<?php
declare(strict_types=1);
namespace Talos;

/** Feedback is tied to the current action; it never means confirmed inbox delivery. */
function mailFeedbackRequest(): bool
{
    return $_SERVER["REQUEST_METHOD"] === "POST" &&
        in_array(
            (string) ($_POST["action"] ?? ""),
            ["mail-test", "mail-settings-save"],
            true,
        ) &&
        str_contains(
            strtolower((string) ($_SERVER["HTTP_ACCEPT"] ?? "")),
            "application/json",
        );
}
function mailFeedbackFinish(string $kind, array $result): never
{
    if (mailFeedbackRequest()) {
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode(
            $result + ["kind" => $kind],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
        );
        exit();
    }
    $_SESSION["mail_feedback"][$kind] = $result;
    header(
        "Location: " .
            url("settings", ["tab" => "email"]) .
            ($kind === "test" ? "#mail-test-result" : "#mail-save-result"),
        true,
        303,
    );
    exit();
}
function newMailTestSubmission(): string
{
    $key = uid();
    $_SESSION["mail_test_submissions"][$key] = null;
    $_SESSION["mail_test_submissions"] = array_slice(
        $_SESSION["mail_test_submissions"],
        -30,
        null,
        true,
    );
    return $key;
}
function mailTestResult(array $row): array
{
    $status = (string) $row["status"];
    $message = match ($status) {
        "submitted"
            => "Ο mail server αποδέχθηκε το δοκιμαστικό email. Ελέγξτε inbox και ανεπιθύμητα στον παραλήπτη.",
        "blocked"
            => "Δεν στάλθηκε: ο παραλήπτης δεν περιλαμβάνεται στα επιτρεπόμενα email του staging.",
        "failed" => $row["last_error"] ?:
        "Η αποστολή απέτυχε πριν από αποδοχή από τον mail server.",
        "unknown"
            => "Δεν επιβεβαιώθηκε αν ο mail server αποδέχθηκε το email. Ελέγξτε τον server πριν από νέα προσπάθεια.",
        "sending"
            => "Η δοκιμή έχει καταγραφεί και εκκρεμεί η τελική της κατάσταση. Ανανεώστε τον έλεγχο πριν επαναλάβετε.",
        "queued" => $row["last_error"] ?:
        "Η δοκιμή καταχωρίστηκε, αλλά δεν έχει αποσταλεί.",
        default
            => "Η δοκιμή δεν ολοκληρώθηκε. Ελέγξτε την καταγεγραμμένη κατάσταση.",
    };
    return [
        "status" => $status,
        "message" => $message,
        "recipient" => $row["recipient"],
        "reference" => substr($row["id"], 0, 10),
        "created_at" => $row["created_at"],
        "sent_at" => $row["sent_at"],
        "attempts" => (int) $row["attempts"],
    ];
}
function mailFeedbackTitle(string $status): string
{
    return match ($status) {
        "submitted" => "Ο mail server αποδέχθηκε το email",
        "saved" => "Οι ρυθμίσεις αποθηκεύτηκαν",
        "blocked" => "Η δοκιμή μπλοκαρίστηκε",
        "failed" => "Η αποστολή απέτυχε",
        "unknown" => "Το αποτέλεσμα είναι αβέβαιο",
        "sending" => "Η δοκιμή εκκρεμεί",
        "queued" => "Η δοκιμή δεν έχει σταλεί",
        "error" => "Η ενέργεια δεν ολοκληρώθηκε",
        default => "Δεν έχει καταγραφεί δοκιμή",
    };
}
function mailFeedbackBox(string $id, array $result): string
{
    $state = $result["status"] ?? "idle";
    $s =
        '<div id="' .
        e($id) .
        '" class="mail-feedback" data-state="' .
        e($state) .
        '" role="status" aria-live="polite" aria-atomic="true" tabindex="-1"><h3>' .
        e(
            $id === "mail-save-result" && $state === "idle"
                ? "Ρυθμίσεις αποστολής"
                : mailFeedbackTitle($state),
        ) .
        "</h3><p data-feedback-message>" .
        e(
            $result["message"] ??
                "Πατήστε «Αποστολή δοκιμαστικού email». Το αποτέλεσμα θα εμφανιστεί εδώ.",
        ) .
        "</p>";
    if (!empty($result["recipient"])) {
        $s .=
            "<p>Παραλήπτης: <strong>" .
            e($result["recipient"]) .
            "</strong></p>";
    }
    if (!empty($result["reference"])) {
        $s .=
            "<small>Αναφορά δοκιμής: " .
            e($result["reference"]) .
            " · Καταχώριση: " .
            e(uiDateTime($result["created_at"])) .
            "</small>";
    }
    return $s . "</div>";
}
function mailTestHistory(): array
{
    return rows(
        "SELECT o.id,o.recipient,o.status,o.attempts,o.last_error,o.created_at,o.sent_at FROM audit_log a JOIN outbox o ON o.id=a.entity_id WHERE a.actor_id=? AND a.action=? AND o.office_id <=> ? ORDER BY a.id DESC LIMIT 5",
        [user()["id"], "mail.test", user()["office_id"]],
    );
}
