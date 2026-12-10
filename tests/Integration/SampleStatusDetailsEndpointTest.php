<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Services\SampleStatusDetailsService;
use App\Utilities\ExportJobUtility;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The drilldown behind a VL Sample Status Report slice, driven the way the
 * page drives it.
 *
 * The listing has to hold exactly the samples the slice counted, so the
 * filters the pie is drawn with are carried across and applied the same way;
 * and it has to show the columns that matter for that status.
 *
 * Every test runs in its own process and drives the handler once.
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleStatusDetailsEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_sample_status_details_test';

    private const LAB_ID = 601;
    private const OTHER_LAB_ID = 602;
    private const FACILITY_ID = 603;
    private const OTHER_FACILITY_ID = 604;

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            // Lookup tables first: form_vl holds foreign keys to some of them.
            'r_sample_status', 'facility_details', 'r_vl_sample_type', 'batch_details',
            'r_vl_sample_rejection_reasons', 'r_test_failure_reasons', 'r_vl_test_failure_reasons',
            'roles', 'user_details',
            'form_vl',
            'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_district, facility_type, vlsm_instance_id, status)
             VALUES (" . self::LAB_ID . ", 'Central Lab', 'North', 'Capital', 2, 'test', 'active'),
                    (" . self::OTHER_LAB_ID . ", 'Other Lab', 'South', 'Coast', 2, 'test', 'active'),
                    (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 'Capital', 1, 'test', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name, status) VALUES
                (4, 'Rejected', 'active'), (6, 'Sample Registered at Testing Lab', 'active'),
                (7, 'Accepted', 'active'), (8, 'Awaiting Approval', 'active'), (12, 'Cancelled', 'active')"
        );
        $db->rawQuery("INSERT INTO r_vl_sample_type (sample_id, sample_name, status) VALUES (1, 'Plasma', 'active')");
        $db->rawQuery(
            "INSERT INTO r_vl_sample_rejection_reasons
                (rejection_reason_id, rejection_reason_name, rejection_type, rejection_reason_status)
             VALUES (9, 'Haemolysed', 'general', 'active')"
        );
        $db->rawQuery("INSERT INTO roles (role_id, role_name, role_code, status) VALUES (1, 'Admin', 'AD', 'active')");
        $db->rawQuery(
            "INSERT INTO user_details (user_id, user_name, login_id, password, role_id, status)
             VALUES ('u-approver', 'Ada Approver', 'ada', 'x', 1, 'active')"
        );
        $db->rawQuery(
            "INSERT INTO batch_details (batch_id, batch_code, test_type, batch_status)
             VALUES (1, 'B-001', 'vl', 'completed')"
        );

        // Two waiting at Central Lab, received 10 and 3 days ago; one at the other lab.
        $this->seed(['result_status' => 6, 'lab_id' => self::LAB_ID, 'sample_batch_id' => 1,
            'sample_received_at_lab_datetime' => self::daysAgo(10)]);
        $this->seed(['result_status' => 6, 'lab_id' => self::LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(3)]);
        $this->seed(['result_status' => 6, 'lab_id' => self::OTHER_LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(1)]);
        // A recency sample in the same state, which the VL listing must not show.
        $this->seed(['result_status' => 6, 'lab_id' => self::LAB_ID, 'reason_for_vl_testing' => 9999,
            'sample_received_at_lab_datetime' => self::daysAgo(2)]);
        // Rejected, with a reason, and one whose reason id this install never had.
        $this->seed(['result_status' => 4, 'lab_id' => self::LAB_ID, 'is_sample_rejected' => 'yes',
            'reason_for_sample_rejection' => 9, 'rejection_on' => date('Y-m-d'),
            'sample_rejection_facility' => self::LAB_ID]);
        $this->seed(['result_status' => 4, 'lab_id' => self::LAB_ID, 'is_sample_rejected' => 'yes',
            'reason_for_sample_rejection' => 4040]);
        // Accepted and approved.
        $this->seed(['result_status' => 7, 'lab_id' => self::LAB_ID, 'result' => '<20',
            'sample_tested_datetime' => self::daysAgo(20), 'result_approved_by' => 'u-approver',
            'result_approved_datetime' => self::daysAgo(19)]);
        // Cancelled: counts nowhere, so no slice and no listing.
        $this->seed(['result_status' => 12, 'lab_id' => self::LAB_ID]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $columns */
    private function seed(array $columns): void
    {
        static $sequence = 0;
        $sequence++;

        $row = $columns + [
            'unique_id' => 'uid-' . $sequence,
            'vlsm_instance_id' => 'test',
            'vlsm_country_id' => 1,
            'sample_code' => 'VL' . str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
            'facility_id' => self::FACILITY_ID,
            'specimen_type' => 1,
            'sample_collection_date' => self::daysAgo(30),
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            if (is_string($value) && str_starts_with($value, 'DATE_SUB(')) {
                $values[] = $value;
            } else {
                $values[] = "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
            }
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_vl (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    private static function daysAgo(int $days): string
    {
        return "DATE_SUB(NOW(), INTERVAL $days DAY)";
    }

    /** @return array<string, mixed> */
    private function drive(array $post): array
    {
        $request = LegacyAppHarness::withPost($post + [
            'testType' => 'vl', 'draw' => 1, 'start' => 0, 'length' => 25,
        ], '/reports/get-sample-status-details.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        return $json;
    }

    /** @return array<string, string> one listing row keyed by column */
    private static function keyed(int $status, array $row): array
    {
        return array_combine(array_keys(SampleStatusDetailsService::columns($status)), $row);
    }

    #[RunInSeparateProcess]
    public function testTheWaitingListShowsOnlyVlSamplesInThatStatusLongestWaitingFirst(): void
    {
        $json = $this->drive(['status' => 6]);
        self::assertSame(3, $json['recordsTotal'], json_encode($json));
        self::assertSame(1, $json['draw']);

        $first = self::keyed(6, $json['data'][0]);
        self::assertSame('10', $first['daysWaiting'], 'received 10 days ago, so it waits longest');
        self::assertSame('B-001', $first['batchCode']);
        self::assertSame('Central Lab', $first['lab']);
        self::assertSame('Plasma', $first['sampleType']);
        self::assertArrayNotHasKey('result', $first, 'nothing has been tested yet');
    }

    #[RunInSeparateProcess]
    public function testTheLabFilterCarriesAcrossToTheListing(): void
    {
        $json = $this->drive(['status' => 6, 'labName' => self::LAB_ID]);
        self::assertSame(2, $json['recordsTotal'], 'the other lab and the recency sample are left out');
    }

    #[RunInSeparateProcess]
    public function testTheBatchFilterCarriesAcrossToTheListing(): void
    {
        $json = $this->drive(['status' => 6, 'batchCode' => 'B-001']);
        self::assertSame(1, $json['recordsTotal']);
    }

    #[RunInSeparateProcess]
    public function testTheRecencyListingReadsOnlyRecencySamples(): void
    {
        $json = $this->drive(['status' => 6, 'testType' => 'recency']);
        self::assertSame(1, $json['recordsTotal']);
    }

    #[RunInSeparateProcess]
    public function testRejectedSamplesShowTheirReasonAndNameAnUnknownOne(): void
    {
        $json = $this->drive(['status' => 4, 'order' => [['column' => 0, 'dir' => 'asc']]]);
        self::assertSame(2, $json['recordsTotal']);

        $rows = array_map(static fn(array $row): array => self::keyed(4, $row), $json['data']);
        $reasons = array_column($rows, 'rejectionReason');
        sort($reasons);
        self::assertSame(['Haemolysed', 'Unknown or unreported reason'], $reasons);
        self::assertContains('Central Lab', array_column($rows, 'rejectedBy'));
    }

    #[RunInSeparateProcess]
    public function testAcceptedSamplesShowWhoApprovedAndTheTurnaround(): void
    {
        $json = $this->drive(['status' => 7]);
        $row = self::keyed(7, $json['data'][0]);
        self::assertSame('Ada Approver', $row['approvedBy']);
        self::assertSame('&lt;20', $row['result'], 'values are escaped for the grid');
        self::assertSame('10', $row['turnaround'], 'collected 30 days ago, tested 20 days ago');
    }

    /**
     * A background export runs in the worker with only the session slice the job
     * carries. A user mapped to one facility must get that facility's samples in
     * the file and no other facility's: without the facility map in the slice,
     * the worker would export every facility.
     */
    #[RunInSeparateProcess]
    public function testABackgroundExportKeepsTheUsersFacilityScope(): void
    {
        $otherFacility = self::FACILITY_ID + 1;
        $this->seed(['result_status' => 7, 'lab_id' => self::LAB_ID, 'facility_id' => $otherFacility,
            'sample_code' => 'VL-OTHER-FACILITY', 'result' => '<20']);
        LegacyAppHarness::withSession([
            'userId' => 'u-scoped', 'roleId' => 2, 'accessType' => 'collection-site',
            'privileges' => [], 'modules' => ['vl' => 'vl'], 'facilityMap' => (string) self::FACILITY_ID,
        ]);

        // The job as the page queues it: the session slice the worker restores.
        $id = bin2hex(random_bytes(16));
        $dir = VAR_PATH . '/export-jobs';
        is_dir($dir) || mkdir($dir, 0770, true);
        file_put_contents("$dir/$id.json", json_encode([
            'id' => $id,
            'script' => realpath(APPLICATION_PATH . '/reports/get-sample-status-details.php'),
            'userId' => 'u-scoped',
            'status' => 'queued',
            'processed' => 0,
            'total' => null,
            'countsRows' => true,
            'file' => null,
            'error' => null,
            'claimed' => false,
            'createdAt' => time(),
            'updatedAt' => time(),
            'post' => ['testType' => 'vl', 'status' => '7', 'section' => 'export'],
            'get' => [],
            'session' => ExportJobUtility::sessionSnapshot(),
        ], JSON_THROW_ON_ERROR));
        $_SESSION = [];

        self::assertSame(0, ExportJobUtility::run($id), 'the worker finished the export');

        $job = json_decode((string) file_get_contents("$dir/$id.json"), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('done', $job['status']);
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open((string) $job['file']);
        $codes = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $codes[] = $row->toArray()[0];
            }
        }
        $reader->close();
        unlink((string) $job['file']);

        self::assertCount(2, $codes, 'a heading row and the one accepted sample of the user\'s facility');
        self::assertContains('VL00007', $codes, 'the accepted sample of the user\'s facility');
        self::assertNotContains('VL-OTHER-FACILITY', $codes);
    }

    #[RunInSeparateProcess]
    public function testCancelledSamplesAreNeverListed(): void
    {
        $json = $this->drive(['status' => 12]);
        self::assertSame(0, $json['recordsTotal']);
    }

    #[RunInSeparateProcess]
    public function testSearchNarrowsTheFilteredCountButNotTheTotal(): void
    {
        $json = $this->drive(['status' => 6, 'search' => ['value' => 'VL00002']]);
        self::assertSame(3, $json['recordsTotal']);
        self::assertSame(1, $json['recordsFiltered']);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownTestTypeIsRefused(): void
    {
        $json = $this->drive(['status' => 6, 'testType' => 'form_vl; DROP TABLE form_vl']);
        self::assertArrayHasKey('error', $json);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownStatusIsRefused(): void
    {
        $json = $this->drive(['status' => 99]);
        self::assertArrayHasKey('error', $json);
    }

    /**
     * One column of a listing, every row.
     *
     * @return list<string>
     */
    private static function column(int $status, array $json, string $column): array
    {
        $rows = array_map(static fn(array $row): array => self::keyed($status, $row), $json['data']);
        return array_column($rows, $column);
    }

    /**
     * An STS user mapped to one facility lists only that facility's samples. A
     * sample from another facility, waiting at the same lab, is not theirs.
     */
    #[RunInSeparateProcess]
    public function testAFacilityMappedStsUserListsOnlyTheirFacilities(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, vlsm_instance_id, status)
             VALUES (" . self::OTHER_FACILITY_ID . ", 'Hilltop Clinic', 1, 'test', 'active')"
        );
        $this->seed(['sample_code' => 'OTHER-FACILITY', 'facility_id' => self::OTHER_FACILITY_ID,
            'result_status' => 6, 'lab_id' => self::LAB_ID, 'sample_received_at_lab_datetime' => self::daysAgo(5)]);
        LegacyAppHarness::withSession([
            'userId' => 'sts-user', 'roleId' => 2, 'accessType' => 'collection-site',
            'instance' => ['type' => 'remoteuser'], 'labId' => null,
            'facilityMap' => (string) self::FACILITY_ID,
            'privileges' => ['/reports/sample-status-details.php?testType=vl' => 'yes'],
        ]);

        $json = $this->drive(['status' => 6]);
        self::assertSame(3, $json['recordsTotal'], 'the three VL samples from Riverside Clinic');
        self::assertNotContains('OTHER-FACILITY', self::column(6, $json, 'sampleCode'));
    }

    /**
     * A cloud-LIS lab user lists the samples of their own lab. A sample received
     * at another lab is not theirs.
     */
    #[RunInSeparateProcess]
    public function testACloudLisLabUserListsOnlyTheirLab(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'lab-user', 'roleId' => 2, 'accessType' => 'testing-lab',
            'instance' => ['type' => 'remoteuser'], 'labId' => self::LAB_ID, 'facilityMap' => null,
            'privileges' => ['/reports/sample-status-details.php?testType=vl' => 'yes'],
        ]);

        $json = $this->drive(['status' => 6]);
        self::assertSame(2, $json['recordsTotal'], 'Central Lab\'s two VL samples, not Other Lab\'s');
        self::assertSame(['Central Lab', 'Central Lab'], self::column(6, $json, 'lab'));
    }

    #[RunInSeparateProcess]
    public function testACallerWithoutVlAccessIsRefused(): void
    {
        LegacyAppHarness::withSession(['roleId' => 5, 'privileges' => [], 'modules' => ['eid' => 'eid']]);

        $json = $this->drive(['status' => 6]);
        self::assertArrayHasKey('error', $json);
        self::assertArrayNotHasKey('data', $json);
    }

    #[RunInSeparateProcess]
    public function testThePieSliceCountsWhatItsDrilldownLinkLists(): void
    {
        $request = LegacyAppHarness::withPost(
            ['type' => 'vl', 'labName' => self::LAB_ID, 'sampleCollectionDate' => ''],
            '/vl/program-management/get-sample-status.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();

        // Each slice is printed as a y count followed by its colour and link.
        self::assertSame(
            1,
            preg_match('/y:\s*(\d+),\s*color:\s*\'#[0-9a-f]{6}\',\s*url:\s*"([^"]*status=6[^"]*)"/', $body, $slice),
            $body
        );
        self::assertSame('2', $slice[1], 'Central Lab holds two VL samples waiting; the recency one is not VL');
        $link = json_decode('"' . $slice[2] . '"');
        self::assertStringStartsWith('/reports/sample-status-details.php?testType=vl&status=6&', $link);
        self::assertStringContainsString('labName=' . self::LAB_ID, $link, 'the lab filter travels with the link');
        self::assertStringNotContainsString('status=12', $body, 'cancelled samples get no slice');
    }

    #[RunInSeparateProcess]
    public function testTheDrilldownLinkPutsTheTestTypeFirstForTheAccessCheck(): void
    {
        $url = SampleStatusDetailsService::pageUrl('vl', 4, [
            'sampleCollectionDate' => '01-Jan-2026 to 31-Jan-2026', 'labName' => '7', 'ignored' => 'x',
        ]);
        self::assertStringStartsWith('/reports/sample-status-details.php?testType=vl&status=4&', $url);
        self::assertStringContainsString('labName=7', $url);
        self::assertStringNotContainsString('ignored', $url);
    }
}
