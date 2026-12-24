<?php

use App\Exceptions\SystemException;
use App\Registries\AppRegistry;
use App\Services\Covid19Service;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\UsersService;

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());
$id = (isset($_GET['id'])) ? base64_decode((string) $_GET['id']) : null;

// A cloud-LIS operator, or a LIS user with a lab, reads only their own lab's
// QC record. A QC record always names its lab, so one with none is not
// theirs either. Another lab's record is not read, and is not found.
$ownLab = (int) ($_SESSION['labId'] ?? 0);
$scope = ContainerRegistry::get(CommonService::class);
$labScoped = $scope->isCloudLisNonAdmin() || ($scope->isLISInstance() && $ownLab > 0);
$inLab = $labScoped ? ($ownLab > 0 ? " AND lab_id = $ownLab" : ' AND 1=0') : '';
$qcDataInfo = $db->rawQueryOne("SELECT * FROM qc_covid19 WHERE qc_id = ?$inLab LIMIT 1", [(int) $id]);
if (empty($qcDataInfo)) {
    // Its test rows are not read either: no lab of the user's owns them.
    // Refused before the page draws, so nothing of it is printed.
    throw new SystemException(_translate('This QC record was not found'), 404);
}

require_once APPLICATION_PATH . '/header.php';

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

$covid19Results = $covid19Service->getCovid19Results();
$code = $covid19Service->generateCovid19QcCode();
// The saved lab stays an option, though no longer active, or saving would blank it
$testingLabs = $facilitiesService->getTestingLabs("covid19", alwaysIncludeLabId: $qcDataInfo['lab_id'] ?? null);
$users = $usersService->getAllUsers(null, null, "drop-down");

$testKitInfo = $db->rawQuery("SELECT * from r_covid19_qc_testkits");
$testKitsList = [];
foreach ($testKitInfo as $kits) {
    $testKitsList[base64_encode((string) $kits['testkit_id'])] = $kits['testkit_name'];
}

// The saved tester stays an option, or saving the page would blank it
$users = $usersService->withSavedUsers($users, [$qcDataInfo['tested_by'] ?? null]);
$qcResultDataInfo = $db->rawQuery("SELECT * FROM qc_covid19_tests WHERE qc_id =" . (int) $id);

// Saves before the time fix stored 09:20 as 09:00:20. The save now stores
// times to the minute, so a time with no minutes and some seconds is one of those.
$qcTime = static function (?string $saved): string {
    $at = strtotime((string) $saved);
    if ($at === false) {
        return '';
    }
    if (date('i', $at) === '00' && date('s', $at) !== '00') {
        return date('d-M-Y H:', $at) . date('s', $at);
    }
    return date('d-M-Y H:i', $at);
};

$display = "display:none;";
if (isset($qcResultDataInfo) && count($qcResultDataInfo) > 0) {
    $display = "";
}

