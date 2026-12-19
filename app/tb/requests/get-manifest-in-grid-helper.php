<?php

// app/tb/requests/get-manifest-in-grid-helper.php

use App\Utilities\DateUtility;
use App\Services\DatabaseService;
use App\Utilities\DataTableUtility;
use App\Services\TbService;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use App\Utilities\ListingFilterClauseBuilder;

/** @var CommonService $general */
$general = $general ?? ContainerRegistry::get(CommonService::class);

/** @var DatabaseService $db */
$db = $db ?? ContainerRegistry::get(DatabaseService::class);

$tbResults = ContainerRegistry::get(TbService::class)->getResultLabels();

$manifestGrid = [
    'select' => "SELECT vl.sample_collection_date,
                    vl.tb_id,
                    vl.last_modified_datetime,
                    vl.sample_code,
                    vl.remote_sample_code,
                    vl.result,
                    b.batch_code,
                    vl.patient_name,
                    vl.patient_surname,
                    vl.patient_id,
                    vl.facility_id,
                    vl.specimen_type,
                    vl.result_status,
                    f.facility_name,
                    f.facility_state,
                    f.facility_district,
                    s.sample_name,
                    ts.status_name FROM form_tb as vl
                    LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
                    LEFT JOIN r_tb_sample_type as s ON s.sample_id=vl.specimen_type
                    INNER JOIN r_sample_status as ts ON ts.status_id = TRIM(vl.result_status) AND ts.status_id REGEXP '^[0-9]+$'
                    LEFT JOIN batch_details as b ON b.batch_id=vl.sample_batch_id",
    'aColumns' => ['vl.sample_code', 'vl.remote_sample_code', "DATE_FORMAT(vl.sample_collection_date,'%d-%b-%Y')", 'b.batch_code', 'f.facility_name', 'vl.patient_id', ListingFilterClauseBuilder::fullName('vl.patient_name', 'vl.patient_surname'), 'f.facility_state', 'f.facility_district', 'vl.result', "DATE_FORMAT(vl.last_modified_datetime,'%d-%b-%Y %H:%i:%s')", 'ts.status_name'],
    'primaryKey' => 'vl.tb_id',
    'orderColumns' => ['vl.sample_code', 'vl.remote_sample_code', 'vl.sample_collection_date', 'b.batch_code', 'f.facility_name', 'vl.patient_id', 'vl.patient_name', 'f.facility_state', 'f.facility_district', DataTableUtility::byLabel($db, 'vl.result', $tbResults), 'vl.last_modified_datetime', 'ts.status_name'],
    // TB referrals can arrive under either the package code or the referral code.
    'manifestWhere' => fn(string $code): string => " (vl.sample_package_code = '$code' OR vl.referral_manifest_code = '$code')",
    'referrable' => true,
    'rowMapper' => function (array $aRow) use ($general, $tbResults): array {
        $row = [];
        $row[] = $aRow['sample_code'];
        if (!$general->isStandaloneInstance()) {
            $row[] = $aRow['remote_sample_code'];
        }
        $row[] = DateUtility::humanReadableDateFormat($aRow['sample_collection_date'] ?? '', true);
        $row[] = $aRow['batch_code'];
        $row[] = $aRow['facility_name'];
        $row[] = $aRow['patient_id'];
        $row[] = $aRow['patient_name'];
        $row[] = $aRow['facility_state'];
        $row[] = $aRow['facility_district'];
        $row[] = _escapeRequestValue($tbResults[(string) $aRow['result']] ?? $aRow['result'] ?? '');
        $row[] = DateUtility::humanReadableDateFormat($aRow['last_modified_datetime'] ?? '', true);
        $row[] = $aRow['status_name'];
        return $row;
    },
];

require APPLICATION_PATH . '/manifests/_get-manifest-in-grid-helper.php';
