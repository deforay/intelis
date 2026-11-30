<?php

use App\Services\EidService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\FacilitiesService;
use App\Services\SampleAccessService;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;

$title = "Enter EID Result";

require_once APPLICATION_PATH . '/header.php';

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());


/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

$healthFacilities = $facilitiesService->getHealthFacilities('eid');
$testingLabs = $facilitiesService->getTestingLabs('eid');

$userInfo = $usersService->getActiveLabScopedUsers();
// get instruments
$importQuery = "SELECT * FROM instruments WHERE status = 'active'";
$importResult = $db->query($importQuery);

//sample rejection reason
$rejectionQuery = "SELECT * FROM r_eid_sample_rejection_reasons where rejection_reason_status = 'active'";
$rejectionResult = $db->rawQuery($rejectionQuery);
//rejection type
$rejectionTypeQuery = "SELECT DISTINCT rejection_type FROM r_eid_sample_rejection_reasons WHERE rejection_reason_status ='active'";
$rejectionTypeResult = $db->rawQuery($rejectionTypeQuery);
//sample status
$statusQuery = "SELECT * FROM r_sample_status where status = 'active' AND status_id NOT IN(9,8,6)";
$statusResult = $db->rawQuery($statusQuery);

$sQuery = "SELECT * from r_eid_sample_type where status='active'";
$sResult = $db->query($sQuery);

//get vl test reason list
$vlTestReasonQuery = "SELECT * from r_eid_test_reasons where test_reason_status = 'active'";
$vlTestReasonResult = $db->query($vlTestReasonQuery);


/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);
// Stops with 404 for a bad link and 403 for a sample outside the user's facilities.
$eidInfo = $sampleAccess->load('eid', $_GET['id'] ?? null);
// The stored row, for the run history: the country forms rewrite some values for display.
$runHistorySample = $eidInfo;
$id = (int) $eidInfo['eid_id'];

// A saved signer may now be outside the lab scope; keep them selectable so the
// dropdown does not render blank and a re-save does not clear the value.
foreach (['tested_by', 'result_reviewed_by', 'result_approved_by'] as $field) {
	$savedUserId = (string) ($eidInfo[$field] ?? '');
	if ($savedUserId !== '' && !isset($userInfo[$savedUserId])) {
		$userInfo[$savedUserId] = $usersService->getUserName($savedUserId) ?? $savedUserId;
	}
}

// Keep the sample's own stored lab selectable even if that lab has since been
// deactivated. Without it the required Testing Lab select renders empty and the
// user must pick some OTHER lab just to save, silently reassigning the sample.
$testingLabs = $facilitiesService->getTestingLabs('eid', alwaysIncludeLabId: $eidInfo['lab_id'] ?? null);


/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);
$eidResults = $eidService->getEidResults();

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


//Funding source list
$fundingSourceList = $general->getFundingSources();

//Implementing partner list
$implementingPartnerList = $general->getImplementationPartners();

$disable = "disabled = 'disabled'";

$testPlatformResult = $general->getTestingPlatforms('eid');
foreach ($testPlatformResult as $row) {
	$testPlatformList[$row['machine_name'] . '##' . $row['instrument_id']] = $row['machine_name'];
}
// Keep the platform this sample used, even if now inactive.
$testPlatformList = $general->withSavedPlatforms(
    $testPlatformList ?? [],
    [($eidInfo['eid_test_platform'] ?? '') . '##' . ($eidInfo['instrument_id'] ?? '')]
);

$iResultQuery = "SELECT * FROM instrument_machines";
$iResult = $db->rawQuery($iResultQuery);
$machine = [];
foreach ($iResult as $val) {
	$machine[$val['config_machine_id']] = $val['config_machine_name'];
}
if (isset($eidInfo['result_dispatched_datetime']) && trim((string) $eidInfo['result_dispatched_datetime']) !== '' && $eidInfo['result_dispatched_datetime'] != '0000-00-00 00:00:00') {
	$expStr = explode(" ", (string) $eidInfo['result_dispatched_datetime']);
	$eidInfo['result_dispatched_datetime'] = DateUtility::humanReadableDateFormat($expStr[0]) . " " . $expStr[1];
} else {
	$eidInfo['result_dispatched_datetime'] = '';
}

//Recommended corrective actions
$condition = "status ='active' AND test_type='eid'";
$correctiveActions = $general->fetchDataFromTable('r_recommended_corrective_actions', $condition);

if (!empty($eidInfo['is_encrypted']) && $eidInfo['is_encrypted'] == 'yes') {
	$key = (string) $general->getGlobalConfig('key');
	$eidInfo['child_id'] = $general->crypto('decrypt', $eidInfo['child_id'], $key);
	$eidInfo['mother_id'] = $general->crypto('decrypt', $eidInfo['mother_id'], $key);

	if ($eidInfo['child_name'] != '') {
		$eidInfo['child_name'] = $general->crypto('decrypt', $eidInfo['child_name'], $key);
	}
	if ($eidInfo['mother_name'] != '') {
		$eidInfo['mother_name'] = $general->crypto('decrypt', $eidInfo['mother_name'], $key);
	}

	if ($eidInfo['child_surname'] != '') {
		$eidInfo['child_surname'] = $general->crypto('decrypt', $eidInfo['child_surname'], $key);
	}

	if ($eidInfo['mother_surname'] != '') {
		$eidInfo['mother_surname'] = $general->crypto('decrypt', $eidInfo['mother_surname'], $key);
	}
}

