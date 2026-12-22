<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const COUNTRY\DRC;
use const COUNTRY\RWANDA;

/**
 * run-once/recalculate-infant-ages-at-collection.php counts the infant's age on the
 * EID requests of one country form to the day of collection.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RunOnceInfantAgesTest extends TestCase
{
    private const SCRIPT = 'run-once/recalculate-infant-ages-at-collection.php';

    /** Each request: birth, collection, then the age stored in months, weeks and days. */
    private const REQUESTS = [
        1 => ['2026-01-15', '2026-03-14 23:00:00', 9, 40, 280],
        2 => ['2026-01-15', '2026-03-15 01:00:00', 9, null, null],
        3 => ['2026-03-01', '2026-03-11 10:00:00', 0, 0, 0],
        4 => ['2026-01-15', '2026-03-15 10:00:00', 2, 8, 59],
        5 => [null, '2026-03-15 10:00:00', 7, 30, 210],
        6 => ['2026-04-01', '2026-03-15 10:00:00', 7, 30, 210],
        7 => ['2026-01-15', '0000-00-00 00:00:00', 7, 30, 210],
        8 => ['0000-00-00', '2026-03-15 10:00:00', 7, 30, 210],
        9 => ['2026-01-00', '2026-03-15 10:00:00', 7, 30, 210],
        10 => ['2026-01-15', '2026-03-00 10:00:00', 7, 30, 210],
    ];

    private const CORRECTED = [1 => [1, 8, 58], 2 => [2, null, null], 3 => [0, 1, 10]];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        self::removeFile();
        $db = LegacyAppHarness::boot(TestRun::database('intelis_infant_ages'), [
            's_vlsm_instance', 'system_config', 'global_config', 's_run_once_scripts_log', 'form_eid',
            'r_sample_status',
        ]);
        LegacyAppHarness::seedDefaults('global_config');
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Registered')");
        $db->rawQuery("SET SESSION sql_mode = ''");
        foreach (self::REQUESTS as $id => [$born, $collected, $months, $weeks, $days]) {
            $db->insert('form_eid', [
                'eid_id' => $id, 'unique_id' => "u-$id", 'vlsm_instance_id' => 'test', 'facility_id' => 1,
                'result_status' => 6, 'child_dob' => $born, 'sample_collection_date' => $collected,
                'child_age' => $months, 'child_age_in_weeks' => $weeks, 'child_age_in_days' => $days,
                'last_modified_datetime' => '2026-05-01 09:00:00', 'data_sync' => 1,
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
            self::removeFile();
        }
    }

    /** Each old age is kept, and nothing is sent again. A second run changes nothing. */
    public function testEveryAgeIsCountedToTheCollectionOnce(): void
    {
        $expected = $this->requests();
        foreach (self::CORRECTED as $id => $age) {
            [$expected[$id]['child_age'], $expected[$id]['child_age_in_weeks'],
                $expected[$id]['child_age_in_days']] = $age;
        }

        $this->runScript(DRC);

        self::assertSame($expected, $this->requests());
        self::assertSame("1,9,40,280\n2,9,,\n3,0,0,0\n", file_get_contents(self::file()));

        LegacyAppHarness::db()->rawQuery('DELETE FROM s_run_once_scripts_log');
        $this->runScript(DRC);

        self::assertSame($expected, $this->requests());
        self::assertSame("1,9,40,280\n2,9,,\n3,0,0,0\n", file_get_contents(self::file()));
    }

    public function testAnotherCountryFormIsLeftAlone(): void
    {
        $before = $this->requests();

        $this->runScript(RWANDA);

        self::assertSame($before, $this->requests());
    }

    /** Without a place for the old ages, nothing changes and the next upgrade tries again. */
    public function testNothingChangesWhenTheOldAgesCannotBeKept(): void
    {
        $before = $this->requests();
        mkdir(self::file(), 0777, true);

        $this->runScript(DRC, 1);

        self::assertSame($before, $this->requests());
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT * FROM s_run_once_scripts_log') ?: []);
    }

    private static function file(): string
    {
        return VAR_PATH . '/run-once/infant-ages-before-correction.csv';
    }

    private static function removeFile(): void
    {
        is_dir(self::file()) ? rmdir(self::file()) : @unlink(self::file());
    }

    private function runScript(int $form, int $exit = 0): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [$form]);
        $run = LegacyAppHarness::runCliInProcess(self::SCRIPT);
        self::assertSame($exit, $run['exit'], $run['output']);
    }

    /** @return array<int, array<string, mixed>> */
    private function requests(): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            'SELECT eid_id, child_age, child_age_in_weeks, child_age_in_days, last_modified_datetime, data_sync
               FROM form_eid ORDER BY eid_id'
        ), null, 'eid_id');
    }
}
