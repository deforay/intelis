<?php

// vl-requests.php


$title = _translate("VL Requests");

require_once APPLICATION_PATH . '/header.php';

use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\DataIssuesService;
use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;

$hidesrcofreq = false;
$dateRange = $labName = $srcOfReq = $srcStatus = null;

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

if (!empty($_GET['id'])) {
	$params = explode("##", base64_decode((string) $_GET['id']));
	$dateRange = $params[0];
	$labName = $params[1];
	$srcOfReq = $params[2];
	$srcStatus = $params[3];
	$hidesrcofreq = true;
}
$facilityId = null;
$labId = null;
if (isset($_GET['facilityId']) && $_GET['facilityId'] != "" && isset($_GET['labId']) && $_GET['labId'] != "") {
	$facilityId = base64_decode((string) $_GET['facilityId']);
	$labId = base64_decode((string) $_GET['labId']);
}

$interopConfig = [];
if (file_exists(APPLICATION_PATH . '/../configs/config.interop.php')) {
	$interopConfig = require_once(APPLICATION_PATH . '/../configs/config.interop.php');
}


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$globalConfig = $general->getGlobalConfig();

$formId = (int) $globalConfig['vl_form'];

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);


$global = $general->getGlobalConfig();
$state = $geolocationService->getProvinces("yes");
$healthFacilites = $facilitiesService->getHealthFacilities('vl');

$facilitiesDropdown = $general->generateSelectOptions($healthFacilites, $facilityId, "-- Select --");
$testingLabs = $facilitiesService->getTestingLabs('vl');
$testingLabsDropdown = $general->generateSelectOptions($testingLabs, $labId, "-- Select --");

$sampleStatusData = $general->getSampleStatus();

// Reports link here with a status already chosen (the Sample Rejection Report
// drills into its rejected samples), so the grid opens on the same set of rows
// the report counted instead of on every sample in the date range.
$preselectedStatus = (isset($_GET['status']) && $_GET['status'] !== '') ? (int) $_GET['status'] : null;

//Funding source list
$fundingSourceList = $general->getFundingSources();

//Implementing partner list
$implementingPartnerList = $general->getImplementationPartners();

$sQuery = "SELECT * FROM r_vl_sample_type WHERE `status`='active'";
$sResult = $db->rawQuery($sQuery);

$sourceOfRequests = $general->getSourcesOfTestRequests('form_vl', asNameValuePair: true);
$srcOfReqList = [];
foreach ($sourceOfRequests as $value => $displayText) {
	$srcOfReqList[$value] = $displayText;
}

$lastModifiedColumnPosition = ($general->isSTSInstance() || $general->isLISInstance()) ? 12 : 11;

if ($formId == COUNTRY\CAMEROON) {
	$lastModifiedColumnPosition += 2;
}

$sampleColumnToSort = ($general->isSTSInstance()) ? 1 : 0;

?>
<style>
	.select2-selection__choice {
		color: black !important;
	}

	<?php if (!empty($_GET['id'])) { ?>
		header {
			display: none;
		}

		.main-sidebar {
			z-index: -9;
		}

		.content-wrapper {
			margin-left: 0px;
		}

	<?php } ?>
