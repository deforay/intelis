<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\SampleCodeSearch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The search box of the sample lists finds a code by its start, through an index.
 * A search that is no code, or that finds nothing this way, is left to the search
 * that looks anywhere.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleCodeSearchTest extends TestCase
{
    private const array COLUMNS = [
        'vl.sample_code', 'vl.remote_sample_code', 'b.batch_code', 'vl.patient_art_no', 'f.facility_name',
    ];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database('intelis_sample_code_search_test'), [
            'r_sample_status', 'instruments', 'facility_details', 'batch_details', 'form_vl',
            'global_config', 'system_config',
        ]);
        LegacyAppHarness::seedDefaults('r_sample_status');
        $db->insert('batch_details', ['batch_id' => 7, 'batch_code' => 'BT2026', 'test_type' => 'vl']);
        foreach ([1, 2] as $facility) {
            $db->insert('facility_details', [
                'facility_id' => $facility, 'facility_name' => "Site $facility",
                'facility_type' => 1, 'status' => 'active',
            ]);
        }
        foreach (
            [
                1 => ['sample_code' => 'VL0001', 'facility_id' => 1],
                2 => ['sample_code' => 'VL0002', 'patient_art_no' => 'ART-77', 'facility_id' => 1],
                3 => ['remote_sample_code' => 'R0001', 'facility_id' => 2],
                4 => ['sample_code' => 'XX9', 'sample_batch_id' => 7, 'facility_id' => 2],
                5 => ['sample_code' => 'A%9', 'facility_id' => 2],
                6 => ['sample_code' => 'ABC9', 'facility_id' => 2],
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
            'the middle of a code is left to the other search' => ['0001', null],
            'a name is left to the other search' => ['Smith', null],
            'two characters are left to the other search' => ['R0', null],
            'nothing' => ['', null],
        ];
    }

    /** @param ?list<int> $expected */
    #[DataProvider('searches')]
    public function testItFindsACodeByItsStart(string $text, ?array $expected): void
    {
        self::assertSame($expected, $this->found($text));
    }

    /** @return array<string, array{array<int|string, string>, ?list<int>}> */
    public static function lists(): array
    {
        return [
            'a list of the user\'s facilities' => [['vl.facility_id IN (2)'], null],
            'a list of other statuses' => [['vl.result_status = 4'], null],
            'a list of another facility' => [['f.facility_id IN (2)'], null],
            'a list the samples are in' => [['vl.result_status = 7', 'f.facility_id IN (1)'], [1, 2]],
            'a condition the lookup cannot check' => [["s.sample_name = 'Plasma'"], null],
        ];
    }

    /**
     * A match the list does not show, at another facility or with another status, does
     * not stop the other search, which may find a sample the list does show.
     *
     * @param array<int|string, string> $where
     * @param ?list<int> $expected
     */
    #[DataProvider('lists')]
    public function testOnlyMatchesTheListCanShowCount(array $where, ?array $expected): void
    {
        self::assertSame($expected, $this->found('VL000', $where));
    }

    public function testTheOtherConditionsOfTheListStay(): void
    {
        $where = ['search' => 'slow', 'vl.result_status = 7', 'f.facility_id IN (1)'];
        $search = ContainerRegistry::get(SampleCodeSearch::class);

        $quick = $search->apply($where, 'VL0001', self::COLUMNS, 'form_vl');
        self::assertSame(' vl.vl_sample_id IN (1) ', $quick['search']);
        self::assertSame(array_diff_key($where, ['search' => '']), array_diff_key($quick, ['search' => '']));
        self::assertSame($where, $search->apply($where, 'Smith', self::COLUMNS, 'form_vl'));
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

        self::assertStringContainsString("vl.sample_code LIKE 'MANY1%'", (string) $this->search('MANY1'));
        self::assertCount(2101, (array) $this->found('MANY1'));
    }

    public function testOnlyTheColumnsOfTheListAreSearched(): void
    {
        self::assertNull($this->search('ART-7', columns: ['vl.sample_code']));
        self::assertNull($this->search('VL000', columns: ['f.facility_name']));
        self::assertNull($this->search('VL000', table: 'user_details'));
    }

    /**
     * @param array<int|string, string> $where
     * @param list<string> $columns
     * @return ?string the quick condition; null when the search is left to the other one
     */
    private function search(
        string $text,
        array $where = [],
        array $columns = self::COLUMNS,
        string $table = 'form_vl'
    ): ?string {
        $search = ContainerRegistry::get(SampleCodeSearch::class)
            ->apply(['search' => 'slow'] + $where, $text, $columns, $table)['search'];
        return $search === 'slow' ? null : $search;
    }

    /**
     * @param array<int|string, string> $where
     * @return ?list<int> the samples the quick search finds
     */
    private function found(string $text, array $where = []): ?array
    {
        $condition = $this->search($text, $where);
        if ($condition === null) {
            return null;
        }
        $rows = LegacyAppHarness::db()->rawQuery(
            "SELECT vl.vl_sample_id AS id FROM form_vl AS vl
                LEFT JOIN batch_details AS b ON b.batch_id = vl.sample_batch_id WHERE $condition ORDER BY id"
        );
        return array_map(static fn(array $row): int => (int) $row['id'], $rows);
    }
}
