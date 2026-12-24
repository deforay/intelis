<?php

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\FacilitiesService;
use App\Services\UsersService;
use App\Services\CommonService;
use App\Services\SampleAccessService;
use App\Services\TbTestsService;
use App\Utilities\DateUtility;
use App\Exceptions\SystemException;


$title = "TB | Edit Request";

require_once APPLICATION_PATH . '/header.php';
?>
<style>
    .ui_tpicker_second_label,
    .ui_tpicker_second_slider,
    .ui_tpicker_millisec_label,
    .ui_tpicker_millisec_slider,
    .ui_tpicker_microsec_label,
    .ui_tpicker_microsec_slider,
    .ui_tpicker_timezone_label,
    .ui_tpicker_timezone {
        display: none !important;
    }

    .ui_tpicker_time_input {
        width: 100%;
    }
</style>



<?php


$labFieldDisabled = '';



/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);
$healthFacilities = $facilitiesService->getHealthFacilities('tb');
$testingLabs = $facilitiesService->getTestingLabs('tb');

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

/* Get Active users for approved / reviewed / examined by */
$userInfo = $usersService->getActiveLabScopedUsers();

$rejectionTypeQuery = "SELECT DISTINCT rejection_type FROM r_tb_sample_rejection_reasons WHERE rejection_reason_status ='active'";
$rejectionTypeResult = $db->rawQuery($rejectionTypeQuery);

//sample rejection reason
$rejectionQuery = "SELECT * FROM r_tb_sample_rejection_reasons where rejection_reason_status = 'active'";
$rejectionResult = $db->rawQuery($rejectionQuery);


// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

$tbInfo = $sampleAccess->load('tb', $_GET['id'] ?? null);
$id = (int) $tbInfo['tb_id'];


// Keep the sample's own stored lab selectable even if that lab has since been
// deactivated. Without it the required Testing Lab select renders empty and the
// user must pick some OTHER lab just to save, silently reassigning the sample.
$testingLabs = $facilitiesService->getTestingLabs('tb', alwaysIncludeLabId: $tbInfo['lab_id'] ?? null);

// Facility isolation: a mapped STS user may only open samples for facilities in
// their facilityMap. No-op on LIS and for unmapped (all-access) users.
if (!empty($tbInfo['facility_id'])) {
    $general->assertFacilityAllowed((int) $tbInfo['facility_id']);
}

if (!$tbInfo) {
    header("Location:/tb/requests/tb-requests.php");
}
$testRequsted = [];
if (isset($tbInfo['tests_requested']) && $tbInfo['tests_requested'] != "") {
    $testRequsted = json_decode((string) $tbInfo['tests_requested']);
}
// Posted back by a form that shows the results, so the save can tell when they changed
// while the page was open. Made here, before the dates below are reformatted.
$resultsToken = TbTestsService::resultsToken(
    $tbInfo,
    ContainerRegistry::get(TbTestsService::class)->savedTests($id)
);
$testQuery = "SELECT * from tb_tests where tb_id=? ORDER BY tb_test_id ASC";
$tbTestInfo = $db->rawQuery($testQuery, [$id]);
// The same for the form with one card per test.
$cardsToken = TbTestsService::cardsToken($tbInfo, $tbTestInfo);

// A saved signer may now be outside the lab scope; keep them selectable so the
// dropdown does not render blank and a re-save does not clear the value.
foreach (['tested_by', 'result_reviewed_by', 'result_approved_by'] as $field) {
    $savedUserId = (string) ($tbInfo[$field] ?? '');
    if ($savedUserId !== '' && !isset($userInfo[$savedUserId])) {
        $userInfo[$savedUserId] = $usersService->getUserName($savedUserId) ?? $savedUserId;
    }
}
// The Rwanda form keeps its signers on each tb_tests row.
foreach ($tbTestInfo as $testRow) {
    foreach (['tested_by', 'result_reviewed_by', 'result_approved_by', 'revised_by'] as $field) {
        $savedUserId = (string) ($testRow[$field] ?? '');
        if ($savedUserId !== '' && !isset($userInfo[$savedUserId])) {
            $userInfo[$savedUserId] = $usersService->getUserName($savedUserId) ?? $savedUserId;
        }
    }
}
$specimenTypeResult = $general->fetchDataFromTable('r_tb_sample_type', "status = 'active'");

