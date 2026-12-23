<?php

/**
 * Saves an STS token in a test database, in a process of its own, for a test
 * that needs a save to wait on a lock its own process holds.
 *
 * Usage: php save-sts-token.php <database> <token>
 * Prints its MySQL connection id on a line of its own before the save starts, so
 * the test can watch for this connection's wait and no other.
 * Exits 0 when the save committed, 1 with the error on stderr when it did not.
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;
use Tests\Support\LegacyAppHarness;

require dirname(__DIR__) . '/bootstrap.php';

[, $database, $token] = $argv + [null, '', ''];
try {
    LegacyAppHarness::attach((string) $database);
    fwrite(STDOUT, LegacyAppHarness::db()->rawQueryValue('SELECT CONNECTION_ID() LIMIT 1') . PHP_EOL);
    ContainerRegistry::get(LabConnectService::class)->saveToken((string) $token);
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
exit(0);
