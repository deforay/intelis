<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\CommonService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\NamedSortProbe;
use Tests\Support\TestRun;

use const COUNTRY\DRC;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\CANCELLED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The Result Status and manual result entry lists of every test type, sorted by
 * the column clicked.
 *
 * They sorted by column position. The Result Status lists left the row checkbox
 * out of their column list, and some listed a column the table does not show, so
 * a click on a heading sorted by another column. The manual result entry lists of
 * COVID-19, EID, Hepatitis and TB listed Facility after the patient columns, where
 * the table shows it before them. The tables now name their columns, and each list
 * sorts by the name. NamedSortProbe sends the names after an unnamed column and a
 * name no list knows, so a sort that still went by position lands on another column.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ResultStatusAndManualEntryListsTest extends TestCase
{
    private const DATABASE = 'intelis_status_manual_lists_test';

    private const FACILITY_ID = 11;

    /** A key of the length sodium's secretbox needs, for the encrypted names. */
    private const KEY = 'status-manual-lists-test-key-32b';

    /**
     * Per test type: its table, primary key, result columns, patient name columns
     * and other columns a sample needs.
     */
    private const TYPES = [
        'vl' => [
            'table' => 'form_vl', 'results' => ['result'],
            'name' => ['patient_first_name', 'patient_middle_name', 'patient_last_name'],
            'extra' => ['vlsm_instance_id' => 'test'],
        ],
        'cd4' => [
            'table' => 'form_cd4', 'results' => ['cd4_result'],
            'name' => ['patient_first_name', 'patient_middle_name', 'patient_last_name'],
            'extra' => ['vlsm_instance_id' => 'test'],
        ],
        'generic' => [
            'table' => 'form_generic', 'results' => ['result'],
            'name' => ['patient_first_name', 'patient_middle_name', 'patient_last_name'],
            'extra' => ['vlsm_instance_id' => 'test', 'request_created_by' => '1'],
        ],
        'eid' => [
            'table' => 'form_eid', 'results' => ['result'], 'name' => ['child_name', 'child_surname'],
            'extra' => ['vlsm_instance_id' => 'test'],
        ],
        'covid19' => [
            'table' => 'form_covid19', 'results' => ['result'], 'name' => ['patient_name', 'patient_surname'],
            'extra' => [],
        ],
        'hepatitis' => [
            'table' => 'form_hepatitis', 'results' => ['hcv_vl_count', 'hbv_vl_count'],
            'name' => ['patient_name', 'patient_surname'], 'extra' => [],
        ],
        'tb' => [
            'table' => 'form_tb', 'results' => ['result'], 'name' => ['patient_name', 'patient_surname'],
            'extra' => [],
        ],
    ];

    /**
     * Each list: its test type, the column names its table gives, and the fields
     * its page sends by default.
     *
     * @return array<string, array{string, string, list<string>, array<string, string>}>
     */
    private static function lists(): array
    {
        $status = ['statusFilter' => 'notApprovedOrRejected'];
        $manual = ['status' => 'no_result'];
        $common = ['sample_code', 'remote_sample_code', 'batch_code', 'facility', 'last_modified'];
        $patient = ['patient_id', 'patient_name'];
        $child = ['child_id', 'child_name', 'mother_id', 'mother_name'];
        $lab = ['testing_lab', 'sample_type', 'result', 'status'];

        return [
            'CD4 Result Status' => ['/cd4/results/get-cd4-result-status.php', 'cd4',
                [...$common, 'sample_collection_date', ...$patient, 'sample_type', 'result'], $status],
            'COVID-19 Result Status' => ['/covid-19/results/get-covid-19-result-status.php', 'covid19',
                [...$common, 'sample_collection_date', ...$patient, 'result'], $status],
            'EID Result Status' => ['/eid/results/get-eid-result-status.php', 'eid',
                [...$common, 'sample_collection_date', ...$child, 'result'], $status],
            'Hepatitis Result Status' => ['/hepatitis/results/get-hepatitis-result-status.php', 'hepatitis',
                [...$common, 'sample_collection_date', ...$patient, 'hcv_result', 'hbv_result'], $status],
            'TB Result Status' => ['/tb/results/get-tb-result-status.php', 'tb',
                [...$common, 'sample_collection_date', ...$patient, 'result'], $status],
            'VL manual result entry' => ['/vl/results/get-manual-results.php', 'vl',
                [...$common, ...$patient, ...$lab], $manual],
            'CD4 manual result entry' => ['/cd4/results/get-manual-results.php', 'cd4',
                [...$common, ...$patient, ...$lab], $manual],
            'Custom Tests manual result entry' => ['/generic-tests/results/get-manual-results.php', 'generic',
                [...$common, ...$patient, ...$lab], $manual],
            'COVID-19 manual result entry' => [
                '/covid-19/results/covid-19-samples-for-manual-result-entry.php', 'covid19',
                [...$common, ...$patient, 'result', 'status'], $manual,
            ],
            'EID manual result entry' => ['/eid/results/eid-samples-for-manual-result-entry.php', 'eid',
                [...$common, ...$child, 'result', 'status'], $manual],
            'Hepatitis manual result entry' => [
                '/hepatitis/results/hepatitis-samples-for-manual-result-entry.php', 'hepatitis',
                [...$common, ...$patient, 'hcv_result', 'hbv_result', 'status'], $manual,
            ],
            'TB manual result entry' => ['/tb/results/tb-samples-for-manual-result-entry.php', 'tb',
                [...$common, ...$patient, 'result', 'status'], $manual],
        ];
    }

    /** @return iterable<string, array{string, string, list<string>, array<string, string>}> */
    public static function everyList(): iterable
    {
        yield from self::lists();
    }

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        // A list of samples with no result yet looked each result up by NULL, a
        // deprecated array key since PHP 8.5: every row logged a warning.
        set_error_handler(static function (int $level, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $level, $file, $line);
        }, E_DEPRECATED | E_USER_DEPRECATED);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * The page's default filter lists S001 to S003: on Result Status, results
     * waiting for review, and on manual result entry, received samples with no
     * result yet. The three are modified in the order 3, 1, 2, which neither their
     * codes nor the order they were saved in follow. S004 to S006 are left out,
     * S005 by its status alone and S006 by its result alone.
     *
     * @param list<string> $names
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('everyList')]
    public function testTheDefaultFilterSortsByLastModified(
        string $endpoint,
        string $type,
        array $names,
        array $post
    ): void {
        self::boot($endpoint, $type);
        $manual = isset($post['status']);
        $result = $manual ? null : '500';
        $second = $manual ? RECEIVED_AT_TESTING_LAB : PENDING_APPROVAL;
        $received = RECEIVED_AT_TESTING_LAB;
        self::seed($type, 'S001', ['result' => $result, 'status' => $received, 'modified' => '2026-12-02']);
        self::seed($type, 'S002', ['result' => $result, 'status' => $second, 'modified' => '2026-12-03']);
        self::seed($type, 'S003', ['result' => $result, 'status' => $received, 'modified' => '2026-12-01']);
        self::seed($type, 'S004', ['result' => '500', 'status' => ACCEPTED, 'modified' => '2026-12-04']);
        self::seed($type, 'S005', ['result' => $result, 'status' => CANCELLED, 'modified' => '2026-12-05']);
        self::seed($type, 'S006', [
            'result' => $manual ? '500' : null, 'status' => RECEIVED_AT_TESTING_LAB, 'modified' => '2026-12-06',
        ]);

        self::assertSame(['S002', 'S001', 'S003'], NamedSortProbe::codes(
            $endpoint,
            $names,
            'last_modified',
            'desc',
            '/S00\d/',
            $post
        ));
    }

    /**
     * The facilities sort Amber, Hilltop, Riverside, which neither the sample codes
     * nor the order the samples were saved in follow. The manual result entry lists
     * of COVID-19, EID, Hepatitis and TB sorted Facility by a patient column.
     *
     * @param list<string> $names
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('everyList')]
    public function testTheFacilitySortsByTheFacilityName(
        string $endpoint,
        string $type,
        array $names,
        array $post
    ): void {
        self::boot($endpoint, $type);
        $facilities = ['S001' => self::FACILITY_ID, 'S002' => self::FACILITY_ID + 2, 'S003' => self::FACILITY_ID + 1];
        foreach ($facilities as $code => $facility) {
            self::seed($type, $code, ['result' => '500', 'status' => ACCEPTED, 'facility' => $facility]);
        }
        // Every sample with a result, whatever its status.
        $post = isset($post['status']) ? ['status' => 'result'] : ['statusFilter' => 'cancellable'];

        self::assertSame(
            ['S002', 'S003', 'S001'],
            NamedSortProbe::codes($endpoint, $names, 'facility', 'asc', '/S00\d/', $post)
        );
    }

    /**
     * Sorted by first name alone, by surname alone or without the middle name, the
     * samples come in another order than by the whole name.
     *
     * @param list<string> $names
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('everyList')]
    public function testThePatientNameSortsByTheWholeName(
        string $endpoint,
        string $type,
        array $names,
        array $post
    ): void {
        self::boot($endpoint, $type);
        $threeParts = count(self::TYPES[$type]['name']) === 3;
        $people = $threeParts
            ? ['S001' => ['Alex', 'Bea', 'Adams'], 'S002' => ['Alex', 'Ann', 'Zulu'],
                'S003' => ['Ben', null, 'Zed'], 'S004' => ['Ben', null, 'Aaron']]
            : ['S001' => ['Ann', 'Zulu'], 'S002' => ['Ann', 'Adams'], 'S003' => ['Bob', 'Aaron']];
        foreach ($people as $code => $name) {
            self::seed($type, $code, ['result' => '500', 'status' => ACCEPTED, 'name' => $name]);
        }
        // Every sample with a result, whatever its status.
        $post = isset($post['status']) ? ['status' => 'result'] : ['statusFilter' => 'cancellable'];
        $sortBy = $type === 'eid' ? 'child_name' : 'patient_name';

        $expected = $threeParts ? ['S002', 'S001', 'S004', 'S003'] : ['S002', 'S001', 'S003'];
        self::assertSame($expected, NamedSortProbe::codes($endpoint, $names, $sortBy, 'asc', '/S00\d/', $post));
    }

    /** @return iterable<string, array{string, string, list<string>, array<string, string>, string}> */
    public static function encryptedNames(): iterable
    {
        $lists = self::lists();
        yield 'CD4 Result Status' => [...$lists['CD4 Result Status'], 'Ann Bea Zulu&lt;b&gt;'];
        yield 'EID Result Status' => [...$lists['EID Result Status'], 'Ann Zulu&lt;b&gt;'];
        yield 'EID manual result entry' => [...$lists['EID manual result entry'], 'Ann Zulu&lt;b&gt;'];
    }

    /**
     * On an install that encrypts patient details, the list shows the name as it
     * was entered. CD4 Result Status decrypted the name parts before it read them
     * and showed no name, and the EID lists left the child's surname encrypted or
     * did not read it. The name shows as text: markup in it is escaped.
     *
     * @param list<string> $names
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('encryptedNames')]
    public function testAnEncryptedNameShowsAsEntered(
        string $endpoint,
        string $type,
        array $names,
        array $post,
        string $shown
    ): void {
        self::boot($endpoint, $type);
        LegacyAppHarness::db()->insert('global_config', ['name' => 'key', 'value' => self::KEY]);
        // The surname holds markup, which the list shows as text.
        $name = $type === 'eid' ? ['Ann', 'Zulu<b>'] : ['Ann', 'Bea', 'Zulu<b>'];
        $manual = isset($post['status']);
        self::seed($type, 'S001', [
            'result' => $manual ? null : '500', 'status' => RECEIVED_AT_TESTING_LAB,
            'name' => array_map(
                static fn(string $part): string => CommonService::encrypt($part, self::KEY),
                $name
            ),
            'encrypted' => true,
        ]);

        $rows = NamedSortProbe::rows($endpoint, $names, 'last_modified', 'desc', $post);
        self::assertCount(1, $rows);
        $cells = array_map(static fn(mixed $cell): string => trim((string) $cell), $rows[0]);
        self::assertContains($shown, $cells, 'the name is not shown as entered: ' . json_encode($cells));
    }

    /** @return iterable<string, array{string, string, list<string>, array<string, string>, string}> */
    public static function drcHiddenNames(): iterable
    {
        $lists = self::lists();
        foreach (['EID Result Status', 'EID manual result entry'] as $list) {
            foreach (['child_name', 'mother_name'] as $hidden) {
                yield "$list, $hidden" => [...$lists[$list], $hidden];
            }
        }
    }

    /**
     * The DRC form shows neither the child's nor the mother's name, so a request
     * that sorts by one of them and then by Last Modified lists the samples newest
     * first. Sorted by the name, they would come in the opposite order.
     *
     * @param list<string> $names
     * @param array<string, string> $post
     */
    #[RunInSeparateProcess]
    #[DataProvider('drcHiddenNames')]
    public function testTheDrcFormDoesNotSortByTheNamesItHides(
        string $endpoint,
        string $type,
        array $names,
        array $post,
        string $hidden
    ): void {
        self::boot($endpoint, $type);
        LegacyAppHarness::db()->insert('global_config', ['name' => 'vl_form', 'value' => (string) DRC]);
        $result = isset($post['status']) ? null : '500';
        $samples = ['S001' => ['Al', '2026-12-01'], 'S002' => ['Bo', '2026-12-02'], 'S003' => ['Cy', '2026-12-03']];
        foreach ($samples as $code => [$name, $modified]) {
            self::seed($type, $code, [
                'result' => $result, 'status' => RECEIVED_AT_TESTING_LAB, 'name' => [$name, null],
                'modified' => $modified,
            ]);
        }
        LegacyAppHarness::db()->rawQuery('UPDATE form_eid SET mother_name = child_name');

        $rows = NamedSortProbe::rows($endpoint, $names, $hidden, 'asc', $post, ['last_modified', 'desc']);
        $codes = array_map(static fn(array $row): string => self::codeIn($row), $rows);
        self::assertSame(['S003', 'S002', 'S001'], $codes);
    }

    /**
     * A Hepatitis sample can have one of its two counts. Result Status lists a
     * sample with either count, and manual result entry lists a sample still
     * missing either count.
     */
    #[RunInSeparateProcess]
    #[DataProvider('hepatitisLists')]
    public function testAHepatitisSampleWithOneCount(
        string $endpoint,
        array $names,
        array $post,
        array $expected
    ): void {
        self::boot($endpoint, 'hepatitis');
        $received = RECEIVED_AT_TESTING_LAB;
        self::seed('hepatitis', 'S001', ['status' => $received, 'counts' => ['500', null], 'modified' => '2026-12-02']);
        self::seed('hepatitis', 'S002', ['status' => $received, 'counts' => [null, '500'], 'modified' => '2026-12-03']);
        self::seed('hepatitis', 'S003', ['status' => $received, 'counts' => [null, null], 'modified' => '2026-12-01']);

        self::assertSame(
            $expected,
            NamedSortProbe::codes($endpoint, $names, 'last_modified', 'desc', '/S00\d/', $post)
        );
    }

    /** @return iterable<string, array{string, list<string>, array<string, string>, list<string>}> */
    public static function hepatitisLists(): iterable
    {
        $lists = self::lists();
        [$endpoint, , $names, $post] = $lists['Hepatitis Result Status'];
        yield 'Result Status' => [$endpoint, $names, $post, ['S002', 'S001']];
        [$endpoint, , $names, $post] = $lists['Hepatitis manual result entry'];
        yield 'manual result entry' => [$endpoint, $names, $post, ['S002', 'S001', 'S003']];
    }

    /** @param list<mixed> $row */
    private static function codeIn(array $row): string
    {
        foreach ($row as $cell) {
            if (preg_match('/S00\d/', strip_tags((string) $cell), $m) === 1) {
                return $m[0];
            }
        }
        self::fail('a row without a sample code: ' . json_encode($row));
    }

    private static function boot(string $endpoint, string $type): void
    {
        $tables = ListingSortProbe::tablesFor($endpoint);
        if (!in_array(self::TYPES[$type]['table'], $tables, true)) {
            $tables[] = self::TYPES[$type]['table'];
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE . "_$type"), $tables);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, vlsm_instance_id, status)
             VALUES (" . self::FACILITY_ID . ", 'Riverside Clinic', 1, 'test', 'active'),
                    (" . (self::FACILITY_ID + 1) . ", 'Hilltop Clinic', 1, 'test', 'active'),
                    (" . (self::FACILITY_ID + 2) . ", 'Amber Clinic', 1, 'test', 'active')"
        );
        $db->rawQuery(
            'INSERT INTO r_sample_status (status_id, status_name) VALUES'
            . ' (' . RECEIVED_AT_TESTING_LAB . ", 'Received at Testing Lab'), (" . ACCEPTED . ", 'Accepted'),"
            . ' (' . PENDING_APPROVAL . ", 'Pending Approval'), (" . CANCELLED . ", 'Cancelled')"
        );
    }

    /**
     * @param array{
     *     result?: ?string, counts?: list<?string>, status: int, modified?: string, name?: list<?string>,
     *     encrypted?: bool, facility?: int
     * } $sample
     */
    private static function seed(string $type, string $code, array $sample): void
    {
        static $saved = 0;
        $saved++;
        $meta = self::TYPES[$type];
        $row = $meta['extra'] + [
            'sample_code' => $code,
            'unique_id' => bin2hex(random_bytes(8)),
            'facility_id' => $sample['facility'] ?? self::FACILITY_ID,
            'sample_collection_date' => '2026-11-20 09:00:00',
            'result_status' => $sample['status'],
            'last_modified_datetime' => ($sample['modified'] ?? '2026-12-01') . ' 10:00:00',
            'is_encrypted' => ($sample['encrypted'] ?? false) ? 'yes' : 'no',
        ];
        if ($type === 'tb') {
            $row['sample_code_key'] = $saved;
        }
        foreach ($meta['results'] as $i => $column) {
            $row[$column] = isset($sample['counts']) ? $sample['counts'][$i] : $sample['result'] ?? null;
        }
        foreach ($meta['name'] as $i => $column) {
            $row[$column] = $sample['name'][$i] ?? null;
        }
        LegacyAppHarness::db()->insert($meta['table'], $row);
        $error = LegacyAppHarness::db()->getLastError();
        self::assertSame('', $error, "could not save $code in {$meta['table']}: $error");
    }
}
