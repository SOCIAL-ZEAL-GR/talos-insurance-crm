<?php
declare(strict_types=1);
require __DIR__ . "/../app/bootstrap.php";
use function Talos\{
    initWeb,
    config,
    e,
    checkCsrf,
    input,
    login,
    activate,
    redirect,
    flash,
    currentUser,
    user,
    action,
    download,
    renderPage,
};
if (!is_file(__DIR__ . "/../config/local.php")) {
    header("Location: install.php");
    exit();
}
try {
    initWeb();
    $page = (string) ($_GET["page"] ?? "overview");
    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        checkCsrf();
        $a = input("action", 80);
        if ($a === "login") {
            if (login(input("email", 190), input("password", 200))) {
                redirect();
            }
            flash("Ελέγξτε email και κωδικό.");
            redirect("login");
        }
        if ($a === "activate") {
            activate(input("token", 64), input("password", 200));
            flash("Ο κωδικός ορίστηκε. Συνδεθείτε με το email σας.");
            redirect("login");
        }
        user();
        if ($a === "logout") {
            $_SESSION = [];
            session_destroy();
            redirect("login");
        }
        if ($a === "assistant-ask") { Talos\assistantEndpoint(); }
        action($a);
        exit();
    }
    if (in_array($page, ["login", "activate"], true)) {
        Talos\authView($page);
        exit();
    }
    user();
    if ($page === "bridge-progress") {
        Talos\importProgressEndpoint(true);
    }
    if ($page === "bridge-schema") {
        Talos\bridgeAdminSchema();
    }
    if ($page === "import-schema") {
        Talos\sourceSchemaDownload();
    }
    if ($page === "import-progress") {
        Talos\importProgressEndpoint();
    }
    if ($page === "download") {
        download((string) ($_GET["id"] ?? ""));
    }
    if ($page === "policy-export") { Talos\exportPoliciesCsv(); }
    renderPage($page);
} catch (Throwable $ex) {
    $id = bin2hex(random_bytes(5));
    error_log("TALOS " . $id . " " . get_class($ex) . ": " . $ex->getMessage());
    $msg =
        $ex instanceof DomainException
            ? $ex->getMessage()
            : "Η ενέργεια δεν ολοκληρώθηκε. Κωδικός ελέγχου: " . $id;
    if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "assistant-ask") {
        http_response_code($ex instanceof DomainException ? 400 : 500);
        header("Content-Type: application/json; charset=utf-8");
        header("Cache-Control: private, no-store");
        echo json_encode(["handled"=>true,"text"=>$msg,"links"=>[]], JSON_UNESCAPED_UNICODE);
        exit();
    }
    if (
        $_SERVER["REQUEST_METHOD"] === "POST" &&
        session_status() === PHP_SESSION_ACTIVE
    ) {
        if (
            str_starts_with((string) ($_POST["action"] ?? ""), "bridge-") &&
            currentUser() &&
            Talos\isPlatform() &&
            Talos\can("integrations.view")
        ) {
            Talos\bridgeFeedbackFinish(
                (string) ($_POST["office_id"] ?? ""),
                $msg,
                "failed",
            );
        }
        if (Talos\mailFeedbackRequest()) {
            http_response_code($ex instanceof DomainException ? 400 : 500);
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(
                ["status" => "error", "message" => $msg],
                JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
            exit();
        }
        if (
            in_array(
                (string) ($_POST["action"] ?? ""),
                ["mail-test", "mail-settings-save"],
                true,
            ) &&
            currentUser() &&
            Talos\can("settings.view")
        ) {
            Talos\mailFeedbackFinish(
                $_POST["action"] === "mail-test" ? "test" : "save",
                ["status" => "error", "message" => $msg],
            );
        }
        flash($msg);
        redirect(currentUser() ? "overview" : "login");
    }
    http_response_code($ex instanceof DomainException ? 403 : 500);
    echo '<!doctype html><meta charset="utf-8"><title>TALOS</title><p>' .
        e($msg) .
        '</p><a href="index.php">Επιστροφή</a>';
}
