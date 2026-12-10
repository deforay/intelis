<?php


use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;

require_once APPLICATION_PATH . '/header.php';




/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


$rejectionReasons = $general->getRejectionReasons('generic-tests');

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;

$rsnQuery = "SELECT * from r_generic_sample_rejection_reasons where rejection_reason_id = " . (int) $id;
$rsnInfo = $db->query($rsnQuery);
?>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-flask-vial"></em> <?= _htmlTranslate("Edit COVID-19 Sample Rejection Reason"); ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
			<li class="active"><?= _htmlTranslate("COVID-19 Sample Rejection Reasons"); ?></li>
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
				<form class="form-horizontal" method='post' name='addSampleRejcForm' id='addSampleRejcForm'
					autocomplete="off" enctype="multipart/form-data"
					action="save-vl-sample-rejection-reasons-helper.php">
					<div class="box-body">
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="rejectionReasonName" class="col-lg-4 control-label">Rejection Reason
										Name <span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<input type="text" class="form-control isRequired" id="rejectionReasonName"
											name="rejectionReasonName"
											value="<?= _escapeRequestValue($rsnInfo[0]['rejection_reason_name']); ?>"
											placeholder="<?= _htmlTranslate("Rejection Reason Name"); ?>"
											title="<?= _htmlTranslate("Enter Rejection Reason name"); ?>"
											onblur="checkNameValidation('r_generic_sample_rejection_reasons','rejection_reason_name',this,<?= _jsAttributeEscape("rejection_reason_id##" . $id); ?>,'<?= _jsTranslate("This rejection reason name already exists. Enter a different name."); ?>',null)" />
										<input type="hidden" class="form-control isRequired" id="rejectionReasonId"
											name="rejectionReasonId" value="<?= _escapeRequestValue($_GET['id'] ?? ''); ?>" />
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="rejectionType" class="col-lg-4 control-label">Rejection Type</label>
									<div class="col-lg-7">
										<select class="form-control select2 editableSelect" id="rejectionType"
											name="rejectionType" placeholder="<?= _htmlTranslate("Rejection Type"); ?>"
											title="<?= _htmlTranslate("Enter Rejection Type"); ?>">
											<?= $general->generateSelectOptions($rejectionReasons, strtolower((string) $rsnInfo[0]['rejection_type']), '-- Select --'); ?>
										</select>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="rejectionReasonCode" class="col-lg-4 control-label">Rejection Reason
										Code <span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<input type="text" class="form-control isRequired"
											value="<?= _escapeRequestValue($rsnInfo[0]['rejection_reason_code']); ?>"
											id="rejectionReasonCode" name="rejectionReasonCode"
											placeholder="<?= _htmlTranslate("Rejection Reason Code"); ?>"
											title="<?= _htmlTranslate("Enter Rejection Reason Code"); ?>"
											onblur="checkNameValidation('r_generic_sample_rejection_reasons','rejection_reason_code',this,<?= _jsAttributeEscape("rejection_reason_id##" . $id); ?>,'<?= _jsTranslate("This rejection reason code already exists. Enter a different code."); ?>',null)" />
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="rejectionReasonStatus" class="col-lg-4 control-label">Rejection Reason
										Status</label>
									<div class="col-lg-7">
										<select class="form-control isRequired" id="rejectionReasonStatus"
											name="rejectionReasonStatus" placeholder="<?= _htmlTranslate("Rejection Reason Status"); ?>"
											title="<?= _htmlTranslate("Enter Rejection Reason Status"); ?>">
											<option value="active" <?php echo ($rsnInfo[0]['rejection_reason_status'] == "active" ? 'selected' : ''); ?>>Active</option>
											<option value="inactive" <?php echo ($rsnInfo[0]['rejection_reason_status'] == "inactive" ? 'selected' : ''); ?>>Inactive</option>
										</select>
									</div>
								</div>
							</div>
						</div>
						<br>

					</div>
					<!-- /.box-body -->
					<div class="box-footer">
						<a class="btn btn-primary" href="javascript:void(0);"
							onclick="validateNow();return false;"><?= _htmlTranslate("Submit"); ?></a>
						<a href="generic-sample-rejection-reasons.php" class="btn btn-default"> <?= _htmlTranslate("Cancel"); ?></a>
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
	$(document).ready(function () {
		$(".select2").select2();
		$(".select2").select2({
			tags: true
		});
		editableSelect('rejectionType', 'rejection_type', 'r_generic_sample_rejection_reasons', 'Rejection type');
	});

	function validateNow() {

		flag = deforayValidator.init({
			formId: 'addSampleRejcForm'
		});

		if (flag) {
			$.blockUI();
			document.getElementById('addSampleRejcForm').submit();
		}
	}

	function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
		var removeDots = obj.value.replace(/\./g, "");
		removeDots = removeDots.replace(/\,/g, "");
		//str=obj.value;
		removeDots = removeDots.replace(/\s{2,}/g, ' ');

		$.post("/includes/check-duplicate.php", {
			tableName: tableName,
			fieldName: fieldName,
			value: removeDots.trim(),
			fnct: fnct,
			format: "html"
		},
			function (data) {
				if (data === '1') {
					alert(alrt);
					document.getElementById(obj.id).value = "";
				}
			});
	}

	function addNewRejectionType(id) {
		checkValue = $("#" + id + " option:selected").html();
		if (checkValue != '') {
			$.post("/includes/add-new-field.php", {
				value: checkValue,
				mode: 'addNewRejectionType'
			},
				function (data) {
					console.log(data)
				});
		}
	}
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
