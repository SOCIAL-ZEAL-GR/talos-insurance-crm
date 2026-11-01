<?php
declare(strict_types=1);
namespace Talos;
require_once ROOT . "/vendor/phpmailer/src/Exception.php";
require_once ROOT . "/vendor/phpmailer/src/SMTP.php";
require_once ROOT . "/vendor/phpmailer/src/PHPMailer.php";
/** Track the final DATA acknowledgement to distinguish safe failures from unknown outcomes. */
class TrackedSMTP extends \PHPMailer\PHPMailer\SMTP
{
    public string $step = "connect";
    public string $failedStep = "";
    public string $failedCode = "";
    public bool $dataEndAttempted = false;
    public bool $accepted = false;
    public bool $dataRejected = false;
    protected function sendCommand($command, $commandstring, $expect)
    {
        $this->step = (string) $command;
        if ($command === "DATA END") {
            $this->dataEndAttempted = true;
        }
        $ok = parent::sendCommand($command, $commandstring, $expect);
        // QUIT can overwrite the authentication failure; retain only safe stage/code.
        if (!in_array($command, ["QUIT", "RSET"], true)) {
            $this->failedStep = $ok ? "" : (string) $command;
            $this->failedCode = $ok
                ? ""
                : (string) ($this->getError()["smtp_code"] ?? "");
        }
        if ($command === "DATA END") {
            $this->accepted = (bool) $ok;
            $code = (int) substr($this->getLastReply(), 0, 3);
            $this->dataRejected = !$ok && $code >= 400 && $code <= 599;
        }
        return $ok;
    }
}
function inviteTokenInMessage(array $row): ?string
{
    if (
        preg_match(
            "#/index\.php\?page=activate&token=([a-f0-9]{64})#",
            $row["body"],
            $m,
        )
    ) {
        return $m[1];
    }
    return null;
}
function mailReadiness(array $row): array
{
    if (
        config()["environment"] !== "production" &&
        !in_array(mb_strtolower($row["recipient"]), stagingRecipients(), true)
    ) {
        return [
            "ready" => false,
            "status" => "blocked",
            "message" =>
                "Δεν επιτρέπεται ο παραλήπτης στη λίστα δοκιμών του staging.",
        ];
    }
    $token = inviteTokenInMessage($row);
    if ($token) {
        $i = one(
            "SELECT i.*,u.email,u.office_id FROM invitations i JOIN users u ON u.id=i.user_id WHERE i.token_hash=?",
            [hash("sha256", $token)],
        );
        if (
            !$i ||
            $i["used_at"] ||
            $i["revoked_at"] ||
            $i["expires_at"] < now() ||
            mb_strtolower($i["email"]) !== mb_strtolower($row["recipient"]) ||
            $i["office_id"] !== $row["office_id"]
        ) {
            return [
                "ready" => false,
                "status" => "cancelled",
                "message" =>
                    "Η πρόσκληση έληξε, ανακλήθηκε, χρησιμοποιήθηκε ή άλλαξε παραλήπτη. Εκδώστε νέα πρόσκληση.",
            ];
        }
    }
    $scope = $token ? "platform" : $row["office_id"] ?? "platform";
    $c = mailConfig($scope);
    if ($c["transport"] === "disabled") {
        return [
            "ready" => false,
            "status" => "queued",
            "message" =>
                "Η αποστολή email είναι απενεργοποιημένη. Ρυθμίστε τον Mail server.",
        ];
    }
    if (!$c["from"]) {
        return [
            "ready" => false,
            "status" => "queued",
            "message" => "Δεν έχει οριστεί email αποστολέα.",
        ];
    }
    return ["ready" => true, "scope" => $scope, "config" => $c];
}
function submitMail(array $row, string $scope): array
{
    $c = mailConfig($scope, true);
    $smtp = new TrackedSMTP();
    $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
    $mail->setSMTPInstance($smtp);
    $mail->CharSet = "UTF-8";
    $mail->SMTPDebug = 0;
    $mail->Timeout = 8;
    $smtp->Timelimit = 8;
    $smtp->Timeout = 8;
    try {
        $mail->setFrom($c["from"], $c["sender_name"] ?: "TALOS");
        if ($c["reply_to"]) {
            $mail->addReplyTo($c["reply_to"]);
        }
        $mail->addAddress($row["recipient"]);
        $mail->Subject = $row["subject"];
        $mail->Body = $row["body"];
        $mail->isHTML(false);
        if ($c["transport"] === "smtp") {
            $mail->isSMTP();
            $mail->Host = $c["host"];
            $mail->Port = (int) $c["port"];
            $mail->SMTPAuth = true;
            $mail->Username = $c["username"];
            $mail->Password = $c["password"];
            $mail->SMTPSecure =
                $c["encryption"] === "tls"
                    ? \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
                    : \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
            $mail->SMTPOptions = [
                "ssl" => [
                    "verify_peer" => true,
                    "verify_peer_name" => true,
                    "allow_self_signed" => false,
                ],
            ];
            // A private custom CA may be configured for controlled integration tests/enterprise SMTP.
            if (!empty(config()["smtp_ca_file"])) {
                $mail->SMTPOptions["ssl"]["cafile"] = config()["smtp_ca_file"];
            }
        } else {
            $mail->isMail();
        }
        $mail->send();
        return [
            "status" => "submitted",
            "message" =>
                "Ο mail server αποδέχθηκε το μήνυμα. Η παράδοση στο inbox δεν έχει επιβεβαιωθεί.",
        ];
    } catch (\Throwable) {
        if ($smtp->accepted) {
            return [
                "status" => "submitted",
                "message" =>
                    "Το μήνυμα έγινε αποδεκτό πριν από σφάλμα κλεισίματος σύνδεσης. Δεν επαναποστέλλεται.",
            ];
        }
        if (
            $c["transport"] === "smtp" &&
            (!$smtp->dataEndAttempted || $smtp->dataRejected)
        ) {
            $step = preg_replace(
                "/[^A-Z0-9 _-]/",
                "",
                strtoupper($smtp->failedStep ?: $smtp->step),
            );
            $error = $smtp->getError();
            $code = $smtp->failedCode ?: (string) ($error["smtp_code"] ?? "");
            $code = preg_match('/^[245][0-9]{2}$/', $code)
                ? " SMTP " . $code . "."
                : "";
            $hint =
                str_contains($step, "AUTH") ||
                str_contains($step, "PASSWORD") ||
                $step === "USERNAME"
                    ? "Απέτυχε η πιστοποίηση SMTP. Ελέγξτε username και κωδικό."
                    : (str_contains($step, "STARTTLS")
                        ? "Απέτυχε η σύνδεση TLS. Ελέγξτε θύρα και πιστοποιητικό."
                        : (str_contains($step, "MAIL FROM")
                            ? "Ο server απέρριψε τον αποστολέα. Ελέγξτε το email αποστολής."
                            : (str_contains($step, "RCPT")
                                ? "Ο server απέρριψε τον παραλήπτη."
                                : "Απέτυχε η σύνδεση SMTP. Ελέγξτε host, θύρα, TLS και πρόσβαση από το hosting.")));
            return [
                "status" => "failed",
                "message" => mb_substr(
                    $hint .
                        $code .
                        " Στάδιο: " .
                        $step .
                        ". Δεν επιβεβαιώθηκε αποδοχή.",
                    0,
                    200,
                ),
            ];
        }
        return [
            "status" => "unknown",
            "message" =>
                "Δεν γνωρίζουμε αν ο mail server αποδέχθηκε το μήνυμα. Ελέγξτε τα logs πριν από επανάληψη.",
        ];
    } finally {
        $mail->smtpClose();
    }
}
function dispatchMessage(string $id, bool $retrySafe = false): array
{
    $row = transaction(function () use ($id, $retrySafe) {
        $r = one("SELECT * FROM outbox WHERE id=? FOR UPDATE", [$id]);
        $statuses = $retrySafe ? ["queued", "blocked", "failed"] : ["queued"];
        if (!$r || !in_array($r["status"], $statuses, true)) {
            return null;
        }
        $ready = mailReadiness($r);
        if (!$ready["ready"]) {
            update(
                "outbox",
                [
                    "status" => $ready["status"],
                    "last_error" => $ready["message"],
                ],
                $id,
            );
            return ["stopped" => $ready];
        }
        update(
            "outbox",
            [
                "status" => "sending",
                "attempts" => (int) $r["attempts"] + 1,
                "last_error" => null,
            ],
            $id,
        );
        return ["row" => $r, "scope" => $ready["scope"]];
    });
    if (!$row) {
        return [
            "status" => "unchanged",
            "message" => "Το μήνυμα δεν περιμένει ασφαλή αποστολή.",
        ];
    }
    if (isset($row["stopped"])) {
        return $row["stopped"];
    }
    $result = submitMail($row["row"], $row["scope"]);
    $fields = [
        "status" => $result["status"],
        "last_error" =>
            $result["status"] === "submitted" ? null : $result["message"],
    ];
    if ($result["status"] === "submitted") {
        $fields["sent_at"] = now();
        $fields["body"] =
            "[Περιεχόμενο αφαιρέθηκε μετά την αποδοχή από τον mail server]";
    }
    update("outbox", $fields, $id);
    setSetting("last_mail_dispatch", [
        "at" => now(),
        "status" => $result["status"],
    ]);
    return $result;
}
function deliverySummary(array $r): string
{
    return match ($r["status"]) {
        "submitted"
            => "Η πρόσκληση έγινε αποδεκτή από τον mail server. Ελέγξτε και τον φάκελο ανεπιθύμητων.",
        "queued" => "Η πρόσκληση καταχωρίστηκε αλλά ΔΕΝ απεστάλη: " .
            $r["message"],
        "blocked" => "Η πρόσκληση ΔΕΝ απεστάλη: " . $r["message"],
        "cancelled"
            => "Η πρόσκληση δεν είναι πλέον έγκυρη. Εκδώστε νέα από την καρτέλα του γραφείου.",
        default => $r["message"],
    };
}
function queueInvitationRecord(array $u): string
{
    q("SELECT id FROM users WHERE id=? FOR UPDATE", [$u["id"]]);
    q(
        "UPDATE invitations SET revoked_at=? WHERE user_id=? AND used_at IS NULL AND revoked_at IS NULL",
        [now(), $u["id"]],
    );
    $token = bin2hex(random_bytes(32));
    $hours = (int) platformPolicy("registration")["invite_hours"];
    insert("invitations", [
        "id" => uid(),
        "user_id" => $u["id"],
        "token_hash" => hash("sha256", $token),
        "expires_at" => gmdate("Y-m-d H:i:s", time() + $hours * 3600),
        "created_at" => now(),
    ]);
    $link = config()["app_url"] . "/index.php?page=activate&token=" . $token;
    return enqueue(
        $u["email"],
        "Πρόσκληση TALOS",
        "Σας προσκαλούμε να ενεργοποιήσετε την πρόσβασή σας στο TALOS.\nΟρίστε προσωπικό κωδικό: " .
            $link .
            "\nΟ σύνδεσμος λήγει σε " .
            $hours .
            " ώρες και χρησιμοποιείται μία φορά.",
        $u["office_id"],
    );
}
