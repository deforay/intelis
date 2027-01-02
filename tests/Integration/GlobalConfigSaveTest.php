<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\GlobalConfigFormService;
use App\Services\PatientKeyService;
use App\Utilities\TranslationCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Saving the general settings page (global-config/global-config-helper.php).
 *
 * Each setting is written by its own name. A save never touches a setting the
 * form did not send, and a stamped write records who changed the setting.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GlobalConfigSaveTest extends TestCase
{
    private const DATABASE = 'intelis_global_config_save_test';
    private const OLD_STAMP = '2020-01-01 00:00:00';

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'roles', 'user_details',
            'activity_log', 's_app_menu', 's_available_country_forms', 'privileges', 'roles_privileges_map',
            'track_api_requests', 's_lis_remote_commands', 'testing_labs',
        ], ['modules' => ['vl' => true, 'eid' => true, 'covid19' => true, 'hepatitis' => true]]);
        LegacyAppHarness::seedDefaults('global_config');
        LegacyAppHarness::db()->rawQuery(
            'UPDATE global_config SET updated_datetime = ?, updated_by = ?',
            [self::OLD_STAMP, 'nobody']
        );
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = 'old-logo.png' WHERE name = 'logo'");
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testASaveWritesOnlyTheSettingsTheFormSent(): void
    {
        $this->save([
            'vl_monthly_target' => ' 250 ',
            'r_mandatory_fields' => ['art_no', 'sample_code'],
        ]);

        self::assertSame('Configuration updated successfully', $_SESSION['alertMsg']);
        self::assertSame(['250', 'saver'], $this->setting('vl_monthly_target'));
        self::assertSame(['art_no,sample_code', 'saver'], $this->setting('r_mandatory_fields'));
        self::assertSame(['old-logo.png', 'nobody'], $this->setting('logo'));
        self::assertSame('nobody', $this->setting('eid_sample_code')[1]);
    }

    /** @return iterable<string, array{?string, string, string, bool}> */
    public static function reportTemplates(): iterable
    {
        yield 'the first template' => [null, 'vl', 'a.pdf', true];
        yield 'the empty row of the form' => [null, '', '', false];
        yield 'a file without a test' => [null, '', 'a.pdf', false];
        yield 'a test without a file' => [null, 'vl', '', false];
        yield 'a change of a setting with a date' => [self::OLD_STAMP, 'vl', 'a.pdf', true];
        yield 'nothing changed' => [self::OLD_STAMP, '', '', false];
    }

    /** An STS sends its labs no setting without a date, and an update adds a missing one without it. */
    #[DataProvider('reportTemplates')]
    #[RunInSeparateProcess]
    public function testAChangedReportTemplateGetsADate(
        ?string $had,
        string $test,
        string $file,
        bool $dated
    ): void {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET updated_datetime = ? WHERE name = 'report_format'", [$had]);

        $this->save(['reportFormat' => [
            'test_type' => [$test], 'old_template' => [$file], 'header_margin' => ['20'],
        ]]);

        $row = $db->rawQueryOne("SELECT value, updated_datetime FROM global_config WHERE name = 'report_format'");
        $saved = $dated ? [$test => ['file' => $file, 'mtop' => '20']] : null;
        self::assertSame($saved, json_decode((string) $row['value'], true));
        $dated
            ? self::assertGreaterThan(self::OLD_STAMP, $row['updated_datetime'])
            : self::assertSame($had, $row['updated_datetime']);
    }

    /** The page shows the code of the test when there is no prefix. Empty means: use no prefix. */
    #[RunInSeparateProcess]
    public function testAPrefixCanBeEmptied(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET value = NULL WHERE name IN ('eid_sample_code_prefix', 'header')"
        );

        $this->save(['eid_sample_code_prefix' => '', 'header' => '']);

        self::assertSame(['', 'saver'], $this->setting('eid_sample_code_prefix'));
        self::assertSame([null, 'nobody'], $this->setting('header'));
    }

    /** The page has no field for them, so only a forged request sends one. */
    #[RunInSeparateProcess]
    public function testASaveCannotChangeTheSecretsTheLabsShare(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = 'the key' WHERE name = 'key'");

        $this->save(['key' => 'forged', 'KEY' => 'forged', 'Key' => 'forged', 'vl_monthly_target' => '250']);

        self::assertSame(['the key', 'nobody'], $this->setting('key'));
        self::assertSame('250', $this->setting('vl_monthly_target')[0]);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function stsUsers(): iterable
    {
        yield 'a user of the STS' => ['collection-site', true];
        yield 'a user of one lab' => ['testing-lab', false];
    }

    #[DataProvider('stsUsers')]
    #[RunInSeparateProcess]
    public function testTurningOnEncryptPiiMakesAMissingKey(string $accessType, bool $makes): void
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);

        // The labs get the key too. See GlobalConfigAllLabsTest.
        $changes = ['key' => ['old' => '', 'new' => 'A new key']];
        $this->save([
            'display_encrypt_pii_option' => 'yes', 'confirmAllLabs' => 'ALL LABS',
            'confirmedChanges' => GlobalConfigFormService::changesId($changes),
        ], $accessType);

        self::assertSame($makes, PatientKeyService::bytes($this->setting('key')[0]) !== null);
    }

    #[RunInSeparateProcess]
    public function testTheCovidConfirmatorySettingStampsItselfAndNotTheLogo(): void
    {
        $this->save(['covid19PositiveConfirmatoryTestsRequiredByCentralLab' => ' no ']);

        self::assertSame(
            ['no', 'saver'],
            $this->setting('covid19_positive_confirmatory_tests_required_by_central_lab')
        );
        self::assertSame(['old-logo.png', 'nobody'], $this->setting('logo'));
    }

    /** An update changes existing rows only, so the page used to report success for a lost change. */
    #[RunInSeparateProcess]
    public function testASaveNamesTheSettingsThatTheServerDoesNotHave(): void
    {
        LegacyAppHarness::db()->rawQuery("DELETE FROM global_config WHERE name IN ('vl_auto_approve_api_results',
            'report_format', 'covid19_positive_confirmatory_tests_required_by_central_lab')");

        $this->save([
            'vl_auto_approve_api_results' => 'yes', 'vl_monthly_target' => '250',
            'reportFormat' => ['test_type' => ['vl'], 'old_template' => ['a.pdf'], 'header_margin' => ['20']],
            'csrf_token' => 'x', 'configSearch' => '', 'contentFormat' => '', 'removedLogoImage' => '',
            'covid19PositiveConfirmatoryTestsRequiredByCentralLab' => 'yes',
        ]);

        self::assertSame(
            'Configuration updated, except these settings. They are missing from the database: '
                . 'report_format, vl_auto_approve_api_results, '
                . 'covid19_positive_confirmatory_tests_required_by_central_lab',
            $_SESSION['alertMsg']
        );
        self::assertSame('250', $this->setting('vl_monthly_target')[0]);
    }

    #[RunInSeparateProcess]
    public function testASettingWithAnotherCaseInItsNameIsSaved(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET name = 'VL_Monthly_Target' WHERE name = 'vl_monthly_target'"
        );

        $this->save(['vl_monthly_target' => '250']);

        self::assertSame('Configuration updated successfully', $_SESSION['alertMsg']);
        self::assertSame(['250', 'saver'], $this->setting('vl_monthly_target'));
    }

    /** A translation that is marked for a check, or old, is in the .po file but not in the catalogue. */
    public function testTheWarningIsTranslated(): void
    {
        $text = 'Configuration updated, except these settings. They are missing from the database: %s';
        foreach (['fr_FR', 'fr_CM'] as $locale) {
            self::assertStringEndsWith('%s', TranslationCatalog::get($locale)[$text] ?? '', $locale);
        }
    }

    /** Each field of the page needs a row, or its change is lost. */
    public function testEachFieldOfThePageHasASetting(): void
    {
        $page = (string) file_get_contents(APPLICATION_PATH . '/global-config/edit-global-config.php');
        preg_match_all('/\\sname="([A-Za-z0-9_]+)(?:\[\])?"/', $page, $fields);
        preg_match_all('/\$show(?:YesNo|Days|Number|Text|LongText|Choice)\(\s*\'(\w+)\'/', $page, $rows);
        preg_match_all("/\\\$showSampleId\('(\w*)'/", $page, $tests);
        self::assertGreaterThan(50, count($rows[1]));
        self::assertCount(7, $tests[1]);
        $fields[1] = [
            ...$fields[1], ...$rows[1],
            ...array_map(static fn(string $test): string => "{$test}sample_code", $tests[1]),
            // Custom Tests has no prefix.
            ...array_map(
                static fn(string $test): string => "{$test}sample_code_prefix",
                array_diff($tests[1], ['generic_'])
            ),
        ];
        $known = array_column(LegacyAppHarness::db()->rawQuery('SELECT name FROM global_config'), 'name');

        self::assertEqualsCanonicalizing([
            'configSearch', 'confirmAllLabs', 'confirmedChanges', 'contentFormat', 'csrf_token', 'removedLogoImage',
            'newSmartConnectKey',
            // Shown only on a server that has them.
            'generic_sample_expiry_after_days', 'vl_suppression_target',
        ], array_values(array_diff(array_unique($fields[1]), $known)));
    }

    /** @return array<string, array{int, array<string, string>}> the vl_form value, and the choices that the page shows */
    public static function qrCodeChoices(): array
    {
        return [
            'the form that prints a code on each report' => [7, [
                'vl_report_qr_code' => 'yes', 'eid_report_qr_code' => 'no',
                'hepatitis_report_qr_code' => 'no', 'covid19_report_qr_code' => 'no',
            ]],
            'another form' => [3, ['covid19_report_qr_code' => 'no']],
        ];
    }

    /** @param array<string, string> $expected */
    #[DataProvider('qrCodeChoices')]
    public function testThePageShowsTheQrCodeChoicesThatTheFormUses(int $form, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vl_form'", [$form]);
        $db->rawQuery("UPDATE global_config SET value = 'no' WHERE name LIKE '%\\_report\\_qr\\_code'");
        $db->rawQuery("UPDATE global_config SET value = 'yes' WHERE name = 'vl_report_qr_code'");
        $db->rawQuery("UPDATE global_config SET value = '' WHERE name = 'eid_report_qr_code'");

        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        if (!is_dir(WEB_ROOT . '/assets/js')) {
            mkdir(WEB_ROOT . '/assets/js', 0777, true);
        }
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }

        $page = LegacyAppHarness::runPageInProcess('/global-config/edit-global-config.php', [], [
            'userId' => 'saver', 'accessType' => 'testing-lab',
            'privileges' => ['/global-config/edit-global-config.php' => '/global-config/edit-global-config.php'],
        ]);

        self::assertSame(200, $page['status'], $page['body']);
        // The config of this test has no instance-name, like the config of an older server.
        self::assertStringNotContainsString('Undefined array key "instance-name"', $page['body']);
        preg_match_all(
            '/name="(\w+_report_qr_code)" value="\w*" \/>.*?class="config-switch-text"[^>]*>(\w+)</s',
            $page['body'],
            $shown
        );
        self::assertSame($expected, array_combine($shown[1], array_map(strtolower(...), $shown[2])));
    }

    public function testTheCd4SettingsHoldTheChoiceWhenVlIsOff(): void
    {
        $page = (string) file_get_contents(APPLICATION_PATH . '/global-config/edit-global-config.php');
        $cd4 = substr($page, (int) strpos($page, '_translate("CD4 Settings")'));

        self::assertMatchesRegularExpression(
            "/if \\(\\\$qrCodeOnReports && empty\\(SYSTEM_CONFIG\\['modules'\\]\\['vl'\\]\\)\\) \\{\s+"
            . "\\\$showYesNo\\('vl_report_qr_code'/",
            $cd4
        );
    }

    #[RunInSeparateProcess]
    public function testAQrCodeChoiceIsSaved(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = 'no' WHERE name = 'eid_report_qr_code'");
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = 'yes' WHERE name = 'vl_report_qr_code'");

        $this->save(['vl_report_qr_code' => 'no', 'eid_report_qr_code' => 'yes']);

        self::assertSame(['no', 'saver'], $this->setting('vl_report_qr_code'));
        self::assertSame(['yes', 'saver'], $this->setting('eid_report_qr_code'));
        self::assertSame('nobody', $this->setting('hepatitis_report_qr_code')[1]);
    }

    #[RunInSeparateProcess]
    public function testRemovingTheLogoClearsOnlyTheLogo(): void
    {
        $logo = $this->logoFile('logo-to-remove.png');

        $this->save(['removedLogoImage' => 'logo-to-remove.png']);

        self::assertFileDoesNotExist($logo);
        self::assertSame([null, 'saver'], $this->setting('logo'));
        self::assertSame('nobody', $this->setting('vl_form')[1]);
    }

    #[RunInSeparateProcess]
    public function testReportTemplatesSaveOnlyTheReportFormat(): void
    {
        $this->save(['reportFormat' => [
            'test_type' => ['vl'],
            'old_template' => ['default.pdf'],
            'header_margin' => ['20'],
        ]]);

        self::assertSame(
            ['vl' => ['file' => 'default.pdf', 'mtop' => '20']],
            json_decode((string) $this->setting('report_format')[0], true)
        );
        self::assertSame(['old-logo.png', 'nobody'], $this->setting('logo'));
    }

    /**
     * @param array<string, mixed> $post
     */
    private function save(array $post, string $accessType = 'testing-lab'): void
    {
        // The page privilege the helper checks (_requirePrivilege)
        LegacyAppHarness::withSession([
            'userId' => 'saver',
            'accessType' => $accessType,
            'privileges' => ['/global-config/edit-global-config.php' => '/global-config/edit-global-config.php'],
        ]);
        $request = LegacyAppHarness::withPost($post, '/global-config/global-config-helper.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);
    }

    private function logoFile(string $name): string
    {
        $dir = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, 'png');
        $this->files[] = $path;
        return $path;
    }

    /**
     * @return array{0: ?string, 1: ?string} the value and who last changed it
     */
    private function setting(string $name): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT value, updated_by FROM global_config WHERE name = ?',
            [$name]
        );
        self::assertIsArray($row, "No $name setting");
        return [$row['value'], $row['updated_by']];
    }
}
