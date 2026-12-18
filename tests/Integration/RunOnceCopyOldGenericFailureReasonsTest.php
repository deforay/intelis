<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * run-once/copy-old-generic-failure-reasons.php fills each Custom Tests
 * failure reason's name and status from failure_reason and status, each
 * where it is empty, and keeps what was entered since. A table without the
 * old columns is left as it is.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RunOnceCopyOldGenericFailureReasonsTest extends TestCase
{
    private const DATABASE = 'intelis_copy_old_failure_reasons';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 's_run_once_scripts_log',
            'r_generic_test_failure_reasons',
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testEachEmptyColumnIsFilledOnItsOwn(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('ALTER TABLE r_generic_test_failure_reasons ADD COLUMN failure_reason varchar(256) NULL');
        $db->rawQuery('ALTER TABLE r_generic_test_failure_reasons ADD COLUMN status varchar(256) NULL');
        $db->rawQuery(
            "INSERT INTO r_generic_test_failure_reasons
                (test_failure_reason_id, test_failure_reason_code, failure_reason, status,
                 test_failure_reason, test_failure_reason_status)
             VALUES (1, 'a', 'Both empty', 'active', NULL, NULL),
                    (2, 'b', 'Old name', 'inactive', 'Entered', ''),
                    (3, 'c', 'Only name empty', 'inactive', ' ', 'active'),
                    (4, 'd', '  ', NULL, NULL, NULL),
                    (5, 'e', 'Old', 'inactive', 'Entered', 'active')"
        );

        $this->runScript();

        self::assertSame(
            [
                1 => ['Both empty', 'active'],
                2 => ['Entered', 'inactive'],
                3 => ['Only name empty', 'active'],
                4 => [null, null],
                5 => ['Entered', 'active'],
            ],
            $this->reasons()
        );
    }

    public function testATableWithoutTheOldColumnsIsLeftAlone(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO r_generic_test_failure_reasons
                (test_failure_reason_id, test_failure_reason_code, test_failure_reason, test_failure_reason_status)
             VALUES (1, 'a', NULL, 'active'), (2, 'b', 'Reason', NULL)"
        );

        $this->runScript();

        self::assertSame([1 => [null, 'active'], 2 => ['Reason', null]], $this->reasons());
    }

    private function runScript(): void
    {
        $run = LegacyAppHarness::runCliInProcess('run-once/copy-old-generic-failure-reasons.php');
        self::assertSame(0, $run['exit'], $run['output']);
    }

    /** @return array<int, array{?string, ?string}> */
    private function reasons(): array
    {
        $rows = [];
        foreach (
            LegacyAppHarness::db()->rawQuery(
                'SELECT test_failure_reason_id, test_failure_reason, test_failure_reason_status
                   FROM r_generic_test_failure_reasons ORDER BY test_failure_reason_id'
            ) as $row
        ) {
            $rows[(int) $row['test_failure_reason_id']] = [
                $row['test_failure_reason'], $row['test_failure_reason_status'],
            ];
        }
        return $rows;
    }
}
