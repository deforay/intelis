<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\SetupDatabaseService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The web setup page showed the MySQL password to anyone on the network, saved
 * a wrong one unchecked, and replaced an empty one with a fixed password. Now
 * only details that work are saved. SetupPageFreshInstanceTest covers the page.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SetupDatabaseCheckTest extends TestCase
{
    private const DATABASE = 'intelis_setup_database_check_test';
    private const SAVED_PASSWORD = 'Saved&<Password>1';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'roles', 'user_details',
            's_available_country_forms',
        ], ['database' => ['password' => self::SAVED_PASSWORD] + self::working()]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        // Each test has its own address, so the limit on tries of one is not another's.
        $_SERVER['REMOTE_ADDR'] = 'test-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, mixed> */
    private static function working(): array
    {
        return [
            'host' => (string) getenv('INTELIS_TEST_DB_HOST'),
            'username' => (string) getenv('INTELIS_TEST_DB_USER'),
            'password' => (string) getenv('INTELIS_TEST_DB_PASS'),
            'db' => TestRun::database(self::DATABASE),
            'port' => (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string>
     */
    private static function typed(array $settings): array
    {
        return [
            'dbHostName' => (string) $settings['host'],
            'dbUserName' => (string) $settings['username'],
            'dbPassword' => (string) $settings['password'],
            'dbName' => (string) $settings['db'],
            'dbPort' => (string) $settings['port'],
        ];
    }

    /**
     * @param array<string, mixed> $typed
     * @param array<string, mixed> $saved
     */
    private static function tried(array $typed, array $saved): string
    {
        return (new SetupDatabaseService())->check($typed, $saved)['result'];
    }

    public function testAnEmptyPasswordKeepsTheSavedOne(): void
    {
        $saved = ['password' => self::SAVED_PASSWORD] + self::working();
        $check = (new SetupDatabaseService())->check(['dbPassword' => ''] + self::typed($saved), $saved);

        self::assertSame(SetupDatabaseService::OK, $check['result']);
        self::assertSame(self::SAVED_PASSWORD, $check['settings']['password']);
        self::assertSame($saved['host'], $check['settings']['host']);
    }

    public function testATypedPasswordIsTriedOnTheDatabase(): void
    {
        $saved = ['password' => 'old'] + self::working();

        self::assertSame(SetupDatabaseService::OK, self::tried(self::typed(self::working()), $saved));
        self::assertSame(
            SetupDatabaseService::REFUSED,
            self::tried(['dbPassword' => 'not the password'] + self::typed($saved), $saved)
        );
    }

    /** Else a visitor could name a server of their own and be sent the saved password. */
    public function testTheSavedPasswordNeverGoesToAnotherServerOrUser(): void
    {
        $saved = self::working();
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($listener, false);
        $port = substr($address, strrpos($address, ':') + 1);

        foreach ([['dbPort' => $port], ['dbHostName' => 'db.example.org'], ['dbUserName' => 'other']] as $change) {
            $typed = $change + ['dbPassword' => ''] + self::typed($saved);
            self::assertSame(SetupDatabaseService::PASSWORD_NEEDED, self::tried($typed, $saved));
        }
        self::assertFalse(@stream_socket_accept($listener, 0.2), 'nothing connected to the other server');
        fclose($listener);
    }

    public function testAnotherDatabaseMustHoldTheInteLisTables(): void
    {
        $saved = self::working();
        $typed = ['dbPassword' => ''] + self::typed($saved);

        self::assertSame(
            SetupDatabaseService::NO_TABLES,
            self::tried(['dbName' => 'information_schema'] + $typed, $saved)
        );
        self::assertSame(
            SetupDatabaseService::NO_DATABASE,
            self::tried(['dbName' => 'intelis_no_such_database'] + $typed, $saved)
        );
    }

    public function testAServerThatDoesNotAnswerIsUnreachable(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $typed = ['dbHostName' => '127.0.0.1', 'dbPort' => substr($address, strrpos($address, ':') + 1)];

        self::assertSame(
            SetupDatabaseService::UNREACHABLE,
            self::tried($typed + self::typed(self::working()), self::working())
        );
    }

    public function testTriesAreLimitedButTheSavedDetailsAlwaysPass(): void
    {
        $saved = ['password' => self::SAVED_PASSWORD] + self::working();
        $wrong = ['dbPassword' => 'guess'] + self::typed($saved);
        for ($try = 1; $try <= 10; $try++) {
            self::assertSame(SetupDatabaseService::REFUSED, self::tried($wrong, $saved), "try $try");
        }

        self::assertSame(SetupDatabaseService::TOO_MANY, self::tried($wrong, $saved));
        self::assertSame(SetupDatabaseService::OK, self::tried(['dbPassword' => ''] + $wrong, $saved));
        self::assertSame(
            SetupDatabaseService::TOO_MANY,
            self::tried(self::typed($saved), $saved),
            'the answer does not tell a right guess from a wrong one'
        );
    }

    public function testTheWizardIsToldWhatIsWrong(): void
    {
        $right = LegacyAppHarness::runPageInProcess(
            '/setup/check-database.php',
            self::typed(self::working()),
            []
        );
        $wrong = LegacyAppHarness::runPageInProcess(
            '/setup/check-database.php',
            ['dbPassword' => 'not the password'] + self::typed(self::working()),
            []
        );

        self::assertSame('ok', json_decode($right['body'], true)['result'], $right['body']);
        $answer = json_decode($wrong['body'], true);
        self::assertSame('refused', $answer['result']);
        self::assertStringContainsString('wrong', $answer['message']);
        self::assertStringNotContainsString(self::SAVED_PASSWORD, html_entity_decode($wrong['body']));
    }

    public function testTheSystemConfigurationPageSavesOnlyDetailsThatWork(): void
    {
        $page = LegacyAppHarness::runPageInProcess(
            '/system-admin/edit-config/system-config-helper.php',
            ['dbPassword' => 'not the password'] + self::typed(self::working()) + [
                'sc_user_type' => 'stsmode', 'enabledModules' => ['vl'], 'remoteURL' => '',
                'vl_form' => '1', 'default_time_zone' => 'UTC',
            ],
            ['_systemAdmin' => ['userId' => 1]]
        );

        self::assertStringContainsString('Redirect to /system-admin/edit-config/index.php', $page['body']);
        LegacyAppHarness::db()->whereEq('name', 'sc_user_type');
        self::assertSame('vluser', LegacyAppHarness::db()->getValue('system_config', 'value'), 'nothing was saved');
    }

    /** The wizard's own check can be skipped, by its step buttons or by posting. */
    public function testFinishRefusesWrongDetailsBeforeItWritesAnything(): void
    {
        $page = LegacyAppHarness::runPageInProcess(
            '/setup/register-process.php',
            ['dbPassword' => 'not the password'] + self::typed(self::working()) + [
                'loginId' => 'admin', 'userName' => 'Admin', 'email' => 'admin@example.org',
                'password' => 'Example-Pass1', 'vl_form' => '1', 'default_time_zone' => 'UTC',
                'app_locale' => 'en_US', 'remoteURL' => '', 'enabledModules' => ['vl'],
                'instanceType' => 'standalone',
            ],
            []
        );

        self::assertStringContainsString('Redirect to /setup/index.php', $page['body']);
        self::assertSame(0, (int) LegacyAppHarness::db()->getValue('user_details', 'count(*)'));
        self::assertSame(0, (int) LegacyAppHarness::db()->getValue('s_vlsm_instance', 'count(*)'));
    }
}
