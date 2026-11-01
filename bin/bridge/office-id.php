<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") {
    exit(1);
}
require __DIR__ . "/../../app/bootstrap.php";
$name = $argv[1] ?? "";
$rows = Talos\rows("SELECT id FROM offices WHERE name=?", [$name]);
if (count($rows) !== 1) {
    fwrite(STDERR, "Expected exactly one office with that name.\n");
    exit(1);
}
echo $rows[0]["id"];
