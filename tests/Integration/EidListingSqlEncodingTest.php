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

/**
 * The EID request, result-entry, print, failed and result-status listings, driven
 * with filter values that try to rewrite the query.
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
final class EidListingSqlEncodingTest extends TestCase
{
    private const DATABASE = 'intelis_eid_listing_sql_test';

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
            'r_eid_sample_rejection_reasons', 'r_funding_sources', 'r_implementation_partners',
            'r_eid_results', 'r_eid_sample_type', 'r_eid_test_reasons', 'r_recommended_corrective_actions',
            'form_eid', 'activity_log', 'system_config', 'global_config',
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
        $db->rawQuery("INSERT INTO batch_details (batch_id, batch_code, test_type) VALUES (1, 'B-ONE', 'eid')");

        // Two accepted results with nothing printed yet, and one failed test.
        $this->seed([
            'sample_code' => 'EID001', 'child_id' => 'CH-7', 'child_gender' => 'female',
            'sample_batch_id' => 1, 'sample_package_code' => 'MF-1',
        ]);
        $this->seed(['sample_code' => 'EID002', 'child_id' => 'CH-8', 'child_gender' => 'male']);
        $this->seed([
            'sample_code' => 'EID003', 'child_id' => 'CH-9', 'child_gender' => 'male',
            'facility_id' => self::OTHER_FACILITY_ID, 'result' => 'invalid', 'result_status' => 5,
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
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-3 days')),
            'result' => 'negative',
            'result_status' => 7,
        ];
        $names = [];
        $values = [];
        foreach ($row as $name => $value) {
            $names[] = "`$name`";
            $values[] = $value === null ? 'NULL' : "'" . LegacyAppHarness::db()->escape((string) $value) . "'";
        }
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO form_eid (" . implode(', ', $names) . ") VALUES (" . implode(', ', $values) . ")"
        );
    }

    /**
     * @param array<string, mixed> $post
     * @return list<string> the sample codes listed, in order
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
                if (preg_match('/EID00\d/', strip_tags((string) $cell), $m) === 1) {
                    $codes[] = $m[0];
                    break;
                }
            }
        }
        sort($codes);
        return $codes;
    }

    #[RunInSeparateProcess]
    public function testRequestListQueryKeepsItsNoHashJoinHintAndKeyTiebreak(): void
    {
        // The key must be this table's own: a wrong name fails the whole query.
        $codes = $this->listed('/eid/requests/get-request-list.php', [
            'iSortCol_0' => 0, 'sSortDir_0' => 'desc', 'iSortingCols' => 1, 'bSortable_0' => 'true',
            'hidesrcofreq' => '',
        ]);

        self::assertNotSame([], $codes);
        self::assertStringContainsString(
            'ORDER BY vl.sample_code DESC, vl.eid_id DESC',
            (string) ($_SESSION['eidRequestSearchResultQuery'] ?? '')
        );
        // Without it MySQL hash-joins the tiny lookup tables and sorts every sample.
        self::assertStringStartsWith(
            'SELECT /*+ NO_BNL() */',
            ltrim((string) ($_SESSION['eidRequestSearchResultQuery'] ?? ''))
        );
    }

    #[RunInSeparateProcess]
    public function testRequestListTreatsAQuoteInTheBatchCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/eid/requests/get-request-list.php', [
            'batchCode' => 'B-ONE" OR "1"="1', 'hidesrcofreq' => '',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListStillFindsAChildId(): void
    {
        self::assertSame(['EID001'], $this->listed('/eid/requests/get-request-list.php', [
            'childId' => 'CH-7', 'hidesrcofreq' => '',
        ]));
    }

    #[RunInSeparateProcess]
    public function testRequestListEditLinkOpensItsOwnSample(): void
    {
        $this->assertLinksOpenTheirOwnSample(
            '/eid/requests/get-request-list.php',
            ['childId' => 'CH-7', 'hidesrcofreq' => ''],
            '/eid/requests/eid-edit-request.php',
        );
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryLinkOpensItsOwnSample(): void
    {
        $this->assertLinksOpenTheirOwnSample(
            '/eid/results/eid-samples-for-manual-result-entry.php',
            ['hidesrcofreq' => ''],
            '/eid/results/eid-update-result.php',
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
            if (preg_match('/EID00\d/', strip_tags($cells), $code) !== 1) {
                continue;
            }
            $pattern = '#href="' . preg_quote($page, '#') . '\?id=([^"]+)"#';
            self::assertSame(1, preg_match($pattern, $cells, $link), $cells);
            $id = $access->decode(rawurldecode($link[1]));
            $opened = LegacyAppHarness::db()->rawQueryOne('SELECT sample_code FROM form_eid WHERE eid_id = ?', [$id]);
            self::assertSame(
                $code[0],
                $opened['sample_code'] ?? null,
                "the link in row {$code[0]} opens another sample"
            );
            $checked++;
        }
        self::assertGreaterThan(0, $checked, "no row of $endpoint linked to $page");
    }

    #[RunInSeparateProcess]
    public function testRequestListCastsTheDistrictToAnId(): void
    {
        self::assertSame([], $this->listed('/eid/requests/get-request-list.php', [
            'district' => "0' OR '1'='1", 'hidesrcofreq' => '',
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsKeepOnlyTheNumbersOfAStatusList(): void
    {
        // "5,0) OR (1=1" used to widen the status filter to every row; as an id
        // list it is 5, the one failed test, and a piece that is not a number.
        self::assertSame(['EID003'], $this->listed('/eid/results/get-failed-results.php', [
            'status' => '5,0) OR (1=1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsSearchBoxCannotCloseItsQuote(): void
    {
        self::assertSame([], $this->listed('/eid/results/get-failed-results.php', [
            'sSearch' => "zz' OR '1'='1",
        ]));
    }

    #[RunInSeparateProcess]
    public function testFailedResultsDiscardAnythingButAscOrDescAsTheSortDirection(): void
    {
        self::assertSame(['EID003'], $this->listed('/eid/results/get-failed-results.php', [
            'iSortCol_0' => 0, 'iSortingCols' => 1, 'bSortable_0' => 'true',
            'sSortDir_0' => 'asc, (SELECT 1 FROM form_eid WHERE 1=1 UNION SELECT 2)',
        ]));
    }

    #[RunInSeparateProcess]
    public function testPrintListTreatsAQuoteInTheChildIdAsPartOfTheId(): void
    {
        self::assertSame([], $this->listed('/eid/results/get-results-for-print.php', [
            'artNo' => "CH' OR 1=1 OR '", 'vlPrint' => 'not-print',
        ]));
    }

    #[RunInSeparateProcess]
    public function testPrintListFiltersBySexOnTheChildsColumn(): void
    {
        // This filter named vl.patient_gender, which form_eid does not have, so
        // any value at all made the query fail.
        self::assertSame(['EID001'], $this->listed('/eid/results/get-results-for-print.php', [
            'gender' => 'female', 'vlPrint' => 'not-print',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryTreatsAQuoteInTheManifestCodeAsPartOfTheCode(): void
    {
        self::assertSame([], $this->listed('/eid/results/eid-samples-for-manual-result-entry.php', [
            'manifestCode' => 'MF-1" OR "1"="1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testManualResultEntryStillFindsAManifest(): void
    {
        self::assertSame(['EID001'], $this->listed('/eid/results/eid-samples-for-manual-result-entry.php', [
            'manifestCode' => 'MF-1',
        ]));
    }

    #[RunInSeparateProcess]
    public function testResultStatusKeepsOnlyTheNumbersOfAFacilityList(): void
    {
        self::assertSame(['EID003'], $this->listed('/eid/results/get-eid-result-status.php', [
            'facilityName' => self::OTHER_FACILITY_ID . ',0) OR (1=1',
        ]));
    }

    /** The print table's columns, as eid-print-results.php names them. */
    private const PRINT_COLUMNS = [
        'sample_code', 'remote_sample_code', 'batch_code', 'patient_id', 'patient_name', 'mother_id',
        'mother_name', 'facility', 'lab', 'lab_assigned_code', 'state', 'district', 'result', 'last_modified',
        'status',
    ];

    /** The Export Data table's columns, as eid-export-data.php names them. */
    private const EXPORT_COLUMNS = [
        'sample_code', 'remote_sample_code', 'batch_code', 'patient_id', 'patient_name', 'facility', 'lab',
        'lab_assigned_code', 'mother_id', 'result', 'status', 'funding_source', 'implementing_partner',
    ];

    #[RunInSeparateProcess]
    #[DataProvider('lastModifiedSorts')]
    public function testPrintListSortsByTheNamedColumnWhereverItIs(string $direction, array $expected): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "UPDATE form_eid SET last_modified_datetime = '2026-12-02 10:00:00' WHERE sample_code = 'EID001'"
        );
        $db->rawQuery(
            "UPDATE form_eid SET last_modified_datetime = '2026-12-01 10:00:00' WHERE sample_code = 'EID002'"
        );

        self::assertSame($expected, NamedSortProbe::codes(
            '/eid/results/get-results-for-print.php',
            self::PRINT_COLUMNS,
            'last_modified',
            $direction,
            '/EID00\d/',
            ['vlPrint' => 'not-print']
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
            'newest first' => ['desc', ['EID001', 'EID002']],
            'oldest first' => ['asc', ['EID002', 'EID001']],
        ];
    }

    #[RunInSeparateProcess]
    public function testExportListSortsByTheNamedColumnAlongItsIndex(): void
    {
        // Export Data lists samples that reached a lab.
        LegacyAppHarness::db()->rawQuery('UPDATE form_eid SET lab_id = ' . self::FACILITY_ID);

        self::assertSame(['EID002', 'EID001'], NamedSortProbe::codes(
            '/eid/management/get-data-export.php',
            self::EXPORT_COLUMNS,
            'sample_code',
            'desc',
            '/EID00\d/'
        ));
        $query = (string) ($_SESSION['eidExportResultQuery'] ?? '');
        self::assertStringStartsWith('SELECT /*+ NO_BNL() JOIN_PREFIX(vl) */', ltrim($query));
        self::assertStringEndsWith('ORDER BY vl.sample_code DESC, vl.facility_id DESC, vl.eid_id DESC', $query);
    }
}
