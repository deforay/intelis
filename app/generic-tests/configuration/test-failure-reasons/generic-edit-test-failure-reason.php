<?php

use App\Registries\AppRegistry;

$title = _translate("Test Failure Reason");

require_once APPLICATION_PATH . '/header.php';

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;

$tQuery = "SELECT * from r_generic_test_failure_reasons where test_failure_reason_id=" . (int) $id;
$testFailureReasonInfo = $db->query($tQuery);
?>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-gears"></em> <?php echo _translate("Edit Test Failure Reason"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
            <li class="active"><?php echo _translate("Test Failure Reason"); ?></li>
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
                <form class="form-horizontal" method='post' name='addSampleTypeForm' id='addSampleTypeForm'
                    autocomplete="off" action="save-test-failure-reason-helper.php">
                    <div class="box-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testFailureReason"
                                        class="col-lg-4 control-label"><?php echo _translate("Test Failure Reason"); ?><span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text" class="form-control isRequired" id="testFailureReason"
                                            name="testFailureReason"
                                            placeholder="<?php echo _htmlTranslate('Test Failure Reason'); ?>"
                                            title="<?php echo _htmlTranslate('Enter test failure reason'); ?>"
                                            onblur="checkNameValidation('r_generic_test_failure_reasons','test_failure_reason',this,'<?= _jsStringEscape("test_failure_reason_id##" . $testFailureReasonInfo[0]['test_failure_reason_id']); ?>','<?= _jsTranslate("This test failure reason already exists. Enter a different test failure reason."); ?>',null)"
                                            value="<?= _escapeRequestValue($testFailureReasonInfo[0]['test_failure_reason']); ?>" />
                                        <input type="hidden" name="testFailureReasonId" id="testFailureReasonId"
                                            value="<?php echo base64_encode((string) $testFailureReasonInfo[0]['test_failure_reason_id']); ?>" />
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testFailureReasonCode"
                                        class="col-lg-4 control-label"><?php echo _translate("Test Failure Reason Code"); ?><span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text" class="form-control isRequired" id="testFailureReasonCode"
                                            name="testFailureReasonCode"
                                            placeholder="<?php echo _htmlTranslate('Test Failure Reason Code'); ?>"
                                            title="<?php echo _htmlTranslate('Enter test failure reason code'); ?>"
                                            onblur="checkNameValidation('r_generic_test_failure_reasons','test_failure_reason_code',this,'<?= _jsStringEscape("test_failure_reason_id##" . $testFailureReasonInfo[0]['test_failure_reason_id']); ?>','<?= _jsTranslate("This test failure reason code already exists. Enter a different code."); ?>',null)"
                                            value="<?= _escapeRequestValue($testFailureReasonInfo[0]['test_failure_reason_code']); ?>" />
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testFailureReasonStatus"
                                        class="col-lg-4 control-label"><?php echo _translate("Status"); ?><span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <select class="form-control isRequired" id="testFailureReasonStatus"
                                            name="testFailureReasonStatus"
                                            title="<?php echo _htmlTranslate('Select status'); ?>">
                                            <option value=""><?php echo _translate("--Select--"); ?></option>
                                            <option value="active" <?php echo ($testFailureReasonInfo[0]['test_failure_reason_status'] == 'active') ? "selected='selected'" : "" ?>><?php echo _translate("Active"); ?>
                                            </option>
                                            <option value="inactive" <?php echo ($testFailureReasonInfo[0]['test_failure_reason_status'] == 'inactive') ? "selected='selected'" : "" ?>><?php echo _translate("Inactive"); ?>
                                            </option>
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
                            onclick="validateNow();return false;"><?php echo _translate("Submit"); ?></a>
                        <a href="generic-test-failure-reason.php" class="btn btn-default">
                            <?php echo _translate("Cancel"); ?></a>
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
    function validateNow() {

        flag = deforayValidator.init({
            formId: 'addSampleTypeForm'
        });

        if (flag) {
            $.blockUI();
            document.getElementById('addSampleTypeForm').submit();
        }
    }

    function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
        let removeDots = obj.value.replace(/\./g, "");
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
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
