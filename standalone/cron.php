<?php

/**
 * Checks the prices that are due, and installs updates if that is turned on. Run it every 15 minutes, either as
 * "php cron.php" or by opening cron.php?key=... (see Settings in the admin).
 */

declare(strict_types=1);

require __DIR__ . '/lib/bootstrap.php';

$app = App::boot();
$cli = PHP_SAPI === 'cli';
if (!$cli) {
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    $key = $_GET['key'] ?? '';
    $expected = $app->engine->settings->get('cron_key');
    if (!is_string($key) || $expected === '' || !hash_equals($expected, $key)) {
        http_response_code(403);
        exit("Wrong key.\n");
    }
}

$result = $app->engine->checker->checkDue($cli ? 240 : 20);
echo $result->summary(), "\n";
$app->engine->updates->refreshIfDue();
// Last, because it replaces the files this is running from.
$update = (new Updater($app))->runAutomatic();
echo $update === '' ? '' : "$update\n";
exit($cli && $result->errors !== [] ? 1 : 0);
