<?php

use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);


/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// Keep the sample's own stored lab selectable even if that lab has since been
// deactivated. Without it the required Testing Lab select renders empty and the
// user must pick some OTHER lab just to save, silently reassigning the sample.
$lResult = $facilitiesService->getTestingLabs('vl', byPassFacilityMap: true, allColumns: true, alwaysIncludeLabId: $vlQueryInfo['lab_id'] ?? null);

if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'alphanumeric') {
	$sampleClass = '';
	$maxLength = '';
	if ($arr['max_length'] != '' && $arr['sample_code'] == 'alphanumeric') {
		$maxLength = $arr['max_length'];
		$maxLength = "maxlength=" . $maxLength;
	}
} else {
	$sampleClass = '';
	$maxLength = '';
	if ($arr['max_length'] != '') {
		$maxLength = $arr['max_length'];
		$maxLength = "maxlength=" . $maxLength;
	}
}
// check if STS

if ($general->isSTSInstance()) {
	$sampleCode = 'remote_sample_code';
	if (!empty($vlQueryInfo['remote_sample']) && $vlQueryInfo['remote_sample'] == 'yes') {
		$sampleCode = 'remote_sample_code';
	} else {
		$sampleCode = 'sample_code';
	}
} else {
	$sampleCode = 'sample_code';
}

$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $vlQueryInfo['facility_id'], '-- Select --');

//facility details
if (isset($vlQueryInfo['facility_id']) && $vlQueryInfo['facility_id'] > 0) {
	$facilityQuery = "SELECT * FROM facility_details where facility_id= ? AND status='active'";
	$facilityResult = $db->rawQuery($facilityQuery, [$vlQueryInfo['facility_id']]);
}
if (!isset($facilityResult[0]['facility_code'])) {
	$facilityResult[0]['facility_code'] = '';
}
if (!isset($facilityResult[0]['facility_mobile_numbers'])) {
	$facilityResult[0]['facility_mobile_numbers'] = '';
}
if (!isset($facilityResult[0]['contact_person'])) {
	$facilityResult[0]['contact_person'] = '';
}
if (!isset($facilityResult[0]['facility_emails'])) {
	$facilityResult[0]['facility_emails'] = '';
}
if (!isset($facilityResult[0]['facility_state'])) {
	$facilityResult[0]['facility_state'] = '';
}
if (!isset($facilityResult[0]['facility_district'])) {
	$facilityResult[0]['facility_district'] = '';
}

$user = '';
if ($facilityResult[0]['contact_person'] != '') {
	$contactUser = $usersService->getUserByID($facilityResult[0]['contact_person']);
	if (!empty($contactUser)) {
		$user = $contactUser['user_name'];
	}
}

//var_dump($vlQueryInfo['sample_received_at_hub_datetime']);die;
$isGeneXpert = !empty($vlQueryInfo['vl_test_platform']) && (strcasecmp((string) $vlQueryInfo['vl_test_platform'], "genexpert") === 0);

if ($isGeneXpert && !empty($vlQueryInfo['result_value_hiv_detection']) && !empty($vlQueryInfo['result'])) {
	$vlQueryInfo['result'] = trim(str_ireplace((string) $vlQueryInfo['result_value_hiv_detection'], "", (string) $vlQueryInfo['result']));
} elseif ($isGeneXpert && !empty($vlQueryInfo['result'])) {

	$vlQueryInfo['result_value_hiv_detection'] = null;

	$hivDetectedStringsToSearch = [
		'HIV-1 Detected',
		'HIV 1 Detected',
		'HIV1 Detected',
		'HIV 1Detected',
		'HIV1Detected',
		'HIV Detected',
		'HIVDetected',
	];

	$hivNotDetectedStringsToSearch = [
		'HIV-1 Not Detected',
		'HIV-1 NotDetected',
		'HIV-1Not Detected',
		'HIV 1 Not Detected',
		'HIV1 Not Detected',
		'HIV 1Not Detected',
		'HIV1Not Detected',
		'HIV1NotDetected',
		'HIV1 NotDetected',
		'HIV 1NotDetected',
		'HIV Not Detected',
		'HIVNotDetected',
	];

	$detectedMatching = $general->checkIfStringExists($vlQueryInfo['result'] ?? '', $hivDetectedStringsToSearch);
	if ($detectedMatching !== false) {
		$vlQueryInfo['result'] = trim(str_ireplace((string) $detectedMatching, "", (string) $vlQueryInfo['result']));
		$vlQueryInfo['result_value_hiv_detection'] = "HIV-1 Detected";
	} else {
		$notDetectedMatching = $general->checkIfStringExists($vlQueryInfo['result'] ?? '', $hivNotDetectedStringsToSearch);
		if ($notDetectedMatching !== false) {
			$vlQueryInfo['result'] = trim(str_ireplace((string) $notDetectedMatching, "", (string) $vlQueryInfo['result']));
			$vlQueryInfo['result_value_hiv_detection'] = "HIV-1 Not Detected";
		}
	}
}
$newValue = "";
$treatmentInd = explode("_", (string) $vlQueryInfo['treatment_indication']);
if (isset($treatmentInd[1]) && $treatmentInd[1] === "Other") {
	$newValue = $treatmentInd[0];
	$vlQueryInfo['treatment_indication'] = "Other";
}

