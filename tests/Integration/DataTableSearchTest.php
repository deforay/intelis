<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DataTableUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The search clauses the listing pages build from a DataTables request
 * (CommonService::multipleColumnSearch() and DataTableUtility), run against a
 * real table, so each test checks which rows a search finds.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class DataTableSearchTest extends TestCase
{
    private const DATABASE = 'intelis_datatable_search_test';
    private const COLUMNS = ['first_name', 'last_name'];

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['global_config']);
        $db->rawQuery(
            'CREATE TABLE people (
                id INT PRIMARY KEY,
                first_name VARCHAR(50) NOT NULL,
                last_name VARCHAR(50) NOT NULL
            )'
        );
        $people = [
            1 => ['John', 'Smith'],
            2 => ['John', 'Doe'],
            3 => ['Jane', 'Smith'],
            4 => ['Mary', 'Jones'],
            5 => ['James', 'Bond 007'],
            6 => ['James', 'Brown'],
            7 => ['Lab', '50%'],
            8 => ['Lab', '500'],
            9 => ['Path', 'a\\b'],
            10 => ['Path', 'ab'],
            11 => ["O'Brien", 'x_y'],
            12 => ['Under', 'xzy'],
        ];
        foreach ($people as $id => [$first, $last]) {
            $db->insert('people', ['id' => $id, 'first_name' => $first, 'last_name' => $last]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testATwoWordSearchFindsOnlyRowsHoldingBothWords(): void
    {
        $clause = $this->common()->multipleColumnSearch('john smith', self::COLUMNS, true);

        self::assertSame([1], $this->found($clause));
    }

    public function testEachWordMayMatchAnyColumn(): void
    {
        $clause = $this->common()->multipleColumnSearch('smith jane', self::COLUMNS, true);

        self::assertSame([3], $this->found($clause));
    }

    public function testWithoutSplittingTheWholePhraseMustMatchOneColumn(): void
    {
        self::assertSame([], $this->found($this->common()->multipleColumnSearch('john smith', self::COLUMNS)));
        self::assertSame([1, 2], $this->found($this->common()->multipleColumnSearch('john', self::COLUMNS)));
    }

    public function testAColumnSearchAfterAnEmptyColumnSearchesItsOwnColumn(): void
    {
        $columns = ['first_name', '', 'last_name'];
        $request = ['bSearchable_2' => 'true', 'sSearch_2' => 'Smith'];

        self::assertSame([1, 3], $this->foundBound(DataTableUtility::buildSearchWhere($request, $columns)));
        self::assertSame([1, 3], $this->found(DataTableUtility::buildSearchWhereEscaped($request, $columns)));
    }

    public function testASearchOnAnEmptyColumnSearchesNothing(): void
    {
        $columns = ['first_name', '', 'last_name'];
        $request = ['bSearchable_1' => 'true', 'sSearch_1' => 'Smith'];

        self::assertNull(DataTableUtility::buildSearchWhere($request, $columns));
        self::assertNull(DataTableUtility::buildSearchWhereEscaped($request, $columns));
    }

    public function testASearchForZeroFindsTheRowsHoldingIt(): void
    {
        self::assertSame([5, 7, 8], $this->found($this->common()->multipleColumnSearch('0', self::COLUMNS)));
        self::assertSame([5], $this->found($this->common()->multipleColumnSearch('james 0', self::COLUMNS, true)));
        $zero = DataTableUtility::buildSearchWhere(['sSearch' => '0'], self::COLUMNS);
        self::assertSame([5, 7, 8], $this->foundBound($zero));
        self::assertSame(
            [5, 7, 8],
            $this->found(DataTableUtility::buildSearchWhereEscaped(['sSearch' => '0'], self::COLUMNS))
        );

        $columnSearch = ['bSearchable_1' => 'true', 'sSearch_1' => '0'];
        $zeroColumn = DataTableUtility::buildSearchWhere($columnSearch, self::COLUMNS);
        self::assertSame([5, 7, 8], $this->foundBound($zeroColumn));
    }

    public function testABlankSearchBuildsNoClause(): void
    {
        self::assertNull($this->common()->multipleColumnSearch('   ', self::COLUMNS, true));
        self::assertNull(DataTableUtility::buildSearchWhere(['sSearch' => ' '], self::COLUMNS));
        $blankColumn = ['bSearchable_0' => 'true', 'sSearch_0' => ' '];
        self::assertNull(DataTableUtility::buildSearchWhere($blankColumn, self::COLUMNS));
    }

    /** @return array<string, array{string, int, list<int>}> the search, the column holding it, the rows */
    public static function literalSearches(): array
    {
        return [
            'a percent sign' => ['50%', 1, [7]],
            'an underscore' => ['x_y', 1, [11]],
            'a backslash' => ['a\\b', 1, [9]],
            'a quote' => ["O'Brien", 0, [11]],
        ];
    }

    /** @param list<int> $expected */
    #[DataProvider('literalSearches')]
    public function testSearchCharactersMatchThemselves(string $search, int $column, array $expected): void
    {
        $request = ['sSearch' => $search];
        self::assertSame($expected, $this->found($this->common()->multipleColumnSearch($search, self::COLUMNS)));
        self::assertSame($expected, $this->found($this->common()->multipleColumnSearch($search, self::COLUMNS, true)));
        self::assertSame($expected, $this->foundBound(DataTableUtility::buildSearchWhere($request, self::COLUMNS)));
        self::assertSame($expected, $this->found(DataTableUtility::buildSearchWhereEscaped($request, self::COLUMNS)));

        $columnSearch = ["bSearchable_$column" => 'true', "sSearch_$column" => $search];
        $bound = DataTableUtility::buildSearchWhere($columnSearch, self::COLUMNS);
        self::assertSame($expected, $this->foundBound($bound));
        $escaped = DataTableUtility::buildSearchWhereEscaped($columnSearch, self::COLUMNS);
        self::assertSame($expected, $this->found($escaped));
    }

    public function testASearchWritesNothingToTheFileCache(): void
    {
        $before = $this->cacheFiles();
        $request = [
            'sSearch' => 'cache-probe',
            'iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true', 'sSortDir_0' => 'asc',
        ];

        $this->common()->multipleColumnSearch('cache-probe', self::COLUMNS, true);
        DataTableUtility::buildSearchWhere($request, self::COLUMNS);
        DataTableUtility::buildSearchWhereEscaped($request, self::COLUMNS);
        DataTableUtility::buildOrder($request, self::COLUMNS);

        self::assertSame($before, $this->cacheFiles());
    }

    private function common(): CommonService
    {
        return ContainerRegistry::get(CommonService::class);
    }

    /** @return list<int> the ids of the rows the clause finds */
    private function found(?string $clause): array
    {
        self::assertNotNull($clause, 'the search built no clause');
        $rows = LegacyAppHarness::db()->rawQuery("SELECT id FROM people WHERE $clause ORDER BY id");
        return array_map(intval(...), array_column($rows, 'id'));
    }

    /** @return list<string> every file in the file cache */
    private function cacheFiles(): array
    {
        $dir = CACHE_PATH . DIRECTORY_SEPARATOR . 'file_cache';
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $entries = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($entries) as $entry) {
            $files[] = (string) $entry;
        }
        sort($files);
        return $files;
    }

    /**
     * @param array{0: string, 1: array<mixed>}|null $where a clause and its bound values
     * @return list<int>
     */
    private function foundBound(?array $where): array
    {
        self::assertNotNull($where, 'the search built no clause');
        $rows = LegacyAppHarness::db()->rawQuery("SELECT id FROM people WHERE {$where[0]} ORDER BY id", $where[1]);
        return array_map(intval(...), array_column($rows, 'id'));
    }
}
