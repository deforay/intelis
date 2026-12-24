<?php


use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestRequestsService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$start_date = '';
$end_date = '';


$query = "SELECT vl.sample_code,vl.covid19_id,vl.facility_id,vl.result_status,f.facility_name,f.facility_code FROM form_covid19 as vl INNER JOIN facility_details as f ON vl.facility_id=f.facility_id WHERE (vl.is_sample_rejected IS NULL OR vl.is_sample_rejected = '' OR vl.is_sample_rejected = 'no') AND (vl.reason_for_sample_rejection IS NULL OR vl.reason_for_sample_rejection ='' OR vl.reason_for_sample_rejection = 0) AND vl.result = 'positive' AND (vl.positive_test_manifest_id IS NULL OR vl.positive_test_manifest_id = '') AND (vl.positive_test_manifest_code IS NULL OR vl.positive_test_manifest_code = '')";

$query .= ContainerRegistry::get(TestRequestsService::class)->confirmationManifestScope();
$query .= " ORDER BY vl.last_modified_datetime ASC";
// echo $query;die;
$result = $db->rawQuery($query);
foreach ($result as $sample) {
    echo '<option value="' . _escapeRequestValue($sample['covid19_id']) . '">'
        . _escapeRequestValue($sample['sample_code'] . ' - ' . $sample['facility_name']) . '</option>';
}