$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
?>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-virus-covid"></em> <?php echo _translate("Edit COVID-19 QC Test Kit"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
            <li class="active"><?php echo _translate("COVID-19 QC Test Kits"); ?></li>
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
                <form class="form-horizontal" method='post' name='addQcTestKits' id='addQcTestKits' autocomplete="off"
                    enctype="multipart/form-data" action="save-covid-19-qc-data.php">
                    <div class="box-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="qcCode"
                                        class="col-lg-4 control-label"><?php echo _translate("QC Code"); ?><span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text" value="<?= _escapeRequestValue($qcDataInfo['qc_code']); ?>"
                                            class="form-control isRequired" id="qcCode" name="qcCode"
                                            placeholder="<?php echo _htmlTranslate('QC Code'); ?>"
                                            title="<?php echo _htmlTranslate('Enter QC Code'); ?>" readonly />
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testKit"
                                        class="col-lg-4 control-label"><?php echo _translate("Test Kit"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <select class="form-control select2 isRequired" id="testKit" name="testKit"
                                            title="<?php echo _htmlTranslate('Select test kit'); ?>"
                                            onchange="getKitLabels(this.value);">
                                            <?= $general->generateSelectOptions($testKitsList, base64_encode((string) $qcDataInfo['testkit']), "--Select--"); ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="lotNo"
                                        class="col-lg-4 control-label"><?php echo _translate("Lot number"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text" value="<?= _escapeRequestValue($qcDataInfo['lot_no']); ?>"
                                            class="form-control isRequired" id="lotNo" name="lotNo"
                                            placeholder="<?php echo _htmlTranslate('Lot number'); ?>"
                                            title="<?php echo _htmlTranslate('Enter lot no'); ?>" />
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="expiryDate"
                                        class="col-lg-4 control-label"><?php echo _translate("Expiry Date"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text"
                                            value="<?php echo date("d-M-Y", strtotime((string) $qcDataInfo['expiry_date'])); ?>"
                                            class="form-control date isRequired" id="expiryDate" name="expiryDate"
                                            placeholder="<?php echo _htmlTranslate('Expiry date'); ?>"
                                            title="<?php echo _htmlTranslate('Enter expiry date'); ?>" />
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="province"
                                        class="col-lg-4 control-label"><?php echo _translate("State / Province"); ?></label>
                                    <div class="col-lg-7">
                                        <select class="form-control select2" name="province" id="province"
                                            title="<?= _htmlTranslate("Select the state or province"); ?>" onchange="getDistrictDetails(this);"
                                            style="width:100%;">
                                            <?php echo $province; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>

                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="district"
                                        class="col-lg-4 control-label"><?php echo _translate("District / County"); ?></label>
                                    <div class="col-lg-7">
                                        <select class="form-control select2" name="district" id="district"
                                            title="<?= _htmlTranslate("Select the district or county"); ?>" style="width:100%;"
                                            onchange="getLabsDistrictWise(this);">
                                            <option value=""> -- Select -- </option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="labName"
                                        class="col-lg-4 control-label"><?php echo _translate("Testing Lab"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <select class="form-control select2 isRequired" id="labName" name="labName"
                                            title="<?php echo _htmlTranslate('Select lab name'); ?>"
                                            onchange="getTestingPoints();">
                                            <?= $general->generateSelectOptions($testingLabs, $qcDataInfo['lab_id'], "--Select--"); ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testingPoint"
                                        class="col-lg-4 control-label"><?php echo _translate("Testing Point"); ?></label>
                                    <div class="col-lg-7">
                                        <select class="form-control select2" id="testingPoint" name="testingPoint"
                                            title="<?php echo _htmlTranslate('Select testing point'); ?>">
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testerName"
                                        class="col-lg-4 control-label"><?php echo _translate("Tester Name"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <select class="form-control select2 isRequired" id="testerName"
                                            name="testerName"
                                            title="<?php echo _htmlTranslate('Select tester name'); ?>">
                                            <?= $general->generateSelectOptions($users, $qcDataInfo['tested_by'], "--Select--"); ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="receivedOn"
                                        class="col-lg-4 control-label"><?php echo _translate("Received On"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text"
                                            value="<?php echo htmlspecialchars($qcTime($qcDataInfo['qc_received_datetime'] ?? null)); ?>"
                                            class="form-control date-time isRequired" id="receivedOn" name="receivedOn"
                                            placeholder="<?php echo _htmlTranslate('Received on'); ?>"
                                            title="<?php echo _htmlTranslate('Enter received on'); ?>" />
                                    </div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="form-group">
                                    <label for="testedOn"
                                        class="col-lg-4 control-label"><?php echo _translate("Tested On"); ?> <span
                                            class="mandatory">*</span></label>
                                    <div class="col-lg-7">
                                        <input type="text"
                                            value="<?php echo htmlspecialchars($qcTime($qcDataInfo['qc_tested_datetime'] ?? null)); ?>"
                                            class="form-control date-time isRequired" id="testedOn" name="testedOn"
                                            placeholder="<?php echo _htmlTranslate('Tested on'); ?>"
                                            title="<?php echo _htmlTranslate('Enter tested on'); ?>" />
                                    </div>
                                </div>
                            </div>
                        </div>
                        <br>
                    </div>
                    <table aria-describedby="table" id="qcTestTableRoot" border="0"
                        class="table table-striped table-bordered table-condensed" aria-hidden="true"
                        style="width:100%;<?php echo $display; ?>">
                        <thead>
                            <tr>
                                <th style="text-align:center;"><?php echo _translate("QC Test Label"); ?></th>
                                <th style="text-align:center;"><?php echo _translate("Test Result"); ?></th>
                            </tr>
                        </thead>
                        <tbody id="qcTestTable">
                            <?php foreach ($qcResultDataInfo as $key => $row) { ?>
                                <tr>
                                    <td>
                                        <?php echo $row['test_label']; ?>
                                        <input type="hidden" value="<?= _escapeRequestValue($row['qc_test_id']); ?>"
                                            id="qcTestId<?php echo ($key + 1); ?>" name="qcTestId[]" />
                                        <input type="hidden" value="<?= _escapeRequestValue($row['test_label']); ?>"
                                            id="testLabel<?php echo ($key + 1); ?>" name="testLabel[]" />
                                    </td>
                                    <td><select class="form-control" id="testResults<?php echo ($key + 1); ?>"
                                            name="testResults[]" class="form-control" title="<?= _htmlTranslate("Enter the test result"); ?>">
                                            <?= $general->generateSelectOptions($covid19Results, $row['test_result'], "--Select--"); ?>
                                        </select>
                                    </td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                    <!-- /.box-body -->
                    <div class="box-footer">
                        <input type="hidden" name="qcDataId" id="qcDataId"
                            value="<?php echo base64_encode((string) $qcDataInfo['qc_id']); ?>" />
                        <a class="btn btn-primary" href="javascript:void(0);"
                            onclick="validateNow();return false;"><?php echo _translate("Submit"); ?></a>
                        <a href="covid-19-qc-data.php" class="btn btn-default"> <?php echo _translate("Cancel"); ?></a>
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
    $(document).ready(function() {
        $('#labName').mentat({
            width: '100%',
            placeholder: "<?= _jsTranslate('Select lab name'); ?>"
        });

        $('#testerName').mentat({
            width: '100%',
            placeholder: "<?= _jsTranslate('Select tester name'); ?>"
        });

        $('#testKit').mentat({
            width: '100%',
            placeholder: "<?= _jsTranslate('Select test kit'); ?>"
        });

        $('#province').mentat({
            width: '100%',
            placeholder: "<?= _jsTranslate('Select province'); ?>"
        });

        $('#district').mentat({
            width: '100%',
            placeholder: "<?= _jsTranslate('Select District'); ?>"
        });
    });

    $(document).ready(function () {


        getTestingPoints();




        $('.date-time').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            timeFormat: "HH:mm",
            maxDate: "Today",
            onChangeMonthYear: function (year, month, widget) {
                setTimeout(function () {
                    $('.ui-datepicker-calendar').show();
                });
            },
            onSelect: function (e) { },
            yearRange: <?= (date('Y') - 100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });

        let dateFormatMask = '<?= _jsStringEscape($_SESSION['jsDateFormatMask'] ?? '99-aaa-9999'); ?>';
        $('.date').mask(dateFormatMask);
        $('.dateTime').mask(dateFormatMask + ' 99:99');
    });

    function validateNow() {

        flag = deforayValidator.init({
            formId: 'addQcTestKits'
        });

        if (flag) {
            $.blockUI();
            document.getElementById('addQcTestKits').submit();
        }
    }

    function checkLabelName(obj) {
        machineObj = document.getElementsByName("qcTestLable[]");
        for (m = 0; m < machineObj.length; m++) {
            if (obj.value != '' && obj.id != machineObj[m].id && obj.value == machineObj[m].value) {
                alert('Duplicate value not allowed');
                $('#' + obj.id).val('');
            }
        }
    }

    function getKitLabels(value) {
        if (value != "") {

            $.post("/covid-19/results/get-kit-labels.php", {
                kitId: value,
                format: "html"
            },
                function (data) {
                    if (data != "") {
                        $("#qcTestTable").html(data)
                        $("#qcTestTableRoot").show();
                    }
                });
        } else {
            $("#qcTestTableRoot").hide();
        }
    }

    function getTestingPoints() {
        var labId = $("#labName").val();
        // The last lab's points are not this lab's
        $("#testingPoint").html('');
        var savedLab = '<?php echo _jsStringEscape((string) ($qcDataInfo['lab_id'] ?? '')); ?>';
        var savedPoint = '<?php echo _jsStringEscape((string) _plainText($qcDataInfo['testing_point'] ?? '')); ?>';
        var selectedTestingPoint = labId == savedLab ? savedPoint : null;
        // Until the answer comes, a save keeps the saved point of the saved lab
        if (selectedTestingPoint) {
            var kept = $("<option>", { value: selectedTestingPoint, selected: true });
            $("#testingPoint").append(kept.text(selectedTestingPoint));
        }
        if (labId) {
            // Only the newest request may fill the drop-down
            window.testingPointRequest = (window.testingPointRequest || 0) + 1;
            var request = window.testingPointRequest;
            $.post("/internal/testing-points", {
                labId: labId,
                selectedTestingPoint: selectedTestingPoint
            },
                function (data) {
                    // A newer request answers, or the lab is no longer chosen
                    if (request !== window.testingPointRequest || $("#labName").val() != labId) {
                        return;
                    }
                    if (data != "") {
                        $("#testingPoint").html(data);
                    } else {
                        $("#testingPoint").html('');
                    }
                });
        }
    }

    function getDistrictDetails(obj) {

        // $.blockUI();
        var pName = $("#province").val();
        if (String(pName ?? '').trim() != '') {
            $.post("/internal/site-options", {
                pName: pName,
                fType: 2,
                testType: 'covid19'
            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#labName").html(details[0]);
                        $("#district").html(details[1]);
                    }
                });
        } else if (pName == '') {
            $("#province").html("<?php echo _jsStringEscape($province); ?>");
            $("#labName").html("<?= _jsStringEscape($general->generateSelectOptions($testingLabs, null, "--Select--")); ?>");
            $("#labName").mentat("val", "");
            $("#district").html("<option value=''> -- Select -- </option>");
        }
        $.unblockUI();
    }

    function getLabsDistrictWise(obj) {
        // $.blockUI();
        var dName = $("#district").val();
        if (dName != '') {
            $.post("/internal/site-options", {
                dName: dName,
                fType: 2,
                testType: 'covid19'
            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#labName").html(details[1]);
                    }
                });
        } else {
            $("#labName").html("<?= _jsStringEscape($general->generateSelectOptions($testingLabs, null, "--Select--")); ?>");
        }
        $.unblockUI();
    }
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
