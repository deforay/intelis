<?php

use App\Services\UsersService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;

$title = _translate("Manage Sample Status");

require_once APPLICATION_PATH . '/header.php';


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);
$healthFacilites = $facilitiesService->getHealthFacilities('vl');

$facilitiesDropdown = $general->generateSelectOptions($healthFacilites, null, "-- Select --");

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);
$userInfo = $usersService->getActiveLabScopedUsers();

$sQuery = "SELECT * FROM r_vl_sample_type";
$sResult = $db->rawQuery($sQuery);

$batQuery = "SELECT batch_code FROM batch_details where test_type = 'vl' AND batch_status='completed'";
$batResult = $db->rawQuery($batQuery);

$rejectionTypeQuery = "SELECT DISTINCT rejection_type FROM r_vl_sample_rejection_reasons WHERE rejection_reason_status ='active'";
$rejectionTypeResult = $db->rawQuery($rejectionTypeQuery);

//sample rejection reason
$rejectionQuery = "SELECT * FROM r_vl_sample_rejection_reasons where rejection_reason_status = 'active'";
$rejectionResult = $db->rawQuery($rejectionQuery);

$rejectionReason = '<option value="">-- ' . _translate("Select Sample Rejection Reason") . ' --</option>';
foreach ($rejectionTypeResult as $type) {
	$rejectionReason .= '<optgroup label="' . strtoupper((string) $type['rejection_type']) . '">';
	foreach ($rejectionResult as $reject) {
		if ($type['rejection_type'] == $reject['rejection_type']) {
			$rejectionReason .= '<option value="' . $reject['rejection_reason_id'] . '">' . ($reject['rejection_reason_name']) . '</option>';
		}
	}
	$rejectionReason .= '</optgroup>';
}
?>
<style>
	.select2-selection__choice {
		color: black !important;
	}

	#rejectReasonDiv {
		border: 1px solid #ecf0f5;
		box-shadow: 3px 3px 15px #000;
		background-color: #ecf0f5;
		width: 50%;
		display: none;
		padding: 10px;
		border-radius: 10px;
	}

	.arrow-right {
		width: 0;
		height: 0;
		border-top: 15px solid transparent;
		border-bottom: 15px solid transparent;
		border-left: 15px solid #ecf0f5;
		position: absolute;
		left: 100%;
		top: 24px;
	}

	/* Ensure consistent spacing */
	.bulk-actions-panel .panel-body {
		padding: 15px;
	}

	.bulk-actions-panel .row>div {
		margin-bottom: 10px;
	}

	/* Smooth transition for rejection reason */
	.bulkRejectionReason {
		transition: all 0.3s ease;
	}

	/* Ensure labels are aligned */
	.bulk-actions-panel label {
		font-weight: 600;
		margin-bottom: 5px;
		display: block;
	}

	.bulk-overwrite-option {
		display: block;
		margin-top: 6px;
		font-size: 12px;
		font-weight: 400 !important;
	}

	.bulk-overwrite-option input {
		margin-right: 6px;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-list-check"></em>
			<?php echo _translate("Manage Sample Status"); ?>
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

	<!-- for sample rejection -->
	<div id="rejectReasonDiv">
		<a href="javascript:void(0)" style="float:right;color:red;" onclick="hideReasonDiv('rejectReasonDiv')"><em
				class="fa-solid fa-xmark"></em></a>
		<div class="arrow-right"></div>
		<input type="hidden" name="statusDropDownId" id="statusDropDownId" />
		<h3 style="color:red;">
			<?php echo _translate("Choose Rejection Reason"); ?>
		</h3>
		<select name="rejectionReason" id="rejectionReason" class="form-control"
			title="<?php echo _translate('Please choose reason'); ?>" onchange="updateRejectionReasonStatus(this);">
			<option value=''>
				<?php echo _translate("-- Select --"); ?>
			</option>
			<?php echo $rejectionReason; ?>
		</select>

	</div>
	<!-- Main content -->
	<section class="content">
		<div class="row">
			<div class="col-xs-12">
				<div class="box">
					<table aria-describedby="table" class="table pageFilters" aria-hidden="true"
						style="margin-left:1%;margin-top:20px;width: 98%;">
						<tr>
							<td><strong>
									<?php echo _translate("Sample Collection Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="sampleCollectionDate" name="sampleCollectionDate"
									class="form-control daterangefield" placeholder="<?php echo _translate('Select Collection Date'); ?>"
									readonly style="width:220px;background:#fff;" />
							</td>
							<td>&nbsp;<strong>
									<?php echo _translate("Batch Code"); ?>&nbsp;:
								</strong></td>
							<td>
								<select class="form-control" id="batchCode" name="batchCode"
									title="<?php echo _translate('Please select batch code'); ?>" style="width:220px;">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<?php
									foreach ($batResult as $code) {
									?>
										<option value="<?= _escapeRequestValue($code['batch_code']); ?>"><?php echo $code['batch_code']; ?></option>
									<?php
									}
									?>
								</select>
							</td>
						</tr>
						<tr>
							<td>&nbsp;<strong>
									<?php echo _translate("Sample Type"); ?>&nbsp;:
								</strong></td>
							<td>
								<select style="width:220px;" class="form-control" id="sampleType" name="sampleType"
									title="<?php echo _translate('Please select sample type'); ?>">
									<option value="">
										<?php echo _translate("-- Select --"); ?>
									</option>
									<?php
									foreach ($sResult as $type) {
									?>
										<option value="<?= _escapeRequestValue($type['sample_id']); ?>"><?= $type['sample_name']; ?></option>
									<?php
									}
									?>
								</select>
							</td>
							<td>&nbsp;<strong>
									<?php echo _translate("Facility Name"); ?>&nbsp;:
								</strong></td>
							<td>
								<select class="form-control" id="facilityName" name="facilityName"
									title="<?php echo _translate('Please select facility name'); ?>" multiple="multiple"
									style="width:220px;">
									<?= $facilitiesDropdown; ?>
								</select>
							</td>
						</tr>
						<tr>
							<td>&nbsp;<strong>
									<?php echo _translate("Show Samples that are"); ?> &nbsp;:
								</strong></td>
							<td>
								<select class="form-control" id="statusFilter" name="statusFilter"
									title="<?php echo _translate('Please choose a status'); ?>" style="width:220px;">
									<option value="notApprovedOrRejected">
										<?php echo _translate("Not Approved/Rejected"); ?>
									</option>
									<option value="approvedOrRejected">
										<?php echo _translate("Already Approved/Rejected"); ?>
									</option>
									<option value="cancellable">
										<?php echo _translate("Available for Cancellation"); ?>
									</option>
								</select>
							</td>
							<td>&nbsp;<strong>
									<?php echo _translate("Sample Test Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="sampleTestDate" name="sampleTestDate"
									class="form-control daterangefield" placeholder="<?php echo _translate('Select Test Date'); ?>"
									readonly style="width:220px;background:#fff;" />
							</td>
						</tr>
						<tr>
							<td><strong>
									<?php echo _translate("Manifest Code"); ?>&nbsp;:
								</strong></td>
							<td>
								<?= _manifestFilter('manifestCode', 'vl', 'collection'); ?>
							</td>
						</tr>
						<tr>
							<td colspan="3">&nbsp;<input type="button" onclick="searchVlRequestData();"
									value="<?= _translate('Search'); ?>" class="btn btn-success btn-sm">
								&nbsp;<button class="btn btn-danger btn-sm" onclick="document.location.href = document.location"><span>
										<?= _translate('Reset'); ?>
									</span></button>

							</td>
						</tr>

					</table>
					<div class="box-header with-border">
						<div class="bulk-actions-panel">
							<div class="panel panel-default">
								<div class="panel-heading">
									<h4 class="panel-title">
										<?php echo _translate("Bulk Actions"); ?>
										<small style="float:right; color:#999;">
											<?php echo _translate("Select one or multiple samples to do bulk actions"); ?>
										</small>
									</h4>
								</div>
								<div class="panel-body">
									<div class="row">
										<input type="hidden" name="checkedTests" id="checkedTests" />

										<!-- Status -->
										<div class="col-md-3 col-sm-4">
											<label><?php echo _translate("Status"); ?></label>
											<select class="form-control" id="status" name="status"
												title="<?php echo _translate('Please select test status'); ?>"
												disabled="disabled" onchange="showSampleRejectionReason()">
												<option value=""><?php echo _translate("-- Select --"); ?></option>
												<option value="<?= SAMPLE_STATUS\ACCEPTED; ?>">
													<?php echo _translate("Accepted"); ?>
												</option>
												<option value="<?= SAMPLE_STATUS\REJECTED; ?>">
													<?php echo _translate("Rejected"); ?>
												</option>
												<option value="<?= SAMPLE_STATUS\LOST_OR_MISSING; ?>">
													<?php echo _translate("Lost"); ?>
												</option>
												<option value="<?= SAMPLE_STATUS\CANCELLED; ?>">
													<?php echo _translate("Cancelled"); ?>
												</option>
											</select>
										</div>

										<!-- Rejection Reason (Hidden by default) -->
										<div class="col-md-3 col-sm-4 bulkRejectionReason" style="display:none;">
											<label><?php echo _translate("Rejection Reason"); ?></label>
											<select class="form-control" id="bulkRejectionReason" name="bulkRejectionReason"
												title="<?php echo _translate('Please select rejection reason'); ?>">
												<option value=''><?php echo _translate("-- Select --"); ?></option>
												<?php echo $rejectionReason; ?>
											</select>
										</div>

										<!-- Approver -->
										<div class="col-md-2 col-sm-4 approverDiv">
											<label><?php echo _translate("Approver"); ?></label>
											<select class="form-control" id="approver" name="approver"
												title="<?php echo _translate('Please select approver'); ?>"
												disabled="disabled">
												<option value=""><?php echo _translate("-- Select --"); ?></option>
												<?php foreach ($userInfo as $userId => $userName) { ?>
													<option value="<?= htmlspecialchars((string) $userId); ?>">
														<?= htmlspecialchars((string) $userName); ?>
													</option>
												<?php } ?>
											</select>
											<label class="bulk-overwrite-option">
												<input type="checkbox" id="overwriteApprover" name="overwriteApprover" disabled="disabled">
												<?php echo _translate("Replace existing"); ?>
											</label>
										</div>

										<!-- Tester -->
										<div class="col-md-2 col-sm-4 testerDiv">
											<label><?php echo _translate("Tester"); ?></label>
											<select class="form-control" id="tester" name="tester"
												title="<?php echo _translate('Please select tester'); ?>"
												disabled="disabled">
												<option value=""><?php echo _translate("-- Select --"); ?></option>
												<?php foreach ($userInfo as $userId => $userName) { ?>
													<option value="<?= htmlspecialchars((string) $userId); ?>">
														<?= htmlspecialchars((string) $userName); ?>
													</option>
												<?php } ?>
											</select>
											<label class="bulk-overwrite-option">
												<input type="checkbox" id="overwriteTester" name="overwriteTester" disabled="disabled">
												<?php echo _translate("Replace existing"); ?>
											</label>
										</div>

										<!-- Reviewer -->
										<div class="col-md-2 col-sm-4 reviewerDiv">
											<label><?php echo _translate("Reviewer"); ?></label>
											<select class="form-control" id="reviewer" name="reviewer"
												title="<?php echo _translate('Please select reviewer'); ?>"
												disabled="disabled">
												<option value=""><?php echo _translate("-- Select --"); ?></option>
												<?php foreach ($userInfo as $userId => $userName) { ?>
													<option value="<?= htmlspecialchars((string) $userId); ?>">
														<?= htmlspecialchars((string) $userName); ?>
													</option>
												<?php } ?>
											</select>
											<label class="bulk-overwrite-option">
												<input type="checkbox" id="overwriteReviewer" name="overwriteReviewer" disabled="disabled">
												<?php echo _translate("Replace existing"); ?>
											</label>
										</div>

										<!-- Apply Button -->
										<div class="col-md-2 col-sm-4">
											<label>&nbsp;</label>
											<input type="button" onclick="submitTestStatus();"
												value="<?php echo _translate("Apply"); ?>"
												class="btn btn-success btn-block">
										</div>
									</div>
								</div>
							</div>
						</div>
					</div>
					<!-- /.box-header -->
					<div class="box-body">
						<table aria-describedby="table" id="vlRequestDataTable" class="table table-bordered table-striped"
							aria-hidden="true">
							<thead>
								<tr>
									<th><input type="checkbox" id="checkTestsData" onclick="toggleAllVisible()" /></th>
									<th>
										<?php echo _translate("Sample ID"); ?>
									</th>
									<?php if (!$general->isStandaloneInstance()) { ?>
										<th>
											<?php echo _translate("Remote Sample ID"); ?>
										</th>
									<?php } ?>
									<th scope="row">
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
										<?php echo _translate("Facility Name"); ?>
									</th>
									<th>
										<?php echo _translate("Sample Type"); ?>
									</th>
									<th>
										<?php echo _translate("Result"); ?>
									</th>
									<th>
										<?php echo _translate("Last Modified on"); ?>
									</th>
								</tr>
							</thead>
							<tbody>
								<tr>
									<td colspan="12" class="dataTables_empty">
										<?php echo _translate("Loading data from server"); ?>
									</td>
								</tr>
							</tbody>
						</table>
					</div>
					<!-- /.box-body -->
				</div>
				<!-- /.box -->
			</div>
		</div>
		<!-- /.col -->
</div>
<!-- /.row -->
</section>
<!-- /.content -->
</div>
<script src="/assets/js/moment.min.js"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript">
	var startDate = "";
	var endDate = "";
	var selectedTests = [];
	var selectedTestsId = [];
	$(document).ready(function() {
		$("#batchCode").select2({
			placeholder: "<?php echo _jsTranslate("Select Batch Code"); ?>",
			allowClear: true
		});
		$("#sampleType").select2({
			placeholder: "<?php echo _jsTranslate("Select Sample Type"); ?>",
			allowClear: true
		});
		$("#facilityName").select2({
			placeholder: "<?php echo _jsTranslate("Select Facilities"); ?>"
		});
		$("#bulkRejectionReason").select2({
			placeholder: "<?php echo _jsTranslate("Select Rejection Reason"); ?>",
			width: '100%'
		});
		$("#approver").select2({
			placeholder: "<?php echo _jsTranslate("Select approver"); ?>"
		});
		$("#tester").select2({
			placeholder: "<?php echo _jsTranslate("Select tester"); ?>"
		});
		$("#reviewer").select2({
			placeholder: "<?php echo _jsTranslate("Select reviewer"); ?>"
		});
		$('#sampleTestDate').daterangepicker({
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
			});
		$('#sampleCollectionDate').daterangepicker({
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
			function(start, end) {
				startDate = start.format('YYYY-MM-DD');
				endDate = end.format('YYYY-MM-DD');
			});
		$('#sampleCollectionDate').val("");
		$('#sampleTestDate').val("");
		loadVlRequestData();
	});

	var oTable = null;

	function loadVlRequestData() {
		oTable = $('#vlRequestDataTable').dataTable({
			"bJQueryUI": false,
			"bAutoWidth": false,
			"bInfo": true,
			"bScrollCollapse": true,
			//"bStateSave" : true,
			"iDisplayLength": 100,
			"bRetrieve": true,
			"aoColumns": [{
					"sClass": "center",
					"bSortable": false
				},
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
				}
				//{"sClass":"center","bSortable":false},
			],
			"aaSorting": [
				[<?= ($general->isStandaloneInstance()) ? 9 : 10; ?>, "desc"]
			],
			"fnDrawCallback": function() {
				var checkBoxes = document.getElementsByName("chk[]");
				len = checkBoxes.length;
				for (c = 0; c < len; c++) {
					if (jQuery.inArray(checkBoxes[c].id, selectedTestsId) != -1) {
						checkBoxes[c].setAttribute("checked", true);
					}
				}
			},
			"bProcessing": true,
			"bServerSide": true,
			"sAjaxSource": "/vl/results/getVlResultsForApproval.php",
			"fnServerData": function(sSource, aoData, fnCallback) {
				aoData.push({
					"name": "batchCode",
					"value": $("#batchCode").val()
				});
				aoData.push({
					"name": "sampleCollectionDate",
					"value": $("#sampleCollectionDate").val()
				});
				aoData.push({
					"name": "sampleTestDate",
					"value": $("#sampleTestDate").val()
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
					"name": "statusFilter",
					"value": $("#statusFilter").val()
				});
				aoData.push({
					"name": "manifestCode",
					"value": $("#manifestCode").val()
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
		$.blockUI();
		oTable.fnDraw();
		$.unblockUI();
	}

	function toggleBulkActionControls(disabled) {
		$("#status, #approver, #tester, #reviewer, #overwriteApprover, #overwriteTester, #overwriteReviewer").prop('disabled', disabled);
	}

	function resetBulkActionForm() {
		$("#status").val('').trigger('change');
		$("#approver").val('').trigger('change');
		$("#tester").val('').trigger('change');
		$("#reviewer").val('').trigger('change');
		$("#bulkRejectionReason").val('').trigger('change');
		$("#overwriteApprover, #overwriteTester, #overwriteReviewer").prop('checked', false);
		$(".bulkRejectionReason").hide();
		$(".approverDiv, .testerDiv, .reviewerDiv").show();
		toggleBulkActionControls(true);
	}

	function confirmDuplicateBulkRoles(approver, tester, reviewer) {
		var selectedRoles = [
			{ label: "<?= _translate('Approver', true); ?>", value: approver },
			{ label: "<?= _translate('Tester', true); ?>", value: tester },
			{ label: "<?= _translate('Reviewer', true); ?>", value: reviewer }
		].filter(function(role) {
			return role.value !== '';
		});

		var duplicateGroups = {};
		selectedRoles.forEach(function(role) {
			if (!duplicateGroups[role.value]) {
				duplicateGroups[role.value] = [];
			}
			duplicateGroups[role.value].push(role.label);
		});

		var duplicateLabels = Object.values(duplicateGroups).filter(function(labels) {
			return labels.length > 1;
		});
		if (duplicateLabels.length === 0) {
			return true;
		}

		var duplicateText = duplicateLabels.map(function(labels) {
			return labels.join(', ');
		}).join(' / ');
		return confirm("<?= _translate('The same user is selected for multiple roles', true); ?> (" + duplicateText + "). <?= _translate('Do you want to continue?', true); ?>");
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
			toggleBulkActionControls(false);
		} else {
			toggleBulkActionControls(true);
		}

	}

	function toggleAllVisible() {
		//alert(tabStatus);
		$(".checkTests").each(function() {
			$(this).prop('checked', false);
			selectedTests.splice($.inArray(this.value, selectedTests), 1);
			selectedTestsId.splice($.inArray(this.id, selectedTestsId), 1);
			toggleBulkActionControls(true);
		});
		if ($("#checkTestsData").is(':checked')) {
			$(".checkTests").each(function() {
				$(this).prop('checked', true);
				selectedTests.push(this.value);
				selectedTestsId.push(this.id);
			});
			toggleBulkActionControls(false);
		} else {
			$(".checkTests").each(function() {
				$(this).prop('checked', false);
				selectedTests.splice($.inArray(this.value, selectedTests), 1);
				selectedTestsId.splice($.inArray(this.id, selectedTestsId), 1);
				toggleBulkActionControls(true);
			});
		}
		$("#checkedTests").val(selectedTests.join());
	}

	function submitTestStatus() {
		$.blockUI();
		var stValue = $("#status").val();
		var approver = $("#approver").val();
		var tester = $("#tester").val();
		var reviewer = $("#reviewer").val();
		var testIds = $("#checkedTests").val();
		var overwriteApprover = $("#overwriteApprover").is(':checked') ? 'yes' : '';
		var overwriteTester = $("#overwriteTester").is(':checked') ? 'yes' : '';
		var overwriteReviewer = $("#overwriteReviewer").is(':checked') ? 'yes' : '';
		var hasBulkChanges = stValue !== '' || approver !== '' || tester !== '' || reviewer !== '';

		if (testIds != '') {
			if (!hasBulkChanges) {
				alert("<?= _translate("Please select at least one field to update", true); ?>");
			} else if (stValue == '4' && $("#bulkRejectionReason").val() == '') {
				alert("<?= _translate("Please select rejection reason", true); ?>");
			} else if (!confirmDuplicateBulkRoles(approver, tester, reviewer)) {
				$.unblockUI();
			} else {
				var doStatusUpdate = function() {
					$.blockUI();
					$.post("/vl/results/updateTestStatus.php", {
							status: stValue,
							approver: approver,
							tester: tester,
							reviewer: reviewer,
							overwriteApprover: overwriteApprover,
							overwriteTester: overwriteTester,
							overwriteReviewer: overwriteReviewer,
							id: testIds,
							rejectedReason: $("#bulkRejectionReason").val()
						},
						function(data) {
							if (data && data.status === 'ok') {
								$("#checkedTests").val('');
								selectedTests = [];
								selectedTestsId = [];
								$("#checkTestsData").attr("checked", false);
								resetBulkActionForm();
								oTable.fnDraw();
								alert(data.message);
							}
							$.unblockUI();
						}).fail(function (xhr) {
							$.unblockUI();
							alert(ajaxErrorMessage(xhr, "<?= _jsTranslate('The change could not be saved.'); ?>"));
						});
				};
				if (stValue == '12') {
					// Cancellation is irreversible-ish; require the user to type CANCEL to confirm.
					$.unblockUI();
					showCancelConfirmModal({
						onConfirm: doStatusUpdate
					});
				} else {
					conf = confirm("<?= _translate("Are you sure you want to modify the sample information?", true); ?>");
					if (conf) {
						doStatusUpdate();
					}
				}
			}
		} else {
			alert("<?= _translate("Please select at least one checkbox", true); ?>");
		}
		$.unblockUI();
	}

	/*function updateStatus(obj, optVal) {
	  if (obj.value == '4') {
	    var confrm = confirm("< ?= _translate("Do you wish to overwrite this result?", true); ?>");
	    if (confrm) {
	      var pos = $("#" + obj.id).offset();
	      $("#rejectReasonDiv").show();
	      $("#rejectReasonDiv").css({
	        top: Math.round(pos.top) - 30,
	        position: 'absolute',
	        'z-index': 1,
	        right: '15%'
	      });
	      $("#statusDropDownId").val(obj.id);
	      return false;
	    } else {
	      $("#" + obj.id).val(optVal);
	      return false;
	    }
	  } else {
	    $("#rejectReasonDiv").hide();
	  }
	  if (obj.value != '') {
	    conf = confirm("<?= _translate("Continue with updating the status of selected sample?", true); ?>");
	if (conf) {
	  $.post("/vl/results/updateTestStatus.php", {
	    status: obj.value,
	    id: obj.id
	  },
	    function (data) {
	      if (data && data.status === 'ok') {
	        $("#checkedTests").val('');
	        selectedTests = [];
	        selectedTestsId = [];
	        $("#checkTestsData").attr("checked", false);
	        $("#status").val('');
	        $("#status").prop('disabled', true);
	        $("#approver").prop('disabled', true);
	        $("#tester").prop('disabled', true);
	        $("#reviewer").prop('disabled', true);
	        oTable.fnDraw();
	        alert(data.message);
	      }
	    });
	} else {
	  $("#rejectReasonDiv").hide();
	}
	  }
	}*/

	function updateRejectionReasonStatus(obj) {
		if (obj.value != '') {
			conf = confirm("<?= _translate("Continue with updating the sample rejection?", true); ?>");
			if (conf) {
				$.post("/vl/results/updateTestStatus.php", {
						status: '4',
						id: $("#statusDropDownId").val(),
						rejectedReason: obj.value
					},
						function(data) {
							if (data && data.status === 'ok') {
								$("#checkedTests").val('');
								selectedTests = [];
								selectedTestsId = [];
								$("#checkTestsData").attr("checked", false);
								resetBulkActionForm();
								$("#rejectReasonDiv").hide();
								$("#statusDropDownId").val('');
								$("#rejectionReason").val('');
							oTable.fnDraw();
							alert(data.message);
						}
					}).fail(function (xhr) {
						$.unblockUI();
						alert(ajaxErrorMessage(xhr, "<?= _jsTranslate('The change could not be saved.'); ?>"));
					});
			} else {
				$("#rejectReasonDiv").hide();
			}
		}
	}

	function showSampleRejectionReason() {
		var statusVal = $("#status").val();
		if (statusVal == '4') {
			// Rejected: ask for rejection reason, no tester needed
			$(".bulkRejectionReason").show();
			$(".testerDiv").hide();
			$(".approverDiv, .reviewerDiv").show();
		} else if (statusVal == '12') {
			// Cancelled: no testing required, so no tester/approver/reviewer
			$("#bulkRejectionReason").val('');
			$(".bulkRejectionReason").hide();
			$(".approverDiv, .testerDiv, .reviewerDiv").hide();
			$("#approver, #tester, #reviewer").val('').trigger('change');
			$("#overwriteApprover, #overwriteTester, #overwriteReviewer").prop('checked', false);
		} else {
			$("#bulkRejectionReason").val('');
			$(".bulkRejectionReason").hide();
			$(".approverDiv, .testerDiv, .reviewerDiv").show();
		}
	}

	function hideReasonDiv(id) {
		$("#" + id).hide();
	}

	// Type-to-confirm modal for cancellation. User must type CANCEL to enable the confirm button.
	function showCancelConfirmModal(opts) {
		opts = opts || {};
		var $modal = $('#cancelConfirmModal');
		var $input = $('#cancelConfirmInput');
		var $btn = $('#cancelConfirmBtn');
		var requiredWord = 'cancel';
		var confirmed = false;

		$input.val('');
		$btn.prop('disabled', true);

		$input.off('input.ccc keypress.ccc')
			.on('input.ccc', function() {
				$btn.prop('disabled', $(this).val().trim().toLowerCase() !== requiredWord);
			})
			.on('keypress.ccc', function(e) {
				if (e.which === 13) {
					e.preventDefault();
					if ($(this).val().trim().toLowerCase() === requiredWord) {
						$btn.trigger('click');
					}
				}
			});

		$btn.off('click.ccc').on('click.ccc', function() {
			if ($input.val().trim().toLowerCase() !== requiredWord) return;
			confirmed = true;
			$modal.modal('hide');
		});

		$modal.off('shown.bs.modal.ccc hidden.bs.modal.ccc')
			.on('shown.bs.modal.ccc', function() {
				$input.trigger('focus');
			})
			.on('hidden.bs.modal.ccc', function() {
				if (confirmed) {
					opts.onConfirm && opts.onConfirm();
				} else {
					opts.onCancel && opts.onCancel();
				}
			});

		$modal.modal('show');
	}
</script>
<div class="modal fade" id="cancelConfirmModal" tabindex="-1" role="dialog" aria-labelledby="cancelConfirmModalLabel" aria-hidden="true" data-backdrop="static" data-keyboard="false">
	<div class="modal-dialog modal-dialog-centered" role="document">
		<div class="modal-content">
			<div class="modal-header">
				<h4 class="modal-title" id="cancelConfirmModalLabel"><?php echo _translate('Confirm Cancellation'); ?></h4>
				<button type="button" class="close" data-dismiss="modal" aria-label="<?php echo _translate('Close'); ?>"><span aria-hidden="true">&times;</span></button>
			</div>
			<div class="modal-body">
				<p><?php echo _translate('Cancelling means the selected sample(s) will not be tested. This action should only be used when testing will not be performed.'); ?></p>
				<p style="margin-bottom:8px;"><?php echo _translate('Type the word below to proceed:'); ?> <strong>CANCEL</strong></p>
				<input type="text" class="form-control" id="cancelConfirmInput" autocomplete="off" />
			</div>
			<div class="modal-footer">
				<button type="button" class="btn btn-default" data-dismiss="modal"><?php echo _translate('Back'); ?></button>
				<button type="button" class="btn btn-danger" id="cancelConfirmBtn" disabled><?php echo _translate('Confirm Cancellation'); ?></button>
			</div>
		</div>
	</div>
</div>
<?php
require_once APPLICATION_PATH . '/footer.php';