?>

<style>
	.disabledForm {
		background: #efefef;
	}

	:disabled,
	.disabledForm .input-group-addon {
		background: none !important;
		border: none !important;
	}

	.ui_tpicker_second_label {
		display: none !important;
	}

	.ui_tpicker_second_slider {
		display: none !important;
	}

	.ui_tpicker_millisec_label {
		display: none !important;
	}

	.ui_tpicker_millisec_slider {
		display: none !important;
	}

	.ui_tpicker_microsec_label {
		display: none !important;
	}

	.ui_tpicker_microsec_slider {
		display: none !important;
	}

	.ui_tpicker_timezone_label {
		display: none !important;
	}

	.ui_tpicker_timezone {
		display: none !important;
	}

	.ui_tpicker_time_input {
		width: 100%;
	}
</style>
<?php
$fileArray = [
	COUNTRY\SOUTH_SUDAN => 'forms/update-southsudan-result.php',
	COUNTRY\SIERRA_LEONE => 'forms/update-sierraleone-result.php',
	COUNTRY\DRC => 'forms/update-drc-result.php',
	COUNTRY\CAMEROON => 'forms/update-cameroon-result.php',
	COUNTRY\PNG => 'forms/update-png-result.php',
	COUNTRY\RWANDA => 'forms/update-rwanda-result.php',
	COUNTRY\BURKINA_FASO => 'forms/update-burkina-faso-result.php'
];

$canEdit = ($eidInfo['locked'] == 'yes' && $_SESSION['roleId'] == 1)
	|| ($eidInfo['locked'] != 'yes' && _isAllowed("/eid/results/eid-update-result.php"));

if (!$canEdit) {
	http_response_code(403);
	throw new SystemException(_translate('Cannot Edit Locked Samples'), 403);
}
require_once($fileArray[$arr['vl_form']]);

// Every run of the sample, when it was run more than once.
$runHistoryTestType = 'eid';
require APPLICATION_PATH . '/includes/_run-history.php';
?>
<?php
// Common JS functions in a PHP file
// Why PHP? Because we can use PHP variables in the JS code
require_once WEB_ROOT . "/assets/js/test-specific/eid.js.php";
?>
<script>
	function updateSampleResult() {
		if ($('#isSampleRejected').val() == "yes") {
			$('.rejected').show();
			$('.testing-mandatory').hide();
			$('#sampleRejectionReason').addClass('isRequired');
			$('#rejectionDate').addClass('isRequired');
			$('#sampleTestedDateTime,#result').val('');
			$('#sampleTestedDateTime,#result').removeClass('isRequired');
			$(".result-optional,#eidPlatform").removeClass("isRequired");
			$('#reviewedBy').addClass('isRequired');
			$('#reviewedOn').addClass('isRequired');
			$('#approvedBy').addClass('isRequired');
			$('#approvedOnDateTime').addClass('isRequired');
		} else if ($('#isSampleRejected').val() == "no") {
			$('.rejected').hide();
			$('.testing-mandatory').show();
			$('#sampleRejectionReason').removeClass('isRequired');
			$('#rejectionDate').removeClass('isRequired');
			$('#sampleTestedDateTime,#eidPlatform').addClass('isRequired');
			$('#result').addClass('isRequired');
			$('#testedBy').addClass('isRequired');
			$('#reviewedBy').addClass('isRequired');
			$('#reviewedOn').addClass('isRequired');
			$('#approvedBy').addClass('isRequired');
			$('#approvedOnDateTime').addClass('isRequired');
		} else {
			$('.rejected').hide();
			$('.testing-mandatory').show();
			$('#sampleRejectionReason').removeClass('isRequired');
			$('#sampleTestedDateTime').removeClass('isRequired');
			$('#result,#eidPlatform').removeClass('isRequired');
			$('#testedBy').removeClass('isRequired');
			$(".result-optional").removeClass("isRequired");

			$('#reviewedBy').removeClass('isRequired');
			$('#reviewedOn').removeClass('isRequired');
			$('#approvedBy').removeClass('isRequired');
			$('#approvedOnDateTime').removeClass('isRequired');
		}

		if ($('#result').val() == "") {
			$('#sampleTestedDateTime').removeClass('isRequired');
			//$('#result').removeClass('isRequired');
		} else {
			$('#sampleTestedDateTime').addClass('isRequired');
			//$('#result').addClass('isRequired');
		}

	}

	$(document).ready(function() {
		$('#testedBy').select2({
			width: '100%',
			placeholder: "Select Tested By"
		});

		$('#approvedBy').select2({
			width: '100%',
			placeholder: "Select Approved By"
		});
		updateSampleResult();
		$("#isSampleRejected,#result").on("change", function() {
			updateSampleResult();
		});



		//$('.date').mask('<?= $_SESSION['jsDateFormatMask'] ?? '99-aaa-9999' ?>');
		//$('.dateTime').mask('<?= $_SESSION['jsDateFormatMask'] ?? '99-aaa-9999' ?> 99:99');

		$('.result-focus').change(function(e) {
			<?php if (isset($eidInfo['result']) && $eidInfo['result'] != "") { ?>
				var status = false;
				$(".result-focus").each(function(index) {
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
			<?php } ?>
		});
	});
</script>


<?php
require_once APPLICATION_PATH . '/footer.php';
