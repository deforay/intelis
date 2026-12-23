<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleCodeSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The search box of the sample lists finds a code by its start and a word by the
 * places and names it is in, through indexes. When that finds nothing, it finds what
 * the list's own search finds, with one read of the samples.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleCodeSearchTest extends TestCase
{
    private const array COLUMNS = [
        'vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_art_no', 'f.facility_name',
        'testingLab.facility_name', 'f.facility_state', 's.sample_name', 'ts.status_name', 'vl.result',
        'lab_name', 'i_partner_name',
        "CONCAT_WS(' ', NULLIF(TRIM(vl.patient_first_name),''), NULLIF(TRIM(vl.patient_last_name),''))",
    ];

    private const string JOINS = 'form_vl AS vl
        LEFT JOIN facility_details AS f ON f.facility_id = vl.facility_id
        LEFT JOIN facility_details AS testingLab ON testingLab.facility_id = vl.lab_id
        LEFT JOIN batch_details AS b ON b.batch_id = vl.sample_batch_id
        LEFT JOIN r_vl_sample_type AS s ON s.sample_id = vl.specimen_type
        LEFT JOIN r_sample_status AS ts ON ts.status_id = vl.result_status
        LEFT JOIN r_implementation_partners AS r_i_p ON r_i_p.i_partner_id = vl.implementing_partner';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_sample_code_search_test'), [
            'r_sample_status', 'instruments', 'facility_details', 'batch_details', 'form_vl',
            'global_config', 'system_config', 'r_vl_sample_type',
            'r_implementation_partners',
        ]);
        LegacyAppHarness::seedDefaults('r_sample_status');
        $db->insert('batch_details', ['batch_id' => 7, 'batch_code' => 'BT2026', 'test_type' => 'vl']);
        $partner = ['i_partner_id' => 9, 'i_partner_name' => 'Helping Hands', 'i_partner_status' => 'active'];
        $db->insert('r_implementation_partners', $partner);
        $db->insert('r_vl_sample_type', ['sample_id' => 5, 'sample_name' => 'Dried Spot', 'status' => 'active']);
        foreach ([1 => 'Hill Clinic', 2 => 'River Clinic', 3 => 'Central Lab', 4 => 'Empty Post'] as $id => $name) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_state' => $id === 2 ? 'Northern' : 'Southern',
                'facility_type' => $id === 3 ? 2 : 1, 'status' => 'active',
            ]);
        }
        foreach (
            [
                1 => ['sample_code' => 'VL0001', 'facility_id' => 1],
                2 => ['sample_code' => 'VL0002', 'patient_art_no' => 'ART-77', 'facility_id' => 1, 'lab_id' => 3],
                3 => ['remote_sample_code' => 'R0001', 'facility_id' => 2, 'patient_first_name' => 'Hilla'],
                4 => ['sample_code' => 'XX9', 'sample_batch_id' => 7, 'facility_id' => 2],
                5 => ['sample_code' => 'A%9', 'facility_id' => 2, 'patient_last_name' => "O'Hara"],
                6 => [
                    'sample_code' => 'ABC9', 'facility_id' => 2, 'specimen_type' => 5, 'result' => '<20',
                    'implementing_partner' => 9,
                ],
            ] as $id => $row
        ) {
            $db->insert('form_vl', $row + [
                'vl_sample_id' => $id, 'unique_id' => "u$id", 'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1,
                'result_status' => ACCEPTED, 'last_modified_datetime' => '2026-12-01 10:00:00',
            ]);
        }
        LegacyAppHarness::withSession([]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string, ?list<int>}> */
    public static function searches(): array
    {
        return [
            'the start of a sample code' => ['VL000', [1, 2]],
            'a whole code, in small letters, with spaces around' => [' vl0002 ', [2]],
            'a remote sample code' => ['R00', [3]],
            'a patient ID' => ['ART-7', [2]],
            'a batch code' => ['BT20', [4]],
            'a percent sign is no wildcard' => ['A%9', [5]],
            'a word: the facility, and a name that starts with it' => ['hill', [1, 2, 3]],
            'a word that starts a code' => ['ABC', [6]],
            'the lab' => ['Central', [2]],
            'the province' => ['north', [3, 4, 5, 6]],
        ];
    }

    /** @return array<string, array{string, list<int>}> */
    public static function searchesAnywhere(): array
    {
        return [
            'the middle of a code' => ['0001', [1, 3]],
            'two characters' => ['R0', [3]],
            'the middle of a name, with a quote' => ["'har", [5]],
            'a sample type' => ['dried', [6]],
            'a partner, searched without its table' => ['helping', [6]],
            'a status' => ['ccepted', [1, 2, 3, 4, 5, 6]],
            'a result' => ['<20', [6]],
            'a facility with no sample' => ['Empty Post', []],
            'text that looks like a condition' => ["f.facility_name LIKE '%Hill%'", []],
            'a backslash' => ['\\', []],
            'nothing at all' => ['zqzqk', []],
        ];
    }

    /**
     * What the quick step does not find, the search finds as the list's own search does.
     *
     * @param list<int> $expected
     */
    #[DataProvider('searchesAnywhere')]
    public function testOtherwiseItFindsWhatTheListsOwnSearchFinds(string $text, array $expected): void
    {
        self::assertSame($expected, $this->matching($this->ownSearch($text)), 'the list itself');
        self::assertSame($expected, $this->found($text));
        // The samples are looked up once, so the list gets their ids, or nothing to look for.
        $ids = $expected === [] ? ' FALSE ' : ' vl.vl_sample_id IN (' . implode(',', $expected) . ') ';
        self::assertSame($ids, $this->search($text));
    }

    /** The first step answers a word. Without it, the middle of a name would be found too. */
    public function testAWordFoundThroughAnIndexLeavesOutTheMiddleOfAName(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE form_vl SET patient_last_name = 'Uphill' WHERE vl_sample_id = 4");
        $db->rawQuery("UPDATE form_vl SET lab_name = 'Hillside' WHERE vl_sample_id = 6");

        self::assertSame([1, 2, 3, 4, 6], $this->matching($this->ownSearch('hill')));
        self::assertSame([1, 2, 3, 6], $this->found('hill'));
    }

    /** Custom Tests names the place of an Outreach sample with an expression over the facility. */
    public function testAPlaceBuiltByAnExpressionIsSearchedToo(): void
    {
        $place = "IF(vl.lab_id IS NULL, f.facility_name, CONCAT(f.facility_name, ' - ', 'Market'))";
        $columns = ['vl.sample_code', 'vl.patient_first_name', $place];

        self::assertSame([1, 2, 3], $this->matching($this->search('hill', columns: $columns)));
        self::assertSame([2], $this->matching($this->search('market', columns: $columns)));
    }

    public function testAListOfOtherSamplesDoesNotGetThem(): void
    {
        self::assertSame([], $this->found('hill', ['vl.facility_id IN (4)']));
        self::assertSame([3], $this->found('hill', ['vl.facility_id IN (2)']));
        self::assertSame([], $this->found('dried', ['vl.facility_id IN (1)']));
    }

    /** @param list<int> $expected */
    #[DataProvider('searches')]
    public function testItFindsACodeOrAWordThroughAnIndex(string $text, array $expected): void
    {
        self::assertSame($expected, $this->found($text));
    }

    /** @return array<string, array{array<int|string, string>, ?list<int>}> */
    public static function lists(): array
    {
        return [
            'a list of other facilities' => [['vl.facility_id IN (2)'], []],
            'a list of another status' => [['vl.result_status = 4'], []],
            'a list by the facility itself' => [['f.facility_id IN (2)'], []],
            'a list the samples are in' => [['vl.result_status = 7', 'f.facility_id IN (1)'], [1, 2]],
            'a condition the lookup cannot check' => [["s.sample_name = 'Dried Spot'"], []],
        ];
    }

    /**
     * @param array<int|string, string> $where
     * @param list<int> $expected
     */
    #[DataProvider('lists')]
    public function testOnlyMatchesTheListCanShowCount(array $where, array $expected): void
    {
        self::assertSame($expected, $this->found('VL000', $where));
    }

    /** A code of another facility starts with the text. The list still finds its own in the middle of a code. */
    public function testAMatchTheListCannotShowDoesNotHideOneItCan(): void
    {
        self::assertSame([3], $this->found('R0001', ['vl.facility_id IN (2)']));
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET sample_code = 'ZVL0001' WHERE vl_sample_id = 4");
        self::assertSame([1], $this->found('VL0001'));
        self::assertSame([4], $this->found('VL0001', ['vl.facility_id IN (2)']));
    }

    /** Each found by the start of its own code. Neither hides the other. */
    public function testAnExternalSampleIdIsFoundNextToASampleCodeThatStartsTheSame(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE form_vl SET external_sample_code = '10025' WHERE vl_sample_id = 1");
        $db->rawQuery("UPDATE form_vl SET sample_code = '100257' WHERE vl_sample_id = 4");
        $columns = ['vl.sample_code', 'vl.external_sample_code'];

        self::assertSame([1, 4], $this->matching($this->search('10025', columns: $columns)));
        self::assertSame([4], $this->matching($this->search('10025', columns: ['vl.sample_code'])));
    }

    public function testTheOtherConditionsOfTheListStay(): void
    {
        $where = ['search' => $this->ownSearch('VL0001'), 'vl.result_status = 7', 'f.facility_id IN (1)'];
        $search = ContainerRegistry::get(SampleCodeSearch::class);

        $quick = $search->apply($where, 'VL0001', self::COLUMNS, 'form_vl');
        self::assertSame(' vl.vl_sample_id IN (1) ', $quick['search']);
        self::assertSame(array_diff_key($where, ['search' => '']), array_diff_key($quick, ['search' => '']));
        self::assertSame(['a = 1'], $search->apply(['a = 1'], 'VL0001', self::COLUMNS, 'form_vl'));
    }

    public function testManyMatchesGiveTheConditionItself(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('SET SESSION cte_max_recursion_depth = 5000');
        $db->rawQuery("INSERT INTO form_vl (vl_sample_id, unique_id, vlsm_instance_id, vlsm_country_id, result_status,
                last_modified_datetime, sample_code)
            WITH RECURSIVE n AS (SELECT 100 AS i UNION ALL SELECT i + 1 FROM n WHERE i < 2200)
            SELECT i, CONCAT('m', i), 'probe', 1, 7, NOW(), CONCAT('MANY1', i) FROM n");

        self::assertStringContainsString("vl.sample_code LIKE 'MANY1%'", $this->search('MANY1'));
        self::assertCount(2101, $this->found('MANY1'));
        self::assertCount(2101, $this->found('ANY1'), 'and when they are found anywhere');
    }

    public function testOnlyTheColumnsOfTheListAreSearched(): void
    {
        self::assertSame([], $this->matching($this->search('ART-7', columns: ['vl.sample_code'])));
        self::assertSame([], $this->matching($this->search('VL000', columns: ['f.facility_name'])));
        self::assertSame([], $this->matching($this->search('hill', columns: ['vl.sample_code', 'ts.status_name'])));
    }

    public function testAnotherTableKeepsItsSearch(): void
    {
        self::assertSame($this->ownSearch('VL000'), $this->search('VL000', table: 'user_details'));
    }

    /** @param list<string> $columns */
    private function ownSearch(string $text, array $columns = self::COLUMNS): string
    {
        return (string) ContainerRegistry::get(CommonService::class)->multipleColumnSearch($text, $columns);
    }

    /**
     * @param array<int|string, string> $where
     * @param list<string> $columns
     * @return string the condition the list searches with
     */
    private function search(
        string $text,
        array $where = [],
        array $columns = self::COLUMNS,
        string $table = 'form_vl'
    ): string {
        return ContainerRegistry::get(SampleCodeSearch::class)
            ->apply(['search' => $this->ownSearch($text, $columns)] + $where, $text, $columns, $table)['search'];
    }

    /**
     * @param array<int|string, string> $where
     * @return list<int> the samples the list shows
     */
    private function found(string $text, array $where = []): array
    {
        return $this->matching(implode(' AND ', [$this->search($text, $where), ...$where]));
    }

    /** @return list<int> */
    private function matching(string $condition): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT vl.vl_sample_id AS id FROM ' . self::JOINS . " WHERE $condition ORDER BY id"
        );
        return array_map(static fn(array $row): int => (int) $row['id'], $rows);
    }
}
