<?php

require __DIR__.'/../vendor/autoload.php';

// Migrate the test database ONCE per run, as the table owner (the app role cannot run DDL).
if (! getenv('SKIP_TEST_MIGRATE')) {
    $php = escapeshellarg(PHP_BINARY);
    $artisan = escapeshellarg(__DIR__.'/../artisan');
    exec("{$php} {$artisan} migrate:fresh --database=pgsql_owner --env=testing --force 2>&1", $out, $code);
    if ($code !== 0) {
        fwrite(STDERR, "Test migration failed:\n".implode("\n", $out)."\n");
        exit(1);
    }
}
