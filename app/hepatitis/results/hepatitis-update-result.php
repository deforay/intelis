<?php

use App\Services\UsersService;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\HepatitisService;
use App\Services\FacilitiesService;
use App\Services\SampleAccessService;
use App\Registries\ContainerRegistry;
use App\Exceptions\SystemException;

$title = "Enter Hepatitis Result";

require_once APPLICATION_PATH . '/header.php';


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var HepatitisService $hepatitisService */
$hepatitisService = ContainerRegistry::get(HepatitisService::class);

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);


$hepatitisResults = $hepatitisService->getHepatitisResults();
$testReasonResults = $hepatitisService->getHepatitisReasonsForTesting();
$healthFacilities = $facilitiesService->getHealthFacilities('hepatitis');
$testingLabs = $facilitiesService->getTestingLabs('hepatitis');

$labTechniciansResults = $usersService->getActiveLabScopedUsers();

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());



// get instruments
$importQuery = "SELECT * FROM instruments WHERE `status` = 'active'";
$importResult = $db->query($importQuery);

// Comorbidity
$comorbidityData = $hepatitisService->getHepatitisComorbidities();
$comorbidityInfo = $hepatitisService->getComorbidityByHepatitisId($id);

// Risk Factors
$riskFactorsData = $hepatitisService->getHepatitisRiskFactors();
$riskFactorsInfo = $hepatitisService->getRiskFactorsByHepatitisId($id);

$hepatitisInfo = $sampleAccess->load('hepatitis', $_GET['id'] ?? null);
// The stored row, for the run history: the country forms rewrite some values for display.
$runHistorySample = $hepatitisInfo;
$id = (int) $hepatitisInfo['hepatitis_id'];

if (empty($id)) {
	header('Location: /hepatitis/results/hepatitis-manual-results.php');
	exit;
}

// A saved signer may now be outside the lab scope; keep them selectable so the
// dropdown does not render blank and a re-save does not clear the value.
foreach (['lab_technician', 'authorized_by'] as $field) {
	$savedUserId = (string) ($hepatitisInfo[$field] ?? '');
	if ($savedUserId !== '' && !isset($labTechniciansResults[$savedUserId])) {
		$labTechniciansResults[$savedUserId] = $usersService->getUserName($savedUserId) ?? $savedUserId;
	}
}

// Keep the sample's own stored lab selectable even if that lab has since been
// deactivated. Without it the required Testing Lab select renders empty and the
// user must pick some OTHER lab just to save, silently reassigning the sample.
$testingLabs = $facilitiesService->getTestingLabs('hepatitis', alwaysIncludeLabId: $hepatitisInfo['lab_id'] ?? null);

// Facility isolation: a mapped STS user may only open samples for facilities in
// their facilityMap. No-op on LIS and for unmapped (all-access) users.
if (!empty($hepatitisInfo['facility_id'])) {
	$general->assertFacilityAllowed((int) $hepatitisInfo['facility_id']);
}

//sample rejection reason
$rejectionTypeQuery = "SELECT DISTINCT rejection_type FROM r_hepatitis_sample_rejection_reasons WHERE rejection_reason_status ='active'";
$rejectionTypeResult = $db->rawQuery($rejectionTypeQuery);

$rejectionQuery = "SELECT * FROM r_hepatitis_sample_rejection_reasons where rejection_reason_status = 'active'";
$rejectionResult = $db->rawQuery($rejectionQuery);

