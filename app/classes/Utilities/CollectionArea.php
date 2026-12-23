<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * SQL for where a sample was collected.
 *
 * A clinic's sample takes the province and district of its facility. An Outreach
 * sample has no clinic: the one Outreach facility has no district, and the sample
 * keeps its own. The facility comes first, so a clinic's sample costs no lookup.
 *
 * Only the tests in TESTS have the sample columns. For any other test each method
 * returns the plain facility column, so shared reports can use it for every test.
 */
final class CollectionArea
{
    /** The tests whose table has collection_district_id and collection_place. */
    private const array TESTS = ['generic-tests'];

    public static function supports(string $testType): bool
    {
        return in_array($testType, self::TESTS, true);
    }

    /**
     * Every expression at once, for a list's query.
     *
     * @return array{facility: string, province: string, district: string, provinceId: string, districtId: string}
     */
    public static function columns(string $sample = 'vl', string $facility = 'f', string $testType = 'generic-tests'): array
    {
        return [
            'facility' => self::facilityName($sample, $facility, $testType),
            'province' => self::province($sample, $facility, $testType),
            'district' => self::district($sample, $facility, $testType),
            'provinceId' => self::provinceId($sample, $facility, $testType),
            'districtId' => self::districtId($sample, $facility, $testType),
        ];
    }

    public static function districtId(string $sample = 'vl', string $facility = 'f', string $testType = 'generic-tests'): string
    {
        $column = "$facility.facility_district_id";
        return self::supports($testType) ? "COALESCE($column, $sample.collection_district_id)" : $column;
    }

    public static function district(string $sample = 'vl', string $facility = 'f', string $testType = 'generic-tests'): string
    {
        $column = "$facility.facility_district";
        return self::supports($testType)
            ? "COALESCE($column, (SELECT cd.geo_name FROM geographical_divisions AS cd"
                . " WHERE cd.geo_id = $sample.collection_district_id))"
            : $column;
    }

    public static function provinceId(string $sample = 'vl', string $facility = 'f', string $testType = 'generic-tests'): string
    {
        $column = "$facility.facility_state_id";
        return self::supports($testType)
            ? "COALESCE($column, (SELECT CAST(cd.geo_parent AS UNSIGNED) FROM geographical_divisions AS cd"
                . " WHERE cd.geo_id = $sample.collection_district_id))"
            : $column;
    }

    public static function province(string $sample = 'vl', string $facility = 'f', string $testType = 'generic-tests'): string
    {
        $column = "$facility.facility_state";
        return self::supports($testType)
            ? "COALESCE($column, (SELECT cp.geo_name FROM geographical_divisions AS cd"
                . " JOIN geographical_divisions AS cp ON cp.geo_id = CAST(cd.geo_parent AS UNSIGNED)"
                . " WHERE cd.geo_id = $sample.collection_district_id))"
            : $column;
    }

    /** The facility's name, with the place of an Outreach sample after it. */
    public static function facilityName(string $sample = 'vl', string $facility = 'f', string $testType = 'generic-tests'): string
    {
        $column = "$facility.facility_name";
        return self::supports($testType)
            ? "IF($facility.facility_district_id IS NULL AND $sample.collection_district_id IS NOT NULL"
                . " AND IFNULL($sample.collection_place, '') <> '',"
                . " CONCAT($column, ' - ', $sample.collection_place), $column)"
            : $column;
    }
}
