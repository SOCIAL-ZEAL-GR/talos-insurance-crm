<?php
declare(strict_types=1);
namespace Talos;
function linkTo(string $title, string $page, array $args = []): string
{
    return '<a href="' . e(url($page, $args)) . '">' . e($title) . "</a>";
}
function field(
    string $name,
    string $label,
    mixed $value = "",
    string $type = "text",
    bool $required = false,
): string {
    if ($type === 'date') return uiDateField($name, $label, $value, $required);
    $attrs =
        ' name="' .
        e($name) .
        '" id="' .
        e($name) .
        '"' .
        ($required ? " required" : "");
    if ($type === "text" && in_array($name, ["gross", "net", "sum", "amount", "received", "monthly", "annual"], true)) {
        $attrs .= ' inputmode="decimal" placeholder="1.234,56"';
    }
    $input =
        $type === "textarea"
            ? "<textarea" . $attrs . ">" . e($value) . "</textarea>"
            : "<input" .
                $attrs .
                ' type="' .
                e($type) .
                '" value="' .
                e($value) .
                '"' .
                ($type === "password"
                    ? ' minlength="' .
                        (int) platformPolicy("security")["password_min"] .
                        '" maxlength="200" autocomplete="new-password"'
                    : "") .
                ">";
    return '<label class="tl-field">' . e($label) . $input . "</label>";
}
function select(
    string $name,
    string $label,
    array $options,
    mixed $value = "",
): string {
    $s =
        '<label class="tl-field">' .
        e($label) .
        '<select name="' .
        e($name) .
        '">';
    foreach ($options as $k => $v) {
        $s .=
            '<option value="' .
            e($k) .
            '"' .
            ((string) $k === (string) $value ? " selected" : "") .
            ">" .
            e($v) .
            "</option>";
    }
    return $s . "</select></label>";
}
function check(
    string $name,
    string $label,
    bool $checked = false,
    string $value = "1",
): string {
    return '<label class="tick"><input type="checkbox" name="' .
        e($name) .
        '" value="' .
        e($value) .
        '"' .
        ($checked ? " checked" : "") .
        ">" .
        e($label) .
        "</label>";
}
function form(
    string $action,
    string $body,
    string $id = "",
    string $button = "Αποθήκευση",
    bool $upload = false,
): string {
    return '<form method="post"' .
        ($upload ? ' enctype="multipart/form-data"' : "") .
        ">" .
        csrf() .
        '<input type="hidden" name="action" value="' .
        e($action) .
        '"><input type="hidden" name="id" value="' .
        e($id) .
        '">' .
        $body .
        '<button class="tl-button tl-primary">' .
        e($button) .
        "</button></form>";
}
function box(string $title, string $body): string
{
    return '<section class="tl-box"><div class="tl-boxhead"><h2>' .
        e($title) .
        '</h2></div><div class="tl-boxbody">' .
        $body .
        "</div></section>";
}
function table(array $headers, array $data): string
{
    $s = '<div class="tl-box"><div class="tl-tablewrap"><table><thead><tr>';
    foreach ($headers as $h) {
        $s .= "<th>" . e($h) . "</th>";
    }
    $s .= "</tr></thead><tbody>";
    foreach ($data as $row) {
        $s .= "<tr>";
        foreach ($row as $index => $cell) {
            $s .= "<td>" . uiTemporalValue($cell, str_contains((string)($headers[$index] ?? ''), 'UTC') ? 'UTC' : null) . "</td>";
        }
        $s .= "</tr>";
    }
    if (!$data) {
        $s .=
            '<tr><td colspan="' .
            count($headers) .
            '"><div class="tl-empty">Δεν υπάρχουν εγγραφές.</div></td></tr>';
    }
    return $s . "</tbody></table></div></div>";
}
function metric(string $label, mixed $value, string $page = ""): string
{
    $s =
        '<div class="tl-metriclabel">' .
        e($label) .
        ($page ? uiIcon(uiIconFor($page)) : "") .
        '</div><div class="tl-value">' .
        e($value) .
        "</div>";
    return $page
        ? '<a class="tl-metric" href="' . e(url($page)) . '">' . $s . "</a>"
        : '<div class="tl-metric">' . $s . "</div>";
}
function badge(string $v): string
{
    return '<span class="tl-badge">' .
        e(
            [
                "pending" => "Σε εκκρεμότητα",
                "open" => "Ανοιχτό",
                "answered" => "Απαντήθηκε",
                "in_progress" => "Σε εξέλιξη",
                "closed" => "Ολοκληρώθηκε",
                "reported" => "Προς έλεγχο",
                "paid" => "Επιβεβαιωμένο",
                "partial" => "Μερική είσπραξη",
                "rejected" => "Απορρίφθηκε",
                "active" => "Ενεργό",
                "review" => "Προς έλεγχο",
                "renewal" => "Ανανέωση",
                "cancelled" => "Ακυρώθηκε",
                "ready" => "Έτοιμο για εισαγωγή",
                "applied" => "Εφαρμόστηκε",
                "identical" => "Ίδιο περιεχόμενο",
                "blocked" => "Αποκλεισμένο",
                "queued" => "Στην ουρά · δεν απεστάλη",
                "sending" => "Αποστολή σε εξέλιξη",
                "failed" => "Αποτυχία πριν από αποδοχή",
                "blocked" => "Αποκλεισμένο",
                "submitted" => "Παραδόθηκε στον mail server",
                "unknown" => "Αβέβαιο αποτέλεσμα",
            ][$v] ?? $v,
        ) .
        "</span>";
}
function customerOptions(): array
{
    [$clause, $args] = customerClause("id");
    return array_column(
        rows(
            "SELECT id,name FROM customers WHERE office_id=?" .
                $clause .
                " ORDER BY name",
            [officeId(), ...$args],
        ),
        "name",
        "id",
    );
}
function nav(): array
{
    if (isPlatform()) {
        return [
            "overview",
            "analytics",
            "offices",
            "workspaces",
            "users",
            "roles",
            "subscriptions",
            "plans",
            "usage",
            "integrations",
            "jobs",
            "audit",
            "backups",
            "announcements",
            "releases",
            "settings",
        ];
    }
    if (isPortal()) {
        return [
            "overview",
            "policies",
            "files",
            "payments",
            "requests",
            "tasks",
            "profile",
            "acceptances",
            "methods",
        ];
    }
    return [
        "overview",
        "customers",
        "policies",
        "renewals",
        "payments",
        "coverage",
        "products",
        "needs",
        "tasks",
        "analytics",
        "imports",
        "files",
        "portal",
        "users",
        "roles",
        "requests",
        "mail",
        "integrations",
        "purchases",
        "audit",
        "settings",
    ];
}
function renderPage(string $page): void
{
    $u = user();
    $key =
        [
            "customer" => "customers",
            "policy" => "policies",
            "export" => "customers",
        ][$page] ?? $page;
    if (!in_array($key, nav(), true)) {
        throw new \DomainException("Μη διαθέσιμη σελίδα.");
    }
    if (!isPortal()) {
        need($key . ".view");
        if (
            !isPlatform() &&
            in_array($key, array_keys(officeCatalog()), true) &&
            !in_array($key, ["purchases", "settings"], true)
        ) {
            guardFeature($key);
        }
    }
    if ($page === "export") {
        exportCustomersCsv();
    }
    if (in_array($page,["tasks","requests"],true) && !wfReady()) {
        renderWorkspace($page,$key,box("Ενημέρωση βάσης","<p>Εκτελέστε την εγκατάσταση preview 23: bin/workflow-install.php.</p>"));
        return;
    }
    $body = pageBody($page);
    renderWorkspace($page, $key, $body);
}

