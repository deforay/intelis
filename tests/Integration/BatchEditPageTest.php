<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\FileCacheUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The batch edit page lists every sample of the batch as chosen. The save empties the
 * batch and keeps only the chosen samples, so one that is missing here would be lost.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BatchEditPageTest extends TestCase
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
            define('SYSTEM_CONFIG', [
                'instance-name' => '', 'modules' => ['tb' => true, 'generic-tests' => true],
            ]);
        }
        defined('VERSION') || define('VERSION', '0.0.0');
        // The footer loads the shared scripts from WEB_ROOT, which is empty in tests.
        MiscUtility::makeDirectory(WEB_ROOT . '/assets/js', 0777, true);
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_batch_edit_page_test'), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'roles', 'user_details',
            's_app_menu', 'privileges', 'roles_privileges_map', 'track_api_requests',
            'facility_details', 'geographical_divisions', 'testing_labs', 'health_facilities', 'r_sample_status',
            'form_tb', 'r_tb_sample_type', 'form_generic', 'r_generic_sample_types', 'r_test_types',
            'batch_details', 'instruments', 'r_funding_sources', 'user_facility_map',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        MemoUtility::clear();
        ContainerRegistry::get(FileCacheUtility::class)->clear();
        LegacyAppHarness::withSession([
            'userId' => 'u1', 'userName' => 'Lab user', 'roleId' => 1, 'accessType' => 'testing-lab',
            'instance' => ['type' => 'vluser'], 'instanceId' => 'test', 'landingPage' => '/',
        ]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** TB saves 'N/A' as the rejection reason of a sample that is not rejected. S-3 was rejected later. */
    #[RunInSeparateProcess]
    #[TestWith(['tb', 'form_tb', 'N/A'])]
    #[TestWith(['generic-tests', 'form_generic', null])]
    public function testThePageHasEverySampleOfTheBatch(string $testType, string $table, ?string $reason): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('batch_details', [
            'machine' => '1', 'batch_code' => 'B-1', 'test_type' => $testType, 'position_type' => 'numeric',
            'request_created_datetime' => '2026-09-25 09:00:00',
        ]);
        $batchId = (int) $db->getInsertId();
        foreach (['S-1' => $reason, 'S-2' => null, 'S-3' => '1'] as $code => $savedReason) {
            self::assertNotFalse($db->insert($table, [
                'unique_id' => "U-$code", 'vlsm_instance_id' => 'test', 'sample_code' => $code, 'facility_id' => 11,
                'sample_batch_id' => $batchId, 'result_status' => \SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB,
                'is_sample_rejected' => $code === 'S-3' ? 'yes' : 'no', 'reason_for_sample_rejection' => $savedReason,
            ] + ($testType === 'generic-tests' ? ['test_type' => 7] : [])), $db->getLastError());
        }

        $_GET = ['type' => $testType, 'id' => base64_encode((string) $batchId)];
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/batch/edit-batch.php')
            ->withQueryParams($_GET)->withHeader('User-Agent', 'intelis-tests');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $html = (string) $handler->handle($request)->getBody();

        preg_match_all('/<option value="\d+" data-in-batch="1" selected>(S-\d)/', $html, $chosen);
        sort($chosen[1]);
        self::assertSame(['S-1', 'S-2', 'S-3'], $chosen[1]);
        // The samples that can be added are of the same Custom Test.
        preg_match('/testType: ([^,]*),/', $html, $customTest);
        self::assertSame($testType === 'generic-tests' ? '7' : '', trim($customTest[1], '"\''));
    }

    /**
     * A batch of a Custom Test takes samples of that test only.
     *
     * @param array<string, string> $batch
     */
    #[RunInSeparateProcess]
    #[TestWith([[]])]
    #[TestWith([['batchId' => '1']])]
    public function testTheSampleListHasOneCustomTest(array $batch): void
    {
        $db = LegacyAppHarness::db();
        foreach (['S-7' => 7, 'S-8' => 8] as $code => $customTest) {
            self::assertNotFalse($db->insert('form_generic', [
                'unique_id' => "U-$code", 'vlsm_instance_id' => 'test', 'sample_code' => $code, 'facility_id' => 11,
                'result_status' => \SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB, 'test_type' => $customTest,
            ]), $db->getLastError());
        }
        $request = LegacyAppHarness::withPost([
            'type' => 'generic-tests', 'testType' => '7', 'sortBy' => 'sampleCode', 'sortType' => 'asc',
        ] + $batch, '/batch/get-samples-batch.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $html = (string) $handler->handle($request)->getBody();

        self::assertStringContainsString('S-7', $html);
        self::assertStringNotContainsString('S-8', $html);
    }
}
