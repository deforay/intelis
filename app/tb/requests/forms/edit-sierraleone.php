<style>
	.followUp {
		display: inline-flex;
		list-style: none;
		padding: 0px;
		margin: 5px;
	}

	.followUp li {
		margin-right: 5px;
	}
</style>
<?php
// imported in tb-add-request.php based on country in global config

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TbService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// Nationality
$nationalityQry = "SELECT * FROM `r_countries` ORDER BY `iso_name` ASC";
$nationalityResult = $db->query($nationalityQry);

foreach ($nationalityResult as $nrow) {
	$nationalityList[$nrow['id']] = ($nrow['iso_name']) . ' (' . $nrow['iso3'] . ')';
}


/** @var TbService $tbService */
$tbService = ContainerRegistry::get(TbService::class);
$tbXPertResults = $tbService->getTbResults('x-pert');
$tbLamResults = $tbService->getTbResults('lam');
$tbCultureResults = $tbService->getTbResults('culture');
$tbIdentificationResults = $tbService->getTbResults('identification');
$tbdrugMGITResults = $tbService->getTbResults('drugMGIT');
$tbdrugLPAResults = $tbService->getTbResults('drugLPA');

$specimenTypeResult = $tbService->getTbSampleTypes();
$tbReasonsForTesting = $tbService->getTbReasonsForTesting();
// To get the reason details value

$rKey = '';
$sKey = '';
$sFormat = '';

if ($_SESSION['accessType'] == 'collection-site') {
	$sampleCodeKey = 'remote_sample_code_key';
	$sampleCode = 'remote_sample_code';
	if (!empty($tbInfo['remote_sample']) && $tbInfo['remote_sample'] == 'yes') {
		$sampleCode = 'remote_sample_code';
	} else {
		$sampleCode = 'sample_code';
	}
	$rKey = 'R';
} else {
	$sampleCodeKey = 'sample_code_key';
	$sampleCode = 'sample_code';
	$rKey = '';
}
$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $tbInfo['facility_id'], '-- Select --');

$microscope = ["No AFB" => "No AFB", "1+" => "1+", "2+" => "2+", "3+" => "3+"];

$typeOfPatient = $tbInfo['patient_type'] ?? '';
$reasonForTbTest = json_decode((string) $tbInfo['reason_for_tb_test']);
$testTypeRequested = JsonUtility::isJSON($tbInfo['tests_requested']) ? json_decode($tbInfo['tests_requested']) : [];
$diagnosis = (array) $reasonForTbTest->elaboration->diagnosis;
$followup = (array) $reasonForTbTest->elaboration->followup;

// Platforms the lab does not have stay hidden.
$labPlatforms = $facilitiesService->getTbPlatforms((int) ($tbInfo['lab_id'] ?? 0));
//Recommended corrective actions
$condition = "status ='active' AND test_type='tb'";
$correctiveActions = $general->fetchDataFromTable('r_recommended_corrective_actions', $condition);