</style>
<link rel="stylesheet" type="text/css" href="/assets/css/tooltipster.bundle.min.css" />
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<?php if (!$hidesrcofreq) { ?>
		<!-- Content Header (Page header) -->
		<section class="content-header">
			<h1><em class="fa-solid fa-pen-to-square"></em>
				<?php echo _translate("Viral Load Test Requests"); ?>
			</h1>
			<ol class="breadcrumb">
				<li><a href="/"><em class="fa-solid fa-chart-pie"></em>
						<?php echo _translate("Home"); ?>
					</a></li>
				<li class="active">
					<?php echo _translate("Test Request"); ?>
				</li>
			</ol>
		</section>
	<?php } ?>

	<!-- Main content -->
	<section class="content">
		<div class="row">
			<div class="col-xs-12">
				<?php
				/* Records whose own columns contradict each other, gathered above the
				 * listing. Each row says what is wrong, what it costs, and how to fix
				 * it. Rows and the card hide themselves when their count is zero, so a
				 * clean instance shows nothing here at all.
				 *
				 * The counts come from what the nightly scan flagged, not from counting
				 * now: the check is a full pass over a table that reaches millions of
				 * rows and has no business running in front of a listing page. */
				/* Shown only to someone who can act on it. Every row here is a call
				 * to open a record and decide something, so to a reader who cannot
				 * edit it is a list of problems they can do nothing about, sitting
				 * above the listing they came here to use. */
				$canFixData = _isAllowed("/vl/requests/editVlRequest.php") && !$hidesrcofreq;

				$dataIssues = ContainerRegistry::get(DataIssuesService::class);
				$issueCounts = $canFixData ? $dataIssues->getIssueCounts('vl') : [];

				$issueCopy = [
					'lostWithResult' => [
						'icon' => 'fa-hourglass-end',
						'title' => _translate('marked lost or missing, but carrying a result'),
						'cost' => _translate('The status locks the record, so a result that was produced cannot be reached, printed or sent back to the facility.'),
						'fix' => _translate('Review each and move it back to Accepted if the result stands.'),
					],
					'acceptedWithoutResult' => [
						'icon' => 'fa-question-circle',
						'title' => _translate('marked accepted, but with no result'),
						'cost' => _translate('Accepted is what the printing, emailing and dispatch lists treat as having a result, so these drop silently out of all of them.'),
						'fix' => _translate('Enter the result, or correct the status to match what happened.'),
					],
					'logAsResult' => [
						'icon' => 'fa-calculator',
						'title' => _translate('result holds the log value, not the copies'),
						'cost' => _translate('The suppression category is worked out from the result, so a log of 6.51 counts as 6.51 copies and an unsuppressed patient shows as suppressed.'),
						'fix' => _translate('Open each record and enter the copies figure as the result.'),
					],
				];
				?>
				<?php
				/* Dismissal is of this state, not of the card. The signature covers
				 * which issues are present and how many of each, so a count that
				 * moves or a new kind of problem brings it back rather than staying
				 * hidden behind a decision someone made about a different day.
				 *
				 * Prefixed so it is never all digits: the storage helper JSON.parses what
				 * it reads, and an all-digit hash would come back as a number and never
				 * match the string on the element.
				 */
				$issueSignature = 'v' . md5(json_encode($issueCounts));
				?>
				<?php if ($issueCounts !== []) { ?>
					<div class="needs-attention" id="needsAttention"
						data-signature="<?= htmlspecialchars($issueSignature, ENT_QUOTES); ?>" style="display:none;">
						<div class="na-header">
							<button type="button" class="na-dismiss" onclick="dismissNeedsAttention();"
								title="<?= _htmlTranslate('Hide until this changes'); ?>"
								aria-label="<?= _htmlTranslate('Hide until this changes'); ?>">&times;</button>
							<em class="fa-solid fa-circle-exclamation" aria-hidden="true"></em>
							<?= _htmlTranslate('Needs attention'); ?>
							<span class="na-scope"><?= htmlspecialchars(sprintf(_translate('samples from the last %d days'), DataIssuesService::recentDays()), ENT_QUOTES); ?></span>
							<span class="na-count"><?= count($issueCounts); ?></span>
						</div>
						<?php foreach ($issueCopy as $issueKey => $copy) {
							if (empty($issueCounts[$issueKey])) {
								continue;
							}
							$count = (int) $issueCounts[$issueKey];
						?>
							<div class="na-item">
								<a href="javascript:void(0);"
									onclick="showDataIssue(<?= _jsAttributeEscape($issueKey); ?>);"
									class="na-action">&rarr; <?= _htmlTranslate('Show them'); ?></a>
								<div class="na-icon"><em class="fa-solid <?= $copy['icon']; ?>" aria-hidden="true"></em></div>
								<div class="na-body">
									<div class="na-title">
										<?= number_format($count); ?> <?= htmlspecialchars($copy['title'], ENT_QUOTES); ?>
									</div>
									<div class="na-desc">
										<?= htmlspecialchars($copy['cost'], ENT_QUOTES); ?>
										<?= htmlspecialchars($copy['fix'], ENT_QUOTES); ?>
									</div>
								</div>
							</div>
						<?php } ?>
					</div>
				<?php } ?>

				<div class="box filter-panel filter-panel-collapsed">
					<table aria-describedby="table" id="advancedFilters" class="table pageFilters filter-panel-body" aria-hidden="true"
						style="margin-left:1%;margin-top:20px;width: 98%;margin-bottom: 0px;">
						<tr>
							<td><strong>
									<?php echo _translate("Sample Collection Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="sampleCollectionDate" name="sampleCollectionDate"
									class="form-control daterangefield"
									placeholder="<?php echo _htmlTranslate('Select Collection Date'); ?>" readonly
									style="background:#fff;"
									value="<?= _escapeRequestValue(empty($_GET['daterange']) ? '' : $_GET['daterange']); ?>" />
							</td>
							<td><strong>
									<?php echo _translate("Sample Received at Lab Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="sampleReceivedDateAtLab" name="sampleReceivedDateAtLab"
									class="form-control daterangefield"
									placeholder="<?php echo _htmlTranslate('Select Sample Received Date At Lab'); ?>"
									readonly style="background:#fff;" />
							</td>

							<td><strong>
									<?php echo _translate("Sample Type"); ?> :
								</strong></td>
							<td>
								<select class="form-control" id="sampleType" name="sampleType"
									title="<?php echo _htmlTranslate('Select sample type'); ?>">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<?php
									foreach ($sResult as $type) { ?>
										<option value="<?= _escapeRequestValue($type['sample_id']); ?>"><?= $type['sample_name']; ?>
										</option>
										<?php
									} ?>
								</select>
							</td>
						</tr>
						<tr>

							<td><strong>
									<?php echo _translate("Sample Test Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="sampleTestedDate" name="sampleTestedDate"
									class="form-control daterangefield"
									placeholder="<?php echo _htmlTranslate('Select Tested Date'); ?>" readonly
									style="background:#fff;" />
							</td>
							<td><strong>
									<?php echo _translate("Viral Load Suppression"); ?> &nbsp;:
								</strong></td>
							<td>
								<select class="form-control" id="vLoad" name="vLoad"
									title="<?= _htmlTranslate("Select the VL suppression status"); ?>" style="width:220px;">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<option value="suppressed"><?= _translate("Suppressed"); ?></option>
									<option value="not suppressed"><?= _translate("Not Suppressed"); ?></option>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Print Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="printDate" name="printDate" class="form-control daterangefield"
									placeholder="<?php echo _htmlTranslate('Select Print Date'); ?>" readonly
									style="width:220px;background:#fff;" />
							</td>
						</tr>
						<tr>

							<td><strong>
									<?php echo _translate("Request Creation Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="requestCreatedDatetime" name="requestCreatedDatetime"
									class="form-control daterangefield"
									placeholder="<?php echo _htmlTranslate('Select Request Created Datetime'); ?>" readonly
									style="width:220px;background:#fff;" />
							</td>
							<td><strong>
									<?php echo _translate("Status"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="status" id="status" class="form-control" multiple="multiple"
									title="<?php echo _htmlTranslate('Select status'); ?>">
									<?php
									foreach ($sampleStatusData as $sample) { ?>
										<option value="<?= _escapeRequestValue($sample['status_id']); ?>" <?= ($preselectedStatus === (int) $sample['status_id']) ? 'selected="selected"' : ''; ?>><?= $sample['status_name'] ?></option>
										<?php
									} ?>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Show only Reordered Samples"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="showReordSample" id="showReordSample" class="form-control"
									title="<?= _htmlTranslate("Select whether to show only reordered samples"); ?>">
									<option value=""><?= _translate('-- Select --'); ?></option>
									<option value="yes">
										<?php echo _translate("Yes"); ?>
									</option>
									<option value="no">
										<?php echo _translate("No"); ?>
									</option>
								</select>
							</td>
						</tr>
						<tr>
							<td colspan="2">
								<div class="col-md-12">
									<div class="col-md-6">
										<strong>
											<?php echo _translate("Pregnant"); ?>&nbsp;:
										</strong>
										<select name="patientPregnant" id="patientPregnant" class="form-control"
											title="<?php echo _htmlTranslate('Select whether the patient is pregnant'); ?>">
											<option value="">
												<?php echo _translate("-- Select --"); ?>
											</option>
											<option value="yes">
												<?php echo _translate("Yes"); ?>
											</option>
											<option value="no">
												<?php echo _translate("No"); ?>
											</option>
										</select>
									</div>
									<div class="col-md-6">
										<strong>
											<?php echo _translate("Breastfeeding"); ?>&nbsp;:
										</strong>
										<select name="breastFeeding" id="breastFeeding" class="form-control"
											title="<?php echo _htmlTranslate('Select whether the patient is pregnant'); ?>">
											<option value="">
												<?php echo _translate("-- Select --"); ?>
											</option>
											<option value="yes">
												<?php echo _translate("Yes"); ?>
											</option>
											<option value="no">
												<?php echo _translate("No"); ?>
											</option>
										</select>
									</div>
								</div>
							</td>
							<td><strong>
									<?php echo _translate("Batch Code"); ?> :
								</strong></td>
							<td>
								<input type="text" id="batchCode" name="batchCode" class="form-control autocomplete"
									placeholder="<?php echo _htmlTranslate('Enter Batch Code'); ?>"
									style="background:#fff;" />

							</td>
							<td><strong>
									<?php echo _translate("Funding Sources"); ?>&nbsp;:
								</strong></td>
							<td>
								<select class="form-control" name="fundingSource" id="fundingSource"
									title="<?php echo _htmlTranslate('Select funding source'); ?>">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<?php
									foreach ($fundingSourceList as $fundingSource) { ?>
										<option
											value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>">
											<?= $fundingSource['funding_source_name']; ?>
										</option>
									<?php } ?>
								</select>
							</td>

						</tr>
						<tr>
							<td><strong>
									<?php echo _translate("Implementing Partners"); ?>&nbsp;:
								</strong></td>
							<td>
								<select class="form-control" name="implementingPartner" id="implementingPartner"
									title="<?php echo _htmlTranslate('Select implementing partner'); ?>">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<?php
									foreach ($implementingPartnerList as $implementingPartner) { ?>
										<option
											value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>">
											<?= $implementingPartner['i_partner_name']; ?>
										</option>
									<?php } ?>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Sex"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="gender" id="gender" class="form-control"
									title="<?php echo _htmlTranslate('Select sex'); ?>" style="width:220px;"
									onchange="hideFemaleDetails(this.value)">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<option value="male">
										<?php echo _translate("Male"); ?>
									</option>
									<option value="female">
										<?php echo _translate("Female"); ?>
									</option>
									<option value="unreported">
										<?php echo _translate("Unreported"); ?>
									</option>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Sample Result Status"); ?> :
								</strong></td>
							<td>
								<select class="form-control" id="requestSampleType" name="requestSampleType"
									title="<?php echo _htmlTranslate('Select request sample type'); ?>">
									<option value="">
										<?php echo _translate("All"); ?>
									</option>
									<option value="result">
										<?php echo _translate("Show samples with result"); ?>
									</option>
									<option value="noresult">
										<?php echo _translate("Show samples without result"); ?>
									</option>
								</select>
							</td>
						</tr>
						<tr>

							<td><strong>
									<?php echo _translate("Source of Request"); ?> :
								</strong></td>
							<td>
								<select class="form-control" id="srcOfReq" name="srcOfReq"
									title="<?php echo _htmlTranslate('Select source of request'); ?>">
									<?= $general->generateSelectOptions($srcOfReqList, null, "--Select--"); ?>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Community Sample"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="communitySample" id="communitySample" class="form-control"
									title="<?php echo _htmlTranslate('Select community sample'); ?>"
									style="width:100%;">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<option value="yes">
										<?php echo _translate("Yes"); ?>
									</option>
									<option value="no">
										<?php echo _translate("No"); ?>
									</option>
								</select>
							</td>

							<td><strong>
									<?php echo _translate("Province/State"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="state" id="state" onchange="getByProvince(this.value)"
									class="form-control"
									title="<?php echo _htmlTranslate('Select Province/State/Region'); ?>"
									onkeyup="searchVlRequestData()">
									<?= $general->generateSelectOptions($state, null, _translate("-- Select --")); ?>
								</select>
							</td>
						</tr>
						<tr>

							<td><strong>
									<?php echo _translate("District/County"); ?> :
								</strong></td>
							<td>
								<select class="form-control" id="district" onchange="getByDistrict(this.value)"
									name="district" title="<?php echo _htmlTranslate('Select District/County'); ?>">
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Facility Name"); ?> :
								</strong></td>
							<td>
								<select class="form-control" id="facilityName" name="facilityName" multiple="multiple"
									title="<?php echo _htmlTranslate('Select facility name'); ?>"
									style="width:100%;">
									<?= $facilitiesDropdown; ?>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Testing Lab"); ?> :
								</strong></td>
							<td>
								<select class="form-control" id="vlLab" name="vlLab"
									title="<?php echo _htmlTranslate('Select Testing Lab'); ?>" style="width:220px;">
									<?= $testingLabsDropdown; ?>
								</select>
							</td>
						</tr>
						<tr>
							<td><strong>
									<?php echo _translate("Export with Patient ID and Name"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="patientInfo" id="patientInfo" class="form-control"
									title="<?= _htmlTranslate('Choose whether to include patient ID and name in the export'); ?>"
									style="width:100%;">
									<option value="yes">
										<?php echo _translate("Yes"); ?>
									</option>
									<option value="no">
										<?php echo _translate("No"); ?>
									</option>
								</select>
								<label style="font-weight:normal;margin-top:6px;display:block;" title="<?= _htmlTranslate('Add who tested, reviewed and approved each sample, its status, analyzer run and record history'); ?>"><input type="checkbox" id="withDetails" class="filter-panel-ignore" value="yes"> <?= _translate("Include lab and audit details"); ?></label>

							</td>
							<td><strong>
									<?php echo _translate("Patient ID"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="patientId" name="patientId" class="form-control"
									placeholder="<?php echo _htmlTranslate('Enter Patient ID'); ?>"
									style="background:#fff;" />
							</td>
							<td><strong>
									<?php echo _translate("Patient Name"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="patientName" name="patientName" class="form-control"
									placeholder="<?php echo _htmlTranslate('Enter Patient Name'); ?>"
									style="background:#fff;" />
							</td>
						</tr>

						<tr>
							<?php if (!empty(SYSTEM_CONFIG['recency']['crosslogin']) && SYSTEM_CONFIG['recency']['crosslogin'] === true) { ?>
								<td><strong>
										<?php echo _translate("Include Recency Samples"); ?>&nbsp;:
									</strong></td>
								<td>
									<select name="recencySamples" id="recencySamples" class="form-control"
										title="<?php echo _htmlTranslate('Include Recency Samples'); ?>" style="width:100%;">
										<option value="yes">
											<?php echo _translate("Yes"); ?>
										</option>
										<option value="no" selected="selected">
											<?php echo _translate("No"); ?>
										</option>
									</select>
								</td>
							<?php } ?>
							<td><strong>
									<?php echo _translate("Show Rejected Samples"); ?>&nbsp;:
								</strong></td>
							<td>
								<select name="rejectedSamples" id="rejectedSamples" class="form-control"
									title="<?php echo _htmlTranslate('Select show rejected samples'); ?>"
									style="width:100%;">
									<option value="yes" selected="selected">
										<?php echo _translate("Yes"); ?>
									</option>
									<option value="no">
										<?php echo _translate("No"); ?>
									</option>
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Manifest Code"); ?>&nbsp;:
								</strong></td>
							<td>
								<?= _manifestFilter('manifestCode', 'vl', 'collection'); ?>
							</td>
						</tr>
						<tr>
							<td><strong>
									<?= _htmlTranslate("Batch / Manifest"); ?>&nbsp;:
								</strong></td>
							<td>
								<?= _sampleGroupingFilterSelect(); ?>
							</td>
						</tr>

					</table>
					<div class="filter-actions">
						<button type="button" onclick="searchVlRequestData();" class="filter-search btn btn-default btn-sm">
							<?= _htmlTranslate('Search'); ?>
						</button>
						<button type="button" class="btn btn-danger btn-sm" onclick="document.location.href = document.location">
							<?= _htmlTranslate('Reset'); ?>
						</button>
						<?php if (_isAllowed("/vl/requests/addVlRequest.php") && !$hidesrcofreq) { ?>
							<a href="/vl/requests/addVlRequest.php" class="filter-keep btn btn-primary btn-sm pull-right">
								<em class="fa-solid fa-plus"></em> <?= _htmlTranslate("Add VL Request Form"); ?>
							</a>
						<?php } ?>
						<?php if (_isAllowed("/vl/requests/vl-requests.php") && $formId == COUNTRY\DRC) { ?>
							<a href="/vl/requests/sample-storage.php" class="filter-keep btn btn-primary btn-sm pull-right">
								<em class="fa-solid fa-jar"></em> <?= _htmlTranslate("Samples Storage"); ?>
							</a>
						<?php } ?>
						<button type="button" class="filter-keep btn btn-primary btn-sm pull-right" onclick="$('#showhide').fadeToggle();return false;">
							<?= _htmlTranslate("Manage Columns"); ?>
						</button>
						<?php if (_isAllowed("/vl/requests/export-vl-requests.php")) { ?>
							<a class="filter-export btn btn-success btn-sm pull-right" href="javascript:void(0);" onclick="exportTestRequests();">
								<em class="fa-solid fa-file-excel"></em> <?= _htmlTranslate("Export to Excel"); ?>
							</a>
						<?php } ?>
						<?php if (!empty($interopConfig['FHIR']['url'])) { ?>
							<a class="filter-keep btn btn-warning btn-sm pull-right" href="javascript:void(0);" onclick="sendEMRDataToFHIR();">
								<em class="fa-solid fa-paper-plane"></em> <?= _htmlTranslate("EMR/FHIR - SEND RESULTS"); ?>
							</a>
							<a class="filter-keep btn btn-warning btn-sm pull-right" href="javascript:void(0);" onclick="receiveEMRDataFromFHIR();">
								<em class="fa-solid fa-download"></em> <?= _htmlTranslate("EMR/FHIR - GET TESTS"); ?>
							</a>
						<?php } ?>
					</div>
					<span style="display: none;position:absolute;z-index: 9999 !important;color:#000;padding:5px;"
						id="showhide" class="">
						<div class="row" style="background:#e0e0e0;float: right !important;padding: 15px;">
							<div class="col-md-12">
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);" value="0" id="iCol0"
										data-showhide="sample_code" class="showhideCheckBox" /> <label for="iCol0">
										<?php echo _translate("Sample ID"); ?>
									</label>
								</div>
								<?php $i = 0;
								if (!$general->isStandaloneInstance()) {
									$i = 1; ?>
									<div class="col-md-3">
										<input type="checkbox" onclick="fnShowHide(this.value);" value="<?= _escapeRequestValue($i); ?>"
											id="iCol<?php echo $i; ?>" data-showhide="remote_sample_code"
											class="showhideCheckBox" /> <label
											for="iCol<?php echo $i; ?>"><?php echo _translate("Remote Sample ID"); ?></label>
									</div>
								<?php } ?>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="sample_collection_date" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Sample Collection Date"); ?></label>
									<br>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="batch_code" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Batch Code"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="patient_art_no" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Art No"); ?></label> <br>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="patient_first_name" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Patient's Name"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="lab_name" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Testing Lab"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="facility_name" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Facility Name"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>" data-showhide="state"
										class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Province/State"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="district" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("District/County"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="sample_name" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Sample Type"); ?></label>
								</div>
								<?php if ($formId == COUNTRY\CAMEROON) { ?>
									<div class="col-md-3">
										<input type="checkbox" onclick="fnShowHide(this.value);"
											value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
											data-showhide="health_insurance_code" class="showhideCheckBox" /> <label
											for="iCol<?php echo $i; ?>"><?php echo _translate("Health Insurance Code"); ?></label>
									</div>
									<div class="col-md-3">
										<input type="checkbox" onclick="fnShowHide(this.value);"
											value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
											data-showhide="lab_assigned_code" class="showhideCheckBox" /> <label
											for="iCol<?php echo $i; ?>"><?php echo _translate("Lab Assigned Code"); ?></label>
									</div>
								<?php } ?>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>" data-showhide="result"
										class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Result"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="last_modified_datetime" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Last Modified Date"); ?></label>
								</div>
								<div class="col-md-3">
									<input type="checkbox" onclick="fnShowHide(this.value);"
										value="<?php echo $i += 1; ?>" id="iCol<?php echo $i; ?>"
										data-showhide="status_name" class="showhideCheckBox" /> <label
										for="iCol<?php echo $i; ?>"><?php echo _translate("Status"); ?></label>
								</div>
							</div>
						</div>
					</span>
					<!-- /.box-header -->
					<div class="box-body">
						<input type="hidden" id="dataIssue" value="" />
						<table aria-describedby="table" id="vlRequestDataTable"
							class="table table-bordered table-striped" aria-hidden="true">
							<thead>
								<tr>
									<!--<th><input type="checkbox" id="checkTestsData" onclick="toggleAllVisible()"/></th>-->
									<th>
										<?php echo _translate("Sample ID"); ?>
									</th>
									<?php if (!$general->isStandaloneInstance()) { ?>
										<th>
											<?php echo _translate("Remote Sample ID"); ?>
										</th>
									<?php } ?>
									<th>
										<?php echo _translate("Sample Collection Date"); ?>
									</th>
									<th>
										<?php echo _translate("Batch Code"); ?>
									</th>
									<th>
										<?php echo _translate("Unique ART No"); ?>
									</th>
									<th>
										<?php echo _translate("Patient's Name"); ?>
									</th>
									<th scope="row">
										<?php echo _translate("Testing Lab"); ?>
									</th>
									<th scope="row">
										<?php echo _translate("Facility Name"); ?>
									</th>
									<th>
										<?php echo _translate("Province/State"); ?>
									</th>
									<th>
										<?php echo _translate("District/County"); ?>
									</th>
									<th>
										<?php echo _translate("Sample Type"); ?>
									</th>
									<?php if ($formId == COUNTRY\CAMEROON) { ?>
										<th>
											<?php echo _translate("Health Insurance Code"); ?>
										</th>
										<th>
											<?php echo _translate("Lab Assigned Code"); ?>
										</th>
									<?php } ?>
									<th>
										<?php echo _translate("Result"); ?>
									</th>
									<th>
										<?php echo _translate("Last Modified Date"); ?>
									</th>
									<th scope="row">
										<?php echo _translate("Status"); ?>
									</th>
									<?php if ((_isAllowed("/vl/requests/editVlRequest.php")) && !$hidesrcofreq) { ?>
										<th>
											<?php echo _translate("Action"); ?>
										</th>
									<?php } ?>
								</tr>
							</thead>
							<tbody>
								<tr>
									<td colspan="16" class="dataTables_empty">
										<?php echo _translate("Loading data from server"); ?>
									</td>
								</tr>
							</tbody>
						</table>
						<?php
						if (isset($global['bar_code_printing']) && $global['bar_code_printing'] == 'zebra-printer') {
							?>

							<div id="printer_data_loading" style="display:none"><span id="loading_message">
									<?php echo _translate("Loading Printer Details"); ?>...
								</span><br />
								<div class="progress" style="width:100%">
									<div class="progress-bar progress-bar-striped active" role="progressbar"
										aria-valuenow="100" aria-valuemin="0" aria-valuemax="100" style="width: 100%">
									</div>
								</div>
							</div> <!-- /printer_data_loading -->
							<div id="printer_details" style="display:none">
								<span id="selected_printer">
									<?php echo _translate("No printer selected!"); ?>
								</span>
								<button type="button" class="btn btn-success" onclick="changePrinter()">
									<?php echo _translate("Change/Retry"); ?>
								</button>
							</div><br /> <!-- /printer_details -->
							<div id="printer_select" style="display:none">
								<?php echo _translate("Zebra Printer Options"); ?><br />
								<?php echo _translate("Printer"); ?>: <select id="printers"></select>
							</div> <!-- /printer_select -->

							<?php
						}
						?>

					</div>

				</div>
				<!-- /.box -->

			</div>
			<!-- /.col -->
		</div>
		<!-- /.row -->
	</section>
	<!-- /.content -->
</div>
<script src="/assets/js/moment.min.js"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript" src="/assets/js/tooltipster.bundle.min.js"></script>

<?= CommonService::barcodeScripts(); ?>



<script type="text/javascript">
	let searchExecuted = false;
	let startDate = "";
	let endDate = "";
	let selectedTests = [];
	let selectedTestsId = [];
	let oTable = null;

	$(document).ready(function () {

		$("#batchCode").autocomplete({
			source: function (request, response) {
				// Fetch data
				$.ajax({
					url: "/batch/getBatchCodeHelper.php",
					type: 'post',
					dataType: "json",
					data: {
						search: request.term,
						type: 'vl'
					},
					success: function (data) {
						response(data);
					}

				});
			}
		});

		<?php
		if (isset($_GET['barcode']) && $_GET['barcode'] == 'true') {
			echo "printBarcodeLabel(" . _jsEscape($_GET['s'] ?? '') . ', '
			    . _jsEscape($_GET['f'] ?? '') . ', '
			    . _jsEscape($_GET['p'] ?? '') . ');';
		}
		?>
		$("#facilityName").select2({
			placeholder: "<?php echo _jsTranslate("Select Facilities"); ?>"
		});
		$("#vlLab").select2({
			placeholder: "<?php echo _jsTranslate("Select Testing Lab"); ?>"
		});
		$("#status").select2({
			placeholder: "<?php echo _jsTranslate("Select Status"); ?>",
			allowClear: true
		});
		$('#sampleCollectionDate, #sampleReceivedDateAtLab, #sampleTestedDate, #printDate, #requestCreatedDatetime').daterangepicker({
			locale: {
				cancelLabel: "<?= _translate("Clear", true); ?>",
				format: 'DD-MMM-YYYY',
				separator: ' to ',
			},
			showDropdowns: true,
			alwaysShowCalendars: false,
			startDate: moment().subtract(28, 'days'),
			endDate: moment(),
			maxDate: moment(),
			ranges: {
				'Today': [moment(), moment()],
				'Yesterday': [moment().subtract(1, 'days'), moment().subtract(1, 'days')],
				'Last 7 Days': [moment().subtract(6, 'days'), moment()],
				'This Month': [moment().startOf('month'), moment().endOf('month')],
				'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')],
				'Last 30 Days': [moment().subtract(29, 'days'), moment()],
				'Last 90 Days': [moment().subtract(89, 'days'), moment()],
				'Last 120 Days': [moment().subtract(119, 'days'), moment()],
				'Last 180 Days': [moment().subtract(179, 'days'), moment()],
				'Last 12 Months': [moment().subtract(12, 'month').startOf('month'), moment().endOf('month')],
				'Previous Year': [moment().subtract(1, 'year').startOf('year'), moment().subtract(1, 'year').endOf('year')],
				'Current Year To Date': [moment().startOf('year'), moment()]
			}
		},
			function (start, end) {
				startDate = start.format('YYYY-MM-DD');
				endDate = end.format('YYYY-MM-DD');
			});
		<?php if ((!empty($_GET['daterange']) && isset($_GET['type']) && $_GET['type'] == 'rejection')) { ?>
			$('#sampleReceivedDateAtLab, #sampleTestedDate, #printDate, #requestCreatedDatetime').val("");
			$('#sampleCollectionDate').val(<?= _jsEscape($_GET['daterange'] ?? '') ?>);
		<?php } else { ?>
			$('#sampleCollectionDate, #sampleReceivedDateAtLab, #sampleTestedDate, #printDate, #requestCreatedDatetime').val("");
		<?php } ?>



		loadVlRequestData();

		$(".showhideCheckBox").change(function () {
			if ($(this).attr('checked')) {
				idpart = $(this).attr('data-showhide');
				$("#" + idpart + "-sort").show();
			} else {
				idpart = $(this).attr('data-showhide');
				$("#" + idpart + "-sort").hide();
			}
		});

		$("#showhide").hover(function () { }, function () {
			$(this).fadeOut('slow')
		});
		var i = '<?php echo _jsStringEscape($i); ?>';
		for (colNo = 0; colNo <= i; colNo++) {
			$("#iCol" + colNo).attr("checked", oTable.fnSettings().aoColumns[parseInt(colNo)].bVisible);
			if (oTable.fnSettings().aoColumns[colNo].bVisible) {
				$("#iCol" + colNo + "-sort").show();
			} else {
				$("#iCol" + colNo + "-sort").hide();
			}
		}
		$("#advancedFilters input, #advancedFilters select").on("change", function () {
			searchExecuted = false;
		});

		initNeedsAttention();

	});

	// The card starts hidden and is shown here, once the stored dismissal has been
// read: rendering it and then hiding it would flash the thing someone dismissed
// on every page load.
//
// What is remembered is the signature of what was wrong, not "hidden". If a
// count moves or a new kind of problem appears the signature changes, and the
// card returns rather than staying dismissed on the strength of a decision
// about a different day.
var NEEDS_ATTENTION_KEY = 'vlNeedsAttentionDismissed.' + window.IntelisUserKey;

function initNeedsAttention() {
	var card = document.getElementById('needsAttention');
	if (!card) {
		return;
	}
	var dismissed = StorageHelper.getFromLocalStorage(NEEDS_ATTENTION_KEY);
	if (dismissed !== card.getAttribute('data-signature')) {
		card.style.display = '';
	}
}

function dismissNeedsAttention() {
	var card = document.getElementById('needsAttention');
	if (!card) {
		return;
	}
	StorageHelper.storeInLocalStorage(NEEDS_ATTENTION_KEY, card.getAttribute('data-signature'));
	$(card).slideUp(150);
}

// Shows the records behind one Needs attention row: the grid filters to them
// rather than the card duplicating a listing that already exists.
function showDataIssue(issueKey) {
	$('#dataIssue').val(issueKey);
	$('#vlRequestDataTable').DataTable().draw();
	document.getElementById('vlRequestDataTable').scrollIntoView({ behavior: 'smooth', block: 'start' });
}

function clearDataIssue() {
	if ($('#dataIssue').val() === '') {
		return;
	}
	$('#dataIssue').val('');
	$('#vlRequestDataTable').DataTable().draw();
}

function fnShowHide(iCol) {
		var bVis = oTable.fnSettings().aoColumns[iCol].bVisible;
		oTable.fnSetColumnVis(iCol, bVis ? false : true);
	}

	function loadVlRequestData() {

		oTable = $('#vlRequestDataTable').dataTable({
			"bJQueryUI": false,
			"bAutoWidth": false,
			"bInfo": true,
			"bScrollCollapse": true,
			//"bStateSave" : true,
			"bRetrieve": true,
			"aoColumns": [

				{
					"sClass": "center"
				},
				<?php if (!$general->isStandaloneInstance()) { ?> {
						"sClass": "center"
					},
				<?php } ?> {
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				<?php
				if ($formId == COUNTRY\CAMEROON) {
					echo '{
						"sClass": "center",
						"bVisible": false
					},
					{
						"sClass": "center",
						"bVisible": false
					},';
				}
				?> {
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				{
					"sClass": "center"
				},
				<?php if (_isAllowed("/vl/requests/editVlRequest.php") && !$hidesrcofreq) { ?> {
						"sClass": "center",
						"bSortable": false
					},
				<?php } ?>
			],
			"order": [
				[<?= $lastModifiedColumnPosition; ?>, "desc"],
				[<?= $sampleColumnToSort; ?>, "desc"]
			],
			"fnDrawCallback": function () {
				var checkBoxes = document.getElementsByName("chk[]");
				len = checkBoxes.length;
				for (c = 0; c < len; c++) {
					if (jQuery.inArray(checkBoxes[c].id, selectedTestsId) != -1) {
						checkBoxes[c].setAttribute("checked", true);
					}
				}
				$('.top-tooltip').tooltipster({
					contentAsHTML: true
				});
			},
			"bProcessing": true,
			"bServerSide": true,
			"sAjaxSource": "/vl/requests/get-request-list.php",
			"fnServerData": function (sSource, aoData, fnCallback) {
				aoData.push({
					"name": "dataIssue",
					"value": $("#dataIssue").val()
				});
				aoData.push({
					"name": "batchCode",
					"value": $("#batchCode").val()
				});
				aoData.push({
					"name": "sampleCollectionDate",
					"value": $("#sampleCollectionDate").val()
				});
				aoData.push({
					"name": "requestCreatedDatetime",
					"value": $("#requestCreatedDatetime").val()
				});
				aoData.push({
					"name": "facilityName",
					"value": $("#facilityName").val()
				});
				aoData.push({
					"name": "sampleType",
					"value": $("#sampleType").val()
				});
				aoData.push({
					"name": "district",
					"value": $("#district").val()
				});
				aoData.push({
					"name": "printDate",
					"value": $("#printDate").val()
				});
				aoData.push({
					"name": "vLoad",
					"value": $("#vLoad").val()
				});

				aoData.push({
					"name": "communitySample",
					"value": $("#communitySample").val()
				});
				aoData.push({
					"name": "vlLab",
					"value": $("#vlLab").val()
				});
				aoData.push({
					"name": "gender",
					"value": $("#gender").val()
				});
				aoData.push({
					"name": "status",
					"value": $("#status").val()
				});
				aoData.push({
					"name": "showReordSample",
					"value": $("#showReordSample").val()
				});
				aoData.push({
					"name": "patientPregnant",
					"value": $("#patientPregnant").val()
				});
				aoData.push({
					"name": "breastFeeding",
					"value": $("#breastFeeding").val()
				});
				aoData.push({
					"name": "fundingSource",
					"value": $("#fundingSource").val()
				});
				aoData.push({
					"name": "implementingPartner",
					"value": $("#implementingPartner").val()
				});
				aoData.push({
					"name": "state",
					"value": $("#state").val()
				});
				aoData.push({
					"name": "reqSampleType",
					"value": $("#requestSampleType").val()
				});
				aoData.push({
					"name": "sampleReceivedDateAtLab",
					"value": $("#sampleReceivedDateAtLab").val()
				});
				aoData.push({
					"name": "sampleTestedDate",
					"value": $("#sampleTestedDate").val()
				});
				aoData.push({
					"name": "srcOfReq",
					"value": $("#srcOfReq").val()
				});
				aoData.push({
					"name": "dateRangeModel",
					"value": <?= _jsEscape((string) $dateRange); ?>
				});
				aoData.push({
					"name": "patientId",
					"value": $("#patientId").val()
				});
				aoData.push({
					"name": "patientName",
					"value": $("#patientName").val()
				});
				aoData.push({
					"name": "labIdModel",
					"value": <?= _jsEscape((string) $labName); ?>
				});
				aoData.push({
					"name": "srcOfReqModel",
					"value": <?= _jsEscape((string) $srcOfReq); ?>
				});
				aoData.push({
					"name": "srcStatus",
					"value": <?= _jsEscape((string) $srcStatus); ?>
				});
				aoData.push({
					"name": "hidesrcofreq",
					"value": '<?php echo _jsStringEscape($hidesrcofreq); ?>'
				});
				aoData.push({
					"name": "recencySamples",
					"value": $("#recencySamples").val()
				});
				aoData.push({
					"name": "rejectedSamples",
					"value": $("#rejectedSamples").val()
				});
				aoData.push({
					"name": "manifestCode",
					"value": $("#manifestCode").val()
				});
				aoData.push({
					"name": "groupingFilter",
					"value": $("#groupingFilter").val()
				});
				$.ajax({
					"dataType": 'json',
					"type": "POST",
					"url": sSource,
					"data": aoData,
					"success": fnCallback
				});
			}
		});
	}

	function searchVlRequestData() {
		searchExecuted = true;
		$.blockUI();
		oTable.fnDraw();
		$.unblockUI();
	}

	function loadVlRequestStateDistrict() {
		oTable.fnDraw();
	}

	function toggleTest(obj) {
		if ($(obj).is(':checked')) {
			if ($.inArray(obj.value, selectedTests) == -1) {
				selectedTests.push(obj.value);
				selectedTestsId.push(obj.id);
			}
		} else {
			selectedTests.splice($.inArray(obj.value, selectedTests), 1);
			selectedTestsId.splice($.inArray(obj.id, selectedTestsId), 1);
			$("#checkTestsData").attr("checked", false);
		}
		$("#checkedTests").val(selectedTests.join());
		if (selectedTests.length != 0) {
			$("#status").prop('disabled', false);
		} else {
			$("#status").prop('disabled', true);
		}
	}

	function toggleAllVisible() {
		//alert(tabStatus);
		$(".checkTests").each(function () {
			$(this).prop('checked', false);
			selectedTests.splice($.inArray(this.value, selectedTests), 1);
			selectedTestsId.splice($.inArray(this.id, selectedTestsId), 1);
			$("#status").prop('disabled', true);
		});
		if ($("#checkTestsData").is(':checked')) {
			$(".checkTests").each(function () {
				$(this).prop('checked', true);
				selectedTests.push(this.value);
				selectedTestsId.push(this.id);
			});
			$("#status").prop('disabled', false);
		} else {
			$(".checkTests").each(function () {
				$(this).prop('checked', false);
				selectedTests.splice($.inArray(this.value, selectedTests), 1);
				selectedTestsId.splice($.inArray(this.id, selectedTestsId), 1);
				$("#status").prop('disabled', true);
			});
		}
		$("#checkedTests").val(selectedTests.join());
	}

	function submitTestStatus() {
		var stValue = $("#status").val();
		var testIds = $("#checkedTests").val();
		if (stValue != '' && testIds != '') {
			conf = confirm("<?= _translate("Are you sure you want to modify the sample status?", true); ?>");
			if (conf) {
				$.post("/vl/results/updateTestStatus.php", {
					status: stValue,
					id: testIds,
					format: "html"
				},
					function (data) {
						if (data != "") {
							$("#checkedTests").val('');
							selectedTests = [];
							selectedTestsId = [];
							$("#checkTestsData").attr("checked", false);
							$("#status").val('');
							$("#status").prop('disabled', true);
							oTable.fnDraw();
							alert("<?php echo _jsTranslate("Updated successfully."); ?>");
						}
					}).fail(function (xhr) {
						$.unblockUI();
						alert(ajaxErrorMessage(xhr, "<?= _jsTranslate('The change could not be saved.'); ?>"));
					});
			}
		} else {
			alert("<?php echo _jsTranslate("Please checked atleast one checkbox."); ?>");
		}
	}

	function exportTestRequests() {

		// No blocking overlay: progress shows in the export tray instead.
		if (searchExecuted === false) {
			searchExecuted = true;
			oTable.fnDraw();
		}
		// Runs in the background with a progress tray; the file downloads when ready,
		// even if the user has moved on to another page by then.
		IntelisExport.start("/vl/requests/export-vl-requests.php", {
			reqSampleType: $('#requestSampleType').val(),
			patientInfo: $('#patientInfo').val(),
			withDetails: $('#withDetails').is(':checked') ? 'yes' : 'no',
		}, <?= json_encode(_translate("VL Requests Export")) ?>);
	}

	<?php if ($general->isLISInstance()) { ?>
		let remoteURL = '<?php echo _jsStringEscape($general->getRemoteURL()); ?>';

		function forceResultSync(sampleCode) {
			$.blockUI({
				message: "<h3><?php echo _jsTranslate("Trying to sync"); ?> " + sampleCode + "<br><?php echo _translate("Please wait", true); ?>...</h3>"
			});

			if (remoteSync && remoteURL != null && remoteURL != '') {
				var jqxhr = $.ajax({
					url: "/tasks/remote/results-sender.php?sampleCode=" + encodeURIComponent(sampleCode) + "&forceSyncModule=vl",
				})
					.done(function (data) {
						//console.log(data);
						//alert( "success" );
					})
					.fail(function () {
						$.unblockUI();
					})
					.always(function () {
						oTable.fnDraw();
						$.unblockUI();
					});
			}
		}
	<?php } ?>

	function receiveEMRDataFromFHIR() {
		$.blockUI({
			message: "<h3><?php echo _jsTranslate("Trying to sync from EMR/FHIR"); ?> " + "<br><?php echo _translate("Please wait", true); ?>...</h3>"
		});


		var jqxhr = $.ajax({
			url: "/vl/interop/fhir/vl-receive.php",
		})
			.done(function (data) {
				//console.log(data);
				//alert( "success" );
				$.unblockUI();
				//alert(data.processed + " records added from EMR/FHIR");
				alert("EMR/FHIR sync completed");
				if (data.error) {
					alert(data.error);
				}
				oTable.fnDraw();
				$.unblockUI();
			})
			.fail(function () {
				$.unblockUI();
			})
			.always(function () {
				oTable.fnDraw();
				$.unblockUI();
			});

	}

	function sendEMRDataToFHIR() {
		$.blockUI({
			message: "<h3><?php echo _jsTranslate("Trying to sync to EMR/FHIR"); ?> " + "<br><?php echo _translate("Please wait", true); ?>...</h3>"
		});

		var jqxhr = $.ajax({
			url: "/vl/interop/fhir/vl-send.php",
		})
			.done(function (data) {
				////console.log(data);
				//alert( "success" );
				$.unblockUI();
				alert(data.processed + " records sent to EMR/FHIR");
				if (data.error) {
					alert(data.error);
				}
				oTable.fnDraw();
				$.unblockUI();
			})
			.fail(function () {
				$.unblockUI();
			})
			.always(function () {
				oTable.fnDraw();
				$.unblockUI();
			});

	}

	function getByProvince(provinceId) {
		$("#district").html('');
		$("#facilityName").html('');
		$("#vlLab").html('');
		$.post("/common/get-by-province-id.php", {
			provinceId: provinceId,
			districts: true,
			facilities: true,
		},
			function (data) {
				Obj = $.parseJSON(data);
				$("#district").html(Obj['districts']);
				$("#facilityName").html(Obj['facilities']);
				$("#vlLab").html(Obj['labs']);
			});
	}

	function getByDistrict(districtId) {
		$("#facilityName").html('');
		$("#vlLab").html('');
		$.post("/common/get-by-district-id.php", {
			districtId: districtId,
			facilities: true,
			labs: true,
		},
			function (data) {
				Obj = $.parseJSON(data);
				$("#facilityName").html(Obj['facilities']);
				$("#vlLab").html(Obj['labs']);
			});
	}

	function hideFemaleDetails(value) {
		if (value == 'female') {
			$("#patientPregnant").attr("disabled", false);
			$("#breastFeeding").attr("disabled", false);
		} else {
			$('select#patientPregnant').val('');
			$('select#breastFeeding').val('');
			$("#patientPregnant").attr("disabled", true);
			$("#breastFeeding").attr("disabled", true);
		}
	}
</script>
<?php
// The Reject button sits in the Action column, which needs the request edit privilege
if (_isAllowed("/vl/requests/editVlRequest.php") && !$hidesrcofreq) {
	require_once APPLICATION_PATH . '/vl/requests/_reject-sample-modal.php';
}
require_once APPLICATION_PATH . '/footer.php';
