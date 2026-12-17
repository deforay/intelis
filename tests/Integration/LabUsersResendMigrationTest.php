<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.21 has a LIS send the STS the users it used to leave out.
 *
 * A LIS sent only its active users with a login, so STS reports showed no
 * name for a tester an import added or a user who left. Every changed user
 * goes now, and 5.9.21 marks those users changed, on a LIS only, so the next
 * sync sends them once. It also adds the id watermarks of the instrument
 * batches.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LabUsersResendMigrationTest extends TestCase
{
    private const OLD = '2026-01-01 10:00:00';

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
        self::$db->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        self::$db->rawQuery('DELETE FROM user_details');
        self::$db->rawQuery("DELETE FROM system_config WHERE name = 'sc_user_type'");
        $users = [
            'tester' => [null, 'active'], 'left' => ['left', 'inactive'], 'kept' => ['kept', 'active'],
        ];
        foreach ($users as $id => [$login, $status]) {
            self::$db->insert('user_details', [
                'user_id' => $id, 'user_name' => $id, 'login_id' => $login, 'status' => $status,
                'updated_datetime' => self::OLD,
            ]);
        }
    }

    protected function tearDown(): void
    {
        self::$db?->rawQuery('SET FOREIGN_KEY_CHECKS = 1');
    }

    #[TestWith(['vluser'])]
    #[TestWith(['lismode'])]
    public function testOnALisTheUsersLeftOutAreMarkedChanged(string $instanceType): void
    {
        self::$db->insert('system_config', [
            'display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => $instanceType,
        ]);

        $this->runMigration();

        self::assertSame(['left', 'tester'], $this->changedUsers());
    }

    #[TestWith(['remoteuser'])]
    #[TestWith(['standalone'])]
    public function testElsewhereNoUserIsTouched(string $instanceType): void
    {
        self::$db->insert('system_config', [
            'display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => $instanceType,
        ]);

        $this->runMigration();

        self::assertSame([], $this->changedUsers());
    }

    /** The schema the tests load is the new one, so the columns go first. */
    public function testTheInstrumentBatchesGetTheirIdWatermarksOnce(): void
    {
        $columns = ['last_instrument_activity_id', 'last_instrument_usage_id'];
        $present = static fn(): array => array_column(
            self::$db->rawQuery("SHOW COLUMNS FROM s_vlsm_instance LIKE 'last_instrument_%_id'"),
            'Field'
        );
        foreach (array_intersect($columns, $present()) as $column) {
            self::$db->rawQuery("ALTER TABLE s_vlsm_instance DROP COLUMN `$column`");
        }
        self::assertSame([], $present());

        $this->runMigration();
        $this->runMigration();

        $found = $present();
        sort($found);
        self::assertSame($columns, $found);
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.21.sql');

        foreach (migration_statements($sql) as $query) {
            if (str_contains($query, "`name` = 'sc_version'")) {
                continue;
            }
            if (handle_idempotent_ddl(self::$db, $io, $query) === MIG_NOT_HANDLED) {
                run_tolerating_wide_rows(self::$db, $query);
                self::assertSame(0, self::$db->getLastErrno(), self::$db->getLastError() . "\n$query");
            }
        }
    }

    /** @return list<string> */
    private function changedUsers(): array
    {
        $rows = self::$db->rawQuery(
            'SELECT user_id FROM user_details WHERE updated_datetime <> ? ORDER BY user_id',
            [self::OLD]
        );
        return array_map(static fn(array $row): string => (string) $row['user_id'], $rows);
    }
}
