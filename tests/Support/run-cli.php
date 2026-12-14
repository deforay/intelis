<?php

/**
 * Runs one bin/ script for LegacyAppHarness::runCliInProcess().
 *
 * The script's own arguments are this process's arguments, so getopt() and
 * $argv see them as a served run would. The database the test booted comes in
 * INTELIS_CLI_TEST_DB, the script in INTELIS_CLI_TEST_SCRIPT and the config in
 * INTELIS_CLI_TEST_CONFIG, as JSON.
 *
 * A bin script loads the app's bootstrap.php, which reads configs/ and writes
 * under var/. This runs a copy of the script without that one line, after the
 * test bootstrap and the test database are in place.
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use Tests\Support\LegacyAppHarness;

require dirname(__DIR__) . '/bootstrap.php';

$database = (string) getenv('INTELIS_CLI_TEST_DB');
$script = (string) realpath((string) getenv('INTELIS_CLI_TEST_SCRIPT'));
$config = (array) json_decode((string) (getenv('INTELIS_CLI_TEST_CONFIG') ?: '{}'), true, flags: JSON_THROW_ON_ERROR);
if ($database === '' || $script === '') {
    fwrite(STDERR, "run-cli.php: no database or script given\n");
    exit(1);
}

// What bootstrap.php defines and the test bootstrap does not
foreach (
    [
        'BIN_PATH' => ROOT_PATH . '/bin',
        'CONFIG_PATH' => VAR_PATH . '/configs',
        'BACKUP_PATH' => VAR_PATH . '/backups',
        'UPLOAD_PATH' => VAR_PATH . '/uploads',
        'LOG_LEVEL' => 'INFO',
        'APPLICATION_ENV' => 'testing',
    ] as $name => $value
) {
    defined($name) || define($name, $value);
}
defined('SYSTEM_CONFIG') || define('SYSTEM_CONFIG', $config + ['database' => ['db' => $database]]);

LegacyAppHarness::attach($database, $config);
// Old scripts read $db from bootstrap.php
$db = ContainerRegistry::get(DatabaseService::class);

$source = (string) file_get_contents($script);
$source = (string) preg_replace('/^#!.*\n/', '', $source);
$source = (string) preg_replace(
    "~^\\s*require(_once)?\\s+__DIR__\\s*\\.\\s*(['\"])/(\\.\\./)+bootstrap\\.php\\2\\s*;~m",
    '',
    $source,
    1,
    $removed
);
if ($removed !== 1) {
    fwrite(STDERR, "run-cli.php: $script does not load bootstrap.php as expected\n");
    exit(1);
}
$source = str_replace(
    ['__DIR__', '__FILE__'],
    [var_export(dirname($script), true), var_export($script, true)],
    $source
);

$copy = VAR_PATH . '/cli-' . getmypid() . '-' . basename($script);
file_put_contents($copy, $source);
register_shutdown_function(static fn() => @unlink($copy));

require $copy;
