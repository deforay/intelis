<?php

namespace App\Services;

use App\Utilities\CollectionArea;
use App\Services\TestsService;
use App\Services\DatabaseService;
use App\Utilities\FileCacheUtility;
use App\Utilities\SampleCountUtility;

/**
 * Aggregates the "which facility sends samples to which testing lab" referral
 * network across every active test type, for the Sample Referral Network map
 * and tables (Admin -> Monitoring).
 *
 * A "flow" is a directed edge: referring facility (facility_id) -> testing lab
 * (lab_id), with the sample count and the most recent request date.
 */
final class ReferralNetworkService
{
    /**
     * How long an aggregated referral network stays cached. The referral data is
     * a slow, full-history roll-up that does not change minute to minute, so it is
     * served from cache and only recomputed on expiry or an explicit refresh.
     */
    public const CACHE_TTL = 1800; // 30 minutes
    private const CACHE_TAG = 'referral_network';

    /**
     * Which date a date-range filter is measured against.
     *
     * A referral network can be counted on three different days and each one
     * answers a different question, so the caller picks rather than the report
     * assuming. They are not interchangeable: a lab reading "34 tested in June"
     * off its own pivot will never see that number on a map counting the day the
     * request was registered.
     *
     * 'collection' is the default because it is the day the referral actually
     * happened and it is the only one of the three that is populated on
     * essentially every row -- request_created_datetime is null on samples that
     * arrived before it was recorded, and sample_tested_datetime is null on
     * everything still in the pipeline. A basis with holes in it does not report
     * a smaller number, it silently drops those samples off the map entirely.
     */
    public const DATE_FIELDS = [
        'collection' => 'sample_collection_date',
        'registration' => 'request_created_datetime',
        'tested' => 'sample_tested_datetime',
    ];

    public const DEFAULT_DATE_FIELD = 'collection';

    /** Resolve a caller-supplied date basis to a real column, falling back to the default. */
    public static function dateColumn(?string $basis): string
    {
        return self::DATE_FIELDS[$basis ?? self::DEFAULT_DATE_FIELD] ?? self::DATE_FIELDS[self::DEFAULT_DATE_FIELD];
    }

    public function __construct(private DatabaseService $db, private FileCacheUtility $fileCache) {}

    /**
     * Per-(facility, lab, test type) referral rows matching the given filters.
     *
     * The result is cached (see self::CACHE_TTL) keyed by the filter set, so a
     * page refresh or re-running the same filters is served from cache instead of
     * re-scanning every active test table. Pass $forceRefresh = true to bypass and
     * recompute (the "Refresh" action on the map page).
     *
     * @param array{
     *   testTypes?: string[], dateRange?: string, dateField?: string,
     *   sampleCode?: string, provinceIds?: int[], districtIds?: int[],
     *   labIds?: int[], facilityIds?: int[]
     * } $filters  dateField is a key of self::DATE_FIELDS; anything else falls
     *             back to self::DEFAULT_DATE_FIELD.
     *
     * @return list<array{facility_id:int, lab_id:int, test_type:string, test_name:string, samples:int, latest:?string}>
     */
    public function aggregate(array $filters, bool $forceRefresh = false): array
    {
        $cacheKey = $this->cacheKey($filters);
        if ($forceRefresh) {
            $this->fileCache->delete($cacheKey);
        }
        return $this->fileCache->get(
            $cacheKey,
            fn() => $this->computeAggregate($filters),
            [self::CACHE_TAG],
            self::CACHE_TTL
        );
    }

    /**
     * Build a stable cache key from the (normalised) filter set, so equivalent
     * filters share one cache entry regardless of incoming order or formatting.
     *
     * @param array<string, mixed> $filters
     */
    private function cacheKey(array $filters): string
    {
        $normalised = [
            'testTypes' => $this->sortedStrings((array) ($filters['testTypes'] ?? [])),
            'dateRange' => trim((string) ($filters['dateRange'] ?? '')),
            'dateField' => self::dateColumn($filters['dateField'] ?? null),
            'sampleCode' => trim((string) ($filters['sampleCode'] ?? '')),
            'provinceIds' => $this->intList($filters['provinceIds'] ?? []),
            'districtIds' => $this->intList($filters['districtIds'] ?? []),
            'labIds' => $this->intList($filters['labIds'] ?? []),
            'facilityIds' => $this->intList($filters['facilityIds'] ?? []),
        ];
        sort($normalised['provinceIds']);
        sort($normalised['districtIds']);
        sort($normalised['labIds']);
        sort($normalised['facilityIds']);
        // xxh128, not md5: a non-cryptographic cache-key digest of the
        // normalised filters, never a security hash.
        return 'referral_network_' . hash('xxh128', (string) json_encode($normalised));
    }