$fundingSourceList = $general->getFundingSources();
// Keep the sample's saved funding source selectable when it is inactive, or when
// this instance does not have it: the API can save an id that is not in the list
$savedFunding = (int) ($tbInfo['funding_source'] ?? 0);
if ($savedFunding !== 0 && !in_array($savedFunding, array_map(intval(...), array_column($fundingSourceList, 'funding_source_id')), true)) {
    $savedSource = $general->fetchDataFromTable('r_funding_sources', "funding_source_id = $savedFunding");
    $fundingSourceList[] = $savedSource[0]
        ?? ['funding_source_id' => $savedFunding, 'funding_source_name' => (string) $savedFunding];
}

$userId = $_SESSION['userId'];
$checkNonAdminUser = $general->isNonAdmin($userId);

$tbInfo['request_created_datetime'] = DateUtility::humanReadableDateFormat($tbInfo['request_created_datetime'] ?? null, true);
$tbInfo['sample_collection_date'] = DateUtility::humanReadableDateFormat($tbInfo['sample_collection_date'] ?? null, true);
$tbInfo['sample_received_at_lab_datetime'] = DateUtility::humanReadableDateFormat($tbInfo['sample_received_at_lab_datetime'] ?? null, true);
$tbInfo['sample_tested_datetime'] = DateUtility::humanReadableDateFormat($tbInfo['sample_tested_datetime'] ?? null, true);
$tbInfo['sample_dispatched_datetime'] = DateUtility::humanReadableDateFormat($tbInfo['sample_dispatched_datetime'] ?? null, true);
$tbInfo['result_reviewed_datetime'] = DateUtility::humanReadableDateFormat($tbInfo['result_reviewed_datetime'] ?? null, true);
$tbInfo['result_date'] = DateUtility::humanReadableDateFormat($tbInfo['result_date'] ?? null, true);
$tbInfo['xpert_result_date'] = DateUtility::humanReadableDateFormat($tbInfo['xpert_result_date'] ?? null, true);
$tbInfo['tblam_result_date'] = DateUtility::humanReadableDateFormat($tbInfo['tblam_result_date'] ?? null, true);
$tbInfo['culture_result_date'] = DateUtility::humanReadableDateFormat($tbInfo['culture_result_date'] ?? null, true);
$tbInfo['identification_result_date'] = DateUtility::humanReadableDateFormat($tbInfo['identification_result_date'] ?? null, true);
$tbInfo['drug_mgit_result_date'] = DateUtility::humanReadableDateFormat($tbInfo['drug_mgit_result_date'] ?? null, true);
$tbInfo['drug_lpa_result_date'] = DateUtility::humanReadableDateFormat($tbInfo['drug_lpa_result_date'] ?? null, true);
$tbInfo['result_approved_datetime'] = DateUtility::humanReadableDateFormat($tbInfo['result_approved_datetime'] ?? null, true);
//Recommended corrective actions
$condition = "status ='active' AND test_type='tb'";
$correctiveActions = $general->fetchDataFromTable('r_recommended_corrective_actions', $condition);

if (!empty($arr['display_encrypt_pii_option']) && $arr['display_encrypt_pii_option'] == "yes" && !empty($tbInfo['is_encrypted']) && $tbInfo['is_encrypted'] == 'yes') {
    $hiddenPatientFields = $general->hiddenPatientFields($tbInfo);
    $key = (string) $general->getGlobalConfig('key');
    $tbInfo['patient_id'] = $general->crypto('decrypt', $tbInfo['patient_id'], $key);
    if ($tbInfo['patient_name'] != '') {
        $tbInfo['patient_name'] = $general->crypto('decrypt', $tbInfo['patient_name'], $key);
    }
    if ($tbInfo['patient_surname'] != '') {
        $tbInfo['patient_surname'] = $general->crypto('decrypt', $tbInfo['patient_surname'], $key);
    }
}

