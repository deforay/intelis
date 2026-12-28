<?php

use App\Registries\ContainerRegistry;
use App\Services\FacilitiesService;
use App\Services\GeoLocationsService;

$title = _translate("Custom Tests | Clinic Reports");

require_once APPLICATION_PATH . '/header.php';

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);


$healthFacilites = $facilitiesService->getHealthFacilities('tb');
$facilitiesDropdown = $general->generateSelectOptions($healthFacilites, null, "-- Select --");

$state = $geolocationService->getProvinces("yes");

?>
<style>
	.select2-selection__choice {
		color: #000000 !important;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1> <em class="fa-solid fa-book"></em> <?php echo _translate("Clinic Reports"); ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
			<li class="active"><?php echo _translate("Clinic Reports"); ?></li>
		</ol>
	</section>
	<!-- Main content -->
	<section class="content">
		<div class="row">
			<div class="col-xs-12">
				<div class="box">
					<!-- /.box-header -->
					<div class="box-body">
						<div class="widget">
							<div class="widget-content">
								<div class="bs bs-tabs">
									<?php $crTestType = 'generic-tests'; require APPLICATION_PATH . '/reports/_clinic-report-tabs.php'; ?>
									<div id="myTabContent" class="tab-content">
										<div class="tab-pane fade in active" id="sampleTestingReport">
											<div class="box box-default filter-panel filter-panel-collapsed">
												<div class="box-body pageFilters filter-panel-body">
												<div class="row">
													<div class="col-md-4 col-sm-6">
														<div class="form-group">
															<label class="control-label" for="stState"><?php echo _translate("Province/State"); ?></label>
															<select class="form-control stReportFilter select2 select2-element" id="stState" onchange="getByProvince('stDistrict','stfacilityName',this.value)" name="stState" title="<?php echo _htmlTranslate('Select Province/State'); ?>">
															<?= $general->generateSelectOptions($state, null, _translate("-- Select --")); ?>
															</select>
														</div>
													</div>
													<div class="col-md-4 col-sm-6">
														<div class="form-group">
															<label class="control-label" for="stDistrict"><?php echo _translate("District/County"); ?></label>
															<select class="form-control stReportFilter select2 select2-element" id="stDistrict" name="stDistrict" title="<?php echo _htmlTranslate('Select District/County'); ?>" onchange="getByDistrict('stfacilityName',this.value)">
															</select>
														</div>
													</div>
													<div class="col-md-4 col-sm-6">
														<div class="form-group">
															<label class="control-label" for="stfacilityName"><?php echo _translate("Facility"); ?></label>
															<select class="stReportFilter" id="stfacilityName" name="stfacilityName" title="<?php echo _htmlTranslate('Select facility name'); ?>" multiple="multiple">
															<?= $facilitiesDropdown; ?>
															</select>
														</div>
													</div>
													<div class="col-md-4 col-sm-6">
														<div class="form-group">
															<label class="control-label" for="stSampleCollectionDate"><?php echo _translate("Sample Collection Date "); ?></label>
															<input type="text" id="stSampleCollectionDate" name="stSampleCollectionDate" class="form-control stReportFilter" placeholder="<?= _htmlTranslate('Select Sample Collection date'); ?>" style="background:#fff;" />
														</div>
													</div>
												</div>
												</div>
												<div class="box-footer filter-actions">
													&nbsp;<input type="button" onclick="sampleTestingReport();" value="<?= _htmlTranslate('Search'); ?>" class="filter-search searchBtn btn btn-success btn-sm">
													&nbsp;<button type="button" class="btn btn-default btn-sm" onclick="resetFilters('stReportFilter');"><span>
													<?= _translate("Reset"); ?>
													</span></button>
													<button class="filter-export btn btn-success btn-sm" type="button"
													onclick="sampleTestingInexcel();"><em
													class="fa-solid fa-cloud-arrow-down"></em>
													<?php echo _translate("Export to Excel"); ?>
													</button>
												</div>
											</div>
											<div id="sampleTestingResultDetails"></div>
										</div>
										<div class="tab-pane fade" id="patientTestHistoryFormReport">
											<?php require APPLICATION_PATH . '/reports/_patient-timeline-tab.php'; ?>
										</div>
										<div class="tab-pane fade" id="dataQualityReport">
											<?php $dqTestType = 'generic-tests'; require APPLICATION_PATH . '/reports/_data-quality-tab.php'; ?>
										</div>
									</div>
								</div>
							</div>
						</div><!-- /.box-body -->
						<!-- /.box -->
					</div>
					<!-- /.col -->
				</div>
				<!-- /.row -->
	</section>
	<!-- /.content -->
</div>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/clinic-reports.css') ?>">
<script type="text/javascript" src="<?= _asset('/assets/js/clinic-reports.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/patient-timeline.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/js/data-quality.js') ?>"></script>
<script type="text/javascript">
	let searchExecuted = false;
	$(document).ready(function() {
		$("#stState").mentat({
			placeholder: "<?php echo _jsTranslate("Select Province"); ?>"
		});
		$("#stDistrict").mentat({
			placeholder: "<?php echo _jsTranslate("Select District"); ?>"
		});
		$("#stfacilityName").mentat({
			placeholder: "<?= _jsTranslate('Select facility name'); ?>",
			allowClear: true,
			width: '100%'
		});
		$('#stSampleCollectionDate').daterangepicker({
				locale: {
					cancelLabel: "<?= _jsTranslate("Clear"); ?>",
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
					'Last 60 Days': [moment().subtract(59, 'days'), moment()],
					'Last 90 Days': [moment().subtract(89, 'days'), moment()],
					'Last 120 Days': [moment().subtract(119, 'days'), moment()],
					'Last 180 Days': [moment().subtract(179, 'days'), moment()],
					'This Month': [moment().startOf('month'), moment().endOf('month')],
					'Last Month': [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')]
				}
			},
			function(start, end) {
				startDate = start.format('YYYY-MM-DD');
				endDate = end.format('YYYY-MM-DD');
			});
		ClinicReports.registerTab('sampleTestingReport', { init: getSampleTestingResult, search: sampleTestingReport });
		/* Filters copied in from another tab are applied with a namespaced
		   event, so the change handlers above never see them. The last
		   search no longer matches what is on screen. */
		$(document).on('clinicreports:filterschanged', function () {
			searchExecuted = false;
		});
		$('#sampleTestingReport').on('change', 'input, select', function () {
			searchExecuted = false;
		});
		ClinicReports.start();
	});


	/* Every tab is a server-side table over its own endpoint, so redrawing all
	   of them cost a query per tab to look at one. Only the visible tab is
	   drawn, and the promise settles when its request comes back -- which is
	   what the exports wait on before asking the server to replay the query. */
	function searchVlRequestData() {
		searchExecuted = true;
		return ClinicReports.searchActive();
	}


	function getByProvince(districtId, facilityId, provinceId) {
		$("#" + districtId).html('');
		$("#" + facilityId).html('');
		$.post("/common/get-by-province-id.php", {
				provinceId: provinceId,
				districts: true,
				facilities: true,
				outreach: true,
				facilityCode: true
			},
			function(data) {
				Obj = JSON.parse(data);
				$("#" + districtId).html(Obj['districts']);
				$("#" + facilityId).html(Obj['facilities']);
			});

	}

	function getByDistrict(facilityId, districtId) {
		$("#" + facilityId).html('');
		$.post("/common/get-by-district-id.php", {
				districtId: districtId,
				facilities: true,
				outreach: true,
				facilityCode: true
			},
			function(data) {
				Obj = JSON.parse(data);
				$("#" + facilityId).html(Obj['facilities']);
			});
	}

	function resetFilters(filtersClass) {
		$('.' + filtersClass).val('');
		$('.' + filtersClass).val(null).trigger('change');
		searchVlRequestData();
	}

	function sampleTestingReport() {
		$(window).off('beforeunload.sampleTesting').on('beforeunload.sampleTesting', function () {
			if (currentXHR !== null && currentXHR !== undefined) {
				currentXHR.abort();
			}
		});
		// Returned so that an export can wait for this search to come back.
		return $.when(getSampleTestingResult()).done(function () {
			$.unblockUI();
			$(window).scroll();
		});
	}

	function getSampleTestingResult() {
		currentXHR = latestOnly("sampleTesting", $.post("/generic-tests/program-management/generic-tests-sample-testing-report.php", {
				sampleCollectionDate: $("#stSampleCollectionDate").val(),
				state: $('#stState').val(),
				district: $('#stDistrict').val(),
				facilityName: $('#stfacilityName').val(),
			},
			function(data) {
				if (data != '') {
					$("#sampleTestingResultDetails").html(data);
				}
			}));
		return currentXHR;
	}

	function sampleTestingInexcel() {
		/* The export replays the query the last search stored in the session,
		   so it has to wait for that search rather than race it. */
		if (!searchExecuted) {
			return searchVlRequestData().then(sampleTestingInexcel);
		}
		// Runs in the background; progress shows in the navbar Exports menu and the
		// file downloads when ready, even if the user has moved to another page.
		IntelisExport.start("/generic-tests/program-management/generic-tests-sample-testing-report-export-in-excel.php", {}, <?= json_encode(_translate("Custom Tests Sample Testing Export")) ?>);
	}

</script>
<?php
$pageLibraries = ['charts'];
require_once APPLICATION_PATH . '/footer.php';
