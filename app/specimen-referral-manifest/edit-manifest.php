<?php

use App\Services\TestsService;
use App\Services\UsersService;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;

$title = _translate("Edit Specimen Referral Manifest");
require_once APPLICATION_PATH . '/header.php';


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

$usersList = [];
$users = $usersService->getActiveUsers();
foreach ($users as $u) {
	$usersList[$u["user_id"]] = $u['user_name'];
}


// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = isset($_GET['id']) ? base64_decode((string) $_GET['id']) : null;
$m = $module = $_GET['t'] ?? 'vl';

$pQuery = "SELECT * FROM specimen_manifests WHERE manifest_id = ?";
$pResult = $db->rawQueryOne($pQuery, [$id]);
// The saved user stays an option, or saving the page would blank it
$usersList = $usersService->withSavedUsers($usersList, [$pResult['added_by'] ?? null]);
// The manifest's own module, not the link's: the labs listed and the module the
// save checks them against have to be the manifest's.
if (!empty($pResult['module'])) {
	$m = $module = $pResult['module'];
}

// Once the lab has the package, its contents are settled. A dispatched manifest
// stays editable: printing marks it dispatched, and a manifest is often
// corrected and printed again before it leaves.
// Lab isolation (cloud-LIS): a lab opens only a manifest bound for it. The
// save refuses the same way.
$notOurs = $general->labScopeWhere('') !== ''
	&& (int) ($pResult['lab_id'] ?? 0) > 0
	&& (int) $pResult['lab_id'] !== (int) ($_SESSION['labId'] ?? 0);
if ($notOurs || empty($pResult) || ($pResult['manifest_status'] ?? null) === TestRequestsService::MANIFEST_RECEIVED) {
	header("Location:/specimen-referral-manifest/view-manifests.php?t=" . $module);
	exit;
}

// The manifest's own lab stays listed even if it has since been deactivated:
// without it the lab could not be kept, and changing it empties the manifest.
$testingLabs = $facilitiesService->getTestingLabs($m, alwaysIncludeLabId: $pResult['lab_id'] ?? null);

// This manifest's own choice, or the module's setting for one saved before it.
$showPatientNames = ContainerRegistry::get(TestRequestsService::class)
	->showsPatientNamesOnManifest((string) $module, $pResult) ? 'yes' : 'no';
$facilities = $facilitiesService->getHealthFacilities($module);