?>
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("TB LABORATORY TEST REQUEST FORM"); ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
			<li class="active"><?= _htmlTranslate("Edit Request"); ?></li>
		</ol>
	</section>
	<!-- Main content -->
	<section class="content">
		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
					<?= _translate("indicates required fields"); ?> &nbsp;</div>
			</div>
			<!-- /.box-header -->
			<div class="box-body">
				<!-- form start -->
				<form class="form-horizontal" method="post" name="editTbRequestForm" id="editTbRequestForm"
					autocomplete="off" action="tb-edit-request-helper.php">
					<div class="box-body">
						<div class="box box-default">
							<div class="box-body">
								<div class="box-header with-border sectionHeader">
									<h3 class="box-title">TESTING LAB INFORMATION</h3>
								</div>
								<div class="box-header with-border">
									<h3 class="box-title" style="font-size:1em;">To be filled by requesting
										Clinician/Nurse</h3>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<?php if ($_SESSION['accessType'] == 'collection-site') { ?>
											<th scope="row" style="width: 16.6%;"><label class="label-control"
													for="sampleCode">Sample ID </label></th>
											<td style="width: 16.6%;">
												<span id="sampleCodeInText"
													style="width:100%;border-bottom:1px solid #333;"><?php echo (isset($tbInfo['remote_sample_code']) && $tbInfo['remote_sample_code'] != "") ? $tbInfo['remote_sample_code'] : $tbInfo['sample_code']; ?></span>
												<input type="hidden" id="sampleCode" name="sampleCode" />
											</td>
										<?php } else { ?>
											<th scope="row" style="width: 14%;"><label class="label-control"
													for="sampleCode">Sample ID </label><span class="mandatory">*</span></th>
											<td style="width: 18%;">
												<input type="text" value="<?= _escapeRequestValue($tbInfo['sample_code']); ?>"
													class="form-control isRequired" id="sampleCode" name="sampleCode"
													readonly="readonly" placeholder="<?= _htmlTranslate("Sample ID"); ?>"
													title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>"
													style="width:100%;" />
											</td>
										<?php } ?>
										<th scope="row"></th>
										<td></td>
										<th scope="row"></th>
										<td></td>
									</tr>
								</table>
								<div class="box-header with-border sectionHeader">
									<h3 class="box-title">REFERRING HEALTH FACILITY INFORMATION</h3>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<td><label class="label-control" for="province">Health Facility/POE Region
											</label><span class="mandatory">*</span></td>
										<td>
											<select class="form-control select2 isRequired" name="province"
												id="province" title="<?= _htmlTranslate("Select the region"); ?>"
												onchange="getfacilityDetails(this);" style="width:100%;">
												<?php echo $province; ?>
											</select>
										</td>
										<td><label class="label-control" for="district">Health Facility/POE District
											</label><span class="mandatory">*</span></td>
										<td>
											<select class="form-control select2 isRequired" name="district"
												id="district" title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
												onchange="getfacilityDistrictwise(this);">
												<option value=""> -- Select -- </option>
											</select>
										</td>
										<td><label class="label-control" for="facilityId">Health Facility/POE
											</label><span class="mandatory">*</span></td>
										<td>
											<select class="form-control select2 isRequired" name="facilityId" id="facilityId"
												title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;"
												onchange="getfacilityProvinceDetails(this);">
												<?php echo $facility; ?>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="requestedDate">Date of request <span
													class="mandatory">*</span></label></th>
										<td>
											<input type="text"
												value="<?= _escapeRequestValue($tbInfo['request_created_datetime']); ?>"
												class="date-time form-control" id="requestedDate"
												name="requestedDate"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the request date"); ?>" style="width:100%;" />
										</td>
										<th scope="row"><label for="requestingClinician">Clinician Name </label></th>
										<td>
											<input type="text" class="form-control"
												value="<?= _escapeRequestValue($tbInfo['requesting_clinician']); ?>"
												id="requestingClinician" name="requestingClinician"
												placeholder="<?= _htmlTranslate("Enter clinician name"); ?>"
												title="Enter clinician name" style="width:100%;" />
										</td>
										<td><label class="label-control" for="referringUnit">Referring Unit </label>
										</td>
										<td>
											<select class="form-control select2" name="referringUnit" id="referringUnit"
												title="<?= _htmlTranslate("Select the referring unit"); ?>" style="width:100%;"
												onchange="showOther(this.value, 'typeOfReferringUnit');">
												<option value="">-- Select --</option>
												<option value="art" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'art') ? "selected='selected'" : ""; ?>>
													ART</option>
												<option value="opd" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'opd') ? "selected='selected'" : ""; ?>>
													OPD</option>
												<option value="tb" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'tb') ? "selected='selected'" : ""; ?>">
													TB</option>
												<option value="pmtct" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'pmtct') ? "selected='selected'" : ""; ?>>PMTCT</option>
												<option value="medical" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'medical') ? "selected='selected'" : ""; ?>>Medical</option>
												<option value="paediatric" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'paediatric') ? "selected='selected'" : ""; ?>>Paediatric</option>
												<option value="nutrition" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'nutrition') ? "selected='selected'" : ""; ?>>Nutrition</option>
												<option value="other" <?php echo (isset($tbInfo['referring_unit']) && $tbInfo['referring_unit'] == 'other') ? "selected='selected'" : ""; ?>>Others</option>
											</select>
											<input type="text" class="form-control typeOfReferringUnit"
												style="display: none;" name="typeOfReferringUnit"
												id="typeOfReferringUnit"
												value="<?= _escapeRequestValue($tbInfo['other_referring_unit']); ?>"
												placeholder="<?= _htmlTranslate("Other referring unit"); ?>"
												title="<?= _htmlTranslate("Enter the other referring unit"); ?>" />
										</td>
									</tr>
									<tr>
											<td><label class="label-control" for="labId">Testing Laboratory <span
														class="mandatory">*</span></label> </td>
											<td>
												<select name="labId" id="labId" class="form-control select2 isRequired"
													title="<?= _htmlTranslate("Select the testing laboratory"); ?>" style="width:100%;">
													<?= $general->generateSelectOptions($testingLabs, $tbInfo['lab_id'], '-- Select --'); ?>
												</select>
											</td>
									</tr>
								</table>

								<div class="box-header with-border sectionHeader">
									<h3 class="box-title">PATIENT INFORMATION</h3>
								</div>
								<div class="box-header with-border">
									<input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo" class=""
										placeholder="<?= _htmlTranslate("Enter Patient ID or Patient Name"); ?>"
										title="Enter art number or patient name" />&nbsp;&nbsp;
									<a style="margin-top:-0.35%;" href="javascript:void(0);"
										class="btn btn-default btn-sm" onclick="showPatientList();"><em
											class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a><span
										id="showEmptyResult"
										style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;No Patient
											Found</strong></span>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr class="encryptPIIContainer">
										<th scope="row" style="width:15% !important"><label
												for="childId"><?= _translate('Encrypt PII'); ?> </label></th>
										<td>
											<select name="encryptPII" id="encryptPII" class="form-control"
												title="<?= _htmlTranslate('Encrypt PII'); ?>">
												<option value=""><?= _translate('--Select--'); ?></option>
												<option value="no" <?php echo ($tbInfo['is_encrypted'] == "no") ? "selected='selected'" : ""; ?>><?= _translate('No'); ?></option>
												<option value="yes" <?php echo ($tbInfo['is_encrypted'] == "yes") ? "selected='selected'" : ""; ?>><?= _translate('Yes'); ?></option>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row" style="width:15%"><label for="patientId">TB Registration Unique ID<span
													class="mandatory">*</span></label></th>
										<td style="width:35%">
											<input type="text" value="<?= _escapeRequestValue($tbInfo['patient_id']); ?>"
												class="form-control isRequired patientId" id="patientId"
												name="patientId" placeholder="<?= _htmlTranslate("Patient ID"); ?>"
												title="<?= _htmlTranslate("Enter Patient ID"); ?>" style="width:100%;" onchange="" />
										</td>
										<th scope="row" style="width:15%"><label for="firstName">First Name <span
													class="mandatory">*</span> </label></th>
										<td style="width:35%">
											<input type="text" value="<?= _escapeRequestValue($tbInfo['patient_name']); ?>"
												class="form-control isRequired" id="firstName" name="firstName"
												placeholder="<?= _htmlTranslate("First Name"); ?>" title="<?= _htmlTranslate("Enter First name"); ?>"
												style="width:100%;" onchange="" />
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="lastName">Patient's Surname </label></th>
										<td>
											<input type="text" value="<?= _escapeRequestValue($tbInfo['patient_surname']); ?>"
												class="form-control " id="lastName" name="lastName"
												placeholder="<?= _htmlTranslate("Last name"); ?>" title="<?= _htmlTranslate("Enter Last name"); ?>"
												style="width:100%;" onchange="" />
										</td>
										<th scope="row"><label for="dob">Date of Birth<span class="mandatory">*</span>
											</label></th>
										<td>
											<input type="text"
												value="<?php echo DateUtility::humanReadableDateFormat($tbInfo['patient_dob']); ?>"
												class="form-control date" id="dob" name="dob"
												placeholder="<?= _htmlTranslate("Date of Birth"); ?>" title="<?= _htmlTranslate("Enter Date of birth"); ?>"
												style="width:100%;"
												onchange="calculateAgeInYears('dob', 'patientAge');" />
										</td>
									</tr>
									<tr>
										<th scope="row">Age (years)<span class="mandatory">*</span></th>
										<td><input type="number" value="<?= _escapeRequestValue($tbInfo['patient_age']); ?>" max="150"
												maxlength="3"
												oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))"
												class="form-control " id="patientAge" name="patientAge"
												placeholder="<?= _htmlTranslate("Patient age (years)"); ?>" title="Patient Age"
												style="width:100%;" onchange="" /></td>
										<th scope="row"><label for="patientGender">Sex <span class="mandatory">*</span>
											</label></th>
										<td>
											<select class="form-control isRequired" name="patientGender"
												id="patientGender" title="<?= _htmlTranslate("Select sex"); ?>">
												<option value=''> -- Select -- </option>
												<option value='male' <?php echo (isset($tbInfo['patient_gender']) && $tbInfo['patient_gender'] == 'male') ? "selected='selected'" : ""; ?>>
													Male </option>
												<option value='female' <?php echo (isset($tbInfo['patient_gender']) && $tbInfo['patient_gender'] == 'female') ? "selected='selected'" : ""; ?>> Female </option>
												<option value='unreported' <?php echo (isset($tbInfo['patient_gender']) && $tbInfo['patient_gender'] == 'unreported') ? "selected='selected'" : ""; ?>> Unreported </option>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row">Complete Address<span class="mandatory">*</span></th>
										<td><input type="text" class="form-control isRequired" id="patientAddress"
												name="patientAddress" placeholder="<?= _htmlTranslate("Patient's full address"); ?>"
												title="Patient Complete Address" style="width:100%;" onchange=""
												value="<?= _escapeRequestValue($tbInfo['patient_address']); ?>" /></td>
										<th scope="row">Telephone</th>
										<td><input type="text" class="form-control phone-number" id="patientPhoneNumber"
												name="patientPhoneNumber" placeholder="<?= _htmlTranslate("Patient's phone number"); ?>"
												title="Patient phone number" style="width:100%;" onchange=""
												value="<?= _escapeRequestValue($tbInfo['patient_phone']); ?>" /></td>
									</tr>
									<tr>
										<th scope="row"><label for="typeOfPatient">Type of patient<span
													class="mandatory">*</span> </label></th>
										<td>
											<select class="select2 form-control isRequired" name="typeOfPatient"
												id="typeOfPatient" title="<?= _htmlTranslate("Select the patient type"); ?>"
												onchange="showOther(this.value,'typeOfPatientOther');">
												<option value=''> -- Select -- </option>
												<option value='new' <?php echo ($typeOfPatient == "new") ? "selected='selected'" : ""; ?>>
													New </option>
												<option value='loss-to-follow-up' <?php echo ($typeOfPatient == "loss-to-follow-up") ? "selected='selected'" : ""; ?>> Loss to Follow Up </option>
												<option value='treatment-failure' <?php echo ($typeOfPatient == "treatment-failure") ? "selected='selected'" : ""; ?>> Treatment Failure </option>
												<option value='relapse' <?php echo ($typeOfPatient == "relapse") ? "selected='selected'" : ""; ?>> Relapse </option>
												<option value='other' <?php echo ($typeOfPatient == "other") ? "selected='selected'" : ""; ?>>
													Other </option>
											</select>
										</td>
										<th scope="row"></th>
										<td>
											<input type="text" class="form-control typeOfPatientOther"
												value="<?= _escapeRequestValue($tbInfo['other_patient_type']); ?>"
												id="typeOfPatientOther" name="typeOfPatientOther"
												placeholder="<?= _htmlTranslate("Enter type of patient if others"); ?>"
												title="<?= _htmlTranslate("Enter type of patient if others"); ?>" style="display: none;" />
										</td>
									</tr>
									<tr>
										<th scope="row" colspan="4">Reason for Examination<span
												class="mandatory">*</span></th>
									</tr>
									<tr style=" border: 1px solid #8080804f; ">
										<td colspan="2">
											<label class="radio-inline" style="margin-left:0;">
												<input type="radio" class="isRequired diagnosis-check"
													id="reasonForTbTest1" name="reasonForTbTest[reason]"
													value="diagnosis" title="Select reason for examination"
													onchange="checkSubReason(this,'diagnosis', 'followup-uncheck');"
													<?php echo (isset($reasonForTbTest->reason->diagnosis) && $reasonForTbTest->reason->diagnosis == "yes") ? "checked" : ""; ?>>
												<strong>Diagnosis</strong>
											</label>
										</td>
										<td colspan="2">
											<label class="radio-inline" style="margin-left:0;">
												<input type="radio" class="isRequired followup-uncheck"
													id="reasonForTbTest2" name="reasonForTbTest[reason]"
													value="followup" title="Select reason for examination"
													onchange="checkSubReason(this,'follow-up', 'diagnosis-check');"
													<?php echo (isset($followup) && array_filter($followup) !== []) ? "checked" : ""; ?>>
												<strong>Follow Up</strong>
											</label>
										</td>
									</tr>
									<tr class="diagnosis hide-reasons" style="display: <?php echo (isset($reasonForTbTest->reason->diagnosis) && $reasonForTbTest->reason->diagnosis == "yes") ? "table-row" : "none"; ?>; border: 1px solid #8080804f;">
										<td colspan="2" style="text-align: left; padding: 10px;">
											<ul style="display: inline-flex; list-style: none; padding: 0px; margin: 0;">
												<li style="margin-right: 20px;">
													<label class="radio-inline" style="margin-left:0;">
														<input type="checkbox"
															class="diagnosis-check reason-checkbox"
															id="presumptiveTb"
															name="reasonForTbTest[elaboration][diagnosis][Presumptive TB]"
															value="yes" <?php echo (isset($diagnosis['Presumptive TB']) && $diagnosis['Presumptive TB'] == "yes") ? "checked" : ""; ?>>
														Presumptive TB
													</label>
												</li>
												<li style="margin-right: 20px;">
													<label class="radio-inline" style="margin-left:0;">
														<input type="checkbox"
															class="diagnosis-check reason-checkbox"
															id="rifampicinResistantTb"
															name="reasonForTbTest[elaboration][diagnosis][Rifampicin-resistant TB]"
															value="yes" <?php echo (isset($diagnosis['Rifampicin-resistant TB']) && $diagnosis['Rifampicin-resistant TB'] == "yes") ? "checked" : ""; ?>>
														Rifampicin-resistant TB
													</label>
												</li>
												<li>
													<label class="radio-inline" style="margin-left:0;">
														<input type="checkbox"
															class="diagnosis-check reason-checkbox" id="mdrtb"
															name="reasonForTbTest[elaboration][diagnosis][MDR-TB]"
															value="yes" <?php echo (isset($diagnosis['MDR-TB']) && $diagnosis['MDR-TB'] == "yes") ? "checked" : ""; ?>>
														MDR-TB
													</label>
												</li>
											</ul>
										</td>
										<td colspan="2"></td>
									</tr>
									<tr class="follow-up hide-reasons" style="display: <?php echo (isset($followup) && array_filter($followup) !== []) ? "table-row" : "none"; ?>; border: 1px solid #8080804f;">
										<td colspan="2"></td>
										<td colspan="2" style="text-align: left; padding: 10px;">
											<ul class="followUp" style="display: inline-flex; list-style: none; padding: 0px; margin: 0;">
												<li style="margin-right: 20px;">
													<label>Month Of Treatment</label>
													<input type="text"
														value="<?= _escapeRequestValue((isset($followup['month-of-treatment']) && $followup['month-of-treatment'] != "" && trim((string) $followup['month-of-treatment']) !== "") ? $followup['month-of-treatment'] : ""); ?>"
														class="form-control followup-uncheck reason-checkbox"
														id="followUpMonthOfTreatment"
														name="reasonForTbTest[elaboration][follow-up][month-of-treatment]"
														placeholder="<?= _htmlTranslate("Month of treatment"); ?>"
														title="<?= _htmlTranslate("Enter the month of treatment"); ?>">
												</li>
												<li style="margin-right: 20px;">
													<label>Patient's District TB No.</label>
													<input type="text"
														value="<?= _escapeRequestValue((isset($followup['patient-district-tb-no']) && $followup['patient-district-tb-no'] != "" && trim((string) $followup['patient-district-tb-no']) !== "") ? $followup['patient-district-tb-no'] : ""); ?>"
														class="form-control followup-uncheck reason-checkbox"
														id="followUpDistrictTbNo"
														name="reasonForTbTest[elaboration][follow-up][patient-district-tb-no]"
														placeholder="<?= _htmlTranslate("Patient's district TB number"); ?>"
														title="<?= _htmlTranslate("Enter the patient's district TB number"); ?>">
												</li>
												<li>
													<label>Patient's MDR No.</label>
													<input type="text"
														value="<?= _escapeRequestValue((isset($followup['patient-mdr-no']) && $followup['patient-mdr-no'] != "" && trim((string) $followup['patient-mdr-no']) !== "") ? $followup['patient-mdr-no'] : ""); ?>"
														class="form-control followup-uncheck reason-checkbox"
														id="followUpMdrNo"
														name="reasonForTbTest[elaboration][follow-up][patient-mdr-no]"
														placeholder="<?= _htmlTranslate("Patient's MDR number"); ?>"
														title="<?= _htmlTranslate("Enter the patient's MDR number"); ?>">
												</li>
											</ul>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="hivStatus">HIV Status<span
													class="mandatory">*</span></label></th>
										<td>
											<select class="form-control isRequired" name="hivStatus" id="hivStatus"
												title="<?= _htmlTranslate("Select the HIV status"); ?>">
												<option value=''> -- Select -- </option>
												<option value='yes' <?php echo (isset($tbInfo['hiv_status']) && $tbInfo['hiv_status'] == 'yes') ? "selected='selected'" : ""; ?>> Yes
												</option>
												<option value='no' <?php echo (isset($tbInfo['hiv_status']) && $tbInfo['hiv_status'] == 'no') ? "selected='selected'" : ""; ?>> No
												</option>
												<option value='unknown' <?php echo (isset($tbInfo['hiv_status']) && $tbInfo['hiv_status'] == 'unknown') ? "selected='selected'" : ""; ?>>
													Unknown </option>
											</select>
										</td>
										<th scope="row"><label for="previouslyTreatedForTB">Previously treated for TB?
												<span class="mandatory">*</span></label></th>
										<td>
											<select class="form-control isRequired" name="previouslyTreatedForTB"
												id="previouslyTreatedForTB" title="<?= _htmlTranslate("Select an option"); ?>">
												<option value=''> -- Select -- </option>
												<option value='yes' <?php echo (isset($tbInfo['previously_treated_for_tb']) && $tbInfo['previously_treated_for_tb'] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
												<option value='no' <?php echo (isset($tbInfo['previously_treated_for_tb']) && $tbInfo['previously_treated_for_tb'] == 'no') ? "selected='selected'" : ""; ?>> No </option>
												<option value='unknown' <?php echo (isset($tbInfo['previously_treated_for_tb']) && $tbInfo['previously_treated_for_tb'] == 'unknown') ? "selected='selected'" : ""; ?>> Unknown </option>
											</select>
										</td>
									</tr>
								</table>

								<div class="box-header with-border sectionHeader">
									<h3 class="box-title">SPECIMEN INFORMATION</h3>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<th scope="row" style="width:15%"><label class="label-control" for="sampleCollectionDate">Date
												Specimen Collected <span class="mandatory">*</span></label></th>
										<td style="width:35%">
											<input class="form-control isRequired"
												value="<?= _escapeRequestValue($tbInfo['sample_collection_date']); ?>" type="text"
												name="sampleCollectionDate" id="sampleCollectionDate"
												placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>"
												onchange="checkCollectionDate(this.value);" />
											<span class="expiredCollectionDate" style="color:red; display:none;"></span>
										</td>
										<th scope="row" style="width:15%"><label class="label-control" for="specimenType">Specimen Type
												<span class="mandatory">*</span></label></th>
										<td style="width:35%">
											<select name="specimenType" id="specimenType"
												class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>"
												style="width:100%" onchange="showOther(this.value,'specimenTypeOther')">
												<?php echo $general->generateSelectOptions($specimenTypeResult, $tbInfo['specimen_type'], '-- Select --'); ?>
												<option value='other' <?php echo ($tbInfo['specimen_type'] == 'other') ? "selected='selected'" : ""; ?>> Other </option>
											</select>
										</td>
										<td>
											<input class="form-control specimenTypeOther" type="text"
												id="specimenTypeOther"
												value="<?= _escapeRequestValue($tbInfo['other_specimen_type']); ?>"
												name="specimenTypeOther" placeholder="<?= _htmlTranslate("Other sample type"); ?>"
												title="<?= _htmlTranslate("Enter the other sample type"); ?>" style="display: none;" />
										</td>
									</tr>
									<tr>
										<!-- <th scope="row">
											<label class="label-control" for="testNumber">Specimen Number</label>
										</th>
										<td>
											<select class="form-control" name="testNumber" id="testNumber" title="Prélévement" style="width:100%;">
												<option value="">--Select--</option>
												<?php foreach (range(1, 5) as $element) {
													$selected = (isset($tbInfo['specimen_quality']) && $tbInfo['specimen_quality'] == $element) ? "selected='selected'" : "";
													echo '<option value="' . $element . '"' . $selected . '>' . $element . '</option>';
												} ?>
											</select>
										</td> -->
										<th scope="row">
											<label class="label-control" for="testTypeRequested">Test(s) requested<span class="mandatory">*</span> </label>
										</th>
										<td>
											<select name="tbTestsRequested[]" id="tbTestsRequested"
												class="select2 form-control isRequired"
												title="<?= _htmlTranslate("Select type of test request"); ?>" style="width:100%" multiple>
												<optgroup label="Microscopy">
													<option value="ZN" <?php echo (isset($testTypeRequested) && in_array("ZN", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>ZN</option>
													<option value="FM" <?php echo (isset($testTypeRequested) && in_array("FM", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>FM</option>
												</optgroup>
												<optgroup label="Xpert MTB">
													<option value="MTB/RIF" <?php echo (isset($testTypeRequested) && in_array("MTB/RIF", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>MTB/RIF</option>
													<option value="MTB/RIF ULTRA" <?php echo (isset($tbInfo['tests_requested']) && in_array("MTB/RIF ULTRA", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>MTB/RIF
														ULTRA</option>
													<option value="TB LAM" <?php echo (isset($tbInfo['tests_requested']) && in_array("TB LAM", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>TB LAM</option>
												</optgroup>
												<option value="Culture" <?php echo (isset($tbInfo['tests_requested']) && in_array("Culture", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>Culture</option>
												<option value="Drug Susceptibility" <?php echo (isset($tbInfo['tests_requested']) && in_array("Drug Susceptibility", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>Drug Susceptibility</option>
												<option value="Line probe assay" <?php echo (isset($tbInfo['tests_requested']) && in_array("Line probe assay", $testTypeRequested)) ? "selected='selecetd'" : ""; ?>>Line probe
													assay</option>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row">
											<label class="label-control">
												Name or signature of person requesting examination<span
													class="mandatory">*</span>
											</label>
										</th>
										<td>
											<input type="text" class="form-control isRequired"
												value="<?= _escapeRequestValue($tbInfo['sample_requestor_name']); ?>"
												id="sampleRequestorName" name="sampleRequestorName"
												placeholder="<?= _htmlTranslate("Name"); ?>" title="<?= _htmlTranslate("Enter the name"); ?>" />
										</td>
									</tr>
								</table>
							</div>
						</div>
						<?php if (_isAllowed('/tb/results/tb-update-result.php') || $_SESSION['accessType'] != 'collection-site') { ?>
							<?php // if (false) {
							?>
							<div class="box box-primary">
								<div class="box-body">
									<div class="box-header with-border">
										<h3 class="box-title">Results (To be completed in the Laboratory) </h3>
									</div>
									<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
										<tr>
											
											<th scope="row"><label class="label-control" for="sampleReceivedDate">Date of
													Reception </label></th>
											<td>
												<input type="text" class="date-time form-control"
													value="<?= _escapeRequestValue($tbInfo['sample_received_at_lab_datetime']); ?>"
													id="sampleReceivedDate" name="sampleReceivedDate"
													placeholder="<?= _htmlTranslate("Enter date"); ?>"
													title="<?= _htmlTranslate("Enter sample receipt date"); ?>" style="width:100%;" />
											</td>
												<th scope="row"><label class="label-control" for="sampleTestedDateTime">Date of
													Sample Tested</label></th>
											<td>
												<input type="text" value="<?= _escapeRequestValue($tbInfo['sample_tested_datetime']); ?>"
													class="date-time form-control"
													value="<?= _escapeRequestValue($tbInfo['sample_collection_date']); ?>"
													id="sampleTestedDateTime" name="sampleTestedDateTime"
													placeholder="<?= _htmlTranslate("Enter date"); ?>"
													title="<?= _htmlTranslate("Enter the sample test date"); ?>" style="width:100%;" />
											</td>
										</tr>
										<tr>
										
											<th scope="row"><label class="label-control" for="sampleDispatchedDate">Sample
													Dispatched On</label></th>
											<td>
												<input type="text"
													value="<?= _escapeRequestValue($tbInfo['sample_dispatched_datetime']); ?>"
													class="date-time form-control" id="sampleDispatchedDate"
													name="sampleDispatchedDate"
													placeholder="<?= _htmlTranslate("Enter date"); ?>"
													title="<?= _htmlTranslate("Select the sample dispatch date"); ?>" style="width:100%;" />
											</td>
											<th scope="row"><label class="label-control" for="testedBy">Tested By</label>
											</th>
											<td>
												<select name="testedBy" id="testedBy" class="select2 form-control"
													title="<?= _htmlTranslate('Select who tested the sample'); ?>" style="width: 100%;">
													<?= $general->generateSelectOptions($userInfo, $tbInfo['tested_by'], '-- Select --'); ?>
												</select>
											</td>
										</tr>
										<tr>
										
											<th scope="row"><label class="label-control" for="testedBy">Date Of
													Result</label></th>
											<td>
												<input type="text" class="date-time form-control"
													value="<?= _escapeRequestValue($tbInfo['result_date']); ?>" id="resultDate"
													name="resultDate" placeholder="<?= _htmlTranslate("Enter date"); ?>"
													title="<?= _htmlTranslate("Enter the result date"); ?>" style="width:100%;" />
											</td>
										<th scope="row"><label class="label-control" for="isSampleRejected">Is Sample
													Rejected?</label></th>
											<td>
												<select class="form-control" name="isSampleRejected" id="isSampleRejected"
													title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
													<option value=''> -- Select -- </option>
													<option value="yes" <?php echo (isset($tbInfo['is_sample_rejected']) && $tbInfo['is_sample_rejected'] == "yes") ? "selected='selecetd'" : ""; ?>> Yes </option>
													<option value="no" <?php echo (isset($tbInfo['is_sample_rejected']) && $tbInfo['is_sample_rejected'] == "no") ? "selected='selecetd'" : ""; ?>> No </option>
												</select>
											</td>
										</tr>
									
										<tr class="show-rejection" style="display:none;">
											<th scope="row" class="show-rejection" style="display:none;"><label
													class="label-control" for="sampleRejectionReason">Reason for
													Rejection<span class="mandatory">*</span></label></th>
											<td class="show-rejection" style="display:none;">
												<select class="form-control" name="sampleRejectionReason"
													id="sampleRejectionReason"
													title="<?= _htmlTranslate("Select the reason for rejection"); ?>"
													onchange="checkRejectionReason();">
													<option value="">-- Select --</option>
													<?php foreach ($rejectionTypeResult as $type) { ?>
														<optgroup
															label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
															<?php
															foreach ($rejectionResult as $reject) {
																if ($type['rejection_type'] == $reject['rejection_type']) { ?>
																	<option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($tbInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>>
																		<?= $reject['rejection_reason_name']; ?>
																	</option>
															<?php }
															} ?>
														</optgroup>
													<?php }
													if ($tbInfo['reason_for_sample_rejection'] == 9999) {
														echo '<option value="9999" selected="selected">Unspecified</option>';
													} ?>
													<option value="other">Other (Please Specify) </option>

												</select>
												<input type="text" class="form-control newRejectionReason"
													name="newRejectionReason" id="newRejectionReason"
													placeholder="<?= _htmlTranslate("Rejection Reason"); ?>" title="<?= _htmlTranslate("Enter rejection reason"); ?>"
													style="width:100%;display:none;margin-top:2px;">

											</td>
											<th class="labels">Recommended Corrective Action</th>
											<td><select name="correctiveAction" id="correctiveAction" class="form-control"
													title="<?= _htmlTranslate("Select the recommended corrective action"); ?>">
													<option value="">-- Select --</option>
													<?php foreach ($correctiveActions as $action) { ?>
														<option
															value="<?= _escapeRequestValue($action['recommended_corrective_action_id']); ?>"
															<?php echo ($tbInfo['recommended_corrective_action'] == $action['recommended_corrective_action_id']) ? 'selected="selected"' : ''; ?>>
															<?= $action['recommended_corrective_action_name']; ?>
														</option>
													<?php } ?>
												</select>
											</td>

										</tr>
										<tr class="show-rejection" style="display:none;">

											<th scope="row"><label class="label-control" for="rejectionDate">Rejection
													Date<span class="mandatory">*</span></label></th>
											<td><input
													value="<?php echo DateUtility::humanReadableDateFormat($tbInfo['rejection_on']); ?>"
													class="form-control date rejection-date" type="text"
													name="rejectionDate" id="rejectionDate"
													placeholder="<?= _htmlTranslate("Select rejection date"); ?>"
													title="<?= _htmlTranslate("Select the rejection date"); ?>" /></td>
										</tr>
										<tr class="platform microscopy" <?php echo !in_array("microscopy", $labPlatforms, true) ? 'style="display:none;"' : ''; ?>>
											<td colspan="4">
												<table aria-describedby="table" class="table table-bordered table-striped"
													aria-hidden="true">
													<thead>
														<tr>
															<th scope="row" colspan="3" style="text-align: center;">
																Microscopy Test Results</th>
														</tr>
														<tr>
															<th scope="row" style="width: 10%;" class="text-center">Test #
															</th>
															<th scope="row" style="width: 40%;" class="text-center">Result
															</th>
															<th scope="row" style="width: 40%;" class="text-center">Actual
																Number</th>
														</tr>
													</thead>
													<tbody id="testKitNameTable">
														<?php
														// Another lab's rows are not this lab's to change.
														$tbTestInfo = \App\Services\TbTestsService::microscopyRowsForLab($tbTestInfo);
														$n = count($tbTestInfo);
														foreach (range(1, 3) as $no) {
															if ($n >= $no) { ?>
																<tr>
																	<td class="text-center"><?php echo $no; ?></td>
																	<td>
																		<select
																			class="form-control test-result test-name-table-input"
																			name="testResult[]" id="testResult<?php echo $no; ?>"
																			title="<?= _htmlTranslate("Select the result for row"); ?> <?php echo $no; ?>">
																			<?= $general->generateSelectOptions(\App\Services\TbTestsService::microscopyOptions($microscope, $tbTestInfo[$no - 1]['test_result']), $tbTestInfo[$no - 1]['test_result'], '-- Select --'); ?>
																		</select>
																	</td>
																	<td>
																		<input type="text"
																			value="<?= _escapeRequestValue($tbTestInfo[$no - 1]['actual_no']); ?>"
																			class="form-control test-name-table-input"
																			id="actualNo<?php echo $no; ?>" name="actualNo[]"
																			placeholder="<?= _htmlTranslate("Enter the actual number"); ?>"
																			title="<?= _htmlTranslate("Enter the actual number"); ?>" />
																		<input type="hidden" name="microscopyTestId[]" value="<?= (int) $tbTestInfo[$no - 1]['tb_test_id']; ?>" />
																	</td>
																</tr>
															<?php
															} else { ?>
																<tr>
																	<td class="text-center"><?php echo $no; ?></td>
																	<td>
																		<select
																			class="form-control test-result test-name-table-input"
																			name="testResult[]" id="testResult<?php echo $no; ?>"
																			title="<?= _htmlTranslate("Select the result for row"); ?> <?php echo $no; ?>">
																			<?= $general->generateSelectOptions($microscope, null, '-- Select --'); ?>
																		</select>
																	</td>
																	<td>
																		<input type="text"
																			class="form-control test-name-table-input"
																			id="actualNo<?php echo $no; ?>" name="actualNo[]"
																			placeholder="<?= _htmlTranslate("Enter the actual number"); ?>"
																			title="<?= _htmlTranslate("Enter the actual number"); ?>" />
																		<input type="hidden" name="microscopyTestId[]" value="" />
																	</td>
																</tr>
														<?php }
														} ?>
													</tbody>
												</table>
											</td>
										</tr>
										<tr>
											<td colspan="5">
												<table aria-describedby="table" class="table table-bordered table-striped"
													aria-hidden="true">
													<thead>

														<tr>
															<th scope="row" style="width: 30%;" class="text-center">Test
																Name</th>
															<th scope="row" style="width: 40%;" class="text-center">Result
															</th>
															<th scope="row" style="width: 40%;" class="text-center">Date of
																Result</th>
														</tr>
													</thead>
													<tbody>
														<tr>
															<td class="text-center">Xpert MTB Result</td>
															<td>
																<select class="form-control" name="xPertMTMResult"
																	id="xPertMTMResult"
																	title="<?= _htmlTranslate("Select the Xpert MTB result"); ?>">
																	<?= $general->generateSelectOptions($tbXPertResults, $tbInfo['xpert_mtb_result'], '-- Select --'); ?>
																</select>
															</td>
															<td>
																<input type="text" name="xpertDateOfResult"
																	id="xpertDateOfResult" class="dateTime form-control"
																	placeholder="<?= _htmlTranslate("Result date"); ?>"
																	title="<?= _htmlTranslate("Enter the result date"); ?>"
																	value="<?= _escapeRequestValue($tbInfo['xpert_result_date']); ?>" />
															</td>
														</tr>
														<tr>
															<td class="text-center">TB LAM Result</td>
															<td>
																<select class="form-control" name="tbLamResult"
																	id="tbLamResult"
																	title="<?= _htmlTranslate("Select the TB LAM result"); ?>">
																	<?= $general->generateSelectOptions($tbLamResults, $tbInfo['tb_lam_result'], '-- Select --'); ?>
																</select>
															</td>
															<td>
																<input type="text" name="tbLamDateOfResult"
																	id="tbLamDateOfResult" class="dateTime form-control"
																	placeholder="<?= _htmlTranslate("Result date"); ?>"
																	title="<?= _htmlTranslate("Enter the result date"); ?>"
																	value="<?= _escapeRequestValue($tbInfo['tblam_result_date']); ?>" />
															</td>

											</td>
										</tr>
										<tr>
											<td class="text-center">Culture Result (LG & MGIT)</td>
											<td>
												<select class="form-control" name="cultureResult" id="cultureResult"
													title="<?= _htmlTranslate("Select the culture result"); ?>">
													<?= $general->generateSelectOptions($tbCultureResults, $tbInfo['culture_result'], '-- Select --'); ?>
												</select>
											</td>
											<td>
												<input type="text" name="cultureDateOfResult" id="cultureDateOfResult"
													class="dateTime form-control" placeholder="<?= _htmlTranslate("Result date"); ?>"
													title="<?= _htmlTranslate("Enter the result date"); ?>"
													value="<?= _escapeRequestValue($tbInfo['culture_result_date']); ?>" />
											</td>

											</td>
										</tr>
										<tr>
											<td class="text-center">Identification Result (Rapid Test)</td>
											<td>
												<select class="form-control" name="identicationResult"
													id="identicationResult" title="<?= _htmlTranslate("Select the identification result"); ?>">
													<?= $general->generateSelectOptions($tbIdentificationResults, $tbInfo['identification_result'], '-- Select --'); ?>
												</select>
											</td>
											<td>
												<input type="text" name="identificationDateOfResult"
													id="identificationDateOfResult" class="dateTime form-control"
													placeholder="<?= _htmlTranslate("Result date"); ?>" title="<?= _htmlTranslate("Enter the result date"); ?>"
													value="<?= _escapeRequestValue($tbInfo['identification_result_date']); ?>" />
											</td>

											</td>
										</tr>
										<tr>
											<td class="text-center">Drug Susceptibility Results (MGIT - 1st Line)</td>
											<td>
												<select class="form-control" name="drugMGITResult" id="drugMGITResult"
													title="<?= _htmlTranslate('Select the Drug MGIT result'); ?>">
													<?= $general->generateSelectOptions($tbdrugMGITResults, $tbInfo['drug_mgit_result'], '-- Select --'); ?>
												</select>
											</td>
											<td>
												<input type="text" name="drugMGITDateOfResult" id="drugMGITDateOfResult"
													class="dateTime form-control" placeholder="<?= _htmlTranslate("Result date"); ?>"
													title="<?= _htmlTranslate("Enter the result date"); ?>"
													value="<?= _escapeRequestValue($tbInfo['drug_mgit_result_date']); ?>" />
											</td>

											</td>
										</tr>
										<tr>
											<td class="text-center">Drug Susceptibility Results (LPA - 1st & 2nd Line)</td>
											<td>
												<select class="form-control" name="drugLPAResult" id="drugLPAResult"
													title="<?= _htmlTranslate("Select the LPA drug result"); ?>">
													<?= $general->generateSelectOptions($tbdrugLPAResults, $tbInfo['drug_lpa_result'], '-- Select --'); ?>
												</select>
											</td>
											<td>
												<input type="text" name="drugLPADateOfResult" id="drugLPADateOfResult"
													class="dateTime form-control" placeholder="<?= _htmlTranslate("Result date"); ?>"
													title="<?= _htmlTranslate("Enter the result date"); ?>"
													value="<?= _escapeRequestValue($tbInfo['drug_lpa_result_date']); ?>" />
											</td>

											</td>
										</tr>
										</tbody>
									</table>
									</td>
									</tr>
									<!--<tr>
											<th scope="row" class="platform xpert" <?php echo !in_array("xpert", $labPlatforms, true) ? 'style="display:none;"' : ''; ?>><label class="label-control" for="xPertMTMResult">Xpert MTB Result</label></th>
											<td class="platform xpert" <?php echo !in_array("xpert", $labPlatforms, true) ? 'style="display:none;"' : ''; ?>>
												<select class="form-control" name="xPertMTMResult" id="xPertMTMResult" title="<?= _htmlTranslate("Select the Xpert MTB result"); ?>">
													< ?= $general->generateSelectOptions($tbXPertResults, $tbInfo['xpert_mtb_result'], '-- Select --'); ?>
												</select>
											</td>
											<th scope="row" class="platform lam" <?php echo !in_array("lam", $labPlatforms, true) ? 'style="display:none;"' : ''; ?>><label class="label-control" for="result">TB LAM Result</label></th>
											<td class="platform lam" <?php echo !in_array("lam", $labPlatforms, true) ? 'style="display:none;"' : ''; ?>>
												<select class="form-control" name="result" id="result" title="<?= _htmlTranslate("Select the TB LAM result"); ?>">
													< ?= $general->generateSelectOptions($tbLamResults, $tbInfo['result'], '-- Select --'); ?>
												</select>
											</td>
										</tr>-->

									<tr>
										<th>
											<label class="label-control" for="finalInterpretation">Final
												Interpretation</label>
										</th>
										<td>
											<input type="text" class="form-control" name="finalResult"
												placeholder="<?= _htmlTranslate("Final Interpretation"); ?>"
												title="<?= _htmlTranslate("Enter the final interpretation"); ?>" id="finalResult"
												value="<?= _escapeRequestValue($tbInfo['result'] ?? ''); ?>" />
										</td>
										<td></td>
										<td></td>
									</tr>

									<tr>
										<th scope="row"><label class="label-control" for="reviewedBy">Reviewed By</label>
										</th>
										<td>
											<select name="reviewedBy" id="reviewedBy" class="select2 form-control"
												title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
												<?= $general->generateSelectOptions($userInfo, $tbInfo['result_reviewed_by'], '-- Select --'); ?>
											</select>
										</td>
										<th scope="row"><label class="label-control" for="reviewedOn">Reviewed on</label>
										</th>
										<td><input type="text" value="<?= _escapeRequestValue($tbInfo['result_reviewed_datetime']); ?>"
												name="reviewedOn" id="reviewedOn"
												class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>"
												title="<?= _htmlTranslate("Enter the review date"); ?>" /></td>
									</tr>
									<tr>
										<th scope="row"><label class="label-control" for="approvedBy">Approved By</label>
										</th>
										<td>
											<select name="approvedBy" id="approvedBy" class="select2 form-control"
												title="<?= _htmlTranslate("Select approved by"); ?>" style="width: 100%;">
												<?= $general->generateSelectOptions($userInfo, $tbInfo['result_approved_by'], '-- Select --'); ?>
											</select>
										</td>
										<th scope="row"><label class="label-control" for="approvedOn">Approved on</label>
										</th>
										<td><input type="text" value="<?= _escapeRequestValue($tbInfo['result_approved_datetime']); ?>"
												name="approvedOn" id="approvedOn" class="date-time form-control"
												placeholder="<?= _htmlTranslate("Approved on"); ?>" title="<?= _htmlTranslate("Enter the approval date"); ?>" /></td>
									</tr>
									<tr>
										<th scope="row"><label class="label-control" for="labComments">Lab Comments</label>
										</th>

										<td>
											<textarea class="form-control labSection" name="labComments" id="labComments"
												placeholder="<?= _htmlTranslate("Lab comments"); ?>"><?php echo trim((string) $tbInfo['lab_tech_comments']); ?></textarea>
										</td>
									</tr>

									</table>
								</div>
							</div>
						<?php } ?>
					</div>
					<!-- /.box-body -->
					<div class="box-footer">
						<?php if ($arr['tb_sample_code'] == 'auto' || $arr['tb_sample_code'] == 'YY' || $arr['tb_sample_code'] == 'MMYY') { ?>
							<input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat"
								value="<?= _escapeRequestValue($sFormat); ?>" />
							<input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
							<input type="hidden" name="saveNext" id="saveNext" />
						<?php } ?>
						<a class="btn btn-primary" href="javascript:void(0);"
							onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
						<input type="hidden" name="formId" id="formId" value="1" />
						<input type="hidden" name="tbSampleId" id="tbSampleId" value="<?= _escapeRequestValue($id); ?>" />
						<a href="/tb/requests/tb-requests.php" class="btn btn-default"> <?= _htmlTranslate("Cancel"); ?></a>
					</div>
					<!-- /.box-footer -->
				</form>
				<!-- /.row -->
			</div>
		</div>
		<!-- /.box -->
	</section>
	<!-- /.content -->
</div>

<script type="text/javascript">
	provinceName = true;
	facilityName = true;

	function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
		var removeDots = obj.value.replace(/\./g, "");
		removeDots = removeDots.replace(/\,/g, "");
		removeDots = removeDots.replace(/\s{2,}/g, ' ');

		$.post("/includes/checkDuplicate.php", {
				tableName: tableName,
				fieldName: fieldName,
				value: removeDots.trim(),
				fnct: fnct,
				format: "html"
			},
			function(data) {
				if (data === '1') {
					alert(alrt);
					document.getElementById(obj.id).value = "";
				}
			});
	}

	function getTestingPoints() {
		var labId = $("#labId").val();
		var selectedTestingPoint = null;
		if (labId) {
			$.post("/includes/getTestingPoints.php", {
					labId: labId,
					selectedTestingPoint: selectedTestingPoint
				},
				function(data) {
					if (data != "") {
						$(".testingPointField").show();
						$("#testingPoint").html(data);
					} else {
						$(".testingPointField").hide();
						$("#testingPoint").html('');
					}
				});
		}
	}

	function getfacilityDetails(obj) {

		$.blockUI();
		var cName = $("#facilityId").val();
		var pName = $("#province").val();
		if (pName != '' && provinceName && facilityName) {
			facilityName = false;
		}
		if ($.trim(pName) != '') {
			$.post("/includes/siteInformationDropdownOptions.php", {
					pName: pName,
					testType: 'tb'
				},
				function(data) {
					if (data != "") {
						details = data.split("###");
						$("#facilityId").html(details[0]);
						$("#district").html(details[1]);
					}
				});
		} else if (pName == '') {
			provinceName = true;
			facilityName = true;
			$("#province").html("<?php echo _jsStringEscape($province); ?>");
			$("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
			$("#facilityId").select2("val", "");
			$("#district").html("<option value=''> -- Select -- </option>");
		}
		$.unblockUI();
	}

	function getPatientDistrictDetails(obj) {

		$.blockUI();
		var pName = obj.value;
		if ($.trim(pName) != '') {
			$.post("/includes/siteInformationDropdownOptions.php", {
					pName: pName,
					testType: 'tb'
				},
				function(data) {
					if (data != "") {
						details = data.split("###");
						$("#patientDistrict").html(details[1]);
					}
				});
		} else if (pName == '') {
			$(obj).html("<?php echo _jsStringEscape($province); ?>");
			$("#patientDistrict").html("<option value=''> -- Select -- </option>");
		}
		$.unblockUI();
	}

	function setPatientDetails(pDetails) {
		patientArray = JSON.parse(pDetails);
		$("#firstName").val(patientArray['firstname']);
		$("#lastName").val(patientArray['lastname']);
		$("#patientGender").val(patientArray['gender']);
		$("#patientAge").val(patientArray['age']);
		$("#dob").val(patientArray['dob']);
		$("#patientId").val(patientArray['patient_id']);
	}


	function getfacilityDistrictwise(obj) {
		$.blockUI();
		var dName = $("#district").val();
		var cName = $("#facilityId").val();
		if (dName != '') {
			$.post("/includes/siteInformationDropdownOptions.php", {
					dName: dName,
					cliName: cName,
					testType: 'tb'
				},
				function(data) {
					if (data != "") {
						details = data.split("###");
						$("#facilityId").html(details[0]);
					}
				});
		} else {
			$("#facilityId").html("<option value=''> -- Select -- </option>");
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
			$.post("/includes/siteInformationDropdownOptions.php", {
					cName: cName,
					testType: 'tb'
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


	function validateNow() {
		if ($('#isResultAuthorized').val() != "yes") {
			$('#authorizedBy,#authorizedOn').removeClass('isRequired');
		}
		flag = deforayValidator.init({
			formId: 'editTbRequestForm'
		});
		if (flag) {
			document.getElementById('editTbRequestForm').submit();
		}
	}

	$(document).ready(function() {






		$("#firstSputumSamplesCollectionDate").datepicker({
			changeMonth: true,
			changeYear: true,
			dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
			maxDate: "Today",
			yearRange: <?php echo (date('Y') - 120); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>",
			onSelect: function(dateText, inst) {
				//$("#sampleCollectionDate").datetimepicker("option", "minDate", $("#dob").datepicker("getDate"));
				$(this).change();
			}
		}).click(function() {
			$('.ui-datepicker-calendar').show();
		});

		$("#labId,#facilityId,#sampleCollectionDate").on('change', function() {
			if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleDispatchedDate").val() == "") {
				$('#sampleDispatchedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
			}
			if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleReceivedDate").val() == "") {
				// $('#sampleReceivedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
			}

			if ($("#labId").val() != "") {
				$.post("/includes/get-sample-type.php", {
						facilityId: $('#labId').val(),
						testType: 'tb',
						sampleId: '<?php echo _jsStringEscape($tbInfo['specimen_type']); ?>'
					},
					function(data) {
						if (data != "") {
							$("#specimenType").html(data);
						}
					});
			}
		});

		$("#labId,#facilityId,#sampleCollectionDate").trigger('change');

		showOther($("#referringUnit").val(), 'typeOfReferringUnit');
		showOther($("#typeOfPatient").val(), 'typeOfPatientOther');
		showOther($("#specimenType").val(), 'specimenTypeOther');
		$(".select2").select2();
		$(".select2").select2({
			tags: true
		});
		$('#typeOfPatient').select2({
			placeholder: "Select Type of Patient"
		});
		$('#reasonForTbTest').select2({
			placeholder: "Select Test Reqest Type"
		});
		$('#testTypeRequested').select2({
			placeholder: "Select Type of Examination"
		});
		$('#facilityId').select2({
			placeholder: "Select Clinic/Health Center"
		});
		$('#labTechnician').select2({
			placeholder: "Select Lab Technician"
		});

		$('#patientNationality').select2({
			placeholder: "Select Nationality"
		});

		$('#patientProvince').select2({
			placeholder: "Select Patient Region"
		});

		$('#isResultAuthorized').change(function(e) {
			checkIsResultAuthorized();
		});

		$('#sourceOfAlertPOE').change(function(e) {
			if (this.value == 'others') {
				$('.show-alert-poe').show();
				$('#alertPoeOthers').addClass('isRequired');
			} else {
				$('.show-alert-poe').hide();
				$('#alertPoeOthers').removeClass('isRequired');
			}
		});
		<?php if (isset($arr['tb_positive_confirmatory_tests_required_by_central_lab']) && $arr['tb_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
			$(document).on('change', '.test-result, #result', function(e) {
				checkPostive();
			});
		<?php } ?>
		getfacilityProvinceDetails($("#facilityId").val());
		$("#labId").change(function(e) {
			if ($(this).val() != "") {
				$.post("/tb/requests/get-attributes-data.php", {
						id: this.value,
					},
					function(data) {
						//console.log(data);
						if (data != "" && data != false) {
							_data = jQuery.parseJSON(data);
							$(".platform").hide();
							$.each(_data, function(index, value) {
								$("." + value).show();
							});
						}
					});
			}
		});

	});



	function checkIsResultAuthorized() {
		if ($('#isResultAuthorized').val() == 'no') {
			$('#authorizedBy,#authorizedOn').val('');
			$('#authorizedBy,#authorizedOn').prop('disabled', true);
			$('#authorizedBy,#authorizedOn').addClass('disabled');
			$('#authorizedBy,#authorizedOn').removeClass('isRequired');
		} else {
			$('#authorizedBy,#authorizedOn').prop('disabled', false);
			$('#authorizedBy,#authorizedOn').removeClass('disabled');
			$('#authorizedBy,#authorizedOn').addClass('isRequired');
		}
	}

	function showOther(obj, othersId) {
		if (obj == 'other') {
			$('.' + othersId).show();
		} else {
			$('.' + othersId).hide();
		}
	}

	function checkSubReason(obj, show, opUncheck) {
		$('.reason-checkbox').prop("checked", false);
		if (opUncheck == "followup-uncheck") {
			$('.followup-uncheck').val("");
			$("#xPertMTMResult").prop('disabled', false);
		} else {
			$("#xPertMTMResult").prop('disabled', true);
		}
		$('.' + opUncheck).prop("checked", false);
		if ($(obj).prop("checked", true)) {
			$('.' + show).show(300);
			$('.' + show).removeClass('hide-reasons');
			$('.hide-reasons').hide(300);
			$('.' + show).addClass('hide-reasons');
		}
	}

	function checkRejectionReason() {
		var rejectionReason = $("#sampleRejectionReason").val();
		if (rejectionReason == "other") {
			$("#newRejectionReason").show();
			$("#newRejectionReason").addClass("isRequired");
		} else {
			$("#newRejectionReason").hide();
			$("#newRejectionReason").removeClass("isRequired");
			$('#newRejectionReason').val("");
		}
	}
</script>