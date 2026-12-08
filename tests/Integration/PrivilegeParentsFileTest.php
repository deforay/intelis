<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\PrivilegeParents;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Every entry in sys/privileges/parents.json can be used: its pages exist in
 * a fresh database, each parent is in its child's resource, and no two
 * privileges end up each other's parents. update-privileges.php skips an
 * entry that fails this, so a bad entry would silently do nothing.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PrivilegeParentsFileTest extends TestCase
{
    private const DATABASE = 'intelis_privilege_parents_file_test';

    protected function tearDown(): void
    {
        LegacyAppHarness::shutdown();
    }

    public function testEveryEntryInTheFileCanBeUsed(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['privileges', 'resources']);
        LegacyAppHarness::seedDefaults('resources');
        LegacyAppHarness::seedDefaults('privileges');
        $rows = $db->rawQuery("SELECT privilege_id, resource_id, privilege_name, display_name FROM privileges
                               ORDER BY display_order IS NULL, display_order, privilege_id");
        self::assertNotEmpty($rows);

        $exceptions = PrivilegeParents::load(PrivilegeParents::defaultFile());
        self::assertNotEmpty($exceptions);
        self::assertSame([], PrivilegeParents::problems($rows, $exceptions));
    }
}