function authView(string $page): void
{
    $notice = "";
    if (isset($_SESSION["flash"])) {
        $notice = '<p class="notice">' . e($_SESSION["flash"]) . "</p>";
        unset($_SESSION["flash"]);
    }
    $body =
        $page === "activate"
            ? "<p>Ορίστε προσωπικό κωδικό. Ο υπάρχων φάκελός σας παραμένει ο ίδιος.</p>" .
                form(
                    "activate",
                    '<input type="hidden" name="token" value="' .
                        e($_GET["token"] ?? "") .
                        '">' .
                        field(
                            "password",
                            "Κωδικός " .
                                (int) platformPolicy("security")[
                                    "password_min"
                                ] .
                                "–200 χαρακτήρων",
                            "",
                            "password",
                            true,
                        ),
                    "",
                    "Ενεργοποίηση",
                )
            : form(
                    "login",
                    field("email", "Email", "", "email", true) .
                        '<label>Κωδικός<input type="password" name="password" required autocomplete="current-password"></label>',
                    "",
                    "Σύνδεση",
                ) .
                '<p class="muted">Η πρόσβαση δίνεται με πρόσκληση. Για επανέκδοση συνδέσμου επικοινωνήστε με τον διαχειριστή σας.</p>';
    echo '<!doctype html><html lang="el"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>TALOS · Σύνδεση</title><link rel="stylesheet" href="' .
        e(basePath()) .
        '/assets/app.css"></head><body class="auth"><main class="authcard"><div class="brand">TALOS</div><h1>' .
        ($page === "activate" ? "Ενεργοποίηση πρόσβασης" : "Σύνδεση") .
        "</h1>" .
        $notice .
        $body .
        "</main></body></html>";
}
function pageBody(string $page): string
{
    if (isPortal()) return clientPageBody($page);
    return match ($page) {
        "workspaces" => workspaceTestsView(),
        "overview" => overviewView(),
        "analytics" => analyticsView(),
        "offices" => officesView(),
        "customers" => customersView(),
        "customer" => customerView(),
        "policies", "renewals", "coverage" => policiesView($page),
        "policy" => policyView(),
        "payments" => paymentsView(),
        "files" => filesView(),
        "users" => usersView(),
        "roles" => rolesView(),
        "portal" => portalView(),
        "subscriptions", "purchases" => ordersView(),
        "plans" => plansView(),
        "usage" => usageView(),
        "imports" => importsView(),
        "products", "needs" => operationsOrganizeView($page),
        "requests" => wfTicketsView(),
        "tasks" => wfTasksView(),
        "mail", "jobs" => mailView(),
        "settings" => settingsView(),
        "integrations" => integrationsView(),
        "audit" => auditView(),
        "announcements" => announcementsView(),
        "profile" => profileView(),
        "acceptances" => acceptancesView(),
        "methods" => paymentMethodsView(),
        "backups" => backupsView(),
        "releases" => releasesView(),
        default => throw new \DomainException("Μη διαθέσιμη σελίδα."),
    };
}
function overviewView(): string
{
    if (isPlatform()) {
        $s =
            '<div class="tl-metrics">' .
            metric(
                "Ενεργά γραφεία",
                q("SELECT COUNT(*) FROM offices WHERE status=?", [
                    "active",
                ])->fetchColumn(),
                "offices",
            ) .
            metric(
                "Επιβεβαιωμένες εισπράξεις",
                money(
                    (int) q(
                        "SELECT COALESCE(SUM(amount_cents),0) FROM orders WHERE status=?",
                        ["paid"],
                    )->fetchColumn(),
                ),
                "subscriptions",
            ) .
            metric(
                "Εκκρεμείς αγορές",
                q("SELECT COUNT(*) FROM orders WHERE status=?", [
                    "pending",
                ])->fetchColumn(),
                "subscriptions",
            ) .
            metric(
                "Αποστολές προς έλεγχο",
                q("SELECT COUNT(*) FROM outbox WHERE status IN (?,?)", [
                    "unknown",
                    "blocked",
                ])->fetchColumn(),
                "jobs",
            ) .
            "</div>";
        if (can("analytics.view")) {
            $s .= analyticsView(true);
        }
        return $s;
    }
    if (!isPortal() && can('policies.view') && can('customers.view')) {
        $s = uiPortfolioOverview();
    } else {
        [$cl,$args]=customerClause();
        $count=(int)q('SELECT COUNT(*) FROM policies WHERE office_id=?'.$cl,[officeId(),...$args])->fetchColumn();
        $s='<div class="tl-metrics">'.metric('Τα συμβόλαιά μου',$count,'policies').'</div>';
    }
    $rs = rows(
        "SELECT title,body FROM announcements WHERE published=1 AND (expires_on IS NULL OR expires_on>=?) ORDER BY created_at DESC LIMIT 5",
        [today()],
    );
    foreach ($rs as $r) {
        $s .= box($r["title"], "<p>" . nl2br(e($r["body"])) . "</p>");
    }
    $upcoming =
        isPortal() || can("policies.view")
            ? box("Επόμενες λήξεις", policiesView("renewals", true))
            : "";
    return wfDashboard() . $s .
        (!isPortal()
            ? '<div class="tl-grid"><div>' .
                $upcoming .
                "</div><div>" .
                uiOfficeChecks() .
                "</div></div>"
            : $upcoming);
}
function analyticsView(bool $compact = false): string
{
    if(!isPlatform()&&!$compact)return wfStats().operationsAnalyticsView();
    $from = validDate((string) ($_GET["from"] ?? date("Y-m-01")));
    $to = validDate((string) ($_GET["to"] ?? today()));
    $diff = (strtotime($to) - strtotime($from)) / 86400;
    if ($diff < 0 || $diff > 366) {
        throw new \DomainException("Επιλέξτε διάστημα έως 367 ημέρες.");
    }
    $platform = isPlatform();
    $data = metricData($platform, $from, $to);
    $sales = array_sum(array_column($data, "sales"));
    $received = array_sum(array_column($data, "received"));
    $prevTo = date("Y-m-d", strtotime($from . " -1 day"));
    $prevFrom = date(
        "Y-m-d",
        strtotime($from . " -" . ((int) $diff + 1) . " days"),
    );
    $previous = metricData($platform, $prevFrom, $prevTo);
    $prev = array_sum(array_column($previous, "received"));
    $change =
        $prev === 0
            ? "Δεν υπάρχει βάση σύγκρισης"
            : number_format((($received - $prev) / $prev) * 100, 1, ",", ".") .
                "%";
    $filter =
        '<form method="get" class="filters tl-toolbar"><input type="hidden" name="page" value="analytics">' .
        field("from", "Από", $from, "date", true) .
        field("to", "Έως", $to, "date", true) .
        "<button>Εφαρμογή περιόδου</button></form>";
    $s =
        ($compact ? "" : $filter) .
        '<div class="tl-metrics">' .
        metric(
            $platform
                ? "Αξία παραγγελιών περιόδου"
                : "Ασφάλιστρα βάσει έναρξης",
            money($sales),
        ) .
        metric("Επιβεβαιωμένες εισπράξεις", money($received)) .
        metric("Μεταβολή εισπράξεων", $change) .
        "</div>";
    if ($platform && !$compact) {
        $mrr = 0;
        foreach (
            rows(
                "SELECT id FROM offices WHERE status=? AND (subscription_end IS NULL OR subscription_end>=?)",
                ["active", today()],
            )
            as $o
        ) {
            $ent = setting("entitlements", $o["id"], []);
            if (isset($ent["period_amount_cents"])) {
                $mrr += (int) round(
                    $ent["period_amount_cents"] /
                        (($ent["billing_cycle"] ?? "monthly") === "annual"
                            ? 12
                            : 1),
                );
            }
        }
        $s .=
            '<div class="tl-metrics">' .
            metric("Μηνιαία αξία ενεργών συνδρομών (MRR)", money($mrr)) .
            '</div><p class="muted">Η μηνιαία αξία κατανέμει την συμφωνημένη περιοδική χρέωση. Δεν περιλαμβάνει SMS/AI και δεν είναι λογιστικά αναγνωρισμένο καθαρό έσοδο.</p>';
    }
    $s .= box(
        $platform
            ? "Αγορές και εισπράξεις"
            : "Ασφάλιστρα και επιβεβαιωμένες πληρωμές",
        '<p class="muted">' .
            e($from) .
            " — " .
            e($to) .
            ' · Κάθε σειρά χρησιμοποιεί τη δική της ημερομηνία. Τα ποσά δεν αποτελούν υπολογισμό κέρδους.</p><div class="chart" data-chart="' .
            e(json_encode($data, JSON_THROW_ON_ERROR)) .
            '" aria-label="Ημερήσια εξέλιξη ποσών"></div><div class="legend"><span>● ' .
            ($platform ? "Παραγγελίες" : "Ασφάλιστρα") .
            "</span><span>● Εισπράξεις</span></div><details><summary>Αναλυτικές ημερήσιες εγγραφές</summary>" .
            table(
                [
                    "Ημερομηνία",
                    $platform ? "Παραγγελίες" : "Ασφάλιστρα",
                    "Εισπράξεις",
                ],
                array_map(
                    fn($d, $k) => [
                        e($k),
                        money($d["sales"]),
                        money($d["received"]),
                    ],
                    array_values($data),
                    array_keys($data),
                ),
            ) .
            "</details>",
    );
    if (!$platform && !$compact) {
        [$cl, $args] = customerClause();
        $list = rows(
            "SELECT expires_on,gross_cents,net_cents,commission_bps FROM policies WHERE office_id=? AND expires_on BETWEEN ? AND ? AND management<>?" .
                $cl,
            [
                officeId(),
                date("Y-m-d", strtotime("first day of next month")),
                date("Y-m-d", strtotime("last day of next month")),
                "cancelled",
                ...$args,
            ],
        );
        $gross = array_sum(array_column($list, "gross_cents"));
        $comm = 0;
        $unknown = false;
        foreach ($list as $p) {
            if ($p["net_cents"] === null || $p["commission_bps"] === null) {
                $unknown = true;
            } else {
                $comm += (int) round(
                    ($p["net_cents"] * $p["commission_bps"]) / 10000,
                );
            }
        }
        $s .= box(
            "Επόμενος μήνας · εκτίμηση ανανεώσεων",
            '<div class="tl-metrics">' .
                metric("Ασφάλιστρα προς ανανέωση", money($gross)) .
                metric(
                    "Εκτιμώμενη προμήθεια",
                    $unknown ? "Ελλιπή καθαρά ποσά / ποσοστά" : money($comm),
                ) .
                '</div><p class="muted">Η λήξη δεν εγγυάται ανανέωση ή είσπραξη. Η εισαγωγή παλαιών συμβολαίων δεν καταγράφεται ως σημερινή νέα πώληση.</p>',
        );
    }
    return $s;
}
function officesView(): string
{
    $data = [];
    foreach (
        rows(
            "SELECT o.*,p.name plan_name FROM offices o LEFT JOIN plans p ON p.id=o.plan_id ORDER BY o.name",
        )
        as $o
    ) {
        $data[] = [
            linkTo($o["name"], "offices", ["id" => $o["id"]]),
            e($o["email"]),
            badge($o["status"]),
            e($o["plan_name"] ?? "Αρχική δοκιμή"),
            e($o["subscription_end"]),
        ];
    }
    $s = table(
        ["Γραφείο", "Επικοινωνία", "Κατάσταση", "Πακέτο", "Λήξη"],
        $data,
    );
    $edit = (string) ($_GET["id"] ?? "");
    if ($edit && can("offices.edit")) {
        $o = one("SELECT * FROM offices WHERE id=?", [$edit]);
        if (!$o) {
            throw new \DomainException("Μη διαθέσιμο γραφείο.");
        }
        $fs = setting("entitlements", $edit, [])["features"] ?? [];
        $body =
            select(
                "status",
                "Κατάσταση",
                ["active" => "Ενεργό", "suspended" => "Σε αναστολή"],
                $o["status"],
            ) .
            field(
                "subscription_end",
                "Λήξη πρόσβασης",
                $o["subscription_end"] ?? "",
                "date",
            );
        foreach (officeCatalog() as $k => $v) {
            $body .= check(
                "features[]",
                pageTitle($k),
                in_array($k, $fs, true),
                $k,
            );
        }
        $s .= box(
            "Λειτουργίες και πρόσβαση γραφείου",
            form("office-update", $body, $edit),
        );
    }
    if ($edit && can("offices.edit")) $s .= wfAdminPanel($edit);
    if ($edit && can("offices.edit")) {
        $waiting = one(
            "SELECT id,email FROM users WHERE office_id=? AND kind=? AND active=0 ORDER BY created_at LIMIT 1",
            [$edit, "office"],
        );
        if ($waiting) {
            $s .= box(
                "Πρόσκληση υπευθύνου",
                "<p>Ο λογαριασμός " .
                    e($waiting["email"]) .
                    " δεν έχει ενεργοποιηθεί. Δεν χρειάζεται να ξαναδημιουργήσετε το γραφείο.</p>" .
                    form(
                        "office-owner-invite",
                        "<p>Η επανέκδοση ακυρώνει προηγούμενη εκκρεμή πρόσκληση.</p>",
                        $edit,
                        "Επανέκδοση και αποστολή πρόσκλησης",
                    ),
            );
        }
    }
    $transport = mailConfig("platform")["transport"];
    $s .= box(
        "Κατάσταση email προσκλήσεων",
        "<p>Mail server πλατφόρμας: <strong>" .
            e($transport) .
            "</strong>.</p><p>Οι προσκλήσεις επιχειρούν άμεση αποστολή μετά τη δημιουργία. Στο staging ο παραλήπτης πρέπει να περιλαμβάνεται στη λίστα δοκιμών.</p>" .
            linkTo("Ρύθμιση mail server", "settings", ["tab" => "email"]) .
            " · " .
            linkTo("Κατάσταση ουράς και αποστολές", "jobs"),
    );
    return $s .
        (can("offices.create")
            ? box(
                "Νέο γραφείο",
                form(
                    "office-save",
                    field("name", "Επωνυμία", "", "text", true) .
                        field("owner", "Όνομα υπευθύνου", "", "text", true) .
                        field("email", "Email υπευθύνου", "", "email", true),
                    "",
                    "Δημιουργία και πρόσκληση",
                ),
            )
            : "");
}
function listFilter(string $page): array
{
    return uiListFilter($page);
}
function customersView(): string
{
    [$size, $number, $search, $sort, $filter] = listFilter("customers");
    [$where,$params,$order]=uiCustomerQuery($search,$sort,uiCustomerMissingFilter(),customerPeriodFilter());
    $total=(int)q('SELECT COUNT(*) FROM customers c WHERE '.$where,$params)->fetchColumn();
    $number = uiPageNumber($total, $size, $number);
    $offset = ($number - 1) * $size;
    $data = [];
    foreach (
        rows(
            "SELECT c.*,(SELECT COUNT(*) FROM policies p WHERE p.customer_id=c.id) policy_count FROM customers c WHERE " .
                $where .
                " ORDER BY " .
                $order .
                " LIMIT " .
                $size .
                " OFFSET " .
                $offset,
            $params,
        )
        as $c
    ) {
        $data[] = [
            '<span class="customer-list-id" title="Κωδικός πελάτη στην αρχική βάση">'.e(uiCustomerCode($c['external_id'])!==''?uiCustomerCode($c['external_id']):'—').'</span>',
            linkTo($c["name"], "customer", ["id" => $c["id"]]),
            $c['email']?e($c['email']):'<span class="muted">—</span>',
            ($c['mobile']?'<span class="customer-phone">Κιν.: '.e($c['mobile']).'</span>':'').
                ($c['phone']&&$c['phone']!==$c['mobile']?'<span class="customer-phone">Σταθ.: '.e($c['phone']).'</span>':'').
                (!$c['mobile']&&!$c['phone']?'<span class="muted">—</span>':''),
            e($c["city"]),
            (int) $c["policy_count"],
            e(
                implode(
                    " · ",
                    array_filter([
                        !$c["email"] ? "Email" : "",
                        !$c["mobile"] && !$c["phone"] ? "Τηλέφωνο" : "",
                        !$c["communication_consent"]
                            ? "Αποδοχή επικοινωνίας"
                            : "",
                    ]),
                ),
            ),
        ];
    }
    $s =
        $filter .
        '<section id="customer-results" aria-label="Αποτελέσματα πελατών" aria-busy="false">'.
        table(
            ["ID", "Πελάτης", "Email", "Τηλέφωνα", "Πόλη", "Συμβόλαια", "Τι λείπει"],
            $data,
        ) .
        uiPagination('customers', $total, $size, $number, ['q'=>$search,'sort'=>$sort,'size'=>$size,'missing'=>uiCustomerMissingFilter(),'customer_period'=>customerPeriodFilter()]).
        uiCustomerExportMenu($total,$size,$number,['q'=>$search,'sort'=>$sort,'size'=>$size,'missing'=>uiCustomerMissingFilter(),'customer_period'=>customerPeriodFilter()]).'</section>';
    if (can("customers.create") && wfCrmAllowed("customer")) {
        $s .= '<details class="record-create"><summary>' . uiIcon("user-plus") . 'Νέος πελάτης</summary>' . box("Στοιχεία νέου πελάτη", customerForm()) . "</details>";
    }
    return $s;
}
function customerForm(array $c = []): string
{
    return form(
        "customer-save",
        '<div class="tl-formgrid">' .
            field("name", "Ονοματεπώνυμο", $c["name"] ?? "", "text", true) .
            field("email", "Email", $c["email"] ?? "", "email") .
            field("phone", "Τηλέφωνο", $c["phone"] ?? "") .
            field("mobile", "Κινητό", $c["mobile"] ?? "") .
            field("city", "Πόλη", $c["city"] ?? "") .
            field("address", "Διεύθυνση", $c["address"] ?? "") .
            field(
                "registered_on",
                "Ημερομηνία εγγραφής",
                $c["registered_on"] ?? "",
                "date",
            ) .
            select(
                "channel",
                "Προτιμώμενη επικοινωνία",
                ["email" => "Email", "phone" => "Τηλέφωνο", "sms" => "SMS"],
                $c["channel"] ?? "email",
            ) .
            "</div>" .
            check(
                "consent",
                "Αποδοχή προωθητικής επικοινωνίας",
                (bool) ($c["communication_consent"] ?? false),
            ),
        $c["id"] ?? "",
    );
}
function customerView(): string
{
    need("customers.view");
    $c = scoped("customers", (string) ($_GET["id"] ?? ""));
    $s = uiCustomerHero($c);
    $sections = [];
    $sections["summary"] = [
        "Στοιχεία & επικοινωνία",
        box(
            "Στοιχεία πελάτη",
            uiDetails([
                    "Email" => $c["email"],
                    "Τηλέφωνο" => $c["mobile"] ?: $c["phone"],
                    "Πόλη" => $c["city"],
                    "Διεύθυνση" => $c["address"],
                    "Ημερομηνία εγγραφής" => $c["registered_on"],
                    "Προτιμώμενη επικοινωνία" => ['email'=>'Email','phone'=>'Τηλέφωνο','sms'=>'SMS'][$c['channel']] ?? $c['channel'],
                ]),
        ),
    ];
    if (can("customers.edit") && wfCrmAllowed("customer",$c)) {
        $sections["edit"] = ["Επεξεργασία", box("Επεξεργασία στοιχείων", customerForm($c))];
    }
    if (can("policies.view")) {
        $sections["policies"] = [
            "Συμβόλαια",
            box(
                "Συμβόλαια",
                policyTable(
                    rows(
                        "SELECT * FROM policies WHERE customer_id=? AND office_id=? ORDER BY expires_on",
                        [$c["id"], officeId()],
                    ),
                ),
            ),
        ];
    }
    if (can("notes.view")) {
        $notes = "";
        foreach (
            rows(
                "SELECT n.*,u.name FROM notes n JOIN users u ON u.id=n.user_id WHERE n.customer_id=? AND n.office_id=? ORDER BY n.created_at DESC",
                [$c["id"], officeId()],
            )
            as $n
        ) {
            $notes .=
                '<article class="note"><strong>' .
                e($n["name"]) .
                "</strong><small>" .
                e(uiDateTime($n["created_at"])) .
                "</small><p>" .
                nl2br(e($n["body"])) .
                "</p></article>";
        }
        if (can("notes.create")) {
            $notes .= form(
                "note-save",
                field("body", "Σημείωση συμβούλου", "", "textarea", true),
                $c["id"],
                "Καταχώριση",
            );
        }
        $sections["notes"] = [
            "Σημειώσεις συμβούλου",
            box("Σημειώσεις συμβούλου", $notes),
        ];
    }
    if (can("files.view")) {
        $sections["files"] = [
            "Φάκελος & έγγραφα",
            box(
                "Φάκελος πελάτη",
                filesTable(
                    rows(
                        "SELECT * FROM documents WHERE customer_id=? AND office_id=? ORDER BY created_at DESC",
                        [$c["id"], officeId()],
                    ),
                ),
            ),
        ];
    }
    $accepted = rows(
        "SELECT document_key,version,accepted_at FROM acceptances WHERE customer_id=? ORDER BY accepted_at DESC",
        [$c["id"]],
    );
    $sections["acceptances"] = [
        "Ενημερώσεις & αποδοχές",
        box(
            "Ιστορικό αποδοχών",
            table(
                ["Έγγραφο", "Έκδοση", "Επιβεβαιώθηκε"],
                array_map(
                    fn($r) => array_map(fn($v) => e($v), array_values($r)),
                    $accepted,
                ),
            ),
        ),
    ];
    $history = blueByteHistoryPanel($c);
    if ($history !== "") {
        $sections["source_history"] = [
            "BlueByte · Πράξεις & ιστορικό",
            $history,
        ];
    }
    $sections=wfRecordSections($sections,$c["id"]);
    return $s . uiClientPanels($sections);
}
function policyTable(array $rs): string
{
    $data = [];
    foreach ($rs as $p) {
        $c = one("SELECT name FROM customers WHERE id=?", [$p["customer_id"]]);
        $data[] = [
            linkTo(uiPolicyDisplayTitle($p), "policy", [
                "id" => $p["id"],
            ]),
            e($p["number"]),
            isPortal()
                ? e($c["name"])
                : linkTo($c["name"], "customer", ["id" => $p["customer_id"]]),
            uiPolicyInsurer($p["insurer"]),
            uiPolicyBranch($p["branch"]),
            e(uiDate($p["expires_on"])),
            money($p["gross_cents"] === null ? null : (int) $p["gross_cents"]),
            badge($p["management"]),
            e($p["net_cents"] === null ? "Καθαρά ασφάλιστρα" : ""),
        ];
    }
    $html=table(
        [
            "Συμβόλαιο",
            "Αριθμός συμβολαίου",
            "Πελάτης",
            "Ασφαλιστική",
            "Κλάδος",
            "Λήξη",
            "Μικτά",
            "Διαχείριση",
            "Τι λείπει",
        ],
        $data,
    );
    if(in_array($_GET['page']??'',['policies','renewals','coverage'],true)){
        $html=str_replace('<th>Κλάδος</th>',uiPolicySortableHeader('Κλάδος','branch','branch_desc'),$html);
        $html=str_replace('<th>Πελάτης</th>',uiPolicySortableHeader('Πελάτης','name','name_desc'),$html);
        $html=str_replace('<th>Ασφαλιστική</th>',uiPolicySortableHeader('Ασφαλιστική','insurer','insurer_desc'),$html);
        $html=str_replace('<th>Λήξη</th>',uiPolicySortableHeader('Λήξη','expiry','expiry_desc'),$html);
    }
    return $html;

}
function policiesView(string $page, bool $compact = false): string
{
    [$size, $number, $search, $sort, $filter] = listFilter($page);
    [$where,$params,$order]=uiPolicyQuery($page,$search,$sort);
    $summary = one(
        "SELECT COUNT(*) total,SUM(p.gross_cents) gross,SUM(p.net_cents) net,SUM(p.net_cents IS NULL) unknown_net FROM policies p JOIN customers c ON c.id=p.customer_id WHERE " .
            $where,
        $params,
    );
    $total = (int) $summary["total"];
    $number = uiPageNumber($total, $size, $number);
    if ($compact) $order = "p.expires_on ASC,p.id ASC";
    $offset = ($number - 1) * $size;
    $rs = rows(
        "SELECT p.* FROM policies p JOIN customers c ON c.id=p.customer_id WHERE " .
            $where .
            " ORDER BY " .
            $order .
            " LIMIT " .
            ($compact ? 6 : $size) .
            " OFFSET " .
            ($compact ? 0 : $offset),
        $params,
    );
    $s = policyTable($rs);
    if ($compact) {
        $compactRows=[];
        foreach ($rs as $p) {
            $c=one('SELECT name FROM customers WHERE id=?',[$p['customer_id']]);
            $compactRows[]=[
                linkTo(uiPolicyDisplayTitle($p),'policy',['id'=>$p['id']]).'<small class="row-secondary">'.e($c['name']).' · '.e($p['number']).'</small>',
                uiPolicyInsurer($p['insurer']),e(uiDate($p['expires_on'])),money($p['gross_cents']===null?null:(int)$p['gross_cents']),
            ];
        }
        return table(['Συμβόλαιο / ασφαλισμένος','Ασφαλιστική','Λήξη','Μικτά'],$compactRows);
    }
    [$choiceScope,$choiceArgs]=customerClause('p.customer_id');
    $options = ["" => "Όλοι οι κλάδοι"];
    $unmappedBranches=[];
    foreach (
        rows(
            "SELECT DISTINCT p.branch FROM policies p WHERE p.office_id=?".$choiceScope." AND p.branch IS NOT NULL ORDER BY p.branch",
            [officeId(),...$choiceArgs],
        )
        as $v
    ) {
        $options[$v["branch"]] = uiPolicyBranchOption($v["branch"]);
        if(trim($v['branch'])!==''&&uiPolicyBranchKind($v['branch'])==='shield')$unmappedBranches[]=$v['branch'];
    }
    $companyRows=rows('SELECT DISTINCT p.insurer FROM policies p WHERE p.office_id=?'.$choiceScope.' AND p.insurer IS NOT NULL ORDER BY p.insurer',[officeId(),...$choiceArgs]);
    $companies=uiPolicyInsurerChoices(array_column($companyRows,'insurer'));
    $filter = str_replace(
        "<button>Αναζήτηση</button>",
        uiPolicyBranchSelect($options, (string)($_GET["branch"] ?? "")) .
            ($page==='policies'?select("missing","Τι λείπει",uiPolicyMissingOptions(),is_string($_GET["missing"]??null)?$_GET["missing"]:""):"") .
            select(
                "insurer",
                "Ασφαλιστική",
                $companies,
                uiPolicyInsurerSelected($companies,(string)($_GET["insurer"]??"")),
            ) .
            "<button>Αναζήτηση</button>",
        $filter,
    );
    if ($page === 'policies') {
        $filter = str_replace('<button>Αναζήτηση</button>', '<div class="policy-filter-actions"><button>Αναζήτηση</button>', $filter);
        $filter = str_replace('</a></form>', '</a></div></form>', $filter);
    }
    $iconReview=$unmappedBranches?'<details class="branch-icon-review"><summary>Εικονίδιο προς επιλογή · '.count($unmappedBranches).' κλάδοι</summary><p>'.e(implode(' · ',$unmappedBranches)).'</p></details>':'';
    $s = ($page === "renewals" ? "" : uiPeriodTabs($page)) . $filter . $iconReview . (in_array($page,['policies','coverage'],true)?'<section id="policy-results" aria-label="Αποτελέσματα συμβολαίων" aria-busy="false">'.($page==='policies'?uiPolicyListTools():''):'') . $s;
    $s .= uiPagination($page, $total, $size, $number, [
        'q'=>$search,'sort'=>$sort,'size'=>$size,'branch'=>$_GET['branch']??'',
        'insurer'=>$_GET['insurer']??'','period'=>$_GET['period']??'','missing'=>$_GET['missing']??'',...uiPolicyVisibilityState(),
    ]);
    if($page==='policies')$s.=uiPolicyExportMenu($total,$size,$number,['q'=>$search,'sort'=>$sort,'size'=>$size,'branch'=>$_GET['branch']??'','insurer'=>$_GET['insurer']??'','period'=>$_GET['period']??'','missing'=>$_GET['missing']??'',...uiPolicyVisibilityState()]).'</section>';
    if($page==='coverage')$s.='</section>';
    if ($page === "coverage") {
        $coverageMetrics =
            '<div class="tl-metrics">' .
            metric(
                "Μικτά επιλεγμένων φίλτρων",
                money($summary["gross"] === null ? ($total?null:0) : (int) $summary["gross"]),
            ) .
            metric(
                "Καθαρά γνωστών εγγραφών",
                money($summary["net"] === null ? null : (int) $summary["net"]),
            ) .
            metric("Εγγραφές χωρίς καθαρά", (int) $summary["unknown_net"]) .
            "</div>";
        $s=str_replace('<section id="policy-results" aria-label="Αποτελέσματα συμβολαίων" aria-busy="false">','<section id="policy-results" aria-label="Αποτελέσματα συμβολαίων" aria-busy="false">'.$coverageMetrics,$s);
    }
    if (!isPortal() && can("policies.create") && wfCrmAllowed("policy")) {
        $s .= '<details class="record-create"><summary>' . uiIcon("file-plus-2") . 'Νέο συμβόλαιο</summary>' . box("Στοιχεία νέου συμβολαίου", policyForm()) . "</details>";
    }
    return $s;
}
function policyForm(array $p = []): string
{
    return form(
        "policy-save",
        '<div class="tl-formgrid">' .
            select(
                "customer_id",
                "Πελάτης",
                customerOptions(),
                $p["customer_id"] ?? "",
            ) .
            field(
                "number",
                "Αριθμός συμβολαίου",
                $p["number"] ?? "",
                "text",
                true,
            ) .
            field(
                "title",
                "Προσαρμοσμένος τίτλος",
                $p["title"] ?? "",
                "text",
                true,
            ) .
            '<small class="policy-title-help">Ο δικός σου τίτλος εμφανίζεται στη λίστα και στην καρτέλα. Ο αριθμός συμβολαίου και η περιγραφή παραμένουν ξεχωριστά πεδία.</small>' .
            field("insurer", "Ασφαλιστική", $p["insurer"] ?? "") .
            field("branch", "Κλάδος", $p["branch"] ?? "") .
            field("starts_on", "Έναρξη", $p["starts_on"] ?? "", "date") .
            field("expires_on", "Λήξη", $p["expires_on"] ?? "", "date", true) .
            field(
                "gross",
                "Μικτά ασφάλιστρα €",
                amount(
                    isset($p["gross_cents"]) ? (int) $p["gross_cents"] : null,
                ),
                "text",
                false,
            ) .
            field(
                "net",
                "Καθαρά ασφάλιστρα €",
                amount(isset($p["net_cents"]) ? (int) $p["net_cents"] : null),
            ) .
            field(
                "commission",
                "Προμήθεια %",
                amount(
                    isset($p["commission_bps"])
                        ? (int) $p["commission_bps"]
                        : null,
                ),
            ) .
            select(
                "management",
                "Κατάσταση διαχείρισης",
                [
                    "review" => "Προς έλεγχο",
                    "active" => "Ενεργό με τεκμήριο",
                    "renewal" => "Σε ανανέωση",
                    "cancelled" => "Ακυρώθηκε",
                ],
                $p["management"] ?? "review",
            ) .
            "</div>" .
            field(
                "description",
                "Περιγραφή αντικειμένου",
                $p["description"] ?? "",
                "textarea",
            ),
        $p["id"] ?? "",
    );
}
function policyView(): string
{
    if (!isPortal()) {
        need("policies.view");
    }
    $p = scoped("policies", (string) ($_GET["id"] ?? ""));
    $s = '<section class="tl-hero policy-hero"><div class="tl-person"><span class="tl-avatar">' . uiPolicyBranchIcon($p['branch']) . '</span><div><h2>' . e(uiPolicyDisplayTitle($p)) . '</h2><small>' . e($p['number']) . ' · ' . e(uiPolicyInsurerName($p['insurer'])) . '</small>'.uiPolicyBranch($p['branch']).'</div></div>'.(!isPortal()&&can('policies.edit')?'<a class="tl-button" href="'.e(url('policy',['id'=>$p['id'],'tab'=>'edit']).'#title').'">Αλλαγή τίτλου / περιγραφής</a>':'').'</section>';
    $sections = ['summary'=>['Σύνοψη', uiPolicySummary($p)]];
    if (!isPortal() && can('policies.edit')) {
        $local=setting('policy_presentation_'.$p['id'],officeId(),[]);
        $sections['edit']=['Επεξεργασία', wfCrmAllowed('policy',$p)?box('Στοιχεία συμβολαίου',policyForm($p)):box('Τοπικός τίτλος και περιγραφή','<p>Τα βασικά στοιχεία ενημερώνονται από τη γέφυρα. Η τοπική περιγραφή αποθηκεύεται χωριστά.</p>'.form('wf-policy-presentation',field('title','Τίτλος',$p['title'],'text',true).field('description','Τοπική περιγραφή',$local['description']??'','textarea'),$p['id']))];
    }
    $data = [];
    foreach (
        rows("SELECT * FROM coverages WHERE policy_id=?", [$p["id"]])
        as $c
    ) {
        $data[] = [
            e($c["label"]),
            money($c["sum_cents"] === null ? null : (int) $c["sum_cents"]),
            e($c["deductible"]),
            e($c["terms"]),
        ];
    }
    $coverage = box(
        "Αναλυτικές καλύψεις",
        table(["Κάλυψη", "Κεφάλαιο", "Απαλλαγή", "Τεκμηρίωση"], $data),
    );
    if (!isPortal() && can("coverage.edit")) {
        $coverage .= '<details class="record-create"><summary>' . uiIcon('shield-plus') . 'Προσθήκη κάλυψης</summary>' . box(
            "Προσθήκη κάλυψης",
            form(
                "coverage-save",
                field("label", "Κάλυψη", "", "text", true) .
                    field("sum", "Ασφαλιζόμενο κεφάλαιο €") .
                    field("deductible", "Απαλλαγή") .
                    field("terms", "Όροι / τεκμηρίωση", "", "textarea"),
                $p["id"],
            ),
        ) . '</details>';
    }
    $sections['coverage']=['Καλύψεις & ποσά',$coverage];
    if (isPortal() || can('files.view')) {
        $docs=rows('SELECT * FROM documents WHERE policy_id=? AND office_id=?' . (isPortal()?' AND shared=1':''),[$p['id'],officeId()]);
        $sections['documents']=['Έγγραφα',box('Έγγραφα συμβολαίου',filesTable($docs))];
    }
    if (!isPortal()) {
        $history=blueByteHistoryPanel(scoped('customers',$p['customer_id']),$p);
        $sections['history']=['Ιστορικό',$history?:box('Ιστορικό συμβολαίου','<p>Δεν υπάρχει εισαγμένο ιστορικό πηγής για αυτό το συμβόλαιο.</p>')];
    }
    $sections=wfRecordSections($sections,$p["customer_id"],$p["id"]);
    $s .= uiRecordSections($sections);
    return $s;
}
function paymentsView(): string
{
    [$cl, $args] = customerClause();
    if(isset($_GET['id'])&&is_string($_GET['id'])&&$_GET['id']!==''){scoped('payments',$_GET['id']);$cl.=' AND id=?';$args[]=$_GET['id'];}
    $data = [];
    $detail = "";
    foreach (
        rows(
            "SELECT * FROM payments WHERE office_id=?" .
                $cl .
                " ORDER BY due_on DESC LIMIT 500",
            [officeId(), ...$args],
        )
        as $r
    ) {
        $c = one("SELECT name FROM customers WHERE id=?", [$r["customer_id"]]);
        $extra = "";
        if ($r["document_id"]) {
            $extra .= linkTo("Αποδεικτικό", "download", [
                "id" => $r["document_id"],
            ]);
        }
        if (
            in_array($r["status"], ["pending", "rejected", "partial"], true) &&
            (isPortal() || can("payments.create"))
        ) {
            $detail .= box(
                "Δήλωση πληρωμής · " . mb_substr($r["id"], 0, 8),
                form(
                    "payment-report",
                    field(
                        "amount",
                        "Πληρωμένο ποσό €",
                        amount(
                            (int) $r["amount_cents"] -
                                (int) $r["received_cents"],
                        ),
                        "text",
                        true,
                    ) .
                        field(
                            "reported_on",
                            "Ημερομηνία πληρωμής",
                            today(),
                            "date",
                            true,
                        ) .
                        select("method", "Τρόπος", [
                            "bank" => "Τραπεζική μεταφορά",
                            "iris" => "IRIS",
                        ]) .
                        field("reference", "Αναφορά συναλλαγής") .
                        field(
                            "file",
                            "Αποδεικτικό έως 10 MB",
                            "",
                            "file",
                            true,
                        ),
                    $r["id"],
                    "Υποβολή προς έλεγχο",
                    true,
                ),
            );
        }
        if (!isPortal() && can("payments.approve") && $r["status"] !== "paid") {
            $detail .= box(
                "Έλεγχος είσπραξης · " .
                    e($c["name"]) .
                    " · " .
                    mb_substr($r["id"], 0, 8),
                form(
                    "payment-review",
                    field(
                        "received",
                        "Επιβεβαιωμένο ποσό €",
                        amount(
                            $r["reported_cents"] !== null
                                ? (int) $r["reported_cents"]
                                : (int) $r["amount_cents"] -
                                    (int) $r["received_cents"],
                        ),
                        "text",
                        true,
                    ) .
                        field(
                            "received_on",
                            "Ημερομηνία πίστωσης",
                            today(),
                            "date",
                            true,
                        ) .
                        field(
                            "reference",
                            "Αναφορά τραπεζικής πίστωσης",
                            $r["reference"] ?? "",
                            "text",
                            true,
                        ) .
                        select("decision", "Απόφαση", [
                            "confirm" => "Επιβεβαίωση καταχωρισμένου ποσού",
                            "reject" => "Απόρριψη δήλωσης",
                        ]),
                    $r["id"],
                    "Καταχώριση απόφασης",
                ),
            );
        }
        $data[] = [
            e(mb_substr($r["id"], 0, 8)),
            e($c["name"]),
            money((int) $r["amount_cents"]) .
            "<br>Υπόλοιπο " .
            money((int) $r["amount_cents"] - (int) $r["received_cents"]),
            e(uiDate($r["due_on"])),
            badge($r["status"]),
            e($r["received_on"]),
            $extra,
        ];
    }
    $identity = setting("identity", officeId(), []);
    $s =
        box(
            "Τρόποι πληρωμής",
            "<p>" .
                nl2br(
                    e(
                        $identity["banks"] ??
                            "Το γραφείο δεν έχει καταχωρίσει οδηγίες πληρωμής.",
                    ),
                ) .
                "</p>",
        ) .
        table(
            [
                "Αίτημα",
                "Πελάτης",
                "Ποσό",
                "Προθεσμία",
                "Κατάσταση",
                "Είσπραξη",
                "Αρχείο",
            ],
            $data,
        ) .
        $detail;
    if (!isPortal() && can("payments.create")) {
        $s .= box(
            "Νέο αίτημα πληρωμής",
            form(
                "payment-create",
                select("customer_id", "Πελάτης", customerOptions()) .
                    field("policy_id", "ID συμβολαίου (προαιρετικό)") .
                    field("amount", "Ποσό €", "", "text", true) .
                    field("due_on", "Προθεσμία", today(), "date", true),
            ),
        );
    }
    return $s;
}
function filesTable(array $rs): string
{
    $data = [];
    foreach ($rs as $d) {
        $data[] = [
            e($d["name"]),
            e($d["category"]),
            number_format($d["bytes"] / 1024, 1) . " KB",
            e($d["shared"] ? "Κοινοποιημένο" : "Εσωτερικό"),
            linkTo("Λήψη", "download", ["id" => $d["id"]]) .
            (!isPortal() && can("files.share")
                ? form(
                    "document-share",
                    "",
                    $d["id"],
                    $d["shared"] ? "Απόκρυψη από ασφαλισμένο" : "Κοινοποίηση",
                )
                : ""),
        ];
    }
    return table(
        ["Έγγραφο", "Κατηγορία", "Μέγεθος", "Ορατότητα", "Ενέργειες"],
        $data,
    );
}
function filesView(): string
{
    [$cl, $args] = customerClause();
    $rs = rows(
        "SELECT * FROM documents WHERE office_id=?" .
            $cl .
            (isPortal() ? " AND shared=1" : "") .
            " ORDER BY created_at DESC",
        [officeId(), ...$args],
    );
    $s = filesTable($rs);
    if (!isPortal() && can("files.upload")) {
        $s .= box(
            "Μεταφόρτωση στον φάκελο πελάτη",
            form(
                "document-upload",
                select("customer_id", "Πελάτης", customerOptions()) .
                    field("policy_id", "ID συμβολαίου (προαιρετικό)") .
                    field(
                        "file",
                        "PDF / JPG / PNG έως 10 MB",
                        "",
                        "file",
                        true,
                    ),
                "",
                "Μεταφόρτωση",
                true,
            ),
        );
    }
    return $s;
}
function rolesView(): string
{
    $data = [];
    foreach (
        rows(
            "SELECT r.*,(SELECT COUNT(*) FROM users u WHERE u.role_id=r.id) users FROM roles r WHERE office_id <=> ? ORDER BY name",
            [user()["office_id"]],
        )
        as $r
    ) {
        $data[] = [
            e($r["name"]),
            $r["all_access"]
                ? "Πλήρης πρόσβαση"
                : count(json_decode($r["permissions"], true)) . " δικαιώματα",
            (int) $r["users"],
            linkTo("Επεξεργασία", "roles", ["id" => $r["id"]]) .
            (can("roles.delete")
                ? form("role-delete", "", $r["id"], "Διαγραφή")
                : ""),
        ];
    }
    $s =
        "<p>Ορίστε ρόλο και μετά αναθέστε τον σε έναν ή περισσότερους χρήστες.</p>" .
        table(["Ρόλος", "Πρόσβαση", "Χρήστες", "Ενέργειες"], $data);
    $id = (string) ($_GET["id"] ?? "");
    if (($id && can("roles.edit")) || (!$id && can("roles.create"))) {
        $r = $id ? roleInScope($id) : [];
        $selected = json_decode($r["permissions"] ?? "[]", true);
        $body =
            field("name", "Όνομα ρόλου", $r["name"] ?? "", "text", true) .
            check(
                "all_access",
                "Όλα τα δικαιώματα στο συγκεκριμένο πεδίο",
                (bool) ($r["all_access"] ?? false),
            );
        foreach (catalog() as $group => $values) {
            $body .= "<fieldset><legend>" . e(pageTitle($group)) . "</legend>";
            foreach ($values as $v) {
                $body .= check(
                    "permissions[]",
                    permissionLabel($v),
                    in_array($group . "." . $v, $selected, true),
                    $group . "." . $v,
                );
            }
            $body .= "</fieldset>";
        }
        $s .= box(
            $id ? "Επεξεργασία ρόλου" : "Νέος ρόλος",
            form("role-save", $body, $id),
        );
    }
    return $s;
}
function permissionLabel(string $v): string
{
    return [
        "view" => "Προβολή",
        "test" => "Δοκιμή περιβάλλοντος χρήστη",
        "create" => "Δημιουργία",
        "edit" => "Επεξεργασία",
        "delete" => "Διαγραφή",
        "disable" => "Αναστολή",
        "assign" => "Ανάθεση ρόλου",
        "approve" => "Έγκριση",
        "cancel" => "Ακύρωση",
        "export" => "Εξαγωγή",
        "run" => "Εκτέλεση",
        "configure" => "Ρύθμιση",
        "upload" => "Μεταφόρτωση",
        "share" => "Κοινοποίηση",
        "invite" => "Πρόσκληση",
        "revoke" => "Ανάκληση",
        "reply" => "Απάντηση",
        "prepare" => "Προετοιμασία",
    ][$v] ?? $v;
}
function usersView(): string
{
    $data = [];
    $detail = "";
    $roles = array_column(
        rows("SELECT id,name FROM roles WHERE office_id <=> ?", [
            user()["office_id"],
        ]),
        "name",
        "id",
    );
    foreach (
        rows(
            "SELECT u.*,r.name role_name FROM users u LEFT JOIN roles r ON r.id=u.role_id WHERE u.office_id <=> ? AND u.kind=? ORDER BY u.name",
            [user()["office_id"], user()["kind"]],
        )
        as $u
    ) {
        $data[] = [
            e($u["name"]),
            e($u["email"]),
            e($u["role_name"]),
            e($u["active"] ? "Ενεργός" : "Ανενεργός"),
            linkTo("Επεξεργασία", "users", ["id" => $u["id"]]) .
            (can("users.create")
                ? form("user-invite", "", $u["id"], "Πρόσκληση / νέος κωδικός")
                : ""),
        ];
    }
    $id = (string) ($_GET["id"] ?? "");
    if (($id && can("users.edit")) || (!$id && can("users.create"))) {
        $u = $id ? managedUser($id) : [];
        $body =
            field("name", "Όνομα", $u["name"] ?? "", "text", true) .
            field("email", "Email", $u["email"] ?? "", "email", true);
        if (!$id || can("users.assign")) {
            $body .= select("role_id", "Ρόλος", $roles, $u["role_id"] ?? "");
        } else {
            $body .=
                '<input type="hidden" name="role_id" value="' .
                e($u["role_id"]) .
                '">';
        }
        if ($id) {
            $body .= check("active", "Ενεργός χρήστης", (bool) $u["active"]);
        }
        $detail .= box(
            $id ? "Επεξεργασία χρήστη" : "Νέος χρήστης",
            form("user-save", $body, $id),
        );
        if ($id && !isPlatform() && can("users.assign")) {
            $assigned = array_column(
                rows("SELECT customer_id FROM user_customers WHERE user_id=?", [
                    $id,
                ]),
                "customer_id",
            );
            $folders = check(
                "folders_all",
                "Όλοι οι πελάτες",
                (bool) $u["folders_all"],
            );
            $folders.='<p>Ο ρόλος ορίζει τις ενέργειες και οι φάκελοι τους πελάτες που μπορεί να δει ο χρήστης.</p><input type="search" data-folder-search aria-label="Εύρεση φακέλου" placeholder="Εύρεση πελάτη στη λίστα"><div class="folder-access-options" data-folder-options>';
            foreach (customerOptions() as $cid => $name) {
                $folders .= check(
                    "customers[]",
                    $name,
                    in_array($cid, $assigned, true),
                    $cid,
                );
            }
            $detail .= box(
                "Πρόσβαση σε φακέλους",
                form("folder-access", $folders."</div>", $id),
            );
        }
    }
    return table(
        ["Χρήστης", "Email", "Ρόλος", "Κατάσταση", "Ενέργειες"],
        $data,
    ) . $detail;
}
function portalView(): string
{

    $data = [];
    foreach (customerOptions() as $cid => $name) {
        $u = one("SELECT * FROM users WHERE customer_id=? AND office_id=?", [
            $cid,
            officeId(),
        ]);
        $data[] = [
            linkTo($name, "customer", ["id" => $cid]),
            $u
                ? ($u["active"]
                    ? "Ενεργός"
                    : "Ανενεργός / πρόσκληση")
                : "Χωρίς πρόσβαση",
            (can("portal.invite")
                ? form("portal-invite", "", $cid, "Πρόσκληση")
                : "") .
            (can("portal.revoke")
                ? form("portal-revoke", "", $cid, "Ανάκληση")
                : ""),
        ];
    }
    return "<p>Οι προσβάσεις αφορούν την πύλη ασφαλισμένων. Για εργαζομένους: Χρήστες → Επεξεργασία → Πρόσβαση σε φακέλους, και ανάθεση ρόλου από Ρόλοι & δικαιώματα. Το δικαίωμα ενότητας και η πρόσβαση φακέλου ελέγχονται μαζί.</p><p>Η πρόσκληση ανοίγει την υπάρχουσα καρτέλα. Ο ασφαλισμένος ορίζει μόνος του κωδικό.</p>" .
        table(["Πελάτης", "Πρόσβαση", "Ενέργειες"], $data);
}
function ordersView(): string
{
    $platform = isPlatform();
    $rs = $platform
        ? rows(
            "SELECT o.*,f.name office_name FROM orders o JOIN offices f ON f.id=o.office_id ORDER BY created_at DESC LIMIT 500",
        )
        : rows(
            "SELECT * FROM orders WHERE office_id=? ORDER BY created_at DESC LIMIT 500",
            [officeId()],
        );
    $data = [];
    foreach ($rs as $r) {
        $data[] = [
            e($r["label"]),
            e($r["office_name"] ?? ""),
            money((int) $r["amount_cents"]),
            e(uiDateTime($r["created_at"])),
            e(uiDateTime($r["paid_at"])),
            badge($r["status"]),
            $platform && $r["status"] === "pending" && can("orders.approve")
                ? form(
                    "order-confirm",
                    field(
                        "reference",
                        "Αναφορά πραγματικής είσπραξης",
                        "",
                        "text",
                        true,
                    ),
                    $r["id"],
                    "Επιβεβαίωση",
                )
                : e($r["reference"]),
        ];
    }
    $s = table(
        [
            "Υπηρεσία",
            "Γραφείο",
            "Ποσό",
            "Παραγγελία",
            "Είσπραξη",
            "Κατάσταση",
            "Ενέργεια",
        ],
        $data,
    );
    if (!$platform) {
        $s = opsSubscription().$s;
        $s =
            '<div class="tl-metrics">' .
            metric("SMS μονάδες", wallet(officeId(), "sms")) .
            metric("AI μονάδες", wallet(officeId(), "ai")) .
            "</div>" .
            $s;
        if (can("purchases.create")) {
            foreach (
                rows(
                    "SELECT * FROM plans WHERE active=1 ORDER BY monthly_cents",
                )
                as $p
            ) {
                $s .= box(
                    $p["name"],
                    form(
                        "order-create",
                        '<input type="hidden" name="kind" value="plan"><input type="hidden" name="plan_id" value="' .
                            e($p["id"]) .
                            '"><p>Μηνιαία ' .
                            money((int) $p["monthly_cents"]) .
                            " · Ετήσια " .
                            money((int) $p["annual_cents"]) .
                            "</p>" .
                            select("cycle", "Περίοδος", [
                                "monthly" => "Μήνας",
                                "annual" => "Έτος",
                            ]),
                        "",
                        "Δημιουργία παραγγελίας",
                    ),
                );
            }
            foreach (["sms", "ai"] as $kind) {
                $t = setting("tariff_" . $kind);
                if ($t && $t["enabled"]) {
                    $s .= box(
                        strtoupper($kind),
                        form(
                            "order-create",
                            '<input type="hidden" name="kind" value="' .
                                $kind .
                                '"><p>' .
                                (int) $t["quantity"] .
                                " μονάδες · " .
                                money((int) $t["amount_cents"]) .
                                "</p>",
                            "",
                            "Δημιουργία παραγγελίας",
                        ),
                    );
                }
            }
        }
        $s .=
            '<p class="muted">Η παραγγελία δεν ενεργοποιεί υπηρεσία πριν επιβεβαιωθεί η είσπραξη από την πλατφόρμα. Οι online πληρωμές δεν έχουν συνδεθεί σε πάροχο.</p>';
    }
    return $s;
}
function plansView(): string
{
    $s =
        "<p>Οι αρχικές ονομασίες είναι ανενεργές μέχρι να ορίσετε τιμές και λειτουργίες. Τα ποσά είναι τελικά ποσά είσπραξης· η έκδοση φορολογικών παραστατικών γίνεται στο επιλεγμένο ERP.</p>";
    foreach (rows("SELECT * FROM plans ORDER BY name") as $p) {
        $body =
            field("name", "Όνομα", $p["name"], "text", true) .
            field(
                "monthly",
                "Μηνιαίο ποσό €",
                amount((int) $p["monthly_cents"]),
                "text",
                true,
            ) .
            field(
                "annual",
                "Ετήσιο ποσό €",
                amount((int) $p["annual_cents"]),
                "text",
                true,
            ) .
            check("active", "Διαθέσιμο για αγορά", (bool) $p["active"]);
        $fs = json_decode($p["features"], true);
        foreach (officeCatalog() as $k => $v) {
            $body .= check(
                "features[]",
                pageTitle($k),
                in_array($k, $fs, true),
                $k,
            );
        }
        $s .= box(
            $p["name"],
            can("plans.edit")
                ? form("plan-save", $body, $p["id"])
                : e($p["name"]),
        );
    }
    if (can("plans.edit")) {
        foreach (["sms", "ai"] as $k) {
            $v = setting("tariff_" . $k, "platform", []);
            $s .= box(
                "Πακέτο μονάδων " . strtoupper($k),
                form(
                    "tariff-save",
                    '<input type="hidden" name="kind" value="' .
                        $k .
                        '">' .
                        field(
                            "quantity",
                            "Μονάδες",
                            $v["quantity"] ?? "",
                            "number",
                            true,
                        ) .
                        field(
                            "amount",
                            "Ποσό €",
                            amount($v["amount_cents"] ?? null),
                            "text",
                            true,
                        ) .
                        check(
                            "enabled",
                            "Ενεργή αγορά",
                            (bool) ($v["enabled"] ?? false),
                        ),
                ),
            );
        }
    }
    return $s;
}
function usageView(): string
{
    $data = [];
    foreach (rows("SELECT id,name FROM offices ORDER BY name") as $o) {
        $data[] = [
            e($o["name"]),
            wallet($o["id"], "sms"),
            wallet($o["id"], "ai"),
        ];
    }
    return table(["Γραφείο", "Μονάδες SMS", "Μονάδες AI"], $data) .
        "<p>Τα υπόλοιπα προκύπτουν από εγγραφές ledger. Η κατανάλωση από πραγματικό πάροχο δεν έχει ενεργοποιηθεί σε αυτή την έκδοση.</p>";
}
function importsView(): string
{
    if(isset($_GET["report_id"]) && is_string($_GET["report_id"])) {
        if(!user()["folders_all"])throw new \DomainException("Απαιτείται πρόσβαση σε όλους τους φακέλους.");
        $report=importStatReport(officeId(),$_GET["report_id"]);
        if($report==="")throw new \DomainException("Δεν υπάρχει αποθηκευμένη αναφορά για αυτή την εισαγωγή.");
        return linkTo("← Ιστορικό εισαγωγών","imports").str_replace("<details>","<details open>",$report);
    }
    $s =
        importProgressPanel() .
        sourcePanel() . opsBridgeSummary(officeId()) .
        "<p>Χειροκίνητη εισαγωγή TALOS JSON v1 ή ZIP με ένα TALOS JSON. Για μεγάλα BlueByte backup χρησιμοποιήστε την πηγή Drive και τον worker. Δεν εκτελείται SQL από ανεβασμένο αρχείο.</p><p>" .
        linkTo("Πηγές και ρυθμίσεις συνδέσεων", "integrations") .
        "</p>";
    if (can("imports.run")) {
        $s .= importPresetPanel();
        $s .= box(
            "Προεπισκόπηση αρχείου",
            form(
                "import-preview",
                field("file", "TALOS JSON / ZIP έως 20 MB", "", "file", true),
                "",
                "Έλεγχος αρχείου",
                true,
            ),
        );
    }
    $rs = rows(
        "SELECT r.*,s.name source_name FROM import_runs r JOIN import_sources s ON s.id=r.source_id WHERE r.office_id=? ORDER BY r.created_at DESC,r.generated_at DESC,r.id DESC LIMIT 100",
        [officeId()],
    );
    $data = [];
    foreach ($rs as $r) {
        $report = json_decode($r["report"], true);
        $data[] = [
            e($r["source_name"]),
            e($r["generated_at"]),
            e(substr($r["file_hash"], 0, 12)),
            e(
                $report["customers"] .
                    " πελάτες / " .
                    $report["policies"] .
                    " συμβόλαια",
            ) .
            (isset($report["bluebyte"])
                ? "<p>" .
                    e(
                        "BlueByte: " .
                            ($report["bluebyte"]["history"]["counts"][
                                "policy"
                            ] ??
                                0) .
                            " πράξεις συμβολαίων / " .
                            ($report["bluebyte"]["history"]["counts"][
                                "endorsement"
                            ] ??
                                0) .
                            " αποθηκευμένες μεταβολές. Επιλογή " .
                            $report["bluebyte"]["selection"]["selected"] .
                            " από " .
                            $report["bluebyte"]["source_totals"]["customers"] .
                            " καρτέλες.",
                    ) .
                    "</p>" . blueByteMoneyWarnings($report["bluebyte"])
                : "") .
            (!empty($report["warnings"])
                ? "<details><summary>Παρατηρήσεις ελέγχου</summary><ul>" .
                    implode(
                        "",
                        array_map(
                            fn($w) => "<li>" . e($w) . "</li>",
                            $report["warnings"],
                        ),
                    ) .
                    "</ul></details>"
                : ""),
            badge($r["status"]) .
            (!empty($report["summary"])
                ? "<p>" .
                    e(
                        "Πελάτες: " .
                            $report["summary"]["customers_new"] .
                            " νέοι / " .
                            $report["summary"]["customers_updated"] .
                            " ενημερωμένοι / " .
                            $report["summary"]["customers_unchanged"] .
                            " χωρίς αλλαγές. Συμβόλαια: " .
                            $report["summary"]["policies_new"] .
                            " νέα / " .
                            $report["summary"]["policies_updated"] .
                            " ενημερωμένα / " .
                            $report["summary"]["policies_unchanged"] .
                            " χωρίς αλλαγές.",
                    ) .
                    "</p>"
                : ""),
            (wfReady() && one("SELECT id FROM wf_import_snapshots WHERE office_id=? AND id=?",[officeId(),$r["id"]]) ? linkTo("Στατιστικά και συμφωνία","imports",["report_id"=>$r["id"]]) : "") . (($r["status"] === "ready" && can("imports.run"))
                ? form(
                    "import-apply",
                    "<p>Οι εγγραφές που απουσιάζουν δεν διαγράφονται.</p>",
                    $r["id"],
                    "Εφαρμογή ελεγμένης εισαγωγής",
                )
                : ""),
        ];
    }
    return $s .
        table(
            [
                "Πηγή",
                "Έκδοση δεδομένων",
                "SHA-256",
                "Περιεχόμενο",
                "Κατάσταση",
                "Ενέργεια",
            ],
            $data,
        ) .
        "<p>Το checkpoint προχωρά μόνο μετά την επιτυχή συναλλαγή. Σημειώσεις, αποδοχές, προμήθειες και προσβάσεις διατηρούνται.</p>";
}
function organizeView(string $page): string
{
    if ($page === "products") {
        $rs = rows("SELECT * FROM products WHERE office_id=? ORDER BY name", [
            officeId(),
        ]);
        $data = array_map(
            fn($r) => [
                e($r["name"]),
                e($r["insurer"]),
                e($r["branch"]),
                nl2br(e($r["description"])),
            ],
            $rs,
        );
        $s = table(
            ["Προϊόν", "Ασφαλιστική", "Κλάδος", "Περιγραφή / σύγκριση"],
            $data,
        );
        if (can("products.edit")) {
            $s .= box(
                "Νέο προϊόν",
                form(
                    "product-save",
                    field("name", "Προϊόν", "", "text", true) .
                        field("insurer", "Ασφαλιστική") .
                        field("branch", "Κλάδος") .
                        field(
                            "description",
                            "Καλύψεις / περιορισμοί / τεκμηρίωση",
                            "",
                            "textarea",
                        ),
                ),
            );
        }
        return $s;
    }
    [$cl, $args] = customerClause();
    $data = [];
    foreach (
        rows(
            "SELECT * FROM needs WHERE office_id=?" . $cl . " ORDER BY due_on",
            [officeId(), ...$args],
        )
        as $r
    ) {
        $data[] = [
            e(customerOptions()[$r["customer_id"]] ?? ""),
            nl2br(e($r["finding"])),
            e($r["next_action"]),
            e(uiDate($r["due_on"])),
            badge($r["status"]),
        ];
    }
    $s = table(
        [
            "Πελάτης",
            "Διαπιστώσεις",
            "Επόμενη ενέργεια",
            "Προθεσμία",
            "Κατάσταση",
        ],
        $data,
    );
    if (can("needs.edit")) {
        $s .= box(
            "Καταγραφή ανάγκης",
            form(
                "needs-save",
                select("customer_id", "Πελάτης", customerOptions()) .
                    field("finding", "Διαπιστώσεις", "", "textarea", true) .
                    field("next_action", "Επόμενη ενέργεια") .
                    field("due_on", "Προθεσμία", "", "date"),
            ),
        );
    }
    return $s;
}
function requestsView(): string
{
    return operationsRequestsView();

    [$cl, $args] = customerClause();
    $s = "";
    foreach (
        rows(
            "SELECT * FROM requests WHERE office_id=?" .
                $cl .
                " ORDER BY created_at DESC",
            [officeId(), ...$args],
        )
        as $r
    ) {
        $body =
            "<p>" .
            nl2br(e($r["body"])) .
            "</p><p>" .
            badge($r["status"]) .
            "</p>";
        if ($r["reply"]) {
            $body .= "<blockquote>" . nl2br(e($r["reply"])) . "</blockquote>";
        }
        if (!isPortal() && can("requests.reply")) {
            $body .= form(
                "request-reply",
                field("reply", "Απάντηση", $r["reply"] ?? "", "textarea", true),
                $r["id"],
            );
        }
        $s .= box($r["topic"], $body);
    }
    if (isPortal()) {
        $s .= box(
            "Νέο αίτημα",
            form(
                "request-create",
                field("topic", "Θέμα", "", "text", true) .
                    field("body", "Μήνυμα", "", "textarea", true),
                "",
                "Υποβολή",
            ),
        );
    }
    return $s ?: "<p>Δεν υπάρχουν αιτήματα.</p>";
}
function mailView(): string
{
    $platform = isPlatform();
    $send = $platform ? can("jobs.run") : can("mail.send");
    $rs = $platform
        ? rows(
            "SELECT id,office_id,recipient,subject,status,attempts,last_error,created_at,sent_at FROM outbox ORDER BY created_at DESC LIMIT 200",
        )
        : rows(
            "SELECT id,office_id,recipient,subject,status,attempts,last_error,created_at,sent_at FROM outbox WHERE office_id=? ORDER BY created_at DESC LIMIT 200",
            [officeId()],
        );
    $data = [];
    foreach ($rs as $r) {
        $actions = "";
        if (
            $send &&
            in_array($r["status"], ["queued", "blocked", "failed"], true)
        ) {
            $actions = form(
                "mail-dispatch",
                "",
                $r["id"],
                "Επανέλεγχος και αποστολή",
            );
        }
        if ($send && in_array($r["status"], ["unknown", "sending"], true)) {
            $actions =
                "<details><summary>Συμφωνία με logs mail server</summary>" .
                form(
                    "mail-reconcile",
                    field("reason", "Αποτέλεσμα ελέγχου", "", "text", true) .
                        check(
                            "confirmed_not_accepted",
                            "Επιβεβαιώνω από τα logs ότι ΔΕΝ έγινε αποδοχή",
                        ),
                    $r["id"],
                    "Επαναφορά στην ουρά χωρίς αποστολή",
                ) .
                "</details>";
        }
        $data[] = [
            e($r["recipient"]),
            e($r["subject"]),
            badge($r["status"]),
            (int) $r["attempts"],
            e($r["last_error"]),
            e(uiDateTime($r["created_at"])),
            e(uiDateTime($r["sent_at"])),
            $actions,
        ];
    }
    $c = mailConfig($platform ? "platform" : officeId());
    $s = box(
        "Κατάσταση αποστολής",
        "<p>Τρόπος αποστολής: <strong>" .
            e($c["transport"]) .
            "</strong> · Περιβάλλον: " .
            e(config()["environment"]) .
            "</p><p>Οι προσκλήσεις επιχειρούν άμεση αποστολή. Τα υπόλοιπα μηνύματα εκτελούνται από την ουρά ή τον worker.</p>" .
            linkTo("Ρυθμίσεις mail server", "settings", ["tab" => "email"]) .
            ($send
                ? form("mail-run", "", "", "Εκτέλεση ουράς τώρα (έως 10)")
                : "") .
            '<p class="muted">Αποδοχή από SMTP δεν σημαίνει βεβαιωμένη παράδοση στο inbox. Αβέβαια αποτελέσματα δεν επαναστέλλονται αυτόματα.</p>',
    );
    $s .= table(
        [
            "Παραλήπτης",
            "Θέμα",
            "Κατάσταση",
            "Προσπάθειες",
            "Αποτέλεσμα / εμπόδιο",
            "Καταχώριση",
            "Αποδοχή server",
            "Ενέργεια",
        ],
        $data,
    );
    if (!$platform && can("mail.prepare")) {
        $s .= box(
            "Νέο μήνυμα",
            form(
                "mail-create",
                select("customer_id", "Πελάτης", customerOptions()) .
                    select("purpose", "Σκοπός", [
                        "service" => "Εξυπηρέτηση συμβολαίου",
                        "marketing" => "Προωθητική επικοινωνία",
                    ]) .
                    field("subject", "Θέμα", "", "text", true) .
                    field("body", "Μήνυμα", "", "textarea", true),
                "",
                "Προσθήκη στην ουρά",
            ),
        );
    }
    return $s;
}
function settingsView(): string
{
    return settingsPanel();
}
function integrationsView(): string
{
    $v = setting(
        "integration_preferences",
        user()["office_id"] ?? "platform",
        [],
    );
    $s = table(
        ["Σύνδεση", "Κατάσταση"],
        [
            [
                "Email",
                "SMTP με πιστοποίηση ή server MTA. Ρυθμίσεις από το πάνελ Mail server.",
            ],
            ["OpenAI", "Δεν έχει ενεργοποιηθεί adapter ή κατανάλωση μονάδων"],
            [
                "SMS συνεργάτη",
                "Απαιτείται το πραγματικό συμβόλαιο API και αναφορές παράδοσης",
            ],
            [
                "Online πληρωμές",
                "Δεν έχει συνδεθεί πάροχος· υποστηρίζεται επιβεβαίωση τραπεζικής είσπραξης",
            ],
            [
                "SQL / ZIP / Bluebyte",
                "BlueByte backup με ξεχωριστό SQL worker ή γενική εισαγωγή CSV/XML μέσω ενεργοποιημένης γέφυρας.",
            ],
            [
                "WordPress",
                "Ξεχωριστή σύνδεση ανά γραφείο, έγκριση πλατφόρμας και WordPress Application Password. Η δοκιμή ελέγχει την ταυτότητα API, όχι συγχρονισμό πελατολογίου.",
            ],
        ],
    );
    if (isPlatform()) {
        return commerceAdminPanel() . bridgeAdminPanel() . wordpressAdminPanel() . $s;
    }
    $s = bridgeOfficePanel() . wordpressOfficePanel() . $s;
    if (can("integrations.edit")) {
        $s .= box(
            "Προτιμήσεις πηγών",
            "<p>" .
                linkTo("Άνοιγμα διαχείρισης πηγής Google Drive", "imports") .
                '</p><div class="tl-warningbox" role="status"><strong>Η ενεργή πηγή Drive ρυθμίζεται στις «Εισαγωγές & συγχρονισμοί».</strong><p>Το παρακάτω πεδίο κρατά σημείωση συνδέσμου. Για σύνδεση ιδιωτικού φακέλου, έλεγχο και προγραμματισμένη λήψη ανοίξτε τη διαχείριση εισαγωγών.</p></div>' .
                form(
                    "integration-save",
                    field(
                        "wordpress_url",
                        "URL WordPress",
                        $v["wordpress_url"] ?? "",
                        "url",
                    ) .
                        field(
                            "source_url",
                            "Σύνδεσμος αρχείου ή φακέλου · καταγραφή μόνο",
                            $v["source_url"] ?? "",
                            "url",
                        ),
                ),
        );
    }
    return $s;
}
function auditView(): string
{
    if(!isPlatform())return operationsAuditView();
    $rs = isPlatform()
        ? rows(
            "SELECT a.*,u.name actor_name FROM audit_log a LEFT JOIN users u ON u.id=a.actor_id WHERE a.office_id IS NULL ORDER BY a.id DESC LIMIT 500",
        )
        : rows(
            "SELECT a.*,u.name actor_name FROM audit_log a LEFT JOIN users u ON u.id=a.actor_id WHERE a.office_id=? ORDER BY a.id DESC LIMIT 500",
            [officeId()],
        );
    return table(
        ["Ώρα", "Χρήστης", "Ενέργεια", "Αναγνωριστικό", "Λεπτομέρειες"],
        array_map(
            fn($r) => [
                e(uiDateTime($r["created_at"])),
                e($r["actor_name"]),
                e($r["action"]),
                e($r["entity_id"]),
                e($r["details"]),
            ],
            $rs,
        ),
    );
}
function announcementsView(): string
{
    $data = array_map(
        fn($r) => [
            e($r["title"]),
            nl2br(e($r["body"])),
            e($r["published"] ? "Δημοσιευμένο" : "Πρόχειρο"),
            e(uiDate($r["expires_on"])),
        ],
        rows("SELECT * FROM announcements ORDER BY created_at DESC"),
    );
    $s = table(["Τίτλος", "Κείμενο", "Κατάσταση", "Λήξη"], $data);
    if (can("announcements.edit")) {
        $s .= box(
            "Νέα ανακοίνωση",
            form(
                "announcement-save",
                field("title", "Τίτλος", "", "text", true) .
                    field("body", "Κείμενο", "", "textarea", true) .
                    field("expires_on", "Λήξη", "", "date") .
                    check("published", "Δημοσίευση στα γραφεία"),
            ),
        );
    }
    return $s;
}
function profileView(): string
{
    $c = scoped("customers", user()["customer_id"]);
    return box(
        $c["name"],
        "<p>" .
            e($c["email"]) .
            "</p>" .
            form(
                "profile-save",
                select(
                    "channel",
                    "Προτιμώμενη επικοινωνία",
                    ["email" => "Email", "phone" => "Τηλέφωνο", "sms" => "SMS"],
                    $c["channel"],
                ) .
                    check(
                        "consent",
                        "Αποδοχή προωθητικής επικοινωνίας",
                        (bool) $c["communication_consent"],
                    ),
            ),
    ) . "<p>Για αλλαγή στοιχείων επικοινωνίας στείλτε αίτημα στο γραφείο.</p>";
}
function acceptancesView(): string
{
    $v = setting("identity", officeId(), []);
    if (empty($v["terms"]) || empty($v["terms_version"])) {
        return "<p>Το γραφείο δεν έχει δημοσιεύσει ενημέρωση.</p>";
    }
    $accepted = one(
        "SELECT * FROM acceptances WHERE customer_id=? AND document_key=? AND version=?",
        [user()["customer_id"], "office_information", $v["terms_version"]],
    );
    return box(
        "Ενημέρωση · " . e($v["terms_version"]),
        "<p>" .
            nl2br(e($v["terms"])) .
            "</p>" .
            ($accepted
                ? "<p>Επιβεβαιώθηκε παραλαβή: " .
                    e(uiDateTime($accepted["accepted_at"])) .
                    "</p>"
                : form(
                    "acceptance-save",
                    "",
                    "",
                    "Επιβεβαίωση παραλαβής ενημέρωσης",
                )),
    ) .
        '<p class="muted">Η επιβεβαίωση παραλαβής ενημέρωσης καταγράφεται ανά έκδοση. Δεν αποτελεί ηλεκτρονική υπογραφή ασφαλιστικού συμβολαίου.</p>';
}
function backupsView(): string
{
    return box(
        "Αντίγραφα εγκατάστασης",
        "<p>Δημιουργία και έλεγχος από το CLI: <code>php bin/console.php backup</code> και <code>php bin/console.php verify-backup PATH</code>.</p><p>Περιλαμβάνονται δεδομένα και ιδιωτικά αρχεία. Το config/local.php φυλάσσεται χωριστά. Η επαναφορά staging απαιτεί ταυτοποίηση εγκατάστασης. Η επαναφορά παραγωγής γίνεται με το runbook συντήρησης.</p><p>Προγραμματίστε την εντολή backup στο Plesk και αντιγραφή σε χωριστό προορισμό.</p>",
    );
}
function releasesView(): string
{
    return box(
        "Κλειδωμένη έκδοση",
        "<p>Τρέχουσα έκδοση: " .
            e(VERSION) .
            "</p><p>Το πακέτο συνοδεύεται από MANIFEST.sha256. Το CLI verify-release ελέγχει όλα τα αρχεία πριν από αναβάθμιση. Δοκιμάζουμε το ίδιο πακέτο στο staging και έπειτα το προωθούμε στο live.</p>",
    ) .
        table(
            ["Migration", "Αποτύπωμα", "Εφαρμογή"],
            array_map(
                fn($r) => [
                    e($r["version"]),
                    e($r["checksum"]),
                    e($r["applied_at"]),
                ],
                rows("SELECT * FROM schema_migrations ORDER BY version"),
            ),
        );
}
