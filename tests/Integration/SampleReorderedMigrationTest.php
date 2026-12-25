<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.40 repairs the "tru" and "fal" that the mobile app left in Sample Reordered.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleReorderedMigrationTest extends TestCase
{
    private static ?DatabaseService $db = null;

    public static function setUpBeforeClass(): void
    {
        self::$db = MigrationRunnerFunctions::connect();
    }

    protected function setUp(): void
    {
        if (self::$db === null) {
            $this->markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run.');
        }
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 0');
    }

    protected function tearDown(): void
    {
        if (self::$db === null) {
            return;
        }
        self::$db->rawQuery('DELETE FROM form_vl');
        self::$db->rawQuery('SET SESSION FOREIGN_KEY_CHECKS = 1');
    }

    /** A sample whose last change moves is sent again by the sync, so that date must stay. */
    public function testOnlyTheBrokenAnswersChange(): void
    {
        $saved = ['tru' => 'yes', 'fal' => 'no', 'yes' => 'yes', 'no' => 'no', '' => 'no'];
        foreach (array_keys($saved) as $value) {
            self::$db->rawQuery(
                'INSERT INTO form_vl (unique_id, sample_reordered, last_modified_datetime) VALUES (?, ?, ?)',
                ["row-$value", $value, '2026-05-01 10:00:00']
            );
        }
        self::$db->rawQuery("INSERT INTO form_vl (unique_id, sample_reordered) VALUES ('row-null', NULL)");

        $this->runMigration();
        $this->runMigration();

        foreach ($saved as $value => $expected) {
            $row = self::$db->rawQueryOne(
                'SELECT sample_reordered, last_modified_datetime FROM form_vl WHERE unique_id = ?',
                ["row-$value"]
            );
            self::assertSame([$expected, '2026-05-01 10:00:00'], array_values($row), "was: $value");
        }
        $row = self::$db->rawQueryOne("SELECT sample_reordered FROM form_vl WHERE unique_id = 'row-null'");
        self::assertNull($row['sample_reordered']);
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.40.sql');
        foreach (migration_statements($sql) as $query) {
            if (str_contains($query, 'sc_version')) {
                continue;
            }
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
    }
}