$rejectionReason = "";
foreach ($rejectionTypeResult as $type) {
	$rejectionReason .= '<optgroup label="' . ($type['rejection_type']) . '">';
	foreach ($rejectionResult as $reject) {
		if ($type['rejection_type'] == $reject['rejection_type']) {
			$selected = (isset($hepatitisInfo['reason_for_sample_rejection']) && $hepatitisInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? "selected='selected'" : "";
			$rejectionReason .= '<option value="' . $reject['rejection_reason_id'] . '" ' . $selected . '>' . ($reject['rejection_reason_name']) . '</option>';
		}
	}
	$rejectionReason .= '</optgroup>';
}

// Specimen Type
$specimenResult = $hepatitisService->getHepatitisSampleTypes();

$disable = "disabled = 'disabled'";


// Import machine config
$testPlatformResult = $general->getTestingPlatforms('hepatitis');
foreach ($testPlatformResult as $row) {
	$testPlatformList[$row['machine_name'] . '##' . $row['instrument_id']] = $row['machine_name'];
}
// Keep the platform this sample used, even if now inactive.
$testPlatformList = $general->withSavedPlatforms(
    $testPlatformList ?? [],
    [($hepatitisInfo['hepatitis_test_platform'] ?? '') . '##' . ($hepatitisInfo['instrument_id'] ?? '')]
);
if (!empty($hepatitisInfo['is_encrypted']) && $hepatitisInfo['is_encrypted'] == 'yes') {
	$key = (string) $general->getGlobalConfig('key');
	$hepatitisInfo['patient_id'] = $general->crypto('decrypt', $hepatitisInfo['patient_id'], $key);
	if ($hepatitisInfo['patient_name'] != '') {
		$hepatitisInfo['patient_name'] = $general->crypto('decrypt', $hepatitisInfo['patient_name'], $key);
	}
	if ($hepatitisInfo['patient_surname'] != '') {
		$hepatitisInfo['patient_surname'] = $general->crypto('decrypt', $hepatitisInfo['patient_surname'], $key);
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
	7 => 'forms/update-rwanda-result.php'
];

$fileArray = [
	COUNTRY\SOUTH_SUDAN => 'forms/update-southsudan-result.php',
	COUNTRY\SIERRA_LEONE => 'forms/update-sierraleone-result.php',
	COUNTRY\DRC => 'forms/update-drc-result.php',
	COUNTRY\CAMEROON => 'forms/update-cameroon-result.php',
	COUNTRY\PNG => 'forms/update-png-result.php',
	COUNTRY\RWANDA => 'forms/update-rwanda-result.php',
	COUNTRY\BURKINA_FASO => 'forms/update-burkina-faso-result.php'
];

$canEdit = ($hepatitisInfo['locked'] == 'yes' && $_SESSION['roleId'] == 1)
	|| ($hepatitisInfo['locked'] != 'yes' && _isAllowed("/hepatitis/results/hepatitis-update-result.php"));

if (!$canEdit) {
	http_response_code(403);
	throw new SystemException(_translate('Cannot Edit Locked Samples'), 403);
}
require_once($fileArray[$arr['vl_form']]);

// Every run of the sample, when it was run more than once.
$runHistoryTestType = 'hepatitis';
require APPLICATION_PATH . '/includes/_run-history.php';
?>



<?php
// Common JS functions in a PHP file
// Why PHP? Because we can use PHP variables in the JS code
require_once WEB_ROOT . "/assets/js/test-specific/hepatitis.js.php";

?>

<script>
	changeReject($('#isSampleRejected').val());

	$(document).ready(function () {




		$('#isSampleRejected').change(function (e) {
			changeReject(this.value);
		});

		$("#hepatitisPlatform").on("change", function () {
			if (this.value != "") {
				getMachine(this.value);
			}
		});
		getMachine($("#hepatitisPlatform").val());
		$('.result-focus').change(function (e) {
			var status = false;
			$(".result-focus").each(function (index) {
				if ($(this).val() != "") {
					status = true;
				}
			});
			if (status) {
				$('.change-reason').show();
				$('#reasonForResultChanges').addClass('isRequired');
			} else {
				$('.change-reason').hide();
				$('#reasonForResultChanges').removeClass('isRequired');
			}
		});
	});

	function changeReject(val) {
		if (val == 'yes') {
			$('.show-rejection').show();
			$('.rejected-input').prop('disabled', true);
			$('.rejected').addClass('disabled');
			$('#sampleRejectionReason,#rejectionDate').addClass('isRequired');
			$('#sampleTestedDateTime').removeClass('isRequired');
			$('#result').prop('disabled', true);
			$('#sampleRejectionReason').prop('disabled', false);
		} else {
			$('#rejectionDate').val('');
			$('.show-rejection').hide();
			$('.rejected-input').prop('disabled', false);
			$('.rejected').removeClass('disabled');
			$('#sampleRejectionReason,#rejectionDate,.rejected-input').removeClass('isRequired');
			$('#sampleTestedDateTime').addClass('isRequired');
			$('#result').prop('disabled', false);
			$('#sampleRejectionReason').prop('disabled', true);
		}
	}

	function getMachine(value) {
		$.post("/instruments/get-machine-names-by-instrument.php", {
			instrumentId: value,
			machine: <?php echo empty($hepatitisInfo['import_machine_name']) ? '""' : $hepatitisInfo['import_machine_name']; ?>,
			testType: 'hepatitis'
		},
			function (data) {
				$('#machineName').html('');
				if (data != "") {
					$('#machineName').append(data);
				}
			});
	}
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