?>
<style>
	.table>tbody>tr>td {
		border-top: none;
	}

	.form-control {
		width: 100% !important;
	}

	.row {
		margin-top: 6px;
	}

	#sampleCode {
		background-color: #fff;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("VIRAL LOAD LABORATORY REQUEST FORM"); ?> </h1>
		<ol class="breadcrumb">
			<li><a href="/dashboard/index.php"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
			<li class="active"><?= _htmlTranslate("Edit HIV VL Test Request"); ?></li>
		</ol>
	</section>
	<?php
	//print_r(array_column($vlTestReasonResult, 'last_name')$oneDimensionalArray = array_map('current', $vlTestReasonResult));die;
	?>
	<!-- Main content -->
	<section class="content">

		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> <?= _translate("indicates required fields"); ?> &nbsp;</div>
			</div>
			<div class="box-body">
				<!-- form start -->
				<form class="form-inline" method="post" name="vlRequestFormRwd" id="vlRequestFormRwd" autocomplete="off" action="edit-vl-request-helper.php">
					<div class="box-body">
						<div class="box box-primary">
							<div class="box-header with-border">
								<h3 class="box-title">Clinic Information: (To be filled by requesting Clinician/Nurse)</h3>
							</div>
							<div class="box-body">
								<div class="row">
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="sampleCode">Sample ID <span class="mandatory">*</span></label>
											<input type="text" class="form-control isRequired <?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" <?php echo $maxLength; ?> placeholder="<?= _htmlTranslate("Enter Sample ID"); ?>" readonly="readonly" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" value="<?= _escapeRequestValue($vlQueryInfo[$sampleCode]); ?>" style="width:100%;" onchange="checkSampleNameValidation('form_vl','<?= _jsStringEscape($sampleCode); ?>',this.id,'<?= _jsStringEscape("vl_sample_id##" . $vlQueryInfo["vl_sample_id"]); ?>','<?= _jsTranslate("This sample ID already exists. Enter a different sample ID."); ?>',null)" />
											<input type="hidden" name="sampleCodeCol" value="<?= _escapeRequestValue($vlQueryInfo['sample_code']); ?>" style="width:100%;">
										</div>
									</div>
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="sampleReordered">
												<input type="checkbox" class="" id="sampleReordered" name="sampleReordered" value="yes" <?php echo (trim((string) $vlQueryInfo['sample_reordered']) === 'yes') ? 'checked="checked"' : '' ?> title="<?= _htmlTranslate("Select whether this is a reordered sample"); ?>"> <?= _translate("Sample Reordered"); ?>
											</label>
										</div>
									</div>

									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="communitySample">Community Sample</label>
											<select class="form-control" name="communitySample" id="communitySample" title="<?= _htmlTranslate("Select whether this is a community sample"); ?>" style="width:100%;">
												<option value=""> -- Select -- </option>
												<option value="yes" <?php echo (isset($vlQueryInfo['community_sample']) && $vlQueryInfo['community_sample'] == 'yes') ? 'selected="selected"' : ''; ?>>Yes</option>
												<option value="no" <?php echo (isset($vlQueryInfo['community_sample']) && $vlQueryInfo['community_sample'] == 'no') ? 'selected="selected"' : ''; ?>>No</option>
											</select>
										</div>
									</div>
								</div>
								<div class="row">
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="province">Region <span class="mandatory">*</span></label>
											<select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate("Select state"); ?>" style="width:100%;" onchange="getProvinceDistricts(this);">
												<?php echo $province; ?>
											</select>
										</div>
									</div>
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="district">District <span class="mandatory">*</span></label>
											<select class="form-control isRequired" name="district" id="district" title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;" onchange="getFacilities(this);">
												<option value=""> -- Select -- </option>
											</select>
										</div>
									</div>
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="facilityId">Clinic/Health Center <span class="mandatory">*</span></label>
											<select class="form-control isRequired" id="facilityId" name="facilityId" title="<?= _htmlTranslate("Select clinic/health center name"); ?>" style="width:100%;" onchange="fillFacilityDetails(this);">

												<?= $facility; ?>
											</select>
										</div>
									</div>
									<div class="col-xs-3 col-md-3" style="display:none;">
										<div class="form-group">
											<label for="facilityCode">Clinic/Health Center Code </label>
											<input type="text" class="form-control" style="width:100%;" name="facilityCode" id="facilityCode" placeholder="<?= _htmlTranslate("Clinic/Health Center Code"); ?>" title="<?= _htmlTranslate("Enter clinic/health center code"); ?>" value="<?= _escapeRequestValue($facilityResult[0]['facility_code']); ?>">
										</div>
									</div>
								</div>
								<div class="row facilityDetails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '' || trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '' || trim((string) $facilityResult[0]['contact_person']) !== '') ? '' : 'none'; ?>;">
									<div class="col-xs-2 col-md-2 femails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Email(s)</strong></div>
									<div class="col-xs-2 col-md-2 femails facilityEmails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '') ? '' : 'none'; ?>;"><?php echo $facilityResult[0]['facility_emails']; ?></div>
									<div class="col-xs-2 col-md-2 fmobileNumbers" style="display:<?php echo (trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Mobile No.(s)</strong></div>
									<div class="col-xs-2 col-md-2 fmobileNumbers facilityMobileNumbers" style="display:<?php echo (trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '') ? '' : 'none'; ?>;"><?php echo $facilityResult[0]['facility_mobile_numbers']; ?></div>
									<div class="col-xs-2 col-md-2 fContactPerson" style="display:<?php echo (trim((string) $facilityResult[0]['contact_person']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Contact Person -</strong></div>
									<div class="col-xs-2 col-md-2 fContactPerson facilityContactPerson" style="display:<?php echo (trim((string) $user) !== '') ? '' : 'none'; ?>;"><?= $user; ?></div>
								</div>


								<div class="row">
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="implementingPartner">Implementing Partner</label>
											<select class="form-control" name="implementingPartner" id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
												<option value=""> -- Select -- </option>
												<?php
												foreach ($implementingPartnerList as $implementingPartner) {
												?>
													<option value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>" <?php echo ($implementingPartner['i_partner_id'] == $vlQueryInfo['implementing_partner']) ? 'selected="selected"' : ''; ?>><?= $implementingPartner['i_partner_name']; ?></option>
												<?php } ?>
											</select>
										</div>
									</div>
									<div class="col-xs-4 col-md-4">
										<div class="form-group">
											<label for="fundingSource">Funding Source</label>
											<select class="form-control" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
												<option value=""> -- Select -- </option>
												<?php
												foreach ($fundingSourceList as $fundingSource) {
												?>
													<option value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>" <?php echo ($fundingSource['funding_source_id'] == $vlQueryInfo['funding_source']) ? 'selected="selected"' : ''; ?>><?= $fundingSource['funding_source_name']; ?></option>
												<?php } ?>
											</select>
										</div>
									</div>

									<div class="col-md-4 col-md-4">
										<label for="labId">Testing Lab <span class="mandatory">*</span></label>
										<select name="labId" id="labId" class="form-control isRequired" title="<?= _htmlTranslate("Select lab"); ?>" onchange="autoFillFocalDetails();" style="width:100%;">
											<option value="">-- Select --</option>
											<?php foreach ($lResult as $labName) { ?>
												<option data-focalperson="<?php echo $labName['contact_person']; ?>" data-focalphone="<?php echo $labName['facility_mobile_numbers']; ?>" value="<?= _escapeRequestValue($labName['facility_id']); ?>" <?php echo (isset($vlQueryInfo['lab_id']) && $vlQueryInfo['lab_id'] == $labName['facility_id']) ? 'selected="selected"' : ''; ?>><?= $labName['facility_name']; ?></option>
											<?php } ?>
										</select>
									</div>

								</div>
							</div>
						</div>
						<div class="box box-primary">
							<div class="box-header with-border">
								<h3 class="box-title">Patient Information</h3>
							</div>
							<div class="box-body">
								<div class="row">
									<div class="col-md-12 encryptPIIContainer">
										<label class="col-lg-5 control-label" for="encryptPII"><?= _translate('Patient is from Defence Forces (Patient Name and Patient ID will not be synced between LIS and STS)'); ?> <span class="mandatory">*</span></label>
										<div class="col-lg-5">
											<select name="encryptPII" id="encryptPII" class="form-control" title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
												<option value=""><?= _translate('--Select--'); ?></option>
												<option value="no" <?php echo ($vlQueryInfo['is_encrypted'] == "no") ? "selected='selected'" : ""; ?>><?= _translate('No'); ?></option>
												<option value="yes" <?php echo ($vlQueryInfo['is_encrypted'] == "yes") ? "selected='selected'" : ""; ?>><?= _translate('Yes'); ?></option>
											</select>
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="artNo">ART (TRACNET) No. <span class="mandatory">*</span></label>
											<input type="text" name="artNo" id="artNo" class="form-control isRequired patientId" placeholder="<?= _htmlTranslate("Enter ART Number"); ?>" title="Enter art number" value="<?= _escapeRequestValue($vlQueryInfo['patient_art_no']); ?>" />
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="dob">Date of Birth <span class="mandatory">*</span></label>
											<input type="text" name="dob" id="dob" class="form-control date isRequired" placeholder="<?= _htmlTranslate("Enter DOB"); ?>" title="Enter dob" value="<?= _escapeRequestValue($vlQueryInfo['patient_dob']); ?>" onchange="getAge();checkARTInitiationDate();" />
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="ageInYears">If DOB unknown, Age in Years </label>
											<input type="text" name="ageInYears" id="ageInYears" class="form-control forceNumeric" maxlength="3" placeholder="<?= _htmlTranslate("Age in Years"); ?>" title="Enter age in years" value="<?= _escapeRequestValue($vlQueryInfo['patient_age_in_years']); ?>" />
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="ageInMonths">If Age
												< 1, Age in Months </label> <input type="text" name="ageInMonths" id="ageInMonths" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Month"); ?>" title="Enter age in months" value="<?= _escapeRequestValue($vlQueryInfo['patient_age_in_months']); ?>" />
										</div>
									</div>
								</div>
								<div class="row">
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="patientFirstName">Patient Name (First Name, Last Name) </label>
											<input type="text" name="patientFirstName" id="patientFirstName" class="form-control" placeholder="<?= _htmlTranslate("Enter Patient Name"); ?>" title="Enter patient name" value="<?= _escapeRequestValue($patientFullName); ?>" />
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="gender"><?= _translate("Sex"); ?><span class="mandatory">*</span></label><br>
											<label class="radio-inline" style="margin-left:0px;">
												<input type="radio" class="isRequired" id="genderMale" name="gender" value="male" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'male') ? "checked='checked'" : "" ?>> Male
											</label>
											<label class="radio-inline" style="margin-left:0px;">
												<input type="radio" class="isRequired" id="genderFemale" name="gender" value="female" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "checked='checked'" : "" ?>> Female
											</label>
											<label class="radio-inline" style="margin-left:0px;">
												<input type="radio" class="isRequired" id="genderUnreported" name="gender" value="unreported" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'unreported') ? "checked='checked'" : "" ?>> Unreported
											</label>
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="receiveSms">Patient consent to receive SMS?<span class="mandatory">*</span></label><br>
											<label class="radio-inline" style="margin-left:0px;">
												<input type="radio" class="isRequired" id="receivesmsYes" name="receiveSms" value="yes" title="Patient consent to receive SMS" onclick="checkPatientReceivesms(this.value);" <?php echo ($vlQueryInfo['consent_to_receive_sms'] == 'yes') ? "checked='checked'" : "" ?>> Yes
											</label>
											<label class="radio-inline" style="margin-left:0px;">
												<input type="radio" class="isRequired" id="receivesmsNo" name="receiveSms" value="no" title="Patient consent to receive SMS" onclick="checkPatientReceivesms(this.value);" <?php echo ($vlQueryInfo['consent_to_receive_sms'] == 'no') ? "checked='checked'" : "" ?>> No
											</label>
										</div>
									</div>
									<div class="col-xs-3 col-md-3">
										<div class="form-group">
											<label for="patientPhoneNumber">Phone Number<span class="mandatory">*</span></label>
											<input type="text" name="patientPhoneNumber" id="patientPhoneNumber" class="form-control phone-number isRequired" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate("Enter Phone Number"); ?>" title="Enter phone number" value="<?= _escapeRequestValue($vlQueryInfo['patient_mobile_number']); ?>" />
										</div>
									</div>
								</div>
								<div class="row">
									<div class="col-xs-3 col-md-3 femaleSection" style="display:<?php echo ($vlQueryInfo['patient_gender'] == 'female' || $vlQueryInfo['patient_gender'] == '' || $vlQueryInfo['patient_gender'] == null) ? "" : "none" ?>" ;>
										<div class="form-group">
											<label for="patientPregnant">Is Patient Pregnant? </label><br>
											<label class="radio-inline">
												<input type="radio" class="" id="pregYes" name="patientPregnant" value="yes" title="Is Patient Pregnant?" <?php echo ($vlQueryInfo['is_patient_pregnant'] == 'yes') ? "checked='checked'" : "" ?>> Yes
											</label>
											<label class="radio-inline">
												<input type="radio" class="" id="pregNo" name="patientPregnant" value="no" <?php echo ($vlQueryInfo['is_patient_pregnant'] == 'no') ? "checked='checked'" : "" ?>> No
											</label>
										</div>
									</div>
									<div class="col-xs-3 col-md-3 femaleSection" style="display:<?php echo ($vlQueryInfo['patient_gender'] == 'female' || $vlQueryInfo['patient_gender'] == '' || $vlQueryInfo['patient_gender'] == null) ? "" : "none" ?>" ;>
										<div class="form-group">
											<label for="breastfeeding">Is Patient Breastfeeding? </label><br>
											<label class="radio-inline">
												<input type="radio" class="" id="breastfeedingYes" name="breastfeeding" value="yes" title="Is Patient Breastfeeding?" <?php echo ($vlQueryInfo['is_patient_breastfeeding'] == 'yes') ? "checked='checked'" : "" ?>> Yes
											</label>
											<label class="radio-inline">
												<input type="radio" class="" id="breastfeedingNo" name="breastfeeding" value="no" <?php echo ($vlQueryInfo['is_patient_breastfeeding'] == 'no') ? "checked='checked'" : "" ?>> No
											</label>
										</div>
									</div>
								</div>
							</div>
							<div class="box box-primary">
								<div class="box-header with-border">
									<h3 class="box-title">Sample Information</h3>
								</div>
								<div class="box-body">
									<div class="row">
										<div class="col-xs-3 col-md-3">
											<div class="form-group">
												<label for="">Date of Sample Collection <span class="mandatory">*</span></label>
												<input type="text" class="form-control isRequired dateTime" style="width:100%;" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>" title="<?= _htmlTranslate("Select sample collection date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_collection_date']); ?>" onchange="checkSampleTestingDate(); checkCollectionDate(this.value);">
												<span class="expiredCollectionDate" style="color:red; display:none;"></span>
											</div>
										</div>
										<div class="col-xs-3 col-md-3">
											<div class="form-group">
												<label for="">Sample Dispatched On <span class="mandatory">*</span></label>
												<input type="text" class="form-control isRequired dateTime" style="width:100%;" name="sampleDispatchedDate" id="sampleDispatchedDate" placeholder="<?= _htmlTranslate("Sample Dispatched On"); ?>" title="<?= _htmlTranslate("Select sample dispatched on"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_dispatched_datetime']); ?>">
											</div>
										</div>
										<div class="col-xs-3 col-md-3">
											<div class="form-group">
												<label for="specimenType">Sample Type <span class="mandatory">*</span></label>
												<select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate("Select sample type"); ?>">
													<option value=""> -- Select -- </option>
													<?php foreach ($sResult as $name) { ?>
														<option value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($vlQueryInfo['specimen_type'] == $name['sample_id']) ? "selected='selected'" : "" ?>><?= $name['sample_name']; ?></option>
													<?php } ?>
												</select>
											</div>
										</div>
									</div>
								</div>
								<div class="box box-primary">
									<div class="box-header with-border">
										<h3 class="box-title">Treatment Information</h3>
									</div>
									<div class="box-body">
										<div class="row">
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">How long has this Patient been on treatment?<span class="mandatory">*</span></label>
													<select class="form-control isRequired" id="treatmentDuration" name="treatmentDuration" title="<?= _htmlTranslate("Select the treatment duration"); ?>" style="width:100%;">
														<option value=""> — Select-- </option>
														<option value="6 Months - 1 year" <?php echo ($vlQueryInfo['treatment_duration'] == '6 Months - 1 year') ? "selected='selected'" : "" ?>> 6 Months - 1 year </option>
														<option value="1 - 2 years" <?php echo ($vlQueryInfo['treatment_duration'] == '1 - 2 years') ? "selected='selected'" : "" ?>> 1 - 2 years </option>
														<option value="2 - < 5 years" <?php echo ($vlQueryInfo['treatment_duration'] == '2 - < 5 years') ? "selected='selected'" : "" ?>> 2 - < 5 years </option>
														<option value="5 years and above" <?php echo ($vlQueryInfo['treatment_duration'] == '5 years and above') ? "selected='selected'" : "" ?>> 5 years and above </option>
													</select>
												</div>
											</div>
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">Date of Treatment Initiation<span class="mandatory">*</span></label>
													<input type="text" class="form-control date isRequired" name="dateOfArtInitiation" id="dateOfArtInitiation" placeholder="<?= _htmlTranslate("Date Of Treatment Initiated"); ?>" title="Date Of treatment initiated" value="<?= _escapeRequestValue($vlQueryInfo['treatment_initiated_date']); ?>" style="width:100%;" onchange="checkARTInitiationDate();">
												</div>
											</div>
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">Indication for Treatment Initiation<span class="mandatory">*</span></label>
													<select class="form-control isRequired" id="treatmentIndication" name="treatmentIndication" title="<?= _htmlTranslate("Select the treatment indication"); ?>" style="width:100%;" onchange="checkIndicationForTreatmentValue();">
														<option value=""> — Select-- </option>
														<option value="PMTCT" <?php echo ($vlQueryInfo['treatment_indication'] == 'PMTCT') ? "selected='selected'" : "" ?>> PMTCT </option>
														<option value="Child under 15 years" <?php echo ($vlQueryInfo['treatment_indication'] == 'Child under 15 years') ? "selected='selected'" : "" ?>> Child under 15 years </option>
														<option value="CD4 less than 500" <?php echo ($vlQueryInfo['treatment_indication'] == 'CD4 less than 500') ? "selected='selected'" : "" ?>> CD4 less than 500 </option>
														<option value="TB Infection" <?php echo ($vlQueryInfo['treatment_indication'] == 'TB Infection') ? "selected='selected'" : "" ?>> TB Infection </option>
														<option value="Other" <?php echo ($vlQueryInfo['treatment_indication'] == 'Other') ? "selected='selected'" : "" ?>> Other </option>
													</select>
													<input type="text" class="form-control newTreatmentIndication" name="newTreatmentIndication" id="newTreatmentIndication" value="<?= _escapeRequestValue($newValue); ?>" placeholder="<?= _htmlTranslate("Treatment start date"); ?>" title="<?= _htmlTranslate("Enter the indication for starting treatment"); ?>" style="width:100%;display:none;margin-top:2px;">

												</div>
											</div>

											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="artRegimen">Current Regimen<span class="mandatory">*</span></label>
													<select class="form-control isRequired" id="artRegimen" name="artRegimen" title="<?= _htmlTranslate("Select ART Regimen"); ?>" style="width:100%;" onchange="checkARTRegimenValue();">
														<option value="">-- Select --</option>
														<?php foreach ($artRegimenResult as $heading) { ?>
															<optgroup label="<?= $heading['headings']; ?>">
																<?php foreach ($aResult as $regimen) {
																	if ($heading['headings'] == $regimen['headings']) { ?>
																		<option value="<?= _escapeRequestValue($regimen['art_code']); ?>" <?php echo ($vlQueryInfo['current_regimen'] == $regimen['art_code']) ? "selected='selected'" : "" ?>><?php echo $regimen['art_code']; ?></option>
																<?php }
																} ?>
															</optgroup>
														<?php }
														if ($general->isLISInstance() === false) {  ?>
															<option value="other">Other</option>
														<?php } ?>
														<option value="Not Reported">Not Reported</option>
													</select>
													<input type="text" class="form-control newArtRegimen" name="newArtRegimen" id="newArtRegimen" placeholder="<?= _htmlTranslate("ART Regimen"); ?>" title="<?= _htmlTranslate("Enter art regimen"); ?>" style="width:100%;display:none;margin-top:2px;">
												</div>
											</div>
										</div>
										<div class="row">

											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">Which Treatment Line is Patient On? <span class="mandatory">*</span></label>
													<select name="lineOfTreatment" id="lineOfTreatment" class="form-control isRequired" title="<?= _htmlTranslate("Select the line of treatment"); ?>">
														<option value="">-- Select --</option>
														<option value="1" <?php echo ($vlQueryInfo['line_of_treatment'] == '1') ? "selected='selected'" : "" ?>>First</option>
														<option value="2" <?php echo ($vlQueryInfo['line_of_treatment'] == '2') ? "selected='selected'" : "" ?>>Second</option>
														<option value="3" <?php echo ($vlQueryInfo['line_of_treatment'] == '3') ? "selected='selected'" : "" ?>>Third</option>
													</select>
												</div>
											</div>
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">If not on first line, how was failure assessed?<span class="mandatory">*</span></label>
													<select name="lineOfTreatmentFailureAssessed" id="lineOfTreatmentFailureAssessed" class="form-control isRequired" title="<?= _htmlTranslate("Select whether failure was assessed"); ?>">
														<option value="">-- Select --</option>
														<option value="N/A" <?php echo ($vlQueryInfo['line_of_treatment_failure_assessed'] == 'N/A') ? "selected='selected'" : "" ?>>N/A</option>
														<option value="Virological" <?php echo ($vlQueryInfo['line_of_treatment_failure_assessed'] == 'Virological') ? "selected='selected'" : "" ?>>Virological</option>
														<option value="Immunological" <?php echo ($vlQueryInfo['line_of_treatment_failure_assessed'] == 'Immunological') ? "selected='selected'" : "" ?>>Immunological</option>
														<option value="Clinical" <?php echo ($vlQueryInfo['line_of_treatment_failure_assessed'] == 'Clinical') ? "selected='selected'" : "" ?>>Clinical</option>
													</select>
												</div>
											</div>
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">Date of Initiation of Current Regimen<span class="mandatory">*</span></label>
													<input type="text" class="form-control date isRequired" style="width:100%;" name="regimenInitiatedOn" id="regimenInitiatedOn" placeholder="<?= _htmlTranslate("Current Regimen Initiated On"); ?>" title="<?= _htmlTranslate("Enter current regimen initiated on"); ?>" value="<?= DateUtility::humanReadableDateFormat($vlQueryInfo['date_of_initiation_of_current_regimen'] ?? ''); ?>">
												</div>
											</div>
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="arvAdherence">ARV Adherence<span class="mandatory">*</span> </label>
													<select name="arvAdherence" id="arvAdherence" class="form-control isRequired" title="<?= _htmlTranslate("Select adherence"); ?>">
														<option value=""> -- Select -- </option>
														<option value="good" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'good') ? "selected='selected'" : "" ?>>Good >= 95%</option>
														<option value="fair" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'fair') ? "selected='selected'" : "" ?>>Fair (85-94%)</option>
														<option value="poor" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'poor') ? "selected='selected'" : "" ?>>Poor < 85%</option>
													</select>
												</div>
											</div>
										</div>
										<div class="row ">
											<div class="col-xs-3 col-md-3">
												<div class="form-group">
													<label for="">Patient has active TB<span class="mandatory">*</span> </label>
													<select name="activeTB" id="activeTB" class="form-control isRequired" title="<?= _htmlTranslate("Select whether the patient has active TB"); ?>">
														<option value="">-- Select --</option>
														<option value="yes" <?php echo ($vlQueryInfo['patient_has_active_tb'] == 'yes') ? "selected='selected'" : "" ?>>Yes</option>
														<option value="no" <?php echo ($vlQueryInfo['patient_has_active_tb'] == 'no') ? "selected='selected'" : "" ?>>No</option>
													</select>
												</div>
											</div>
											<div class="col-xs-3 col-md-3 tbPhaseBox" style="display:none;">
												<div class="form-group">
													<label for="">If yes, which Phase? </label>
													<select name="tbPhase" id="tbPhase" class="form-control" title="<?= _htmlTranslate("Select the TB phase"); ?>">
														<option value="">-- Select --</option>
														<option value="initiation" <?php echo ($vlQueryInfo['patient_active_tb_phase'] == 'initiation') ? "selected='selected'" : "" ?>>Initiation</option>
														<option value="continuation" <?php echo ($vlQueryInfo['patient_active_tb_phase'] == 'continuation') ? "selected='selected'" : "" ?>>Continuation</option>
													</select>
												</div>
											</div>
										</div>
									</div>
									<div class="box box-primary">
										<div class="box-header with-border">
											<h3 class="box-title">Indication for Viral Load Testing</h3><small> (Please tick one):(To be completed by clinician)</small>
										</div>
										<div class="box-body">
											<div class="row">
												<div class="col-md-6">
													<div class="form-group">
														<div class="col-lg-12">
															<label class="radio-inline">
																<?php
																$vlTestReasonQueryRow = "SELECT * from r_vl_test_reasons where test_reason_id=? OR test_reason_name = ?";
																$vlTestReasonResultRow = $db->rawQuery($vlTestReasonQueryRow, [trim((string) $vlQueryInfo['reason_for_vl_testing']), trim((string) $vlQueryInfo['reason_for_vl_testing'])]);
																$checked = '';
																$display = '';
																if (trim((string) $vlQueryInfo['reason_for_vl_testing']) == $vlTestReasonResultRow[0]['test_reason_id']) {
																	$checked = 'checked="checked"';
																	$display = 'block';
																} else {
																	$checked = '';
																	$display = 'none';
																}
																?>
																<input type="radio" class="isRequired" id="rmTesting" name="reasonForVLTesting" value="routine" title="<?= _htmlTranslate("Select indication/reason for testing"); ?>" <?php echo $checked; ?> onclick="showTesting('rmTesting');">
																<strong>Routine Monitoring</strong>
															</label>
														</div>
													</div>
												</div>
											</div>
											<div class="row rmTesting hideTestData" style="display:<?php echo $display; ?>;">
												<div class="col-md-4">
													<label class="col-lg-5 control-label">Date of Last VL Test</label>
													<div class="col-lg-7">
														<input type="text" class="form-control date viralTestData" id="rmTestingLastVLDate" name="rmTestingLastVLDate" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_routine']) !== '' && $vlQueryInfo['last_vl_date_routine'] != null && $vlQueryInfo['last_vl_date_routine'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_routine']) : ''; ?>" />
													</div>
												</div>
												<div class="col-md-4">
													<label for="rmTestingVlValue" class="col-lg-3 control-label">Previous VL Result</label>
													<div class="col-lg-7 resultInputContainer">
														<input list="rmTestingPossibleVlResults" class="form-control" id="rmTestingVlValue" name="rmTestingVlValue" placeholder="<?= _htmlTranslate("Select or Type VL Result"); ?>" title="<?= _htmlTranslate("Enter viral load result"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['last_vl_result_routine']); ?>">
														<datalist id="rmTestingPossibleVlResults" title="<?= _htmlTranslate("Enter viral load result"); ?>">

														</datalist>
													</div>
												</div>
												<div class="col-md-4">
													<label for="rmLastVLTestSampleType" class="col-lg-4 control-label">Sample Type </label>
													<div class="col-lg-7">
														<select name="rmLastVLTestSampleType" id="rmLastVLTestSampleType" class="form-control viralTestData" title="<?= _htmlTranslate("Select sample type"); ?>">
															<option value=""> -- Select -- </option>
															<?php foreach ($sResult as $name) { ?>
																<option value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($vlQueryInfo['last_vl_sample_type_routine'] == $name['sample_id']) ? "selected='selected'" : "" ?>><?= $name['sample_name']; ?></option>
															<?php } ?>
														</select>
													</div>
												</div>
											</div>
											<div class="row">
												<div class="col-md-8">
													<div class="form-group">
														<div class="col-lg-12">
															<label class="radio-inline">
																<?php
																$checked = '';
																$display = '';
																if (trim((string) $vlQueryInfo['reason_for_vl_testing']) === 'failure' || isset($vlTestReasonResultRow[0]['test_reason_id']) && $vlTestReasonResultRow[0]['test_reason_name'] == 'failure') {
																	$checked = 'checked="checked"';
																	$display = 'block';
																} else {
																	$checked = '';
																	$display = 'none';
																}
																?>
																<input type="radio" class="isRequired" id="repeatTesting" name="reasonForVLTesting" value="failure" title="Repeat VL test after suspected treatment failure adherence counseling (Reason for testing)" <?php echo $checked; ?> onclick="showTesting('repeatTesting');">
																<strong>Repeat VL test after suspected treatment failure adherence counselling </strong>
															</label>
														</div>
													</div>
												</div>
											</div>
											<div class="row repeatTesting hideTestData" style="display: <?php echo $display; ?>;">
												<div class="col-md-4">
													<label class="col-lg-5 control-label">Date of Last VL Test</label>
													<div class="col-lg-7">
														<input type="text" class="form-control date viralTestData" id="repeatTestingLastVLDate" name="repeatTestingLastVLDate" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_failure_ac']) !== '' && $vlQueryInfo['last_vl_date_failure_ac'] != null && $vlQueryInfo['last_vl_date_failure_ac'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_failure_ac']) : ''; ?>" />
													</div>
												</div>
												<div class="col-md-4">
													<label for="repeatTestingVlValue" class="col-lg-3 control-label">VL Result</label>
													<div class="col-lg-7 resultInputContainer">
														<input list="repeatTestingPossibleVlResults" class="form-control" id="repeatTestingVlValue" name="repeatTestingVlValue" placeholder="<?= _htmlTranslate("Select or Type VL Result"); ?>" title="<?= _htmlTranslate("Enter viral load result"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['last_vl_result_failure_ac']); ?>">
														<datalist id="repeatTestingPossibleVlResults" title="<?= _htmlTranslate("Enter viral load result"); ?>">

														</datalist>
													</div>
												</div>
												<div class="col-md-4">
													<label for="repeatLastVLTestSampleType" class="col-lg-4 control-label">Sample Type</label>
													<div class="col-lg-7">
														<select name="repeatLastVLTestSampleType" id="repeatLastVLTestSampleType" class="form-control viralTestData" title="<?= _htmlTranslate("Select sample type"); ?>">
															<option value=""> -- Select -- </option>
															<?php foreach ($sResult as $name) { ?>
																<option value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($vlQueryInfo['last_vl_sample_type_failure_ac'] == $name['sample_id']) ? "selected='selected'" : "" ?>><?= $name['sample_name']; ?></option>
															<?php } ?>
														</select>
													</div>
												</div>
											</div>
											<div class="row">
												<div class="col-md-6">
													<div class="form-group">
														<div class="col-lg-12">
															<label class="radio-inline">
																<?php
																$checked = '';
																$display = '';
																if (trim((string) $vlQueryInfo['reason_for_vl_testing']) === 'suspect' || isset($vlTestReasonResultRow[0]['test_reason_id']) && $vlTestReasonResultRow[0]['test_reason_name'] == 'suspect') {
																	$checked = 'checked="checked"';
																	$display = 'block';
																} else {
																	$checked = '';
																	$display = 'none';
																}
																?>
																<input type="radio" class="isRequired" id="suspendTreatment" name="reasonForVLTesting" value="suspect" title="Suspect Treatment Failure (Reason for testing)" <?php echo $checked; ?> onclick="showTesting('suspendTreatment');">
																<strong>Suspect Treatment Failure</strong>
															</label>
														</div>
													</div>
												</div>
											</div>
											<div class="row suspendTreatment hideTestData" style="display: <?php echo $display; ?>;">
												<div class="col-md-4">
													<label class="col-lg-5 control-label">Date of Last VL Test</label>
													<div class="col-lg-7">
														<input type="text" class="form-control date viralTestData" id="suspendTreatmentLastVLDate" name="suspendTreatmentLastVLDate" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_failure']) !== '' && $vlQueryInfo['last_vl_date_failure'] != null && $vlQueryInfo['last_vl_date_failure'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_failure']) : ''; ?>" />
													</div>
												</div>
												<div class="col-md-4">
													<label for="suspendTreatmentVlValue" class="col-lg-3 control-label">VL Result</label>
													<div class="col-lg-7 resultInputContainer">
														<input list="suspendTreatmentPossibleVlResults" class="form-control" id="suspendTreatmentVlValue" name="suspendTreatmentVlValue" placeholder="<?= _htmlTranslate("Select or Type VL Result"); ?>" title="<?= _htmlTranslate("Enter viral load result"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['last_vl_result_failure']); ?>">
														<datalist id="suspendTreatmentPossibleVlResults" title="<?= _htmlTranslate("Enter viral load result"); ?>">

														</datalist>
													</div>
												</div>
												<div class="col-md-4">
													<label for="suspendLastVLTestSampleType" class="col-lg-4 control-label">Sample Type</label>
													<div class="col-lg-7">
														<select name="suspendLastVLTestSampleType" id="suspendLastVLTestSampleType" class="form-control viralTestData" title="<?= _htmlTranslate("Select sample type"); ?>">
															<option value=""> -- Select -- </option>
															<?php foreach ($sResult as $name) { ?>
																<option value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($vlQueryInfo['last_vl_sample_type_failure'] == $name['sample_id']) ? "selected='selected'" : "" ?>><?= $name['sample_name']; ?></option>
															<?php } ?>
														</select>
													</div>
												</div>
											</div>
											<p>&nbsp;</p>
											<div class="row">
												<div class="col-md-4">
													<label for="reqClinician" class="col-lg-5 control-label">Request Clinician</label>
													<div class="col-lg-7">
														<select class="form-control ajax-select2" id="reqClinician" name="reqClinician" placeholder="<?= _htmlTranslate("Requesting Clinician"); ?>" title="<?= _htmlTranslate("Enter request clinician"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['request_clinician_name']); ?>">
															<option value="<?= _escapeRequestValue($vlQueryInfo['request_clinician_name']); ?>" selected='selected'> <?php echo $vlQueryInfo['request_clinician_name']; ?></option>
														</select>
													</div>
												</div>
												<div class="col-md-4">
													<label for="reqClinicianPhoneNumber" class="col-lg-5 control-label">Phone Number</label>
													<div class="col-lg-7">
														<input type="text" class="form-control phone-number" id="reqClinicianPhoneNumber" name="reqClinicianPhoneNumber" maxlength="15" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter request clinician phone number"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['request_clinician_phone_number']); ?>" />
													</div>
												</div>
												<div class="col-md-4">
													<label class="col-lg-5 control-label" for="requestDate">Request Date </label>
													<div class="col-lg-7">
														<input type="text" class="form-control date" id="requestDate" name="requestDate" placeholder="<?= _htmlTranslate("Request Date"); ?>" title="<?= _htmlTranslate("Select request date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['test_requested_on']); ?>" />
													</div>
												</div>
											</div>
											<div class="row" style="display:none;">

												<!--<div class="col-md-4">
													<label class="col-lg-5 control-label" for="emailHf">Email for HF </label>
													<div class="col-lg-7">
														<input type="text" class="form-control isEmail" id="emailHf" name="emailHf" placeholder="<?= _htmlTranslate("Email for HF"); ?>" title="<?= _htmlTranslate("Enter email for hf"); ?>" value="<?= _escapeRequestValue($facilityResult[0]['facility_emails']); ?>" />
													</div>
												</div>-->
											</div>
										</div>
									</div>
									<?php if (_isAllowed('/vl/results/vl-test-result.php') && $_SESSION['accessType'] != 'collection-site') { ?>
										<div class="box-header with-border">
											<h3 class="box-title">Laboratory Information</h3>
										</div>
										<div class="box-body labSectionBody">
											<div class="row">
												<!-- <div class="col-md-4">
													<label for="labId" class="col-lg-5 control-label">Lab Name </label>
													<div class="col-lg-7">
														<select name="labId" id="labId" class="select2 form-control labSection" title="<?= _htmlTranslate("Select lab"); ?>" onchange="autoFillFocalDetails();">
															<option value="">-- Select --</option>
															<?php foreach ($lResult as $labName) { ?>
																<option data-focalperson="<?php echo $labName['contact_person']; ?>" data-focalphone="<?php echo $labName['facility_mobile_numbers']; ?>" value="<?= _escapeRequestValue($labName['facility_id']); ?>" <?php echo (isset($vlQueryInfo['lab_id']) && $vlQueryInfo['lab_id'] == $labName['facility_id']) ? 'selected="selected"' : ''; ?>><?= $labName['facility_name']; ?></option>
															<?php } ?>
														</select>
													</div>
												</div> -->
												<div class="col-md-4">
													<label for="vlFocalPerson" class="col-lg-5 control-label">VL Focal Person </label>
													<div class="col-lg-7">
														<select class="form-control ajax-select2" id="vlFocalPerson" name="vlFocalPerson" title="<?= _htmlTranslate("Enter the VL focal person's name"); ?>">
															<option value="<?= _escapeRequestValue($vlQueryInfo['vl_focal_person']); ?>" selected='selected'> <?= ($vlQueryInfo['vl_focal_person']); ?></option>
														</select>
													</div>
												</div>
												<div class="col-md-4">
													<label for="vlFocalPersonPhoneNumber" class="col-lg-5 control-label">VL Focal Person Phone Number</label>
													<div class="col-lg-7">
														<input type="text" class="form-control labSection  phone-number" id="vlFocalPersonPhoneNumber" name="vlFocalPersonPhoneNumber" maxlength="15" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter the VL focal person's phone number"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['vl_focal_person_phone_number']); ?>" />
													</div>
												</div>
											</div>
											<div class="row">
												<div class="col-md-4">
													<label class="col-lg-5 control-label" for="sampleReceivedAtHubOn">Date Sample Received at Hub </label>
													<div class="col-lg-7">
														<input type="text" class="form-control dateTime" id="sampleReceivedAtHubOn" name="sampleReceivedAtHubOn" placeholder="<?= _htmlTranslate("Sample Received at HUB Date"); ?>" title="<?= _htmlTranslate("Select sample received at HUB date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_received_at_hub_datetime']); ?>" />
													</div>
												</div>
												<div class="col-md-4">
													<label class="col-lg-5 control-label" for="sampleReceivedDate">Date Sample Received at Testing Lab </label>
													<div class="col-lg-7">
														<input type="text" class="form-control labSection dateTime" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Sample Received Date"); ?>" title="<?= _htmlTranslate("Select sample received date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_received_at_lab_datetime']); ?>" />
													</div>
												</div>
												<div class="col-md-4">
													<label class="col-lg-5 control-label" for="sampleTestingDateAtLab">Sample Testing Date </label>
													<div class="col-lg-7">
														<input type="text" class="form-control dateTime result-fields labSection <?php echo ($vlQueryInfo['is_sample_rejected'] == 'no') ? 'isRequired' : ''; ?>" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? ' disabled="disabled" ' : ''; ?> id="sampleTestingDateAtLab" name="sampleTestingDateAtLab" placeholder="<?= _htmlTranslate("Sample Testing Date"); ?>" title="<?= _htmlTranslate("Select sample testing date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_tested_datetime']); ?>" onchange="checkSampleTestingDate();" />
													</div>
												</div>

											</div>
											<div class="row">
												<div class="col-md-4">
													<label for="testingPlatform" class="col-lg-5 control-label">VL Testing Platform </label>
													<div class="col-lg-7">
														<select name="testingPlatform" id="testingPlatform" class="form-control result-optional labSection" title="<?= _htmlTranslate("Select VL Testing Platform"); ?>">
															<option value="">-- Select --</option>
															<?php foreach ($importResult as $mName) { ?>
																<option value="<?= _escapeRequestValue($mName['machine_name'] . '##' . $mName['lower_limit'] . '##' . $mName['higher_limit'] . '##' . $mName['instrument_id']); ?>" <?php echo ($vlQueryInfo['vl_test_platform'] == $mName['machine_name']) ? 'selected="selected"' : ''; ?>><?php echo $mName['machine_name']; ?><?php echo (($mName['status'] ?? '') !== 'active') ? ' (' . _translate('Inactive') . ')' : ''; ?></option>
															<?php } ?>
														</select>
													</div>
												</div>
												<div class="col-md-4">
													<label class="col-lg-5 control-label" for="isSampleRejected">Is Sample Rejected? <span class="mandatory result-span mandatory"></span></label>
													<div class="col-lg-7">
														<select name="isSampleRejected" id="isSampleRejected" class="form-control labSection" title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
															<option value="">-- Select --</option>
															<option value="yes" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'selected="selected"' : ''; ?>>Yes</option>
															<option value="no" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'no') ? 'selected="selected"' : ''; ?>>No</option>
														</select>
													</div>
												</div>
											</div>
											<div class="row">
												<div class="col-md-4 rejectionReason" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? '' : 'none'; ?>;">
													<label class="col-lg-5 control-label" for="rejectionReason">Rejection Reason <span class="mandatory result-span mandatory"></span></label>
													<div class="col-lg-7">
														<select name="rejectionReason" id="rejectionReason" class="form-control labSection" title="<?= _htmlTranslate("Select reason"); ?>" onchange="checkRejectionReason();">
															<option value="">-- Select --</option>
															<?php foreach ($rejectionTypeResult as $type) { ?>
																<optgroup label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
																	<?php
																	foreach ($rejectionResult as $reject) {
																		if ($type['rejection_type'] == $reject['rejection_type']) { ?>
																			<option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($vlQueryInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>><?= $reject['rejection_reason_name']; ?></option>
																	<?php }
																	} ?>
																</optgroup>
															<?php }
															if ($general->isLISInstance() === false) {  ?>
																<option value="other">Other (Please Specify) </option>
															<?php } ?>
														</select>
														<input type="text" class="form-control newRejectionReason" name="newRejectionReason" id="newRejectionReason" placeholder="<?= _htmlTranslate("Rejection Reason"); ?>" title="<?= _htmlTranslate("Enter rejection reason"); ?>" style="width:100%;display:none;margin-top:2px;">
													</div>
												</div>
												<div class="col-md-4 rejectionReason" style="display:none;">
													<label class="col-lg-5 control-label labels" for="correctiveAction">Recommended Corrective Action </label>
													<div class="col-lg-7">
														<select name="correctiveAction" id="correctiveAction" class="form-control" title="<?= _htmlTranslate("Select the recommended corrective action"); ?>">
															<option value="">-- Select --</option>
															<?php foreach ($correctiveActions as $action) {
															?>
																<option value="<?= _escapeRequestValue($action['recommended_corrective_action_id']); ?>" <?php echo ($vlQueryInfo['recommended_corrective_action'] == $action['recommended_corrective_action_id']) ? 'selected="selected"' : ''; ?>><?= $action['recommended_corrective_action_name']; ?></option>
															<?php }
															?>
														</select>
													</div>
												</div>
												<div class="col-md-4 rejectionReason" style="margin-top: 10px;display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? '' : 'none'; ?>;">
													<label class="col-lg-5 control-label" for="rejectionDate">Rejection Date </label>
													<div class="col-lg-7">
														<input value="<?php echo DateUtility::humanReadableDateFormat($vlQueryInfo['rejection_on']); ?>" class="form-control date rejection-date" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>" title="<?= _htmlTranslate("Select Sample Rejection Date"); ?>" />
													</div>
												</div>
											</div>
											<div class="col-md-4 hivDetection" style="<?php echo (($isGeneXpert === false) || ($isGeneXpert && $vlQueryInfo['is_sample_rejected'] === 'yes')) ? 'display: none;' : ''; ?>">
												<label for="hivDetection" class="col-lg-5 control-label">HIV Detection </label>
												<div class="col-lg-7">
													<select name="hivDetection" id="hivDetection" class="form-control hivDetection labSection" title="<?= _htmlTranslate("Select HIV detection"); ?>">
														<option value="">-- Select --</option>
														<option value="HIV-1 Detected" <?php echo (isset($vlQueryInfo['result_value_hiv_detection']) && $vlQueryInfo['result_value_hiv_detection'] == 'HIV-1 Detected') ? 'selected="selected"' : ''; ?>>HIV-1 Detected</option>
														<option value="HIV-1 Not Detected" <?php echo (isset($vlQueryInfo['result_value_hiv_detection']) && $vlQueryInfo['result_value_hiv_detection'] == 'HIV-1 Not Detected') ? 'selected="selected"' : ''; ?>>HIV-1 Not Detected</option>
													</select>
												</div>
											</div>
											<?php if (empty($vlQueryInfo['is_sample_rejected']) || $vlQueryInfo['is_sample_rejected'] != 'yes') { ?>
										</div>
										<div class="row">
										<?php } ?>
										<div class="col-md-4 vlResult" style="margin-top: 10px;display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'none' : 'block'; ?>;">
											<label class="col-lg-5 control-label" for="vlResult">Viral Load Result (copies/mL) </label>
											<div class="col-lg-7 resultInputContainer">
												<input list="possibleVlResults" class="form-control result-fields labSection" id="vlResult" data-has-saved-result="<?= trim((string) ($vlQueryInfo['result'] ?? '')) !== '' ? 'yes' : 'no'; ?>" name="vlResult" placeholder="<?= _htmlTranslate("Select or Type VL Result"); ?>" title="<?= _htmlTranslate("Enter viral load result"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result']); ?>" onchange="calculateLogValue(this)">
												<datalist id="possibleVlResults" title="<?= _htmlTranslate("Enter viral load result"); ?>">

												</datalist>
											</div>
										</div>
										<div class="col-md-4 vlLog" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'none' : 'block'; ?>;">
											<label class="col-lg-5 control-label" for="vlLog">Viral Load (Log) </label>
											<div class="col-lg-7">
												<input type="text" class="form-control labSection" id="vlLog" name="vlLog" placeholder="<?= _htmlTranslate("Viral Load (Log)"); ?>" title="<?= _htmlTranslate("Enter viral load in log"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result_value_log']); ?>" <?php echo ($vlQueryInfo['result'] == 'Target Not Detected' || $vlQueryInfo['result'] == 'Below Detection Level') ? 'readonly="readonly"' : ''; ?> style="width:100%;" onchange="calculateLogValue(this);" />
											</div>
										</div>
										<?php if (count($reasonForFailure) > 0) { ?>
											<div class="col-md-4 labSection" style="<?php echo (!isset($vlQueryInfo['result']) || $vlQueryInfo['result'] == 'Failed') ? '' : 'display: none;'; ?>">
												<label class="col-lg-5 control-label" for="reasonForFailure">Reason for Failure </label>
												<div class="col-lg-7">
													<select name="reasonForFailure" id="reasonForFailure" class="form-control vlResult" title="<?= _htmlTranslate("Select reason for failure"); ?>" style="width: 100%;">
														<?= $general->generateSelectOptions($reasonForFailure, $vlQueryInfo['reason_for_failure'], '-- Select --'); ?>
													</select>
												</div>
											</div>
										<?php } ?>

										</div>
										<div class="row">
											<div class="col-md-4" style="margin-top: 10px;">
												<label class="col-lg-5 control-label" for="reviewedBy">Reviewed By <span class="review-approve-span  mandatory" style="display: <?php echo ($vlQueryInfo['is_sample_rejected'] != '') ? 'inline' : 'none'; ?>;">*</span></label>
												<div class="col-lg-7">
													<select name="reviewedBy" id="reviewedBy" class="select2 form-control" title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
														<?= $general->generateSelectOptions($userInfo, $vlQueryInfo['result_reviewed_by'], '-- Select --'); ?>
													</select>
												</div>
											</div>
											<div class="col-md-4">
												<label class="col-lg-5 control-label" for="reviewedOn">Reviewed On <span class="review-approve-span  mandatory" style="display: <?php echo ($vlQueryInfo['is_sample_rejected'] != '') ? 'inline' : 'none'; ?>;">*</span></label>
												<div class="col-lg-7">
													<input type="text" value="<?= _escapeRequestValue($vlQueryInfo['result_reviewed_datetime']); ?>" name="reviewedOn" id="reviewedOn" class="dateTime form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>" title="<?= _htmlTranslate("Enter the Reviewed on"); ?>" />
												</div>
											</div>
											<div class="col-md-4">
												<label class="col-lg-5 control-label" for="testedBy">Tested By </label>
												<div class="col-lg-7">
													<select name="testedBy" id="testedBy" class="select2 form-control" title="<?= _htmlTranslate("Select approved by"); ?>">
														<?= $general->generateSelectOptions($userInfo, $vlQueryInfo['tested_by'], '-- Select --'); ?>
													</select>
												</div>
											</div>
											<?php
											$styleStatus = '';
											if ((($_SESSION['accessType'] == 'collection-site') && $vlQueryInfo['result_status'] == SAMPLE_STATUS\RECEIVED_AT_CLINIC) || ($sCode != '')) {
												$styleStatus = "display:none"; ?>
												<input type="hidden" name="status" value="<?= _escapeRequestValue($vlQueryInfo['result_status']); ?>" />
											<?php
											} ?>

										</div>
										<div class="row">
											<div class="col-md-4" style="margin-top: 10px;">
												<label class="col-lg-5 control-label" for="approvedBy">Approved By <span class="review-approve-span" style="display: <?php echo ($vlQueryInfo['is_sample_rejected'] != '') ? 'block' : 'none'; ?>;">*</span></label>
												<div class="col-lg-7">
													<select name="approvedBy" id="approvedBy" class="form-control labSection" title="<?= _htmlTranslate("Select approved by"); ?>">
														<?= $general->generateSelectOptions($userInfo, $vlQueryInfo['result_approved_by'], '-- Select --'); ?>
													</select>
												</div>
											</div>
											<div class="col-md-4">
												<label class="col-lg-5 control-label" for="approvedOnDateTime">Approved On <span class="review-approve-span" style="display: <?php echo ($vlQueryInfo['is_sample_rejected'] != '') ? 'block' : 'none'; ?>;">*</span></label>
												<div class="col-lg-7">
													<input type="text" value="<?= _escapeRequestValue($vlQueryInfo['result_approved_datetime']); ?>" class="form-control dateTime" id="approvedOnDateTime" name="approvedOnDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" style="width:100%;" />
												</div>
											</div>
										</div>
										<div class="row">
											<div class="col-md-4" style="margin-top: 10px;">
												<label class="col-lg-5 control-label" for="resultDispatchedOn">Date Results Dispatched </label>
												<div class="col-lg-7">
													<input type="text" class="form-control labSection dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate("Result Dispatched Date"); ?>" title="<?= _htmlTranslate("Select result dispatched date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result_dispatched_datetime']); ?>" />
												</div>
											</div>
											<div class="col-md-6">
												<label class="col-lg-5 control-label" for="labComments">Lab Tech. Comments </label>
												<div class="col-lg-7">
													<textarea class="form-control labSection" name="labComments" id="labComments" placeholder="<?= _htmlTranslate("Lab comments"); ?>" style="width:100%"><?php echo trim((string) $vlQueryInfo['lab_tech_comments']); ?></textarea>
												</div>
											</div>
											<div class="col-md-6 reasonForResultChanges" style="display:none;">
												<label class="col-lg-6 control-label" for="reasonForResultChanges">Reason For Changes in Result<span class="mandatory">*</span></label>
												<div class="col-lg-6">
													<textarea class="form-control" name="reasonForResultChanges" id="reasonForResultChanges" placeholder="<?= _htmlTranslate("Enter Reason For Result Changes"); ?>" title="<?= _htmlTranslate("Enter reason for result changes"); ?>" style="width:100%;"></textarea>
												</div>
											</div>
										</div>
								</div>
							<?php } ?>
							</div>
						</div>
						<div class="box-footer">
							<input type="hidden" name="revised" id="revised" value="no" />
							<input type="hidden" name="vlSampleId" id="vlSampleId" value="<?= _escapeRequestValue($vlQueryInfo['vl_sample_id']); ?>" />
							<input type="hidden" name="isRemoteSample" value="<?= _escapeRequestValue($vlQueryInfo['remote_sample']); ?>" />
							<input type="hidden" name="reasonForResultChangesHistory" id="reasonForResultChangesHistory" value="<?php echo base64_encode((string) $vlQueryInfo['reason_for_result_changes']); ?>" />
							<input type="hidden" name="oldStatus" value="<?= _escapeRequestValue($vlQueryInfo['result_status']); ?>" />
							<input type="hidden" name="countryFormId" id="countryFormId" value="<?= _escapeRequestValue($arr['vl_form']); ?>" />
							<button type="button" class="btn btn-primary" onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></button>&nbsp;
							<a href="/vl/requests/vl-requests.php" class="btn btn-default"> <?= _htmlTranslate("Cancel"); ?></a>
						</div>
				</form>
			</div>
	</section>
