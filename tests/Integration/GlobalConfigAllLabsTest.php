<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\GlobalConfigFormService;
use ArrayObject;
use App\Services\ApiService;
use App\Services\SmartConnectService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\UploadedFile;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use App\Utilities\TranslationCatalog;

/**
 * An STS sends some settings to all its labs. A save that changes one of them needs the typed
 * confirmation, and sends nothing more than what the user confirmed.
 */
final class GlobalConfigAllLabsTest extends TestCase
{
    private const string OLD_STAMP = '2020-01-01 00:00:00';

    private const string PAGE = '/global-config/edit-global-config.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_global_config_all_labs_test'), [
            's_vlsm_instance', 'system_config', 'global_config', 'facility_details', 'roles', 'user_details',
            'activity_log', 's_app_menu', 's_available_country_forms', 'privileges', 'roles_privileges_map',
            'track_api_requests', 's_lis_remote_commands', 'testing_labs', 'instruments',
        ], ['modules' => [
            'vl' => true, 'eid' => true, 'covid19' => true, 'hepatitis' => true, 'tb' => true, 'cd4' => true,
            'generic-tests' => true,
        ]]);
        LegacyAppHarness::seedDefaults('global_config');
        $db->rawQuery(
            'UPDATE global_config SET updated_datetime = ?, updated_by = ?',
            [self::OLD_STAMP, 'nobody']
        );
        $db->rawQuery("UPDATE global_config SET value = 'no' WHERE name = 'remote_commands_enabled'");
        $db->rawQuery("UPDATE global_config SET value = '5' WHERE name = 'app_menu_name'");
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return iterable<string, array{array<string, string>, bool}> */
    public static function confirmations(): iterable
    {
        yield 'not typed' => [[], false];
        $list = self::confirmed('remote_commands_enabled', 'no', 'yes')['confirmedChanges'];
        yield 'typed in small letters' => [['confirmAllLabs' => 'all labs', 'confirmedChanges' => $list], false];
        yield 'typed' => [['confirmAllLabs' => 'ALL LABS', 'confirmedChanges' => $list], true];
    }

    /**
     * @param array<string, string> $typed
     */
    #[DataProvider('confirmations')]
    #[RunInSeparateProcess]
    public function testAnStsSavesNothingBeforeAllLabsIsTyped(array $typed, bool $saves): void
    {
        $this->actAs('remoteuser');

        $this->save(['remote_commands_enabled' => 'yes', 'app_menu_name' => 'Other'] + $typed);

        self::assertSame($saves ? ['yes', 'saver'] : ['no', 'nobody'], $this->setting('remote_commands_enabled'));
        self::assertSame($saves ? ['Other', 'saver'] : ['5', 'nobody'], $this->setting('app_menu_name'));
        self::assertSame(
            $saves ? 'Configuration updated successfully'
                : 'This change affects all labs and was not confirmed. Nothing was saved.',
            $_SESSION['alertMsg']
        );
    }

    /** The form sends every setting. Those that did not change must not replace what the labs have. */
    #[RunInSeparateProcess]
    public function testASaveSendsTheLabsOnlyWhatChanged(): void
    {
        $this->actAs('remoteuser');

        $this->save(['remote_commands_enabled' => 'no', 'vldashboard_url' => '', 'app_menu_name' => 'Other']);

        self::assertSame('Configuration updated successfully', $_SESSION['alertMsg']);
        self::assertSame(['Other', 'saver'], $this->setting('app_menu_name'));
        self::assertSame(['no', 'nobody'], $this->setting('remote_commands_enabled'));
        self::assertSame('nobody', $this->setting('vldashboard_url')[1]);
    }

    #[TestWith(['vluser'])]
    #[TestWith(['standalone'])]
    #[RunInSeparateProcess]
    public function testAServerWithoutLabsNeedsNoConfirmation(string $instance): void
    {
        $this->actAs($instance);

        $this->save(['remote_commands_enabled' => 'yes']);

        self::assertSame(['yes', 'saver'], $this->setting('remote_commands_enabled'));
    }

    /** Before, this user could change all labs with the privilege for the page alone. */
    #[TestWith([2, false])]
    #[TestWith([1, true])]
    #[RunInSeparateProcess]
    public function testAUserOfOneLabOfACloudLisCannotChangeTheOtherLabs(int $role, bool $saves): void
    {
        $this->actAs('remoteuser');

        $this->save(
            ['remote_commands_enabled' => 'yes'] + self::confirmed('remote_commands_enabled', 'no', 'yes'),
            ['accessType' => 'testing-lab', 'roleId' => $role]
        );

        self::assertSame($saves ? 'yes' : 'no', $this->setting('remote_commands_enabled')[0]);
    }

    /** MySQL takes both names for one setting, so the check must see the value that is saved. */
    #[TestWith([['REMOTE_COMMANDS_ENABLED' => 'yes', 'remote_commands_enabled' => 'no']])]
    #[TestWith([['remote_commands_enabled' => 'no', 'REMOTE_COMMANDS_ENABLED' => 'yes']])]
    #[TestWith([['remote_commands_enabled' => 'yes', 'Remote_Commands_Enabled' => 'maybe']])]
    #[RunInSeparateProcess]
    public function testASettingSentTwiceCannotSkipTheConfirmation(array $post): void
    {
        $this->actAs('remoteuser');

        $this->save($post);

        self::assertSame(['no', 'nobody'], $this->setting('remote_commands_enabled'));
    }

    /** On a cloud LIS all labs use these settings, also those that are not sent to labs. */
    #[TestWith(['api_facility_scope_enforce', 'no'])]
    #[TestWith(['API_Facility_Scope_Enforce', 'no'])]
    #[TestWith(['interface_api_enabled', 'yes'])]
    #[TestWith(['api_token_renewal_days', '0'])]
    #[TestWith(['data_sync_interval', '1'])]
    #[TestWith(['covid19_tests_table_in_results_pdf', 'yes'])]
    #[TestWith(['vl_auto_approve_api_results', 'yes'])]
    #[TestWith(['generic_tests_table_in_results_pdf', 'yes'])]
    #[RunInSeparateProcess]
    public function testAUserOfOneLabOfACloudLisCannotChangeWhoCanUseTheServer(string $name, string $value): void
    {
        $this->actAs('remoteuser');
        $user = ['accessType' => 'testing-lab', 'roleId' => 2];
        $before = $this->setting($name);

        $this->save([$name => $value, 'app_menu_name' => 'Other'], $user);

        self::assertSame($before, $this->setting($name));
        self::assertSame('5', $this->setting('app_menu_name')[0]);
        self::assertSame(
            'Only an administrator can change settings that affect all labs. Nothing was saved.',
            $_SESSION['alertMsg']
        );
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> */
    public static function templates(): iterable
    {
        $form = static fn(string $test, string $file, string $margin, string $delete = ''): array => [
            'test_type' => [$test, ''], 'old_template' => [$file, ''], 'header_margin' => [$margin, ''],
            'deleteTemplate' => $delete,
        ];
        yield 'the same' => [$form('vl', 'default.pdf', '20'), false];
        yield 'another margin' => [$form('vl', 'default.pdf', '30'), true];
        yield 'another test' => [$form('eid', 'default.pdf', '20'), true];
        yield 'none' => [$form('', '', ''), true];
        yield 'deleted' => [$form('vl', 'default.pdf', '20', 'vl'), true];
    }

    /**
     * Labs download the templates again when they get this setting.
     *
     * @param array<string, mixed> $form
     */
    #[DataProvider('templates')]
    #[RunInSeparateProcess]
    public function testAChangeOfAReportTemplateNeedsTheConfirmation(array $form, bool $isChange): void
    {
        $this->actAs('remoteuser');
        $saved = '{"vl":{"file":"default.pdf","mtop":"20"}}';
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'report_format'", [$saved]);
        $folder = UPLOAD_PATH . '/labs/report-template/vl';
        @mkdir($folder, 0777, true);
        file_put_contents("$folder/default.pdf", 'pdf');

        $this->save(['reportFormat' => $form, 'app_menu_name' => 'Other']);

        self::assertSame($isChange ? '5' : 'Other', $this->setting('app_menu_name')[0]);
        self::assertSame([$saved, 'nobody'], $this->setting('report_format'));
        self::assertFileExists("$folder/default.pdf");
    }

    /** The page always sends the tests with the files. Without them no template changes. */
    #[RunInSeparateProcess]
    public function testAFileWithoutATestChangesNoTemplate(): void
    {
        $this->actAs('remoteuser');
        $saved = '{"vl":{"file":"default.pdf","mtop":"20"}}';
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'report_format'", [$saved]);
        $_FILES['reportFormat'] = ['name' => ['report_template' => ['mine.pdf']]];

        $this->save(['app_menu_name' => 'Other']);

        self::assertSame([$saved, 'nobody'], $this->setting('report_format'));
        self::assertSame('Other', $this->setting('app_menu_name')[0]);
    }

    /** Each test is a folder name, so "*" must not stand for all of them. */
    #[TestWith(['*'])]
    #[TestWith(['../report-template/vl'])]
    #[TestWith(['v?'])]
    #[RunInSeparateProcess]
    public function testOnlyAKnownTestCanBeDeleted(string $test): void
    {
        $this->actAs('vluser');
        $file = UPLOAD_PATH . '/labs/report-template/vl/default.pdf';
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, 'pdf');

        $this->save(['reportFormat' => [
            'test_type' => ['eid'], 'old_template' => ['default.pdf'], 'header_margin' => ['1'],
            'deleteTemplate' => $test,
        ]]);

        self::assertSame('saver', $this->setting('report_format')[1]);
        self::assertFileExists($file);
    }

    /** The templates come from the rows of the form, which are checked, and never as the raw setting. */
    #[TestWith(['report_format'])]
    #[TestWith(['REPORT_FORMAT'])]
    #[RunInSeparateProcess]
    public function testTheRawTemplateSettingIsNotSaved(string $name): void
    {
        $this->actAs('vluser');

        $this->save([
            $name => '{"vl":{"file":"../../other.pdf","mtop":"1"}}',
            'reportFormat' => ['test_type' => ['eid'], 'old_template' => ['a.pdf'], 'header_margin' => ['20']],
        ]);

        self::assertSame('{"eid":{"file":"a.pdf","mtop":"20"}}', $this->setting('report_format')[0]);
    }

    /** A second row for the same test must not say where the uploaded file goes. */
    #[TestWith([['vl', 'vl'], ['', '../../../escaped.pdf']])]
    #[TestWith([['vl', 'vl'], ['', 'escaped.php']])]
    #[TestWith([['vl'], ['../../../escaped.pdf']])]
    #[RunInSeparateProcess]
    public function testTheRequestNeverNamesTheFileToWrite(array $tests, array $names): void
    {
        $this->actAs('vluser');
        $pdf = VAR_PATH . '/new-template-' . getmypid() . '.pdf';
        file_put_contents($pdf, "%PDF-1.4\n%new\n%%EOF\n");

        $this->save(
            ['reportFormat' => ['test_type' => $tests, 'old_template' => $names, 'header_margin' => ['20', '20']]],
            files: ['reportFormat' => ['report_template' => [
                new UploadedFile($pdf, 'mine.pdf', 'application/pdf', filesize($pdf), UPLOAD_ERR_OK),
            ]]]
        );

        self::assertSame('{"vl":{"file":"default.pdf","mtop":"20"}}', $this->setting('report_format')[0]);
        self::assertFileExists(UPLOAD_PATH . '/labs/report-template/vl/default.pdf');
        self::assertSame([], glob(UPLOAD_PATH . '/{,*/,*/*/,*/*/*/}escaped.*', GLOB_BRACE));
        self::assertFileDoesNotExist(dirname(UPLOAD_PATH) . '/escaped.pdf');
    }

    /** A new PDF has the name of the old one, so the setting itself stays the same. */
    #[TestWith([false])]
    #[TestWith([true])]
    #[RunInSeparateProcess]
    public function testANewFileOfATemplateIsSentToTheLabs(bool $saves): void
    {
        $this->actAs('remoteuser');
        $saved = '{"vl":{"file":"default.pdf","mtop":"20"}}';
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'report_format'", [$saved]);
        $pdf = VAR_PATH . '/new-template-' . getmypid() . '.pdf';
        file_put_contents($pdf, "%PDF-1.4\n%new\n%%EOF\n");
        $file = UPLOAD_PATH . '/labs/report-template/vl/default.pdf';
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, 'the PDF in the box');
        $typed = self::confirmed(
            'report_format',
            'vl (header margin 20)',
            'vl (header margin 20, new file)',
            [$file, $pdf],
            array_fill(0, 2, ['vl' => ['file' => 'default.pdf', 'mtop' => '20']])
        );
        if (!$saves) {
            file_put_contents($file, 'the PDF of somebody else');
        }

        $this->save(
            ['reportFormat' => ['test_type' => ['vl'], 'header_margin' => ['20']]] + $typed,
            files: ['reportFormat' => ['report_template' => [
                new UploadedFile($pdf, 'mine.pdf', 'application/pdf', filesize($pdf), UPLOAD_ERR_OK),
            ]]]
        );

        self::assertSame($saves, str_contains((string) file_get_contents($file), '%new'));
        self::assertSame($saves ? 'saver' : 'nobody', $this->setting('report_format')[1]);
        // A lab asks for what is newer than what it has.
        $date = LegacyAppHarness::db()->rawQueryOne(
            "SELECT updated_datetime FROM global_config WHERE name = 'report_format'"
        )['updated_datetime'];
        self::assertSame($saves, $date > self::OLD_STAMP);
    }

    /** A lab that gets the name of a deleted template would keep that template. */
    #[RunInSeparateProcess]
    public function testADeletedTemplateIsNotSentToTheLabs(): void
    {
        $this->actAs('remoteuser');
        $saved = '{"vl":{"file":"default.pdf","mtop":"20"},"eid":{"file":"default.pdf","mtop":"30"}}';
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = ? WHERE name = 'report_format'", [$saved]);
        $folder = UPLOAD_PATH . '/labs/report-template/vl';
        mkdir("$folder/7", 0777, true);
        file_put_contents("$folder/default.pdf", 'pdf');
        file_put_contents("$folder/7/of-one-facility.pdf", 'pdf');

        $this->save(['reportFormat' => [
            'test_type' => ['vl', 'eid'], 'old_template' => ['default.pdf', 'default.pdf'],
            'header_margin' => ['20', '30'], 'deleteTemplate' => 'vl',
        ]] + self::confirmed(
            'report_format',
            'eid (header margin 30); vl (header margin 20)',
            'eid (header margin 30)',
            ["$folder/default.pdf"],
            [
                ['eid' => ['file' => 'default.pdf', 'mtop' => '30'], 'vl' => ['file' => 'default.pdf', 'mtop' => '20']],
                ['eid' => ['file' => 'default.pdf', 'mtop' => '30']],
            ]
        ));

        self::assertSame(
            ['{"eid":{"file":"default.pdf","mtop":"30"}}', 'saver'],
            $this->setting('report_format')
        );
        self::assertFileDoesNotExist("$folder/default.pdf");
        self::assertFileExists("$folder/7/of-one-facility.pdf");
    }

    /** Somebody else saved after the box was shown. */
    #[RunInSeparateProcess]
    public function testAConfirmationCountsOnlyForTheListInTheBox(): void
    {
        $this->actAs('remoteuser');

        $this->save([
            'remote_commands_enabled' => 'yes', 'vldashboard_url' => 'https://dashboard.example.org',
        ] + self::confirmed('remote_commands_enabled', 'no', 'yes'));

        self::assertSame('no', $this->setting('remote_commands_enabled')[0]);
        self::assertStringStartsWith('The settings changed after you opened this page.', $_SESSION['alertMsg']);
    }

    /** createIfMissing() also sends a key that somebody put on this server by hand. */
    #[RunInSeparateProcess]
    public function testAKeyThatTheLabsDoNotHaveNeedsTheConfirmation(): void
    {
        $this->actAs('remoteuser');
        $key = base64_encode(str_repeat('k', 32));
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET value = ?, remote_sync_needed = 'no' WHERE name = 'key'",
            [$key]
        );

        $answer = $this->save(['previewSharedChanges' => '1', 'display_encrypt_pii_option' => 'yes']);

        $changes = json_decode($answer, true, flags: JSON_THROW_ON_ERROR)['changes'];
        self::assertSame(['key'], array_column($changes, 'name'));
        self::assertStringNotContainsString($key, $answer);
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function savedSwitches(): iterable
    {
        yield 'another word for yes' => ['remote_commands_enabled', '1', true];
        yield 'on' => ['allow_remote_upgrade', 'on', true];
        yield 'another case' => ['interface_api_enabled', 'YES', true];
        yield 'not a yes for this one' => ['api_facility_scope_enforce', '1', false];
        yield 'nothing saved' => ['remote_commands_enabled', null, false];
    }

    /** The page must show what the server does, or a save of something else switches it. */
    #[DataProvider('savedSwitches')]
    public function testASwitchIsOnWhenTheServerTakesItSo(string $name, ?string $saved, bool $isOn): void
    {
        self::assertSame($isOn, GlobalConfigFormService::isOn($name, $saved));
        self::assertTrue(GlobalConfigFormService::isSame($name, $saved, $isOn ? 'yes' : 'no'));
        self::assertFalse(GlobalConfigFormService::isSame($name, $saved, $isOn ? 'no' : 'yes'));
    }

    #[RunInSeparateProcess]
    public function testThePreviewListsTheChangesAndSavesNothing(): void
    {
        $this->actAs('remoteuser');
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET updated_datetime = NULL WHERE name = 'report_format'"
        );
        $before = $this->allSettings();

        $answer = json_decode($this->save([
            'previewSharedChanges' => '1',
            'remote_commands_enabled' => 'yes',
            'app_menu_name' => 'Other',
            'display_encrypt_pii_option' => 'yes',
            'reportFormat' => [
                'test_type' => ['vl', ''], 'old_template' => ['a.pdf', ''], 'header_margin' => ['20', ''],
            ],
        ]), true, flags: JSON_THROW_ON_ERROR);

        self::assertNull($answer['refused']);
        $changes = array_column($answer['changes'], null, 'name');
        self::assertSame(['key', 'remote_commands_enabled', 'report_format'], $this->sorted(array_keys($changes)));
        self::assertSame(
            ['name' => 'remote_commands_enabled', 'label' => 'Remote Commands Enabled', 'old' => 'no', 'new' => 'yes'],
            $changes['remote_commands_enabled']
        );
        self::assertSame(['old' => '', 'new' => 'vl (header margin 20)'], array_intersect_key(
            $changes['report_format'],
            ['old' => 1, 'new' => 1]
        ));
        self::assertSame('Patient Encryption Key', $changes['key']['label']);
        self::assertSame($before, $this->allSettings());
        self::assertArrayNotHasKey('alertMsg', $_SESSION);
    }

    #[RunInSeparateProcess]
    public function testBothWarningsAreShown(): void
    {
        $this->actAs('vluser');

        $this->save(['not_a_setting' => 'x', 'data_sync_interval' => '0']);

        self::assertStringContainsString('missing from the database: not_a_setting', $_SESSION['alertMsg']);
        self::assertStringContainsString('not allowed: Sync Requests', $_SESSION['alertMsg']);
    }

    /** Each page with barcodes runs this file, so the text must stay text. */
    #[RunInSeparateProcess]
    public function testTheLabelFormatCannotRunAsAScript(): void
    {
        $this->actAs('vluser');
        $folder = VAR_PATH . '/label-format-' . getmypid();
        mkdir($folder);
        $back = (string) getcwd();
        chdir($folder);
        try {
            $this->save(['bar_code_printing' => 'zebra-printer', 'contentFormat' => '^XA`;a();`${b()}^XZ']);
        } finally {
            chdir($back);
        }

        self::assertSame(
            'let zebraFormat = `^XA;a();$\\{b()}^XZ`;',
            file_get_contents("$folder/public/uploads/barcode-formats/zebra-format.js")
        );
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function values(): iterable
    {
        yield 'days' => ['data_sync_interval', '45', true];
        yield 'a sync of no days' => ['data_sync_interval', '0', false];
        yield 'no number' => ['data_sync_interval', '', false];
        yield 'too many days' => ['data_sync_interval', '3651', false];
        yield 'never renew' => ['api_token_renewal_days', '0', true];
        yield 'less than never' => ['api_token_renewal_days', '-1', false];
        yield 'part of a day' => ['api_token_renewal_days', '1.5', false];
        yield 'another word' => ['interface_api_enabled', 'maybe', false];
        yield 'another case of the name' => ['INTERFACE_API_ENABLED', 'maybe', false];
        yield 'yes' => ['interface_api_enabled', 'yes', true];
    }

    #[DataProvider('values')]
    #[RunInSeparateProcess]
    public function testASaveRefusesAValueThatTheSettingCannotHave(string $name, string $value, bool $saves): void
    {
        $this->actAs('vluser');
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = '30' WHERE name LIKE '%days'
            OR name = 'data_sync_interval'");
        $before = $this->setting($name)[0];

        $this->save([$name => $value, 'app_menu_name' => 'Other']);

        self::assertSame($saves ? $value : $before, $this->setting($name)[0]);
        self::assertSame('Other', $this->setting('app_menu_name')[0], 'The other settings are saved.');
        self::assertSame($saves, $_SESSION['alertMsg'] === 'Configuration updated successfully');
    }

    /** @return iterable<string, array{string, bool, ?string}> */
    public static function servers(): iterable
    {
        yield 'an STS' => ['remoteuser', true, 'Sent to all labs'];
        yield 'a lab' => ['vluser', false, 'The STS can replace this value'];
        yield 'a server alone' => ['standalone', false, null];
    }

    /** @return iterable<string, array{string, ?string, ?string, ?string}> server, token, refused at, words */
    public static function connections(): iterable
    {
        yield 'a token the STS accepts' => ['vluser', 'the-secret-token', null, 'Connected Last sync: 02-Jan-2027'];
        yield 'a token the STS refused' => ['vluser', 'the-secret-token', '2027-01-01 10:00:00', 'Not connected Last'];
        yield 'no token' => ['vluser', null, null, 'Not connected Last sync: 02-Jan-2027'];
        yield 'an STS connects to no STS' => ['remoteuser', 'the-secret-token', null, null];
    }

    #[DataProvider('connections')]
    public function testALabSeesWhetherItIsConnectedToItsSts(
        string $server,
        ?string $token,
        ?string $refusedAt,
        ?string $words
    ): void {
        $this->actAs($server);
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM system_config WHERE name = 'sc_testing_lab_id'");
        $db->insert('system_config', ['display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => '16']);
        $db->rawQuery('DELETE FROM s_vlsm_instance');
        $db->insert('s_vlsm_instance', [
            'vlsm_instance_id' => 'here', 'sts_token' => $token, 'sts_token_refused_at' => $refusedAt,
            'last_remote_requests_sync' => '2027-01-02 09:30:00',
        ]);
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            @mkdir(WEB_ROOT . '/assets/js', 0777, true);
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }

        $body = LegacyAppHarness::runPageInProcess(self::PAGE, [], [
            'userId' => 'saver', 'roleId' => 1, 'accessType' => 'collection-site', 'csrf_token' => 'token',
            'instanceId' => 'here', 'privileges' => [self::PAGE => self::PAGE],
        ], [])['body'];

        $isShown = preg_match('/id="stsConnection">(.*?)<\/p>/s', $body, $row);
        self::assertSame($words === null ? 0 : 1, $isShown);
        if ($words !== null) {
            self::assertStringStartsWith($words, trim((string) preg_replace('/\s+/', ' ', strip_tags($row[1]))));
        }
        self::assertSame(str_starts_with((string) $words, 'Not'), str_contains($body, 'intelis sts-setup'));
        self::assertStringNotContainsString('the-secret-token', $body);
        $heading = $server === 'remoteuser' ? 'Sync with Labs' : 'Sync with the STS';
        self::assertStringContainsString("<h4>$heading</h4>", $body);
    }

    #[TestWith(['', 'a-token', 'Off'])]
    #[TestWith(['https://sc.example', null, 'Not connected yet'])]
    #[TestWith(['https://sc.example', 'a-token', 'Connected'])]
    public function testThePageShowsWhetherTheDashboardGetsData(string $url, ?string $token, string $words): void
    {
        $this->actAs('remoteuser');
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'vldashboard_url'", [$url]);
        $db->rawQuery('DELETE FROM s_vlsm_instance');
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'here', 'sc_api_token' => $token]);
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            @mkdir(WEB_ROOT . '/assets/js', 0777, true);
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }

        $body = LegacyAppHarness::runPageInProcess(self::PAGE, [], [
            'userId' => 'saver', 'roleId' => 1, 'accessType' => 'collection-site', 'csrf_token' => 'token',
            'instanceId' => 'here', 'privileges' => [self::PAGE => self::PAGE],
        ], [])['body'];

        self::assertSame(1, preg_match('/id="dashboardConnection">(.*?)<\/p>/s', $body, $row));
        self::assertSame($words, trim(strip_tags($row[1])));
        self::assertStringNotContainsString('a-token', $body);
    }

    /** @return iterable<string, array{string, ?string, string, bool}> setting, saved, sent, on */
    public static function switches(): iterable
    {
        yield 'yes' => ['user_review_approve', 'yes', 'yes', true];
        yield 'no' => ['user_review_approve', 'no', 'no', false];
        yield 'never saved' => ['user_review_approve', null, '', false];
        yield 'another word for yes' => ['remote_commands_enabled', '1', 'yes', true];
        yield 'another word for no' => ['remote_commands_enabled', '0', 'no', false];
        yield 'on until someone turns it off' => ['track_page_usage', null, '', true];
    }

    /** A save without a touch must be accepted, and must change nothing. */
    #[DataProvider('switches')]
    public function testAnUntouchedSwitchChangesNothing(string $name, ?string $saved, string $sent, bool $isOn): void
    {
        $this->actAs('vluser');
        LegacyAppHarness::db()->rawQuery('UPDATE global_config SET value = ? WHERE name = ?', [$saved, $name]);
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            @mkdir(WEB_ROOT . '/assets/js', 0777, true);
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }

        $body = LegacyAppHarness::runPageInProcess(self::PAGE, [], [
            'userId' => 'saver', 'roleId' => 1, 'accessType' => 'collection-site', 'csrf_token' => 'token',
            'instanceId' => 'here', 'privileges' => [self::PAGE => self::PAGE],
        ], ['e' => '1'])['body'];

        $pattern = '/name="' . $name . '" value="(\w*)" \/>\s*<input type="checkbox"([^>]*)>/';
        self::assertSame(1, preg_match($pattern, $body, $switch));
        self::assertSame($sent, $switch[1]);
        self::assertSame($isOn, str_contains($switch[2], 'checked'));
        self::assertTrue(GlobalConfigFormService::isAllowed($name, $sent));
        self::assertTrue(GlobalConfigFormService::isSame($name, $saved, $sent));
    }

    #[DataProvider('servers')]
    public function testThePageShowsTheFieldsAndNeverTheKeys(string $instance, bool $isSts, ?string $note): void
    {
        $this->actAs($instance);
        $keys = [
            'key' => 'the-secret-patient-key-of-32-byt',
            'smart_connect_enrollment_key' => 'st_0123456789abcdefQZ',
        ];
        foreach ($keys as $name => $value) {
            LegacyAppHarness::db()->rawQuery('UPDATE global_config SET value = ? WHERE name = ?', [$value, $name]);
        }
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            @mkdir(WEB_ROOT . '/assets/js', 0777, true);
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }

        $page = LegacyAppHarness::runPageInProcess(self::PAGE, [], [
            'userId' => 'saver', 'roleId' => 1, 'accessType' => 'collection-site', 'csrf_token' => 'token',
            'instanceId' => 'here', 'privileges' => [self::PAGE => self::PAGE],
        ], ['e' => '1']);

        self::assertSame(200, $page['status'], substr($page['body'], 0, 2000));
        $body = $page['body'];
        foreach (
            [
                'auto_approve_interface_results', 'data_sync_interval', 'covid19_tests_table_in_results_pdf',
                'generic_tests_table_in_results_pdf', 'interface_api_enabled', 'api_token_renewal_days',
                'remote_commands_enabled', 'allow_remote_upgrade',
            ] as $name
        ) {
            self::assertSame(1, substr_count($body, "name=\"$name\""), $name);
        }
        self::assertSame($isSts ? 1 : 0, substr_count($body, 'name="api_facility_scope_enforce"'));
        foreach ($keys as $name => $value) {
            self::assertStringNotContainsString($value, $body);
            self::assertStringNotContainsString("name=\"$name\"", $body);
        }
        self::assertSame($instance === 'vluser' ? 0 : 1, substr_count($body, 'name="newSmartConnectKey"'));
        self::assertStringContainsString((string) GlobalConfigFormService::keyId($keys['key']), $body);
        self::assertStringContainsString('••••••••QZ', $body);
        foreach (['Sent to all labs', 'The STS can replace this value'] as $text) {
            self::assertSame($text === $note, preg_match('/const note = .*' . $text . '/', $body) === 1
                && !str_contains($body, 'const names = [];'), $text);
        }
        preg_match_all('/<h[23] class="(?:config-part|panel)-title">([^<]+)</', $body, $titles);
        self::assertSame([
            'General', 'Country and Language', 'Users and Privacy', 'Samples and Results', 'Printing and Export',
            'Connections', 'Tests', 'Viral Load Settings', 'EID Settings', 'CD4 Settings', 'TB Settings',
            'Hepatitis Settings', 'Covid-19 Settings', 'Custom Tests Settings',
        ], $titles[1]);
        // The filter is there only when the server shares settings with others.
        self::assertSame($note === null ? 0 : 1, substr_count($body, 'type="checkbox" id="onlySharedSettings"'));
        $named = '/<(?:input|select|textarea)\b[^>]*?\sname="(\w*sample_code_prefix|covid19Pos\w+)"/';
        preg_match_all($named, $body, $names);
        self::assertSame([
            'sample_code_prefix', 'eid_sample_code_prefix', 'cd4_sample_code_prefix', 'tb_sample_code_prefix',
            'hepatitis_sample_code_prefix', 'covid19_sample_code_prefix',
            'covid19PositiveConfirmatoryTestsRequiredByCentralLab',
        ], $names[1]);
        // One number for the three fields of the first row, or its PDF does not go with its test.
        foreach (['test_type', 'report_template', 'header_margin'] as $field) {
            self::assertStringContainsString("name=\"reportFormat[$field][0]\"", $body);
        }
        self::assertSame($isSts, str_contains(
            $body,
            "if (true || $('#newSmartConnectKey').val() || isDashboardUrlNew()) {"
        ));
    }

    private const string NEW_KEY = 'efa3b006d6f58580e5d4305e81843ba7&<x';

    /** @return iterable<string, array{string, list<array{int, string}>, ?string, ?string}> server, answers, key, token */
    public static function keyAnswers(): iterable
    {
        $accepted = [201, '{"data":{"token":"new-token"}}'];
        yield 'an accepted key' => ['standalone', [$accepted], self::NEW_KEY, 'new-token'];
        yield 'a wrong key' => ['standalone', [[401, '{}']], 'old-key', 'old-token'];
        yield 'a dashboard without a key' => ['standalone', [[403, '{}']], 'old-key', 'old-token'];
        yield 'no dashboard' => ['standalone', [[404, '']], 'old-key', 'old-token'];
        yield 'a broken dashboard' => ['standalone', [[502, '']], 'old-key', 'old-token'];
        yield 'no token in the answer' => ['standalone', [[201, '{}']], 'old-key', 'old-token'];
        // No answer is prepared, so a request would fail the test.
        yield 'a lab gets its key from the STS' => ['vluser', [], 'old-key', 'old-token'];
    }

    /** @param list<array{int, string}> $answers */
    #[DataProvider('keyAnswers')]
    #[RunInSeparateProcess]
    public function testOnlyAKeyThatTheDashboardAcceptsIsSaved(
        string $server,
        array $answers,
        string $key,
        string $token
    ): void {
        $this->actAs($server);
        $requests = $this->dashboard($answers);

        $this->save(['newSmartConnectKey' => self::NEW_KEY, 'sample_type' => 'changed']);

        self::assertSame($key, $this->setting('smart_connect_enrollment_key')[0]);
        self::assertSame($token, LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sc_api_token'));
        self::assertCount(count($answers), $requests);
        $isSaved = $key === self::NEW_KEY || $server === 'vluser';
        self::assertSame($isSaved, $_SESSION['alertMsg'] === 'Configuration updated successfully');
        self::assertSame($isSaved, !str_ends_with((string) $_SESSION['alertMsg'], 'Nothing was saved.'));
        if ($answers !== []) {
            $sent = json_decode((string) $requests[0]['request']->getBody(), true);
            self::assertSame([self::NEW_KEY, 'here'], [$sent['enrollment_key'], $sent['instance_uuid']]);
            self::assertSame('https://sc.example/api/v2/enroll', (string) $requests[0]['request']->getUri());
        }
        $log = json_encode(LegacyAppHarness::db()->rawQuery('SELECT * FROM activity_log'));
        self::assertStringNotContainsString(substr(self::NEW_KEY, 0, 32), (string) $log);
    }

    #[RunInSeparateProcess]
    public function testTheCheckOfTheFieldConnectsAndSavesNoSetting(): void
    {
        $this->actAs('remoteuser');
        $requests = $this->dashboard([[201, '{"data":{"token":"new-token"}}']]);

        $answer = json_decode($this->save([
            'checkSmartConnectKey' => '1', 'newSmartConnectKey' => self::NEW_KEY,
            'vldashboard_url' => 'https://sc.example/',
        ]), true);

        self::assertSame(['problem' => null], $answer);
        self::assertSame('old-key', $this->setting('smart_connect_enrollment_key')[0]);
        // The dashboard has replaced the old token by now.
        self::assertSame('new-token', LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sc_api_token'));
        self::assertCount(1, $requests);
    }

    #[RunInSeparateProcess]
    public function testAKeyForAnotherDashboardLeavesTheTokenOfThisOneUntilTheSave(): void
    {
        $this->actAs('standalone');
        $this->dashboard([[201, '{"data":{"token":"new-token"}}']]);

        $this->save([
            'checkSmartConnectKey' => '1', 'newSmartConnectKey' => self::NEW_KEY,
            'vldashboard_url' => 'https://other.example',
        ]);

        self::assertSame('old-token', LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sc_api_token'));
    }

    /** The save after the preview does not connect again, and needs the confirmation for this key. */
    #[TestWith([self::NEW_KEY, 'old-key', true])]
    #[TestWith(['another-key-that-also-ends-with-x<x', 'old-key', false])]
    #[TestWith([self::NEW_KEY, 'key-old', false])]
    #[RunInSeparateProcess]
    public function testAnStsSendsTheLabsOnlyTheKeyThatWasConfirmed(
        string $confirmedKey,
        string $replacedKey,
        bool $saves
    ): void {
        $this->actAs('remoteuser');
        $requests = $this->dashboard([]);
        $changes = ['smart_connect_enrollment_key' => ['old' => '••••••••', 'new' => '••••••••<x']];
        $checked = hash('sha256', "https://sc.example\n" . self::NEW_KEY);

        $this->save([
            'newSmartConnectKey' => self::NEW_KEY, 'confirmAllLabs' => 'ALL LABS',
            'confirmedChanges' => GlobalConfigFormService::changesId(
                $changes,
                [],
                [hash('sha256', $replacedKey), hash('sha256', $confirmedKey)]
            ),
        ], ['smartConnectKey' => [
            'checked' => $checked, 'token' => 'new-token', 'tokenId' => hash('sha256', 'old-token'),
        ]]);

        self::assertSame(
            $saves ? [self::NEW_KEY, 'saver'] : ['old-key', 'nobody'],
            $this->setting('smart_connect_enrollment_key')
        );
        self::assertCount(0, $requests);
    }

    /** Another user connected after the check, so its token is no longer valid. */
    #[RunInSeparateProcess]
    public function testAnOldCheckOfAKeyIsRepeatedAtTheSave(): void
    {
        $this->actAs('standalone');
        $requests = $this->dashboard([[201, '{"data":{"token":"new-token"}}']]);

        $this->save(['newSmartConnectKey' => self::NEW_KEY], ['smartConnectKey' => [
            'checked' => hash('sha256', "https://sc.example\n" . self::NEW_KEY),
            'token' => 'stale-token', 'tokenId' => hash('sha256', 'the-token-at-the-check'),
        ]]);

        self::assertCount(1, $requests);
        self::assertSame('new-token', LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sc_api_token'));
    }

    #[TestWith(['https://sc.example/', 'old-token'])]
    #[TestWith(['https://SC.example', 'old-token'])]
    #[TestWith(['https://sc.example/second', null])]
    #[TestWith(['https://other.example', null])]
    #[TestWith(['', null])]
    #[RunInSeparateProcess]
    public function testTheTokenOfADashboardIsNotKeptForAnotherOne(string $url, ?string $token): void
    {
        $this->actAs('standalone');
        $this->dashboard([self::DASHBOARD]);

        $this->save(['vldashboard_url' => $url]);

        self::assertSame($token, LegacyAppHarness::db()->getValue('s_vlsm_instance', 'sc_api_token'));
    }

    private const array DASHBOARD = [200, '{"status":"success","message":"Smart Connect API is reachable"}'];

    /** @return iterable<string, array{string, list<array{int, string}>, ?string}> URL, answers, problem */
    public static function dashboardUrls(): iterable
    {
        $new = 'https://other.example/dashboard/';
        $other = '{"status":"success","message":"OK"}';
        $notFound = 'No dashboard found at this URL.';
        $noAnswer = 'The dashboard could not be reached. Please try again.';
        yield 'Smart Connect' => [$new, [self::DASHBOARD], null];
        yield 'InteLIS or an old dashboard' => [$new, [[404, '{"error":{"code":404}}']], $notFound];
        yield 'a page of other software' => [$new, [[200, '<html></html>']], $notFound];
        yield 'the health page of other software' => [$new, [[200, $other]], $notFound];
        $unwell = '{"status":"error","message":"Smart Connect is unavailable"}';
        yield 'Smart Connect with a problem' => [$new, [[200, $unwell]], $notFound];
        yield 'a broken server' => [$new, [[502, '']], $noAnswer];
        // No answer is prepared for these, so a request would be counted.
        yield 'not a URL' => ['dashboard', [], $notFound];
        yield 'another scheme' => ['ftp://other.example', [], $notFound];
        yield 'a URL with a fragment' => ['https://other.example/api/v2/health#a', [], $notFound];
        yield 'a URL with a query' => ['https://other.example/?a=b', [], $notFound];
        yield 'only a slash' => ['/', [], $notFound];
        yield 'the saved URL' => ['https://sc.example/', [], null];
        yield 'no URL' => ['', [], null];
    }

    /** @param list<array{int, string}> $answers */
    #[DataProvider('dashboardUrls')]
    #[RunInSeparateProcess]
    public function testOnlyAUrlWhereSmartConnectAnswersIsSaved(string $url, array $answers, ?string $problem): void
    {
        $this->actAs('standalone');
        $requests = $this->dashboard($answers);
        $sampleType = $this->setting('sample_type')[0];
        self::assertNotSame('changed', $sampleType);

        $this->save(['vldashboard_url' => $url, 'sample_type' => 'changed']);

        self::assertSame($problem === null ? 'changed' : $sampleType, $this->setting('sample_type')[0]);

        self::assertSame($problem === null ? $url : 'https://sc.example', $this->setting('vldashboard_url')[0]);
        self::assertSame(
            $problem === null ? 'Configuration updated successfully' : "$problem Nothing was saved.",
            $_SESSION['alertMsg']
        );
        self::assertCount(count($answers), $requests);
        if ($answers !== []) {
            self::assertSame(
                'https://other.example/dashboard/api/v2/health',
                (string) $requests[0]['request']->getUri()
            );
        }
    }

    #[RunInSeparateProcess]
    public function testASlashIsRefusedAlsoWhenNoUrlIsSaved(): void
    {
        $this->actAs('standalone');
        $requests = $this->dashboard([]);
        LegacyAppHarness::db()->rawQuery("UPDATE global_config SET value = '' WHERE name = 'vldashboard_url'");

        $this->save(['vldashboard_url' => '///']);

        self::assertSame('', $this->setting('vldashboard_url')[0]);
        self::assertSame('No dashboard found at this URL. Nothing was saved.', $_SESSION['alertMsg']);
        self::assertCount(0, $requests);
    }

    #[TestWith(['checkDashboardUrl', 'problem', 'No dashboard found at this URL.'])]
    #[TestWith(['previewSharedChanges', 'refused', 'No dashboard found at this URL. Nothing was saved.'])]
    #[RunInSeparateProcess]
    public function testThePageAsksAboutTheUrlWithoutASave(string $question, string $answerName, string $text): void
    {
        $this->actAs('remoteuser');
        $this->dashboard([[404, '']]);

        $answer = json_decode($this->save([$question => '1', 'vldashboard_url' => 'https://other.example']), true);

        self::assertSame($text, $answer[$answerName]);
        self::assertSame('https://sc.example', $this->setting('vldashboard_url')[0]);
    }

    #[TestWith(['standalone', 'checkSmartConnectKey', 'problem'])]
    #[TestWith(['remoteuser', 'previewSharedChanges', 'refused'])]
    #[RunInSeparateProcess]
    public function testAKeyWithBrokenCharactersIsRefusedWithoutARequest(
        string $server,
        string $question,
        string $answerName
    ): void {
        $this->actAs($server);
        $requests = $this->dashboard([]);

        $body = $this->save([$question => '1', 'newSmartConnectKey' => "efa3b006d6f58580\xC3\x28"]);
        $answer = json_decode($body, true);

        self::assertStringStartsWith('The dashboard does not accept this key.', (string) $answer[$answerName]);
        self::assertCount(0, $requests);
    }

    /**
     * @param list<array{int, string}> $answers
     * @return ArrayObject<int, array<string, mixed>> the requests that the dashboard gets
     */
    private function dashboard(array $answers): ArrayObject
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('DELETE FROM s_vlsm_instance');
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'here', 'sc_api_token' => 'old-token']);
        $saved = ['vldashboard_url' => 'https://sc.example', 'smart_connect_enrollment_key' => 'old-key'];
        foreach ($saved as $name => $value) {
            $db->rawQuery(
                "UPDATE global_config SET value = ?, remote_sync_needed = 'yes' WHERE name = ?",
                [$value, $name]
            );
        }
        $requests = new ArrayObject();
        $stack = HandlerStack::create(new MockHandler(array_map(
            static fn(array $answer): Response => new Response($answer[0], [], $answer[1]),
            $answers
        )));
        $stack->push(Middleware::history($requests));
        $general = ContainerRegistry::get(CommonService::class);
        $api = new ApiService($general, new Client(['handler' => $stack]), maxRetries: 0);
        ContainerRegistry::getContainer()->set(
            SmartConnectService::class,
            new SmartConnectService($db, $general, $api)
        );
        return $requests;
    }

    public function testTheShortIdOfAKeyTellsNothingAboutIt(): void
    {
        self::assertNull(GlobalConfigFormService::keyId(' '));
        $id = (string) GlobalConfigFormService::keyId('a');
        self::assertMatchesRegularExpression('/^[0-9A-F]{4}-[0-9A-F]{4}$/', $id);
        self::assertNotSame(GlobalConfigFormService::keyId('a'), GlobalConfigFormService::keyId('b'));
        self::assertSame('', GlobalConfigFormService::keyEnd('123456789012345'));
        self::assertSame('56', GlobalConfigFormService::keyEnd('1234567890123456'));
    }

    public function testTheNewTextsAreInFrench(): void
    {
        $files = ['edit-global-config.php', 'global-config-helper.php'];
        $texts = [];
        foreach ($files as $file) {
            $code = (string) file_get_contents(APPLICATION_PATH . "/global-config/$file");
            preg_match_all('/_(?:html|js)?[tT]ranslate\(\s*(?:"([^"]+)"|\'([^\']+)\')/', $code, $found);
            $texts = [...$texts, ...array_filter([...$found[1], ...$found[2]])];
        }
        self::assertContains('This will change all labs', $texts);
        foreach (['fr_FR', 'fr_CM'] as $locale) {
            $catalog = TranslationCatalog::get($locale);
            $missing = array_filter(array_unique($texts), static fn(string $text): bool => empty($catalog[$text]));
            self::assertSame([], array_values($missing), $locale);
        }
    }

    /**
     * @param list<string> $files
     * @param array<mixed> $templates
     * @return array<string, string> what the page sends once the user typed ALL LABS
     */
    private static function confirmed(
        string $name,
        string $old,
        string $new,
        array $files = [],
        array $templates = []
    ): array {
        $changes = [$name => ['old' => $old, 'new' => $new]];

        return [
            'confirmAllLabs' => 'ALL LABS',
            'confirmedChanges' => GlobalConfigFormService::changesId($changes, $files, $templates),
        ];
    }

    private function actAs(string $instance): void
    {
        LegacyAppHarness::db()->insert('system_config', [
            'display_name' => 'User Type', 'name' => 'sc_user_type', 'value' => $instance,
        ]);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $session
     * @param array<string, mixed> $files
     */
    private function save(array $post, array $session = [], array $files = []): string
    {
        LegacyAppHarness::withSession($session + [
            'userId' => 'saver', 'roleId' => 1, 'accessType' => 'collection-site',
            'privileges' => [self::PAGE => self::PAGE],
        ]);
        $request = LegacyAppHarness::withPost($post, '/global-config/global-config-helper.php');
        if ($files !== []) {
            $request = $request->withUploadedFiles($files);
            AppRegistry::set('request', $request);
        }
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    /** @return array{0: ?string, 1: ?string} the value and who last changed it */
    private function setting(string $name): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT value, updated_by FROM global_config WHERE name = ?',
            [$name]
        );
        return [$row['value'], $row['updated_by']];
    }

    /** @return list<array<string, mixed>> */
    private function allSettings(): array
    {
        return LegacyAppHarness::db()->rawQuery('SELECT * FROM global_config ORDER BY name');
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function sorted(array $names): array
    {
        sort($names);
        return $names;
    }
}
