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
 * 5.9.31 marks the accounts that use the API today with no facility map and no
 * testing lab as integration accounts, so that scoping the others takes nothing
 * from an EMR's account.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class IntegrationAccountMigrationTest extends TestCase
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
        self::$db->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['user_details', 'user_facility_map', 'track_api_requests'] as $table) {
            self::$db->rawQuery("DELETE FROM $table");
        }
        // The schema the tests load is the new one, so the column goes first.
        if (self::column() !== null) {
            self::$db->rawQuery('ALTER TABLE user_details DROP COLUMN api_integration_account');
        }
        $users = [
            // user => [status, testing lab, facility, days since the last API call]
            'emr' => ['active', null, null, 10],
            'emr-unused' => ['active', null, null, 90],
            'mapped' => ['active', null, 1, 10],
            'lab' => ['active', 5, null, 10],
            'left' => ['inactive', null, null, 10],
            'web-only' => ['active', null, null, null],
        ];
        foreach ($users as $id => [$status, $lab, $facility, $days]) {
            self::$db->insert('user_details', [
                'user_id' => $id, 'user_name' => $id, 'login_id' => $id, 'status' => $status, 'testing_lab_id' => $lab,
            ]);
            if ($facility !== null) {
                self::$db->insert('user_facility_map', ['user_id' => $id, 'facility_id' => $facility]);
            }
            if ($days !== null) {
                self::$db->insert('track_api_requests', [
                    'requested_by' => $id, 'requested_on' => date('Y-m-d H:i:s', strtotime("-$days days")),
                ]);
            }
        }
    }

    protected function tearDown(): void
    {
        self::$db?->rawQuery('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function testOnlyAnUnscopedAccountInUseIsMarked(): void
    {
        $this->runMigration();

        self::assertSame([
            'emr' => 'yes', 'emr-unused' => 'no', 'lab' => 'no', 'left' => 'no', 'mapped' => 'no', 'web-only' => 'no',
        ], $this->settings());
        $column = self::column();
        self::assertSame('varchar(3)', $column['Type']);
        self::assertSame('NO', $column['Null']);
        self::assertSame('no', $column['Default']);
    }

    /** An admin who set an account to No must not find it at Yes after a repeated run. */
    public function testRunningItAgainKeepsWhatAnAdminSet(): void
    {
        $this->runMigration();
        self::$db->rawQuery("UPDATE user_details SET api_integration_account = 'no' WHERE user_id = 'emr'");
        self::$db->rawQuery("UPDATE user_details SET api_integration_account = 'yes' WHERE user_id = 'mapped'");

        $this->runMigration();

        self::assertSame('no', $this->settings()['emr']);
        self::assertSame('yes', $this->settings()['mapped']);
    }

    /** @return array<string, mixed>|null */
    private static function column(): ?array
    {
        return self::$db->rawQueryOne("SHOW COLUMNS FROM user_details LIKE 'api_integration_account'");
    }

    /** @return array<string, string> */
    private function settings(): array
    {
        return array_column(self::$db->rawQuery(
            'SELECT user_id, api_integration_account FROM user_details ORDER BY user_id'
        ), 'api_integration_account', 'user_id');
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.31.sql');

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
}
