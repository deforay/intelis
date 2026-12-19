<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\NamedSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\EXPIRED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\REJECTED;

/**
 * The VL request, result-entry, print, failed and approval listings, driven with
 * filter values that try to rewrite the query.
 *
 * These endpoints assemble WHERE clauses as strings. Each filter used to be
 * concatenated straight from $_POST, so a value that closes its quote and adds
 * `OR 1=1` listed every sample instead of none. Three samples are seeded; an
 * injected filter must list none of them (or only the one a cast leaves), and a
 * legitimate filter on the same field must still find its sample.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test runs in its own process and drives exactly once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlListingSqlEncodingTest extends TestCase
{
    private const DATABASE = 'intelis_vl_listing_sql_test';

    private const FACILITY_ID = 11;
    private const OTHER_FACILITY_ID = 12;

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
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_vl_sample_type', 'r_vl_sample_rejection_reasons', 'r_vl_test_reasons', 'r_vl_art_regimen',
            'r_funding_sources', 'r_implementation_partners', 'instruments', 'r_recommended_corrective_actions',
            'form_vl', 'activity_log',
            'system_config', 'global_config', 'queue_sample_code_generation',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_state_id, facility_district,
                 facility_district_id, facility_type, vlsm_instance_id, status)
             VALUES (" . self::FACILITY_ID . ", 'Riverside Clinic', 'North', 21, 'Capital', 31, 1, 'test', 'active'),
                    (" . self::OTHER_FACILITY_ID . ", 'Hilltop Clinic', 'South', 22, 'Coast', 32, 1, 'test', 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (1, 'On Hold'), (4, 'Rejected'), (5, 'Test Failed'), (6, 'Received at Testing Lab'),
                (7, 'Accepted'), (9, 'Received at Clinic')"
        );
        $db->rawQuery("INSERT INTO r_vl_sample_type (sample_id, sample_name, status) VALUES (1, 'Plasma', 'active')");
        $db->rawQuery("INSERT INTO batch_details (batch_id, batch_code, test_type) VALUES (1, 'B-ONE', 'vl')");

        // Two accepted results with nothing printed yet, and one failed test.
        $this->seed([
            'sample_code' => 'VL001', 'patient_art_no' => 'ART-7', 'patient_first_name' => 'Ada',
            'sample_batch_id' => 1, 'sample_package_code' => 'MF-1',
        ]);
        $this->seed(['sample_code' => 'VL002', 'patient_art_no' => 'ART-8', 'patient_first_name' => 'Ben']);
        $this->seed([
            'sample_code' => 'VL003', 'patient_art_no' => 'ART-9', 'patient_first_name' => 'Cy',
            'facility_id' => self::OTHER_FACILITY_ID, 'result' => 'Failed', 'result_status' => 5,
        ]);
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
        $row = $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => self::FACILITY_ID,
            'specimen_type' => 1,
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'result' => '1200',
            'result_status' => 7,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            $values[] = $value === null ? 'NULL' : "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_vl (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    /**
     * @param array<string, mixed> $post
     * @return list<string> the sample codes listed, sorted
     */
    private function listed(string $endpoint, array $post): array
    {
        $request = LegacyAppHarness::withPost($post + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        self::assertArrayHasKey('aaData', $json, $body);

        $codes = [];
        foreach ($json['aaData'] as $row) {
            foreach ($row as $cell) {
                if (preg_match('/VL00\d/', strip_tags((string) $cell), $m) === 1) {
                    $codes[] = $m[0];
                    break;
                }
            }
        }
        sort($codes);
        return $codes;
    }

    #[RunInSeparateProcess]
    public function testRequestListBreaksLastModifiedTiesOnTheNewestSample(): void
    {
        // VL001 and VL002 were modified in the same second, as a bulk import
        // leaves them. The sample's id decides, so a page never repeats or skips
        // a row, and MySQL can read the last-modified index instead of sorting.
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-01 10:00:00'");
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'VL003'");

        $lastModified = 12;
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
            'iSortCol_0' => $lastModified, 'sSortDir_0' => 'desc', 'iSortingCols' => 1,
            "bSortable_$lastModified" => 'true', 'hidesrcofreq' => '',
        ], '/vl/requests/get-request-list.php');
        $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, $body);

        $codes = [];
        foreach ($json['aaData'] as $row) {
            preg_match('/VL00\d/', strip_tags((string) $row[0]), $m);
            $codes[] = $m[0] ?? null;
        }
        self::assertSame(
            'vl.last_modified_datetime DESC, vl.vl_sample_id DESC',
            $_SESSION['vlRequestData']['sOrder'] ?? null
        );
        self::assertStringStartsWith(
            'SELECT /*+ NO_BNL() */',
            ltrim((string) ($_SESSION['vlRequestQuery'] ?? ''))
        );
        self::assertSame(['VL003', 'VL002', 'VL001'], $codes);
        self::assertSame(3, $json['iTotalRecords']);
    }

    /** The print table's columns, as vl-print-results.php names them. */
    private const PRINT_COLUMNS = [
        'sample_code', 'remote_sample_code', 'batch_code', 'patient_id', 'patient_name', 'facility', 'lab',
        'state', 'district', 'sample_type', 'result', 'last_modified', 'status',
    ];

    /** The Export Data table's columns, as vl-export-data.php names them. */
    private const EXPORT_COLUMNS = [
        'sample_code', 'remote_sample_code', 'batch_code', 'patient_id', 'patient_name', 'facility', 'lab',
        'sample_collection_date', 'sample_type', 'sample_tested_on', 'result', 'status', 'funding_source',
        'implementing_partner', 'request_created', 'last_modified',
    ];

    #[RunInSeparateProcess]
    #[DataProvider('lastModifiedSorts')]
    public function testPrintListSortsByTheNamedColumnWhereverItIs(string $direction, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'VL001'");
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-01 10:00:00' WHERE sample_code = 'VL002'");

        self::assertSame($expected, NamedSortProbe::codes(
            '/vl/results/get-results-for-print.php',
            self::PRINT_COLUMNS,
            'last_modified',
            $direction,
            '/VL00\d/',
            ['vlPrint' => 'not-print']
        ));
    }

    /** The approval table's columns, as its page names them. */
    private const APPROVAL_COLUMNS = [
        'sample_code', 'remote_sample_code', 'sample_collection_date', 'batch_code', 'patient_id',
        'patient_name', 'facility', 'sample_type', 'result', 'last_modified',
    ];

    #[RunInSeparateProcess]
    #[DataProvider('lastModifiedSorts')]
    public function testApprovalListSortsByTheNamedColumnWhereverItIs(string $direction, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'VL001'");
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-01 10:00:00' WHERE sample_code = 'VL002'");

        self::assertSame($expected, NamedSortProbe::codes(
            '/vl/results/get-vl-results-for-approval.php',
            self::APPROVAL_COLUMNS,
            'last_modified',
            $direction,
            '/VL00\d/',
            ['facilityName' => (string) self::FACILITY_ID]
        ));
    }

    /** @return array<string, array{string, list<string>}> status filter, the samples it lists */
    public static function approvalFilters(): array
    {
        return [
            // Received (6) or pending approval (8), with a result.
            'waiting for approval' => ['notApprovedOrRejected', ['VL001', 'VL009']],
            // Accepted (7) or rejected (4).
            'approved or rejected' => ['approvedOrRejected', ['VL002', 'VL008']],
            // Any sample not yet expired or cancelled, tested or not.
            'cancellable' => ['cancellable', ['VL002', 'VL001', 'VL005', 'VL008', 'VL009']],
            // Any sample with a result.
            'no filter' => ['', ['VL002', 'VL001', 'VL006', 'VL007', 'VL008', 'VL009']],
        ];
    }

    /**
     * Each filter runs its own query plan: the results waiting for approval go
     * through the result_status index, every other filter reads in the order of
     * the sort's index. Each still lists its samples, newest first.
     */
    #[RunInSeparateProcess]
    #[DataProvider('approvalFilters')]
    public function testApprovalListShowsEachFiltersSamples(string $filter, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_vl SET result_status = 6, last_modified_datetime = '2026-12-01 10:00:00'"
            . " WHERE sample_code = 'VL001'"
        );
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'VL002'");
        $db->rawQuery(
            'INSERT INTO r_sample_status (status_id, status_name) VALUES'
            . ' (' . EXPIRED . ", 'Expired'), (" . CANCELLED . ", 'Cancelled'),"
            . ' (' . PENDING_APPROVAL . ", 'Pending Approval')"
        );
        $this->seed([
            'sample_code' => 'VL005', 'result' => null, 'result_status' => 6,
            'last_modified_datetime' => '2026-11-30 10:00:00',
        ]);
        $this->seed([
            'sample_code' => 'VL006', 'result_status' => EXPIRED,
            'last_modified_datetime' => '2026-11-29 10:00:00',
        ]);
        $this->seed([
            'sample_code' => 'VL007', 'result_status' => CANCELLED,
            'last_modified_datetime' => '2026-11-28 10:00:00',
        ]);
        $this->seed([
            'sample_code' => 'VL008', 'result_status' => REJECTED,
            'last_modified_datetime' => '2026-11-27 10:00:00',
        ]);
        $this->seed([
            'sample_code' => 'VL009', 'result_status' => PENDING_APPROVAL,
            'last_modified_datetime' => '2026-11-26 10:00:00',
        ]);

        self::assertSame($expected, NamedSortProbe::codes(
            '/vl/results/get-vl-results-for-approval.php',
            self::APPROVAL_COLUMNS,
            'last_modified',
            'desc',
            '/VL00\d/',
            ['statusFilter' => $filter, 'facilityName' => (string) self::FACILITY_ID]
        ));
    }

    #[RunInSeparateProcess]
    public function testApprovalListSortsByTheWholePatientName(): void
    {
        // Sorting by surname alone, by first name alone or without the middle
        // name gives another order than the whole name.
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_vl SET patient_first_name = 'Alex', patient_middle_name = 'Bea',"
            . " patient_last_name = 'Adams' WHERE sample_code = 'VL001'"
        );
        $db->rawQuery(
            "UPDATE form_vl SET patient_first_name = 'Alex', patient_middle_name = 'Ann',"
            . " patient_last_name = 'Zulu' WHERE sample_code = 'VL002'"
        );
        $this->seed([
            'sample_code' => 'VL005', 'patient_first_name' => 'Ben', 'patient_middle_name' => null,
            'patient_last_name' => 'Zed',
        ]);
        // Seeded last: without the surname the two Bens would keep id order.
        $this->seed([
            'sample_code' => 'VL006', 'patient_first_name' => 'Ben', 'patient_middle_name' => null,
            'patient_last_name' => 'Aaron',
        ]);

        self::assertSame(['VL002', 'VL001', 'VL006', 'VL005'], NamedSortProbe::codes(
            '/vl/results/get-vl-results-for-approval.php',
            self::APPROVAL_COLUMNS,
            'patient_name',
            'asc',
            '/VL00\d/',
            ['facilityName' => (string) self::FACILITY_ID]
        ));
    }

    /**
     * Sample 001 is modified after 002, so neither order matches a sort by
     * sample code in both directions.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function lastModifiedSorts(): array
    {
        return [
            'newest first' => ['desc', ['VL001', 'VL002']],
            'oldest first' => ['asc', ['VL002', 'VL001']],
        ];
    }

    #[RunInSeparateProcess]
    public function testExportListSortsByTheNamedColumnAlongItsIndex(): void
    {
        // Export Data lists samples that reached a lab.
        LegacyAppHarness::db()->rawQuery('UPDATE form_vl SET lab_id = ' . self::FACILITY_ID);

        self::assertSame(['VL002', 'VL001'], NamedSortProbe::codes(
            '/vl/program-management/get-data-export.php',
            self::EXPORT_COLUMNS,
            'sample_code',
            'desc',
            '/VL00\d/'
        ));
        $query = (string) ($_SESSION['vlResultQuery'] ?? '');
        self::assertStringStartsWith('SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */', ltrim($query));
        self::assertStringEndsWith('ORDER BY vl.sample_code DESC, vl.facility_id DESC, vl.vl_sample_id DESC', $query);
    }

    #[RunInSeparateProcess]
    public function testRequestListTreatsAQuoteInTheBatchCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/vl/requests/get-request-list.php', [
            'batchCode' => 'B-ONE" OR "1"="1', 'hidesrcofreq' => '',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListStillFindsAPatientId(): void
    {
        self::assertSame(['VL001'], $this->listed('/vl/requests/get-request-list.php', [
            'patientId' => 'ART-7', 'hidesrcofreq' => '',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListKeepsOnlyTheNumbersOfAFacilityList(): void
    {
        self::assertSame(['VL003'], $this->listed('/vl/requests/get-request-list.php', [
            'facilityName' => self::OTHER_FACILITY_ID . ',0) OR (1=1', 'hidesrcofreq' => '',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryTreatsAQuoteInTheManifestCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/vl/results/get-manual-results.php', [
            'manifestCode' => 'MF-1" OR "1"="1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryStillFindsAManifest(): void
    {
        self::assertSame(['VL001'], $this->listed('/vl/results/get-manual-results.php', [
            'manifestCode' => 'MF-1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryDiscardsAnythingButAscOrDescAsTheSortDirection(): void
    {
        self::assertSame(['VL001', 'VL002'], $this->listed('/vl/results/get-manual-results.php', [
            'iSortCol_0' => 0, 'iSortingCols' => 1, 'bSortable_0' => 'true',
            'sSortDir_0' => 'asc, (SELECT 1 FROM form_vl WHERE 1=1 UNION SELECT 2)',
        ]));
    }

    #[RunInSeparateProcess]
    public function testPrintListTreatsAQuoteInThePatientNameAsPartOfTheName(): void
    {
        self::assertSame([], $this->listed('/vl/results/get-results-for-print.php', [
            'patientName' => "zz%' OR 1=1 OR '", 'vlPrint' => 'not-print',
        ]));
    }

    #[RunInSeparateProcess]
    public function testPrintListStillFindsAPartOfAPatientId(): void
    {
        self::assertSame(['VL002'], $this->listed('/vl/results/get-results-for-print.php', [
            'patientId' => 'RT-8', 'vlPrint' => 'not-print',
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsKeepOnlyTheNumbersOfAStatusList(): void
    {
        // "5,0) OR (1=1" used to widen the status filter to every row; as an id
        // list it is 5, the one failed test, and a piece that is not a number.
        self::assertSame(['VL003'], $this->listed('/vl/results/get-vl-failed-results-details.php', [
            'status' => '5,0) OR (1=1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsTreatAQuoteInThePatientNameAsPartOfTheName(): void
    {
        self::assertSame([], $this->listed('/vl/results/get-vl-failed-results-details.php', [
            'patientName' => "zz%' OR 1=1 OR '", 'status' => '5,7',
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListTreatsAQuoteInTheBatchCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/vl/results/get-vl-results-for-approval.php', [
            'batchCode' => 'B-ONE%" OR 1=1 OR "',
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListFindsAWholeBatchCode(): void
    {
        self::assertSame(['VL001'], $this->listed('/vl/results/get-vl-results-for-approval.php', [
            'batchCode' => 'B-ONE',
        ]));
    }

    #[RunInSeparateProcess]
    public function testApprovalListDoesNotMatchPartOfABatchCode(): void
    {
        // The batch filter is a dropdown of exact codes: B1 must not list B12.
        self::assertSame([], $this->listed('/vl/results/get-vl-results-for-approval.php', [
            'batchCode' => 'B-ON',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListEditLinkOpensItsOwnSample(): void
    {
        $this->assertLinksOpenTheirOwnSample(
            '/vl/requests/get-request-list.php',
            ['hidesrcofreq' => ''],
            '/vl/requests/edit-vl-request.php',
        );
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryLinkOpensItsOwnSample(): void
    {
        $this->assertLinksOpenTheirOwnSample(
            '/vl/results/get-manual-results.php',
            ['hidesrcofreq' => ''],
            '/vl/results/update-vl-test-result.php',
        );
    }

    #[RunInSeparateProcess]
    public function testRequestListBarcodeButtonPassesQuotesAsPartOfTheValues(): void
    {
        // A facility name with ' used to end the JS string early, so Barcode did
        // nothing; a patient ID like this one ran as script on click.
        $facilityId = 13;
        $collected = '2026-11-30 09:15:00';
        $patientId = "A1');alert(1);//";
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO facility_details
                (facility_id, facility_name, facility_state, facility_state_id, facility_district,
                 facility_district_id, facility_type, vlsm_instance_id, status)
             VALUES ($facilityId, 'St Mary''s', 'East', 23, 'Bay', 33, 1, 'test', 'active')"
        );
        $this->seed([
            'sample_code' => 'VL004', 'patient_art_no' => $patientId, 'patient_first_name' => 'Dee',
            'facility_id' => $facilityId, 'sample_collection_date' => $collected,
        ]);

        $request = LegacyAppHarness::withPost([
            'hidesrcofreq' => '', 'patientId' => $patientId,
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], '/vl/requests/get-request-list.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");

        $onclick = null;
        foreach ($json['aaData'] ?? [] as $row) {
            $cells = implode(' ', array_map('strval', $row));
            $isRow = str_contains(strip_tags($cells), 'VL004');
            if ($isRow && preg_match('/onclick="(printBarcodeLabel\([^"]*)"/', $cells, $m) === 1) {
                $onclick = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        self::assertNotNull($onclick, "no Barcode link in the VL004 row: $body");

        // The same flags _jsEscape() uses, so ' comes out as '.
        $flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
        self::assertSame(
            'printBarcodeLabel(' . json_encode('VL004', $flags)
                . ', ' . json_encode("St Mary's | $collected", $flags)
                . ', ' . json_encode($patientId, $flags) . ')',
            $onclick
        );
    }

    /**
     * Every link to $page in the listing opens the sample its row shows. In #472
     * the result page read the id one way while its links wrote it another, and
     * the link for sample 123 opened sample 15948.
     *
     * @param array<string, mixed> $post
     */
    private function assertLinksOpenTheirOwnSample(string $endpoint, array $post, string $page): void
    {
        $request = LegacyAppHarness::withPost($post + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");

        $access = ContainerRegistry::get(SampleAccessService::class);
        $checked = 0;
        foreach ($json['aaData'] ?? [] as $row) {
            $cells = implode(' ', array_map('strval', $row));
            if (preg_match('/VL00\d/', strip_tags($cells), $code) !== 1) {
                continue;
            }
            $pattern = '#href="' . preg_quote($page, '#') . '\?id=([^"]+)"#';
            self::assertSame(1, preg_match($pattern, $cells, $link), $cells);
            $id = $access->decode(rawurldecode($link[1]));
            $opened = LegacyAppHarness::db()->rawQueryOne(
                'SELECT sample_code FROM form_vl WHERE vl_sample_id = ?',
                [$id]
            );
            self::assertSame(
                $code[0],
                $opened['sample_code'] ?? null,
                "the link in row {$code[0]} opens another sample"
            );
            $checked++;
        }
        self::assertGreaterThan(0, $checked, "no row of $endpoint linked to $page");
    }
}
