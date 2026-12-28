<?php

use App\Registries\AppRegistry;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Services\FacilitiesService;
use App\Services\GeoLocationsService;
use App\Services\SampleAccessService;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Exceptions\SystemException;

$title = _translate("Enter COVID-19 Result");

require_once APPLICATION_PATH . '/header.php';




/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var SampleAccessService $sampleAccess */
$sampleAccess = ContainerRegistry::get(SampleAccessService::class);

$formId = (int) $general->getGlobalConfig('vl_form');

//Funding source list
$fundingSourceList = $general->getFundingSources();

//Implementing partner list
$implementingPartnerList = $general->getImplementationPartners();

$healthFacilities = $facilitiesService->getHealthFacilities('covid19');
$testingLabs = $facilitiesService->getTestingLabs('covid19');

$labTechniciansResults = $usersService->getActiveLabScopedUsers();

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

$covid19Info = $sampleAccess->load('covid19', $_GET['id'] ?? null);
// The stored row, for the run history: the country forms rewrite some values for display.
$runHistorySample = $covid19Info;
$id = (int) $covid19Info['covid19_id'];

// Older requests hold the province's id; the forms list provinces by name
$geoLocations = ContainerRegistry::get(GeoLocationsService::class);
$covid19Info['patient_province'] = $geoLocations->provinceName($covid19Info['patient_province']);
$provinceInfo = $geoLocations->provinceOptions($covid19Info['patient_province']);

// get instruments
$importQuery = "SELECT * FROM instruments WHERE `status` = 'active'";
$importResult = $db->query($importQuery);


//sample rejection reason
$rejectionQuery = "SELECT * FROM r_covid19_sample_rejection_reasons where rejection_reason_status = 'active'";
$rejectionResult = $db->rawQuery($rejectionQuery);
//rejection type
$rejectionTypeQuery = "SELECT DISTINCT rejection_type FROM r_covid19_sample_rejection_reasons WHERE rejection_reason_status ='active'";
$rejectionTypeResult = $db->rawQuery($rejectionTypeQuery);
//sample status
$statusQuery = "SELECT * FROM r_sample_status WHERE `status` = 'active' AND status_id NOT IN(9,8,6)";
$statusResult = $db->rawQuery($statusQuery);

$sQuery = "SELECT * FROM r_covid19_sample_type WHERE `status`='active'";
$specimenTypeResult = $db->query($sQuery);


// A saved signer may now be outside the lab scope; keep them selectable so the
// dropdown does not render blank and a re-save does not clear the value.
foreach (['tested_by', 'result_reviewed_by', 'result_approved_by', 'authorized_by', 'lab_technician'] as $field) {
	$savedUserId = (string) ($covid19Info[$field] ?? '');
	if ($savedUserId !== '' && !isset($labTechniciansResults[$savedUserId])) {
		$labTechniciansResults[$savedUserId] = $usersService->getUserName($savedUserId) ?? $savedUserId;
	}
}

// Keep the sample's own stored lab selectable even if that lab has since been
// deactivated. Without it the required Testing Lab select renders empty and the
// user must pick some OTHER lab just to save, silently reassigning the sample.
$testingLabs = $facilitiesService->getTestingLabs('covid19', alwaysIncludeLabId: $covid19Info['lab_id'] ?? null);

// Facility isolation: a mapped STS user may only open samples for facilities in
// their facilityMap. No-op on LIS and for unmapped (all-access) users.
if (!empty($covid19Info['facility_id'])) {
	$general->assertFacilityAllowed((int) $covid19Info['facility_id']);
}

$covid19TestQuery = "SELECT * FROM covid19_tests WHERE covid19_id=" . (int) $id . " ORDER BY test_id ASC";
$covid19TestInfo = $db->rawQuery($covid19TestQuery);

