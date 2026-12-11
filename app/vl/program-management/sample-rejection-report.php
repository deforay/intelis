<?php


$title = _translate("Sample Rejection Report");


require_once APPLICATION_PATH . '/header.php';

use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// $tsQuery = "SELECT * FROM r_sample_status";
// $tsResult = $db->rawQuery($tsQuery);
$sQuery = "SELECT * FROM r_vl_sample_type WHERE `status`='active'";
$sResult = $db->rawQuery($sQuery);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


$healthFacilites = $facilitiesService->getHealthFacilities('vl');
$facilitiesDropdown = $general->generateSelectOptions($healthFacilites, null, "-- Select --");
$testingLabs = $facilitiesService->getTestingLabs('vl');
$testingLabsDropdown = $general->generateSelectOptions($testingLabs, null, "-- Select --");



?>
<style>
	.select2-selection__choice {
		color: black !important;
	}

	#vlRequestDataTable tr:hover {
		cursor: pointer;
		background: #eee !important;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-book"></em>
			<?php echo _translate("Sample Rejection Report"); ?>
		</h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em>
					<?php echo _translate("Home"); ?>
				</a></li>
			<li class="active">
				<?php echo _translate("Rejection Result"); ?>
			</li>
		</ol>
	</section>

	<!-- Main content -->
	<section class="content">
		<div class="row">
			<div class="col-xs-12">
				<div class="box">
					<table aria-describedby="table" class="table pageFilters" aria-hidden="true" style="margin-left:1%;margin-top:20px;width:98%;">
						<tr>
							<td><strong>
									<?php echo _translate("Sample Collection Date"); ?>&nbsp;:
								</strong></td>
							<td>
								<input type="text" id="sampleCollectionDate" name="sampleCollectionDate" class="form-control daterangefield" placeholder="<?php echo _htmlTranslate('Select Collection Date'); ?>" style="width:220px;background:#fff;" />
							</td>
							<td>&nbsp;<strong>
									<?php echo _translate("Lab"); ?> &nbsp;:
								</strong></td>
							<td>
								<select class="form-control" id="labName" name="labName" title="<?php echo _htmlTranslate('Select lab name'); ?>" style="width:220px;">
									<?= $testingLabsDropdown; ?>
								</select>
							</td>
						</tr>
						<tr>
							<td>&nbsp;<strong>
									<?php echo _translate("Sample Type"); ?>&nbsp;:
								</strong></td>
							<td>
								<select style="width:220px;" class="form-control" id="sampleType" name="sampleType" title="<?php echo _htmlTranslate('Select sample type'); ?>">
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

							<td>&nbsp;<strong>
									<?php echo _translate("Clinic Name"); ?> &nbsp;:
								</strong></td>
							<td>
								<select class="form-control" id="clinicName" name="clinicName" title="<?php echo _htmlTranslate('Select clinic name'); ?>" multiple="multiple" style="width:220px;">
									<?= $facilitiesDropdown; ?>
								</select>
							</td>

						</tr>
						<tr>
							<td colspan="4">&nbsp;<input type="button" onclick="searchResultData();" value="<?= _translate('Search'); ?>" class="btn btn-success btn-sm">
								&nbsp;<button class="btn btn-danger btn-sm" onclick="document.location.href = document.location"><span>
										<?= _translate('Reset'); ?>
									</span></button>
							</td>
						</tr>

					</table>
					<!-- /.box-header -->
					<div class="box-body" id="pieChartDiv">

					</div>
					<!-- /.box-body -->
				</div>
				<!-- /.box -->
			</div>
			<!-- /.col -->
		</div>
		<!-- /.row -->
	</section>
	<!-- /.content -->
</div>
<script src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script>
	$(function() {
		$("#clinicName").select2({
			placeholder: "<?php echo _jsTranslate("Select Clinics"); ?>"
		});
		$("#labName").select2({
			placeholder: "<?php echo _jsTranslate("Select Labs"); ?>"
		});
		initDateRangeFilter('#sampleCollectionDate', {
			startDate: moment().subtract('days', 365),
			endDate: moment()
		}, function(start, end) {
			startDate = start.format('YYYY-MM-DD');
			endDate = end.format('YYYY-MM-DD');
		});
		searchResultData();
	});

	function searchResultData() {
		$.blockUI();
		$.post("/vl/program-management/get-rejection-result.php", {
				sampleCollectionDate: $("#sampleCollectionDate").val(),
				labName: $("#labName").val(),
				clinicName: $("#clinicName").val(),
				sampleType: $("#sampleType").val()
			},
			function(data) {
				$("#pieChartDiv").html(data);
			})
			.fail(function() {
				alert("<?php echo _jsTranslate("Unable to load the rejection report"); ?>.");
			})
			.always(function() {
				$.unblockUI();
			});
	}

	function exportInexcel() {
		// Runs in the background; progress shows in the navbar Exports menu and the
		// file downloads when ready, even if the user has moved to another page.
		IntelisExport.start("/vl/program-management/export-sample-rejection-report.php", {
				sampleCollectionDate: $("#sampleCollectionDate").val(),
				lab_name: $("#labName option:selected").text(),
				clinic_name: $("#clinicName option:selected").map(function() {
					return $(this).text();
				}).get(),
				sample_type: $("#sampleType option:selected").text()
			}, <?= json_encode(_translate("VL Sample Rejection Report")) ?>);
	}
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
