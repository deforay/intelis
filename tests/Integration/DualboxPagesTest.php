<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/** The pages where the user moves choices between two lists, and what they save. */
final class DualboxPagesTest extends TestCase
{
    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['instance-name' => '', 'modules' => ['vl' => true, 'generic-tests' => true]]);
        }
        defined('VERSION') || define('VERSION', '0.0.0');
        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        MiscUtility::makeDirectory(WEB_ROOT . '/assets/js', 0777, true);
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_dualbox_pages_test'), [
            's_vlsm_instance', 'system_config', 'global_config', 'other_config', 'activity_log', 'roles',
            'user_details', 's_app_menu', 'privileges', 'roles_privileges_map', 'track_api_requests',
            'facility_details', 'geographical_divisions', 'testing_labs', 'health_facilities', 'r_sample_status',
            'form_vl', 'r_vl_sample_type', 'r_vl_results', 'form_generic', 'r_generic_sample_types', 'r_test_types',
            'batch_details', 'instruments', 'user_facility_map', 'specimen_manifests',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        foreach ([1 => 2, 2 => 2, 11 => 1] as $id => $type) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Facility $id", 'facility_type' => $type,
                'status' => 'active', 'facility_emails' => "f$id@example.org",
            ]);
        }
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Lab user', 'roleId' => 1, 'accessType' => 'testing-lab', 'labId' => 1,
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test', 'landingPage' => '/',
        ]);
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function html(ServerRequestInterface $request): string
    {
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return (string) $handler->handle($request)->getBody();
    }

    /** @param array<string, string> $query */
    private static function page(string $path, array $query = []): string
    {
        $_GET = $query;
        return self::html((new ServerRequestFactory())->createServerRequest('GET', $path)
            ->withQueryParams($query)->withHeader('User-Agent', 'intelis-tests'));
    }

    /** No choice means that the result is for every instrument. So a damaged list must not save. */
    #[RunInSeparateProcess]
    #[TestWith(['["ins1","ins2"]', '["ins1","ins2"]'])]
    #[TestWith(['ins1,ins2', '["ins1","ins2"]'])]
    #[TestWith(['[]', null])]
    #[TestWith(['["ins1"', '["old"]', 400])]
    #[TestWith(['"ins1","ins2"]', '["old"]', 400])]
    #[TestWith(['{}', '["old"]', 400])]
    public function testAResultKeepsTheChosenInstruments(string $posted, ?string $saved, int $refusal = 0): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('r_vl_results', [
            'result_id' => 9, 'result' => 'Target', 'status' => 'active', 'available_for_instruments' => '["old"]',
        ]);
        $code = 0;
        try {
            self::html(LegacyAppHarness::withPost([
                'resultId' => base64_encode('9'), 'resultName' => 'Target', 'resultStatus' => 'active',
                'interpretation' => 'suppressed', 'selectedInstruments' => $posted,
            ], '/vl/reference/save-vl-results-helper.php'));
        } catch (SystemException $e) {
            $code = $e->getCode();
        }

        self::assertSame($refusal, $code);
        $value = $db->rawQueryOne('SELECT available_for_instruments v FROM r_vl_results WHERE result_id = 9')['v'];
        self::assertSame($saved === null ? null : json_decode($saved), $value === null ? null : json_decode($value));
    }

    /** The user chooses the facility that gets the email, by its email address. */
    #[RunInSeparateProcess]
    public function testTheResultEmailPageOpensWithAVlFacility(): void
    {
        LegacyAppHarness::db()->insert('health_facilities', ['test_type' => 'vl', 'facility_id' => 11]);

        $html = self::page('/vl/results/email-results.php');

        self::assertStringContainsString('data-email="f11@example.org"', $html);
        self::assertStringNotContainsString('data-email="f2@example.org"', $html);
        self::assertStringContainsString('name="selectedSamples" data-submit-as="json"', $html);
    }

    /** A page posts no batch field when no batch is chosen. */
    #[RunInSeparateProcess]
    public function testTheEmailSampleListIsEscapedOptions(): void
    {
        $status = ['status_id' => \SAMPLE_STATUS\ACCEPTED, 'status_name' => 'Accepted', 'status' => 'active'];
        LegacyAppHarness::db()->insert('r_sample_status', $status);
        LegacyAppHarness::db()->insert('form_vl', [
            'unique_id' => 'u1', 'vlsm_instance_id' => 'test', 'sample_code' => 'VL-<b>1', 'facility_id' => 11,
            'lab_id' => 1, 'result' => '50', 'result_status' => \SAMPLE_STATUS\ACCEPTED, 'is_result_mail_sent' => 'no',
        ]);
        $filters = array_fill_keys(['facility', 'sType', 'gender', 'pregnant', 'state', 'district'], '');

        $html = trim(self::html(LegacyAppHarness::withPost(
            $filters + ['mailSentStatus' => 'no', 'type' => 'result'],
            '/vl/results/get-request-sample-code-details.php'
        )));

        self::assertMatchesRegularExpression('~^<option value="\d+">VL-&lt;b&gt;1 - Facility 11</option>$~', $html);
    }

    /** The list of a referral has samples of its own Custom Test. */
    #[RunInSeparateProcess]
    public function testTheReferralEditPageKnowsItsCustomTest(): void
    {
        LegacyAppHarness::db()->insert('form_generic', [
            'unique_id' => 'u1', 'vlsm_instance_id' => 'test', 'sample_code' => 'G-1', 'facility_id' => 11,
            'lab_id' => 1, 'test_type' => 7, 'referral_manifest_code' => 'RHPV1', 'referred_to_lab_id' => 2,
            'referred_by_lab_id' => 1, 'reason_for_referral' => 'Second opinion',
            'result_status' => \SAMPLE_STATUS\REFERRED,
        ]);

        $html = self::page('/generic-tests/results/edit-generic-referral.php', [
            'id' => base64_encode('2'), 'code' => base64_encode('RHPV1'),
        ]);

        self::assertMatchesRegularExpression('~id="testType" name="testType"[^>]*value="7"~', $html);
        self::assertStringContainsString('testTypeId: testTypeId', $html);

        LegacyAppHarness::db()->insert('form_generic', [
            'unique_id' => 'u2', 'vlsm_instance_id' => 'test', 'sample_code' => 'G-2', 'facility_id' => 11,
            'lab_id' => 1, 'test_type' => 8, 'result_status' => \SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB,
        ]);
        foreach (['G-3' => ['RHPV1', 2], 'G-4' => [null, null]] as $code => [$manifest, $referredTo]) {
            LegacyAppHarness::db()->insert('form_generic', [
                'unique_id' => $code, 'vlsm_instance_id' => 'test', 'sample_code' => $code, 'facility_id' => 11,
                'lab_id' => 1, 'test_type' => 7, 'referral_manifest_code' => $manifest,
                'referred_to_lab_id' => $referredTo, 'result_status' => \SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB,
            ]);
        }
        $list = self::html(LegacyAppHarness::withPost([
            'type' => 'generic-tests', 'packageCode' => 'RHPV1', 'referralLabId' => '1', 'labId' => '2',
            'testTypeId' => '7',
        ], '/generic-tests/results/get-referral-samples.php'));
        // Every sample of the referral is chosen. A sample that is not in it yet is only offered.
        self::assertSame(1, preg_match_all('~<option value="\d+" selected="selected">G-1 ~', $list));
        self::assertSame(1, preg_match_all('~<option value="\d+" selected="selected">G-3 ~', $list));
        self::assertSame(1, preg_match_all('~<option value="\d+" >G-4 ~', $list));
        self::assertStringNotContainsString('G-2', $list);
    }

    /** The page lists the samples before the mail goes out. It names no sample of another lab. */
    #[RunInSeparateProcess]
    public function testTheConfirmPageListsOnlySamplesTheUserMayEmail(): void
    {
        $db = LegacyAppHarness::db();
        $db->whereEq('name', 'sc_user_type');
        $db->update('system_config', ['value' => 'remoteuser']);
        $_SESSION = ['roleId' => 2, 'instance' => ['type' => 'remoteuser']] + $_SESSION;
        $status = ['status_id' => \SAMPLE_STATUS\ACCEPTED, 'status_name' => 'Accepted', 'status' => 'active'];
        $db->insert('r_sample_status', $status);
        foreach ([1 => 1, 2 => 2] as $id => $labId) {
            $db->insert('form_vl', [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'vlsm_instance_id' => 'test', 'facility_id' => 11,
                'sample_code' => "VL-<b>$id", 'lab_id' => $labId, 'result' => '50',
                'result_status' => \SAMPLE_STATUS\ACCEPTED,
            ]);
        }

        $html = self::html(LegacyAppHarness::withPost([
            'selectedSamples' => '["1","2"]', 'toEmail' => 'f11@example.org', 'toName' => 'Facility 11',
            'reportEmail' => '', 'subject' => 'Results', 'message' => '', 'pdfFile' => 'a.pdf',
        ], '/vl/results/email-results-confirm.php'));

        self::assertStringContainsString('VL-&lt;b&gt;1', $html);
        self::assertStringNotContainsString('<b>2', $html);
        self::assertStringNotContainsString('&gt;2', $html);
        self::assertStringContainsString('name="sample" value="1"', $html);
    }

    #[TestWith(['vl', 'vl'])]
    #[TestWith(['eid', 'eid'])]
    #[TestWith(['tb', 'tb'])]
    #[TestWith(['cd4', 'cd4'])]
    #[TestWith(['covid-19', 'covid19'])]
    #[TestWith(['hepatitis', 'hepatitis'])]
    #[TestWith(['generic-tests', 'generic-tests'])]
    public function testEveryConfirmPageChecksItsSamples(string $folder, string $testType): void
    {
        $page = (string) file_get_contents(APPLICATION_PATH . "/$folder/results/email-results-confirm.php");

        $check = "if (isset(\$sampleResult[0]['sample_code']) && \$testResults->canEmailResults('$testType', [";
        self::assertStringContainsString("\n" . str_repeat(' ', 30) . $check, $page);
    }

    /** A damaged list of fields is refused before the new address and password are saved. */
    #[RunInSeparateProcess]
    #[TestWith(['["Urgency","Sex"]', 'new@example.org', 'Urgency,Sex'])]
    #[TestWith(['[]', 'new@example.org', ''])]
    #[TestWith(['["Urgency"', 'old@example.org', 'Age', 400])]
    #[TestWith(['{}', 'old@example.org', 'Age', 400])]
    public function testTheEmailSettingsAreSavedTogether(
        string $posted,
        string $email,
        string $fields,
        int $refusal = 0
    ): void {
        $db = LegacyAppHarness::db();
        foreach (['rs_email' => 'old@example.org', 'rs_field' => 'Age'] as $name => $value) {
            $row = ['type' => 'result', 'display_name' => $name, 'name' => $name, 'value' => $value];
            $db->insert('other_config', $row);
        }
        $code = 0;
        try {
            self::html(LegacyAppHarness::withPost(
                ['rs_email' => 'new@example.org', 'rs_field' => $posted],
                '/vl/result-mail/edit-test-result-email-config-helper.php'
            ));
        } catch (SystemException $e) {
            $code = $e->getCode();
        }

        $saved = array_column($db->rawQuery('SELECT name, value FROM other_config'), 'value', 'name');
        self::assertSame([$refusal, $email, $fields], [$code, $saved['rs_email'], $saved['rs_field']]);
    }
}
