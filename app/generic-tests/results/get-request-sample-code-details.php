<?php


use App\Utilities\CollectionArea;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$formId = (int) $general->getGlobalConfig('vl_form');

if (!is_array($_POST['batch'] ?? null)) {
  $_POST['batch'] = [];
}
if (!isset($_POST['urgent'])) {
  $_POST['urgent'] = '';
}
$facility = $_POST['facility'];
$sampleType = $_POST['sType'];
$gender = $_POST['gender'];
$pregnant = $_POST['pregnant'];
$urgent = $_POST['urgent'];
$state = $_POST['state'];
$district = $_POST['district'];
$batch = $_POST['batch'];
$mailSentStatus = $_POST['mailSentStatus'];
$type = $_POST['type'];
//print_r($_POST);die;
[$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');

$query = "SELECT vl.sample_code,vl.sample_id,vl.facility_id," . CollectionArea::facilityName() . " AS facility_name,f.facility_code
        FROM form_generic as vl LEFT JOIN facility_details as f ON vl.facility_id=f.facility_id
        WHERE sample_code is not null ";
// Facility isolation: a mapped STS user only sees their own facilities' samples.
// No-op on LIS and for unmapped (all-access) users.
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
  $query .= " AND vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
}

if ($labScope = $general->labScopeWhere('vl')) {
    $query .= " AND $labScope";
}
if (!empty($facility)) {
  $query .= " AND vl.facility_id IN (" . $db->inIntList($facility) . ")";
}
if (trim((string) $sampleType) !== '') {
  $query = $query . " AND vl.specimen_type='" . $db->escape((string) $sampleType) . "'";
}
if (trim((string) $gender) !== '') {
  $query = $query . " AND vl.patient_gender='" . $db->escape((string) $gender) . "'";
}
if (trim((string) $pregnant) !== '') {
  $query = $query . " AND vl.is_patient_pregnant='" . $db->escape((string) $pregnant) . "'";
}
if (trim((string) $urgent) !== '') {
  $query = $query . " AND vl.test_urgency='" . $db->escape((string) $urgent) . "'";
}
if (trim((string) $state) !== '') {
  $query = $query . " AND " . CollectionArea::province() . " LIKE '%" . $db->escapeLike((string) $state) . "%' ";
}
if (trim((string) $district) !== '') {
  $query = $query . " AND " . CollectionArea::district() . " LIKE '%" . $db->escapeLike((string) $district) . "%' ";
}
if (isset($batch) && array_filter($batch) !== []) {
  $query = $query . " AND vl.sample_batch_id IN (" . $db->inIntList($batch) . ")";
}
if (isset($_POST['status']) && trim((string) $_POST['status']) !== '') {
  $query = $query . " AND vl.result_status='" . $db->escape((string) $_POST['status']) . "'";
}
if (trim((string) $mailSentStatus) !== '') {
  if (trim((string) $type) === 'request') {
    $query = $query . " AND vl.is_request_mail_sent='" . $db->escape((string) $mailSentStatus) . "'";
  } elseif (trim((string) $type) === 'result') {
    $query = $query . " AND vl.is_result_mail_sent='" . $db->escape((string) $mailSentStatus) . "' AND ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = '')))";
  }
} elseif (trim((string) $type) === 'result') {
  // "All Samples" must still list only approved or rejected results.
  $query = $query . " AND ((vl.result_status = 7 AND vl.result is NOT NULL AND vl.result !='') OR (vl.result_status = 4 AND (vl.result is NULL OR vl.result = '')))";
}
if (!empty($_POST['sampleCollectionDate'])) {
  $query = $query . ' AND sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
$query .= " ORDER BY f.facility_name ASC LIMIT 2500 ";
//echo $query;die;
$result = $db->rawQuery($query);
foreach ($result as $sample) {
  if (trim((string) $sample['sample_code']) !== '') {
    echo '<option value="' . _escapeRequestValue($sample['sample_id']) . '">'
      . _escapeRequestValue($sample['sample_code'] . ' - ' . $sample['facility_name']) . '</option>';
  }
}
