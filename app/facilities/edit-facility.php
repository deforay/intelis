<?php

use App\Services\UsersService;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;
use App\Services\InterfaceApi\InterfaceFacilityAccessService;
use App\Services\InterfaceApi\InterfaceInstallationService;



require_once APPLICATION_PATH . '/header.php';
/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


/** @var GeoLocationsService $geolocation */
$geolocation = ContainerRegistry::get(GeoLocationsService::class);



/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);
$userResult = $usersService->getAllUsers();

$userInfo = [];
foreach ($userResult as $user) {
	if (!empty($user['user_name'])) {
		$userInfo[$user['user_id']] = $user['user_name'];
	}
}

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;


$facilityInfo = $db->rawQueryOne('SELECT * FROM facility_details WHERE facility_id= ?', [$id]);

$facilityAttributes = json_decode((string) $facilityInfo['facility_attributes']);


$facilityReportFormat = (array) json_decode((string) $facilityInfo['report_format']);


$fQuery = "SELECT * FROM facility_type";
$fResult = $db->rawQuery($fQuery);





$fType = $facilityInfo['facility_type'];

$labDiv = $allowFileDiv = "none";
if ($fType == 2) {
	$labDiv = $allowFileDiv = "block";
}

$testTypeInfo = $db->rawQuery('SELECT * FROM testing_labs WHERE facility_id = ?', [$id]);
$availPlatforms = [];
foreach ($testTypeInfo as $testTypeRow) {
	if ($testTypeRow['test_type'] === 'tb') {
		$saved = json_decode((string) ($testTypeRow['attributes'] ?? ''), true);
		$availPlatforms = is_array($saved) ? (array) ($saved['platforms'] ?? []) : [];
	}
}

$signResults = $db->rawQuery('SELECT * FROM lab_report_signatories WHERE lab_id=? ORDER BY display_order, name_of_signatory', [$id]);

$editTestType = '';
$div = '';
$extraDiv = '';
if (!empty($testTypeInfo)) {
	$div .= '<table aria-describedby="table" class="table table-bordered table-striped" aria-hidden="true" ><thead><th> Test Type</th> <th> Monthly Target <span class="mandatory">*</span></th><th>Suppressed Monthly Target <span class="mandatory">*</span></th> </thead><tbody>';
	$tf = 0;
	foreach ($testTypeInfo as $test) {
		$editTestType = $editTestType ? $editTestType . ',' . $test['test_type'] : $test['test_type'];

		$testOrg = '';
		$extraDiv = '<td></td>';
		if ($test['test_type'] == 'vl') {
			$testOrg = 'Viral Load';
			$extraDiv = '<td><input type="text" class="" name="supMonTar[' . $tf . ']" id ="supMonTar' . $tf . '" value="' . $test['suppressed_monthly_target'] . '" title="Enter Suppressed monthly target"/></td>';
		} elseif ($test['test_type'] == 'eid') {
			$testOrg = 'Early Infant Diagnosis';
			$extraDiv = '<td></td>';
		} elseif ($test['test_type'] == 'covid19') {
			$testOrg = 'Covid-19';
			$extraDiv = '<td></td>';
		}
		$div .= '<tr><td>' . $testOrg . '<input type="hidden" name="testData[]" id ="testData' . $tf . '" value="' . $test['test_type'] . '" /></td>';
		$div .= '<td><input type="text" class="" name="monTar[]" id ="monTar' . $tf . '" value="' . $test['monthly_target'] . '" title="Enter monthly target"/></td>';
		$div .= $extraDiv;
		$div .= '</tr>';
		$tf++;
	}
	$div .= '</tbody></table>';
}
$reportFormats = [];
if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) {
	$reportFormats['covid19'] = $general->activeReportFormats('covid-19');
}
if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) {
	$reportFormats['eid'] = $general->activeReportFormats('eid');
}
if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) {
	$reportFormats['vl'] = $general->activeReportFormats('vl');
}

if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) {
	$reportFormats['hepatitis'] = $general->activeReportFormats('hepatitis');
}

if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) {
	$reportFormats['tb'] = $general->activeReportFormats('tb');
}
$formats = json_decode((string) $facilityInfo['report_format'], true);

$geoLocationParentArray = $geolocation->fetchActiveGeolocations(applyUserMapping: false);
$geoLocationChildArray = $geolocation->fetchActiveGeolocations(0, $facilityInfo['facility_state_id'], applyUserMapping: false);
// The district dropdown is filtered by province (geo_parent = facility_state_id).
// If this facility's saved district isn't parented to its province (broken hierarchy)
// or is inactive, it would be missing from the list, show as "-- Select --", and be
// silently dropped on the next save. Always include the saved district so it displays
// and is preserved.
$savedDistrictId = $facilityInfo['facility_district_id'] ?? null;
if (!empty($savedDistrictId) && !isset($geoLocationChildArray[$savedDistrictId])) {
	$savedDistrict = $geolocation->getGeoLocationById($savedDistrictId);
	if (!empty($savedDistrict['geo_name'])) {
		$savedDistrictLabel = $savedDistrict['geo_name'];
		if (strtolower((string) ($savedDistrict['geo_status'] ?? '')) !== 'active') {
			$savedDistrictLabel .= ' (' . _translate(ucwords((string) ($savedDistrict['geo_status'] ?: 'inactive'))) . ')';
		}
		$geoLocationChildArray[$savedDistrictId] = $savedDistrictLabel;
	}
}
$formId = (int) $general->getGlobalConfig('vl_form');
$interfaceApiEnabled = strtolower((string) $general->getGlobalConfig('interface_api_enabled')) === 'yes';
$showInterfaceConnections = false;
$interfaceInstallations = [];
$intelisUrl = '';
if ($interfaceApiEnabled && (int) ($facilityInfo['facility_type'] ?? 0) === 2) {
    /** @var InterfaceFacilityAccessService $interfaceFacilityAccess */
    $interfaceFacilityAccess = ContainerRegistry::get(InterfaceFacilityAccessService::class);
    $showInterfaceConnections = $interfaceFacilityAccess->canManage((int) $id);
}
// A setup key gets a lab's token, so only an STS admin sees this.
$showSetupKey = $general->isSTSInstance() && (int) ($_SESSION['roleId'] ?? 0) === 1
    && (int) ($facilityInfo['facility_type'] ?? 0) === 2;
$setupKeyExpiry = $showSetupKey
    ? ContainerRegistry::get(\App\Services\STS\SetupKeyService::class)->waitingKeyExpiry((int) $id)
    : null;
if ($showInterfaceConnections) {
    /** @var InterfaceInstallationService $interfaceInstallationService */
    $interfaceInstallationService = ContainerRegistry::get(InterfaceInstallationService::class);
    $interfaceInstallations = $interfaceInstallationService->listInstallations((int) $id);
    $uri = $request->getUri();
    $scheme = $uri->getScheme() ?: 'https';
    $authority = $uri->getAuthority() ?: $request->getHeaderLine('Host');
    $intelisUrl = $scheme . '://' . $authority;
}
?>
<style>
	.ms-choice,
	.ms-choice:focus {
		border: 0px solid #aaa0 !important;
	}
