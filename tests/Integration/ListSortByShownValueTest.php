<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\NamedSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The lists sort by the value they show, not by the value stored.
 *
 * TB, EID and COVID-19 store a result as the id of a row in their result list and
 * show its label. They sorted by the id: TB stores 2 for "Negative", 4 for
 * "Positive" and 5 for "Invalid", so "Invalid" came last. The samples here hold
 * results whose ids sort in the opposite order to their labels.
 *
 * A request can store a patient's name and ID encrypted, each value with a random
 * nonce. A sort on them put the encrypted rows at random among the others. The
 * sort now treats an encrypted value as empty, so the rows stored as plain text
 * sort by name and the encrypted rows sort together, where empty values go.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ListSortByShownValueTest extends TestCase
{
    private const DATABASE = 'intelis_sort_by_shown_value_test';

    private const FACILITY_ID = 11;

    private const MANIFEST = 'MANIFEST-1';

    /** A key of the length sodium's secretbox needs. */
    private const KEY = 'sort-by-shown-value-test-key-32b';

    /** Per test type: its table, its result list, and its results by id, in sample order S001 to S003. */
    private const TYPES = [
        'tb' => [
            'table' => 'form_tb', 'list' => 'r_tb_results', 'name' => ['patient_name', 'patient_surname'],
            'id' => 'patient_id', 'results' => ['2' => 'Negative', '4' => 'Positive', '5' => "Invalid (can't read)"],
        ],
        'eid' => [
            'table' => 'form_eid', 'list' => 'r_eid_results', 'name' => ['child_name', 'child_surname'],
            'id' => 'child_id', 'extra' => ['vlsm_instance_id' => 'test'],
            'results' => ['a-pos' => 'Positive', 'b-neg' => 'Negative', 'c-ind' => 'Indeterminate'],
        ],
        'covid19' => [
            'table' => 'form_covid19', 'list' => 'r_covid19_results', 'name' => ['patient_name', 'patient_surname'],
            'id' => 'patient_id',
            'results' => ['a-pos' => 'Positive', 'b-neg' => 'Negative', 'c-ind' => 'Indeterminate'],
        ],
    ];

    /** The order of S001 to S003 by the label of their result. */
    private const BY_LABEL = ['tb' => ['S003', 'S001', 'S002'], 'eid' => ['S003', 'S002', 'S001'],
        'covid19' => ['S003', 'S002', 'S001']];

    /**
     * Every list that shows a result by its label: its test type, and its sort,
     * either the name its table gives the Result column or that column's position.
     *
     * @return iterable<string, array{string, string, string|int, array<string, string>}>
     */
    public static function resultLists(): iterable
    {
        $status = ['statusFilter' => 'cancellable'];
        $manual = ['status' => 'result'];
        $manifest = ['manifestCode' => self::MANIFEST];
        foreach (['tb' => 'tb', 'eid' => 'eid', 'covid19' => 'covid-19'] as $type => $module) {
            $prefix = $module === 'covid-19' ? 'covid-19' : $type;
            yield "$type Result Status" => ["/$module/results/get-$prefix-result-status.php", $type, 'result', $status];
            yield "$type manual result entry" => [
                "/$module/results/$prefix-samples-for-manual-result-entry.php", $type, 'result', $manual,
            ];
            yield "$type Print Result" => [
                "/$module/results/get-results-for-print.php", $type, 'result', ['vlPrint' => 'not-print'],
            ];
            yield "$type Export Data" => ["/$module/management/get-data-export.php", $type, 'result', []];
        }
        $requests = ['hidesrcofreq' => ''];
        yield 'tb requests' => ['/tb/requests/get-request-list.php', 'tb', 10, $requests];
        yield 'eid requests' => ['/eid/requests/get-request-list.php', 'eid', 12, $requests];
        yield 'covid19 requests' => ['/covid-19/requests/get-request-list.php', 'covid19', 10, $requests];
        yield 'covid19 confirmatory tests' => ['/covid-19/results/get-record-confirmatory-tests.php', 'covid19', 6, []];
        yield 'tb positive results' => ['/tb/management/get-positive-tb-result-details.php', 'tb', 8, []];
        yield 'tb manifest' => ['/tb/requests/get-manifest-in-grid-helper.php', 'tb', 9, $manifest];
        yield 'eid manifest' => ['/eid/requests/get-manifest-in-grid-helper.php', 'eid', 9, $manifest];
        yield 'covid19 manifest' => ['/covid-19/requests/get-manifest-in-grid-helper.php', 'covid19', 9, $manifest];
    }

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

    /** @param array<string, string> $post */
    #[RunInSeparateProcess]
    #[DataProvider('resultLists')]
    public function testTheResultSortsByItsLabel(string $endpoint, string $type, string|int $sort, array $post): void
    {
        self::boot($endpoint, $type);
        $ids = array_keys(self::TYPES[$type]['results']);
        foreach (['S001', 'S002', 'S003'] as $i => $code) {
            self::seed($type, $code, ['result' => (string) $ids[$i]]);
        }

        $rows = self::rows($endpoint, $sort, 'asc', $post);

        self::assertSame(self::BY_LABEL[$type], self::codes($rows), json_encode($rows));
        // Each row shows the label it sorted by.
        $labels = array_values(self::TYPES[$type]['results']);
        foreach (self::BY_LABEL[$type] as $i => $code) {
            $cells = array_map(static fn(mixed $c): string => strtolower(trim(
                html_entity_decode(strip_tags((string) $c), ENT_QUOTES)
            )), $rows[$i]);
            $label = strtolower($labels[(int) substr($code, -1) - 1]);
            self::assertContains($label, $cells, "$code does not show $label: " . json_encode($rows[$i]));
        }
    }

    /**
     * A result whose code has no label is shown as stored, and sorts as stored:
     * "Lost" between "Invalid" and "Positive".
     */
    #[RunInSeparateProcess]
    public function testAResultWithNoLabelSortsAsStored(): void
    {
        $endpoint = '/tb/results/get-tb-result-status.php';
        self::boot($endpoint, 'tb');
        self::seed('tb', 'S001', ['result' => '4']);
        self::seed('tb', 'S002', ['result' => 'Lost']);
        self::seed('tb', 'S003', ['result' => '5']);

        $rows = self::rows($endpoint, 'result', 'asc', ['statusFilter' => 'cancellable']);

        self::assertSame(['S003', 'S002', 'S001'], self::codes($rows));
    }

    /**
     * A code matches its label byte for byte, as the list's lookup matches it.
     * "A-POS" is not the code "a-pos", so it shows as stored and sorts as stored,
     * before "Negative". Matched without regard to case, it sorted as "Positive".
     *
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('caseLists')]
    public function testACodeInAnotherCaseSortsAsStored(
        string $endpoint,
        string $type,
        string|int $sort,
        array $post
    ): void {
        self::boot($endpoint, $type);
        self::seed($type, 'S001', ['result' => 'b-neg']);
        self::seed($type, 'S002', ['result' => 'a-pos']);
        self::seed($type, 'S003', ['result' => 'A-POS']);

        $rows = self::rows($endpoint, $sort, 'asc', $post);

        self::assertSame(['S003', 'S001', 'S002'], self::codes($rows));
        self::assertContains('A-POS', $rows[0], 'shown as stored: ' . json_encode($rows[0]));
        self::assertNotContains('Positive', $rows[0], 'shown as stored: ' . json_encode($rows[0]));
    }

    /** @return iterable<string, array{string, string, string|int, array<string, string>}> */
    public static function caseLists(): iterable
    {
        yield 'eid Result Status' => ['/eid/results/get-eid-result-status.php', 'eid', 'result',
            ['statusFilter' => 'cancellable']];
        yield 'covid19 requests' => ['/covid-19/requests/get-request-list.php', 'covid19', 10,
            ['hidesrcofreq' => '']];
    }

    /**
     * A code holding a run of spaces matches its label. The list folds the
     * whitespace of its ORDER BY, which changed the code when it was quoted.
     */
    #[RunInSeparateProcess]
    public function testACodeWithARunOfSpacesSortsByItsLabel(): void
    {
        $endpoint = '/eid/results/get-eid-result-status.php';
        self::boot($endpoint, 'eid');
        LegacyAppHarness::db()->insert('r_eid_results', [
            'result_id' => 'x  y', 'result' => 'Alpha', 'status' => 'active',
        ]);
        self::seed('eid', 'S001', ['result' => 'b-neg']);
        self::seed('eid', 'S002', ['result' => 'x  y']);

        $rows = self::rows($endpoint, 'result', 'asc', ['statusFilter' => 'cancellable']);

        self::assertSame(['S002', 'S001'], self::codes($rows));
    }

    /**
     * A label holding a run of spaces sorts as written: "A  Z" before "A B".
     * Folded to one space, "A Z" came after "A B".
     */
    #[RunInSeparateProcess]
    public function testALabelWithARunOfSpacesSortsAsWritten(): void
    {
        $endpoint = '/eid/results/get-eid-result-status.php';
        self::boot($endpoint, 'eid');
        LegacyAppHarness::db()->rawQuery("UPDATE r_eid_results SET result = 'A  Z' WHERE result_id = 'b-neg'");
        LegacyAppHarness::db()->rawQuery("UPDATE r_eid_results SET result = 'A B' WHERE result_id = 'a-pos'");
        self::seed('eid', 'S001', ['result' => 'a-pos']);
        self::seed('eid', 'S002', ['result' => 'b-neg']);

        $rows = self::rows($endpoint, 'result', 'asc', ['statusFilter' => 'cancellable']);

        self::assertSame(['S002', 'S001'], self::codes($rows));
    }

    /**
     * The COVID-19 request list shows the label of a result since deactivated:
     * an older request keeps the label it was given.
     */
    #[RunInSeparateProcess]
    public function testADeactivatedResultKeepsItsLabelInTheRequestList(): void
    {
        $endpoint = '/covid-19/requests/get-request-list.php';
        self::boot($endpoint, 'covid19');
        LegacyAppHarness::db()->rawQuery("UPDATE r_covid19_results SET status = 'inactive' WHERE result_id = 'a-pos'");
        self::seed('covid19', 'S001', ['result' => 'a-pos']);

        $rows = self::rows($endpoint, 10, 'asc', ['hidesrcofreq' => '']);

        self::assertContains('Positive', $rows[0], json_encode($rows[0]));
    }

    /**
     * TB ships two results labelled "Positive" (1 and 4). A sample with either
     * shows "Positive" and sorts as "Positive", after "Negative". The lookup
     * kept one code per label, so code 1 showed and sorted as "1".
     */
    #[RunInSeparateProcess]
    public function testTwoTbCodesWithOneLabelBothShowIt(): void
    {
        $endpoint = '/tb/results/get-tb-result-status.php';
        self::boot($endpoint, 'tb');
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO r_tb_results (result_id, result, status) VALUES (1, 'Positive', 'active')"
        );
        self::seed('tb', 'S001', ['result' => '1']);
        self::seed('tb', 'S002', ['result' => '2']);
        self::seed('tb', 'S003', ['result' => '4']);

        $rows = self::rows($endpoint, 'result', 'asc', ['statusFilter' => 'cancellable']);

        self::assertSame('S002', self::codes($rows)[0]);
        foreach ([1, 2] as $i) {
            self::assertContains('Positive', $rows[$i], json_encode($rows[$i]));
        }
    }

    /**
     * A result list row with an empty code labels nothing: a request with no
     * result shows no result, not that row's label.
     */
    #[RunInSeparateProcess]
    public function testAnEmptyCodeLabelsNoSample(): void
    {
        $endpoint = '/covid-19/requests/get-request-list.php';
        self::boot($endpoint, 'covid19');
        LegacyAppHarness::db()->insert('r_covid19_results', [
            'result_id' => '', 'result' => 'Ghost', 'status' => 'active',
        ]);
        self::seed('covid19', 'S001', ['result' => null]);

        $rows = self::rows($endpoint, 10, 'asc', ['hidesrcofreq' => '']);

        self::assertNotContains('Ghost', $rows[0], json_encode($rows[0]));
    }

    /**
     * Labels are stored with < > & encoded and shown decoded. "< 40" sorts
     * before "> 40" as shown. Sorted as stored, "&gt; 40" came first.
     */
    #[RunInSeparateProcess]
    public function testAnEncodedLabelSortsAsShown(): void
    {
        $endpoint = '/tb/results/get-tb-result-status.php';
        self::boot($endpoint, 'tb');
        LegacyAppHarness::db()->rawQuery("UPDATE r_tb_results SET result = '&lt; 40' WHERE result_id = 2");
        LegacyAppHarness::db()->rawQuery("UPDATE r_tb_results SET result = '&gt; 40' WHERE result_id = 4");
        self::seed('tb', 'S001', ['result' => '4']);
        self::seed('tb', 'S002', ['result' => '2']);

        $rows = self::rows($endpoint, 'result', 'asc', ['statusFilter' => 'cancellable']);

        self::assertSame(['S002', 'S001'], self::codes($rows));
    }

    /**
     * A TB result with no label is shown by its code, and sorts by it: "10"
     * before "7". Sorted as an empty label, "7" came first.
     */
    #[RunInSeparateProcess]
    public function testAResultWithANullLabelSortsByItsCode(): void
    {
        $endpoint = '/tb/results/get-tb-result-status.php';
        self::boot($endpoint, 'tb');
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO r_tb_results (result_id, result, status) VALUES (7, NULL, 'active')"
        );
        self::seed('tb', 'S001', ['result' => '7']);
        self::seed('tb', 'S002', ['result' => '10']);

        $rows = self::rows($endpoint, 'result', 'asc', ['statusFilter' => 'cancellable']);

        self::assertSame(['S002', 'S001'], self::codes($rows));
    }

    /** @return iterable<string, array{string, string, string|int, array<string, string>}> */
    public static function newlyShownLabels(): iterable
    {
        yield 'eid Result Status' => ['/eid/results/get-eid-result-status.php', 'eid', 'result',
            ['statusFilter' => 'cancellable']];
        yield 'tb manifest' => ['/tb/requests/get-manifest-in-grid-helper.php', 'tb', 9,
            ['manifestCode' => self::MANIFEST]];
        yield 'covid19 requests' => ['/covid-19/requests/get-request-list.php', 'covid19', 10,
            ['hidesrcofreq' => '']];
    }

    /**
     * The lists show a result's label, a deactivated one included. A label
     * holding markup shows as text.
     *
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('newlyShownLabels')]
    public function testANewlyShownLabelShowsAsText(
        string $endpoint,
        string $type,
        string|int $sort,
        array $post
    ): void {
        self::boot($endpoint, $type);
        $code = (string) array_key_first(self::TYPES[$type]['results']);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE " . self::TYPES[$type]['list'] . " SET result = '<b>Positive</b>' WHERE result_id = ?",
            [$code]
        );
        self::seed($type, 'S001', ['result' => $code]);

        $rows = self::rows($endpoint, $sort, 'asc', $post);

        self::assertContains('&lt;b&gt;Positive&lt;/b&gt;', $rows[0], json_encode($rows[0]));
    }

    /**
     * The lists that sort by the patient's name, by its name and the table's
     * column names, or by the column's position.
     *
     * @return iterable<string, array{string, string, string|int, array<string, string>, list<string>}>
     */
    public static function nameLists(): iterable
    {
        $status = ['statusFilter' => 'cancellable'];
        $manual = ['status' => 'result'];
        yield 'tb Result Status' => ['/tb/results/get-tb-result-status.php', 'tb', 'patient_name', $status];
        yield 'tb manual result entry' => [
            '/tb/results/tb-samples-for-manual-result-entry.php', 'tb', 'patient_name', $manual,
        ];
        yield 'eid Result Status' => ['/eid/results/get-eid-result-status.php', 'eid', 'child_name', $status];
        yield 'eid Print Result' => [
            '/eid/results/get-results-for-print.php', 'eid', 'patient_name', ['vlPrint' => 'not-print'],
        ];
        yield 'covid19 Export Data' => ['/covid-19/management/get-data-export.php', 'covid19', 'patient_name', []];
        yield 'tb requests' => ['/tb/requests/get-request-list.php', 'tb', 7, ['hidesrcofreq' => '']];
        yield 'eid requests' => ['/eid/requests/get-request-list.php', 'eid', 7, ['hidesrcofreq' => '']];
    }

    /**
     * Ann and Zoe are stored as text, S002 and S004 encrypted. Their encrypted names
     * sort between Ann and Zoe as text, so a sort on the stored value put them
     * there. Sorted up, the encrypted rows come first, as empty names do, in the
     * order they were saved. Sorted down, they come last.
     *
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('nameLists')]
    public function testAnEncryptedNameSortsAsAnEmptyName(
        string $endpoint,
        string $type,
        string|int $sort,
        array $post
    ): void {
        self::boot($endpoint, $type);
        LegacyAppHarness::db()->insert('global_config', ['name' => 'key', 'value' => self::KEY]);
        $result = (string) array_key_first(self::TYPES[$type]['results']);
        self::seed($type, 'S001', ['result' => $result, 'name' => ['Zoe', 'Zulu']]);
        self::seed($type, 'S002', ['result' => $result, 'name' => [self::cipher('Mia'), self::cipher('Moss')],
            'encrypted' => true]);
        self::seed($type, 'S003', ['result' => $result, 'name' => ['Ann', 'Adams']]);
        self::seed($type, 'S004', ['result' => $result, 'name' => [self::cipher('Bea'), self::cipher('Bell')],
            'encrypted' => true]);

        self::assertSame(['S002', 'S004', 'S003', 'S001'], self::codes(self::rows($endpoint, $sort, 'asc', $post)));
    }

    /**
     * The same samples sorted down.
     *
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('nameLists')]
    public function testAnEncryptedNameSortsLastSortedDown(
        string $endpoint,
        string $type,
        string|int $sort,
        array $post
    ): void {
        self::boot($endpoint, $type);
        LegacyAppHarness::db()->insert('global_config', ['name' => 'key', 'value' => self::KEY]);
        $result = (string) array_key_first(self::TYPES[$type]['results']);
        self::seed($type, 'S001', ['result' => $result, 'name' => ['Zoe', 'Zulu']]);
        self::seed($type, 'S002', ['result' => $result, 'name' => [self::cipher('Mia'), self::cipher('Moss')],
            'encrypted' => true]);
        self::seed($type, 'S003', ['result' => $result, 'name' => ['Ann', 'Adams']]);
        self::seed($type, 'S004', ['result' => $result, 'name' => [self::cipher('Bea'), self::cipher('Bell')],
            'encrypted' => true]);

        self::assertSame(['S001', 'S003', 'S004', 'S002'], self::codes(self::rows($endpoint, $sort, 'desc', $post)));
    }

    /**
     * A name encrypted with a random nonce whose text starts with a letter from B
     * to Y, so that it sorts between Ann and Zoe as stored.
     */
    private static function cipher(string $name): string
    {
        do {
            $cipher = CommonService::encrypt($name, self::KEY);
        } while (preg_match('/^[B-Yb-y]/', $cipher) !== 1);

        return $cipher;
    }

    /**
     * @param array<string, string> $post
     * @return list<list<mixed>>
     */
    private static function rows(string $endpoint, string|int $sort, string $direction, array $post): array
    {
        if (is_string($sort)) {
            return NamedSortProbe::rows($endpoint, [$sort, 'last_modified'], $sort, $direction, $post);
        }
        $request = LegacyAppHarness::withPost($post + [
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
            'iSortingCols' => 1, 'iSortCol_0' => $sort, 'sSortDir_0' => $direction, "bSortable_$sort" => 'true',
        ], $endpoint);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        $json = json_decode($body, true);
        if (!is_array($json) || !isset($json['aaData']) || !is_array($json['aaData'])) {
            self::fail("$endpoint did not list rows: $body");
        }

        return array_map(static fn(mixed $row): array => array_values((array) $row), $json['aaData']);
    }

    /**
     * @param list<list<mixed>> $rows
     * @return list<string>
     */
    private static function codes(array $rows): array
    {
        $codes = [];
        foreach ($rows as $row) {
            foreach ($row as $cell) {
                if (preg_match('/S00\d/', strip_tags((string) $cell), $m) === 1) {
                    $codes[] = $m[0];
                    break;
                }
            }
        }

        return $codes;
    }

    private static function boot(string $endpoint, string $type): void
    {
        $meta = self::TYPES[$type];
        $tables = ListingSortProbe::tablesFor($endpoint);
        $own = [$meta['table'], $meta['list'], 'r_sample_status', 'facility_details', 'global_config'];
        if ($type === 'covid19') {
            $own[] = 'covid19_tests';
        }
        foreach ($own as $table) {
            if (!in_array($table, $tables, true)) {
                $tables[] = $table;
            }
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE . "_$type"), $tables);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, vlsm_instance_id, status)
             VALUES (" . self::FACILITY_ID . ", 'Riverside Clinic', 1, 'test', 'active')"
        );
        $db->rawQuery('INSERT INTO r_sample_status (status_id, status_name) VALUES (' . ACCEPTED . ", 'Accepted')");
        $db->rawQuery("DELETE FROM {$meta['list']}");
        foreach ($meta['results'] as $id => $label) {
            $db->insert($meta['list'], ['result_id' => (string) $id, 'result' => $label, 'status' => 'active']);
        }
    }

    /** @param array{result: ?string, name?: list<string>, encrypted?: bool} $sample */
    private static function seed(string $type, string $code, array $sample): void
    {
        static $saved = 0;
        $saved++;
        $meta = self::TYPES[$type];
        $row = ($meta['extra'] ?? []) + [
            'sample_code' => $code,
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => self::FACILITY_ID,
            'lab_id' => self::FACILITY_ID,
            'sample_collection_date' => '2026-11-20 09:00:00',
            'sample_tested_datetime' => '2026-11-21 09:00:00',
            'result_status' => ACCEPTED,
            'result' => $sample['result'],
            'sample_package_code' => self::MANIFEST,
            'last_modified_datetime' => '2026-12-0' . $saved % 9 . ' 10:00:00',
            'is_encrypted' => ($sample['encrypted'] ?? false) ? 'yes' : 'no',
        ];
        if ($type === 'tb') {
            $row['sample_code_key'] = $saved;
        }
        foreach ($meta['name'] as $i => $column) {
            $row[$column] = $sample['name'][$i] ?? null;
        }
        LegacyAppHarness::db()->insert($meta['table'], $row);
        $error = LegacyAppHarness::db()->getLastError();
        self::assertSame('', $error, "could not save $code in {$meta['table']}: $error");
        if ($type === 'covid19') {
            // The confirmatory tests list shows a sample with a positive test.
            LegacyAppHarness::db()->insert('covid19_tests', [
                'covid19_id' => LegacyAppHarness::db()->getInsertId(), 'test_name' => 'PCR',
                'sample_tested_datetime' => '2026-11-21 09:00:00', 'result' => 'positive',
            ]);
            $error = LegacyAppHarness::db()->getLastError();
            self::assertSame('', $error, "could not save the test of $code: $error");
        }
    }
}
