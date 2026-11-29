<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\UsersService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Edit Profile lists the user's 25 latest login attempts
 * (UsersService::getLoginHistory()): the attempts made with their login ID and
 * the ones recorded against their user ID.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EditProfileLoginHistoryTest extends TestCase
{
    private const DATABASE = 'intelis_edit_profile_login_history_test';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config', 'user_login_history',
        ]);
        // login ID, user ID, minutes ago
        $attempts = [
            ['self', null, 1],
            ['self-typo', 'u-self', 2],
            ['other', 'u-other', 3],
        ];
        for ($i = 0; $i < 30; $i++) {
            $attempts[] = ['self-old', 'u-self', 600 + $i];
        }
        foreach ($attempts as [$loginId, $userId, $minutesAgo]) {
            $db->insert('user_login_history', [
                'login_id' => $loginId, 'user_id' => $userId, 'login_status' => 'failed',
                'login_attempted_datetime' => date('Y-m-d H:i:s', time() - 60 * $minutesAgo),
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testTheListHoldsTheUsersOwnLatestAttemptsNewestFirst(): void
    {
        $rows = ContainerRegistry::get(UsersService::class)->getLoginHistory('self', 'u-self');
        $loginIds = array_column($rows, 'login_id');

        self::assertCount(25, $rows);
        self::assertSame('self', $loginIds[0], 'an attempt with the login ID shows, newest first');
        self::assertSame('self-typo', $loginIds[1], 'an attempt against the user ID shows');
        self::assertNotContains('other', $loginIds, "another user's attempt stays out");
        self::assertSame(23, count(array_keys($loginIds, 'self-old')));
    }

    public function testAUserWithNoAttemptsGetsAnEmptyList(): void
    {
        self::assertSame([], ContainerRegistry::get(UsersService::class)->getLoginHistory('nobody', 'u-nobody'));
    }
}
