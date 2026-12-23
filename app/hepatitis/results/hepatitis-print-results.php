<?php

use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\GeoLocationsService;

$title = _translate("Print Hepatitis Results");

require_once APPLICATION_PATH . '/header.php';

$batQuery = "SELECT batch_code FROM batch_details where test_type ='hepatitis' AND batch_status='completed'";
$batResult = $db->rawQuery($batQuery);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);
$healthFacilites = $facilitiesService->getHealthFacilities('hepatitis');
$testingLabs = $facilitiesService->getTestingLabs('hepatitis');

$facilitiesDropdown = $general->generateSelectOptions($healthFacilites, null, "-- Select --");
$labsDropdown = $general->generateSelectOptions($testingLabs, null, "-- Select --");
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
        <h1><em class="fa-solid fa-print"></em> <?php echo _translate("Print Hepatitis Results"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
            <li class="active"><?php echo _translate("Print Hepatitis Results"); ?></li>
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
                                    <ul id="myTab" class="nav nav-tabs" style="font-size:1.4em;">
                                        <li class="active"><a href="#notPrintedData"
                                                data-toggle="tab"><?php echo _translate("Results not yet Printed"); ?>
                                            </a></li>
                                        <li><a href="#printedData" data-toggle="tab"
                                                class="printedData"><?php echo _translate("Results already Printed"); ?>
                                            </a></li>
                                    </ul>
                                    <div id="myTabContent" class="tab-content">
                                        <div class="tab-pane fade in active" id="notPrintedData">
                                            <div class="filter-panel filter-panel-collapsed">
                                            <table aria-describedby="table" class="table filter-panel-body" aria-hidden="true"
                                                style="margin-left:1%;margin-top:20px;width:98%;">
                                                <tr>
                                                    <td><strong><?php echo _translate("Sample Collection Date"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="sampleCollectionDate"
                                                            name="sampleCollectionDate" class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Select Collection Date'); ?>"
                                                            readonly style="background:#fff;" />
                                                    </td>
                                                    <!-- <td><strong><?php echo _translate("Batch Code"); ?>&nbsp;:</strong></td>
                                                    <td>
                                                        <select class="form-control" id="batchCode" name="batchCode" title="<?php echo _htmlTranslate('Select batch code'); ?>" style="width:220px;">
                                                            <option value=""> <?php echo _translate("-- Select --"); ?> </option>
                                                            <?php
                                                            foreach ($batResult as $code) {
                                                                ?>
                                                                <option value="<?= _escapeRequestValue($code['batch_code']); ?>"><?php echo $code['batch_code']; ?></option>
                                                            <?php
                                                            }
                                                            ?>
                                                        </select>
                                                    </td>-->
                                                    <td><strong><?php echo _translate("Province/State"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control select2-element" id="state"
                                                            onchange="getByProvince(this.value)" name="state"
                                                            title="<?php echo _htmlTranslate('Select Province/State'); ?>">
                                                            <?= $general->generateSelectOptions($state, null, _translate("-- Select --")); ?>
                                                        </select>
                                                    </td>

                                                    <td><strong><?php echo _translate("District/County"); ?> :</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control select2-element" id="district"
                                                            name="district"
                                                            title="<?php echo _htmlTranslate('Select Province/State'); ?>"
                                                            onchange="getByDistrict(this.value)">
                                                        </select>
                                                    </td>

                                                </tr>
                                                <tr>
                                                    <td><strong><?php echo _translate("Sample Test Date"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="sampleTestDate" name="sampleTestDate"
                                                            class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Select Sample Test Date'); ?>"
                                                            readonly style="background:#fff;" />
                                                    </td>
                                                    <td><strong>
                                                            <?php echo _translate("Sample Received at Lab"); ?>&nbsp;:
                                                        </strong></td>
                                                    <td>
                                                        <input type="text" id="sampleReceivedDate"
                                                            name="sampleReceivedDate" class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Select Sample Received Date'); ?>"
                                                            readonly style="background:#fff;" />
                                                    </td>
                                                    <td><strong><?php echo _translate("Facility Name"); ?> :</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control" id="facility" name="facility"
                                                            title="<?php echo _htmlTranslate('Select facility name'); ?>"
                                                            multiple="multiple">
                                                            <?= $facilitiesDropdown; ?>
                                                        </select>
                                                    </td>

                                                </tr>
                                                <tr>
                                                    <td><strong><?php echo _translate("Testing Labs"); ?> :</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control" id="labId" name="labId"
                                                            title="<?php echo _htmlTranslate('Select testing labs'); ?>"
                                                            multiple="multiple">
                                                            <?= $labsDropdown; ?>
                                                        </select>
                                                    </td>
                                                    <td><strong><?php echo _translate("Patient ID"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="patientId" name="patientId"
                                                            class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Enter Patient ID'); ?>"
                                                            style="background:#fff;" />
                                                    </td>
                                                    <td><strong><?php echo _translate("Patient Name"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="patientName" name="patientName"
                                                            class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Enter Patient Name'); ?>"
                                                            style="background:#fff;" />
                                                    </td>

                                                </tr>
                                                <tr>
                                                    <td><strong>
                                                            <?php echo _translate("Batch Code"); ?>&nbsp;:
                                                        </strong></td>
                                                    <td>
                                                        <input type="text" id="batchCode" name="batchCode"
                                                            class="form-control autocomplete"
                                                            placeholder="<?php echo _htmlTranslate('Enter Batch Code'); ?>"
                                                            style="background:#fff;" />
                                                    </td>
                                                    <td><strong>
                                                            <?php echo _translate("Manifest Code"); ?>&nbsp;:
                                                        </strong></td>
                                                    <td>
                                                        <?= _manifestFilter('manifestCode', 'hepatitis', 'collection'); ?>
                                                    </td>
                                                </tr>
                                            </table>
                                            <div class="filter-actions">
                                                <button type="button" onclick="searchVlRequestData();" class="filter-search btn btn-success btn-sm">
                                                    <?= _htmlTranslate("Search"); ?>
                                                </button>
                                                <button type="button" class="btn btn-danger btn-sm" onclick="document.location.href = document.location">
                                                    <?= _htmlTranslate('Reset'); ?>
                                                </button>
                                                <button type="button" class="filter-keep btn btn-primary btn-sm" onclick="$('#showhide').fadeToggle();return false;">
                                                    <?= _htmlTranslate("Manage Columns"); ?>
                                                </button>
                                            </div>
                                            </div>
                                            <span
                                                style="display: none;position:absolute;z-index: 9999 !important;color:#000;padding:5px;"
                                                id="showhide" class="">
                                                <div class="row"
                                                    style="background:#e0e0e0;float: right !important;padding: 15px;margin-top: -30px;">
                                                    <div class="col-md-12">
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="1" id="iCol1" data-showhide="sample_code"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol1"><?php echo _translate("Sample ID"); ?></label>
                                                        </div>
                                                        <?php $i = 1;
                                                        if (!$general->isStandaloneInstance()) {
                                                            $i = 2; ?>
                                                            <div class="col-md-3">
                                                                <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                    value="<?= _escapeRequestValue($i); ?>" id="iCol<?php echo $i; ?>"
                                                                    data-showhide="remote_sample_code"
                                                                    class="showhideCheckBox" /> <label
                                                                    for="iCol<?php echo $i; ?>"><?php echo _translate("Remote Sample ID"); ?></label>
                                                            </div>
                                                        <?php } ?>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="batch_code"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Batch Code"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="patient_id"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Patient ID"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>"
                                                                data-showhide="patient_first_name"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Patient's Name"); ?></label>
                                                            <br>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="facility_name"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Facility Name"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="lab_id"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Testing Labs"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="province"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Province/State"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="district"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("District/County"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="hcv_vl_count"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("HCV VL Count"); ?></label>
                                                            <br>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="hbv_vl_count"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("HBV VL Count"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>"
                                                                data-showhide="last_modified_datetime"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Last Modified On"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox" onclick="fnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="iCol<?php echo $i; ?>" data-showhide="status_name"
                                                                class="showhideCheckBox" /> <label
                                                                for="iCol<?php echo $i; ?>"><?php echo _translate("Status"); ?></label>
                                                        </div>

                                                    </div>
                                                </div>
                                            </span>
                                            <br>
                                            <div id="notPrintedResult" style="display:none;">
                                                &nbsp;<button class="btn btn-primary btn-sm"
                                                    onclick="convertSearchResultToPdf('');"><span><em
                                                            class="fa-solid fa-print"></em>
                                                        <?php echo _translate("Print Selected Results PDF"); ?>
                                                    </span></button></div>

                                            <table aria-describedby="table" id="notPrintedTable"
                                                class="table table-bordered table-striped" aria-hidden="true">
                                                <thead>
                                                    <tr>
                                                        <th><input type="checkbox" id="checkRowsData"
                                                                onclick="toggleAllVisible()" /></th>
                                                        <th data-name="sample_code"><?php echo _translate("Sample ID"); ?></th>
                                                        <?php if (!$general->isStandaloneInstance()) { ?>
                                                            <th data-name="remote_sample_code"><?php echo _translate("Remote Sample ID"); ?></th>
                                                        <?php } ?>
                                                        <th data-name="batch_code"><?php echo _translate("Batch Code"); ?></th>
                                                        <th data-name="patient_id"><?php echo _translate("Patient ID"); ?></th>
                                                        <th data-name="patient_name"><?php echo _translate("Patient Name"); ?></th>
                                                        <th scope="row" data-name="facility"><?php echo _translate("Facility Name"); ?></th>
                                                        <th data-name="lab"><?php echo _translate("Testing Labs"); ?></th>
                                                        <th data-name="state"><?php echo _translate("Province/State"); ?></th>
                                                        <th data-name="district"><?php echo _translate("District/County"); ?></th>
                                                        <th data-name="hcv_vl_count"><?php echo _translate("HCV VL Count"); ?></th>
                                                        <th data-name="hbv_vl_count"><?php echo _translate("HBV VL Count"); ?></th>
                                                        <th data-name="last_modified"><?php echo _translate("Last Modified On"); ?></th>
                                                        <th scope="row" data-name="status"><?php echo _translate("Status"); ?></th>
                                                        <th><?php echo _translate("Action"); ?></th>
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
                                            <input type="hidden" name="checkedRows" id="checkedRows" />
                                            <input type="hidden" name="totalSamplesList" id="totalSamplesList" />
                                        </div>
                                        <div class="tab-pane fade" id="printedData">
                                            <div class="filter-panel filter-panel-collapsed">
                                            <table aria-describedby="table" class="table filter-panel-body" aria-hidden="true"
                                                style="margin-left:1%;margin-top:20px;width:98%;">
                                                <tr>
                                                    <td><strong><?php echo _translate("Sample Collection Date"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="printSampleCollectionDate"
                                                            name="sampleCollectionDate" class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Select Collection Date'); ?>"
                                                            readonly style="background:#fff;" />
                                                    </td>
                                                    <!--    <td><strong><?php echo _translate("Batch Code"); ?>&nbsp;:</strong></td>
                                                    <td>
                                                        <select class="form-control" id="printBatchCode" name="batchCode" title="<?php echo _htmlTranslate('Select batch code'); ?>" style="width:220px;">
                                                            <option value=""> <?php echo _translate("-- Select --"); ?> </option>
                                                            <?php
                                                            foreach ($batResult as $code) {
                                                                ?>
                                                                <option value="<?= _escapeRequestValue($code['batch_code']); ?>"><?php echo $code['batch_code']; ?></option>
                                                            <?php
                                                            }
                                                            ?>
                                                        </select>
                                                    </td>-->
                                                    <td><strong><?php echo _translate("Province/State"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control select2-element" id="printState"
                                                            onchange="getByPrintProvince(this.value)" name="state"
                                                            title="<?php echo _htmlTranslate('Select Province/State'); ?>">
                                                            <?= $general->generateSelectOptions($state, null, _translate("-- Select --")); ?>
                                                        </select>
                                                    </td>

                                                    <td><strong><?php echo _translate("District/County"); ?> :</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control select2-element" id="printDistrict"
                                                            name="district"
                                                            title="<?php echo _htmlTranslate('Select Province/State'); ?>"
                                                            onchange="getByPrintDistrict(this.value)">
                                                        </select>
                                                    </td>


                                                </tr>
                                                <tr>
                                                    <td><strong><?php echo _translate("Sample Test Date"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="printSampleTestDate"
                                                            name="printSampleTestDate" class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Select Sample Test Date'); ?>"
                                                            readonly style="background:#fff;" />
                                                    </td>
                                                    <td><strong>
                                                            <?php echo _translate("Sample Received at Lab"); ?>&nbsp;:
                                                        </strong></td>
                                                    <td>
                                                        <input type="text" id="printSampleReceivedDate"
                                                            name="printSampleReceivedDate" class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Select Sample Received Date'); ?>"
                                                            readonly style="background:#fff;" />
                                                    </td>
                                                    <td><strong><?php echo _translate("Facility Name"); ?> :</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control" id="printFacility" name="facility"
                                                            title="<?php echo _htmlTranslate('Select facility name'); ?>"
                                                            multiple="multiple">
                                                            <?= $facilitiesDropdown; ?>
                                                        </select>
                                                    </td>


                                                </tr>
                                                <tr>
                                                    <td><strong><?php echo _translate("Testing Labs"); ?> :</strong>
                                                    </td>
                                                    <td>
                                                        <select class="form-control" id="printLabId" name="printLabId"
                                                            title="<?php echo _htmlTranslate('Select testing labs'); ?>"
                                                            multiple="multiple">
                                                            <?= $labsDropdown; ?>
                                                        </select>
                                                    </td>
                                                    <td><strong><?php echo _translate("Patient ID"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="printPatientId" name="patientId"
                                                            class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Enter Patient ID'); ?>"
                                                            style="background:#fff;" />
                                                    </td>
                                                    <td><strong><?php echo _translate("Patient Name"); ?>&nbsp;:</strong>
                                                    </td>
                                                    <td>
                                                        <input type="text" id="printPatientName" name="patientName"
                                                            class="form-control"
                                                            placeholder="<?php echo _htmlTranslate('Enter Patient Name'); ?>"
                                                            style="background:#fff;" />
                                                    </td>

                                                </tr>
                                                <tr>
                                                    <td><strong>
                                                            <?php echo _translate("Batch Code"); ?>&nbsp;:
                                                        </strong></td>
                                                    <td>
                                                        <input type="text" id="printBatchCode" name="printBatchCode"
                                                            class="form-control autocomplete"
                                                            placeholder="<?php echo _htmlTranslate('Enter Batch Code'); ?>"
                                                            style="background:#fff;" />
                                                    </td>
                                                    <td><strong>
                                                            <?php echo _translate("Manifest Code"); ?>&nbsp;:
                                                        </strong></td>
                                                    <td>
                                                        <?= _manifestFilter('printManifestCode', 'hepatitis', 'collection'); ?>
                                                    </td>
                                                </tr>
                                            </table>
                                            <div class="filter-actions">
                                                <button type="button" onclick="searchPrintedVlRequestData();" class="filter-search btn btn-success btn-sm">
                                                    <?= _htmlTranslate("Search"); ?>
                                                </button>
                                                <button type="button" class="btn btn-danger btn-sm" onclick="document.location.href = document.location">
                                                    <?= _htmlTranslate('Reset'); ?>
                                                </button>
                                                <button type="button" class="filter-keep btn btn-primary btn-sm" onclick="$('#printShowhide').fadeToggle();return false;">
                                                    <?= _htmlTranslate("Manage Columns"); ?>
                                                </button>
                                            </div>
                                            </div>
                                            <span
                                                style="display: none;position:absolute;z-index: 9999 !important;color:#000;padding:5px;"
                                                id="printShowhide" class="">
                                                <div class="row"
                                                    style="background:#e0e0e0;float: right !important;padding: 15px;margin-top: -30px;">
                                                    <div class="col-md-12">
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);" value="1"
                                                                id="printiCol1" data-showhide="sample_code"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol1"><?php echo _translate("Sample ID"); ?></label>
                                                        </div>
                                                        <?php $i = 1;
                                                        if (!$general->isStandaloneInstance()) {
                                                            $i = 2; ?>
                                                            <div class="col-md-3">
                                                                <input type="checkbox"
                                                                    onclick="printfnShowHide(this.value);"
                                                                    value="<?= _escapeRequestValue($i); ?>"
                                                                    id="printiCol<?php echo $i; ?>"
                                                                    data-showhide="remote_sample_code"
                                                                    class="printShowhideCheckBox" /> <label
                                                                    for="printiCol<?php echo $i; ?>"><?php echo _translate("Remote Sample ID"); ?></label>
                                                            </div>
                                                        <?php } ?>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="batch_code"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Batch Code"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="patient_id"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Patient ID"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="patient_first_name"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Patient's Name"); ?></label>
                                                            <br>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="facility_name"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Facility Name"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>" data-showhide="lab_id"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Testing Labs"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>" data-showhide="province"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Province/State"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>" data-showhide="district"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("District/County"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="hcv_vl_count"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("HCV VL Count"); ?></label>
                                                            <br>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="hbv_vl_count"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("HBV VL Count"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="last_modified_datetime"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Last Modified On"); ?></label>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <input type="checkbox"
                                                                onclick="printfnShowHide(this.value);"
                                                                value="<?php echo $i += 1; ?>"
                                                                id="printiCol<?php echo $i; ?>"
                                                                data-showhide="status_name"
                                                                class="printShowhideCheckBox" /> <label
                                                                for="printiCol<?php echo $i; ?>"><?php echo _translate("Status"); ?></label>
                                                        </div>

                                                    </div>
                                                </div>
                                            </span>
                                            <br>
                                            <div id="printedResult" style="display:none;">
                                                &nbsp;<button class="btn btn-primary btn-sm"
                                                    onclick="convertSearchResultToPdf('','printData');"><em
                                                        class="fa-solid fa-print"></em><span>
                                                        <?php echo _translate("Print Selected Results PDF"); ?>
                                                    </span></button></div>
                                            <table aria-describedby="table" id="alreadyPrintedTable"
                                                class="table table-bordered table-striped" aria-hidden="true">
                                                <thead>
                                                    <tr>
                                                        <th><input type="checkbox" id="checkPrintedRowsData"
                                                                onclick="toggleAllPrintedVisible()" /></th>
                                                        <th data-name="sample_code"><?php echo _translate("Sample ID"); ?></th>
                                                        <?php if (!$general->isStandaloneInstance()) { ?>
                                                            <th data-name="remote_sample_code"><?php echo _translate("Remote Sample ID"); ?></th>
                                                        <?php } ?>
                                                        <th data-name="batch_code"><?php echo _translate("Batch Code"); ?></th>
                                                        <th data-name="patient_id"><?php echo _translate("Patient ID"); ?></th>
                                                        <th data-name="patient_name"><?php echo _translate("Patient Name"); ?></th>
                                                        <th scope="row" data-name="facility"><?php echo _translate("Facility Name"); ?></th>
                                                        <th data-name="lab"><?php echo _translate("Testing Labs"); ?></th>
                                                        <th data-name="state"><?php echo _translate("Province/State"); ?></th>
                                                        <th data-name="district"><?php echo _translate("District/County"); ?></th>
                                                        <th data-name="hcv_vl_count"><?php echo _translate("HCV VL Count"); ?></th>
                                                        <th data-name="hbv_vl_count"><?php echo _translate("HBV VL Count"); ?></th>
                                                        <th data-name="last_modified"><?php echo _translate("Last Modified On"); ?></th>
                                                        <th scope="row" data-name="status"><?php echo _translate("Status"); ?></th>
                                                        <th><?php echo _translate("Action"); ?></th>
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
                                            <input type="hidden" name="checkedPrintedRows" id="checkedPrintedRows" />
                                            <input type="hidden" name="totalSamplesPrintedList"
                                                id="totalSamplesPrintedList" />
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
<script src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript">
    var startDate = "";
    var endDate = "";
    var selectedRows = [];
    var selectedRowsId = [];
    var selectedPrintedRows = [];
    var selectedPrintedRowsId = [];
    var oTable = null;
    var opTable = null;
    $(document).ready(function () {

        $("#batchCode, #printBatchCode").autocomplete({
            source: function (request, response) {
                // Fetch data
                $.ajax({
                    url: "/batch/get-batch-code-helper.php",
                    type: 'post',
                    dataType: "json",
                    data: {
                        search: request.term,
                        type: 'hepatitis'
                    },
                    success: function (data) {
                        response(data);
                    }

                });
            }
        });


        var i = '<?php echo _jsStringEscape($i); ?>';
        $(".printedData").click(function () {
            loadPrintedVlRequestData();

            for (colNo = 0; colNo <= i; colNo++) {
                $("#printiCol" + colNo).attr("checked", opTable.fnSettings().aoColumns[parseInt(colNo)].bVisible);
                if (opTable.fnSettings().aoColumns[colNo].bVisible) {
                    $("#printiCol" + colNo + "-sort").show();
                } else {
                    $("#printiCol" + colNo + "-sort").hide();
                }
            }
        });
        $("#state, #printState").select2({
            placeholder: "<?php echo _jsTranslate("Select Province"); ?>",
            width: '100%'
        });
        $("#district, #printDistrict").select2({
            placeholder: "<?php echo _jsTranslate("Select District"); ?>",
            width: '100%'
        });
        $("#facility,#printFacility, #labId, #printLabId").select2({
            placeholder: "<?php echo _jsTranslate("Select Facilities"); ?>",
            width: '100%'
        });
        $('#sampleCollectionDate,#sampleTestDate,#sampleReceivedDate,#printSampleCollectionDate,#printSampleTestDate,#printSampleReceivedDate').daterangepicker({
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
        $('#sampleCollectionDate,#sampleTestDate,#sampleReceivedDate,#printSampleCollectionDate,#printSampleTestDate,#printSampleReceivedDate').val("");
        loadVlRequestData();
        //loadPrintedVlRequestData();
        $(".showhideCheckBox").change(function () {
            if ($(this).attr('checked')) {
                idpart = $(this).attr('data-showhide');
                $("#" + idpart + "-sort").show();
            } else {
                idpart = $(this).attr('data-showhide');
                $("#" + idpart + "-sort").hide();
            }
        });
        $(".printShowhideCheckBox").change(function () {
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
        $("#printShowhide").hover(function () { }, function () {
            $(this).fadeOut('slow')
        });
        for (colNo = 0; colNo <= i; colNo++) {
            $("#iCol" + colNo).attr("checked", oTable.fnSettings().aoColumns[parseInt(colNo)].bVisible);
            if (oTable.fnSettings().aoColumns[colNo].bVisible) {
                $("#iCol" + colNo + "-sort").show();
            } else {
                $("#iCol" + colNo + "-sort").hide();
            }
        }

    });

    function fnShowHide(iCol) {
        var bVis = oTable.fnSettings().aoColumns[iCol].bVisible;
        oTable.fnSetColumnVis(iCol, bVis ? false : true);
    }

    function printfnShowHide(iCol) {
        var bVis = opTable.fnSettings().aoColumns[iCol].bVisible;
        opTable.fnSetColumnVis(iCol, bVis ? false : true);
    }

    function loadVlRequestData() {
        $.blockUI();
        oTable = $('#notPrintedTable').dataTable({
            "bJQueryUI": false,
            "bAutoWidth": false,
            "bInfo": true,
            "bScrollCollapse": true,
            //"bStateSave": true,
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
                "sClass": "center",
                "bVisible": false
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
                "sClass": "center",
                "bVisible": false
            },
            {
                "sClass": "center",
                "bVisible": false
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
                "sClass": "center",
                "bSortable": false
            },
            ],
            "aaSorting": [
                [$('#notPrintedTable thead th[data-name="last_modified"]').index(), "desc"]
            ],
            "fnDrawCallback": function () {
                var checkBoxes = document.getElementsByName("chk[]");
                len = checkBoxes.length;
                for (c = 0; c < len; c++) {
                    if (jQuery.inArray(checkBoxes[c].id, selectedRowsId) != -1) {
                        checkBoxes[c].setAttribute("checked", true);
                    }
                }
            },
            "bProcessing": true,
            "bServerSide": true,
            "sAjaxSource": "/hepatitis/results/get-results-for-print.php",
            "fnServerData": function (sSource, aoData, fnCallback) {
                aoData.push({
                    "name": "state",
                    "value": $("#state").val()
                });
                aoData.push({
                    "name": "district",
                    "value": $("#district").val()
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
                    "name": "sampleCollectionDate",
                    "value": $("#sampleCollectionDate").val()
                });
                aoData.push({
                    "name": "facilityName",
                    "value": $("#facility").val()
                });
                aoData.push({
                    "name": "labId",
                    "value": $("#labId").val()
                });
                aoData.push({
                    "name": "vlPrint",
                    "value": 'not-print'
                });
                aoData.push({
                    "name": "sampleTestDate",
                    "value": $("#sampleTestDate").val()
                });
                aoData.push({
                    "name": "sampleReceivedDate",
                    "value": $("#sampleReceivedDate").val()
                });
                aoData.push({
                    "name": "batchCode",
                    "value": $("#batchCode").val()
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
                    "success": function (json) {
                        $("#totalSamplesList").val(json.iTotalDisplayRecords);
                        fnCallback(json);
                    }
                });
            }
        });
        $.unblockUI();
    }

    function loadPrintedVlRequestData() {
        $.blockUI();
        opTable = $('#alreadyPrintedTable').dataTable({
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
                "sClass": "center",
                "bVisible": false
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
                "sClass": "center",
                "bVisible": false
            },
            {
                "sClass": "center",
                "bVisible": false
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
                "sClass": "center",
                "bSortable": false
            },
            ],
            "aaSorting": [
                [$('#alreadyPrintedTable thead th[data-name="last_modified"]').index(), "desc"]
            ],
            "fnDrawCallback": function () {
                var checkBoxes = document.getElementsByName("chkPrinted[]");
                len = checkBoxes.length;
                for (c = 0; c < len; c++) {
                    if (jQuery.inArray(checkBoxes[c].id, selectedPrintedRowsId) != -1) {
                        checkBoxes[c].setAttribute("checked", true);
                    }
                }
            },
            "bProcessing": true,
            "bServerSide": true,
            "sAjaxSource": "/hepatitis/results/get-results-for-print.php",
            "fnServerData": function (sSource, aoData, fnCallback) {
                aoData.push({
                    "name": "batchCode",
                    "value": $("#batchCode").val()
                });
                aoData.push({
                    "name": "sampleCollectionDate",
                    "value": $("#printSampleCollectionDate").val()
                });
                aoData.push({
                    "name": "facilityName",
                    "value": $("#printFacility").val()
                });
                aoData.push({
                    "name": "labId",
                    "value": $("#printLabId").val()
                });
                aoData.push({
                    "name": "vlPrint",
                    "value": 'print'
                });

                aoData.push({
                    "name": "sampleTestDate",
                    "value": $("#printSampleTestDate").val()
                });
                aoData.push({
                    "name": "sampleReceivedDate",
                    "value": $("#printSampleReceivedDate").val()
                });
                aoData.push({
                    "name": "batchCode",
                    "value": $("#printBatchCode").val()
                });
                aoData.push({
                    "name": "manifestCode",
                    "value": $("#printManifestCode").val()
                });
                $.ajax({
                    "dataType": 'json',
                    "type": "POST",
                    "url": sSource,
                    "data": aoData,
                    "success": function (json) {
                        $("#totalSamplesPrintedList").val(json.iTotalDisplayRecords);
                        fnCallback(json);
                    }
                });
            }
        });
        $.unblockUI();
    }

    function searchVlRequestData() {
        $.blockUI();
        oTable.fnDraw();
        $.unblockUI();
    }

    function searchPrintedVlRequestData() {
        $.blockUI();
        opTable.fnDraw();
        $.unblockUI();
    }

    function resultPDF(id, newData) {
        blockForPdf();
        <?php
        $path = '';
        $path = '/hepatitis/results/generate-result-pdf.php';
        ?>
        $.post("<?php echo _jsStringEscape($path); ?>", {
            source: 'print',
            id: id,
            newData: newData
        },
            function (data) {
                if (data == "" || data == null || data == undefined) {
                    $.unblockUI();
                    alert("<?php echo _jsTranslate("Unable to generate download"); ?>");
                } else {
                    $.unblockUI();
                    window.open('/download.php?f=' + data, '_blank');
                    // The Print button is the same on both tabs. Only a first print changes a list.
                    if ($('#notPrintedData').hasClass('active')) {
                        removePrintedRows(oTable, opTable, [String(id)]);
                    }
                }
            }).fail(function(xhr) {
            $.unblockUI();
            alert(ajaxErrorMessage(xhr, "<?= _jsTranslate('Unable to generate download'); ?>"));
        });
    }

    function convertSearchResultToPdf(id, newData = null) {
        blockForPdf();
        <?php
        $path = '';
        $path = '/hepatitis/results/generate-result-pdf.php';
        ?>
        if (newData == null) {
            var rowsLength = selectedRows.length;
            var totalCount = $("#totalSamplesList").val();
            var checkedRow = $("#checkedRows").val();
        } else {
            var rowsLength = selectedPrintedRows.length;
            var totalCount = $("#totalSamplesPrintedList").val();
            var checkedRow = $("#checkedPrintedRows").val();
        }
        if (rowsLength != 0 && rowsLength > 100) {
            $.unblockUI();
            alert("<?php echo _jsTranslate("You have selected"); ?> " + rowsLength + " <?php echo _translate("results out of the maximum allowed 100 at a time", true); ?>");
            return false;
        } else if (totalCount != 0 && totalCount > 100 && rowsLength == 0) {
            $.unblockUI();
            alert("<?php echo _jsTranslate("Maximum of 100 results allowed to print at a time"); ?>");
            return false;
        } else {
            id = checkedRow;
        }
        var printedIds = id ? String(id).split(',') : [];
        $.post("<?php echo _jsStringEscape($path); ?>", {
            source: 'print',
            id: id,
            newData: newData
        },
            function (data) {
                if (data == "" || data == null || data == undefined) {
                    $.unblockUI();
                    alert("<?php echo _jsTranslate("Unable to generate download"); ?>");
                } else {
                    $.unblockUI();
                    window.open('/download.php?f=' + data, '_blank');
                    if (newData == null) {
                        selectedRows = [];
                        $(".checkRows").prop('checked', false);
                        $("#checkRowsData").prop('checked', false);
                    } else {
                        selectedPrintedRows = [];
                        $(".checkPrintedRows").prop('checked', false);
                        $("#checkPrintedRowsData").prop('checked', false);
                    }
                    if (selectedRows != "") {
                        $("#notPrintedResult").css('display', 'block');
                    } else {
                        $("#notPrintedResult").css('display', 'none');
                    }
                    if (selectedPrintedRows != "") {
                        $("#printedResult").css('display', 'block');
                    } else {
                        $("#printedResult").css('display', 'none');
                    }
                    if (newData == null) {
                        removePrintedRows(oTable, opTable, printedIds);
                    }
                }
            }).fail(function(xhr) {
            $.unblockUI();
            alert(ajaxErrorMessage(xhr, "<?= _jsTranslate('Unable to generate download'); ?>"));
        });
    }

    function checkedRow(obj) {
        if ($(obj).is(':checked')) {
            if ($.inArray(obj.value, selectedRows) == -1) {
                selectedRows.push(obj.value);
                selectedRowsId.push(obj.id);
            }
        } else {
            selectedRows.splice($.inArray(obj.value, selectedRows), 1);
            selectedRowsId.splice($.inArray(obj.id, selectedRowsId), 1);
            $("#checkRowsData").attr("checked", false);
        }
        if (selectedRows != "") {
            $("#notPrintedResult").css('display', 'block');
        } else {
            $("#notPrintedResult").css('display', 'none');
        }
        $("#checkedRows").val(selectedRows.join());
    }

    function checkedPrintedRow(obj) {
        if ($(obj).is(':checked')) {
            if ($.inArray(obj.value, selectedRows) == -1) {
                selectedPrintedRows.push(obj.value);
                selectedPrintedRowsId.push(obj.id);
            }
        } else {
            selectedPrintedRows.splice($.inArray(obj.value, selectedPrintedRows), 1);
            selectedPrintedRowsId.splice($.inArray(obj.id, selectedPrintedRowsId), 1);
            $("#checkPrintedRowsData").attr("checked", false);
        }
        if (selectedPrintedRows != "") {
            $("#printedResult").css('display', 'block');
        } else {
            $("#printedResult").css('display', 'none');
        }
        $("#checkedPrintedRows").val(selectedPrintedRows.join());
    }

    function toggleAllVisible() {
        //alert(tabStatus);
        $(".checkRows").each(function () {
            $(this).prop('checked', false);
            selectedRows.splice($.inArray(this.value, selectedRows), 1);
            selectedRowsId.splice($.inArray(this.id, selectedRowsId), 1);
        });
        if ($("#checkRowsData").is(':checked')) {
            $(".checkRows").each(function () {
                $(this).prop('checked', true);
                selectedRows.push(this.value);
                selectedRowsId.push(this.id);
            });
        } else {
            $(".checkRows").each(function () {
                $(this).prop('checked', false);
                selectedRows.splice($.inArray(this.value, selectedRows), 1);
                selectedRowsId.splice($.inArray(this.id, selectedRowsId), 1);
                $("#status").prop('disabled', true);
            });
        }
        if (selectedRows != "") {
            $("#notPrintedResult").css('display', 'block');
        } else {
            $("#notPrintedResult").css('display', 'none');
        }
        $("#checkedRows").val(selectedRows.join());
    }

    function toggleAllPrintedVisible() {
        //alert(tabStatus);
        $(".checkPrintedRows").each(function () {
            $(this).prop('checked', false);
            selectedPrintedRows.splice($.inArray(this.value, selectedPrintedRows), 1);
            selectedPrintedRowsId.splice($.inArray(this.id, selectedPrintedRowsId), 1);
        });
        if ($("#checkPrintedRowsData").is(':checked')) {
            $(".checkPrintedRows").each(function () {
                $(this).prop('checked', true);
                selectedPrintedRows.push(this.value);
                selectedPrintedRowsId.push(this.id);
            });
        } else {
            $(".checkPrintedRows").each(function () {
                $(this).prop('checked', false);
                selectedPrintedRows.splice($.inArray(this.value, selectedPrintedRows), 1);
                selectedPrintedRowsId.splice($.inArray(this.id, selectedPrintedRowsId), 1);
                $("#status").prop('disabled', true);
            });
        }
        if (selectedPrintedRows != "") {
            $("#printedResult").css('display', 'block');
        } else {
            $("#printedResult").css('display', 'none');
        }
        $("#checkedPrintedRows").val(selectedPrintedRows.join());
    }

    function getByProvince(provinceId) {
        $("#district").html('');
        $("#facility").html('');
        $("#labId").html('');
        $.post("/common/get-by-province-id.php", {
            provinceId: provinceId,
            districts: true,
            facilities: true,
            labs: true,
        },
            function (data) {
                Obj = $.parseJSON(data);
                $("#district").html(Obj['districts']);
                $("#facility").html(Obj['facilities']);
                $("#labId").html(Obj['labs']);
            });

    }

    function getByPrintProvince(provinceId) {
        $("#printDistrict").html('');
        $("#printFacility").html('');
        $("#printLabId").html('');
        $.post("/common/get-by-province-id.php", {
            provinceId: provinceId,
            districts: true,
            facilities: true,
            labs: true,
        },
            function (data) {
                Obj = $.parseJSON(data);
                $("#printDistrict").html(Obj['districts']);
                $("#printFacility").html(Obj['facilities']);
                $("#printLabId").html(Obj['labs']);
            });

    }

    function getByDistrict(districtId) {
        $("#facility").html('');
        $("#labId").html('');
        $.post("/common/get-by-district-id.php", {
            districtId: districtId,
            facilities: true,
            labs: true,
        },
            function (data) {
                Obj = $.parseJSON(data);
                $("#facility").html(Obj['facilities']);
                $("#labId").html(Obj['labs']);
            });

    }

    function getByPrintDistrict(districtId) {
        $("#printFacility").html('');
        $("#printLabId").html('');
        $.post("/common/get-by-district-id.php", {
            districtId: districtId,
            facilities: true,
            labs: true,
        },
            function (data) {
                Obj = $.parseJSON(data);
                $("#printFacility").html(Obj['facilities']);
                $("#printLabId").html(Obj['labs']);
            });

    }
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