    /**
     * @return list<array{facility_id:int, lab_id:int, test_type:string, test_name:string, samples:int, latest:?string}>
     */
    private function computeAggregate(array $filters): array
    {
        $testTypes = !empty($filters['testTypes'])
            ? array_values(array_intersect($filters['testTypes'], TestsService::getActiveTests()))
            : TestsService::getActiveTests();

        if ($testTypes === []) {
            return [];
        }

        $provinceIds = $this->intList($filters['provinceIds'] ?? []);
        $districtIds = $this->intList($filters['districtIds'] ?? []);
        $labIds = $this->intList($filters['labIds'] ?? []);
        $facilityIds = $this->intList($filters['facilityIds'] ?? []);
        $needsFacilityJoin = $provinceIds !== [] || $districtIds !== [];

        $dateClause = '';
        $params = [];
        // The column is resolved from a fixed allow-list, never from the raw input.
        $dateColumn = self::dateColumn($filters['dateField'] ?? null);

        if (!empty($filters['dateRange']) && trim((string) $filters['dateRange']) !== '') {
            // convertDateRange returns controlled 'Y-m-d H:i:s' strings, safe to interpolate.
            [$start, $end] = \App\Utilities\DateUtility::convertDateRange($filters['dateRange'], includeTime: true);
            $dateClause .= " AND t.$dateColumn BETWEEN '$start' AND '$end'";
        }

        if (!empty($filters['sampleCode']) && trim((string) $filters['sampleCode']) !== '') {
            // Bind the user value as a parameter; escape LIKE wildcards so it
            // matches the sample code literally (no injection, no accidental globbing).
            $sampleCode = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $filters['sampleCode']));
            $dateClause .= ' AND t.sample_code LIKE ?';
            $params[] = $sampleCode;
        }

        $join = $needsFacilityJoin
            ? 'JOIN facility_details f ON t.facility_id = f.facility_id'
            : '';

        $rows = [];
        foreach ($testTypes as $testType) {
            try {
                $table = TestsService::getTestTableName($testType);
                $testName = TestsService::getTestName($testType);
            } catch (\Throwable) {
                continue; // unknown / non-table test type
            }

            $where = $this->buildWhere($testType, $dateClause, $labIds, $facilityIds, $provinceIds, $districtIds);

            // "Latest" tracks whichever date the user is counting on, so the
            // column and the timestamp beside it always tell the same story.
            $sql = "SELECT t.facility_id, t.lab_id,
                           COUNT(*) AS samples,
                           MAX(t.$dateColumn) AS latest
                      FROM $table t
                      $join
                     WHERE $where
                  GROUP BY t.facility_id, t.lab_id";
            $result = $this->db->rawQuery($sql, $params ?: null) ?: [];
            foreach ($result as $r) {
                $rows[] = [
                    'facility_id' => (int) $r['facility_id'],
                    'lab_id' => (int) $r['lab_id'],
                    'test_type' => $testType,
                    'test_name' => $testName,
                    'samples' => (int) $r['samples'],
                    'latest' => $r['latest'] ?? null,
                ];
            }
        }

        return $rows;
    }

    /**
     * Build the shared WHERE clause for a per-test aggregation query.
     *
     * @param int[] $labIds
     * @param int[] $facilityIds
     * @param int[] $provinceIds
     * @param int[] $districtIds
     */
    private function buildWhere(string $testType, string $dateClause, array $labIds, array $facilityIds, array $provinceIds, array $districtIds): string
    {
        // A cancelled sample was called off before it was ever work, so it is not
        // a referral either. Shared predicate, not a hand-written one -- see
        // SampleCountUtility for why.
        $where = ['t.facility_id IS NOT NULL', 't.lab_id IS NOT NULL', SampleCountUtility::countableWhere('t')];
        if ($dateClause !== '') {
            // Strip the leading conjunction only. ltrim() with an ' AND' charlist
            // would eat any leading A, N or D of the column name that follows.
            $where[] = preg_replace('/^\s*AND\s+/', '', $dateClause);
        }
        if ($labIds !== []) {
            $where[] = 't.lab_id IN (' . implode(',', $labIds) . ')';
        }
        if ($facilityIds !== []) {
            $where[] = 't.facility_id IN (' . implode(',', $facilityIds) . ')';
        }
        if ($provinceIds !== []) {
            $where[] = CollectionArea::provinceId('t', 'f', $testType) . ' IN (' . implode(',', $provinceIds) . ')';
        }
        if ($districtIds !== []) {
            $where[] = CollectionArea::districtId('t', 'f', $testType) . ' IN (' . implode(',', $districtIds) . ')';
        }
        return implode(' AND ', $where);
    }

    /**
     * Metadata (name, geo, coordinates, type) for the given facility ids.
     *
     * @param int[] $ids
     * @return array<int, array{name:string, district:string, province:string, lat:?float, lng:?float, type:int}>
     */
    public function getFacilitiesMeta(array $ids): array
    {
        $ids = $this->intList($ids);
        if ($ids === []) {
            return [];
        }

        $sql = "SELECT facility_id, facility_name, facility_district, facility_state,
                       latitude, longitude, facility_type
                  FROM facility_details
                 WHERE facility_id IN (" . implode(',', $ids) . ")";

        $meta = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $r) {
            $lat = ($r['latitude'] !== null && $r['latitude'] !== '') ? (float) $r['latitude'] : null;
            $lng = ($r['longitude'] !== null && $r['longitude'] !== '') ? (float) $r['longitude'] : null;
            $meta[(int) $r['facility_id']] = [
                'name' => (string) $r['facility_name'],
                'district' => (string) $r['facility_district'],
                'province' => (string) $r['facility_state'],
                'lat' => $lat,
                'lng' => $lng,
                'type' => (int) $r['facility_type'],
            ];
        }
        return $meta;
    }

    /**
     * Configured instruments (analysers) per testing lab, keyed by lab facility id.
     *
     * The same analyser can be modelled two ways in the data: as several physical
     * machines under one instrument config (instrument_machines sub-table), or as
     * several separate instrument rows that happen to share a name. We collapse
     * both into one line per analyser name (case-insensitive) with a total machine
     * count, so e.g. three "GeneXpert"/"Genexpert" rows become "GeneXpert × 3".
     * A config with no sub-machine rows still counts as one machine.
     * Active analysers are listed first, then by name.
     *
     * @param int[] $labIds
     * @return array<int, list<array{name:string, status:string, machines:int}>>
     */
    public function getInstrumentsByLab(array $labIds): array
    {
        $labIds = $this->intList($labIds);
        if ($labIds === []) {
            return [];
        }

        // One row per instrument config, with its physical-machine count.
        $sql = "SELECT i.lab_id, i.machine_name, i.status,
                       COUNT(im.config_machine_id) AS machine_rows
                  FROM instruments i
                  LEFT JOIN instrument_machines im ON im.instrument_id = i.instrument_id
                 WHERE i.lab_id IN (" . implode(',', $labIds) . ")
                   AND i.machine_name IS NOT NULL AND i.machine_name != ''
                 GROUP BY i.instrument_id, i.lab_id, i.machine_name, i.status";

        // Collapse same-named analysers per lab, summing machine counts.
        $grouped = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $r) {
            $labId = (int) $r['lab_id'];
            $name = trim((string) $r['machine_name']);
            $key = mb_strtolower($name);
            // A config with sub-machines counts each one; otherwise it is one machine.
            $machines = max(1, (int) $r['machine_rows']);
            $isActive = ((string) ($r['status'] ?? '')) === 'active';

            if (!isset($grouped[$labId][$key])) {
                $grouped[$labId][$key] = ['name' => $name, 'machines' => 0, 'active' => false];
            }
            $grouped[$labId][$key]['machines'] += $machines;
            $grouped[$labId][$key]['active'] = $grouped[$labId][$key]['active'] || $isActive;
        }

        $out = [];
        foreach ($grouped as $labId => $byName) {
            $list = [];
            foreach ($byName as $g) {
                $list[] = [
                    'name' => $g['name'],
                    'status' => $g['active'] ? 'active' : 'inactive',
                    'machines' => $g['machines'],
                ];
            }
            // Active first, then by name.
            usort($list, static function ($a, $b) {
                $byStatus = ($b['status'] === 'active' ? 1 : 0) <=> ($a['status'] === 'active' ? 1 : 0);
                return $byStatus !== 0 ? $byStatus : strcasecmp($a['name'], $b['name']);
            });
            $out[$labId] = $list;
        }
        return $out;
    }

    /** @param mixed[] $values @return string[] */
    private function sortedStrings(array $values): array
    {
        $out = array_values(array_unique(array_filter(array_map('strval', $values), static fn($s) => $s !== '')));
        sort($out);
        return $out;
    }

    /** @param mixed[] $values @return int[] */
    private function intList(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            $out[] = (int) $v;
        }
        return array_values(array_unique(array_filter($out, static fn($i) => $i > 0)));
    }
}