$minPatientIdLength = 0;
if (isset($arr['tb_min_patient_id_length']) && $arr['tb_min_patient_id_length'] != "") {
    $minPatientIdLength = $arr['tb_min_patient_id_length'];
}
// Import machine config
$testPlatformResult = $general->getTestingPlatforms('tb');
$testPlatformList = [];
foreach ($testPlatformResult as $row) {
    $testPlatformList[$row['machine_name'] . '##' . $row['instrument_id']] = $row['machine_name'];
}
$fileArray = [
    COUNTRY\SOUTH_SUDAN => 'forms/edit-southsudan.php',
    COUNTRY\SIERRA_LEONE => 'forms/edit-sierraleone.php',
    COUNTRY\DRC => 'forms/edit-drc.php',
    COUNTRY\CAMEROON => 'forms/edit-cameroon.php',
    COUNTRY\PNG => 'forms/edit-png.php',
    COUNTRY\RWANDA => 'forms/edit-rwanda.php',
    COUNTRY\BURKINA_FASO => 'forms/edit-burkina-faso.php'
];

$canEdit = SampleAccessService::canEdit('tb', $tbInfo, "/tb/requests/tb-edit-request.php");

if (!$canEdit) {
    http_response_code(403);
    throw new SystemException(_translate('Cannot Edit Locked Samples'), 403);
}
require_once($fileArray[$arr['vl_form']]);
?>
<script>
    $(document).ready(function () {


        $('#isSampleRejected').change(function (e) {
            changeReject(this.value);
        });
        $('#hasRecentTravelHistory').change(function (e) {
            changeHistory(this.value);
        });
        changeReject($('#isSampleRejected').val());
        changeHistory($('#hasRecentTravelHistory').val());

        $('.result-focus').change(function (e) {
            var status = false;
            $(".result-focus").each(function (index) {
                if ($(this).val() != "") {
                    status = true;
                }
            });
            if (status) {
                $('.change-reason').show();
                $('#reasonForChanging').addClass('isRequired');
            } else {
                $('.change-reason').hide();
                $('#reasonForChanging').removeClass('isRequired');
            }
        });
    });

    function changeHistory(val) {
        if (val == 'no' || val == 'unknown') {
            $('.historyfield').hide();
            $('#countryName,#returnDate').removeClass('isRequired');
        } else if (val == 'yes') {
            $('.historyfield').show();
            $('#countryName,#returnDate').addClass('isRequired');
        }
    }

    function showPatientList() {
        $("#showEmptyResult").hide();
        if (String($("#artPatientNo").val() ?? '').trim() != '') {
            $.post("/tb/requests/search-patients.php", {
                artPatientNo: $("#artPatientNo").val()
            },
                function (data) {
                    if (data >= '1') {
                        showModal('patient-modal.php?artNo=' + String($("#artPatientNo").val() ?? '').trim(), 900, 520);
                    } else {
                        $("#showEmptyResult").show();
                    }
                });
        }
    }

    function changeReject(val) {
        if (val == 'yes') {
            $('.show-rejection').show();
            $('.test-name-table-input').prop('disabled', true);
            $('.test-name-table').addClass('disabled');
            // $('#sampleRejectionReason,#rejectionDate').addClass('isRequired');
            $('#sampleTestedDateTime,#result,.test-name-table-input').removeClass('isRequired');
            $('#result').prop('disabled', true);
            $('#sampleRejectionReason').prop('disabled', false);
        } else if (val == 'no') {
            $('#rejectionDate').val('');
            $('.show-rejection').hide();
            $('.test-name-table-input').prop('disabled', false);
            $('.test-name-table').removeClass('disabled');
            $('#sampleRejectionReason,#rejectionDate').removeClass('isRequired');
            // $('#sampleTestedDateTime,#result,.test-name-table-input').addClass('isRequired');
            $('#result').prop('disabled', false);
            $('#sampleRejectionReason').prop('disabled', true);
        }
        <?php if (isset($arr['tb_positive_confirmatory_tests_required_by_central_lab']) && $arr['tb_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            checkPostive();
        <?php } ?>
    }
</script>
<?php require_once APPLICATION_PATH . '/footer.php';