</div>

<script type="text/javascript" src="<?= _asset('/assets/js/datalist-css.min.js') ?>"></script>
<script type="text/javascript">
	let provinceName = true;
	let facilityName = true;

	let __clone = null;
	let reason = null;
	let resultValue = null;

	function checkIndicationForTreatmentValue() {
		var treatmentIndication = $("#treatmentIndication").val();
		if (treatmentIndication == 'Other') {
			$(".newTreatmentIndication").show();
			$("#newTreatmentIndication").addClass("isRequired");
			$("#newTreatmentIndication").focus();
		} else {
			$(".newTreatmentIndication").hide();
			$("#newTreatmentIndication").removeClass("isRequired");
			$('#newTreatmentIndication').val("");
		}
	}
	$(document).ready(function() {
		$("#lineOfTreatment").on('change', function() {
			if ($(this).val() == '1') {
				$("#lineOfTreatmentFailureAssessed").val('N/A');
				$("#regimenInitiatedOn").val($("#dateOfArtInitiation").val());
			};
		});
		hivDetectionChange();
		checkIndicationForTreatmentValue();
		$('#activeTB').on('change', function() {
			if ($(this).val() == 'yes') {
				$('.tbPhaseBox').show();
			} else {
				$('.tbPhaseBox').hide();
			}
		});

		$('#activeTB').on('change', function() {
			if ($(this).val() == 'yes') {
				$('.tbPhaseBox').show();
				$('#tbPhase').addClass('isRequired');

			} else {
				$('#tbPhase').val("");
				$('.tbPhaseBox').hide();
				$('#tbPhase').removeClass('isRequired');
			}

		});


		$('#activeTB').trigger('change');
		$("#labId,#facilityId,#sampleCollectionDate").on('change', function() {

			if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleDispatchedDate").val() == "") {
				$('#sampleDispatchedDate').val($('#sampleCollectionDate').val());
			}
			if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleReceivedDate").val() == "") {
				$('#sampleReceivedDate').val($('#sampleCollectionDate').val());
				$('#sampleReceivedAtHubOn').val($('#sampleCollectionDate').val());
			}
			if ($("#labId").val() != "") {
				$.post("/includes/get-sample-type.php", {
						facilityId: $('#labId').val(),
						testType: 'vl',
						sampleId: '<?php echo _jsStringEscape($vlQueryInfo['specimen_type']); ?>'
					},
					function(data) {
						if (data != "") {
							$("#specimenType").html(data);
						}
					});
			}
		});

		autoFillFocalDetails();
		$('#facilityId').select2({
			width: '100%',
			placeholder: "Select Clinic/Health Center"
		});
		$('#labId').select2({
			width: '100%',
			placeholder: "Select Testing Lab"
		});
		$('#reviewedBy').select2({
			width: '100%',
			placeholder: "Select Reviewed By"
		});
		$('#testedBy').select2({
			width: '100%',
			placeholder: "Select Tested By"
		});

		$('#approvedBy').select2({
			width: '100%',
			placeholder: "Select Approved By"
		});
		$('#facilityId').select2({
			placeholder: "Select Clinic/Health Center"
		});
		$('#district').select2({
			placeholder: "District"
		});
		$('#province').select2({
			placeholder: "Province"
		});
		$('#artRegimen').select2({
			placeholder: "Select ART Regimen"
		});
		//getAge();

		getfacilityProvinceDetails($("#facilityId").val());




		setTimeout(function() {
			$("#vlResult").trigger('change');
			$("#hivDetection, #isSampleRejected").trigger('change');
			// just triggering sample collection date is enough,
			// it will automatically do everything that labId and facilityId changes will do
			//$("#sampleCollectionDate").trigger('change');
			__clone = $(".labSectionBody").clone();
			reason = ($("#reasonForResultChanges").length) ? $("#reasonForResultChanges").val() : '';
			resultValue = $("#vlResult").val();

			$(".labSection").on("change", function() {
				if ($.trim(resultValue) != '') {
					if ($(".labSection").serialize() === $(__clone).serialize()) {
						$(".reasonForResultChanges").css("display", "none");
						$("#reasonForResultChanges").removeClass("isRequired");
					} else {
						$(".reasonForResultChanges").css("display", "block");
						$("#reasonForResultChanges").addClass("isRequired");
					}
				}
			});

		}, 500);

		checkPatientReceivesms('<?php echo _jsStringEscape($vlQueryInfo['consent_to_receive_sms']); ?>');

		$("#reqClinician").select2({
			placeholder: "Enter Requesting Clinician Name",
			minimumInputLength: 0,
			width: '100%',
			allowClear: true,
			id: function(bond) {
				return bond._id;
			},
			ajax: {
				placeholder: "Type one or more character to search",
				url: "/includes/get-data-list.php",
				dataType: 'json',
				delay: 250,
				data: function(params) {
					return {
						fieldName: 'request_clinician_name',
						tableName: 'form_vl',
						q: params.term, // search term
						page: params.page
					};
				},
				processResults: function(data, params) {
					params.page = params.page || 1;
					return {
						results: data.result,
						pagination: {
							more: (params.page * 30) < data.total_count
						}
					};
				},
				//cache: true
			},
			escapeMarkup: function(markup) {
				return select2Text(markup);
			}
		});

		$("#reqClinician").change(function() {
			$.blockUI();
			var search = $(this).val();
			if ($.trim(search) != '') {
				$.get("/includes/get-data-list.php", {
						fieldName: 'request_clinician_name',
						tableName: 'form_vl',
						returnField: 'request_clinician_phone_number',
						limit: 1,
						q: search,
					},
					function(data) {
						if (data != "") {
							$("#reqClinicianPhoneNumber").val(data);
						}
					});
			}
			$.unblockUI();
		});

		$("#vlFocalPerson").select2({
			placeholder: "Enter Request Focal name",
			minimumInputLength: 0,
			width: '100%',
			allowClear: true,
			id: function(bond) {
				return bond._id;
			},
			ajax: {
				placeholder: "Type one or more character to search",
				url: "/includes/get-data-list.php",
				dataType: 'json',
				delay: 250,
				data: function(params) {
					return {
						fieldName: 'vl_focal_person',
						tableName: 'form_vl',
						q: params.term, // search term
						page: params.page
					};
				},
				processResults: function(data, params) {
					params.page = params.page || 1;
					return {
						results: data.result,
						pagination: {
							more: (params.page * 30) < data.total_count
						}
					};
				},
				//cache: true
			},
			escapeMarkup: function(markup) {
				return select2Text(markup);
			}
		});

		$("#vlFocalPerson").change(function() {
			$.blockUI();
			var search = $(this).val();
			if ($.trim(search) != '') {
				$.get("/includes/get-data-list.php", {
						fieldName: 'vl_focal_person',
						tableName: 'form_vl',
						returnField: 'vl_focal_person_phone_number',
						limit: 1,
						q: search,
					},
					function(data) {
						if (data != "") {
							$("#vlFocalPersonPhoneNumber").val(data);
						}
					});
			}
			$.unblockUI();
		});

		$('#vlResult').on('change', function() {
			if ($(this).val().trim().toLowerCase() == 'failed' || $(this).val().trim().toLowerCase() == 'error') {
				if ($(this).val().trim().toLowerCase() == 'failed') {
					$('.reasonForFailure').show();
					$('#reasonForFailure').addClass('isRequired');
				}
				$('#vlLog, .hivDetection').attr('readonly', true);
			} else {
				$('.reasonForFailure').hide();
				$('#reasonForFailure').removeClass('isRequired');
				$('#vlLog, .hivDetection').attr('readonly', false);
			}
		});

	});



	function showTesting(chosenClass) {
		$(".viralTestData").val('');
		$(".hideTestData").hide();
		$("." + chosenClass).show();
		getVlResults(null, chosenClass + 'PossibleVlResults', chosenClass + 'VlValue');
	}

	function getProvinceDistricts(obj) {
		$.blockUI();
		var cName = $("#facilityId").val();
		var pName = $("#province").val();
		if (pName != '' && provinceName && facilityName) {
			facilityName = false;
		}
		if ($.trim(pName) != '') {
			//if (provinceName) {
			$.post("/includes/site-information-dropdown-options.php", {
					pName: pName,
					testType: 'vl'
				},
				function(data) {
					if (data != "") {
						details = data.split("###");
						$("#facilityId").html(details[0]);
						$("#district").html(details[1]);
						$("#facilityCode").val('');
						$(".facilityDetails").hide();
						$(".facilityEmails").html('');
						$(".facilityMobileNumbers").html('');
						$(".facilityContactPerson").html('');
					}
				});
			//}
		} else if (pName == '' && cName == '') {
			provinceName = true;
			facilityName = true;
			$("#province").html("<?php echo _jsStringEscape($province); ?>");
			$("#facilityId").html("<option data-code='' data-emails='' data-mobile-nos='' data-contact-person='' value=''> -- Select -- </option>");
		}
		$.unblockUI();
	}

	function getFacilities(obj) {
		$.blockUI();
		var dName = $("#district").val();
		var cName = $("#facilityId").val();
		if (dName != '') {
			$.post("/includes/site-information-dropdown-options.php", {
					dName: dName,
					cliName: cName,
					testType: 'vl'
				},
				function(data) {
					if (data != "") {
						details = data.split("###");
						$("#facilityId").html(details[0]);
						//$("#labId").html(details[1]);
						$(".facilityDetails").hide();
						$(".facilityEmails").html('');
						$(".facilityMobileNumbers").html('');
						$(".facilityContactPerson").html('');
					}
				});
		}
		$.unblockUI();
	}

	function getfacilityProvinceDetails(obj) {
		$.blockUI();
		//check facility name
		var cName = $("#facilityId").val();
		var pName = $("#province").val();
		if (cName != '' && provinceName && facilityName) {
			provinceName = false;
		}
		if (cName != '' && facilityName) {
			$.post("/includes/site-information-dropdown-options.php", {
					cName: cName,
					testType: 'vl'
				},
				function(data) {
					if (data != "") {
						details = data.split("###");
						$("#province").html(details[0]);
						$("#district").html(details[1]);
						$("#clinicianName").val(details[2]);
					}
				});
		} else if (pName == '' && cName == '') {
			provinceName = true;
			facilityName = true;
			$("#province").html("<?php echo _jsStringEscape($province); ?>");
			$("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
		}
		$.unblockUI();
	}

	function fillFacilityDetails(obj) {
		getfacilityProvinceDetails(obj)
		$("#facilityCode").val($('#facilityId').find(':selected').data('code'));
		var femails = $('#facilityId').find(':selected').data('emails');
		var fmobilenos = $('#facilityId').find(':selected').data('mobile-nos');
		var fContactPerson = $('#facilityId').find(':selected').data('contact-person');
		if ($.trim(femails) != '' || $.trim(fmobilenos) != '' || fContactPerson != '') {
			$(".facilityDetails").show();
		} else {
			$(".facilityDetails").hide();
		}
		($.trim(femails) != '') ? $(".femails").show(): $(".femails").hide();
		($.trim(femails) != '') ? $(".facilityEmails").html(femails): $(".facilityEmails").html('');
		($.trim(fmobilenos) != '') ? $(".fmobileNumbers").show(): $(".fmobileNumbers").hide();
		($.trim(fmobilenos) != '') ? $(".facilityMobileNumbers").html(fmobilenos): $(".facilityMobileNumbers").html('');
		($.trim(fContactPerson) != '') ? $(".fContactPerson").show(): $(".fContactPerson").hide();
		($.trim(fContactPerson) != '') ? $(".facilityContactPerson").html(fContactPerson): $(".facilityContactPerson").html('');
	}
	$("input:radio[name=gender]").click(function() {
		if ($(this).val() == 'male' || $(this).val() == 'unreported') {
			$('.femaleSection').hide();
			$('input[name="breastfeeding"]').prop('checked', false);
			$('input[name="patientPregnant"]').prop('checked', false);
		} else if ($(this).val() == 'female') {
			$('.femaleSection').show();
		}
	});
	$("#sampleTestingDateAtLab").change(function() {
		if ($(this).val() != "") {
			$(".result-fields").attr("disabled", false);
			$(".result-fields").addClass("isRequired");
			$(".result-span").show();
			$('.vlResult').css('display', 'block');
			$('.vlLog').css('display', 'block');
			$('.rejectionReason').hide();
			$('#rejectionReason').removeClass('isRequired');
			$('#rejectionDate').removeClass('isRequired');
			$('#rejectionReason').val('');
			$(".review-approve-span").hide();
			$("#hivDetection, #isSampleRejected").trigger('change');
		}
	});
	$("#isSampleRejected").on("change", function() {

		hivDetectionChange();


		if ($(this).val() == 'yes') {
			$('.rejectionReason').show();
			$('.vlResult, .hivDetection').css('display', 'none');
			$('.vlLog').css('display', 'none');
			$("#sampleTestingDateAtLab, #vlResult, .hivDetection").val("");
			$(".result-fields").val("");
			$(".result-fields").attr("disabled", true);
			$(".result-fields").removeClass("isRequired");
			$(".result-span").hide();
			$(".review-approve-span").show();
			$('#rejectionReason').addClass('isRequired');
			$('#rejectionDate').addClass('isRequired');
			$('#reviewedBy').addClass('isRequired');
			$('#reviewedOn').addClass('isRequired');
			$('#approvedBy').addClass('isRequired');
			$('#approvedOnDateTime').addClass('isRequired');
			$(".result-optional").removeClass("isRequired");
			$("#reasonForFailure").removeClass('isRequired');
		} else if ($(this).val() == 'no') {
			$(".result-fields").attr("disabled", false);
			$(".result-fields").addClass("isRequired");
			$(".result-span").show();
			$(".review-approve-span").show();
			$('.vlResult,.vlLog').css('display', 'block');
			$('.rejectionReason').hide();
			$('#rejectionReason').removeClass('isRequired');
			$('#rejectionDate').removeClass('isRequired');
			$('#rejectionReason').val('');
			$('#reviewedBy').addClass('isRequired');
			$('#reviewedOn').addClass('isRequired');
			$('#approvedBy').addClass('isRequired');
			$('#approvedOnDateTime').addClass('isRequired');
			//$(".hivDetection").trigger("change");
		} else {
			$(".result-fields").attr("disabled", false);
			$(".result-fields").removeClass("isRequired");
			$(".result-optional").removeClass("isRequired");
			$(".result-span").show();
			$('.vlResult,.vlLog').css('display', 'block');
			$('.rejectionReason').hide();
			$(".result-span").hide();
			$(".review-approve-span").hide();
			$('#rejectionReason').removeClass('isRequired');
			$('#rejectionDate').removeClass('isRequired');
			$('#rejectionReason').val('');
			$('#reviewedBy').removeClass('isRequired');
			$('#reviewedOn').removeClass('isRequired');
			$('#approvedBy').removeClass('isRequired');
			$('#approvedOnDateTime').removeClass('isRequired');
			//$(".hivDetection").trigger("change");
		}
	});

	$('#hivDetection').on("change", function() {
		if (this.value == null || this.value == '' || this.value == undefined) {
			return false;
		} else if (this.value === 'HIV-1 Not Detected') {
			$("#isSampleRejected").val("no");
			$('#vlResult').attr('disabled', false);
			$('#vlLog').attr('disabled', false);
			$("#vlResult,#vlLog").val('');
			$(".vlResult, .vlLog").hide();
			$("#reasonForFailure").removeClass('isRequired');
			$('#vlResult').removeClass('isRequired');
		} else if (this.value === 'HIV-1 Detected') {
			$("#isSampleRejected").val("no");
			$(".vlResult, .vlLog").show();
			$("#isSampleRejected").trigger("change");
			$('#vlResult').addClass('isRequired');
		}
	});

	$('#testingPlatform').on("change", function() {
		$(".vlResult, .vlLog").show();
		//$('#vlResult, #isSampleRejected').addClass('isRequired');
		$("#isSampleRejected").val("");
		//$("#isSampleRejected").trigger("change");
		hivDetectionChange();
	});

    // A disabled input is not submitted. Disable the result box only while it is empty and
    // never held a saved result, so a result cleared on purpose is still saved as cleared.
    function disableEmptyVlResult() {
        var vlResultBox = $("#vlResult");
        var isEmpty = (vlResultBox.val() || '').trim() === '';
        vlResultBox.attr("disabled", isEmpty && vlResultBox.attr("data-has-saved-result") !== "yes");
    }

	function hivDetectionChange() {

		var text = $('#testingPlatform').val();
		if (!text) {
            disableEmptyVlResult();
			return;
		}
		var str1 = text.split("##");
		var str = str1[0];
		if ((text == 'GeneXpert' || str.toLowerCase() == 'genexpert') && $('#isSampleRejected').val() != 'yes') {
			$('.hivDetection').prop('disabled', false);
			$('.hivDetection').show();
		} else {
			$('.hivDetection').hide();
			$("#hivDetection").val("");
		}

		//Get VL results by platform id
		var platformId = str1[3];
		$("#possibleVlResults").html('');
		$.post("/vl/requests/get-vl-results.php", {
				instrumentId: platformId,
			},
			function(data) {
				// alert(data);
				$("#vlResult").attr("disabled", false);
				if (data != "") {
					$("#possibleVlResults").html(data);
				}
			});
	}

	function checkRejectionReason() {
		var rejectionReason = $("#rejectionReason").val();
		if (rejectionReason == "other") {
			$("#newRejectionReason").show();
			$("#newRejectionReason").addClass("isRequired");
		} else {
			$("#newRejectionReason").hide();
			$("#newRejectionReason").removeClass("isRequired");
			$('#newRejectionReason').val("");
		}
	}

	function validateNow() {

		clearDatePlaceholderValues('input.date, input.dateTime');

		flag = deforayValidator.init({
			formId: 'vlRequestFormRwd'
		});

		/* $('.isRequired').each(function() {
			($(this).val() == '') ? $(this).css('background-color', '#FFFF99'): $(this).css('background-color', '#FFFFFF')
		}); */
		if (flag) {
			$.blockUI();
			document.getElementById('vlRequestFormRwd').submit();
		}
	}

	function checkPatientReceivesms(val) {
		if (val == 'yes') {
			$('#patientPhoneNumber').addClass('isRequired');
		} else {
			$('#patientPhoneNumber').removeClass('isRequired');
		}
	}

	function autoFillFocalDetails() {
		// labId = $("#labId").val();
		// if ($.trim(labId) != '') {
		// 	$("#vlFocalPerson").val($('#labId option:selected').attr('data-focalperson')).trigger('change');
		// 	$("#vlFocalPersonPhoneNumber").val($('#labId option:selected').attr('data-focalphone'));
		// }
	}

	function getVlResults(testingPlatformId, datalistId, vlResultId) {

		let platformId = null;
		if (testingPlatformId) {
			const testingVal = $('#' + testingPlatformId).val();
			if (testingVal != "") {
				let str1 = testingVal.split("##")
				platformId = str1[3];
			}
		}
		if (platformId) {
			$("#" + vlResultId).attr("disabled", false);
		}
		$("#" + datalistId).html('');
		$.post("/vl/requests/get-vl-results.php", {
				instrumentId: platformId,
			},
			function(data) {
				// alert(data);
				if (data != "") {
					$("#" + datalistId).html(data);
				}
			});
	}

	function calculateLogValue(obj) {
		if (obj.id == "vlResult") {
			absValue = $("#vlResult").val();
			absValue = Number.parseFloat(absValue).toFixed();
			if (absValue != '' && absValue != 0 && !isNaN(absValue)) {
				//$("#vlResult").val(absValue);
				$("#vlLog").val(Math.round(Math.log10(absValue) * 100) / 100);
			} else {
				$("#vlLog").val('');
			}
		}
		if (obj.id == "vlLog") {
            // The log is the same result in another unit. The result box it fills has to be
            // sent with it, or the entry is lost when that box was disabled.
            $("#vlResult").attr("disabled", false);
			logValue = $("#vlLog").val();
            // Same bound as VlService::MAX_PLAUSIBLE_VL_LOG: a larger log is a typo, not a result.
			if (logValue != '' && !isNaN(logValue) && logValue > 0 && logValue <= 10) {
				var absVal = Math.round(Math.pow(10, logValue) * 100) / 100;
				if (absVal != 'Infinity' && !isNaN(absVal)) {
					$("#vlResult").val(Math.round(Math.pow(10, logValue) * 100) / 100);
				}
			} else {
				$("#vlResult").val('');
			}
		}
	}
</script>