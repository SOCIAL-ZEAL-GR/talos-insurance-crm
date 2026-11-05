#!/usr/bin/env php
<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit();
}
ini_set("memory_limit", "2G");
require __DIR__ . "/../app/bootstrap.php";
try {
    $files = Talos\runScheduledFileImports();
    $result = Talos\runScheduledSources(array_keys($files));
    foreach ($files as $oid => $status) {
        $result["files:" . $oid] = $status;
    }
    if (Talos\wfReady()) $result["workflow"] = Talos\wfWorker();
    echo json_encode(
        $result,
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT,
    ) . PHP_EOL;
    if (array_intersect(array_filter(array_values($result), "is_string"), ["failed", "busy_or_failed"])) {
        exit(1);
    }
} catch (Throwable $e) {
    fwrite(
        STDERR,
        "TALOS source worker could not complete. Check private configuration and scheduler.\n",
    );
    exit(1);
}

