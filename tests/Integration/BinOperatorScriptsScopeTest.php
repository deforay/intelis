<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The operator scripts under bin/ each change one row: one user, one lab's
 * key, one setting, one facility or one sample. setup-sts.php stops when its
 * input is not a terminal, and geocode-facilities.php looks places up online, so
 * neither of those two updates is run here. Each test runs the script in
 * its own process and keeps a neighbour that a missing condition would reach.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BinOperatorScriptsScopeTest extends TestCase
{
    private const DATABASE = 'intelis_bin_operator_scripts_scope_test';

    private const OLD_PASSWORD = 'OldPassword1';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param list<string> $tables */
    private static function boot(array $tables): void
    {
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', ...$tables,
        ]);
    }

    /** @param list<string> $args */
    private static function runScript(string $script, array $args, string $stdin = ''): string
    {
        $run = LegacyAppHarness::runCliInProcess($script, $args, $stdin);
        self::assertSame(0, $run['exit'], $run['output']);
        return $run['output'];
    }

    private static function value(string $sql, array $params = []): mixed
    {
        $row = LegacyAppHarness::db()->rawQueryOne($sql, $params);
        return $row === null ? null : array_values($row)[0];
    }

    public function testResettingAPasswordChangesOnlyThatUser(): void
    {
        self::boot(['roles', 'user_details']);
        $db = LegacyAppHarness::db();
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status) VALUES (1, 'Admin', 'AD', 'active')");
        foreach (['a', 'b'] as $login) {
            $db->insert('user_details', [
                'user_id' => "u-$login", 'user_name' => "User $login", 'login_id' => $login, 'role_id' => 1,
                'status' => 'active', 'password' => password_hash(self::OLD_PASSWORD, PASSWORD_BCRYPT),
            ]);
        }

        self::runScript('bin/reset-user-password.php', ['--login', 'b', '--password', 'NewPassword2']);

        $password = 'SELECT password FROM user_details WHERE user_id = ?';
        self::assertTrue(password_verify('NewPassword2', (string) self::value($password, ['u-b'])));
        self::assertTrue(password_verify(self::OLD_PASSWORD, (string) self::value($password, ['u-a'])));
    }
    public function testOnlyANewApiUserWithNoFacilityIsAnIntegrationAccount(): void
    {
        self::boot(['roles', 'user_details', 'user_facility_map']);
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO roles (role_id, role_name, role_code, status) VALUES (4, 'API User', 'API', 'active')"
        );

        self::runScript('bin/create-api-user.php', ['--name', 'EMR', '--login', 'emr']);
        self::runScript('bin/create-api-user.php', ['--name', 'Clinic', '--login', 'clinic', '--facility', '1']);

        $setting = 'SELECT api_integration_account FROM user_details WHERE login_id = ?';
        self::assertSame('yes', self::value($setting, ['emr']));
        self::assertSame('no', self::value($setting, ['clinic']));
    }

    /** @param array<string, mixed> $row */
    private static function escrow(int $lab, int $version, array $row = []): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('s_lis_backup_key_recovery', $row + [
            'facility_id' => $lab,
            'key_version' => $version,
            'encrypted_key' => 'not-read-here',
            'fingerprint' => str_repeat('a', 64),
            'release_status' => 'stored',
        ]);
        return (int) $db->getInsertId();
    }

    private static function releaseStatus(int $id): string
    {
        return (string) self::value('SELECT release_status FROM s_lis_backup_key_recovery WHERE id = ?', [$id]);
    }

    /**
     * Lab 5 has two key versions. Lab 6 has a higher version, so a lookup that
     * ignored the lab would pick lab 6's key.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    private static function bootEscrow(): array
    {
        self::boot(['facility_details', 's_lis_backup_key_recovery']);
        return [self::escrow(5, 1), self::escrow(5, 2), self::escrow(6, 3)];
    }

    public function testApprovingAReleaseApprovesOnlyThatLabsLatestKey(): void
    {
        [$older, $latest, $otherLab] = self::bootEscrow();

        self::runScript('bin/backup-key-admin.php', ['approve', '--lab', '5']);

        self::assertSame('release_approved', self::releaseStatus($latest));
        self::assertSame('stored', self::releaseStatus($older));
        self::assertSame('stored', self::releaseStatus($otherLab));
    }

    public function testRevokingAReleaseRevokesOnlyThatLabsLatestKey(): void
    {
        [$older, $latest, $otherLab] = self::bootEscrow();
        LegacyAppHarness::db()->rawQuery("UPDATE s_lis_backup_key_recovery SET release_status = 'release_approved'");

        self::runScript('bin/backup-key-admin.php', ['revoke', '--lab', '5']);

        self::assertSame('stored', self::releaseStatus($latest));
        self::assertSame('release_approved', self::releaseStatus($older));
        self::assertSame('release_approved', self::releaseStatus($otherLab));
    }

    public function testListingOneLabListsOnlyThatLab(): void
    {
        self::bootEscrow();

        $output = self::runScript('bin/backup-key-admin.php', ['list', '--lab', '6']);

        self::assertMatchesRegularExpression('/^\s*6\s+3\s/m', $output);
        self::assertDoesNotMatchRegularExpression('/^\s*5\s+\d\s/m', $output);
    }

    public function testResettingTheSystemAdminPasswordChangesOnlyThatAdmin(): void
    {
        self::boot(['system_admin']);
        $db = LegacyAppHarness::db();
        foreach (['sysadmin', 'otheradmin'] as $login) {
            $db->insert('system_admin', [
                'system_admin_name' => $login,
                'system_admin_login' => $login,
                'system_admin_password' => password_hash(self::OLD_PASSWORD, PASSWORD_BCRYPT),
            ]);
        }

        self::runScript('bin/setup/system-admin.php', [], "sysadmin\ny\nNewPassword2\nNewPassword2\n");

        $password = 'SELECT system_admin_password FROM system_admin WHERE system_admin_login = ?';
        self::assertTrue(password_verify('NewPassword2', (string) self::value($password, ['sysadmin'])));
        self::assertTrue(password_verify(self::OLD_PASSWORD, (string) self::value($password, ['otheradmin'])));
    }

    /** Before, a prompt that met the end of its input asked again forever. */
    public function testTheSystemAdminScriptStopsWhenItsInputEnds(): void
    {
        self::boot(['system_admin']);

        $run = LegacyAppHarness::runCliInProcess('bin/setup/system-admin.php', [], '');

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('No input. Nothing was changed.', $run['output']);
        self::assertSame(0, (int) self::value('SELECT COUNT(*) FROM system_admin'));
    }

    private static function config(string $name): ?string
    {
        $value = self::value('SELECT value FROM system_config WHERE name = ?', [$name]);
        return $value === null ? null : (string) $value;
    }

    private static function bootSystemConfig(string $userType): void
    {
        self::boot(['facility_details']);
        $db = LegacyAppHarness::db();
        foreach (['sc_user_type' => $userType, 'sc_testing_lab_id' => '', 'sc_version' => '5.8.0'] as $name => $value) {
            $db->insert('system_config', ['display_name' => $name, 'name' => $name, 'value' => $value]);
        }
    }

    public function testSwitchingModeChangesOnlyTheInstanceType(): void
    {
        self::bootSystemConfig('lismode');

        self::runScript('bin/dev/switch-mode.php', ['sts', '--yes', '--no-post-update']);

        self::assertSame('stsmode', self::config('sc_user_type'));
        self::assertSame('5.8.0', self::config('sc_version'));
    }

    public function testImportingCoordinatesChangesOnlyTheMatchedFacility(): void
    {
        self::boot(['facility_details']);
        $db = LegacyAppHarness::db();
        foreach ([1 => 'ALPHA', 2 => 'BETA'] as $id => $code) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Clinic $code", 'facility_code' => $code,
                'facility_type' => 1, 'status' => 'active', 'vlsm_instance_id' => 'test',
            ]);
        }
        $csv = VAR_PATH . '/coordinates-' . getmypid() . '.csv';
        file_put_contents($csv, "code,latitude,longitude\nBETA,4.05,9.7\n");

        self::runScript('bin/geocode-facilities.php', ['--csv=' . $csv, '--quiet']);

        self::assertSame('4.05', (string) self::value('SELECT latitude FROM facility_details WHERE facility_id = 2'));
        self::assertNull(self::value('SELECT latitude FROM facility_details WHERE facility_id = 1'));
    }

    public function testRecomputingViralLoadsRepairsOnlyTheImplausibleRow(): void
    {
        self::boot(['r_sample_status', 'facility_details', 'form_vl']);
        $db = LegacyAppHarness::db();
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (7, 'Accepted')");
        $ids = [];
        foreach (['bad' => ['1000', '99', '1000'], 'good' => ['500', '2.7', '500']] as $key => [$result, $log, $abs]) {
            $db->insert('form_vl', [
                'unique_id' => "U-$key", 'vlsm_instance_id' => 'test', 'sample_code' => "S-$key",
                'sample_collection_date' => '2026-09-25 09:00:00', 'result_status' => 7,
                'result' => $result, 'result_value_log' => $log, 'result_value_absolute' => $abs,
            ]);
            $ids[$key] = (int) $db->getInsertId();
        }

        self::runScript('bin/vl-recompute-derived.php', ['--apply']);

        $log = 'SELECT result_value_log FROM form_vl WHERE vl_sample_id = ?';
        self::assertNotSame('99', (string) self::value($log, [$ids['bad']]));
        self::assertSame('2.7', (string) self::value($log, [$ids['good']]));
    }
}
