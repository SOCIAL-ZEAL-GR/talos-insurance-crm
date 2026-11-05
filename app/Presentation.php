<?php
declare(strict_types=1);
namespace Talos;

// Presentation adapter for the approved TALOS Site (proposal 0.6).
// All data and authorization remain in the PHP domain services.
function uiIcon(string $name): string
{
    return '<i data-lucide="' . e($name) . '" aria-hidden="true"></i>';
}
function uiIconFor(string $page): string
{
    return [
        "overview" => "layout-dashboard",
        "analytics" => "chart-no-axes-combined",
        "offices" => "building-2",
        "workspaces" => "monitor-check",
        "users" => "users-round",
        "roles" => "key-round",
        "subscriptions" => "receipt",
        "plans" => "blocks",
        "usage" => "wallet",
        "integrations" => "plug",
        "jobs" => "workflow",
        "audit" => "shield-check",
        "backups" => "database-backup",
        "settings" => "settings-2",
        "customers" => "users",
        "policies" => "shield-check",
        "renewals" => "calendar-clock",
        "payments" => "wallet",
        "coverage" => "shield-plus",
        "products" => "layers-2",
        "needs" => "clipboard-check",
        "imports" => "refresh-cw",
        "files" => "folder-check",
        "portal" => "key-round",
        "mail" => "mail",
        "purchases" => "wallet",
        "requests" => "messages-square",
        "tasks" => "clipboard-check",
        "profile" => "contact-round",
        "acceptances" => "file-signature",
        "methods" => "landmark",
    ][$page] ?? "shield";
}
function uiTitle(string $page): string
{
    if (isPortal()) {
        return [
            "overview" => "Η εικόνα μου",
            "policies" => "Τα συμβόλαιά μου",
            "files" => "Ο φάκελός μου",
            "payments" => "Πληρωμές & αιτήματα",
            "methods" => "Τρόποι πληρωμής",
            "profile" => "Στοιχεία & προτιμήσεις",
            "requests" => "Αιτήματα & επικοινωνία",
            "tasks" => "Οι ενέργειές μου",
            "acceptances" => "Ενημερώσεις & αποδοχές",
            "policy" => "Το συμβόλαιό μου",
        ][$page] ?? pageTitle($page);
    }
    $titles = isPlatform()
        ? [
            "settings" => "Ρυθμίσεις πλατφόρμας",
            "users" => "Χρήστες & ρόλοι",
            "roles" => "Χρήστες & ρόλοι",
            "jobs" => "Αυτοματισμοί",
            "audit" => "Ασφάλεια & ιστορικό",
            "backups" => "Αντίγραφα & επαναφορά",
        ]
        : [
            "settings" => "Ρυθμίσεις γραφείου",
            "renewals" => "Ανανεώσεις & πληρωμές",
            "audit" => "Καταγραφές & έλεγχοι",
            "portal" => "Προσβάσεις & φάκελοι",
            "users" => "Προσβάσεις & φάκελοι",
            "roles" => "Προσβάσεις & φάκελοι",
            "integrations" => "Συνδέσεις γραφείου",
        ];
    return $titles[$page] ??
        (["customer" => "Καρτέλα πελάτη", "policy" => "Καρτέλα συμβολαίου"][
            $page
        ] ??
            pageTitle($page));
}
function uiDescription(string $page): string
{
    if (isPortal()) return [
        'overview'=>'Ο προσωπικός σας ασφαλιστικός φάκελος, με μια ματιά.',
        'policies'=>'Περίοδοι ασφάλισης, καλύψεις και κοινοποιημένα έγγραφα.',
        'files'=>'Τα έγγραφα που έχει διαθέσει το γραφείο στον δικό σας φάκελο.',
        'payments'=>'Καταχωρισμένα αιτήματα, δήλωση πληρωμής και επιβεβαίωση από το γραφείο.',
        'requests'=>'Στείλτε ένα αίτημα και διαβάστε την απάντηση του γραφείου.',
        'profile'=>'Τα στοιχεία σας και ο τρόπος επικοινωνίας που προτιμάτε.',
        'acceptances'=>'Διαβάστε την ενημέρωση του γραφείου και επιβεβαιώστε την παραλαβή της.',
    ][$page]??'Ο προσωπικός σας χώρος στο ασφαλιστικό γραφείο.';
    $common = [
        "customers" =>
            "Πελάτες, επικοινωνία, συμβόλαια και στοιχεία που χρειάζονται συμπλήρωση.",
        "policies" => "Συμβόλαια, λήξεις, καλύψεις και έλεγχος ανανέωσης.",
        "customer" =>
            "Στοιχεία, προτιμήσεις επικοινωνίας, συμβόλαια και ιστορικό συμβούλου.",
        "policy" =>
            "Η ταυτότητα, η οικονομική εικόνα και η τεκμηρίωση του συμβολαίου.",
        "coverage" =>
            "Χαρτοφυλάκιο, οικονομική εικόνα και τεκμηρίωση κάθε ασφαλιστικής κάλυψης.",
        "imports" =>
            "Εισαγωγές δεδομένων, αποτελέσματα ελέγχων και ιστορικό συγχρονισμών.",
        "files" =>
            "Αρχεία πελατών, έλεγχος φακέλου και κοινοποίηση στην προσωπική πύλη.",
        "needs" =>
            "Ανάγκες πελατών, διαθέσιμες καλύψεις και επόμενες ενέργειες.",
        "products" =>
            "Προϊόντα, καλύψεις και συγκρίσεις για τη συμβουλευτική σας.",
        "renewals" =>
            "Προσεχείς λήξεις, υπενθυμίσεις και πληρωμές προς επιβεβαίωση.",
        "payments" => "Αιτήματα, αποδεικτικά και επιβεβαιωμένες εισπράξεις.",
        "profile" =>
            "Προσωπικά στοιχεία και προτιμήσεις επικοινωνίας με το γραφείο.",
        "acceptances" =>
            "Ενημερώσεις, έγγραφα και αποδοχές του προσωπικού σας φακέλου.",
        "methods" =>
            "Τραπεζικοί λογαριασμοί και οδηγίες πληρωμής του γραφείου σας.",
    ];
    if (isset($common[$page])) {
        return $common[$page];
    }
    $titles = isPlatform()
        ? [
            "overview" =>
                "Η συνολική εικόνα της πλατφόρμας, των γραφείων και των υπηρεσιών.",
            "analytics" =>
                "Γραφεία, συνδρομές, εισπράξεις και κατανάλωση υπηρεσιών.",
            "offices" =>
                "Συνδρομή, εργαλεία, κατάσταση και λειτουργική υποστήριξη κάθε γραφείου.",
            "users" =>
                "Δημιουργήστε ρόλους με δικαιώματα και αναθέστε τους στους δικούς σας χρήστες.",
            "roles" =>
                "Δημιουργήστε ρόλους με δικαιώματα και αναθέστε τους στους δικούς σας χρήστες.",
            "subscriptions" =>
                "Πακέτα γραφείων, αγορές, λήξεις και επιβεβαίωση εισπράξεων.",
            "plans" =>
                "Συνδρομητικά πακέτα, διαθέσιμα εργαλεία και πρόσθετες υπηρεσίες.",
            "usage" =>
                "Υπόλοιπα SMS και AI, πιστώσεις και πραγματική κατανάλωση.",
            "integrations" =>
                "Πάροχοι, διαθέσιμες διασυνδέσεις και ενεργοποίηση ανά γραφείο.",
            "jobs" =>
                "Ουρά αποστολών, αποτελέσματα εκτέλεσης και εργασίες που χρειάζονται έλεγχο.",
            "audit" => "Ενέργειες των χρηστών TALOS και ιστορικό διαχείρισης.",
            "backups" =>
                "Αντίγραφα, επαλήθευση και ελεγχόμενη επαναφορά περιβάλλοντος.",
            "settings" =>
                "Ταυτότητα, ασφάλεια, εγγραφές, email, χρεώσεις και λειτουργία.",
        ]
        : [
            "overview" =>
                "Η εικόνα του γραφείου σας, οι επόμενες λήξεις και οι εκκρεμείς ενέργειες.",
            "analytics" =>
                "Ασφάλιστρα, επιβεβαιωμένες εισπράξεις και εκτίμηση επόμενου μήνα.",
            "portal" =>
                "Χρήστες, ρόλοι, προσκλήσεις ασφαλισμένων και πρόσβαση στους φακέλους.",
            "users" =>
                "Προσωπικοί λογαριασμοί υπαλλήλων, ρόλοι και πεδίο πρόσβασης.",
            "roles" =>
                "Δικαιώματα χρηστών και ελεγχόμενη πρόσβαση στους φακέλους πελατών.",
            "audit" =>
                "Καταγραφές ενεργειών, έλεγχος αρχείων και λειτουργικό ιστορικό.",
            "mail" =>
                "Προετοιμασία επικοινωνίας, αποστολές και αποτελέσματα email.",
            "integrations" =>
                "Διαθέσιμες διασυνδέσεις και ρυθμίσεις του δικού σας γραφείου.",
            "purchases" =>
                "Το πακέτο σας, η διάρκεια πρόσβασης και οι αγορές υπηρεσιών.",
            "settings" =>
                "Στοιχεία γραφείου, πληρωμές, email, πύλη και λειτουργία.",
        ];
    return $titles[$page] ?? "";
}
// Each sidebar item can contain several real, independently authorized routes.
function uiNavigation(): array
{
    if (isPlatform()) {
        return [
            [
                "overview",
                "Επισκόπηση",
                "layout-dashboard",
                ["overview", "announcements"],
            ],
            [
                "analytics",
                "Στατιστικά",
                "chart-no-axes-combined",
                ["analytics"],
            ],
            ["offices", "Ασφαλιστικά γραφεία", "building-2", ["offices"]],
            ["workspaces", "Δοκιμή περιβαλλόντων", "monitor-check", ["workspaces"]],
            ["users", "Χρήστες & ρόλοι", "users-round", ["users", "roles"]],
            [
                "subscriptions",
                "Συνδρομές & εισπράξεις",
                "receipt",
                ["subscriptions"],
            ],
            ["plans", "Πακέτα & εργαλεία", "blocks", ["plans"]],
            ["usage", "Υπόλοιπα & κατανάλωση", "wallet", ["usage"]],
            ["integrations", "Συνδέσεις & API", "plug", ["integrations"]],
            ["jobs", "Αυτοματισμοί", "workflow", ["jobs"]],
            ["audit", "Ασφάλεια & ιστορικό", "shield-check", ["audit"]],
            [
                "backups",
                "Αντίγραφα & επαναφορά",
                "database-backup",
                ["backups", "releases"],
            ],
            ["settings", "Ρυθμίσεις πλατφόρμας", "settings-2", ["settings"]],
        ];
    }
    if (isPortal()) {
        return array_map(fn($p) => [$p, uiTitle($p), uiIconFor($p), [$p]], [
            "overview",
            "policies",
            "files",
            "payments",
            "methods",
            "profile",
            "requests",
            "tasks",
            "acceptances",
        ]);
    }
    return [
        ["overview", "Επισκόπηση", "layout-dashboard", ["overview"]],
        ["customers", "Πελατολόγιο", "users", ["customers"]],
        ["policies", "Συμβόλαια", "shield-check", ["policies"]],
        [
            "renewals",
            "Ανανεώσεις & πληρωμές",
            "calendar-clock",
            ["renewals", "payments"],
        ],
        ["coverage", "Καλύψεις & ποσά", "shield-plus", ["coverage"]],
        ["products", "Προϊόντα & χαρτοφυλάκιο", "layers-2", ["products"]],
        ["needs", "Έλεγχος αναγκών", "clipboard-check", ["needs"]],
        ["tasks", "Εργασίες", "clipboard-check", ["tasks"]],
        ["requests", "Αιτήματα & επικοινωνία", "messages-square", ["requests"]],
        ["analytics", "Στατιστικά", "chart-no-axes-combined", ["analytics"]],
        ["imports", "Εισαγωγές & συγχρονισμοί", "refresh-cw", ["imports"]],
        ["audit", "Καταγραφές & έλεγχοι", "folder-check", ["audit", "files"]],
        [
            "portal",
            "Προσβάσεις & φάκελοι",
            "key-round",
            ["portal", "users", "roles"],
        ],
        ["mail", "Επικοινωνία & email", "mail", ["mail"]],
        ["integrations", "Συνδέσεις γραφείου", "plug", ["integrations"]],
        ["purchases", "Συνδρομή & αγορές", "wallet", ["purchases"]],
        ["settings", "Ρυθμίσεις γραφείου", "settings-2", ["settings"]],
    ];
}
function uiTabs(array $items, string $selected): string
{
    $s = '<div class="tl-tabs" aria-label="Καρτέλες ενότητας">';
    foreach ($items as [$label, $page, $args, $allowed]) {
        if (!$allowed) {
            continue;
        }
        $current = $page . (isset($args["tab"]) ? ":" . $args["tab"] : "");
        $s .=
            '<a class="tl-tab"' .
            ($current === $selected
                ? ' aria-current="page" aria-pressed="true"'
                : ' aria-pressed="false"') .
            ' href="' .
            e(url($page, $args)) .
            '">' .
            e($label) .
            "</a>";
    }
    return $s . "</div>";
}
function uiSectionTabs(string $page): string
{
    if (isPortal()) {
        return "";
    }
    foreach (uiNavigation() as [$_, $label, $icon, $routes]) {
        if (count($routes) < 2 || !in_array($page, $routes, true)) {
            continue;
        }
        $names = [
            "users" => "Χρήστες",
            "roles" => "Ρόλοι & δικαιώματα",
            "portal" => "Ασφαλισμένοι & προσκλήσεις",
            "files" => "Έλεγχος φακέλων",
            "audit" => "Ιστορικό ενεργειών",
            "renewals" => "Υπενθυμίσεις",
            "overview" => "Επισκόπηση",
            "announcements" => "Ανακοινώσεις",
            "backups" => "Αντίγραφα ασφαλείας",
            "releases" => "Εκδόσεις",
        ];
        return uiTabs(
            array_map(
                fn($p) => [
                    $names[$p] ?? pageTitle($p),
                    $p,
                    [],
                    can($p . ".view"),
                ],
                $routes,
            ),
            $page,
        );
    }
    return "";
}
function renderWorkspace(string $page, string $key, string $body): void
{
    $u = user();
    $platform = isPlatform();
    $portal = isPortal();
    $identity = setting("identity", $u["office_id"] ?? "platform", []);
    $office = $u["office_id"]
        ? one("SELECT name FROM offices WHERE id=?", [$u["office_id"]])
        : null;
    $workspaceName = $platform
        ? "Κεντρική πλατφόρμα"
        : $identity["name"] ?? ($office["name"] ?? "Ασφαλιστικό γραφείο");
    $workspaceHint = $platform
        ? "Έλεγχος όλων των γραφείων"
        : ($portal
            ? "Προσωπική πρόσβαση"
            : "Χώρος γραφείου");
    $accountRole = $u["role_name"] ?? "Ασφαλισμένος";
    $initials = implode(
        "",
        array_map(
            fn($word) => mb_substr($word, 0, 1),
            array_slice(preg_split("/\s+/u", trim($u["name"])), 0, 2),
        ),
    );
    $navigation =
        '<div class="tl-navcaption">' .
        ($platform
            ? "ΠΛΑΤΦΟΡΜΑ"
            : ($portal
                ? "ΠΡΟΣΩΠΙΚΗ ΠΡΟΣΒΑΣΗ"
                : "ΚΑΘΗΜΕΡΙΝΗ ΔΙΑΧΕΙΡΙΣΗ")) .
        "</div>";
    foreach (uiNavigation() as [$first, $label, $icon, $routes]) {
        $visible = array_values(
            array_filter($routes, fn($p) => ($portal || can($p . ".view")) && (!in_array($p,["tasks","requests"],true) || (!$platform && wfConfig(officeId())["enabled"] && enabled($p)))),
        );
        if (!$visible) {
            continue;
        }
        if (
            !$platform &&
            !$portal &&
            in_array($first, ["coverage", "imports"], true)
        ) {
            $navigation .=
                '<div class="tl-navcaption au-navgroup">' .
                ($first === "coverage"
                    ? "ΧΑΡΤΟΦΥΛΑΚΙΟ & ΑΝΑΛΥΣΗ"
                    : "ΟΡΓΑΝΩΣΗ & ΕΛΕΓΧΟΣ") .
                "</div>";
        }
        $navigation .=
            '<a class="tl-navitem"' .
            (in_array($key, $routes, true) ? ' aria-current="page"' : "") .
            ' href="' .
            e(url($visible[0])) .
            '" aria-label="' . e($label) . '" title="' . e($label) . '">' .
            uiIcon($icon) .
            "<span>" .
            e($label) .
            "</span></a>";
    }
    $notice = "";
    if (isset($_SESSION["flash"])) {
        $notice =
            '<div class="notice" role="status">' .
            e($_SESSION["flash"]) .
            "</div>";
        unset($_SESSION["flash"]);
    }
    $title = uiTitle($page);
    $env = config()["environment"];
    $base = e(basePath());
    echo '<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' .
        e($title) .
        ' · TALOS</title><link rel="stylesheet" href="' .
        $base .
        "/assets/talos-design.css?v=" .
        e(VERSION) .
        '"><link rel="stylesheet" href="' .
        $base .
        "/assets/app.css?v=" .
        e(VERSION) .
        '"><link rel="stylesheet" href="' . $base . '/assets/workspace.css?v=' . e(VERSION) . '"><script defer src="' .
        $base .
        "/assets/talos-icons.js?v=" .
        e(VERSION) .
        '"></script><script defer src="' .
        $base .
        "/assets/assistant-guide.js?v=" . e(VERSION) . '"></script><script defer src="' . $base . "/assets/assistant.js?v=" . e(VERSION) . '"></script><script defer src="' . $base . "/assets/app.js?v=" .
        e(VERSION) .
        '"></script><script defer src="' .
        $base .
        "/assets/date-picker.js?v=" . e(VERSION) . '"></script><script defer src="' . $base . "/assets/live-search.js?v=" . e(VERSION) . '"></script><script defer src="' . $base . "/assets/import-progress.js?v=" .
        e(VERSION) .
        '"></script><script defer src="' .
        $base .
        "/assets/mail-feedback.js?v=" .
        e(VERSION) .
        '"></script></head><body data-user="' .
        e($u["id"]) .
        '"><div id="talos-panel-preview"><div class="tl-demo"><span>● TALOS · Cloud office assistant</span><span>' .
        e(strtoupper($env)) .
        " · " .
        e(VERSION) .
        '</span></div><div class="tl-shell"><aside class="tl-sidebar" id="tl-sidebar" aria-label="Κύρια πλοήγηση"><button class="sidebar-mobile-close tl-button" type="button" id="sidebar-close" aria-label="Κλείσιμο μενού">×</button><a class="tl-brand" href="' .
        e(url()) .
        '"><span class="tl-brandmark">T</span><div>TALOS<small>Cloud office assistant</small></div></a><div class="tl-office"><span class="tl-officeicon">' .
        uiIcon(
            $platform ? "building-2" : ($portal ? "folder-lock" : "building-2"),
        ) .
        "</span><div>" .
        e($workspaceName) .
        "<small>" .
        e($workspaceHint) .
        '</small></div></div><nav id="tl-navigation">' .
        $navigation .
        '</nav><div class="tl-sidebarbottom"><span class="tl-avatar">' .
        e($initials) .
        "</span><div>" .
        e($u["name"]) .
        "<small>" .
        e($accountRole) .
        '</small></div></div></aside><button type="button" id="sidebar-backdrop" class="sidebar-backdrop" aria-label="Κλείσιμο μενού" hidden></button><div class="tl-workspace"><header class="tl-topbar"><button class="tl-mobilemenu tl-button" type="button" id="menu-toggle" aria-label="Σύμπτυξη πλαϊνής μπάρας" title="Σύμπτυξη πλαϊνής μπάρας" aria-expanded="true" aria-controls="tl-sidebar">' .
        uiIcon("menu") .
        '</button><div class="tl-location">Χώρος εργασίας <span>/</span> <strong>' .
        e(uiTitle($key)) .
        '</strong></div><div class="rv-topactions"><div class="p6-account"><div>' .
        e($u["name"]) .
        "<small>" .
        e($accountRole) .
        '</small></div></div><button class="tl-button" id="theme-toggle" type="button" aria-label="Εναλλαγή φωτεινού και σκοτεινού θέματος">' .
        uiIcon("moon") .
        '<span>Dark</span></button><span class="tl-button workspace-label">' .
        uiIcon(
            $platform
                ? "building-2"
                : ($portal
                    ? "contact-round"
                    : "building-2"),
        ) .
        e($platform ? "Πλατφόρμα" : ($portal ? "Ασφαλισμένος" : "Γραφείο")) .
        "</span>" .
        form("logout", "", "", "Έξοδος") .
        '</div></header><main id="tl-main"><div class="tl-pageheading"><div><div class="tl-eyebrow">' .
        e(
            $platform
                ? "ΚΕΝΤΡΙΚΗ ΔΙΑΧΕΙΡΙΣΗ"
                : ($portal
                    ? "ΠΡΟΣΩΠΙΚΟΣ ΦΑΚΕΛΟΣ"
                    : "ΑΣΦΑΛΙΣΤΙΚΟ ΓΡΑΦΕΙΟ"),
        ) .
        "</div><h1>" .
        e($title) .
        "</h1><p>" .
        e(uiDescription($page)) .
        "</p></div></div>" .
        workspaceTestBanner() . $notice .
        uiSectionTabs($key) .
        $body .
        "</main>" . uiAssistant() . "<footer>TALOS · " .
        e(VERSION) .
        " · " .
        e($env) .
        "</footer></div></div></div></body></html>";
}
function paymentMethodsView(): string
{
    if (!isPortal()) {
        throw new \DomainException("Μη διαθέσιμη σελίδα.");
    }
    $identity = setting("identity", officeId(), []);
    $accounts = setting("payment_accounts", officeId(), []);
    $s = "";
    if (!empty($accounts['instructions'])) $s .= box('Οδηγίες γραφείου', '<p>'.nl2br(e($accounts['instructions'])).'</p>');
    foreach ($accounts["banks"] ?? [] as $b) {
        $s .= box(
            $b["name"],
            '<dl class="tl-details"><div><dt>IBAN</dt><dd>' .
                e($b["iban"]) .
                "</dd></div><div><dt>Δικαιούχος</dt><dd>" .
                e($b["beneficiary"]) .
                "</dd></div></dl>",
        );
    }
    if (!empty($accounts["iris"])) {
        $s .= box("IRIS", "<p>" . e($accounts["iris"]) . "</p>");
    }
    if (!empty($identity["banks"])) {
        $s .= box(
            "Οδηγίες πληρωμής",
            '<div class="payment-instructions">' .
                nl2br(e($identity["banks"])) .
                "</div>",
        );
    }
    return $s ?:
        box(
            "Τρόποι πληρωμής",
            "<p>Το γραφείο δεν έχει δημοσιεύσει ακόμη οδηγίες πληρωμής. Επικοινωνήστε μαζί του μέσα από τα αιτήματα.</p>",
        );
}
function uiDetails(array $values): string
{
    $s = '<div class="tl-details">';
    foreach ($values as $label => $value) {
        $s .=
            '<div class="tl-detailitem"><span>' .
            e($label) .
            "</span><strong>" .
            e(
                $value === "" || $value === null
                    ? "Δεν έχει συμπληρωθεί"
                    : uiTemporalValue($value, str_contains((string)$label, 'UTC') ? 'UTC' : null),
            ) .
            "</strong></div>";
    }
    return $s . "</div>";
}
function uiCustomerHero(array $c): string
{
    $initials = implode(
        "",
        array_map(
            fn($word) => mb_substr($word, 0, 1),
            array_slice(preg_split("/\s+/u", trim($c["name"])), 0, 2),
        ),
    );
    return '<section class="tl-hero"><div class="tl-person"><span class="tl-avatar">' .
        e($initials) .
        "</span><div><h2>" .
        e($c["name"]) .
        "</h2><small>" .
        e($c["city"]) .
        "</small></div></div>" .
        '<div class="hero-contact"><span>Κωδικός πελάτη: '.e(uiCustomerCode($c['external_id'])!==''?uiCustomerCode($c['external_id']):'—').'</span><span>' . e($c['email'] ?: 'Δεν έχει καταγραφεί email') . '</span><span>' . e($c['mobile'] ?: $c['phone'] ?: 'Δεν έχει καταγραφεί τηλέφωνο') . '</span></div></section>';

}
function uiClientPanels(array $sections): string
{
    return uiRecordSections($sections);
}

