<?php

/**
 * Replaces the instance row in a test database, in a process of its own, for a
 * test that needs the replace to wait on a lock its own process holds.
 *
 * Usage: php replace-instance.php <database> <instance id> <lab id>
 * Prints its MySQL connection id on a line of its own before the replace starts,
 * so the test can watch for this connection's wait and no other. Then prints the
 * token the replace kept.
 * Exits 0 when the replace committed, 1 with the error on stderr when it did not.
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects

use App\Registries\ContainerRegistry;
use App\Services\STS\LabConnectService;
use Tests\Support\LegacyAppHarness;

require dirname(__DIR__) . '/bootstrap.php';

[, $database, $instanceId, $labId] = $argv + [null, '', '', ''];
try {
    LegacyAppHarness::attach((string) $database);
    fwrite(STDOUT, LegacyAppHarness::db()->rawQueryValue('SELECT CONNECTION_ID() LIMIT 1') . PHP_EOL);
    fwrite(STDOUT, ContainerRegistry::get(LabConnectService::class)->replaceInstance(
        ['vlsm_instance_id' => (string) $instanceId],
        (string) $labId
    ));
} catch (Throwable $e) {
    fwrite(STDERR, $e::class . ': ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
exit(0);
