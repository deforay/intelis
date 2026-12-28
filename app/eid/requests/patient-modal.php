<?php

use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

$artNo = urldecode((string) ($_GET['id'] ?? $_GET['artNo'] ?? ''));
$motherId = urldecode((string) ($_GET['motherId'] ?? ''));

// Same scope as the View Requests grid (get-request-list.php).
// Built before the query builder below: these lookups run their own queries on $db.
$scopeWhere = [];
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
	$scopeWhere[] = "vl.facility_id IN (" . $_SESSION['facilityMap'] . ")";
}
if ($labScope = $general->labScopeWhere('vl')) {
	$scopeWhere[] = $labScope;
}

$db->leftJoin("facility_details fd", "fd.facility_id=vl.facility_id");
if(!empty($artNo)){
	$db->whereRaw(
		"vl.child_id LIKE ? OR vl.child_name LIKE ? OR vl.child_surname LIKE ? OR vl.caretaker_phone_number LIKE ?",
		["%$artNo%", "%$artNo%", "%$artNo%", "%$artNo%"]
	);
}
if(!empty($motherId)){
	$db->whereRaw(
		"vl.mother_id LIKE ? OR vl.mother_name LIKE ? OR vl.mother_surname LIKE ? OR vl.caretaker_address LIKE ? OR vl.caretaker_phone_number LIKE ?",
		["%$motherId%", "%$motherId%", "%$motherId%", "%$motherId%", "%$motherId%"]
	);
}
foreach ($scopeWhere as $where) {
	$db->whereRaw($where);
}
$db->orderBy("sample_tested_datetime");
$db->orderBy("sample_collection_date");

$pResult = $db->get("form_eid vl", 25, "fd.facility_id,
            fd.facility_name,
            eid_id,
			child_name,
			child_surname,
			child_gender,
			child_dob,
			child_age,
			child_weight,
			caretaker_phone_number,
			child_id,
			mother_id,
			caretaker_address,
			mother_name,
			mother_dob,
			is_encrypted,
			request_created_datetime");

$key = (string) $general->getGlobalConfig('key');

?>
<link rel="stylesheet" href="<?= _asset('/assets/css/bootstrap.min.css') ?>">
<link rel="stylesheet" href="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.css') ?>">
<style>
	.content-wrapper {
		padding: 2%;
	}

	.center {
		text-align: center;
	}

	body {
		overflow-x: hidden;
		/*overflow-y: hidden;*/
	}

	td {
		font-size: 13px;
		font-weight: 500;
	}

	th {
		font-size: 15px;
	}
</style>

<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h4 class="pull-left bg-primary" style="width:100%;padding:8px;font-weight:normal;">Results matching your search
			-
			<?= _escapeRequestValue($artNo !== '' ? $artNo : $motherId); ?>
		</h4>
	</section>
	<!-- Main content -->
	<section class="content">
		<div class="row">
			<div class="col-xs-12">
				<div class="box">
					<!-- /.box-header -->
					<div class="box-body">
						<p class="text-info">
							<?= _translate("Click Select to fill in the form with this child's details."); ?>
						</p>
						<table aria-describedby="table" id="patientModalDataTable"
							class="table table-bordered table-striped" aria-hidden="true">
							<thead>
								<tr>
									<th style="width:10%;">
										<?= _translate("Select"); ?>
									</th>
									<th>
										<?= _translate("Infant Code/ID"); ?>
									</th>
									<th>
										<?= _translate("Infant Name"); ?>
									</th>
									<th style="width:10%;">
										<?= _translate("Age"); ?>
									</th>
									<th style="width:10%;">
										<?= _translate("Sex"); ?>
									</th>
									<th style="width:10%;">
										<?= _translate("Facility Name"); ?>
									</th>
									<th style="width:10%;">
										<?= _translate("Date and Time"); ?>
									</th>
								</tr>
							</thead>
							<tbody>
								<?php
								$artNoList = [];
								foreach ($pResult as $patient) {
									$isEncrypted = $patient['is_encrypted'] === 'yes';
									if ($isEncrypted) {
										foreach (['child_id', 'child_name', 'child_surname', 'mother_id', 'mother_name'] as $column) {
											$patient[$column] = $general->crypto('decrypt', $patient[$column], $key);
										}
									}
									$value = $patient['child_id'] . strtolower((string) $patient['child_name']) . strtolower((string) $patient['child_surname']) . ($patient['mother_age_in_years'] ?? '') . strtolower((string) $patient['child_gender']) . strtolower((string) $patient['facility_name']);
									$artNoList[] = $value;

									$patientDetails = json_encode(
										["name" => $patient['child_name'] . " " . $patient['child_surname'], "gender" => $patient['child_gender'], "dob" => DateUtility::humanReadableDateFormat($patient['child_dob']), "age" => $patient['child_age'], "caretaker_no" => $patient['caretaker_phone_number'], "child_id" => $patient['child_id'], "mother_id" => $patient['mother_id'], "caretaker_address" => $patient['caretaker_address'], "mother_name" => $patient['mother_name'], "mother_dob" => DateUtility::humanReadableDateFormat($patient['mother_dob']), "child_weight" => $patient['child_weight']]
											// Only a "yes" is sent: a pick must never switch the answer off
											+ ($isEncrypted ? ["is_encrypted" => "yes"] : [])
									);
									?>
									<tr>
										<td><button type="button" class="btn btn-primary btn-sm"
												data-patient='<?= _escapeRequestValue($patientDetails); ?>'
												onclick="getPatientDetails(this.getAttribute('data-patient'));"><?= _translate("Select"); ?></button></td>
										<td>
											<?= _escapeRequestValue($patient['child_id']); ?>
										</td>
										<td>
											<?= _escapeRequestValue($patient['child_name'] . ' ' . $patient['child_surname']); ?>
										</td>
										<td>
											<?= _escapeRequestValue($patient['child_age']); ?>
										</td>
										<td>
											<?= _escapeRequestValue(str_replace("_", " ", (string) $patient['child_gender'])); ?>
										</td>
										<td>
											<?= _escapeRequestValue($patient['facility_name']); ?>
										</td>
										<td>
											<?= DateUtility::humanReadableDateFormat($patient['request_created_datetime'], true); ?>
										</td>
									</tr>
									<?php
									//}
								}
								?>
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

<script type="text/javascript" src="<?= _asset('/assets/js/jquery.min.js') ?>"></script>
<script src="<?= _asset('/assets/plugins/datatables/dataTables.min.js') ?>"></script>
<script src="<?= _asset('/assets/plugins/datatables/dataTables.bootstrap.min.js') ?>"></script>
<script>
	$(document).ready(function () {
		$('#patientModalDataTable').DataTable({
			"order": [
				[1, 'asc'],
				[6, 'desc']
			],
			"columnDefs": [
				{ "orderable": false, "targets": 0 }
			]

		});
	});

	function getPatientDetails(pDetails) {
		window.parent.closeModal();
		window.parent.setPatientDetails(pDetails);
	}
</script>