$testTypeResult = null;
if ($module == 'generic-tests') {

	$testQuery = "SELECT * FROM form_generic WHERE sample_package_id = ?";
	$testType = $db->rawQueryOne($testQuery, [$pResult['manifest_id']]);


	$testTypeQuery = "SELECT * FROM r_test_types
					WHERE test_status='active' ORDER BY test_standard_name ASC";
	$testTypeResult = $db->rawQuery($testTypeQuery);
}
?>
<link href="/assets/css/multi-select.css" rel="stylesheet" />
<style>
	.select2-selection__choice {
		color: #000000 !important;
	}

	#ms-sampleCode {
		width: 110%;
	}

	.showFemaleSection {
		display: none;
	}

	#sortableRow {
		list-style-type: none;
		margin: 30px 0px 30px 0px;
		padding: 0;
		width: 100%;
		text-align: center;
	}

	#sortableRow li {
		color: #333 !important;
		font-size: 16px;
	}

	#alertText {
		text-shadow: 1px 1px #eee;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-pen-to-square"></em>
			<?= _translate("Edit Specimen Referral Manifest"); ?><?= TestsService::moduleHeadingTag($module); ?>
		</h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em>
					<?= _translate("Home"); ?>
				</a></li>
			<li><a href="/specimen-referral-manifest/view-manifests.php">
					<?= _translate("Manage Specimen Referral Manifest"); ?>
				</a></li>
			<li class="active">
				<?= _translate("Edit Specimen Referral Manifest"); ?>
			</li>
		</ol>
	</section>
	<!-- Main content -->
	<section class="content">
		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
					<?= _translate("indicates required fields"); ?> &nbsp;</div>
			</div>

			<!-- form start -->
			<form class="form-horizontal" method="post" name="editManifestForm" id="editManifestForm" autocomplete="off"
				action="/specimen-referral-manifest/edit-manifest-helper.php">
				<div class="box-body">
					<?php
					if ($module == 'generic-tests') { ?>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="testType" class="col-lg-4 control-label">
										<?= _translate("Test Type"); ?>
									</label>
									<div class="col-lg-7" style="margin-left:3%;">
										<select disabled="disabled" class="form-control select2" name="testType"
											id="testType" title="<?= _htmlTranslate("Select test type"); ?>" style="width:100%;"
											onchange="getManifestCodeForm(this.value)">
											<option value=""> -- Select -- </option>
											<?php foreach ($testTypeResult as $testTypeInfo) { ?>
												<option value="<?php echo _sanitizeOutput($testTypeInfo['test_type_id']) ?>"
													data-short="<?php echo _sanitizeOutput($testTypeInfo['test_short_code']); ?>" <?php echo ($testType['test_type'] == $testTypeInfo['test_type_id']) ? "selected='selected'" : ""; ?>>
													<?php echo $testTypeInfo['test_standard_name'] ?>
												</option>
											<?php } ?>
										</select>
									</div>
								</div>
							</div>
						</div>
					<?php } ?>

					<div class="row">
						<div class="col-md-6">
							<div class="form-group">
								<label for="packageCode"
									class="col-lg-4 control-label"><?= _translate("Manifest Code"); ?> <span
										class="mandatory">*</span></label>
								<div class="col-lg-7" style="margin-left:3%;">
									<input type="text" class="form-control isRequired" id="packageCode"
										name="packageCode" placeholder="<?= _htmlTranslate("Manifest Code"); ?>" title="
									<?= _htmlTranslate("Enter manifest code"); ?>" readonly
										value="<?php echo _sanitizeOutput(strtoupper((string) $pResult['manifest_code'])); ?>" />
								</div>
							</div>
						</div>

						<div class="col-md-6">
							<div class="form-group">
								<label for="packageCode"
									class="col-lg-4 control-label"><?= _translate("Testing Lab"); ?> :</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<select class="form-control" id="testingLab" name="testingLab"
										title="<?= _htmlTranslate("Choose one test lab"); ?>"
										data-saved-lab="<?= _sanitizeOutput((string) ($pResult['lab_id'] ?? '')); ?>"
										onchange="changeTestingLab(this);">
										<?= $general->generateSelectOptions($testingLabs, $pResult['lab_id'], '-- Select --'); ?>
									</select>
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group">
								<label for="packageCode"
									class="col-lg-4 control-label"><?= _translate("Manifest Status"); ?> <span
										class="mandatory">*</span></label>
								<div class="col-lg-7" style="margin-left:3%;">
									<select class="form-control isRequired" name="packageStatus" id="packageStatus"
										title="<?= _htmlTranslate("Select manifest status"); ?>"
										readonly="readonly">
										<option value="">-- Select --</option>
										<option value="pending" <?php echo ($pResult['manifest_status'] == 'pending') ? "selected='selected'" : ''; ?>><?= _translate("Pending"); ?></option>
										<option value="dispatch" <?php echo ($pResult['manifest_status'] == 'dispatch') ? "selected='selected'" : ''; ?>><?= _translate("Dispatch"); ?></option>
										<option value="received" <?php echo ($pResult['manifest_status'] == 'received') ? "selected='selected'" : ''; ?>><?= _translate("Received"); ?></option>
									</select>
								</div>
							</div>
						</div>
						<div class="col-md-6">
							<div class="form-group">
								<label for="operator" class="col-lg-4 control-label">
									<?php echo _translate("Operator/Technician"); ?>
								</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<select class="form-control select2" id="operator" name="operator"
										title="<?= _htmlTranslate("Choose one Operator/Technician"); ?>">
										<?= $general->generateSelectOptions($usersList, $pResult['added_by'], '-- Select --'); ?>
									</select>
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group">
								<label for="facility" class="col-lg-4 control-label">
									<?php echo _translate("Sample Collection Point"); ?>
								</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<select class="form-control select2" id="facility" name="facility"
										title="<?= _htmlTranslate("Choose one sample collection point"); ?>">
										<?= $general->generateSelectOptions($facilities, null, '-- Select --'); ?>
									</select>
								</div>
							</div>
						</div>
						<div class="col-md-6">
							<div class="form-group">
								<label for="sampleType" class="col-lg-4 control-label">
									<?php echo _translate("Sample Type"); ?>
								</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<select class="form-control select2" id="sampleType" name="sampleType"
										title="<?= _htmlTranslate("Choose Sample Type"); ?>">
										<?= $general->generateSelectOptions($sampleTypes, null, '-- Select --'); ?>
									</select>
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group">
								<label for="daterange" class="col-lg-4 control-label">
									<?php echo _translate("Sample Collection Date Range"); ?>
								</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<input type="text" class="form-control" id="daterange" name="daterange"
										placeholder="<?php echo _htmlTranslate('Sample Collection Date Range'); ?>"
										title="<?= _htmlTranslate("Choose one sample collection date range"); ?>">
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group">
								<label for="showPatientNames" class="col-lg-4 control-label">
									<?= _translate("Show patient names on the printed manifest"); ?>
								</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<select class="form-control" id="showPatientNames" name="showPatientNames"
										title="<?= _htmlTranslate("Choose whether the printed manifest shows patient names"); ?>">
										<option value="yes" <?= $showPatientNames === 'yes' ? 'selected' : ''; ?>><?= _translate("Yes"); ?></option>
										<option value="no" <?= $showPatientNames === 'no' ? 'selected' : ''; ?>><?= _translate("No"); ?></option>
									</select>
								</div>
							</div>
						</div>
					</div>
					<div class="row">
						<div class="col-md-12 text-center">
							<div class="form-group">
								<a class="btn btn-primary" href="javascript:void(0);" title="<?= _htmlTranslate("Select testing lab"); ?>"
									onclick="getSamplesForManifest();return false;"><?= _htmlTranslate("Search"); ?> </a>
								<a href="javascript:void(0);" class="btn btn-default" onclick="clearSelection();">
									<?= _htmlTranslate("Clear"); ?></a>
							</div>
						</div>
					</div>

					<br>
					<div class="row">
						<div class="col-md-6">
							<div class="form-group">
								<label for="reasonForChange" class="col-lg-4 control-label">
									<?php echo _translate("Reason for changing manifest"); ?><span
										class="mandatory">*</span>
								</label>
								<div class="col-lg-7" style="margin-left:3%;">
									<textarea class="form-control isRequired" id="reasonForChange"
										name="reasonForChange"
										placeholder="<?php echo _htmlTranslate('Reason for changing this manifest'); ?>"
										title="Enter the Reason for changing this manifest"></textarea>
								</div>
							</div>
						</div>
					</div>
					<br>
					<div class="row" id="sampleDetails">

					</div>
					<div class="row" id="alertText" style="font-size:18px;"></div>
				</div>
		</div>
		<!-- /.box-body -->
		<div class="box-footer">
			<input type="hidden" name="selectedSample" id="selectedSample" />
			<input type="hidden" name="samplesListedForLab" id="samplesListedForLab" />
			<input type="hidden" name="packageId" id="packageId" value="<?php echo _sanitizeOutput($pResult['manifest_id']); ?>" />
			<input type="hidden" class="form-control isRequired" id="module" name="module" placeholder="" title=""
				readonly value="<?= _sanitizeOutput((string) $module); ?>" />
			<a id="packageSubmit" class="btn btn-primary" href="javascript:void(0);"
				onclick="validateNow();return false;"><?= _translate("Submit"); ?></a>
			<a href="/specimen-referral-manifest/view-manifests.php" class="btn btn-default"> <?= _translate("Cancel"); ?></a>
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
<script src="/assets/js/moment.min.js"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script src="/assets/js/jquery.multi-select.js"></script>
<script src="/assets/js/jquery.quicksearch.js"></script>
<script type="text/javascript">
	noOfSamples = 100;

	function validateNow() {
		var selVal = [];
		$('#search_to option').each(function (i, selected) {
			selVal[i] = $(selected).val();
		});
		const sqids = new Sqids()
		$("#selectedSample").val(sqids.encode(selVal));
		if (selVal == "") {
			alert("<?= _translate("Please select one or more samples", true); ?>");
			return false;
		}
		// The list must be the one for the lab now selected; the save checks too.
		const listedLab = $('#sampleDetails').data('lab');
		if (listedLab == null || String(listedLab) !== String($('#testingLab').val())) {
			alert("<?= _translate("The sample list is still loading for the selected testing lab. Please wait and try again.", true); ?>");
			return false;
		}
		$('#samplesListedForLab').val(listedLab);
		flag = deforayValidator.init({
			formId: 'editManifestForm'
		});

		if (flag) {
			$.blockUI();
			document.getElementById('editManifestForm').submit();
		}
	}

	$(document).ready(function () {
		$('#daterange').val('');
		$('#daterange').daterangepicker({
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
				'Last 30 Days': [moment().subtract(29, 'days'), moment()],
				'This Month': [moment().startOf('month'), moment().endOf('month')],
				'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')],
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

		$("#daterange").val("");
		getSamplesForManifest();

		$(".select2").select2();
		$(".select2").select2({
			tags: true
		});


		$('.search').multiSelect({
			selectableHeader: "<input type='text' class='search-input form-control' autocomplete='off' placeholder='Enter Sample ID'>",
			selectionHeader: "<input type='text' class='search-input form-control' autocomplete='off' placeholder='Enter Sample ID'>",
			afterInit: function (ms) {
				var that = this,
					$selectableSearch = that.$selectableUl.prev(),
					$selectionSearch = that.$selectionUl.prev(),
					selectableSearchString = '#' + that.$container.attr('id') + ' .ms-elem-selectable:not(.ms-selected)',
					selectionSearchString = '#' + that.$container.attr('id') + ' .ms-elem-selection.ms-selected';

				that.qs1 = $selectableSearch.quicksearch(selectableSearchString)
					.on('keydown', function (e) {
						if (e.which === 40) {
							that.$selectableUl.focus();
							return false;
						}
					});

				that.qs2 = $selectionSearch.quicksearch(selectionSearchString)
					.on('keydown', function (e) {
						if (e.which == 40) {
							that.$selectionUl.focus();
							return false;
						}
					});
			},
			afterSelect: function () {
				//button disabled/enabled
				if (this.qs2.cache().matchedResultsCount == noOfSamples) {
					alert("You have selected maximum number of samples - " + this.qs2.cache().matchedResultsCount);
					$("#packageSubmit").attr("disabled", false);
					$("#packageSubmit").css("pointer-events", "auto");
				} else if (this.qs2.cache().matchedResultsCount <= noOfSamples) {
					$("#packageSubmit").attr("disabled", false);
					$("#packageSubmit").css("pointer-events", "auto");
				} else if (this.qs2.cache().matchedResultsCount > noOfSamples) {
					alert("You have already selected Maximum no. of sample " + noOfSamples);
					$("#packageSubmit").attr("disabled", true);
					$("#packageSubmit").css("pointer-events", "none");
				}
				this.qs1.cache();
				this.qs2.cache();
			},
			afterDeselect: function () {
				//button disabled/enabled
				if (this.qs2.cache().matchedResultsCount == 0) {
					//$("#packageSubmit").attr("disabled", true);
					//$("#packageSubmit").css("pointer-events", "none");
				} else if (this.qs2.cache().matchedResultsCount == noOfSamples) {
					alert("You have selected maximum number of samples - " + this.qs2.cache().matchedResultsCount);
					$("#packageSubmit").attr("disabled", false);
					$("#packageSubmit").css("pointer-events", "auto");
				} else if (this.qs2.cache().matchedResultsCount <= noOfSamples) {
					$("#packageSubmit").attr("disabled", false);
					$("#packageSubmit").css("pointer-events", "auto");
				} else if (this.qs2.cache().matchedResultsCount > noOfSamples) {
					$("#packageSubmit").attr("disabled", true);
					$("#packageSubmit").css("pointer-events", "none");
				}
				this.qs1.cache();
				this.qs2.cache();
			}
		});
		$('#select-all-samplecode').click(function () {
			$('#sampleCode').multiSelect('select_all');
			return false;
		});
		$('#deselect-all-samplecode').click(function () {
			$('#sampleCode').multiSelect('deselect_all');
			$("#packageSubmit").attr("disabled", true);
			$("#packageSubmit").css("pointer-events", "none");
			return false;
		});
	});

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
			function (data) {
				if (data === '1') {
					alert(alrt);
					duplicateName = false;
					document.getElementById(obj.id).value = "";
				}
			});
	}

	// Only the latest request's list is shown. A slower response for a lab the
	// user already moved away from would otherwise replace it, and saving
	// rewrites the manifest from that list, dropping samples nobody removed.
	let samplesRequest = 0;

	function getSamplesForManifest() {
		if ($('#testingLab').val() != '') {
			const request = ++samplesRequest;
			const lab = String($('#testingLab').val());
			$('#sampleDetails').data('lab', null);
			$.blockUI();

			$.post("/specimen-referral-manifest/get-samples-for-manifest.php", {
				module: $("#module").val(),
				testType: $("#testType").val(),
				testingLab: $('#testingLab').val(),
				facility: $('#facility').val(),
				daterange: $('#daterange').val(),
				sampleType: $('#sampleType').val(),
				pkgId: $('#packageId').val(),
				operator: $('#operator').val()
			},
				function (data) {
					if (request !== samplesRequest) {
						return;
					}
					if (data != "") {
						$("#sampleDetails").html(data).data('lab', lab);
						$("#packageSubmit").attr("disabled", true);
						$("#packageSubmit").css("pointer-events", "none");
					}
				}).always(function () {
					if (request === samplesRequest) {
						$.unblockUI();
					}
				});
		} else {
			alert("<?= _translate("Please select the Testing Lab", true); ?>");
		}
	}

	// A manifest travels to one testing lab, so changing the lab empties it: the
	// samples listed next are the new lab's, and the old lab's samples come off
	// this manifest on save. No sample is moved to another lab from here.
	function changeTestingLab(select) {
		const previous = $(select).data('current-lab') ?? $(select).data('saved-lab');
		if (String(select.value) === String(previous)) {
			return;
		}
		if (String(select.value) !== String($(select).data('saved-lab'))
			&& !confirm("<?= _translate("Changing the testing lab removes the samples now on this manifest. Only samples of the new testing lab can be added. Continue?", true); ?>")) {
			select.value = previous;
			return;
		}
		$(select).data('current-lab', select.value);
		getSamplesForManifest();
	}

	function clearSelection() {
		//$('#testingLab').val('').trigger('change');
		getSamplesForManifest();
	}
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
