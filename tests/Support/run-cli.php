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
        // A test may hand a script its own bin folder, for jobs it runs
        'BIN_PATH' => getenv('INTELIS_CLI_TEST_BIN_PATH') ?: ROOT_PATH . '/bin',
        // A test may hand a script a configs folder, such as one with config.interop.php.
        // Otherwise the script gets one of its own, below.
        'CONFIG_PATH' => getenv('INTELIS_CLI_TEST_CONFIG_PATH') ?: VAR_PATH . '/cli-configs-' . getmypid(),
        'BACKUP_PATH' => VAR_PATH . '/backups',
        'UPLOAD_PATH' => VAR_PATH . '/uploads',
        'LOG_LEVEL' => 'INFO',
        'APPLICATION_ENV' => 'testing',
        // Empty, so a script never runs a real tool such as db-tools on real folders.
        // A test may hand a script stand-ins: LegacyAppHarness::vendorBinStubs().
        'VENDOR_BIN' => getenv('INTELIS_CLI_TEST_VENDOR_BIN') ?: VAR_PATH . '/vendor-bin',
    ] as $name => $value
) {
    defined($name) || define($name, $value);
}
defined('SYSTEM_CONFIG') || define('SYSTEM_CONFIG', $config + ['database' => ['db' => $database]]);

// The config file ConfigService reads and writes (CONFIG_PATH/config.testing.php)
// holds the config the script runs with, and a script that changes it, such as
// switch-mode, never changes the repository's configs/.
if (getenv('INTELIS_CLI_TEST_CONFIG_PATH') === false || getenv('INTELIS_CLI_TEST_CONFIG_PATH') === '') {
    @mkdir(CONFIG_PATH, 0777, true);
    file_put_contents(CONFIG_PATH . '/config.testing.php', '<?php return ' . var_export(SYSTEM_CONFIG, true) . ';');
    register_shutdown_function(static function (): void {
        foreach (glob(CONFIG_PATH . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(CONFIG_PATH);
    });
}

LegacyAppHarness::attach($database, $config);
// Old scripts read $db from bootstrap.php
$db = ContainerRegistry::get(DatabaseService::class);

$source = (string) file_get_contents($script);
$source = (string) preg_replace('/^#!.*\n/', '', $source);
$source = (string) preg_replace(
    "~^\\s*require(_once)?\\s*\\(?\\s*__DIR__\\s*\\.\\s*(['\"])/(\\.\\./)+bootstrap\\.php\\2\\s*\\)?\\s*;~m",
    '',
    $source,
    1,
    $removed
);
if ($removed !== 1) {
    fwrite(STDERR, "run-cli.php: $script does not load bootstrap.php as expected\n");
    exit(1);
}
// A script that forks runs its real file again, with the real bootstrap, against
// the configured database and folders. Only its --child or --foreground run,
// which does not fork, stays here.
if (
    str_contains($source, 'forkToBackground(')
    && !in_array('--child', $argv, true)
    && !in_array('--foreground', $argv, true)
) {
    fwrite(STDERR, "run-cli.php: $script forks into the background. Pass --child or --foreground to run it here.\n");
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
