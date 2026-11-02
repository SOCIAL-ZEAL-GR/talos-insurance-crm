<?php
declare(strict_types=1);
namespace Talos;
function needMailSend(): void
{
    if (isPlatform()) {
        need("jobs.run");
    } else {
        need("mail.send");
    }
}
function managedOutbox(string $id): array
{
    $r = one("SELECT * FROM outbox WHERE id=?", [$id]);
    if (!$r || (!isPlatform() && $r["office_id"] !== officeId())) {
        throw new \DomainException("Μη διαθέσιμο μήνυμα.");
    }
    return $r;
}
function boundedInt(string $key, int $min, int $max): int
{
    $raw = input($key, 20);
    if (!ctype_digit($raw) || (int) $raw < $min || (int) $raw > $max) {
        throw new \DomainException(
            "Ελέγξτε το πεδίο " . $key . " (" . $min . "–" . $max . ").",
        );
    }
    return (int) $raw;
}
function safeUrl(string $value): string
{
    if ($value === "") {
        return "";
    }
    if (
        str_starts_with($value, "/") &&
        !str_starts_with($value, "//") &&
        !preg_match("/[\\\\\s]/", $value)
    ) {
        return $value;
    }
    $p = parse_url($value);
    if (
        !filter_var($value, FILTER_VALIDATE_URL) ||
        !in_array($p["scheme"] ?? "", ["https", "http"], true) ||
        isset($p["user"])
    ) {
        throw new \DomainException("Μη έγκυρο URL.");
    }
    return $value;
}
function settingsAction(string $a): never
{
    $scope = user()["office_id"] ?? "platform";
    $id = input("id", 32);
    switch ($a) {
        case "mail-settings-save":
            need("settings.edit");
            if (!isPlatform()) {
                need("mail.configure");
            }
            saveMailSettings($scope);
            audit("settings.mail.saved", null, [
                "scope" => $scope,
                "password_updated" =>
                    (string) ($_POST["smtp_password"] ?? "") !== "",
            ]);
            mailFeedbackFinish("save", [
                "status" => "saved",
                "transport" => mailConfig($scope)["transport"],
                "message" =>
                    "Ο mail server αποθηκεύτηκε. Αυτό δεν αποτελεί δοκιμή αποστολής. Πατήστε «Αποστολή δοκιμαστικού email» παρακάτω.",
            ]);
        case "mail-test":
            need("settings.edit");
            if (!isPlatform()) {
                need("mail.configure");
            }
            $to = email(required("test_recipient", 190));
            $submission = required("submission_id", 32);
            if (
                !array_key_exists(
                    $submission,
                    $_SESSION["mail_test_submissions"] ?? [],
                )
            ) {
                throw new \DomainException(
                    "Η φόρμα δοκιμής έληξε. Ανανεώστε τη σελίδα πριν δοκιμάσετε ξανά.",
                );
            }
            $existing = $_SESSION["mail_test_submissions"][$submission];
            if ($existing) {
                $row = managedOutbox($existing);
                $result = mailTestResult($row);
                $result["next_submission_id"] = newMailTestSubmission();
                mailFeedbackFinish("test", $result);
            }
            $id = enqueue(
                $to,
                "TALOS · Δοκιμή αποστολής",
                "Αυτό είναι δοκιμαστικό μήνυμα από το TALOS. Δεν περιλαμβάνει δεδομένα πελάτη.",
                user()["office_id"],
            );
            $_SESSION["mail_test_submissions"][$submission] = $id;
            // Record before contacting SMTP so an interrupted request remains diagnosable.
            audit("mail.test", $id, ["status" => "queued"]);
            dispatchMessage($id);
            $result = mailTestResult(managedOutbox($id));
            $result["next_submission_id"] = newMailTestSubmission();
            mailFeedbackFinish("test", $result);
        case "mail-dispatch":
            needMailSend();
            managedOutbox($id);
            $r = dispatchMessage($id, true);
            audit("mail.dispatch", $id, ["status" => $r["status"]]);
            flash($r["message"]);
            redirect(isPlatform() ? "jobs" : "mail");
        case "mail-run":
            needMailSend();
            $r = sendOutbox(10, isPlatform() ? null : officeId());
            audit("mail.queue.run", null, $r);
            flash("Αποτελέσματα: " . json_encode($r, JSON_UNESCAPED_UNICODE));
            redirect(isPlatform() ? "jobs" : "mail");
        case "mail-reconcile":
            needMailSend();
            managedOutbox($id);
            $reason = required("reason", 500);
            if (!isset($_POST["confirmed_not_accepted"])) {
                throw new \DomainException(
                    "Χρειάζεται επιβεβαίωση ότι ο mail server ΔΕΝ αποδέχθηκε το μήνυμα.",
                );
            }
            transaction(function () use ($id, $reason) {
                $r = one("SELECT * FROM outbox WHERE id=? FOR UPDATE", [$id]);
                if (!in_array($r["status"], ["unknown", "sending"], true)) {
                    throw new \DomainException(
                        "Η κατάσταση δεν απαιτεί συμφωνία.",
                    );
                }
                if (
                    $r["status"] === "sending" &&
                    strtotime($r["created_at"] . " UTC") > time() - 600
                ) {
                    throw new \DomainException(
                        "Η αποστολή μπορεί να βρίσκεται ακόμη σε εξέλιξη.",
                    );
                }
                update(
                    "outbox",
                    [
                        "status" => "queued",
                        "last_error" =>
                            "Ελέγχθηκε ότι δεν έγινε αποδοχή· αναμονή ρητής αποστολής.",
                    ],
                    $id,
                );
                audit("mail.reconciled", $id, ["reason" => $reason]);
            });
            flash("Το μήνυμα επανήλθε στην ουρά. Δεν επαναστάλθηκε αυτόματα.");
            redirect(isPlatform() ? "jobs" : "mail");
        case "office-owner-invite":
            need("offices.edit");
            if (!isPlatform()) {
                throw new \DomainException("Απαιτείται πλατφόρμα.");
            }
            $target = one(
                "SELECT u.* FROM users u JOIN roles r ON r.id=u.role_id WHERE u.office_id=? AND u.kind=? AND u.active=0 AND r.all_access=1 ORDER BY u.created_at LIMIT 1",
                [$id, "office"],
            );
            if (!$target) {
                throw new \DomainException(
                    "Δεν υπάρχει ανενεργός υπεύθυνος προς πρόσκληση.",
                );
            }
            $outbox = transaction(function () use ($target) {
                $outbox = queueInvitationRecord($target);
                audit("office.owner.invited", $target["office_id"]);
                return $outbox;
            });
            flash(deliverySummary(dispatchMessage($outbox)));
            redirect("offices", ["id" => $id]);
        case "settings-section-save":
            need("settings.edit");
            $section = required("section", 30);
            if ($section === "identity") {
                $old = setting("identity", $scope, []);
                $old = array_replace($old, [
                    "name" => required("name"),
                    "support_email" => email(required("support_email", 190)),
                    "phone" => input("phone", 80),
                    "address" => input("address", 500),
                    "tax_id" => input("tax_id", 50),
                ]);
                setSetting("identity", $old, $scope);
            } elseif ($section === 'localization') {
                setSetting('localization', ['timezone' => validTimezone(required('timezone', 80))], $scope);
            } elseif ($section === "office-documents" && !isPlatform()) {
                $old = setting("identity", $scope, []);
                $old = array_replace($old, [
                    "terms" => input("terms", 15000),
                    "terms_version" => input("terms_version", 80),
                ]);
                setSetting("identity", $old, $scope);
            } elseif ($section === "office-payments" && !isPlatform()) {
                $banks = [];
                foreach ((array) ($_POST["bank_name"] ?? []) as $i => $name) {
                    $name = trim((string) $name);
                    $iban = preg_replace(
                        "/\s+/",
                        "",
                        strtoupper((string) ($_POST["bank_iban"][$i] ?? "")),
                    );
                    $beneficiary = trim(
                        (string) ($_POST["bank_beneficiary"][$i] ?? ""),
                    );
                    if ($name === "" && $iban === "") {
                        continue;
                    }
                    if (
                        count($banks) >= 5 ||
                        strlen($name) > 100 ||
                        strlen($beneficiary) > 180 ||
                        !validIban($iban)
                    ) {
                        throw new \DomainException(
                            "Ελέγξτε τα στοιχεία τραπεζών/IBAN. Μέχρι 5 λογαριασμοί.",
                        );
                    }
                    $banks[] = [
                        "name" => $name,
                        "iban" => $iban,
                        "beneficiary" => $beneficiary,
                    ];
                }
                $iris = input("iris", 190);
                $instructions = input("instructions", 4000);
                $old = setting("identity", $scope, []);
                $old["banks"] =
                    implode(
                        "\n\n",
                        array_map(
                            fn($b) => $b["name"] .
                                "\n" .
                                $b["iban"] .
                                "\nΔικαιούχος: " .
                                $b["beneficiary"],
                            $banks,
                        ),
                    ) .
                    ($iris !== "" ? "\n\nIRIS: " . $iris : "") .
                    ($instructions !== "" ? "\n\n" . $instructions : "");
                setSetting("identity", $old, $scope);
                setSetting(
                    "payment_accounts",
                    [
                        "banks" => $banks,
                        "iris" => $iris,
                        "instructions" => $instructions,
                    ],
                    $scope,
                );
            } elseif (isPlatform() && $section === "security") {
                setSetting("policy_security", [
                    "session_minutes" => boundedInt("session_minutes", 5, 120),
                    "login_attempts" => boundedInt("login_attempts", 3, 10),
                    "block_minutes" => boundedInt("block_minutes", 5, 60),
                    "password_min" => boundedInt("password_min", 12, 64),
                ]);
            } elseif (isPlatform() && $section === "registration") {
                setSetting("policy_registration", [
                    "mode" => "invite",
                    "trial_days" => boundedInt("trial_days", 0, 90),
                    "grace_days" => boundedInt("grace_days", 0, 30),
                    "invite_hours" => boundedInt("invite_hours", 1, 168),
                ]);
            } elseif (isPlatform() && $section === "billing") {
                setSetting("policy_billing", [
                    "currency" => "EUR",
                    "invoice_prefix" => input("invoice_prefix", 40),
                    "provider" => input("provider", 120),
                    "tax_note" => input("tax_note", 2000),
                ]);
            } elseif ($section === "links") {
                $links = [];
                foreach (["terms", "privacy", "help", "status"] as $key) {
                    $links[$key] = safeUrl(input($key, 500));
                }
                setSetting("policy_links", $links, $scope);
            } elseif (isPlatform() && $section === "backups") {
                setSetting("policy_backups", [
                    "retention_days" => boundedInt("retention_days", 1, 3650),
                    "offsite_note" => input("offsite_note", 1000),
                ]);
            } else {
                throw new \DomainException("Μη διαθέσιμη ενότητα ρυθμίσεων.");
            }
            audit("settings.section.saved", null, ["section" => $section]);
            flash("Οι ρυθμίσεις αποθηκεύτηκαν.");
            redirect("settings", [
                "tab" => input("return_tab", 30) ?: "general",
            ]);
    }
    throw new \DomainException("Άγνωστη ενέργεια ρυθμίσεων.");
}
function validIban(string $iban): bool
{
    if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/D', $iban)) {
        return false;
    }
    $s = substr($iban, 4) . substr($iban, 0, 4);
    $remainder = 0;
    foreach (str_split($s) as $c) {
        $value = ctype_alpha($c) ? (string) (ord($c) - 55) : $c;
        foreach (str_split($value) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }
    }
    return $remainder === 1;
}
function settingsSectionForm(string $section, string $body, string $tab): string
{
    if (!can("settings.edit")) {
        return "<fieldset disabled>" . $body . "</fieldset>";
    }
    return form(
        "settings-section-save",
        '<input type="hidden" name="section" value="' .
            e($section) .
            '"><input type="hidden" name="return_tab" value="' .
            e($tab) .
            '">' .
            $body,
    );
}
function settingsPanel(): string
{
    $platform = isPlatform();
    $scope = user()["office_id"] ?? "platform";
    $tab = (string) ($_GET["tab"] ?? "general");
    $tabs = $platform
        ? [
            "general" => "Γενικά",
            "security" => "Ασφάλεια",
            "email" => "Mail server",
            "registration" => "Εγγραφές",
            "billing" => "Χρεώσεις",
            "links" => "Σύνδεσμοι",
            "system" => "Σύστημα",
        ]
        : [
            "general" => "Στοιχεία γραφείου",
            "payments" => "Τράπεζες & IRIS",
            "email" => "Επικοινωνία & email",
            "portal" => "Πύλη & ενημερώσεις",
            "users" => "Χρήστες & ρόλοι",
            "links" => "Σύνδεσμοι",
            "system" => "Σύστημα & μεταφορά",
        ];
    if (!isset($tabs[$tab])) {
        throw new \DomainException("Μη διαθέσιμη καρτέλα.");
    }
    $s = uiTabs(
        array_map(
            fn($k, $v) => [$v, "settings", ["tab" => $k], true],
            array_keys($tabs),
            array_values($tabs),
        ),
        "settings:" . $tab,
    );
    $identity = setting("identity", $scope, []);
    if ($tab === "general") {
        $body =
            '<div class="tl-formgrid">' .
            field(
                "name",
                $platform ? "Όνομα πλατφόρμας" : "Επωνυμία γραφείου",
                $identity["name"] ?? "TALOS",
                "text",
                true,
            ) .
            field(
                "support_email",
                "Email επικοινωνίας",
                $identity["support_email"] ?? user()["email"],
                "email",
                true,
            ) .
            field("phone", "Τηλέφωνο", $identity["phone"] ?? "") .
            field("address", "Διεύθυνση", $identity["address"] ?? "") .
            field(
                "tax_id",
                "ΑΦΜ / εταιρικό αναγνωριστικό",
                $identity["tax_id"] ?? "",
            ) .
            "</div>";
        $s .= box($tabs[$tab], settingsSectionForm("identity", $body, $tab));
        $zones = ['Europe/Athens'=>'Ελλάδα — Europe/Athens', 'Asia/Nicosia'=>'Κύπρος — Asia/Nicosia'];
        foreach (\DateTimeZone::listIdentifiers() as $zone) $zones[$zone] ??= str_replace('_', ' ', $zone);
        $s .= box('Ημερομηνίες και ζώνη ώρας', settingsSectionForm('localization',
            '<p>Μορφή ημερομηνίας: ηη/μμ/εεεε. Η εβδομάδα ξεκινά τη Δευτέρα.</p>'.
            select('timezone','Ζώνη ώρας',$zones,timezoneForScope($scope)).
            '<p class="muted">Η ζώνη εφαρμόζεται στο σημερινό όριο ημέρας και στην εμφάνιση ώρας'.($platform?'. Κάθε γραφείο μπορεί να επιλέξει τη δική του ζώνη.': ' για το γραφείο και τους χρήστες του.').'</p>', $tab));
        $s .= box(
            "Διεύθυνση και χρόνος",
            "<p>URL εγκατάστασης: <code>" .
                e(config()["app_url"]) .
                '</code></p><p>Ζώνη εμφάνισης: '.e(timezoneForScope($scope)).' · timestamps βάσης UTC.</p><p class="muted">Η μεταφορά URL γίνεται από το ιδιωτικό config και το deployment, ώστε να διατηρούνται σωστά οι σύνδεσμοι πρόσκλησης και οι συνεδρίες.</p>',
        );
    }
    if ($tab === "security") {
        $c = platformPolicy("security");
        $body =
            '<div class="tl-formgrid">' .
            field(
                "session_minutes",
                "Λήξη αδράνειας συνεδρίας (λεπτά)",
                $c["session_minutes"],
                "number",
                true,
            ) .
            field(
                "login_attempts",
                "Προσπάθειες σύνδεσης πριν από αποκλεισμό",
                $c["login_attempts"],
                "number",
                true,
            ) .
            field(
                "block_minutes",
                "Διάρκεια αποκλεισμού (λεπτά)",
                $c["block_minutes"],
                "number",
                true,
            ) .
            field(
                "password_min",
                "Ελάχιστο μήκος νέου κωδικού",
                $c["password_min"],
                "number",
                true,
            ) .
            "</div><p>Οι τιμές εφαρμόζονται από τον server. Οι νέοι κωδικοί ακολουθούν την τρέχουσα πολιτική.</p>";
        $s .=
            box(
                "Πολιτική πρόσβασης",
                settingsSectionForm("security", $body, $tab),
            ) .
            box(
                "Επιβεβαίωση και έλεγχος",
                "<p>Νέοι λογαριασμοί ενεργοποιούνται με προσωπική πρόσκληση μίας χρήσης. Η ανάκληση ισχύει σε ήδη ενεργές συνεδρίες.</p><p>MFA / SSO: δεν έχουν υλοποιηθεί. Δεν εμφανίζονται ως ενεργές προστασίες.</p>" .
                    linkTo("Ρόλοι και δικαιώματα", "roles") .
                    " · " .
                    linkTo("Ιστορικό ενεργειών", "audit"),
            );
    }
    if ($tab === "email") {
        $s .= mailSettingsPanel($scope);
    }
    if ($tab === "registration") {
        $c = platformPolicy("registration");
        $body =
            '<p><strong>Εγγραφή γραφείων: με πρόσκληση από την πλατφόρμα.</strong> Η δημόσια αυτοεγγραφή και οι αιτήσεις έγκρισης δεν έχουν ενεργοποιηθεί.</p><div class="tl-formgrid">' .
            field(
                "trial_days",
                "Ημέρες αρχικής δοκιμής γραφείου",
                $c["trial_days"],
                "number",
                true,
            ) .
            field(
                "grace_days",
                "Ημέρες χάριτος μετά τη λήξη",
                $c["grace_days"],
                "number",
                true,
            ) .
            field(
                "invite_hours",
                "Διάρκεια νέας πρόσκλησης (ώρες)",
                $c["invite_hours"],
                "number",
                true,
            ) .
            '</div><p class="muted">Η διάρκεια εφαρμόζεται σε νέες προσκλήσεις. Προηγούμενη εκκρεμής πρόσκληση ακυρώνεται κατά την επανέκδοση.</p>';
        $s .= box(
            "Εγγραφές και προσκλήσεις",
            settingsSectionForm("registration", $body, $tab),
        );
    }
    if ($tab === "billing") {
        $c = platformPolicy("billing");
        $body =
            '<p>Νόμισμα: EUR. Η αλλαγή νομίσματος υπάρχουσας βάσης δεν υποστηρίζεται.</p><div class="tl-formgrid">' .
            field(
                "invoice_prefix",
                "Πρόθεμα αναφορών τιμολόγησης",
                $c["invoice_prefix"],
            ) .
            field(
                "provider",
                "Επιλεγμένος πάροχος / αναφορά σύνδεσης",
                $c["provider"],
            ) .
            "</div>" .
            field(
                "tax_note",
                "Σημείωση τιμολόγησης",
                $c["tax_note"],
                "textarea",
            ) .
            '<p class="muted">Η αποθήκευση ονόματος παρόχου δεν ενεργοποιεί online πληρωμές ή webhooks. Δεν εκδίδεται φορολογικό παραστατικό από αυτή τη φόρμα.</p>';
        $s .=
            box("Χρεώσεις", settingsSectionForm("billing", $body, $tab)) .
            box(
                "Εμπορικές ρυθμίσεις",
                linkTo("Πακέτα, τιμές και διαθέσιμα εργαλεία", "plans") .
                    " · " .
                    linkTo(
                        "Παραγγελίες και επιβεβαιώσεις είσπραξης",
                        "subscriptions",
                    ),
            );
    }
    if ($tab === "links") {
        $c = setting("policy_links", $scope, []);
        $body = '<div class="tl-formgrid">';
        foreach (
            [
                "terms" => "Όροι χρήσης",
                "privacy" => "Προσωπικά δεδομένα",
                "help" => "Βοήθεια",
                "status" => "Κατάσταση υπηρεσίας",
            ]
            as $k => $label
        ) {
            $body .= field($k, $label, $c[$k] ?? "", "text");
        }
        $body .= "</div>";
        $s .= box(
            "Ρυθμίσεις · Σύνδεσμοι",
            settingsSectionForm("links", $body, $tab),
        );
    }
    if ($tab === "payments") {
        $v = setting("payment_accounts", $scope, []);
        $body = "";
        for ($i = 0; $i < 5; $i++) {
            $b = $v["banks"][$i] ?? [];
            $body .=
                "<fieldset><legend>Τράπεζα " .
                ($i + 1) .
                '</legend><div class="tl-formgrid">' .
                field("bank_name[]", "Τράπεζα", $b["name"] ?? "") .
                field("bank_iban[]", "IBAN", $b["iban"] ?? "") .
                field(
                    "bank_beneficiary[]",
                    "Δικαιούχος",
                    $b["beneficiary"] ?? "",
                ) .
                "</div></fieldset>";
        }
        $body .=
            field("iris", "Στοιχείο πληρωμής IRIS", $v["iris"] ?? "") .
            field(
                "instructions",
                "Πρόσθετες οδηγίες",
                $v["instructions"] ?? "",
                "textarea",
            );
        $s .= box(
            "Μέχρι 5 τράπεζες και 1 IRIS",
            settingsSectionForm("office-payments", $body, $tab),
        );
        if (empty($v) && !empty($identity["banks"])) {
            $s .= box(
                "Υπάρχουσες οδηγίες rc1",
                "<p>" .
                    nl2br(e($identity["banks"])) .
                    "</p><p>Διατηρήθηκαν. Μεταφέρετέ τις στα παραπάνω δομημένα πεδία πριν από αποθήκευση.</p>",
            );
        }
    }
    if ($tab === "portal") {
        $body =
            field(
                "terms",
                "Ενημέρωση προς τον ασφαλισμένο",
                $identity["terms"] ?? "",
                "textarea",
            ) .
            field(
                "terms_version",
                "Έκδοση ενημέρωσης",
                $identity["terms_version"] ?? "",
            ) .
            "<p>Η επιβεβαίωση παραλαβής αποθηκεύεται χωριστά ανά έκδοση και πελάτη. Δεν αποτελεί υπογραφή ασφαλιστηρίου.</p>";
        $s .=
            box(
                "Πύλη και ενημερώσεις",
                settingsSectionForm("office-documents", $body, $tab),
            ) .
            box(
                "Προσβάσεις",
                linkTo("Προσκλήσεις και ανακλήσεις ασφαλισμένων", "portal") .
                    " · " .
                    linkTo("Φάκελοι και κοινοποιήσεις", "files"),
            );
    }
    if ($tab === "users") {
        $s .= box(
            "Χρήστες και ρόλοι",
            linkTo("Προσωπικοί λογαριασμοί και πρόσβαση φακέλων", "users") .
                " · " .
                linkTo("Ρόλοι με checkbox δικαιωμάτων", "roles"),
        );
    }
    if ($tab === "system") {
        $heartbeat = setting("mail_worker_heartbeat", "platform", []);
        $body =
            "<p>Έκδοση: " .
            e(VERSION) .
            " · Περιβάλλον: <strong>" .
            e(config()["environment"]) .
            "</strong></p><p>Τελευταίος worker email: " .
            e($heartbeat["at"] ?? "Δεν έχει καταγραφεί εκτέλεση") .
            " UTC</p><p>Οι προσκλήσεις επιχειρούν άμεση αποστολή όταν ο mail server είναι ρυθμισμένος. Για ουρές/υπενθυμίσεις παραμένει η περιοδική εργασία:</p><code>php bin/console.php worker</code><p>Το environment, η βάση και οι ιδιωτικές διαδρομές είναι διαφορετικές ανά staging/live εγκατάσταση.</p>";
        $s .= box("Σύστημα και εργασίες", $body);
        if ($platform) {
            $c = platformPolicy("backups");
            $s .=
                box(
                    "Πολιτική αντιγράφων",
                    settingsSectionForm(
                        "backups",
                        field(
                            "retention_days",
                            "Στόχος διατήρησης (ημέρες)",
                            $c["retention_days"],
                            "number",
                            true,
                        ) .
                            field(
                                "offsite_note",
                                "Ανεξάρτητος προορισμός / οδηγίες",
                                $c["offsite_note"],
                                "textarea",
                            ) .
                            '<p class="muted">Η πολιτική καταγράφεται. Η μεταφορά offsite και η διαγραφή παλαιών αντιγράφων χρειάζονται εργασία του hosting. Δεν εκτελείται διαγραφή με την αποθήκευση.</p>',
                        $tab,
                    ),
                ) .
                box(
                    "Εργαλεία",
                    linkTo("Αντίγραφα και επαναφορά", "backups") .
                        " · " .
                        linkTo("Εκδόσεις και migrations", "releases"),
                );
        } else {
            $s .= box(
                "Εξαγωγές και συνέχεια",
                "<p>" .
                    linkTo("Εξαγωγή προσβάσιμου πελατολογίου CSV", "export") .
                    "</p><p>Η πλήρης επαναφορά εγκατάστασης γίνεται από την πλατφόρμα/υπεύθυνο hosting. Η αποθήκευση προτιμήσεων δεν επαναφέρει δεδομένα.</p>",
            );
        }
    }
    return $s;
}
function mailSettingsPanel(string $scope): string
{
    $c = mailConfig($scope);
    $inherited = !empty($c["inherited"]);
    if ($inherited) {
        $c = array_replace(
            [
                "transport" => "disabled",
                "from" => "",
                "sender_name" => "",
                "reply_to" => "",
                "host" => "",
                "port" => 587,
                "encryption" => "starttls",
                "username" => "",
                "has_password" => false,
            ],
            setting("mail_config", $scope, []) ?: [],
        );
        $c["has_password"] = !empty($c["password_cipher"]);
        unset($c["password_cipher"]);
    }
    $platform = $scope === "platform";
    $canEdit = can("settings.edit") && ($platform || can("mail.configure"));
    $body = $platform
        ? ""
        : check("inherit", "Χρήση mail server της πλατφόρμας", $inherited);
    $body .=
        '<div class="tl-formgrid">' .
        select(
            "transport",
            "Αποστολή",
            [
                "disabled" => "Απενεργοποιημένη",
                "smtp" => "SMTP με πιστοποίηση",
                "mail" => "Τοπικός mail server / PHP mail",
            ],
            $c["transport"],
        ) .
        field("sender_name", "Όνομα αποστολέα", $c["sender_name"]) .
        field("from", "Email αποστολέα", $c["from"], "email") .
        field("reply_to", "Απαντήσεις προς", $c["reply_to"], "email") .
        field("host", "SMTP host", $c["host"]) .
        field("port", "SMTP port", $c["port"], "number") .
        select(
            "encryption",
            "Κρυπτογράφηση",
            [
                "starttls" => "STARTTLS (συνήθως 587)",
                "tls" => "SMTPS / TLS (συνήθως 465)",
            ],
            $c["encryption"],
        ) .
        field("username", "SMTP username", $c["username"]) .
        "</div>";
    $body .=
        '<label>SMTP password<input name="smtp_password" type="password" maxlength="1000" autocomplete="new-password"><small>' .
        (!empty($c["has_password"])
            ? "Έχει αποθηκευτεί. Το κενό πεδίο διατηρεί τον υπάρχοντα κωδικό."
            : "Δεν υπάρχει αποθηκευμένος κωδικός.") .
        "</small></label>" .
        check("clear_password", "Διαγραφή αποθηκευμένου κωδικού SMTP") .
        '<p class="muted">Ο κωδικός αποθηκεύεται κρυπτογραφημένος και δεν επιστρέφεται στη σελίδα. Το πιστοποιητικό TLS ελέγχεται.</p>';
    if ($platform) {
        $body .=
            field(
                "allowed_recipients",
                "Επιτρεπόμενα email δοκιμών staging · ένα ανά γραμμή",
                implode("\n", stagingRecipients()),
                "textarea",
            ) .
            "<p>Στο staging αποστολή γίνεται μόνο προς αυτή τη λίστα. Συμπεριλάβετε τον υπεύθυνο του δοκιμαστικού γραφείου για να λάβει πρόσκληση.</p>";
    } else {
        $body .=
            '<p class="muted">Οι προσκλήσεις ενεργοποίησης αποστέλλονται από τον mail server της πλατφόρμας. Η λίστα παραληπτών staging ορίζεται από τον διαχειριστή πλατφόρμας.</p>';
    }
    $saveFeedback = $_SESSION["mail_feedback"]["save"] ?? null;
    $testFeedback = $_SESSION["mail_feedback"]["test"] ?? null;
    unset($_SESSION["mail_feedback"]);
    $history = $canEdit ? mailTestHistory() : [];
    $last = $testFeedback ?? ($history ? mailTestResult($history[0]) : []);
    $testRecipient = $last["recipient"] ?? user()["email"];
    $s = box(
        "Mail server",
        $canEdit
            ? str_replace(
                    '<form method="post"',
                    '<form method="post" data-mail-feedback="save"',
                    form("mail-settings-save", $body),
                ) .
                mailFeedbackBox(
                    "mail-save-result",
                    $saveFeedback ?? [
                        "status" => "idle",
                        "message" =>
                            "Οι αλλαγές εφαρμόζονται με την Αποθήκευση. Η δοκιμή αποστολής έχει χωριστό αποτέλεσμα παρακάτω.",
                    ],
                )
            : "<fieldset disabled>" . $body . "</fieldset>",
    );
    $actual = mailConfig($scope);
    $s .= box(
        "Έλεγχος αποστολής",
        "<p>Ενεργός τρόπος: <strong data-mail-transport>" .
            e($actual["transport"]) .
            "</strong>" .
            (!empty($actual["inherited"])
                ? " · κληρονομείται από την πλατφόρμα"
                : "") .
            "</p>" .
            ($canEdit
                ? str_replace(
                    '<form method="post"',
                    '<form method="post" data-mail-feedback="test"',
                    form(
                        "mail-test",
                        '<input type="hidden" name="submission_id" value="' .
                            e(newMailTestSubmission()) .
                            '">' .
                            field(
                                "test_recipient",
                                "Παραλήπτης δοκιμής",
                                $testRecipient,
                                "email",
                                true,
                            ),
                        "",
                        "Αποστολή δοκιμαστικού email",
                    ),
                )
                : "") .
            ($canEdit
                ? mailFeedbackBox("mail-test-result", $last) .
                    '<p><a href="' .
                    e(url("settings", ["tab" => "email"])) .
                    '#mail-test-result">Έλεγχος τελευταίου καταγεγραμμένου αποτελέσματος</a></p>'
                : "") .
            "<p>Επιτυχία σημαίνει αποδοχή από τον mail server, όχι βεβαιωμένη παράδοση στο inbox.</p>",
    );
    if ($history) {
        $s .= box(
            "Τελευταίες δικές σας δοκιμές",
            table(
                ["Καταχώριση", "Παραλήπτης", "Αποτέλεσμα", "Πληροφορίες"],
                array_map(
                    fn($r) => [
                        e(uiDateTime($r["created_at"])),
                        e($r["recipient"]),
                        e(mailFeedbackTitle($r["status"])),
                        e(mailTestResult($r)["message"]),
                    ],
                    $history,
                ),
            ),
        );
    }
    return $s;
}