$disable = "disabled = 'disabled'";
if (isset($covid19Info['result_reviewed_datetime']) && trim((string) $covid19Info['result_reviewed_datetime']) !== '' && $covid19Info['result_reviewed_datetime'] != '0000-00-00 00:00:00') {
	$expStr = explode(" ", (string) $covid19Info['result_reviewed_datetime']);
	$covid19Info['result_reviewed_datetime'] = DateUtility::humanReadableDateFormat($expStr[0]) . " " . $expStr[1];
} else {
	$covid19Info['result_reviewed_datetime'] = '';
}
//Recommended corrective actions
$condition = "status ='active' AND test_type='covid19'";
$correctiveActions = $general->fetchDataFromTable('r_recommended_corrective_actions', $condition);

if (!empty($covid19Info['is_encrypted']) && $covid19Info['is_encrypted'] == 'yes') {
	$key = (string) $general->getGlobalConfig('key');
	$covid19Info['patient_id'] = $general->crypto('decrypt', $covid19Info['patient_id'], $key);
	$covid19Info['patient_name'] = $general->crypto('decrypt', $covid19Info['patient_name'], $key);

	$covid19Info['patient_surname'] = $general->crypto('decrypt', $covid19Info['patient_surname'], $key);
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
	COUNTRY\RWANDA => 'forms/update-rwanda-result.php'
];

$canEdit = SampleAccessService::canEdit('covid19', $covid19Info, "/covid-19/results/covid-19-update-result.php");

if (!$canEdit) {
	http_response_code(403);
	throw new SystemException(_translate('Cannot Edit Locked Samples'), 403);
}
require_once($fileArray[$formId]);

// Every run of the sample, when it was run more than once.
$runHistoryTestType = 'covid19';
require APPLICATION_PATH . '/includes/_run-history.php';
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
		changeReject($('#isSampleRejected').val());





		$('#sampleReceivedDate').datetimepicker({
			changeMonth: true,
			changeYear: true,
			dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
			timeFormat: "HH:mm",
			maxDate: "Today",
			onChangeMonthYear: function (year, month, widget) {
				setTimeout(function () {
					$('.ui-datepicker-calendar').show();
				});
			},
			onSelect: function (e) {
				$('#sampleTestedDateTime').val('');
				$('#sampleTestedDateTime').datetimepicker('option', 'minDate', e);
			},
			yearRange: <?= (date('Y') - 100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
		}).click(function () {
			$('.ui-datepicker-calendar').show();
		});



		//$('.date').mask('<?= $_SESSION['jsDateFormatMask'] ?? '99-aaa-9999' ?>');
		//$('.dateTime').mask('<?= $_SESSION['jsDateFormatMask'] ?? '99-aaa-9999' ?> 99:99');
		<?php if (isset($covid19Info['result']) && $covid19Info['result'] != "") { ?>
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
		<?php } ?>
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

	function changeReject(val) {
		if (val == 'yes') {
			$('.show-rejection').show();
			$('.test-name-table-input').prop('disabled', true);
			$('.test-name-table').addClass('disabled');
			$('#sampleRejectionReason,#rejectionDate').addClass('isRequired');
			$('#sampleTestedDateTime,#result,.test-name-table-input').removeClass('isRequired');
			$('#result').prop('disabled', true);
			$('#sampleRejectionReason').prop('disabled', false);
			$(".result-optional").removeClass("isRequired");
		} else if (val == 'no') {
			$('#rejectionDate').val('');
			$('.show-rejection').hide();
			$('.test-name-table-input').prop('disabled', false);
			$('.test-name-table').removeClass('disabled');
			$('#sampleRejectionReason,#rejectionDate').removeClass('isRequired');
			$('#sampleTestedDateTime,#result,.test-name-table-input').addClass('isRequired');
			$('#result').prop('disabled', false);
			$('#sampleRejectionReason').prop('disabled', true);
		}
	}
</script>


<?php
require_once APPLICATION_PATH . '/footer.php';
