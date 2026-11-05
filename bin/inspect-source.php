#!/usr/bin/env php
<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit();
}
require __DIR__ . "/../app/bootstrap.php";
try {
    if (empty($argv[1])) {
        throw new DomainException(
            "Usage: php bin/inspect-source.php /private/path/backup.bck",
        );
    }
    echo json_encode(
        Talos\inspectBlueByte($argv[1]),
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE,
    ) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(
        STDERR,
        $e instanceof DomainException
            ? $e->getMessage() . PHP_EOL
            : "Backup inspection failed.\n",
    );
    exit(1);
}

