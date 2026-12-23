<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The Sample Flow endpoint, driven the way the page drives it, against rows
 * seeded at known points in the pipeline.
 *
 * The stage a sample lands in is read from its milestone timestamps, so each
 * seeded row sets exactly the milestones a real sample would have at that
 * point and nothing else; the test then asserts the row is counted once, in
 * that stage, in the age bucket its most recent milestone puts it in.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can
 * drive it once: every test runs in its own process and drives exactly once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleFlowEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_sample_flow_test';

    private const LAB_ID = 501;
    private const FACILITY_ID = 502;
    private const OTHER_FACILITY_ID = 503;
    private const OTHER_LAB_ID = 504;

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

        // system_config and global_config are read by the scoping checks the
        // service applies to every query; empty is what a plain install has.
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'geographical_divisions',
            'form_eid', 'facility_details', 'r_implementation_partners', 'r_sample_status', 'instruments',
            'system_config', 'global_config',
        ]);
        // Superadmin: the endpoint's privilege guard passes, and no lab or
        // facility scoping narrows what it counts.
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_district, facility_type, vlsm_instance_id, status)
             VALUES (" . self::LAB_ID . ", 'Central Lab', 'North', 'Capital', 2, 'test', 'active'),
                    (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 'Capital', 1, 'test', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_implementation_partners (i_partner_id, i_partner_name) VALUES (7, 'Partner Seven')"
        );

        $this->seedOneOfEverything();
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * One form_eid row with the given milestones. Every row is collected 100
     * days ago so the collection date never decides the age; the most recent
     * milestone does.
     *
     * @param array<string, mixed> $columns
     */
    private function seed(array $columns): void
    {
        static $sequence = 0;
        $sequence++;

        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S' . str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
            'facility_id' => self::FACILITY_ID,
            'sample_collection_date' => self::daysAgo(100),
            'result_status' => 6,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            if ($value === null) {
                $values[] = 'NULL';
            } elseif (is_string($value) && str_starts_with($value, 'DATE_SUB(')) {
                $values[] = $value;
            } else {
                $values[] = "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
            }
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_eid (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    private static function daysAgo(int $days): string
    {
        return "DATE_SUB(NOW(), INTERVAL $days DAY)";
    }

    /** @return array<string, mixed> decoded JSON */
    private function drive(array $post): array
    {
        $request = LegacyAppHarness::withPost($post, '/reports/get-sample-ageing.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        return $json;
    }

    /** @return array<string, mixed> */
    private function breakdown(string $stage, string $groupBy, array $extra = []): array
    {
        return $this->drive($extra + [
            'section' => 'breakdown', 'testType' => 'eid', 'dateRange' => '', 'stage' => $stage, 'groupBy' => $groupBy,
        ]);
    }

    private function seedOneOfEverything(): void
    {
        // At facility: nothing beyond registration, 100 days ago.
        $this->seed([]);
        // Also at facility: a dispatch date was typed in 20 days ago but no lab
        // has received it. Dispatch is not a tracked stage, but it is a real
        // milestone for the age.
        $this->seed(['sample_dispatched_datetime' => self::daysAgo(20)]);
        // At lab: received 40 days ago, not tested.
        $this->seed([
            'lab_id' => self::LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(40),
        ]);
        // Back on the bench: tested 3 days ago, failed. Status puts it at the lab.
        $this->seed([
            'lab_id' => self::LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(10),
            'sample_tested_datetime' => self::daysAgo(3),
            'result_status' => 5,
        ]);
        // Awaiting approval: tested 5 days ago with a result, not approved.
        $this->seed([
            'lab_id' => self::LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(9),
            'sample_tested_datetime' => self::daysAgo(5),
            'result' => 'negative',
            'result_status' => 8,
        ]);
        // Awaiting release: approved 70 days ago, no delivery recorded.
        $this->seed([
            'lab_id' => self::LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(80),
            'sample_tested_datetime' => self::daysAgo(75),
            'result' => 'negative',
            'result_status' => 7,
            'result_approved_datetime' => self::daysAgo(70),
        ]);
        // Released by e-mail: no print or dispatch, mail sent.
        $this->seed([
            'lab_id' => self::LAB_ID,
            'sample_tested_datetime' => self::daysAgo(12),
            'result' => 'positive',
            'result_status' => 7,
            'result_approved_datetime' => self::daysAgo(11),
            'result_mail_datetime' => self::daysAgo(10),
        ]);
        // Carries the sent-to-source flag and nothing else. The flag is set on
        // every result a lab syncs up to the central server, so on its own it
        // says the result reached the server, not the facility: this sample is
        // still waiting to be released.
        $this->seed([
            'lab_id' => self::LAB_ID,
            'sample_tested_datetime' => self::daysAgo(12),
            'result' => 'positive',
            'result_status' => 7,
            'result_sent_to_source' => 'sent',
        ]);
        // Exits: rejected by status, rejected by flag alone, expired, lost, cancelled.
        $this->seed(['lab_id' => self::LAB_ID, 'result_status' => 4, 'is_sample_rejected' => 'yes']);
        $this->seed(['is_sample_rejected' => 'yes']);
        $this->seed(['result_status' => 10]);
        $this->seed(['result_status' => 2]);
        $this->seed(['result_status' => 12, 'implementing_partner' => 7]);
        // A receipt date typed in when the facility registered it, as some country
        // forms ask for. The status says no lab has touched it: still at the facility.
        $this->seed(['sample_received_at_lab_datetime' => self::daysAgo(50), 'result_status' => 9]);
        // Edited after approval: back at Awaiting Approval, old approval date kept.
        $this->seed([
            'sample_tested_datetime' => self::daysAgo(6),
            'result' => 'positive',
            'result_status' => 8,
            'result_approved_datetime' => self::daysAgo(5),
        ]);
    }

    #[RunInSeparateProcess]
    public function testEverySeededSampleLandsInExactlyOneStageWithTheRightAge(): void
    {
        $json = $this->drive(['section' => 'flow', 'testType' => 'eid', 'dateRange' => '']);
        self::assertArrayHasKey('flow', $json, json_encode($json));
        $flow = $json['flow'];

        self::assertSame(
            3,
            $flow['atFacility']['total'],
            'the untouched one, the dispatched one and the one with a facility-typed receipt date'
        );
        self::assertSame(1, $flow['atFacility']['b4'], 'collected 100 days ago, nothing since');
        self::assertSame(1, $flow['atFacility']['b2'], 'dispatched 20 days ago, so 20 days waiting');
        self::assertArrayNotHasKey('inTransit', $flow, 'dispatch is not a tracked stage on this system');

        self::assertSame(2, $flow['atLab']['total'], 'received-not-tested plus the failed one');
        $atLabStatuses = array_column($flow['atLab']['statuses'], 'total', 'id');
        ksort($atLabStatuses);
        self::assertSame([5 => 1, 6 => 1], $atLabStatuses, 'each stage lists the app statuses it holds');
        self::assertSame(1, $flow['atLab']['b3'], 'received 40 days ago');
        self::assertSame(1, $flow['atLab']['b0'], 'failed 3 days ago counts from the failure');

        self::assertSame(2, $flow['awaitingApproval']['total'], 'including the one edited after approval');
        self::assertSame(2, $flow['awaitingApproval']['b0']);

        self::assertSame(2, $flow['awaitingRelease']['total']);
        self::assertSame(1, $flow['awaitingRelease']['b4'], 'approved 70 days ago, nothing delivered');
        self::assertSame(1, $flow['awaitingRelease']['b1'], 'tested 12 days ago and only synced, never delivered');

        self::assertSame(1, $flow['released']['total'], 'the e-mailed one; a sync is not a delivery');

        self::assertSame(2, $flow['rejected']['total'], 'by status and by flag alone');
        self::assertSame(1, $flow['expired']['total']);
        self::assertSame(1, $flow['lost']['total']);
        self::assertSame(1, $flow['cancelled']['total']);

        $counted = 0;
        foreach ($flow as $counts) {
            $counted += $counts['total'];
        }
        self::assertSame(15, $counted, 'stages and exits together account for every row once');
    }

    #[RunInSeparateProcess]
    public function testTheRegistrationWindowIsAppliedToTheCollectionDate(): void
    {
        // Every row was collected 100 days ago, so a 30-day window sees none.
        $json = $this->drive([
            'section' => 'flow',
            'testType' => 'eid',
            'dateRange' => date('d-M-Y', strtotime('-30 days')) . ' to ' . date('d-M-Y'),
        ]);
        $total = 0;
        foreach ($json['flow'] as $counts) {
            $total += $counts['total'];
        }
        self::assertSame(0, $total);
    }

    #[RunInSeparateProcess]
    public function testTheBreakdownNamesTheLab(): void
    {
        $json = $this->breakdown('atLab', 'lab');
        self::assertCount(1, $json['rows']);
        self::assertSame('Central Lab', $json['rows'][0]['label']);
        self::assertSame(2, $json['rows'][0]['total']);
        self::assertSame(1, $json['rows'][0]['b3']);
        self::assertSame(1, $json['rows'][0]['b0']);
    }

    #[RunInSeparateProcess]
    public function testTheBreakdownKeepsUnassignedSamplesAsARowOfTheirOwn(): void
    {
        $json = $this->breakdown('rejected', 'lab');
        $labels = array_column($json['rows'], 'label');
        sort($labels);
        self::assertSame(['Central Lab', 'Not assigned to a lab'], $labels);
    }

    #[RunInSeparateProcess]
    public function testTheBreakdownByPartnerNamesThePartner(): void
    {
        $json = $this->breakdown('cancelled', 'partner');
        self::assertSame('Partner Seven', $json['rows'][0]['label']);
        self::assertSame(1, $json['rows'][0]['total']);
    }

    #[RunInSeparateProcess]
    public function testTheBreakdownByProvinceReadsTheCollectionFacility(): void
    {
        $json = $this->breakdown('atFacility', 'province');
        self::assertSame('North', $json['rows'][0]['label']);
    }

    #[RunInSeparateProcess]
    public function testTheBreakdownByFacilityNamesTheFacilityAndTheLabsItSendsTo(): void
    {
        // Both rejected samples came from Riverside Clinic: one assigned to
        // Central Lab, one never assigned to a lab.
        $json = $this->breakdown('rejected', 'facility');
        self::assertCount(1, $json['rows'], json_encode($json));
        self::assertSame('Riverside Clinic', $json['rows'][0]['label']);
        self::assertSame((string) self::FACILITY_ID, $json['rows'][0]['key']);
        self::assertSame(2, $json['rows'][0]['total']);
        self::assertSame('Central Lab, Not assigned to a lab', $json['rows'][0]['labs']);
        self::assertArrayNotHasKey('instruments', $json['rows'][0]);
    }

    #[RunInSeparateProcess]
    public function testTheLabBreakdownNamesTheInstrumentsTheLabTestedOn(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "INSERT INTO instruments (instrument_id, machine_name, lab_id, max_no_of_samples_in_a_batch)
             VALUES ('INS-1', 'GeneXpert IV', " . self::LAB_ID . ", 96)"
        );
        // Two results on the configured instrument, one on a typed-in platform
        // only, and one typed-in platform on a failed test with no result,
        // which names nothing because nothing was finished on it.
        $db->rawQuery("UPDATE form_eid SET instrument_id = 'INS-1' WHERE sample_code IN ('S000005', 'S000006')");
        $db->rawQuery("UPDATE form_eid SET eid_test_platform = 'Abbott m2000' WHERE sample_code = 'S000007'");
        $db->rawQuery("UPDATE form_eid SET eid_test_platform = 'Never finished' WHERE sample_code = 'S000004'");

        $json = $this->breakdown('rejected', 'lab');
        $byKey = array_column($json['rows'], null, 'key');
        self::assertSame('GeneXpert IV, Abbott m2000', $byKey[(string) self::LAB_ID]['instruments'], 'most used first');
        self::assertSame('', $byKey['0']['instruments'], 'no lab, so no instruments');
        self::assertArrayNotHasKey('labs', $byKey['0']);
    }

    #[RunInSeparateProcess]
    public function testThePartnerFilterNarrowsEveryStage(): void
    {
        $json = $this->drive(['section' => 'flow', 'testType' => 'eid', 'dateRange' => '', 'partnerId' => 7]);
        $total = 0;
        foreach ($json['flow'] as $counts) {
            $total += $counts['total'];
        }
        self::assertSame(1, $total, 'only the cancelled sample carries partner 7');
        self::assertSame(1, $json['flow']['cancelled']['total']);
    }

    #[RunInSeparateProcess]
    public function testTheDrilldownListsTheSamplesOfOneFacility(): void
    {
        $json = $this->drive([
            'section' => 'samples', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'atFacility', 'groupBy' => 'facility', 'groupKey' => (string) self::FACILITY_ID, 'bucket' => '',
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1,
        ]);
        self::assertSame(3, $json['iTotalRecords'], json_encode($json));
    }

    /** A status chip lists only the samples of the stage that carry that status. */
    #[RunInSeparateProcess]
    public function testTheStatusFilterNarrowsTheListingToOneStatus(): void
    {
        $json = $this->drive([
            'section' => 'samples', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'atLab', 'groupBy' => '', 'groupKey' => '', 'bucket' => '', 'statusId' => 5,
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1,
        ]);
        self::assertSame(1, $json['iTotalRecords'], 'only the failed one of the two at the lab');
        self::assertSame('S000004', $json['aaData'][0][0], 'the failed sample');
    }

    #[RunInSeparateProcess]
    public function testTheStatusFilterLeavesTheStageCountsAlone(): void
    {
        $json = $this->drive(['section' => 'flow', 'testType' => 'eid', 'dateRange' => '', 'statusId' => 5]);
        self::assertSame(2, $json['flow']['atLab']['total'], 'the counts never take the listing filter');
    }

    #[RunInSeparateProcess]
    public function testTheLabFilterNarrowsEveryStage(): void
    {
        $json = $this->drive(['section' => 'flow', 'testType' => 'eid', 'dateRange' => '', 'labId' => self::LAB_ID]);
        self::assertSame(0, $json['flow']['atFacility']['total'], 'never assigned to that lab');
        self::assertSame(2, $json['flow']['atLab']['total']);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownTestTypeIsRefusedNotQueried(): void
    {
        $json = $this->drive(['section' => 'flow', 'testType' => 'form_eid; DROP TABLE form_eid', 'dateRange' => '']);
        self::assertArrayHasKey('error', $json);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownStageIsRefused(): void
    {
        $json = $this->breakdown('x', 'lab');
        self::assertArrayHasKey('error', $json);
    }

    #[RunInSeparateProcess]
    public function testAnUnknownGroupingIsRefused(): void
    {
        $json = $this->breakdown('atLab', 'facility_id');
        self::assertArrayHasKey('error', $json);
    }

    #[RunInSeparateProcess]
    public function testTheDrilldownListsTheSamplesBehindACellOldestFirst(): void
    {
        $json = $this->drive([
            'section' => 'samples', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'atLab', 'groupBy' => 'lab', 'groupKey' => (string) self::LAB_ID, 'bucket' => '',
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 3,
        ]);
        self::assertSame(2, $json['iTotalRecords'], json_encode($json));
        self::assertSame(3, $json['sEcho']);
        self::assertCount(2, $json['aaData']);
        $columns = array_keys(\App\Services\SampleFlowService::sampleColumns());
        self::assertCount(count($columns), $json['aaData'][0]);
        $age = array_search('age', $columns, true);
        $lab = array_search('lab', $columns, true);
        self::assertSame(40, $json['aaData'][0][$age], 'the 40-day sample comes before the 3-day one');
        self::assertSame(3, $json['aaData'][1][$age]);
        self::assertSame('Central Lab', $json['aaData'][0][$lab]);
    }

    #[RunInSeparateProcess]
    public function testTheDrilldownNarrowsToOneAgeBucket(): void
    {
        $json = $this->drive([
            'section' => 'samples', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'atLab', 'groupBy' => 'lab', 'groupKey' => (string) self::LAB_ID, 'bucket' => 'b3',
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1,
        ]);
        self::assertSame(1, $json['iTotalRecords']);
        $age = array_search('age', array_keys(\App\Services\SampleFlowService::sampleColumns()), true);
        self::assertSame(40, $json['aaData'][0][$age]);
    }

    #[RunInSeparateProcess]
    public function testTheDrilldownFindsSamplesWithNoLabByTheZeroKey(): void
    {
        $json = $this->drive([
            'section' => 'samples', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'rejected', 'groupBy' => 'lab', 'groupKey' => '0', 'bucket' => '',
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1,
        ]);
        self::assertSame(1, $json['iTotalRecords'], 'the flag-only rejection has no lab');
    }

    #[RunInSeparateProcess]
    public function testTheWholeStageListsWithoutAGroup(): void
    {
        $json = $this->drive([
            'section' => 'samples', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'rejected', 'groupBy' => '', 'groupKey' => '', 'bucket' => '',
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1,
        ]);
        self::assertSame(2, $json['iTotalRecords']);
    }

    #[RunInSeparateProcess]
    public function testTheExportWritesEverySampleBehindTheCellToAWorkbook(): void
    {
        $request = LegacyAppHarness::withPost([
            'section' => 'export', 'testType' => 'eid', 'dateRange' => '',
            'stage' => 'atLab', 'groupBy' => 'lab', 'groupKey' => (string) self::LAB_ID, 'bucket' => '',
        ], '/reports/get-sample-ageing.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $token = (string) $handler->handle($request)->getBody();

        self::assertNotSame('', $token);
        self::assertStringNotContainsString('{', $token, 'a token, not an error envelope');

        $files = glob(TEMP_PATH . DIRECTORY_SEPARATOR . 'InteLIS-Sample-Flow-eid-atLab-*.xlsx') ?: [];
        self::assertNotEmpty($files, 'the workbook was written under TEMP_PATH');
        $reader = new \OpenSpout\Reader\XLSX\Reader();
        $reader->open($files[0]);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        array_map('unlink', $files);

        $columns = \App\Services\SampleFlowService::sampleColumns();
        self::assertCount(3, $rows, 'a heading row and the two at-lab samples');
        self::assertSame(array_values($columns), $rows[0]);
        self::assertSame(40, (int) $rows[1][array_search('age', array_keys($columns), true)]);
    }

    #[RunInSeparateProcess]
    public function testAnExportWithAForgedStageWritesNoFileAnywhere(): void
    {
        $before = array_merge(
            glob(TEMP_PATH . DIRECTORY_SEPARATOR . '*') ?: [],
            glob(dirname(TEMP_PATH) . DIRECTORY_SEPARATOR . '*') ?: []
        );

        $json = $this->drive([
            'section' => 'export', 'testType' => 'eid', 'dateRange' => '',
            'stage' => '../forged', 'groupBy' => '', 'groupKey' => '', 'bucket' => '',
        ]);
        self::assertArrayHasKey('error', $json);

        $after = array_merge(
            glob(TEMP_PATH . DIRECTORY_SEPARATOR . '*') ?: [],
            glob(dirname(TEMP_PATH) . DIRECTORY_SEPARATOR . '*') ?: []
        );
        self::assertSame($before, $after, 'the forged stage must not create a file, inside or outside TEMP_PATH');
    }

    /**
     * The awaiting-approval stage as one user sees it: its count and its sample codes.
     *
     * @return array{0: mixed, 1: list<string>}
     */
    private function awaitingApprovalAsSeen(): array
    {
        $flow = $this->drive(['section' => 'flow', 'testType' => 'eid', 'dateRange' => ''])['flow'] ?? [];
        $listing = $this->listing('awaitingApproval');
        return [$flow['awaitingApproval']['total'] ?? null, $listing];
    }

    /** @return list<string> sample codes the drilldown lists for a stage */
    private function listing(string $stage): array
    {
        // Each page is required once per process, so the listing is read
        // straight from the service the endpoint hands the request to.
        $service = ContainerRegistry::get(\App\Services\SampleFlowService::class);
        $filters = $service->resolveFilters(['testType' => 'eid', 'dateRange' => '']);
        $codes = array_column($service->getSamples($filters, $stage, '', '', '', 0, 100, '')['rows'], 'sampleCode');
        sort($codes);
        return $codes;
    }

    /**
     * An STS user mapped to one facility sees only that facility's samples. A
     * sample from another facility, waiting at the same lab, is not theirs.
     */
    #[RunInSeparateProcess]
    public function testAFacilityMappedStsUserCountsOnlyTheirFacilities(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, vlsm_instance_id, status)
             VALUES (" . self::OTHER_FACILITY_ID . ", 'Hilltop Clinic', 1, 'test', 'active')"
        );
        $this->seed([
            'sample_code' => 'OTHER-FACILITY',
            'facility_id' => self::OTHER_FACILITY_ID,
            'lab_id' => self::LAB_ID,
            'sample_tested_datetime' => self::daysAgo(2),
            'result' => 'negative',
            'result_status' => 8,
        ]);
        LegacyAppHarness::withSession([
            'userId' => 'sts-user', 'roleId' => 2, 'accessType' => 'collection-site',
            'instance' => ['type' => 'remoteuser'], 'labId' => null,
            'facilityMap' => (string) self::FACILITY_ID,
            'privileges' => ['/reports/sample-ageing.php' => 'yes'],
        ]);

        [$count, $codes] = $this->awaitingApprovalAsSeen();
        self::assertSame(2, $count, 'the two from Riverside Clinic, not the one from Hilltop Clinic');
        self::assertNotContains('OTHER-FACILITY', $codes);
        self::assertCount(2, $codes);
    }

    /**
     * A cloud-LIS lab user sees the samples of their own lab and those no lab
     * has taken yet. A sample tested at another lab is not theirs.
     */
    #[RunInSeparateProcess]
    public function testACloudLisLabUserCountsOnlyTheirLab(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, vlsm_instance_id, status)
             VALUES (" . self::OTHER_LAB_ID . ", 'Other Lab', 2, 'test', 'active')"
        );
        $this->seed([
            'sample_code' => 'OTHER-LAB',
            'lab_id' => self::OTHER_LAB_ID,
            'sample_received_at_lab_datetime' => self::daysAgo(4),
            'sample_tested_datetime' => self::daysAgo(2),
            'result' => 'negative',
            'result_status' => 8,
        ]);
        LegacyAppHarness::withSession([
            'userId' => 'lab-user', 'roleId' => 2, 'accessType' => 'testing-lab',
            'instance' => ['type' => 'remoteuser'], 'labId' => self::LAB_ID, 'facilityMap' => null,
            'privileges' => ['/reports/sample-ageing.php' => 'yes'],
        ]);

        [$count, $codes] = $this->awaitingApprovalAsSeen();
        self::assertSame(2, $count, 'Central Lab\'s one and the one with no lab, not Other Lab\'s');
        self::assertNotContains('OTHER-LAB', $codes);
        self::assertCount(2, $codes);
    }

    #[RunInSeparateProcess]
    public function testACallerWithoutThePagePrivilegeIsRefused(): void
    {
        LegacyAppHarness::withSession(['roleId' => 5, 'privileges' => []]);

        $json = $this->drive(['section' => 'flow', 'testType' => 'eid', 'dateRange' => '']);
        self::assertArrayHasKey('error', $json);
        self::assertArrayNotHasKey('flow', $json);
    }
}