</style>
<link href="<?= _asset('/assets/css/jasny-bootstrap.min.css') ?>" rel="stylesheet" />
<link rel="stylesheet" href="<?= _asset('/assets/css/jquery.multiselect.css') ?>" type="text/css" />
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-hospital"></em> <?php echo _translate("Edit Facility"); ?><?= \App\Utilities\ActivityLogUtility::historyLink('facility', (int) $id, (string) ($facilityInfo['facility_name'] ?? '')); ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
			<li class="active"><?php echo _translate("Facilities"); ?></li>
		</ol>
	</section>

	<!-- Main content -->
	<section class="content">
		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
					<?php echo _translate("indicates required fields"); ?> &nbsp;</div>
			</div>
			<!-- /.box-header -->
			<div class="box-body">
				<!-- form start -->
				<form class="form-horizontal" method='post' name='editFacilityForm' id='editFacilityForm'
					autocomplete="off" enctype="multipart/form-data" action="edit-facility-helper.php">
					<div class="box-body">
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="facilityName"
										class="col-lg-4 control-label"><?php echo _translate("Facility Name"); ?> <span
											class="mandatory">*</span></label>
									<div class="col-lg-7">
										<input type="text" class="form-control isRequired" id="facilityName"
											name="facilityName" placeholder="<?php echo _htmlTranslate('Facility Name'); ?>"
											title="<?php echo _htmlTranslate('Enter facility name'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['facility_name']); ?>"
											onblur="checkFacilityNameInArea()" />
										<input type="hidden" class="form-control isRequired" id="facilityId"
											name="facilityId"
											value="<?php echo base64_encode((string) $facilityInfo['facility_id']); ?>" />
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="facilityCode"
										class="col-lg-4 control-label"><?php echo _translate("Facility Code"); ?><br>
										<small><?php echo _translate("(National Unique Code)"); ?></small> </label>
									<div class="col-lg-7">
										<input type="text" class="form-control" id="facilityCode" name="facilityCode"
											placeholder="<?php echo _htmlTranslate('Facility Code'); ?>"
											title="<?php echo _htmlTranslate('Enter facility code'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['facility_code']); ?>" autocomplete="off" />
										<small id="facilityCodeMsg" class="form-text text-muted"></small>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="otherId"
										class="col-lg-4 control-label"><?php echo _translate("Other/External Code"); ?>
									</label>
									<div class="col-lg-7">
										<input type="text" class="form-control" id="otherId" name="otherId"
											placeholder="<?php echo _htmlTranslate('Other/External Code'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['other_id']); ?>" />
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="facilityType"
										class="col-lg-4 control-label"><?php echo _translate("Facility Type"); ?> <span
											class="mandatory">*</span> </label>
									<div class="col-lg-7">
										<select class="form-control isRequired" id="facilityType" name="facilityType"
											title="<?php echo _htmlTranslate('Select facility type'); ?>"
											onchange="getTestType(); showSignature(this.value);">
											<option value=""> <?php echo _translate("-- Select --"); ?> </option>
											<?php
											$k = 10;
											foreach ($fResult as $type) { ?>
												<option data-disable="<?php echo $k; ?>"
													value="<?= _escapeRequestValue((string) $type['facility_type_id']); ?>" <?php echo ($facilityInfo['facility_type'] == $type['facility_type_id']) ? "selected='selected'" : "" ?>>
													<?php echo _translate((string) $type['facility_type_name']); ?>
												</option>
												<?php
												$k += 10;
											} ?>
										</select>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="email"
										class="col-lg-4 control-label"><?php echo _translate("Email(s)"); ?> <br>
										<small><?php echo _translate("(comma separated)"); ?></small> </label>
									<div class="col-lg-7">
										<input type="text" class="form-control" id="email" name="email"
											placeholder="<?= _htmlTranslate("e.g. email1@example.com, email2@example.com"); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['facility_emails']); ?>" />
									</div>
								</div>
							</div>
							<div class="col-md-6 allowResultsUpload" style="display:<?php echo $allowFileDiv; ?>;">
								<div class="form-group">
									<label for="allowResultUpload"
										class="col-lg-4 control-label"><?php echo _translate("Allow Results File Upload"); ?>
										<span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<select class="form-control" id="allowResultUpload" name="allowResultUpload"
											title="<?php echo _htmlTranslate('Select whether this lab can upload result files'); ?>">
											<option value=""> <?php echo _translate("-- Select --"); ?> </option>
											<option <?php if (isset($facilityAttributes->allow_results_file_upload) && $facilityAttributes->allow_results_file_upload === 'yes') {
												echo 'selected="selected"';
											} ?> value="yes"><?php echo _translate("Yes"); ?></option>
											<option <?php if (isset($facilityAttributes->allow_results_file_upload) && $facilityAttributes->allow_results_file_upload === 'no') {
												echo 'selected="selected"';
											} ?> value="no"><?php echo _translate("No"); ?></option>
										</select>
									</div>
								</div>
							</div>
						</div>
						<br>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="testingPoints"
										class="col-lg-4 control-label"><?php echo _translate("Testing Point(s)"); ?><br>
										<small><?php echo _translate("(comma separated)"); ?></small> </label>
									<div class="col-lg-7">
										<?php
										$testingPointsJSON = $facilityInfo['testing_points'] ?? '[]';
										$decoded = json_decode((string) $testingPointsJSON, true);
										$testingPoints = is_array($decoded) ? implode(", ", $decoded) : '';
										?>
										<input type="text" class="form-control" id="testingPoints" name="testingPoints"
											placeholder="<?php echo _htmlTranslate('eg. VCT, PMTCT'); ?>"
											value="<?= _escapeRequestValue($testingPoints); ?>" />
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="Lab Manager"
										class="col-lg-4 control-label"><?php echo _translate("Lab Manager"); ?></label>
									<div class="col-lg-7">
										<select name="contactPerson" id="contactPerson" class="select2 form-control"
											title="<?php echo _htmlTranslate('Select Lab Manager'); ?>"
											style="width: 100%;">
											<?= $general->generateSelectOptions($userInfo, $facilityInfo['contact_person'], _translate("-- Select --")); ?>
										</select>
									</div>
								</div>
							</div>

						</div>

						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="phoneNo"
										class="col-lg-4 control-label"><?php echo _translate("Phone Number"); ?></label>
									<div class="col-lg-7">
										<input type="text" class="form-control phone-number" id="phoneNo" name="phoneNo"
											placeholder="<?php echo _htmlTranslate('Phone Number'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['facility_mobile_numbers']); ?>"
											onblur="warnIfValueInUse('facility-details.facility-mobile-numbers', this, '<?= _jsStringEscape((string) $facilityInfo['facility_id']); ?>','<?= _jsTranslate("This mobile number is already in use. Enter a different mobile number."); ?>',null)" />
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="state"
										class="col-lg-4 control-label"><?php echo _translate("Province/State"); ?> <span
											class="mandatory">*</span> </label>
									<div class="col-lg-7">
										<?php if (count($geoLocationParentArray) > 0) { ?>
											<select name="stateId" id="stateId" class="form-control isRequired"
												title="<?php echo _htmlTranslate('Select province/state'); ?>">
												<?= $general->generateSelectOptions($geoLocationParentArray, $facilityInfo['facility_state_id'], _translate("-- Select --")); ?>
												<option value="other">Other</option>
											</select>
											<input type="text" class="form-control" name="provinceNew" id="provinceNew"
												placeholder="<?php echo _htmlTranslate('Enter Province/State'); ?>"
												title="<?php echo _htmlTranslate('Enter province/state'); ?>"
												style="margin-top:4px;display:none;" />
											<input type="hidden" name="state" id="state"
												value="<?= _escapeRequestValue((string) $facilityInfo['facility_state']); ?>" />
										<?php }
										if ((!isset($facilityInfo['facility_state_id']) || $facilityInfo['facility_state_id'] == "") && (isset($facilityInfo['facility_state']) || $facilityInfo['facility_state'] != "")) { ?>
											<input type="text" value="<?= _escapeRequestValue((string) $facilityInfo['facility_state']); ?>"
												class="form-control isRequired" name="oldState" id="oldState"
												placeholder="<?php echo _htmlTranslate('Enter Province/State'); ?>"
												title="<?php echo _htmlTranslate('Enter province/state'); ?>" />
										<?php } ?>
									</div>
								</div>
							</div>


						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="district"
										class="col-lg-4 control-label"><?php echo _translate("District/County"); ?>
										<span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<select name="districtId" id="districtId" class="form-control isRequired"
											title="<?php echo _htmlTranslate('Select District/County'); ?>">
											<?= $general->generateSelectOptions($geoLocationChildArray, $facilityInfo['facility_district_id'], _translate("-- Select --")); ?>
											<option value="other">Other</option>
										</select>
										<input type="text" class="form-control" name="districtNew" id="districtNew"
											placeholder="<?php echo _htmlTranslate('Enter District/County'); ?>"
											title="<?php echo _htmlTranslate('Enter District/County'); ?>"
											style="margin-top:4px;display:none;" />
										<input type="hidden" id="district" name="district"
											value="<?= _escapeRequestValue((string) $facilityInfo['facility_district']); ?>" />
										<?php if ((!isset($facilityInfo['facility_district_id']) || $facilityInfo['facility_district_id'] == "") && (isset($facilityInfo['facility_district']) || $facilityInfo['facility_district'] != "")) { ?>
											<input type="text" value="<?= _escapeRequestValue((string) $facilityInfo['facility_district']); ?>"
												class="form-control isRequired" name="oldDistrict" id="oldDistrict"
												placeholder="<?php echo _htmlTranslate('Enter District/County'); ?>"
												title="<?php echo _htmlTranslate('Enter district/county'); ?>" />
										<?php } ?>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="hubName"
										class="col-lg-4 control-label"><?php echo _translate("Linked Hub Name (if applicable)"); ?></label>
									<div class="col-lg-7">
										<input type="text" class="form-control" id="hubName" name="hubName"
											placeholder="<?php echo _htmlTranslate('Hub Name'); ?>"
											title="<?php echo _htmlTranslate('Enter hub name'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['facility_hub_name']); ?>" />
									</div>
								</div>
							</div>


						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="address"
										class="col-lg-4 control-label"><?php echo _translate("Address"); ?></label>
									<div class="col-lg-7">
										<textarea class="form-control" name="address" id="address"
											placeholder="<?php echo _htmlTranslate('Address'); ?>"><?= ((string) $facilityInfo['address']); ?></textarea>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="country"
										class="col-lg-4 control-label"><?php echo _translate("Country"); ?></label>
									<div class="col-lg-7">
										<input type="text" class="form-control" id="country" name="country"
											placeholder="<?php echo _htmlTranslate('Country'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['country']); ?>" />
									</div>
								</div>
							</div>

						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="latitude"
										class="col-lg-4 control-label"><?php echo _translate("Latitude"); ?></label>
									<div class="col-lg-7">
										<input type="text" class="form-control forceNumeric" id="latitude"
											name="latitude" placeholder="<?php echo _htmlTranslate('Latitude'); ?>"
											title="<?php echo _htmlTranslate('Enter latitude'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['latitude']); ?>" />
									</div>
								</div>
							</div>

							<div class="col-md-6">
								<div class="form-group">
									<label for="longitude"
										class="col-lg-4 control-label"><?php echo _translate("Longitude"); ?></label>
									<div class="col-lg-7">
										<input type="text" class="form-control forceNumeric" id="longitude"
											name="longitude" placeholder="<?php echo _htmlTranslate('Longitude'); ?>"
											title="<?php echo _htmlTranslate('Enter longitude'); ?>"
											value="<?= _escapeRequestValue((string) $facilityInfo['longitude']); ?>" />
									</div>
								</div>
							</div>

						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="status"
										class="col-lg-4 control-label"><?php echo _translate("Status"); ?> <span
											class="mandatory">*</span></label>
									<div class="col-lg-7">
										<select class="form-control isRequired" name='status' id='status'
											title="<?php echo _htmlTranslate('Select the status'); ?>">
											<option value=""> <?php echo _translate("-- Select --"); ?> </option>
											<option value="active" <?php echo ($facilityInfo['status'] == 'active') ? "selected='selected'" : "" ?>><?php echo _translate("Active"); ?>
											</option>
											<option value="inactive" <?php echo ($facilityInfo['status'] == 'inactive') ? "selected='selected'" : "" ?>><?php echo _translate("Inactive"); ?>
											</option>
										</select>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="testType"
										class="col-lg-4 control-label test-type"><?php echo _translate("Test Type"); ?></label>
									<div class="col-lg-7">
										<select id="testType" name="testType[]"
											title="<?php echo _htmlTranslate('Choose at least one test type'); ?>"
											onchange="getTestType();" multiple>
											<option value=""><?php echo _translate("Select Test Types"); ?></option>

											<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) { ?>
												<option value='vl' <?php echo (preg_match("/vl/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("Viral Load"); ?>
												</option>
											<?php }
											if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) { ?>
												<option value='eid' <?php echo (preg_match("/eid/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("Early Infant Diagnosis"); ?>
												</option>
											<?php }
											if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) { ?>
												<option value='covid19' <?php echo (preg_match("/covid19/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("Covid-19"); ?>
												</option>
											<?php }
											if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
												<option value='hepatitis' <?php echo (preg_match("/hepatitis/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("Hepatitis"); ?>
												</option>
											<?php }
											if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) { ?>
												<option value='tb' <?php echo (preg_match("/tb/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("TB"); ?>
												</option>
											<?php }
											if (isset(SYSTEM_CONFIG['modules']['cd4']) && SYSTEM_CONFIG['modules']['cd4'] === true) { ?>
												<option value='cd4' <?php echo (preg_match("/cd4/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("CD4"); ?>
												</option>
											<?php }
											if (isset(SYSTEM_CONFIG['modules']['generic-tests']) && SYSTEM_CONFIG['modules']['generic-tests'] === true) { ?>
												<option value='generic-tests' <?php echo (preg_match("/generic-tests/i", (string) $facilityInfo['test_type'])) ? "selected='selected'" : ''; ?>>
													<?php echo _translate("Other Lab Tests"); ?>
												</option>
											<?php } ?>
										</select>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6 availablePlatforms" style="display:none;">
								<div class="form-group">
									<label for="availablePlatforms"
										class="col-lg-4 control-label"><?php echo _translate("Available Platforms"); ?></label>
									<div class="col-lg-7">
										<select id="availablePlatforms" name="availablePlatforms[]"
											title="<?php echo _htmlTranslate('Choose one Available Platforms'); ?>"
											multiple>
											<option value="microscopy" <?php echo in_array('microscopy', $availPlatforms) ? "selected='selected'" : ''; ?>>
												<?php echo _translate("Microscopy"); ?>
											</option>
											<option value="xpert" <?php echo in_array('xpert', $availPlatforms) ? "selected='selected'" : ''; ?>><?php echo _translate("Xpert"); ?>
											</option>
											<option value="lam" <?php echo in_array('lam', $availPlatforms) ? "selected='selected'" : ''; ?>><?php echo _translate("Lam"); ?></option>
										</select>
									</div>
								</div>
							</div>
						</div>
					<div class="row labDiv" style="display:<?php echo $labDiv; ?>;">
						<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) {
							$count = count($reportFormats['vl']); ?>
							<div class="col-md-6" style="display:<?php echo ($count > 1) ? 'block' : 'none'; ?>">
								<div class="form-group">
									<label for="reportFormatVl"
										class="col-lg-4 control-label"><?php echo _translate("Report Format For VL"); ?></label>
									<div class="col-lg-7">
										<select class="form-control" name='reportFormat[vl]' id='reportFormatVl'
											title="<?php echo _htmlTranslate('Select the status'); ?>"
											onchange="checkIfExist(this);">
											<?php if ($count > 1) { ?>
												<option value=""><?php echo _translate("-- Select --"); ?></option>
											<?php } ?>
											<?php foreach ($reportFormats['vl'] as $key => $value) {
												foreach ($value as $k => $v) { ?>
													<option value="<?= _escapeRequestValue($k); ?>" <?php echo (!empty($formats) && $formats['vl'] == $k) ? "selected='selected'" : ""; ?>><?php echo ($v); ?>
													</option>
													<?php
												}
											} ?>
										</select>
									</div>
								</div>
							</div>
						<?php }
						if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) {
							$count = count($reportFormats['eid']); ?>
							<div class="col-md-6" style="display:<?php echo ($count > 1) ? 'block' : 'none'; ?>">
								<div class="form-group">
									<label for="reportFormatEid"
										class="col-lg-4 control-label"><?php echo _translate("Report Format For EID"); ?></label>
									<div class="col-lg-7">
										<select class="form-control" name='reportFormat[eid]' id='reportFormatEid'
											title="<?php echo _htmlTranslate('Select the status'); ?>"
											onchange="checkIfExist(this);">
											<?php if (($count > 1)) { ?>
												<option value=""><?php echo _translate("-- Select --"); ?></option>
											<?php } ?>
											<?php foreach ($reportFormats['eid'] as $key => $value) { ?>
												<?php foreach ($value as $k => $v) { ?>
													<option value="<?= _escapeRequestValue($k); ?>" <?php echo (!empty($formats) && $formats['eid'] == $k) ? "selected='selected'" : ""; ?>><?php echo ($v); ?>
													</option>
												<?php }
											} ?>
										</select>
									</div>
								</div>
							</div>
						<?php }
						if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) {
							$count = count($reportFormats['covid19']); ?>
							<div class="col-md-6" style="display:<?php echo ($count > 1) ? 'block' : 'none'; ?>">
								<div class="form-group">
									<label for="reportFormatCovid19"
										class="col-lg-4 control-label"><?php echo _translate("Report Format For Covid-19"); ?></label>
									<div class="col-lg-7">
										<select class="form-control" name='reportFormat[covid19]' id='reportFormatCovid19'
											title="<?php echo _htmlTranslate('Select the status'); ?>"
											onchange="checkIfExist(this);">
											<?php if (($count > 1)) { ?>
												<option value=""><?php echo _translate("-- Select --"); ?></option>
											<?php } ?>
											<?php foreach ($reportFormats['covid19'] as $key => $value) {
												foreach ($value as $k => $v) { ?>
													<option value="<?= _escapeRequestValue($k); ?>" <?php echo (!empty($formats) && $formats['covid19'] == $k) ? "selected='selected'" : ""; ?>>
														<?php echo ($v); ?>
													</option>
												<?php }
											} ?>
										</select>
									</div>
								</div>
							</div>
						<?php }
						if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) {
							$count = count($reportFormats['hepatitis']); ?>
							<div class="col-md-6" style="display:<?php echo ($count > 1) ? 'block' : 'none'; ?>">
								<div class="form-group">
									<label for="reportFormatHepatitis"
										class="col-lg-4 control-label"><?php echo _translate("Report Format For Hepatitis"); ?></label>
									<div class="col-lg-7">
										<select class="form-control" name='reportFormat[hepatitis]' id='reportFormatHepatitis'
											title="<?php echo _htmlTranslate('Select the status'); ?>"
											onchange="checkIfExist(this);">
											<?php if (($count > 1)) { ?>
												<option value=""><?php echo _translate("-- Select --"); ?></option>
											<?php } ?>
											<?php foreach ($reportFormats['hepatitis'] as $key => $value) { ?>
												<option value="<?= _escapeRequestValue($key); ?>" <?php echo (!empty($formats) && $formats['hepatitis'] == $key) ? "selected='selected'" : ""; ?>>
													<?php echo ($value); ?>
												</option>
											<?php } ?>
										</select>
									</div>
								</div>
							</div>
						<?php }
						if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) {
							$count = count($reportFormats['tb']); ?>
							<div class="col-md-6" style="display:<?php echo ($count > 1) ? 'block' : 'none'; ?>">
								<div class="form-group">
									<label for="reportFormatTb"
										class="col-lg-4 control-label"><?php echo _translate("Report Format For TB"); ?></label>
									<div class="col-lg-7">
										<select class="form-control" name='reportFormat[tb]' id='reportFormatTb'
											title="<?php echo _htmlTranslate('Select the status'); ?>"
											onchange="checkIfExist(this);">
											<?php if (($count > 1)) { ?>
												<option value=""><?php echo _translate("-- Select --"); ?></option>
											<?php } ?>
											<?php foreach ($reportFormats['tb'] as $key => $value) { ?>
												<option value="<?= _escapeRequestValue($key); ?>" <?php echo (!empty($formats) && $formats['tb'] == $key) ? "selected='selected'" : ""; ?>>
													<?php echo ($value); ?>
												</option>
											<?php } ?>
										</select>
									</div>
								</div>
							</div>
						<?php } ?>
					</div>
					<div class="row logoImage">
						<div class="col-md-6">
							<div class="form-group">
								<label for="" class="col-lg-4 control-label"><?php echo _translate("Logo Image"); ?>
								</label>
								<div class="col-lg-8">
									<div class="fileinput fileinput-new labLogo" data-provides="fileinput">
										<div class="fileinput-preview thumbnail" data-trigger="fileinput"
											style="width:200px; height:150px;">
											<?php

											if (isset($facilityInfo['facility_logo']) && trim((string) $facilityInfo['facility_logo']) !== '' && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityInfo['facility_id'] . DIRECTORY_SEPARATOR . $facilityInfo['facility_logo'])) { ?>
												<img src="/uploads/facility-logo/<?= ((string) $facilityInfo['facility_id']); ?>/<?= ((string) $facilityInfo['facility_logo']); ?>"
													alt="Logo image">
											<?php } else { ?>

											<?php } ?>
										</div>
										<div>
											<span class="btn btn-default btn-file"><span
													class="fileinput-new"><?php echo _translate("Select image"); ?></span><span
													class="fileinput-exists"><?php echo _translate("Change"); ?></span>
												<input type="file" id="labLogo" name="labLogo"
													title="<?php echo _htmlTranslate('Select logo image'); ?>"
													onchange="getNewLabImage('<?= _jsStringEscape(((string) $facilityInfo['facility_logo'])); ?>');">
											</span>
											<?php
											if (isset($facilityInfo['facility_logo']) && trim((string) $facilityInfo['facility_logo']) !== '' && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "facility-logo" . DIRECTORY_SEPARATOR . $facilityInfo['facility_id'] . DIRECTORY_SEPARATOR . $facilityInfo['facility_logo'])) { ?>
												<a id="clearLabImage" href="javascript:void(0);" class="btn btn-default"
													data-dismiss="fileupload"
													onclick="clearLabImage('<?= _jsStringEscape(((string) $facilityInfo['facility_logo'])); ?>')"><?php echo _translate("Clear"); ?></a>
											<?php } ?>
											<a href="#" class="btn btn-default fileinput-exists"
												data-dismiss="fileinput"><?php echo _translate("Remove"); ?></a>
										</div>
									</div>
									<div class="box-body">
										<?php echo _translate("Please make sure logo image size of"); ?>:
										<code><?php echo _translate("80x80"); ?></code>
									</div>
								</div>
							</div>
						</div>
						<div class="col-md-6">
							<div class="form-group">
								<label for=""
									class="col-lg-4 control-label"><?php echo _translate("Header Text"); ?></label>
								<div class="col-lg-7">
									<input type="text" class="form-control " id="headerText" name="headerText"
										placeholder="<?php echo _htmlTranslate('Header Text'); ?>"
										title="<?php echo _htmlTranslate('Enter header text'); ?>"
										value="<?= _escapeRequestValue((string) $facilityInfo['header_text']); ?>" />
								</div>
							</div>
						</div>
					</div>
					<div class="row reportTemplate" style="display:<?php echo $labDiv; ?>;">
						<div class="col-md-6">
							<div class="form-group">
								<label for="reportTemplate" class="col-lg-4 control-label">
									<?php echo _translate("Upload Report Template"); ?>
								</label>
								<div class="col-lg-7">
									<?php
									$showreportTemplate = "style='display:block'";
									if (isset($facilityAttributes) && isset($facilityAttributes->report_template) && $facilityAttributes->report_template != '' && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . $facilityInfo['facility_id'] . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $facilityAttributes->report_template)) {
										$lmSign = "/uploads/labs/" . $facilityInfo['facility_id'] . "/report-template/" . $facilityAttributes->report_template;
										$showreportTemplate = "style='display:none'"; ?>
										<span id="reportTemplateSpan" class="form-control">
											<a href="javascript:void(0);" onclick="showreportTemplateFile();">
												<span class="alert-danger"
													style="padding: 0.4em; border-radius: 50%; float: right; height: 1.6em; width: 1.6em; display: flex; align-items: center; justify-content: center; text-align: center; line-height: 1;">X</span>
											</a>
											<a href=<?php echo $lmSign; ?> target="_blank"> <?php echo $facilityAttributes->report_template; ?> </a>
										</span>
									<?php } ?>
									<input <?php echo $showreportTemplate; ?>
										class="showreportTemplateFile form-control" type="file" name="labReportTemplate"
										id="labReportTemplate" placeholder="' . _translate('Upload Report Template') . '"
										accept=".pdf" title="' . _translate('Upload the report template') . '">
								</div>
							</div>
						</div>
					</div>
					<?php if ($formId == COUNTRY\CAMEROON) { ?>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="displayPagenoInFooter" class="col-lg-4 control-label">
										<?php echo _translate("Display Page Number in Footer"); ?>
									</label>
									<div class="col-lg-7">
										<select class="form-control" name='displayPagenoInFooter' id='displayPagenoInFooter'
											title="<?php echo _htmlTranslate('Display Page Number in Footer'); ?>">
											<option value=""> <?php echo _translate("-- Select --"); ?> </option>
											<option value="yes" <?php echo (isset($facilityAttributes->display_page_number_in_footer) && $facilityAttributes->display_page_number_in_footer === 'yes') ? "selected='selected'" : "" ?>><?php echo _translate("Yes"); ?></option>
											<option value="no" <?php echo (isset($facilityAttributes->display_page_number_in_footer) && $facilityAttributes->display_page_number_in_footer === 'no') ? "selected='selected'" : "" ?>><?php echo _translate("No"); ?></option>
										</select>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="displaySignatureTable" class="col-lg-4 control-label">
										<?php echo _translate("Display Signature Table"); ?>
									</label>
									<div class="col-lg-7">
										<select class="form-control" name='displaySignatureTable' id='displaySignatureTable'
											title="<?php echo _htmlTranslate('Display Signature Table'); ?>">
											<option value=""> <?php echo _translate("-- Select --"); ?> </option>
											<option value="yes" <?php echo (isset($facilityAttributes->display_signature_table) && $facilityAttributes->display_signature_table === 'yes') ? "selected='selected'" : "" ?>><?php echo _translate("Yes"); ?></option>
											<option value="no" <?php echo (isset($facilityAttributes->display_signature_table) && $facilityAttributes->display_signature_table === 'no') ? "selected='selected'" : "" ?>><?php echo _translate("No"); ?></option>
										</select>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="reportTopMargin" class="col-lg-4 control-label">
										<?php echo _translate("Report Top Margin"); ?>
									</label>
									<div class="col-lg-7">
										<input type="number"
											value="<?php echo $facilityAttributes->report_top_margin ?? '17' ?>"
											class="form-control" name="reportTopMargin" id="reportTopMargin"
											placeholder="<?php echo _htmlTranslate('Report Top Margin'); ?>"
											title="<?php echo _htmlTranslate('Enter the report top margin'); ?>">
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="bottomTextLocation" class="col-lg-4 control-label">
										<?php echo _translate("Bottom Text Location"); ?>
									</label>
									<div class="col-lg-7">
										<select class="form-control" name="bottomTextLocation" id="bottomTextLocation"
											title="<?php echo _htmlTranslate('Enter the Bottom Text Location'); ?>">
											<option value="aboveFooter" <?php echo (isset($facilityAttributes->bottom_text_location) && $facilityAttributes->bottom_text_location === 'aboveFooter') ? "selected='selected'" : "" ?>><?php echo _translate("Above Footer"); ?>
											</option>
											<option value="belowPlatformName" <?php echo (isset($facilityAttributes->bottom_text_location) && $facilityAttributes->bottom_text_location === 'belowPlatformName') ? "selected='selected'" : "" ?>>
												<?php echo _translate("Below Platform Name"); ?>
											</option>
										</select>
									</div>
								</div>
							</div>
						</div>
					<?php } ?>
					<div class="row" id="sampleType"></div>
					<div class="row-item labDiv" style="display:<?php echo $labDiv; ?>;">
						<hr>
						<h4 class="col-lg-12">
							<?= _translate("The following information is sometimes used to show names, designations and signatures in some reports."); ?>
						</h4>
						<table aria-describedby="table" class="col-lg-12 table table-bordered">
							<thead>
								<tr>
									<th><?php echo _translate("Name of Signatory"); ?></th>
									<th><?php echo _translate("Designation"); ?></th>
									<th><?php echo _translate("Upload Signature (jpg, png)"); ?></th>
									<th><?php echo _translate("Test Types"); ?></th>
									<th><?php echo _translate("Display Order"); ?></th>
									<th><?php echo _translate("Current Status"); ?></th>
									<th><?php echo _translate("Action"); ?></th>
								</tr>
							</thead>
							<tbody id="signDetails">
								<?php if (!empty($signResults)) {
									foreach ($signResults as $key => $row) { ?>
										<tr>
											<td style="vertical-align:middle;width:15%;"><input type="hidden" name="signId[]"
													id="signId<?php echo ($key + 1); ?>"
													value="<?= _escapeRequestValue($row['signatory_id']); ?>" /><input
													value="<?= _escapeRequestValue($row['name_of_signatory']); ?>" type="text"
													class="form-control" name="signName[]"
													id="signName<?php echo ($key + 1); ?>"
													placeholder="<?php echo _htmlTranslate('Name'); ?>"
													title="<?php echo _htmlTranslate('Enter the name'); ?>"></td>
											<td style="vertical-align:middle;width:10%;"><input
													value="<?= _escapeRequestValue($row['designation']); ?>" type="text" class="form-control"
													name="designation[]" id="designation<?php echo ($key + 1); ?>"
													placeholder="<?php echo _htmlTranslate('Designation'); ?>"
													title="<?php echo _htmlTranslate('Enter the Designation'); ?>"></td>
											<td style="vertical-align:middle;width:10%;">
												<?php $lmSign = "/uploads/labs/" . $row['lab_id'] . "/signatures/" . $row['signature'];
												$show = "style='display:block'";
												if (isset($row['signature']) && $row['signature'] != "") {
													$show = "style='display:none'";
													?>
													<span id="spanClass<?php echo ($key + 1); ?>"><a href="javascript:void(0);"
															onclick="showFile(<?= (int) ($key + 1); ?>);"><span class="alert-danger"
																style="padding: 0.4em; border-radius: 50%; float: right; height: 1.6em; width: 1.6em; display: flex; align-items: center; justify-content: center; text-align: center; line-height: 1;">X</span></a><img
															alt="Facility" src="<?php echo $lmSign; ?>"
															style="width: 100px;" /></span>
												<?php }
												?>
												<input <?php echo $show; ?> class="showFile<?php echo ($key + 1); ?>"
													type="file" name="signature[]" id="signature<?= $key + 1; ?>"
													placeholder="<?php echo _htmlTranslate('Signature'); ?>"
													title="<?php echo _htmlTranslate('Enter the Signature'); ?>">
											</td>
											<td style="vertical-align:middle;width:10%;">
												<select class="select2 testSignType" id="testSignType<?php echo ($key + 1); ?>"
													name="testSignType[<?= $key + 1; ?>][]"
													title="<?php echo _htmlTranslate('Choose at least one test type'); ?>" multiple>
													<option value="vl" <?php echo (isset($row['test_types']) && in_array("vl", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>><?php echo _translate("Viral Load"); ?></option>
													<option value="eid" <?php echo (isset($row['test_types']) && in_array("eid", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>><?php echo _translate("Early Infant Diagnosis"); ?></option>
													<option value="covid19" <?php echo (isset($row['test_types']) && in_array("covid19", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>><?php echo _translate("Covid-19"); ?>
													</option>
													<option value='hepatitis' <?php echo (isset($row['test_types']) && in_array("hepatitis", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>><?php echo _translate("Hepatitis"); ?>
													</option>
													<option value='tb' <?php echo (isset($row['test_types']) && in_array("tb", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>><?php echo _translate("TB"); ?></option>
													<option value='generic-tests' <?php echo (isset($row['test_types']) && in_array("generic-tests", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>>
														<?php echo _translate("Other Lab Tests"); ?>
													</option>
													<option value='cd4' <?php echo (isset($row['test_types']) && in_array("cd4", explode(",", (string) $row['test_types']))) ? 'selected="selected"' : ''; ?>><?php echo _translate("CD4"); ?></option>
												</select>
											</td>
											<td style="vertical-align:middle;width:5%;"><input
													value="<?= _escapeRequestValue($row['display_order']); ?>" type="number"
													class="form-control" name="sortOrder[]" id="sortOrder<?= $key + 1; ?>"
													placeholder="<?php echo _htmlTranslate('Display Order'); ?>"
													title="<?php echo _htmlTranslate('Enter the Display Order'); ?>"></td>
											<td style="vertical-align:middle;width:7%;">
												<select class="form-control" id="signStatus<?= $key + 1; ?>" name="signStatus[]"
													title="<?php echo _htmlTranslate('Select the status'); ?>">
													<option value="active" <?php echo (isset($row['test_types']) && $row['test_types'] == 'active') ? 'selected="selected"' : ''; ?>>
														<?php echo _translate("Active"); ?>
													</option>
													<option value="inactive" <?php echo (isset($row['test_types']) && $row['test_types'] == 'inactive') ? 'selected="selected"' : ''; ?>>
														<?php echo _translate("Inactive"); ?>
													</option>
												</select>
											</td>
											<td style="vertical-align:middle;text-align: center;width:7%;">
												<a class="btn btn-xs btn-primary test-name-table" href="javascript:void(0);"
													onclick="addNewRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;
												<a class="btn btn-xs btn-default test-name-table" href="javascript:void(0);"
													onclick="removeNewRow(this.parentNode.parentNode);deletedRow(<?= (int) $row['signatory_id']; ?>);"><em
														class="fa-solid fa-minus"></em></a>
											</td>
										</tr>
									<?php }
								} else { ?>
									<tr>
										<td style="width:14%;"><input type="text" class="form-control" name="signName[]"
												id="signName1" placeholder="<?php echo _htmlTranslate('Name'); ?>"
												title="<?php echo _htmlTranslate('Enter the name'); ?>"></td>
										<td style="width:14%;"><input type="text" class="form-control" name="designation[]"
												id="designation1" placeholder="<?php echo _htmlTranslate('Designation'); ?>"
												title="<?php echo _htmlTranslate('Enter the Designation'); ?>"></td>
										<td style="width:10%;"><input type="file" name="signature[]" id="signature1"
												placeholder="<?php echo _htmlTranslate('Signature'); ?>"
												title="<?php echo _htmlTranslate('Enter the Signature'); ?>"></td>
										<td style="width:14%;">
											<select class="select2 testSignType" id="testSignType1" name="testSignType[1][]"
												title="<?php echo _htmlTranslate('Choose at least one test type'); ?>" multiple>
												<option value="vl"><?php echo _translate("Viral Load"); ?></option>
												<option value="eid"><?php echo _translate("Early Infant Diagnosis"); ?>
												</option>
												<option value="covid19"><?php echo _translate("Covid-19"); ?></option>
												<option value='hepatitis'><?php echo _translate("Hepatitis"); ?></option>
												<option value='tb'><?php echo _translate("TB"); ?></option>
												<option value='generic-tests'><?php echo _translate("Other Lab Tests"); ?>
												</option>
												<option value='cd4'><?php echo _translate("CD4"); ?></option>
											</select>
										</td>
										<td style="width:14%;"><input type="number" class="form-control" name="sortOrder[]"
												id="sortOrder1" placeholder="<?php echo _htmlTranslate('Display Order'); ?>"
												title="<?php echo _htmlTranslate('Enter the Display Order'); ?>"></td>
										<td style="width:14%;">
											<select class="form-control" id="signStatus1" name="signStatus[]"
												title="<?php echo _htmlTranslate('Select the status'); ?>">
												<option value="active"><?php echo _translate("Active"); ?></option>
												<option value="inactive"><?php echo _translate("Inactive"); ?></option>
											</select>
										</td>
										<td style="vertical-align:middle;text-align: center;width:10%;">
											<a class="btn btn-xs btn-primary test-name-table" href="javascript:void(0);"
												onclick="addNewRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;
											<a class="btn btn-xs btn-default test-name-table" href="javascript:void(0);"
												onclick="removeNewRow(this.parentNode.parentNode);"><em
													class="fa-solid fa-minus"></em></a>
										</td>
									</tr>
								<?php } ?>
							</tbody>
						</table>
					</div>

					<div class="row" id="testDetails" style="display:none;">
						<?php echo $div; ?>
					</div>

					<div class="row testTypeFileSection" <?php echo (isset($facilityReportFormat) && $facilityReportFormat !== []) ? "" : 'style="display:none;"'; ?>>
						<div class="col-md-12">
							<hr>
							<h4><?php echo _translate("Test Type Templates"); ?></h4>
							<table class="table table-bordered" id="testTypeFileTable">
								<thead>
									<tr>
										<th style="width:30%;vertical-align:middle;text-align: center;">
											<?php echo _translate("Test Type"); ?>
										</th>
										<th style="width:50%;vertical-align:middle;text-align: center;">
											<?php echo _translate("Upload File (PDF)"); ?>
										</th>
										<th style="width:10%;vertical-align:middle;text-align: center;">
											<?php echo _translate("Header Margin"); ?>
										</th>
										<th style="width:10%;vertical-align:middle;text-align: center;">
											<?php echo _translate("Action"); ?>
										</th>
									</tr>
								</thead>
								<tbody id="testTypeFileDetails">
									<?php if (isset($facilityReportFormat) && $facilityReportFormat !== []) {
										$n = 1;
										foreach ($facilityReportFormat as $test => $file) {
											$filePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $test . DIRECTORY_SEPARATOR . $facilityInfo['facility_id'] . DIRECTORY_SEPARATOR . $file->file; ?>
											<tr>
												<td>
													<select class="form-control testTypeFileSelect"
														name="testTypeFile[<?php echo ($n - 1); ?>]"
														id="testTypeFile<?php echo $n; ?>">
														<option value=""><?php echo _translate("Select Test Type"); ?></option>
														<option value="default" <?php echo ($test == 'default') ? 'selected="selected"' : ''; ?>>
															<?php echo _translate("Default format"); ?>
														</option>
														<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) { ?>
															<option value="vl" <?php echo ($test == 'vl') ? 'selected="selected"' : ''; ?>><?php echo _translate("Viral Load"); ?></option>
														<?php }
														if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) { ?>
															<option value="eid" <?php echo ($test == 'eid') ? 'selected="selected"' : ''; ?>><?php echo _translate("Early Infant Diagnosis"); ?></option>
														<?php }
														if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) { ?>
															<option value="covid19" <?php echo ($test == 'covid19') ? 'selected="selected"' : ''; ?>><?php echo _translate("Covid-19"); ?>
															</option>
														<?php }
														if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
															<option value='hepatitis' <?php echo ($test == 'hepatitis') ? 'selected="selected"' : ''; ?>>
																<?php echo _translate("Hepatitis"); ?>
															</option>
														<?php }
														if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) { ?>
															<option value='tb' <?php echo ($test == 'tb') ? 'selected="selected"' : ''; ?>><?php echo _translate("TB"); ?></option>
														<?php }
														if (isset(SYSTEM_CONFIG['modules']['cd4']) && SYSTEM_CONFIG['modules']['cd4'] === true) { ?>
															<option value='cd4' <?php echo ($test == 'cd4') ? 'selected="selected"' : ''; ?>><?php echo _translate("CD4"); ?></option>
														<?php }
														if (isset(SYSTEM_CONFIG['modules']['generic-tests']) && SYSTEM_CONFIG['modules']['generic-tests'] === true) { ?>
															<option value='generic-tests' <?php echo ($test == 'generic-tests') ? 'selected="selected"' : ''; ?>>
																<?php echo _translate("Other Lab Tests"); ?>
															</option>
														<?php } ?>
													</select>
												</td>
												<td style="vertical-align:middle;text-align: center;margin-left:20px;">
													<?php if (isset($file) && !empty($file) && (file_exists($filePath) && !is_dir($filePath))) { ?>
														<div class="m-5">
															<a href="/uploads/labs/report-template/<?php echo $test; ?>/<?php echo $facilityInfo['facility_id']; ?>/<?php echo $file->file; ?>"
																class="oldFile<?php echo $n; ?> btn btn-sm btn-primary"
																title="View / Expend Current File" target="_blank"
																style="margin-left: -35px; "><i class="fa fa-eye"></i> View</a>
															<a href="javascript:void(0);"
																class="btn btn-warning oldFile<?php echo $n; ?>"
																title="Replace Report Layout"
																onclick="removeReport(<?= (int) $n; ?>);">Replace</a>
															<a href="javascript:void(0);"
																class="btn btn-danger oldFile<?php echo $n; ?>"
																title="Delete Report Template"
																onclick="deleteReport(<?= (int) $n; ?>);removeReport(<?= (int) $n; ?>);"><i
																	class="icon-trash"></i> <?= _htmlTranslate("Remove"); ?></a>
															<input type="hidden" name="deleteTemplate[<?php echo ($n - 1); ?>]"
																id="deleteTemplate<?php echo $n; ?>" />
															<input type="hidden" value="<?= _escapeRequestValue($file->file); ?>"
																name="oldTemplate[<?php echo ($n - 1); ?>]"
																id="oldTemplate<?php echo $n; ?>" />
														</div>
													<?php } ?>
													<input <?php echo (isset($file->file) && !empty($file->file) && file_exists($filePath)) ? 'style="display:none;"' : ''; ?> type="file"
														class="form-control newFile<?php echo $n; ?>" name="reportTemplate[]"
														id="reportTemplate<?php echo $n; ?>" accept=".pdf"
														title="<?php echo _htmlTranslate('Upload a PDF file'); ?>">
												</td>
												<td>
													<input value="<?= _escapeRequestValue($file->mtop); ?>" type="text" class="form-control"
														name="headerMargin[<?php echo ($n - 1); ?>]"
														id="headerMargin<?php echo $n; ?>"
														placeholder="<?php echo _htmlTranslate('Top margin'); ?>"
														title="<?php echo _htmlTranslate('Enter the header margin'); ?>">
												</td>
												<td style="vertical-align:middle;text-align: center;">
													<a class="btn btn-xs btn-primary" href="javascript:void(0);"
														onclick="addTestTypeFileRow();"><em
															class="fa-solid fa-plus"></em></a>&nbsp;
													<a class="btn btn-xs btn-default" href="javascript:void(0);"
														onclick="removeTestTypeFileRow(this.parentNode.parentNode);"><em
															class="fa-solid fa-minus"></em></a>
												</td>
											</tr>
											<?php $n += 1;
										}
									} else { ?>
										<tr>
											<td style="text-align: center;">
												<input type="hidden" value="default" class="form-control testTypeFileSelect"
													name="testTypeFile[]" id="testTypeFile1">
												<label
													class="label-control text-center"><?php echo _translate("Default"); ?></label>
											</td>
											<td>
												<input type="file" class="form-control" name="reportTemplate[]"
													id="reportTemplate1" accept=".pdf"
													title="<?php echo _htmlTranslate('Upload a PDF file'); ?>">
											</td>
											<td>
												<input type="text" class="form-control" name="headerMargin[]"
													id="headerMargin1" placeholder="<?php echo _htmlTranslate('Top margin'); ?>"
													title="<?php echo _htmlTranslate('Enter the header margin'); ?>">
											</td>
											<td style="vertical-align:middle;text-align: center;">
												<a class="btn btn-xs btn-primary" href="javascript:void(0);"
													onclick="addTestTypeFileRow();"><em
														class="fa-solid fa-plus"></em></a>&nbsp;
											</td>
										</tr>
									<?php } ?>
								</tbody>
							</table>
						</div>
					</div>
			</div>
			<!-- /.box-body -->
			<div class="box-footer">
				<input type="hidden" name="removedLabLogoImage" id="removedLabLogoImage" />
				<input type="hidden" name="deletedRow" id="deletedRow" />
				<a class="btn btn-primary" href="javascript:void(0);"
					onclick="validateNow();return false;"><?php echo _translate("Submit"); ?></a>
				<a href="facilities.php" class="btn btn-default"> <?php echo _translate("Cancel"); ?></a>
			</div>
			<!-- /.box-footer -->
			</form>
			<!-- /.row -->
		</div>

</div>
<!-- /.box -->

<?php if ($showSetupKey) {
    require APPLICATION_PATH . '/facilities/partials/sts-setup-key.php';
} ?>

<?php if ($showInterfaceConnections) {
    require APPLICATION_PATH . '/facilities/partials/interface-connections.php';
} ?>

</section>
<!-- /.content -->
</div>
<script type="text/javascript" src="<?= _asset('/assets/js/jquery.multiselect.js') ?>"></script>

<script type="text/javascript" src="<?= _asset('/assets/js/jasny-bootstrap.js') ?>"></script>

<script type="text/javascript" src="<?= _asset('/assets/js/facility-code-check.js') ?>"></script>
<script type="text/javascript">
	FacilityCodeCheck.init({
		facilityId: '<?= _jsStringEscape(base64_encode((string) $facilityInfo['facility_id'])); ?>',
		storedCode: <?php echo json_encode((string) $facilityInfo['facility_code']); ?>,
		messages: {
			invalid: '<?php echo _jsTranslate("Only letters, numbers and hyphen (-) are allowed in a facility code."); ?>',
			taken: '<?php echo _jsTranslate("This code is already in use by another facility."); ?>',
			available: '<?php echo _jsTranslate("Available."); ?>',
			willSaveAs: '<?php echo _jsTranslate("Available. It will be saved as"); ?>'
		}
	});
</script>
<script type="text/javascript">
	var deletedRowVar = [];
	$(document).ready(function () {

		getTestType();

		$('#facilityType').trigger('change');

		$(".testSignType").mentat({
			placeholder: '<?php echo _translate("Select Test Type", true); ?>',
			width: '150px'
		});

		$("#testType").mentat({
			placeholder: "<?= _jsTranslate('Choose at least one test type'); ?>",
			allowClear: true,
			width: '100%'
		});

		$("#contactPerson").mentat({
			placeholder: '<?php echo _translate("Select Lab Manager", true); ?>',
			width: '100%'
		});

		$("#stateId").mentat({
			placeholder: '<?php echo _translate("Select Province", true); ?>',
			width: '100%'
		});

		$("#districtId").mentat({
			placeholder: '<?php echo _translate("Select District", true); ?>',
			width: '100%'
		});

		$("#availablePlatforms").multipleSelect({
			placeholder: '<?php echo _translate("Select Available Platforms", true); ?>',
			width: '100%'
		});

		$("#stateId").change(function () {
			if ($(this).val() == 'other') {
				$('#provinceNew').show().addClass('isRequired').focus();
			} else {
				$('#provinceNew').hide().removeClass('isRequired').val('');
				$('#state').val($("#stateId option:selected").text());
			}
			$.blockUI();
			var pName = $(this).val();
			if (String(pName ?? '').trim() != '') {
				$.post("/internal/site-options", {
					pName: pName,
					dName: '<?php echo _jsStringEscape((isset($facilityInfo['facility_district_id']) && $facilityInfo['facility_district_id'] != "") ? trim((string) $facilityInfo['facility_district_id']) : trim((string) $facilityInfo['facility_district'])); ?>'
				},
					function (data) {
						if (data != "") {
							details = data.split("###");
							$("#districtId").html(details[1]);
							$("#districtId").append('<option value="other"><?php echo _jsTranslate("Other"); ?></option>');
						}
					});
			}
			$.unblockUI();
		});

		$("#districtId").change(function () {
			if ($(this).val() == 'other') {
				$('#districtNew').show().addClass('isRequired').focus();
			} else {
				$('#districtNew').hide().removeClass('isRequired').val('');
				$('#district').val($("#districtId option:selected").text());
				checkFacilityNameInArea();
			}
		});
		<?php if (isset($fType) && $fType == 2) { ?>
			showSignature(2);
		<?php } ?>

	});
	var first = 0;
	// The targets by test. They stay when a test leaves the list, in case it comes back before the save.
	var targets = {};

	<?php if ((json_decode((string) $facilityInfo['facility_attributes'], true)['outreach'] ?? '') === 'yes') { ?>
		// Outreach serves every district, so it has no province or district of its own.
		$('#stateId, #districtId, #oldState, #oldDistrict').removeClass('isRequired').closest('.form-group').parent().hide();
	<?php } ?>

	function validateNow() {
		$('#state').val($("#stateId option:selected").text());
		$('#district').val($("#districtId option:selected").text());

		flag = deforayValidator.init({
			formId: 'editFacilityForm'
		});

		if (flag) {
			// Re-check the code now: the last check may be older than what was typed.
			var codeCheck = (window.FacilityCodeCheck && typeof FacilityCodeCheck.verify === 'function') ? FacilityCodeCheck.verify() : $.Deferred().resolve(true).promise();
			codeCheck.then(function (codeOk) {
				if (!codeOk) {
					$('#facilityCode').focus();
					return;
				}
				checkFacilityNameInArea(function () {
					$.blockUI();
					document.getElementById('editFacilityForm').submit();
				});
			});
		}
	}

	// A facility name may repeat, but not within the same Province/State and District/County.
	// Without a callback (leaving the name box, picking a district) it only warns, and only
	// once for the same name, province and district: the alert itself takes focus from the
	// name box, so warning again on every blur showed the alert over and over.
	// With a callback (Save) it always warns when taken, else runs the callback.
	var lastFacilityNameWarning = '';
	function checkFacilityNameInArea(onFree) {
		var isSave = (typeof onFree === 'function');
		var name = String($('#facilityName').val() ?? '').trim().replace(/\s+/g, ' ');
		var stateId = $('#stateId').val();
		var districtId = $('#districtId').val();
		if (name === '' || !stateId || !districtId) {
			if (isSave) onFree();
			return;
		}
		var key = name.toLowerCase() + '|' + stateId + '|' + districtId;
		if (!isSave && key === lastFacilityNameWarning) {
			return;
		}
		$.post('/facilities/check-facility-name.php', {
			name: name,
			stateId: stateId,
			districtId: districtId,
			facilityId: '<?= _jsStringEscape(base64_encode((string) $facilityInfo['facility_id'])); ?>'
		}, function (data) {
			if (data && data.taken) {
				if (!isSave && key === lastFacilityNameWarning) {
					return;
				}
				lastFacilityNameWarning = key;
				alert('<?= _jsTranslate("A facility with this name already exists in the selected Province/State and District/County."); ?>');
				if (isSave) {
					$('#facilityName').focus();
				}
			} else {
				lastFacilityNameWarning = '';
				if (isSave) onFree();
			}
		}, 'json');
	}

	$('#facilityType').on('change', function () {
		if (this.value == '2') {
			// Keep the saved Yes or No. A facility that becomes a testing lab gets Yes,
			// as on Add Facility.
			if ($('#allowResultUpload').val() === '') {
				$('#allowResultUpload').val('yes');
			}
			$('.allowResultsUpload').show();
			$('#allowResultUpload').addClass('isRequired');
			$('#allowResultUpload').focus();

			$("#testType").addClass('isRequired');
			$(".test-type").append('<span class="mandatory">*</span>');
		} else {
			$("#allowResultUpload option[value=yes]").removeAttr('selected', 'selected');
			$("#allowResultUpload option[value='']").attr('selected', 'selected');
			$('.allowResultsUpload').hide();
			$('#allowResultUpload').removeClass('isRequired');
			$('#allowResultUpload').val('');

			$("#testType").removeClass('isRequired');
			$(".test-type").find('span').remove();
		}
	});

	<?php
	//if (count($chkvlLabResult) > 0) {
	?>
	// $("select option[data-disable*='10']").prop('disabled', true);
	// $("select option[data-disable*='30']").prop('disabled', true);
	// $("select option[data-disable*='40']").prop('disabled', true);
	<?php
	//}
	//if (count($chkHcResult) > 0) {
	?>
	//$("select option[data-disable*='20']").prop('disabled', true);
	<?php
	//}
	?>


	function clearLabImage(img) {
		$(".labLogo").fileinput("clear");
		$("#clearLabImage").addClass("hide");
		$("#removedLabLogoImage").val(img);
	}

	function getNewLabImage(img) {
		$("#clearLabImage").addClass("hide");
		$("#removedLabLogoImage").val(img);
	}

	function showSignature(facilityType) {
		if (facilityType == 2) {
			$(".labDiv").show();
			$(".reportTemplate").show();
		} else {
			$(".labDiv").hide();
			$(".reportTemplate").hide();
		}
	}

	function getTestType() {
		if (first == 1) {
			var facility = $("#facilityType").val();
			var testType = $("#testType").val();

			if ((testType || []).includes('tb')) {
				$('.availablePlatforms').show();
			} else {
				$('.availablePlatforms').hide();
			}

			$('#testDetails input[name="testData[]"]').each(function () {
				var row = $(this).closest('tr');
				targets[this.value] = {
					monthly: row.find('[name="monTar[]"]').val() || '',
					suppressed: row.find('[name^="supMonTar"]').val() || ''
				};
			});

			if (facility && (testType.length > 0) && facility == '2') {
				var div = '<table aria-describedby="table" class="table table-bordered table-striped" aria-hidden="true" ><thead><th> <?php echo _jsTranslate("Test Type"); ?></th> <th> <?php echo _jsTranslate("Monthly Target"); ?> <span class="mandatory">*</span></th><th><?php echo _jsTranslate("Suppressed Monthly Target"); ?> <span class="mandatory">*</span></th> </thead><tbody>';
				for (var i = 0; i < testType.length; i++) {
					var testOrg = '';
					var extraDiv = '<td></td>';
					var oldTargets = targets[testType[i]] || { monthly: '', suppressed: '' };
					var oldMonTar = oldTargets.monthly;
					if (testType[i] == 'vl') {
						var supM = oldTargets.suppressed;
						testOrg = 'Viral Load';
						var extraDiv = '<td><input type="text" class="" name="supMonTar[' + i + ']" id ="supMonTar' + i + '" value="' + supM + '" title="<?php echo _jsTranslate('Enter Suppressed monthly target', true); ?>"/></td>';
					} else if (testType[i] == 'eid') {
						testOrg = '<?php echo _translate("Early Infant Diagnosis", true); ?>';
						var extraDiv = '<td></td>';
					} else if (testType[i] == 'covid19') {
						testOrg = '<?php echo _translate("Covid-19", true); ?>';
						var extraDiv = '<td></td>';
					} else if (testType[i] == 'hepatitis') {
						testOrg = 'Hepatitis';
						var extraDiv = '<td></td>';
					} else if (testType[i] == 'tb') {
						testOrg = 'TB';
						var extraDiv = '<td></td>';
					} else if (testType[i] == 'generic-tests') {
						testOrg = 'Other Lab Tests';
						var extraDiv = '<td></td>';
					}

					div += '<tr><td>' + testOrg + '<input type="hidden" name="testData[]" id ="testData' + i + '" value="' + testType[i] + '" /></td>';
					div += '<td><input type="text" class="" name="monTar[]" id ="monTar' + i + '" value="' + oldMonTar + '" title="<?php echo _jsTranslate('Enter monthly target', true); ?>"/></td>';
					div += extraDiv;
					div += '</tr>';
				}
				div += '</tbody></table>';
				$("#testDetails").html(div);
			} else {
				$("#testDetails").html('');
			}
		}
		first = 1;

		if ($("#testType").val() != '') {
			$.post("/facilities/get-sample-type.php", {
				facilityId: $("#facilityId").val(),
				testType: $("#testType").val()
			},
				function (data) {
					$("#sampleType").html(data);
				});
		} else {
			$("#sampleType").html('');
		}
	}

	let testCounter = document.getElementById("signDetails").rows.length;

	function addNewRow() {
		testCounter++;
		let rowString = `<tr>
			<td style="width:14%;"><input type="text" class="form-control" name="signName[]" id="signName${testCounter}" placeholder="<?php echo _jsTranslate('Name'); ?>" title="<?php echo _jsTranslate('Enter the name', true); ?>"></td>
			<td style="width:14%;"><input type="text" class="form-control" name="designation[]" id="designation${testCounter}" placeholder="<?php echo _jsTranslate('Designation'); ?>" title="<?php echo _jsTranslate('Enter the Designation', true); ?>"></td>
			<td style="width:14%;"><input type="file" name="signature[]" id="signature${testCounter}" placeholder="<?php echo _jsTranslate('Signature'); ?>" title="<?php echo _jsTranslate('Enter the Signature', true); ?>"></td>
			<td style="width:14%;">
				<select class="select2 testSignType" id="testSignType${testCounter}" name="testSignType[${testCounter}][]" title="<?php echo _jsTranslate('Choose at least one test type', true); ?>" multiple>
					<option value="vl"><?php echo _translate("Viral Load", true); ?></option>
					<option value="eid"><?php echo _translate("Early Infant Diagnosis", true); ?></option>
					<option value="covid19"><?php echo _translate("Covid-19", true); ?></option>
					<option value='hepatitis'><?php echo _translate("Hepatitis", true); ?></option>
					<option value='tb'><?php echo _translate("TB", true); ?></option>
					<option value='generic-tests'><?php echo _translate("Other Lab Tests", true); ?></option>
					<option value='cd4'><?php echo _translate("CD4", true); ?></option>
				</select>
			</td>
			<td style="width:14%;"><input type="text" class="form-control" name="sortOrder[]" id="sortOrder${testCounter}" placeholder="<?php echo _jsTranslate('Display Order'); ?>" title="<?php echo _jsTranslate('Enter the Display Order', true); ?>"></td>
			<td style="width:14%;">
				<select class="form-control" id="signStatus${testCounter}" name="signStatus[]" title="<?php echo _jsTranslate('Select the status', true); ?>">
					<option value="active"><?php echo _translate("Active", true); ?></option>
					<option value="inactive"><?php echo _translate("Inactive", true); ?></option>
				</select>
			</td>
			<td style="vertical-align:middle;text-align: center;width:10%;">
				<a class="btn btn-xs btn-primary test-name-table" href="javascript:void(0);" onclick="addNewRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;
				<a class="btn btn-xs btn-default test-name-table" href="javascript:void(0);" onclick="removeNewRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>
			</td>
		</tr>`;
		$("#signDetails").append(rowString);

		$("#testSignType" + testCounter).mentat({
			placeholder: '<?php echo _translate("Select Test Type", true); ?>',
			width: '150px'
		});
	}

	function removeNewRow(el) {
		$(el).fadeOut("slow", function () {
			el.parentNode.removeChild(el);
			rl = document.getElementById("signDetails").rows.length;
			if (rl == 0) {
				testCounter = 0;
				addNewRow();
			}
		});
	}

	function showFile(count) {
		$('#spanClass' + count).hide();
		$('.showFile' + count).show();
	}

	function showreportTemplateFile() {
		$('#reportTemplateSpan').hide();
		$('.showreportTemplateFile').show();
	}

	function deletedRow(val) {
		deletedRowVar.push(val);
		$('#deletedRow').val(deletedRowVar);
		console.log($('#deletedRow').val());
	}
	let testTypeFileCounter = <?php echo ($facilityReportFormat !== []) ? count($facilityReportFormat) : 1; ?>;
	// Function to add new test type file row
	function addTestTypeFileRow() {
		testTypeFileCounter++;
		let rowString = `<tr>
			<td>
				<select class="form-control testTypeFileSelect" name="testTypeFile[]" id="testTypeFile${testTypeFileCounter}">
					<option value=""><?php echo _translate("Select Test Type", true); ?></option>
					<option value="default"><?php echo _jsTranslate("Default format"); ?></option>
					<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) { ?>
						<option value="vl"><?php echo _translate("Viral Load", true); ?></option>
					<?php }
					if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) { ?>
						<option value="eid"><?php echo _translate("Early Infant Diagnosis", true); ?></option>
					<?php }
					if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) { ?>
						<option value="covid19"><?php echo _translate("Covid-19", true); ?></option>
					<?php }
					if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
						<option value='hepatitis'><?php echo _translate("Hepatitis", true); ?></option>
					<?php }
					if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) { ?>
						<option value='tb'><?php echo _translate("TB", true); ?></option>
					<?php }
					if (isset(SYSTEM_CONFIG['modules']['cd4']) && SYSTEM_CONFIG['modules']['cd4'] === true) { ?>
						<option value='cd4'><?php echo _translate("CD4", true); ?></option>
					<?php }
					if (isset(SYSTEM_CONFIG['modules']['generic-tests']) && SYSTEM_CONFIG['modules']['generic-tests'] === true) { ?>
						<option value='generic-tests'><?php echo _translate("Other Lab Tests", true); ?></option>
					<?php } ?>
				</select>
			</td>
			<td>
				<input type="file" class="form-control" name="reportTemplate[]" id="reportTemplate${testTypeFileCounter}" accept=".pdf" title="<?php echo _jsTranslate('Upload a PDF file', true); ?>">
			</td>
			<td>
				<input type="text" class="form-control" name="headerMargin[]" id="headerMargin${testTypeFileCounter}" placeholder="<?php echo _jsTranslate('Top margin'); ?>" title="<?php echo _jsTranslate('Enter the header margin'); ?>">
			</td>
			<td style="vertical-align:middle;text-align: center;">
				<a class="btn btn-xs btn-primary" href="javascript:void(0);" onclick="addTestTypeFileRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;
				<a class="btn btn-xs btn-default" href="javascript:void(0);" onclick="removeTestTypeFileRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>
			</td>
		</tr>`;

		$("#testTypeFileDetails").append(rowString);
	}

	// Function to remove test type file row
	function removeTestTypeFileRow(el) {
		let rowCount = document.getElementById("testTypeFileDetails").rows.length;
		if (rowCount > 1) {
			$(el).fadeOut("slow", function () {
				console.log(el.parentNode);
				return false;
				el.parentNode.removeChild(el);
			});
		} else {
			alert("<?php echo _translate('At least one row is required', true); ?>");
		}
	}

	// Show/hide the test type file section based on facility type
	function showTestTypeFileSection(facilityType) {
		if (facilityType == 2) {
			$(".testTypeFileSection").show();
		} else {
			$(".testTypeFileSection").hide();
		}
	}

	// Modify your existing showSignature function to include the new section
	// Replace your existing showSignature function with this updated version:
	function showSignature(facilityType) {
		if (facilityType == 2) {
			$(".labDiv").show();
			$(".testTypeFileSection").show(); // Add this line
			$("#testSignType1").mentat({
				placeholder: '<?php echo _translate("Select Test Type", true); ?>',
				width: '100%'
			});
		} else {
			$(".labDiv").hide();
			$(".testTypeFileSection").hide(); // Add this line
		}
	}

	function removeReport(row) {
		$('.newFile' + row).show();
		$('.oldFile' + row).hide();
	}

	function deleteReport(row) {
		if (confirm("Are you sure want to remove the template? once deleted can't be undone!")) {
			$('#deleteTemplate' + row).val('yes');
		}
	}
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
