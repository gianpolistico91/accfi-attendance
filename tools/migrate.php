<?php
require dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/migrate.php';

try {
    $log = run_migration();
    foreach ($log as $line) {
        echo $line, PHP_EOL;
    }
    echo "Migration finished.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
