<?php

use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\GeoLocationsService;

$title = _translate("VL Quarterly Monitoring Report");

require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$tsQuery = "SELECT * FROM r_sample_status";
$tsResult = $db->rawQuery($tsQuery);
//config  query

//$arr = $general->getGlobalConfig();

$sQuery = "SELECT * FROM r_vl_sample_type where status='active'";
$sResult = $db->rawQuery($sQuery);


/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);

$testingLabs = $facilitiesService->getTestingLabs('vl');
$testingLabsDropdown = $general->generateSelectOptions($testingLabs, null, "-- Select --");
$state = $geolocationService->getProvinces("yes");
?>
<style>
	.bluebox,
	.dashboard-stat2 {
		border: 1px solid #3598DC;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-book"></em>
			<?= _translate("VL Quarterly Monitoring Tool"); ?>
		</h1>
	</section>
	<!-- Main content -->
	<section class="content">
		<div class="row">
			<div class="col-xs-12">
				<div class="box" id="filterDiv">
					<table aria-describedby="table" class="table pageFilters" aria-hidden="true" style="margin-left:1%;margin-top:20px;width:98%;">
						<tr>
							<td><strong>
									<?php echo _translate("Sample Collection Date"); ?>&nbsp;:
								</strong>
							</td>
							<td>
								<input type="text" id="sampleCollectionDate" name="sampleCollectionDate" class="form-control daterangefield" placeholder="<?= _htmlTranslate("Select Collection Date"); ?>" style="width:220px;background:#fff;" />
							</td>
							<td><strong>
									<?php echo _translate("Region/Province/State"); ?>&nbsp;:
								</strong>
							</td>
							<td>
								<select name="state" id="state" class="form-control" title="<?php echo _htmlTranslate('Select Province/State/Region'); ?>" onchange="getByProvince(this.value)" onkeyup="searchVlRequestData()">
									<?= $general->generateSelectOptions($state, null, _translate("-- Select --")); ?>
								</select>
							</td>

						</tr>
						<tr>

							<td><strong>
									<?php echo _translate("District/County"); ?> :
								</strong>
							</td>
							<td>
								<select name="district" id="district" class="form-control" title="<?php echo _htmlTranslate('Select District/County'); ?>" onchange="getByDistrict(this.value)" onkeyup="searchVlRequestData()">
								</select>
							</td>
							<td><strong>
									<?php echo _translate("Lab Name"); ?> :
								</strong>
							</td>
							<td>
								<select class="form-control" id="facilityName" name="facilityName" title="<?php echo _htmlTranslate('Select facility name'); ?>">
									<?= $testingLabsDropdown; ?>
								</select>
							</td>
						</tr>

						<tr>
							<td colspan="4">&nbsp;<input type="button" onclick="searchVlRequestData();" value="<?= _translate('Search'); ?>" class="btn btn-success btn-sm">
								&nbsp;<button class="btn btn-danger btn-sm" onclick="document.location.href = document.location"><span>
										<?= _translate('Reset'); ?>
									</span></button>

								&nbsp;<button class="btn btn-info" type="button" onclick="exportInexcel()">
									<?php echo _translate("Export to Excel"); ?>
								</button>
							</td>
						</tr>
					</table>
					<!-- /.box-header -->
					<div class="box-body">
						<table aria-describedby="table" id="vlMonitoringTable" class="table table-bordered table-striped dt-count-later" aria-hidden="true">
							<thead>
								<tr>
									<th>
										<?php echo _translate("Sample ID"); ?>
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
										<?php echo _translate("Province/State/Region"); ?>
									</th>
									<th>
										<?php echo _translate("District/County"); ?>
									</th>
									<th>
										<?php echo _translate("Sample Type"); ?>
									</th>
									<th>
										<?php echo _translate("Result"); ?>
									</th>
									<th scope="row">
										<?php echo _translate("Status"); ?>
									</th>
								</tr>
							</thead>
							<tbody>
								<tr>
									<td colspan="10" class="dataTables_empty">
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
			<!-- /.col -->
		</div>
		<!-- /.row -->
	</section>
	<!-- /.content -->
</div>
<script src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript">
	let searchExecuted = false;
	var startDate = "";
	var endDate = "";
	var oTable = null;
	$(document).ready(function() {
		$("#state").select2({
			placeholder: "<?php echo _jsTranslate("Select Province"); ?>"
		});
		$("#district").select2({
			placeholder: "<?php echo _jsTranslate("Select District"); ?>"
		});
		$("#facilityName").select2({
			placeholder: "<?php echo _jsTranslate("Select Facility"); ?>"
		});
		initDateRangeFilter('#sampleCollectionDate', {
			startDate: moment().subtract(6, 'days'),
			endDate: moment(),
			presets: ['today', 'yesterday', 'last7Days', 'last30Days', 'thisMonth', 'lastMonth', 'last12Months', 'last18Months', 'last24Months', 'previousYear', 'currentYearToDate']
		}, function(start, end) {
			startDate = start.format('YYYY-MM-DD');
			endDate = end.format('YYYY-MM-DD');
		});
		$("#state").change(function() {
			provinceId = $(this).val();
			$.blockUI();
			$("#district").html('');
			$.post("/common/get-by-province-id.php", {
					provinceId: provinceId,
					districts: true,
				},
				function(data) {
					Obj.parseJSON(data);
					$("#district").html(Obj['districts']);
				});
			$.unblockUI();
		});
		loadVlRequestData();
		$('#sampleTestDate').val("");
		$('#sampleCollectionDate').val("");
		$("#filterDiv input, #filterDiv select").on("change", function() {
			searchExecuted = false;
		});

	});

	function loadVlRequestData() {
		$.blockUI();
		oTable = $('#vlMonitoringTable').dataTable({
			"bJQueryUI": false,
			"bAutoWidth": false,
			"bInfo": true,
			"bScrollCollapse": true,
			//"bStateSave" : true,
			"iDisplayLength": 25,
			"bRetrieve": true,
			"aoColumns": [{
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
				{
					"sClass": "center"
				},
			],
			"aaSorting": [
				[0, "asc"]
			],
			"bProcessing": true,
			"bServerSide": true,
			"sAjaxSource": "get-vl-monitoring-result-details.php",
			"fnServerData": function(sSource, aoData, fnCallback) {
				aoData.push({
					"name": "facilityName",
					"value": $("#facilityName").val()
				});
				aoData.push({
					"name": "sampleCollectionDate",
					"value": $("#sampleCollectionDate").val()
				});
				aoData.push({
					"name": "district",
					"value": $("#district").val()
				});
				aoData.push({
					"name": "state",
					"value": $("#state").val()
				});
				// aoData.push({
				//   "name": "sampleTestDate",
				//   "value": $("#sampleTestDate").val()
				// });
				$.ajax({
					"dataType": 'json',
					"type": "POST",
					"url": sSource,
					"data": aoData,
					"success": fnCallback
				});
			}
		});
		$.unblockUI();
	}

	function searchVlRequestData() {
		searchExecuted = true;
		$.blockUI();
		oTable.fnDraw();
		$.unblockUI();
	}

	function exportInexcel() {
		if (searchExecuted === false) {
			searchVlRequestData();
		}
		oTable.fnDraw();
		// Runs in the background; progress shows in the navbar Exports menu and the
		// file downloads when ready, even if the user has moved to another page.
		IntelisExport.start("/vl/program-management/vl-monitoring-export-in-excel.php", {
				sampleCollectionDate: $("#sampleCollectionDate").val(),
				fyName: $("#facilityName  option:selected").text(),
				facilityName: $("#facilityName").val(),
				state: $("#state").val(),
				district: $("#district").val(),
				sampleTestDate: $("#sampleTestDate").val()
			}, <?= json_encode(_translate("VL Monitoring Report")) ?>);
	}

	function getByProvince(provinceId) {
		$("#district").html('');
		$("#facilityName").html('');
		$.post("/common/get-by-province-id.php", {
				provinceId: provinceId,
				districts: true,
				labs: true
			},
			function(data) {
				Obj = $.parseJSON(data);
				$("#district").html(Obj['districts']);
				$("#facilityName").html(Obj['labs']);
			});
	}

	function getByDistrict(districtId) {
		$("#facilityName").html('');
		$.post("/common/get-by-district-id.php", {
				districtId: districtId,
				labs: true
			},
			function(data) {
				Obj = $.parseJSON(data);
				$("#facilityName").html(Obj['labs']);
			});
	}
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