function uiOfficeChecks(): string
{
    $s = "";
    if (can("policies.view")) {
        [$cl, $args] = customerClause();
        $rs = rows(
            "SELECT id,title,number,expires_on FROM policies WHERE office_id=? AND management IN (?,?)" .
                $cl .
                " ORDER BY expires_on LIMIT 8",
            [officeId(), "review", "renewal", ...$args],
        );
        $body = "";
        foreach ($rs as $p) {
            $body .=
                '<div class="tl-row"><span class="tl-branchicon">' .
                uiIcon("clipboard-check") .
                "</span><div>" .
                linkTo($p["title"], "policy", ["id" => $p["id"]]) .
                "<small>" .
                e($p["number"]) .
                '</small></div><div class="tl-rowend">' .
                badge("review") .
                "<small>" .
                e(uiDate($p["expires_on"])) .
                "</small></div></div>";
        }
        $s .= box(
            "Χρειάζονται επανέλεγχο",
            $body ?:
            '<div class="tl-empty">Δεν υπάρχουν συμβόλαια προς επανέλεγχο.</div>',
        );
    }
    if (can("customers.view")) {
        [$cl, $args] = customerClause("c.id");
        $rs = rows(
            "SELECT c.id,c.name,c.email,c.phone,c.mobile,c.communication_consent FROM customers c WHERE c.office_id=?" .
                $cl .
                " AND (c.email IS NULL OR c.email='' OR ((c.phone IS NULL OR c.phone='') AND (c.mobile IS NULL OR c.mobile='')) OR c.communication_consent=0) ORDER BY c.name LIMIT 8",
            [officeId(), ...$args],
        );
        $body = "";
        foreach ($rs as $c) {
            $missing = array_filter([
                !$c["email"] ? "Email" : "",
                !$c["phone"] && !$c["mobile"] ? "Τηλέφωνο" : "",
                !$c["communication_consent"]
                    ? "Προτίμηση / αποδοχή επικοινωνίας"
                    : "",
            ]);
            $body .=
                '<div class="tl-row"><span class="tl-branchicon">' .
                uiIcon("users") .
                "</span><div>" .
                linkTo($c["name"], "customer", ["id" => $c["id"]]) .
                "<small>" .
                e(implode(" · ", $missing)) .
                "</small></div></div>";
        }
        $s .= box(
            "Εκκρεμείς ενέργειες",
            $body ?:
            '<div class="tl-empty">Δεν υπάρχουν ελλείψεις στοιχείων προς έλεγχο.</div>',
        );
    }
    return $s;
}
