<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\DataTableUtility;
use PHPUnit\Framework\TestCase;

/**
 * DataTableUtility::buildOrder() turns a DataTables sort request into an
 * ORDER BY list, using only the columns the listing names.
 */
final class DataTableOrderTest extends TestCase
{
    private const COLUMNS = ['sample_code', null, '', 'facility_name'];

    public function testItSortsByTheNamedColumnsInTheRequestedDirections(): void
    {
        $request = [
            'iSortCol_0' => '3', 'sSortDir_0' => 'desc',
            'iSortCol_1' => '0', 'sSortDir_1' => 'asc',
            'iSortingCols' => '2', 'bSortable_3' => 'true', 'bSortable_0' => 'true',
        ];

        self::assertSame('facility_name DESC, sample_code ASC', DataTableUtility::buildOrder($request, self::COLUMNS));
    }

    public function testAnyOtherDirectionSortsAscending(): void
    {
        $request = [
            'iSortCol_0' => '0', 'sSortDir_0' => 'desc; DROP TABLE x', 'iSortingCols' => '1', 'bSortable_0' => 'true',
        ];

        self::assertSame('sample_code ASC', DataTableUtility::buildOrder($request, self::COLUMNS));
    }

    public function testAColumnWithNoNameIsNotSorted(): void
    {
        foreach (['1', '2', '9'] as $column) {
            $request = ['iSortCol_0' => $column, 'iSortingCols' => '1', "bSortable_$column" => 'true'];
            self::assertNull(DataTableUtility::buildOrder($request, self::COLUMNS), "column $column");
        }
    }

    public function testAHugeSortCountStopsAtTheColumnCount(): void
    {
        $request = ['iSortCol_0' => '0', 'iSortingCols' => '100000000', 'bSortable_0' => 'true'];

        $started = microtime(true);
        $order = DataTableUtility::buildOrder($request, self::COLUMNS);

        self::assertSame('sample_code ASC', $order);
        self::assertLessThan(0.5, microtime(true) - $started);
    }

    public function testNoSortRequestedGivesNoOrder(): void
    {
        self::assertNull(DataTableUtility::buildOrder([], self::COLUMNS));
    }

    public function testTheTieBreakerComesLastInTheFirstColumnsDirection(): void
    {
        $request = [
            'iSortCol_0' => '3', 'sSortDir_0' => 'desc',
            'iSortCol_1' => '0', 'sSortDir_1' => 'asc',
            'iSortingCols' => '2', 'bSortable_3' => 'true', 'bSortable_0' => 'true',
        ];

        self::assertSame(
            'facility_name DESC, sample_code ASC, vl.id DESC',
            DataTableUtility::buildOrder($request, self::COLUMNS, 'vl.id')
        );

        $request = ['iSortCol_0' => '0', 'iSortingCols' => '1', 'bSortable_0' => 'true'];
        self::assertSame('sample_code ASC, vl.id ASC', DataTableUtility::buildOrder($request, self::COLUMNS, 'vl.id'));
    }

    public function testTheTieBreakerIsNotAddedTwiceOrToNoOrder(): void
    {
        $request = ['iSortCol_0' => '0', 'sSortDir_0' => 'desc', 'iSortingCols' => '1', 'bSortable_0' => 'true'];

        self::assertSame('sample_code DESC', DataTableUtility::buildOrder($request, self::COLUMNS, 'sample_code'));
        self::assertNull(DataTableUtility::buildOrder([], self::COLUMNS, 'vl.id'));
    }
}
