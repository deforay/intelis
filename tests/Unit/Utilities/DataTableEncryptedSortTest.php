<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\DataTableUtility;
use App\Utilities\ListingFilterClauseBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A sort on a patient's name or ID, which a request can store encrypted.
 *
 * Each encrypted value carries a random nonce, so a sort on it put encrypted rows
 * in random order among the others. The sort now treats an encrypted row's value
 * as empty, read from the is_encrypted flag of the column's own table.
 */
final class DataTableEncryptedSortTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function sorts(): iterable
    {
        yield 'a patient ID' => ['vl.patient_art_no', "IF(vl.is_encrypted = 'yes', NULL, vl.patient_art_no)"];
        yield 'a child name' => ['e.child_name', "IF(e.is_encrypted = 'yes', NULL, e.child_name)"];
        yield "a mother's ID" => ['vl.mother_id', "IF(vl.is_encrypted = 'yes', NULL, vl.mother_id)"];
        yield 'an unqualified column' => ['patient_code', "IF(is_encrypted = 'yes', NULL, patient_code)"];
        $fullName = ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname');
        yield 'a whole name' => [$fullName, "IF(vl.is_encrypted = 'yes', NULL, $fullName)"];
        yield 'a facility' => ['f.facility_name', 'f.facility_name'];
        yield 'a longer column name' => ['vl.patient_id_type', 'vl.patient_id_type'];
        yield 'a column of another name' => ['vl.my_patient_name', 'vl.my_patient_name'];
        // A result label is a value: its text names no column.
        $byLabel = "CASE CAST(vl.result AS BINARY) WHEN '4' THEN 'p.patient_id' WHEN '5' THEN 'can''t x.child_id'"
            . " WHEN '6' THEN 'a \\' b.mother_name' ELSE vl.result END";
        yield 'a result label naming a column' => [$byLabel, $byLabel];
        $quoted = "COALESCE(vl.patient_name, 'unknown')";
        yield 'a patient column beside a value' => [$quoted, "IF(vl.is_encrypted = 'yes', NULL, $quoted)"];
    }

    #[DataProvider('sorts')]
    public function testASortByPositionReadsTheEncryptedFlag(string $column, string $sorted): void
    {
        $request = ['iSortCol_0' => '0', 'sSortDir_0' => 'desc', 'iSortingCols' => '1', 'bSortable_0' => 'true'];

        // With no unique tie-breaker, the stored values end the sort: each
        // ciphertext differs, so encrypted rows keep one order across pages.
        $expected = $sorted === $column ? "$sorted DESC" : "$sorted DESC, $column DESC";
        self::assertSame($expected, DataTableUtility::buildOrder($request, [$column]));
    }

    #[DataProvider('sorts')]
    public function testASortByNameReadsTheEncryptedFlag(string $column, string $sorted): void
    {
        $request = [
            'sColumns' => 'name', 'iSortCol_0' => '0', 'sSortDir_0' => 'asc', 'iSortingCols' => '1',
            'bSortable_0' => 'true',
        ];

        $expected = $sorted === $column ? "$sorted ASC" : "$sorted ASC, $column ASC";
        self::assertSame($expected, DataTableUtility::buildOrderByName($request, ['name' => $column]));
    }

    public function testATieBreakerOnAPatientColumnReadsTheFlagToo(): void
    {
        $request = [
            'sColumns' => 'facility', 'iSortCol_0' => '0', 'sSortDir_0' => 'asc', 'iSortingCols' => '1',
            'bSortable_0' => 'true',
        ];

        self::assertSame(
            "f.facility_name ASC, IF(vl.is_encrypted = 'yes', NULL, vl.patient_id) ASC, vl.id ASC",
            DataTableUtility::buildOrderByName($request, ['facility' => ['f.facility_name', 'vl.patient_id']], 'vl.id')
        );
    }

    public function testTheStoredValuesComeAfterEveryRequestedSort(): void
    {
        $request = [
            'iSortCol_0' => '0', 'sSortDir_0' => 'desc', 'iSortCol_1' => '1', 'sSortDir_1' => 'asc',
            'iSortingCols' => '2', 'bSortable_0' => 'true', 'bSortable_1' => 'true',
        ];

        self::assertSame(
            "IF(vl.is_encrypted = 'yes', NULL, vl.patient_id) DESC, f.facility_name ASC, vl.patient_id DESC",
            DataTableUtility::buildOrder($request, ['vl.patient_id', 'f.facility_name'])
        );
    }

    public function testThePrimaryKeyIsNotAddedTwice(): void
    {
        $request = ['iSortCol_0' => '0', 'sSortDir_0' => 'desc', 'iSortingCols' => '1', 'bSortable_0' => 'true'];

        self::assertSame(
            "IF(vl.is_encrypted = 'yes', NULL, vl.patient_id) DESC, vl.id DESC",
            DataTableUtility::buildOrder($request, ['vl.patient_id'], 'vl.id')
        );
        self::assertSame('vl.id DESC', DataTableUtility::buildOrder($request, ['vl.id'], 'vl.id'));
    }
}
