<?php

// The query of the Missing Sample Receipts list, its totals and its Excel export.

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestsService;
use App\Utilities\AdminFilterClauseBuilder;
use App\Utilities\CollectionArea;

/**
 * @param array<string, mixed> $post the filters, search text and order that the page sends
 * @return array{query: string, countQuery: string, from: string, params: list<string>|null}
 */
function _missingSamplesQuery(array $post): array
{
    $testType = $post['testType'] ?? 'vl';
    $table = TestsService::getTestTableName($testType);
    $primaryColumn = TestsService::getPrimaryColumn($testType);
    $patientIdColumn = TestsService::getPatientIdColumn($testType);
    $patientFirstNameColumn = TestsService::getPatientFirstNameColumn($testType);
    $patientLastNameColumn = TestsService::getPatientLastNameColumn($testType);

    // API/EMR requests that no lab has received.
    $where = [
        "t.source_of_request = 'api'",
        't.request_created_datetime IS NOT NULL',
        't.sample_received_at_lab_datetime IS NULL',
        "(t.is_sample_rejected IS NULL OR t.is_sample_rejected != 'yes')",
    ];
    $params = [];

    /** @var CommonService $general */
    $general = ContainerRegistry::get(CommonService::class);
    // A lab sees its own samples, and those that no lab has yet.
    if ($labScope = $general->labScopeWhere('t')) {
        $where[] = $labScope;
    }
    $search = trim((string) ($post['search']['value'] ?? ''));
    if ($search !== '') {
        $searched = [
            't.sample_code',
            't.remote_sample_code',
            "t.$patientFirstNameColumn",
            "t.$patientLastNameColumn",
            "t.$patientIdColumn",
            'f.facility_name',
        ];
        $where[] = '(' . implode(' LIKE ? OR ', $searched) . ' LIKE ?)';
        $params = array_fill(0, count($searched), '%' . DatabaseService::likeLiteral($search) . '%');
    }

    array_push($where, ...AdminFilterClauseBuilder::buildStandardFilters($post, [
        'dateColumn' => 't.request_created_datetime',
        'labColumn' => 't.lab_id',
        'stateColumn' => CollectionArea::provinceId('t', 'f', $testType),
        'districtColumn' => CollectionArea::districtId('t', 'f', $testType),
        'facilityColumn' => 't.facility_id',
    ]));

    $from = "FROM $table as t
        LEFT JOIN facility_details as f ON t.facility_id = f.facility_id
        WHERE " . implode(' AND ', $where);

    $query = "SELECT
                t.$primaryColumn,
                t.sample_code,
                t.remote_sample_code,
                t.external_sample_code,
                t.$patientIdColumn as patient_id,
                TRIM(CONCAT(
                    COALESCE(t.$patientFirstNameColumn, ''), ' ',
                    COALESCE(t.$patientLastNameColumn, '')
                )) as patient_name,
                CONCAT(
                    COALESCE(t.$patientFirstNameColumn, ''), ' ',
                    COALESCE(t.$patientLastNameColumn, ''),
                    CASE
                        WHEN t.$patientIdColumn IS NOT NULL
                        THEN CONCAT(' (', t.$patientIdColumn, ')')
                        ELSE ''
                    END
                ) as patient_info,
                f.facility_name,
                t.request_created_datetime,
                DATEDIFF(NOW(), t.request_created_datetime) as days_pending,
                t.source_of_request,
                CASE
                    WHEN DATEDIFF(NOW(), t.request_created_datetime) > 7 THEN 'High'
                    WHEN DATEDIFF(NOW(), t.request_created_datetime) > 3 THEN 'Medium'
                    ELSE 'Low'
                END as priority
            $from";

    // The columns of the list, by position. High priority means many days pending.
    $columns = [
        'days_pending',
        // The list shows the remote ID where there is no sample ID.
        "COALESCE(NULLIF(t.sample_code, ''), t.remote_sample_code)",
        't.remote_sample_code',
        'patient_info',
        'f.facility_name',
        't.request_created_datetime',
        'days_pending',
        't.source_of_request',
    ];
    $order = [];
    foreach ((array) ($post['order'] ?? []) as $sort) {
        $column = $columns[(int) ($sort['column'] ?? -1)] ?? null;
        if ($column !== null) {
            $order[] = $column . (strtoupper((string) ($sort['dir'] ?? '')) === 'ASC' ? ' ASC' : ' DESC');
        }
    }
    // The key keeps the pages of the list apart when values are equal.
    $order[] = "t.$primaryColumn DESC";
    $query .= ' ORDER BY ' . implode(', ', $order);

    return [
        'query' => $query,
        'countQuery' => "SELECT COUNT(*) as total $from",
        'from' => $from,
        'params' => $params === [] ? null : $params,
    ];
}
