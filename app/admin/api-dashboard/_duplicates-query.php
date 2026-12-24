<?php

// The query of the Potential Duplicate Entries list and of its Excel export.

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestsService;
use App\Utilities\CollectionArea;
use App\Utilities\DateUtility;

/**
 * @param array<string, mixed> $post the filters, search text and order that the page sends
 * @return array{query: string, params: list<mixed>}
 */
function _duplicatesQuery(array $post): array
{
    $testType = $post['testType'] ?? 'vl';
    $table = TestsService::getTestTableName($testType);

    $sOrder = "";
    if (isset($post['order']) && count($post['order'])) {
        $orderParts = [];
        foreach ($post['order'] as $order) {
            $columnIndex = $order['column'];
            // Whitelisted, never interpolated raw: this lands in ORDER BY, which
            // cannot be parameterised.
            $direction = strtoupper((string) ($order['dir'] ?? '')) === 'ASC' ? 'ASC' : 'DESC';

            // Map column index to actual database column
            switch ($columnIndex) {
                case 0: // risk_sort_value
                    $orderParts[] = "risk_sort_value $direction";
                    break;
                case 1: // risk_level (sort by hidden column)
                    $orderParts[] = "risk_sort_value $direction";
                    break;
                case 6: // duplicate_count
                    $orderParts[] = "duplicate_count $direction";
                    break;
                case 7: // days_span
                    $orderParts[] = "days_span $direction";
                    break;
                default:
                    // For non-sortable columns, fallback to risk_sort_value
                    $orderParts[] = "risk_sort_value DESC";
            }
        }
        $sOrder = implode(', ', $orderParts);
    }

    // Get patient field names for this test type. Resolved before the filters
    // below because the search clause names these columns.
    $patientIdColumn = TestsService::getPatientIdColumn($testType);
    $patientFirstNameColumn = TestsService::getPatientFirstNameColumn($testType);
    $patientLastNameColumn = TestsService::getPatientLastNameColumn($testType);

    // Reduce an id list (array, or comma-separated string) to integers for an
    // IN() clause. Placeholders can't be used for a variable-length list here,
    // so anything non-numeric is dropped rather than reaching the query.
    $intIdList = static function ($value): string {
        $ids = is_array($value) ? $value : explode(',', (string) $value);
        $ids = array_filter($ids, static fn($id): bool => is_numeric($id));
        return implode(',', array_map('intval', $ids));
    };

    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    // A lab sees its own samples, and those that no lab has yet.
    $sWhere = array_filter([$general->labScopeWhere('t1')]);
    $bindParams = [];
    // Date range filter
    if (isset($post['dateRange']) && trim((string) $post['dateRange']) !== '') {
        [$start_date, $end_date] = DateUtility::convertDateRange($post['dateRange'] ?? '', includeTime: true);
        $sWhere[] = " t1.request_created_datetime BETWEEN ? AND ? ";
        $bindParams[] = $start_date;
        $bindParams[] = $end_date;
    }

    // Lab filter
    if (!empty($post['labName']) && ($labIds = $intIdList($post['labName'])) !== '') {
        $sWhere[] = " t1.lab_id IN ($labIds)";
    }

    // State filter
    if (!empty($post['state']) && ($provinceId = $intIdList($post['state'])) !== '') {
        $sWhere[] = ' ' . CollectionArea::provinceId('t1', 'f1', $testType) . " IN ($provinceId)";
    }

    // District filter
    if (!empty($post['district']) && ($districtId = $intIdList($post['district'])) !== '') {
        $sWhere[] = ' ' . CollectionArea::districtId('t1', 'f1', $testType) . " IN ($districtId)";
    }

    // Facility filter
    if (!empty($post['facilityId']) && ($facilityId = $intIdList($post['facilityId'])) !== '') {
        $sWhere[] = " t1.facility_id IN ($facilityId)";
    }

    // Base conditions for duplicates
    $sWhere[] = " (t1.$patientFirstNameColumn IS NOT NULL OR t1.$patientIdColumn IS NOT NULL) ";
    $sWhere[] = " t1.sample_collection_date IS NOT NULL ";

    $whereSql = $sWhere === [] ? ('') : ' WHERE ' . implode(' AND ', $sWhere);

    // Main query to find duplicates - ALIGNED WITH METRICS LOGIC
    // MySQL cuts a joined list at 1,024 bytes unless the statement asks for more.
    $duplicatesQuery = "SELECT /*+ SET_VAR(group_concat_max_len = 1000000) */
        COALESCE(t1.$patientIdColumn, CONCAT(COALESCE(t1.$patientFirstNameColumn, ''), '_', COALESCE(t1.$patientLastNameColumn, ''))) as patient_key,
        t1.$patientFirstNameColumn,
        t1.$patientLastNameColumn,
        t1.$patientIdColumn,
        t1.facility_id,
        t1.lab_id,
        GROUP_CONCAT(DISTINCT COALESCE(t1.sample_code, t1.remote_sample_code) ORDER BY t1.sample_collection_date SEPARATOR ', ') as sample_ids,
        GROUP_CONCAT(DISTINCT DATE(t1.sample_collection_date) ORDER BY t1.sample_collection_date SEPARATOR ', ') as collection_dates,
        GROUP_CONCAT(DISTINCT COALESCE(t1.source_of_request, '') ORDER BY t1.sample_collection_date SEPARATOR ', ') as sources,
        GROUP_CONCAT(DISTINCT f1.facility_name ORDER BY t1.sample_collection_date SEPARATOR ', ') as facility_names,
        COUNT(*) as duplicate_count,
        MIN(t1.sample_collection_date) as first_collection,
        MAX(t1.sample_collection_date) as last_collection,
        DATEDIFF(MAX(t1.sample_collection_date), MIN(t1.sample_collection_date)) as days_span,
        CASE
            WHEN DATEDIFF(MAX(t1.sample_collection_date), MIN(t1.sample_collection_date)) <= 1 THEN 'High'
            WHEN DATEDIFF(MAX(t1.sample_collection_date), MIN(t1.sample_collection_date)) <= 3 THEN 'Medium'
            ELSE 'Low'
        END as risk_level,
        CASE
            WHEN DATEDIFF(MAX(t1.sample_collection_date), MIN(t1.sample_collection_date)) <= 1 THEN 3
            WHEN DATEDIFF(MAX(t1.sample_collection_date), MIN(t1.sample_collection_date)) <= 3 THEN 2
            ELSE 1
        END as risk_sort_value
    FROM $table as t1
    LEFT JOIN facility_details as f1 ON t1.facility_id = f1.facility_id
    $whereSql
    GROUP BY
        COALESCE(t1.$patientIdColumn, CONCAT(COALESCE(t1.$patientFirstNameColumn, ''), '_', COALESCE(t1.$patientLastNameColumn, ''))),
        t1.facility_id,
        t1.lab_id
    HAVING
        duplicate_count > 1
        AND days_span <= 7
        AND (
            (t1.$patientIdColumn IS NOT NULL)
            OR
            (t1.$patientFirstNameColumn IS NOT NULL AND t1.$patientLastNameColumn IS NOT NULL)
        )
        AND (
            SUM(t1.source_of_request = 'api') > 0
        )";

    // Searched in the whole group: one sample that matches brings all its duplicates.
    $searched = trim((string) ($post['search']['value'] ?? ''));
    if ($searched !== '') {
        $columns = [
            "t1.$patientFirstNameColumn",
            "t1.$patientLastNameColumn",
            "t1.$patientIdColumn",
            't1.sample_code',
            't1.remote_sample_code',
            'f1.facility_name',
        ];
        $matches = array_map(static fn(string $column): string => "SUM($column LIKE ?) > 0", $columns);
        $duplicatesQuery .= ' AND (' . implode(' OR ', $matches) . ')';
        $pattern = '%' . DatabaseService::likeLiteral($searched) . '%';
        array_push($bindParams, ...array_fill(0, count($columns), $pattern));
    }

    // Add ordering
    if ($sOrder !== '' && $sOrder !== '0') {
        $duplicatesQuery .= " ORDER BY $sOrder";
    } else {
        $duplicatesQuery .= " ORDER BY last_collection DESC";
    }

    return ['query' => $duplicatesQuery, 'params' => $bindParams];
}
