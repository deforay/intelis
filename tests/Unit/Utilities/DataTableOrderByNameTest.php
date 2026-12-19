<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\DataTableUtility;
use PHPUnit\Framework\TestCase;

/**
 * DataTableUtility::buildOrderByName() finds a sort by the name the table gives
 * its column (sColumns), not by the column's position, so a column shown only on
 * some installs cannot move a sort onto its neighbour.
 */
final class DataTableOrderByNameTest extends TestCase
{
    private const COLUMNS = [
        'sample_code'   => ['vl.sample_code', 'vl.facility_id'],
        'last_modified' => 'vl.last_modified_datetime',
        'status'        => 'ts.status_name',
    ];

    /** @param array<string, string> $extra */
    private static function request(string $columns, int $column, string $dir = 'desc', array $extra = []): array
    {
        return $extra + [
            'sColumns' => $columns, 'iSortingCols' => '1',
            'iSortCol_0' => (string) $column, 'sSortDir_0' => $dir, "bSortable_$column" => 'true',
        ];
    }

    public function testTheSortFollowsTheNameWhereverTheColumnIs(): void
    {
        // The same column at position 3 on one install and 4 on another, where an
        // extra column comes first.
        self::assertSame(
            'vl.last_modified_datetime DESC, vl.id DESC',
            DataTableUtility::buildOrderByName(
                self::request(',sample_code,status,last_modified', 3),
                self::COLUMNS,
                'vl.id'
            )
        );
        self::assertSame(
            'vl.last_modified_datetime DESC, vl.id DESC',
            DataTableUtility::buildOrderByName(
                self::request(',sample_code,lab_code,status,last_modified', 4),
                self::COLUMNS,
                'vl.id'
            )
        );
    }

    public function testAListOfColumnsSortsByEachInTheSameDirection(): void
    {
        self::assertSame(
            'vl.sample_code ASC, vl.facility_id ASC, vl.id ASC',
            DataTableUtility::buildOrderByName(self::request('sample_code,status', 0, 'asc'), self::COLUMNS, 'vl.id')
        );
    }

    public function testSeveralSortsKeepTheirOrderAndTheTieBreakerTakesTheFirstDirection(): void
    {
        $request = self::request(',sample_code,status,last_modified', 2, 'asc', [
            'iSortingCols' => '2', 'iSortCol_1' => '3', 'sSortDir_1' => 'desc', 'bSortable_3' => 'true',
        ]);

        self::assertSame(
            'ts.status_name ASC, vl.last_modified_datetime DESC, vl.id ASC',
            DataTableUtility::buildOrderByName($request, self::COLUMNS, 'vl.id')
        );
    }

    public function testIndexTieBreakersComeAfterEverySortTheUserAskedFor(): void
    {
        // Sample ID, then Last Modified: two samples with one code at two
        // facilities must be ordered by date, not by facility.
        $request = self::request('sample_code,status,last_modified', 0, 'asc', [
            'iSortingCols' => '2', 'iSortCol_1' => '2', 'sSortDir_1' => 'desc', 'bSortable_2' => 'true',
        ]);

        self::assertSame(
            'vl.sample_code ASC, vl.last_modified_datetime DESC, vl.facility_id ASC, vl.id ASC',
            DataTableUtility::buildOrderByName($request, self::COLUMNS, 'vl.id')
        );
    }

    public function testAColumnThatIsNotSortableOrHasNoKnownNameAddsNothing(): void
    {
        // The checkbox column has no name; "result" is not in the map; status is
        // marked not sortable; position 9 is past the end.
        foreach ([[0, []], [2, []], [3, ['bSortable_3' => 'false']], [9, []]] as [$column, $extra]) {
            $request = self::request(',sample_code,result,status', $column, 'desc', $extra);
            if ($extra !== []) {
                unset($request["bSortable_$column"]);
                $request += $extra;
            }
            self::assertNull(DataTableUtility::buildOrderByName($request, self::COLUMNS, 'vl.id'), "column $column");
        }
    }

    public function testANameCarryingSqlIsOnlyAName(): void
    {
        $request = self::request('sample_code,status; DROP TABLE form_vl', 1);

        self::assertNull(DataTableUtility::buildOrderByName($request, self::COLUMNS, 'vl.id'));
    }

    public function testAnyOtherDirectionSortsAscending(): void
    {
        self::assertSame(
            'ts.status_name ASC, vl.id ASC',
            DataTableUtility::buildOrderByName(
                self::request('sample_code,status', 1, 'desc, 1'),
                self::COLUMNS,
                'vl.id'
            )
        );
    }

    public function testARequestWithoutNamesOrSortGivesNoOrder(): void
    {
        $request = self::request('sample_code,status', 1);
        unset($request['sColumns']);
        self::assertNull(DataTableUtility::buildOrderByName($request, self::COLUMNS, 'vl.id'));

        $request = self::request('sample_code,status', 1);
        $request['sColumns'] = ['status'];
        self::assertNull(DataTableUtility::buildOrderByName($request, self::COLUMNS, 'vl.id'));

        self::assertNull(DataTableUtility::buildOrderByName(['sColumns' => 'status'], self::COLUMNS, 'vl.id'));
    }

    public function testTheTieBreakerIsNotRepeatedAndAColumnIsNotSortedTwice(): void
    {
        $columns = self::COLUMNS + ['id' => 'vl.id', 'code_again' => 'vl.sample_code'];
        $request = self::request('id,code_again,sample_code', 0, 'desc', [
            'iSortingCols' => '3', 'iSortCol_1' => '1', 'sSortDir_1' => 'asc', 'bSortable_1' => 'true',
            'iSortCol_2' => '2', 'sSortDir_2' => 'asc', 'bSortable_2' => 'true',
        ]);

        self::assertSame(
            'vl.id DESC, vl.sample_code ASC, vl.facility_id ASC',
            DataTableUtility::buildOrderByName($request, $columns, 'vl.id')
        );
    }

    public function testAHugeSortCountStopsAtTheNumberOfColumns(): void
    {
        $request = self::request('sample_code,status', 1, 'asc', ['iSortingCols' => '100000000']);

        self::assertSame('ts.status_name ASC', DataTableUtility::buildOrderByName($request, self::COLUMNS));
    }
}
