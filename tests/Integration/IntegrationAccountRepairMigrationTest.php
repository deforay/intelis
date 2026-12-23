<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tests\Support\MigrationRunnerFunctions;

/**
 * 5.9.31 failed on a server whose tables had different collations, after it set
 * every account to 'no'. 5.9.34 marks the integration accounts again, and never
 * undoes what an admin chose.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class IntegrationAccountRepairMigrationTest extends TestCase
{
    private const string BEFORE = '2026-12-01 10:00:00';
    private const string AFTER = '2026-12-24 10:00:00';

    /** table => its user ID column, as sql/init.sql defines it */
    private const array USER_ID_COLUMNS = [
        'track_api_requests' => 'requested_by VARCHAR(255) CHARACTER SET utf8mb4',
        'user_facility_map' => 'user_id VARCHAR(255) CHARACTER SET utf8mb4 NOT NULL',
    ];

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
        $users = [
            // user => [status, testing lab, facility, last API call, last saved]
            'emr' => ['active', null, null, self::BEFORE, self::BEFORE],
            'saved-since' => ['active', null, null, self::BEFORE, self::AFTER],
            'first-call-since' => ['active', null, null, self::AFTER, self::BEFORE],
            'unused' => ['active', null, null, '2026-09-01 10:00:00', self::BEFORE],
            'mapped' => ['active', null, 1, self::BEFORE, self::BEFORE],
            'lab' => ['active', 5, null, self::BEFORE, self::BEFORE],
            'left' => ['inactive', null, null, self::BEFORE, self::BEFORE],
        ];
        foreach ($users as $id => [$status, $lab, $facility, $call, $saved]) {
            self::$db->insert('user_details', [
                'user_id' => $id, 'user_name' => $id, 'login_id' => $id, 'status' => $status,
                'testing_lab_id' => $lab, 'updated_datetime' => $saved, 'api_integration_account' => 'no',
            ]);
            if ($facility !== null) {
                self::$db->insert('user_facility_map', ['user_id' => $id, 'facility_id' => $facility]);
            }
            self::$db->insert('track_api_requests', ['requested_by' => $id, 'requested_on' => $call]);
        }
    }

    protected function tearDown(): void
    {
        foreach (self::$db === null ? [] : self::USER_ID_COLUMNS as $table => $column) {
            self::$db->rawQuery("ALTER TABLE $table MODIFY $column COLLATE utf8mb4_0900_ai_ci");
        }
        self::$db?->rawQuery('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** @return array<string, array{string}> */
    public static function collations(): array
    {
        return ['one collation' => ['utf8mb4_0900_ai_ci'], 'different collations' => ['utf8mb4_general_ci']];
    }

    #[DataProvider('collations')]
    public function testOnlyAccountsNobodyHasDecidedOnAreMarked(string $collation): void
    {
        foreach (self::USER_ID_COLUMNS as $table => $column) {
            self::$db->rawQuery("ALTER TABLE $table MODIFY $column COLLATE $collation");
        }

        $this->runMigration();

        self::assertSame(['emr'], $this->marked());
    }

    public function testAServerWithAMarkedAccountIsLeftAlone(): void
    {
        self::$db->rawQuery("UPDATE user_details SET api_integration_account = 'yes' WHERE user_id = 'mapped'");

        $this->runMigration();

        self::assertSame(['mapped'], $this->marked());
    }

    /** @return list<string> */
    private function marked(): array
    {
        return array_column(self::$db->rawQuery(
            "SELECT user_id FROM user_details WHERE api_integration_account = 'yes' ORDER BY user_id"
        ), 'user_id');
    }

    private function runMigration(): void
    {
        $io = new SymfonyStyle(new ArrayInput([]), new NullOutput());
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/migrations/5.9.34.sql');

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
