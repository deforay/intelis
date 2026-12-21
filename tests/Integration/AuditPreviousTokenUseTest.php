<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A client still on the token before a renewal writes the day's first use to
 * user_details. That write is bookkeeping: it must not add an audit row for the
 * account every day.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AuditPreviousTokenUseTest extends TestCase
{
    private const DATABASE = 'intelis_audit_previous_token_use_test';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'audit_log',
        ]);
        $db->insert('roles', [
            'role_id' => 1, 'role_name' => 'Lab', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'user-1', 'user_name' => 'user-1', 'login_id' => 'user-1', 'status' => 'active',
            'role_id' => 1, 'api_token' => 'new-token', 'api_token_previous' => 'old-token',
            'api_token_generated_datetime' => date('Y-m-d H:i:s'),
            'api_token_previous_last_used' => date('Y-m-d H:i:s', time() - 3 * 86400),
        ]);
        LegacyAppHarness::withAuditTriggers(['user_details' => 'user_id']);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function auditRows(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryValue(
            "SELECT COUNT(*) FROM audit_log WHERE form_table = 'user_details' AND record_id = 'user-1' LIMIT 1"
        );
    }

    #[RunInSeparateProcess]
    public function testTheDailyUseOfTheTokenBeforeWritesNoAuditRow(): void
    {
        $before = self::auditRows();
        /** @var UsersService $users */
        $users = ContainerRegistry::get(UsersService::class);

        $users->handleTokenAuthentication('old-token');

        $lastUsed = LegacyAppHarness::db()->rawQueryValue(
            "SELECT api_token_previous_last_used FROM user_details WHERE user_id = 'user-1' LIMIT 1"
        );
        self::assertLessThan(60, abs(time() - strtotime((string) $lastUsed)), 'The use was not written');
        self::assertSame($before, self::auditRows(), 'The day\'s use was audited');

        // A change a person makes is still audited.
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET user_name = 'Renamed' WHERE user_id = 'user-1'");
        self::assertSame($before + 1, self::auditRows());
    }
}
