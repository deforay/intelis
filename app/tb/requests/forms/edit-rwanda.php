<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/tom-select.css') ?>" />

<?php
// imported in tb-add-request.php based on country in global config

use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Services\TbService;
use App\Services\FacilitiesService;

$pResult = $general->fetchDataFromTable('geographical_divisions', "geo_parent = 0 AND geo_status='active'");

// Getting the list of Provinces, Districts and Facilities
/** @var TbService $tbService */
$tbService = ContainerRegistry::get(TbService::class);
$tbResults = $tbService->getTbResults();

$tbXPertResults = $tbService->getTbResults('x-pert');
$tbLamResults = $tbService->getTbResults('lam');
$specimenTypeResult = $tbService->getTbSampleTypes();
$tbReasonsForTesting = $tbService->getTbReasonsForTesting();

$rKey = '';
$sKey = '';
$sFormat = '';
if ($_SESSION['accessType'] == 'collection-site') {
    $sampleCodeKey = 'remote_sample_code_key';
    $sampleCode = 'remote_sample_code';
    $rKey = 'R';
} else {
    $sampleCodeKey = 'sample_code_key';
    $sampleCode = 'sample_code';
    $rKey = '';
}
$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $tbInfo['facility_id'], '-- Select --');
$microscope = ["No AFB" => "No AFB", "1+" => "1+", "2+" => "2+", "3+" => "3+"];

//$typeOfPatient = (!empty($tbInfo['patient_type'])) ? (array) json_decode((string) $tbInfo['patient_type']) : [];
$typeOfPatient = $tbInfo['patient_type'];
$reasonForTbTest = (!empty($tbInfo['reason_for_tb_test'])) ? (array) json_decode((string) $tbInfo['reason_for_tb_test']) : [];
$testTypeRequested = (!empty($tbInfo['tests_requested'])) ? (array) json_decode((string) $tbInfo['tests_requested']) : [];
$purposeOfTest = !empty($tbInfo['reason_for_tb_test']) ? json_decode((string) $tbInfo['reason_for_tb_test']) : '';
$tbInfo['risk_factors'] = !empty($tbInfo['risk_factors']) ? json_decode((string) $tbInfo['risk_factors'], true) : [];

// Auto-select lab for LIS instances
$isLisInstance = $general->isLISInstance();
$currentLabId = null;
if ($isLisInstance) {
    $currentLabId = $general->getSystemConfig('sc_testing_lab_id');
}
?>

<div class="content-wrapper">
    <!-- Content Header -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em>
            <?php echo _translate("TB LABORATORY TEST REQUEST FORM"); ?>
        </h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em>
                    <?php echo _translate("Home"); ?>
                </a></li>
            <li class="active">
                <?php echo _translate("Edit Request"); ?>
            </li>
        </ol>
    </section>

    <!-- Main content -->
    <section class="content">
        <div class="box box-default">
            <div class="box-header with-border">
                <div class="pull-right" style="font-size:15px;">
                    <span class="mandatory">*</span>
                    <?= _translate("indicates required fields"); ?>
                </div>
            </div>

            <div class="box-body">
                <form class="form-horizontal" method="post" name="editTbRequestForm" id="editTbRequestForm"
                    autocomplete="off" action="tb-edit-request-helper.php">
                    <!-- FACILITY INFORMATION -->
                    <div class="box box-default">
                        <div class="box-body">
                            <div class="box-header with-border sectionHeader" style="display: flex;">
                                <div class="col-md-7">
                                    <h3 class="box-title">
                                        <?php echo _translate("FACILITY INFORMATION"); ?>
                                    </h3>
                                </div>
                                <div class="col-md-5" style="display: flex;">
                                    <?php if ($_SESSION['accessType'] == 'collection-site') { ?>
                                        <span style="width: 20%;"><label class="label-control" for="sampleCode">
                                                <?php echo _translate("Sample ID"); ?>
                                            </label></span>
                                        <span style="width: 80%;" id="sampleCodeInText">
                                            <?php echo (isset($tbInfo['remote_sample_code']) && $tbInfo['remote_sample_code'] != "") ? $tbInfo['remote_sample_code'] : $tbInfo['sample_code']; ?>
                                        </span>
                                        <input type="hidden" id="sampleCode" name="sampleCode" />
                                    <?php } else { ?>
                                        <span style="width: 20%;"><label class="label-control" for="sampleCode">
                                                <?php echo _translate("Sample ID"); ?><span class="mandatory">*</span>
                                            </label></span>
                                        <input style="width: 80%;" value="<?= _escapeRequestValue($tbInfo['sample_code']); ?>" type="text"
                                            class="form-control isRequired" id="sampleCode" name="sampleCode" readonly
                                            placeholder="<?= _htmlTranslate("Sample ID"); ?>"
                                            title="<?php echo _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" />
                                    <?php } ?>
                                </div>
                            </div>

                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Enter requesting Clinician/Nurse details"); ?>
                                </h3>
                            </div>

                            <table class="table" style="width:100%">
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="province">
                                            <?php echo _translate("Province"); ?><span class="mandatory">*</span>
                                        </label>
                                        <select class="form-control select2 isRequired" name="province" id="province"
                                            title="<?php echo _htmlTranslate("Select State"); ?>"
                                            onchange="getfacilityDetails(this);">
                                            <?php echo $province; ?>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="district">
                                            <?php echo _translate("District"); ?><span class="mandatory">*</span>
                                        </label>
                                        <select class="form-control select2 isRequired" name="district" id="district"
                                            title="<?php echo _htmlTranslate("Select County"); ?>"
                                            onchange="getfacilityDistrictwise(this);">
                                            <option value=""> --
                                                <?php echo _translate("Select"); ?> --
                                            </option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="facilityId">
                                            <?php echo _translate("Health Facility Name"); ?><span
                                                class="mandatory">*</span>
                                        </label>
                                        <select class="form-control isRequired" name="facilityId" id="facilityId"
                                            title="<?php echo _htmlTranslate("Select facility"); ?>"
                                            onchange="getfacilityProvinceDetails(this);">
                                            <?php echo $facility; ?>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <!-- <td style="width: 33.33%;">
                                        <label class="label-control" for="affiliatedDistrictHospital">
                                            <?php echo _translate("Affiliated District Hospital"); ?>
                                        </label>
                                        <input type="text" class="form-control" id="affiliatedDistrictHospital"
                                            name="affiliatedDistrictHospital"
                                            value="<?= _escapeRequestValue($tbInfo['affiliated_district_hospital'] ?? ''); ?>"
                                            placeholder="<?php echo _htmlTranslate("Enter affiliated district hospital"); ?>"
                                            title="<?php echo _htmlTranslate("Enter affiliated district hospital"); ?>" />
                                    </td> -->
                                    <!-- <td style="width: 33.33%;">
                                        <label class="label-control" for="affiliatedLabId">
                                            <?php echo _translate("Affiliated TB Testing Site"); ?>
                                        </label>
                                        <select name="affiliatedLabId" id="affiliatedLabId" class="form-control select2"
                                            title="<?php echo _htmlTranslate("Select affiliated TB testing site"); ?>">
                                            <?= $general->generateSelectOptions($testingLabs, $tbInfo['affiliated_lab_id'], '-- Select --'); ?>
                                        </select>
                                    </td> -->
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="labId">
                                            <?php echo _translate("Testing Laboratory"); ?><span
                                                class="mandatory">*</span>
                                        </label>
                                        <select name="labId" id="labId" class="form-control select2 isRequired"
                                            title="<?php echo _htmlTranslate("Select Testing Laboratory"); ?>">
                                            <?= $general->generateSelectOptions($testingLabs, $tbInfo['lab_id'], '-- Select --'); ?>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <?php if ($_SESSION['accessType'] != 'collection-site') { ?>
                                            <label class="label-control" for="labAssignedCode"><?= _translate("Lab Assigned Code"); ?></label>
                                            <input type="text" class="form-control" id="labAssignedCode" name="labAssignedCode" maxlength="32"
                                                value="<?= _sanitizeOutput($tbInfo['lab_assigned_code'] ?? ''); ?>"
                                                placeholder="<?= _htmlTranslate("Enter Lab Assigned Code"); ?>"
                                                title="<?= _htmlTranslate("Enter Lab Assigned Code"); ?>"
                                                onblur="warnIfValueInUse('form-tb.lab-assigned-code', this, '<?= (int) $tbInfo['tb_id']; ?>', '<?= _jsTranslate("This lab assigned code already exists. Enter a different code."); ?>', null)" />
                                        <?php } ?>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="fundingSource"><?= _translate("Source of Funding"); ?></label>
                                        <select name="fundingSource" id="fundingSource" class="form-control"
                                            title="<?= _htmlTranslate("Select the funding source"); ?>">
                                            <?= $general->generateSelectOptions(array_column($fundingSourceList, 'funding_source_name', 'funding_source_id'), $tbInfo['funding_source'], '-- ' . _translate('Select') . ' --'); ?>
                                        </select>
                                    </td>
                                </tr>
                            </table>

                            <!-- PATIENT DETAILS -->
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    <?php echo _translate("PATIENT DETAILS"); ?>:
                                </h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Enter patient identification, contact details, and type of patient"); ?>
                                </h3>
                                <a style="margin-top:-0.35%;margin-left:10px;" href="javascript:void(0);"
                                    class="btn btn-default pull-right btn-sm" onclick="showPatientList();"><em
                                        class="fa-solid fa-magnifying-glass"></em>
                                    <?php echo _translate("Search"); ?>
                                </a>
                                <span id="showEmptyResult"
                                    style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;
                                        <?php echo _translate("No Patient Found"); ?>
                                    </strong></span>
                                <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo"
                                    class="pull-right"
                                    placeholder="<?php echo _htmlTranslate("Enter Patient ID or Patient Name"); ?>"
                                    title="<?php echo _htmlTranslate("Enter ART number or patient name"); ?>" />
                            </div>

                            <table class="table" style="width:100%">
                                <tr class="encryptPIIContainer">
                                    <td style="width: 33.33%;">
                                        <label for="encryptPII">
                                            <?= _translate('Encrypt PII'); ?>
                                        </label>
                                        <select name="encryptPII" id="encryptPII" class="form-control"
                                            title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                            <option value="">
                                                <?= _translate('--Select--'); ?>
                                            </option>
                                            <option value="no" <?php echo ($tbInfo['is_encrypted'] == "no") ? "selected='selected'" : ""; ?>>
                                                <?= _translate('No'); ?>
                                            </option>
                                            <option value="yes" <?php echo ($tbInfo['is_encrypted'] == "yes") ? "selected='selected'" : ""; ?>>
                                                <?= _translate('Yes'); ?>
                                            </option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;"></td>
                                    <td style="width: 33.33%;"></td>
                                </tr>
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="trackerNo">
                                            <?= _translate('e-TB tracker No.'); ?>
                                        </label>
                                        <input type="text" value="<?= _escapeRequestValue($tbInfo['etb_tracker_number']); ?>"
                                            class="form-control" id="trackerNo" name="trackerNo"
                                            placeholder="<?php echo _htmlTranslate("Enter the e-TB tracker number"); ?>"
                                            title="
                                        <?php echo _htmlTranslate("Enter the e-TB tracker number"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="dob">
                                            <?= _translate('Date of Birth'); ?><span class="mandatory">*</span>
                                        </label>
                                        <input type="text"
                                            value="<?php echo DateUtility::humanReadableDateFormat($tbInfo['patient_dob']); ?>"
                                            class="form-control date isRequired" id="dob" name="dob"
                                            placeholder="<?php echo _htmlTranslate("Date of Birth"); ?>"
                                            title="<?php echo _htmlTranslate("Enter Date of Birth"); ?>"
                                            onchange="calculateAgeInYears('dob', 'patientAge');" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="patientAge">
                                            <?= _translate('Age (years)'); ?><span class="mandatory">*</span>
                                        </label>
                                        <input type="number" value="<?= _escapeRequestValue($tbInfo['patient_age']); ?>" max="150"
                                            maxlength="3" class="form-control isRequired" id="patientAge"
                                            name="patientAge" placeholder="<?php echo _htmlTranslate("Age (in years)"); ?>"
                                            title="<?php echo _htmlTranslate("Enter the patient age"); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="patientId">
                                            <?php echo _translate("Patient ID"); ?>
                                        </label>
                                        <input type="text" value="<?= _escapeRequestValue($tbInfo['patient_id']); ?>"
                                            class="form-control patientId" id="patientId" name="patientId"
                                            placeholder="<?= _htmlTranslate("Patient ID"); ?>"
                                            title="<?php echo _htmlTranslate("Enter Patient ID"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="patientGender">
                                            <?php echo _translate("Sex"); ?><span class="mandatory">*</span>
                                        </label>
                                        <select class="form-control isRequired" name="patientGender" id="patientGender"
                                            title="<?php echo _htmlTranslate("Select sex"); ?>">
                                            <option value=''> --
                                                <?php echo _translate("Select"); ?> --
                                            </option>
                                            <option value='male' <?php echo (isset($tbInfo['patient_gender']) && !empty($tbInfo['patient_gender']) && $tbInfo['patient_gender'] == 'male') ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("Male"); ?>
                                            </option>
                                            <option value='female' <?php echo (isset($tbInfo['patient_gender']) && !empty($tbInfo['patient_gender']) && $tbInfo['patient_gender'] == 'female') ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("Female"); ?>
                                            </option>
                                            <option value='other' <?php echo (isset($tbInfo['patient_gender']) && !empty($tbInfo['patient_gender']) && $tbInfo['patient_gender'] == 'other') ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("Other"); ?>
                                            </option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="firstName">
                                            <?php echo _translate("First Name"); ?><span class="mandatory">*</span>
                                        </label>
                                        <input type="text" value="<?= _escapeRequestValue($tbInfo['patient_name']); ?>"
                                            class="form-control isRequired" id="firstName" name="firstName"
                                            placeholder="<?php echo _htmlTranslate("First Name"); ?>"
                                            title="<?php echo _htmlTranslate("Enter First name"); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="lastName">
                                            <?php echo _translate("Surname"); ?>
                                        </label>
                                        <input type="text" value="<?= _escapeRequestValue($tbInfo['patient_surname']); ?>"
                                            class="form-control" id="lastName" name="lastName"
                                            placeholder="<?php echo _htmlTranslate("Last name"); ?>"
                                            title="<?php echo _htmlTranslate("Enter Last name"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="patientPhoneNumber">
                                            <?php echo _translate("Phone contact"); ?>:
                                        </label>
                                        <input type="text" value="<?= _escapeRequestValue($tbInfo['patient_phone']); ?>"
                                            class="form-control checkNum" id="patientPhoneNumber"
                                            name="patientPhoneNumber"
                                            placeholder="<?php echo _htmlTranslate("Phone Number"); ?>"
                                            title="<?php echo _htmlTranslate("Enter phone number"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="typeOfPatient">
                                            <?php echo _translate("Case Type"); ?><span class="mandatory">*</span>
                                        </label>
                                        <select class="select2 form-control isRequired" name="typeOfPatient"
                                            id="typeOfPatient"
                                            title="<?php echo _htmlTranslate("Select the case type"); ?>"
                                            onchange="showOther(this.value,'typeOfPatientOther');">
                                            <option value=''> -- <?php echo _translate("Select"); ?> -- </option>
                                            <option value='new' <?php echo ((is_array($typeOfPatient) && in_array("new", $typeOfPatient)) || $typeOfPatient == "new") ? "selected='selected'" : ""; ?>>
                                                New </option>
                                            <option value='loss-to-follow-up' <?php echo ((is_array($typeOfPatient) && in_array("loss-to-follow-up", $typeOfPatient)) || $typeOfPatient == "loss-to-follow-up") ? "selected='selected'" : ""; ?>>
                                                Loss to Follow Up </option>
                                            <option value='treatment-failure' <?php echo ((is_array($typeOfPatient) && in_array("treatment-failure", $typeOfPatient)) || $typeOfPatient == "treatment-failure") ? "selected='selected'" : ""; ?>>
                                                Treatment Failure </option>
                                            <option value='relapse' <?php echo ((is_array($typeOfPatient) && in_array("relapse", $typeOfPatient)) || $typeOfPatient == "relapse") ? "selected='selected'" : ""; ?>>
                                                Relapse </option>
                                            <!-- <option value='other' <?php echo ((is_array($typeOfPatient) && in_array("other", $typeOfPatient)) || $typeOfPatient == "other") ? "selected='selected'" : ""; ?>> Other </option> -->
                                        </select>
                                        <input type="text"
                                            class="form-control typeOfPatientOther <?php echo ((is_array($typeOfPatient) && in_array("other", $typeOfPatient)) || $typeOfPatient == "other") ? "isRequired" : ""; ?>"
                                            id="typeOfPatientOther" name="typeOfPatientOther"
                                            value="<?= _escapeRequestValue($tbInfo['other_patient_type'] ?? null); ?>"
                                            placeholder="<?php echo _htmlTranslate("Enter case type if other"); ?>"
                                            title="<?php echo _htmlTranslate("Enter case type if other"); ?>" <?php echo ((is_array($typeOfPatient) && in_array("other", $typeOfPatient)) || $typeOfPatient == "other") ? "" : "style='display: none;'"; ?> />
                                    </td>
                                </tr>
                            </table>

                            <!-- TREATMENT AND RISK FACTORS INFORMATION -->
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    <?php echo _translate("TREATMENT AND RISK FACTORS INFORMATION"); ?>
                                </h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Enter treatment history, TB regimen, and risk factors"); ?>
                                </h3>
                            </div>

                            <table class="table" style="width:100%">
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="isPatientInitiatedTreatment">
                                            <?php echo _translate("Is Patient initiated on TB treatment?"); ?>:
                                        </label>
                                        <select name="isPatientInitiatedTreatment" id="isPatientInitiatedTreatment"
                                            class="form-control isRequired" title="<?= _htmlTranslate("Select the treatment status"); ?>">
                                            <option value=''>--
                                                <?php echo _translate("Select"); ?> --
                                            </option>
                                            <option value='no' <?php echo (isset($tbInfo['is_patient_initiated_on_tb_treatment']) && !empty($tbInfo['is_patient_initiated_on_tb_treatment']) && $tbInfo['is_patient_initiated_on_tb_treatment'] == 'no') ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("No"); ?>
                                            </option>
                                            <option value='yes' <?php echo (isset($tbInfo['is_patient_initiated_on_tb_treatment']) && !empty($tbInfo['is_patient_initiated_on_tb_treatment']) && $tbInfo['is_patient_initiated_on_tb_treatment'] == 'yes') ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("Yes"); ?>
                                            </option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="riskFactors">
                                            <?php echo _translate("Risk Factors"); ?>
                                        </label>
                                        <select id="riskFactors" name="riskFactors[]" multiple
                                            class="form-control select2"
                                            title="<?= _htmlTranslate("Select a risk factor"); ?>">
                                            <option value="">Select risk factor...</option>
                                            <option value="No information provided" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('No information provided', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>No information provided</option>
                                            <option value="TB Contact" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('TB Contact', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>TB Contact
                                            </option>
                                            <option value="PLHIV" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('PLHIV', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>PLHIV
                                            </option>
                                            <option value="Healthcare provider" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Healthcare provider', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Healthcare provider</option>
                                            <option value="CHW" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('CHW', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>CHW</option>
                                            <option value="Prisoner inmate" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Prisoner inmate', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>
                                                Prisoner/inmate</option>
                                            <option value="Tobacco smoking" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Tobacco smoking', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Tobacco
                                                smoking</option>
                                            <option value="Crowded habitant" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Crowded habitant', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Crowded
                                                habitant</option>
                                            <option value="Diabetic" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Diabetic', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Diabetic
                                            </option>
                                            <option value="Miner" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Miner', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Miner
                                            </option>
                                            <option value="Refugee camp" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Refugee camp', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Refugee camp
                                            </option>
                                            <option value="Age > 55 years" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Age > 55 years', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Age > 55
                                                years</option>
                                            <option value="Others" <?php echo (isset($tbInfo['risk_factors']) && !empty($tbInfo['risk_factors']) && in_array('Others', $tbInfo['risk_factors'])) ? 'selected="selected"' : ''; ?>>Others
                                            </option>
                                        </select>
                                        <input
                                            style="<?php echo (isset($tbInfo['risk_factor_other']) && !empty($tbInfo['risk_factor_other'])) ? "" : "display: none"; ?>"
                                            value="<?= _escapeRequestValue($tbInfo['risk_factor_other'] ?? ''); ?>" type="text"
                                            id="riskFactorsOther" name="riskFactorsOther" class="form-control"
                                            placeholder="<?= _htmlTranslate("Enter the other risk factor"); ?>"
                                            title="<?= _htmlTranslate("Enter the other risk factor"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;"></td>
                                </tr>
                                <tr class="treatmentSelected"
                                    style="<?php echo (isset($tbInfo['is_patient_initiated_on_tb_treatment']) && !empty($tbInfo['is_patient_initiated_on_tb_treatment']) && $tbInfo['is_patient_initiated_on_tb_treatment'] != 'yes') ? "display: none;" : ""; ?>">
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="treatmentDate">
                                            <?php echo _translate("Date of Treatment Initiation"); ?>
                                        </label>
                                        <input type="text"
                                            value="<?php echo DateUtility::humanReadableDateFormat($tbInfo['date_of_treatment_initiation']) ?? ''; ?>"
                                            name="treatmentDate" id="treatmentDate"
                                            class="treatmentSelectedInput form-control date <?php echo (isset($tbInfo['is_patient_initiated_on_tb_treatment']) && !empty($tbInfo['is_patient_initiated_on_tb_treatment']) && $tbInfo['is_patient_initiated_on_tb_treatment'] == 'yes') ? 'isRequired' : ''; ?>"
                                            placeholder="<?= _htmlTranslate("Date of Treatment Initiation"); ?>"
                                            title="<?= _htmlTranslate("Select the treatment date"); ?>" onchange="dataCheckValidation();" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="currentRegimen" class="label-control">
                                            <?php echo _translate("Current regimen"); ?>
                                            <span class="mandatory">*</span>
                                        </label>
                                        <select id="currentRegimen" name="currentRegimen"
                                            class="form-control treatmentSelectedInput <?php echo (isset($tbInfo['is_patient_initiated_on_tb_treatment']) && !empty($tbInfo['is_patient_initiated_on_tb_treatment']) && $tbInfo['is_patient_initiated_on_tb_treatment'] == 'yes') ? 'isRequired' : ''; ?>"
                                            title="<?php echo _htmlTranslate('Select the current regimen'); ?>">
                                            <option value="">--Select--</option>
                                            <option value="No information provided" <?php echo (isset($tbInfo['current_regimen']) && $tbInfo['current_regimen'] == 'No information provided') ? 'selected="selected"' : ''; ?>>No information
                                                provided</option>
                                            <option value="First-line TB Treatment" <?php echo (isset($tbInfo['current_regimen']) && $tbInfo['current_regimen'] == 'First-line TB Treatment') ? 'selected="selected"' : ''; ?>>First-line TB Treatment</option>
                                            <option value="Second-line TB Treatment" <?php echo (isset($tbInfo['current_regimen']) && $tbInfo['current_regimen'] == 'Second-line TB Treatment') ? 'selected="selected"' : ''; ?>>Second-line TB Treatment</option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="regimenDate">
                                            <?php echo _translate("Date of Initiation of Current Regimen"); ?>
                                        </label>
                                        <input type="text"
                                            value="<?php echo DateUtility::humanReadableDateFormat($tbInfo['date_of_initiation_of_current_regimen']) ?? ''; ?>"
                                            name="regimenDate" id="regimenDate"
                                            class="treatmentSelectedInput form-control date <?php echo (isset($tbInfo['is_patient_initiated_on_tb_treatment']) && !empty($tbInfo['is_patient_initiated_on_tb_treatment']) && $tbInfo['is_patient_initiated_on_tb_treatment'] == 'yes') ? 'isRequired' : ''; ?>"
                                            placeholder="<?= _htmlTranslate("Date of Initiation of Current Regimen"); ?>"
                                            title="<?= _htmlTranslate("Select the start date of the current regimen"); ?>"
                                            onchange="dataCheckValidation();" />
                                    </td>
                                </tr>
                            </table>

                            <!-- PURPOSE AND TEST(S) REQUESTED -->
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    <?php echo _translate("PURPOSE AND TEST(S) REQUESTED FOR TB DIAGNOSTICS"); ?>
                                </h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Please select all that apply"); ?>
                                </h3>
                            </div>

                            <table class="table" style="width:100%">
                                <tr style="border: 1px solid #8080804f;">
                                    <td style="width: 50%;">
                                        <label class="label-control" for="purposeOfTbTest">
                                            <?php echo _translate("Purpose of TB test(s)"); ?><span
                                                class="mandatory">*</span>
                                        </label>
                                        <select id="purposeOfTbTest" name="purposeOfTbTest"
                                            class="form-control isRequired"
                                            title="<?= _htmlTranslate("Select the test purpose"); ?>">
                                            <option value="">Select purpose of TB test...</option>
                                            <option value="Initial TB diagnosis" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'Initial TB diagnosis') ? 'selected="selected"' : ''; ?>>Initial TB diagnosis</option>
                                            <option value="DS-TB Treatment Follow-Up" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'DS-TB Treatment Follow-Up') ? 'selected="selected"' : ''; ?>>DS-TB Treatment Follow-Up
                                            </option>
                                            <option value="C2" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'C2') ? 'selected="selected"' : ''; ?>>C2
                                            </option>
                                            <option value="C5" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'C5') ? 'selected="selected"' : ''; ?>>C5
                                            </option>
                                            <option value="End of TB treatment" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'End of TB treatment') ? 'selected="selected"' : ''; ?>>End of TB treatment</option>
                                            <option value="DR-TB Patient Baseline tests" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'DR-TB Patient Baseline tests') ? 'selected="selected"' : ''; ?>>DR-TB Patient Baseline tests</option>
                                            <option value="DR-TB patient Follow up" <?php echo (isset($purposeOfTest) && !empty($purposeOfTest) && $purposeOfTest == 'DR-TB patient Follow up') ? 'selected="selected"' : ''; ?>>DR-TB patient Follow up</option>
                                        </select>
                                    </td>
                                    <td style="width: 50%;">
                                        <label class="label-control" for="tbTestsRequested">
                                            <?php echo _translate("TB test(s) requested"); ?>
                                        </label>
                                        <select id="tbTestsRequested" multiple name="tbTestsRequested[]"
                                            class="form-control" title="<?= _htmlTranslate("Select the TB tests requested"); ?>">
                                            <option value="">Select TB test(s) requested...</option>
                                            <option value="LED microscopy" <?php echo in_array('LED microscopy', $testTypeRequested) ? 'selected="selected"' : ''; ?>>LED microscopy
                                            </option>
                                            <option value="TB LAM test" <?php echo in_array('TB LAM test', $testTypeRequested) ? 'selected="selected"' : ''; ?>>TB LAM test
                                            </option>
                                            <option value="MTB/ RIF Ultra" <?php echo in_array('MTB/ RIF Ultra', $testTypeRequested) ? 'selected="selected"' : ''; ?>>MTB/ RIF Ultra
                                            </option>
                                            <option value="MTB/ XDR (if RIF detected)" <?php echo in_array('MTB/ XDR (if RIF detected)', $testTypeRequested) ? 'selected="selected"' : ''; ?>>
                                                MTB/
                                                XDR (if RIF detected)</option>
                                            <option value="TB culture and Drug susceptibility test (DST)" <?php echo in_array('TB culture and Drug susceptibility test (DST)', $testTypeRequested) ? 'selected="selected"' : ''; ?>>TB culture and
                                                Drug
                                                susceptibility test (DST)</option>
                                        </select>
                                    </td>
                                </tr>
                            </table>

                            <!-- SPECIMEN INFORMATION -->
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    <?php echo _translate("SPECIMEN INFORMATION"); ?>
                                </h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Enter specimen collection details"); ?>
                                </h3>
                            </div>

                            <table class="table">
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="sampleCollectionDate">
                                            <?php echo _translate("Date and Time of Specimen Collection"); ?><span
                                                class="mandatory">*</span>
                                        </label>
                                        <input class="form-control isRequired date-time"
                                            value="<?= _escapeRequestValue($tbInfo['sample_collection_date']); ?>" type="text"
                                            name="sampleCollectionDate" id="sampleCollectionDate"
                                            placeholder="<?php echo _htmlTranslate("Sample Collection Date"); ?>"
                                            onchange="generateSampleCode(); checkCollectionDate(this.value);" />
                                        <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="specimenType">
                                            <?php echo _translate("Specimen Type"); ?><span class="mandatory">*</span>
                                        </label>
                                        <select name="specimenType" id="specimenType"
                                            class="form-control isRequired select2"
                                            title="<?php echo _htmlTranslate("Select specimen type"); ?>"
                                            onchange="showOther(this.value,'specimenTypeOther')">
                                            <?php echo $general->generateSelectOptions($specimenTypeResult, $tbInfo['specimen_type'], '-- Select --'); ?>
                                            <option value='other' <?php echo ($tbInfo['specimen_type'] == 'other') ? "selected='selected'" : ""; ?>>
                                                <?php echo _translate("Other"); ?>
                                            </option>
                                        </select>
                                        <input type="text" class="form-control specimenTypeOther" id="specimenTypeOther"
                                            name="specimenTypeOther"
                                            value="<?= _escapeRequestValue($tbInfo['other_specimen_type']); ?>"
                                            placeholder="<?php echo _htmlTranslate("Enter specimen type of others"); ?>"
                                            title="
                                        <?php echo _htmlTranslate("Enter the specimen type if other"); ?>"
                                            style="display: none;" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control" for="reOrderedCorrectiveAction">
                                            <?php echo _translate("Is Specimen re-ordered as part of Corrective Action?"); ?>
                                        </label>
                                        <select class="form-control" name="reOrderedCorrectiveAction"
                                            id="reOrderedCorrectiveAction"
                                            title="<?php echo _htmlTranslate("Is specimen re-ordered as part of corrective action"); ?>">
                                            <option value="">--<?php echo _translate("Select"); ?>--</option>
                                            <option value="no" <?php echo (isset($tbInfo['is_specimen_reordered']) && !empty($tbInfo['is_specimen_reordered']) && $tbInfo['is_specimen_reordered'] == "no") ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("No"); ?>
                                            </option>
                                            <option value="yes" <?php echo (isset($tbInfo['is_specimen_reordered']) && !empty($tbInfo['is_specimen_reordered']) && $tbInfo['is_specimen_reordered'] == "yes") ? 'selected="selected"' : ''; ?>>

                                                <?php echo _translate("Yes"); ?>
                                            </option>
                                        </select>
                                    </td>
                                </tr>
                            </table>
                        </div>
                    </div>

                    <?php if (!$general->isSTSInstance() && (_isAllowed('/tb/results/tb-update-result.php') || $_SESSION['accessType'] != 'collection-site')) { ?>
                        <!-- TEST RESULTS INFORMATION -->
                        <div class="box box-primary">
                            <div class="box-body">
                                <div class="box-header with-border">
                                    <h3 class="box-title">
                                        <?php echo _translate("TEST RESULTS INFORMATION"); ?>
                                    </h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title" style="font-size:1em;">
                                        <?php echo _translate("Enter test results for the requested TB test(s)"); ?>
                                    </h3>
                                </div>

                                <style>
                                    .test-section {
                                        padding: 15px;
                                        margin-bottom: 10px;
                                        border-radius: 5px;
                                        border: 1px solid #ddd;
                                    }

                                    .test-section:nth-child(odd) {
                                        background-color: #f9f9f9;
                                    }

                                    .test-section:nth-child(even) {
                                        background-color: #ffffff;
                                    }

                                    .test-section .section-header {
                                        font-size: 1.1em;
                                        color: #3c8dbc;
                                        margin-bottom: 10px;
                                        padding-bottom: 5px;
                                        border-bottom: 2px solid #3c8dbc;
                                    }
                                </style>
                                <div id="testSections">
                                    <?php if (isset($tbTestInfo) && !empty($tbTestInfo)) {
                                        $n = 1;
                                        foreach ($tbTestInfo as $key => $test) { ?>
                                            <div class="test-section" data-count="<?php echo $n; ?>"
                                                data-original-test-type="<?= htmlspecialchars((string) ($test['test_type'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>"
                                                data-original-test-result="<?= htmlspecialchars((string) ($test['test_result'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                                                <div class="section-header"><strong>Test #<span class="section-number">
                                                            <?php echo $n; ?>
                                                        </span></strong></div>
                                                <table class="table" style="width:100%; margin-top: 15px;">
                                                    <?php
                                                    $testLabId = $test['lab_id'] ?: $tbInfo['lab_id'];
                                                    $testReceivedDate = !empty($test['sample_received_at_lab_datetime'])
                                                        ? DateUtility::humanReadableDateFormat($test['sample_received_at_lab_datetime'], true)
                                                        : ($tbInfo['sample_received_at_lab_datetime'] ?? '');
                                                    ?>
                                                    <tr>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="labId<?php echo $n; ?>">
                                                                <?php echo _translate("Testing Lab"); ?>
                                                            </label>
                                                            <?php if (!empty($testLabId)) { ?>
                                                                <select id="labId<?php echo $n; ?>" class="form-control select2"
                                                                    disabled="disabled">
                                                                    <?= $general->generateSelectOptions($testingLabs, $testLabId, '-- Select lab --'); ?>
                                                                </select>
                                                                <input type="hidden" name="testResult[labId][]"
                                                                    value="<?= _escapeRequestValue($testLabId); ?>" />
                                                            <?php } else { ?>
                                                                <select name="testResult[labId][]" id="labId<?php echo $n; ?>"
                                                                    class="form-control select2"
                                                                    title="<?php echo _htmlTranslate("Select testing laboratory"); ?>">
                                                                    <?= $general->generateSelectOptions($testingLabs, null, '-- Select lab --'); ?>
                                                                </select>
                                                            <?php } ?>
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="sampleReceivedDate<?php echo $n; ?>">
                                                                <?php echo _translate("Date specimen received at TB testing site"); ?>
                                                            </label>
                                                            <?php if (!empty($testReceivedDate)) { ?>
                                                                <input type="text" class="form-control"
                                                                    value="<?= _escapeRequestValue($testReceivedDate); ?>"
                                                                    id="sampleReceivedDate<?php echo $n; ?>" readonly="readonly" />
                                                                <input type="hidden" name="testResult[sampleReceivedDate][]"
                                                                    value="<?= _escapeRequestValue($testReceivedDate); ?>" />
                                                            <?php } else { ?>
                                                                <input type="text" class="date-time form-control"
                                                                    id="sampleReceivedDate<?php echo $n; ?>"
                                                                    name="testResult[sampleReceivedDate][]"
                                                                    placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                                    title="<?php echo _htmlTranslate("Enter sample receipt date"); ?>" />
                                                            <?php } ?>
                                                        </td>
                                                        <td style="width: 33.33%;"></td>
                                                    </tr>
                                                    <tr>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="testType<?php echo $n; ?>">
                                                                <?php echo _translate("Test Type"); ?>
                                                            </label>
                                                            <select
                                                                class="form-control test-type-select resultSectionInput test-required-field"
                                                                name="testResult[testType][]" id="testType<?php echo $n; ?>"
                                                                title="<?php echo _htmlTranslate("Select the test type"); ?>"
                                                                onchange="updateTestResults(<?= (int) $n; ?>);showRevisedFields(this);updateTestFieldsRequired(this);">
                                                                <option value="">
                                                                    <?php echo _translate("Select test type"); ?>
                                                                </option>
                                                                <option value="Smear Microscopy" <?php echo ($test['test_type'] == 'Smear Microscopy') ? 'selected="selected"' : ''; ?>>Smear Microscopy</option>
                                                                <option value="TB LAM test" <?php echo ($test['test_type'] == 'TB LAM test') ? 'selected="selected"' : ''; ?>>TB LAM test</option>
                                                                <option value="MTB/ RIF Ultra" <?php echo ($test['test_type'] == 'MTB/ RIF Ultra') ? 'selected="selected"' : ''; ?>>MTB/ RIF Ultra
                                                                </option>
                                                                <option value="MTB/ XDR (if RIF detected)" <?php echo ($test['test_type'] == 'MTB/ XDR (if RIF detected)') ? 'selected="selected"' : ''; ?>>MTB/ XDR (if RIF detected)
                                                                </option>
                                                                <option value="TB culture and Drug susceptibility test (DST)" <?php echo ($test['test_type'] == 'TB culture and Drug susceptibility test (DST)') ? 'selected="selected"' : ''; ?>>TB culture and
                                                                    Drug susceptibility test (DST)</option>
                                                            </select>
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="testResult<?php echo $n; ?>">
                                                                <?php echo _translate("Test Result"); ?>
                                                            </label>
                                                            <select
                                                                class="form-control test-result-select resultSectionInput test-required-field"
                                                                name="testResult[testResult][]" id="testResult<?php echo $n; ?>"
                                                                title="<?php echo _htmlTranslate("Select the test result"); ?>"
                                                                onchange="showRevisedFields(this);updateTestFieldsRequired(this);">
                                                                <option value="">
                                                                    <?php echo _translate("Select test result"); ?>
                                                                </option>
                                                                <?php if (isset($test['test_result']) && !empty($test['test_result'])) { ?>
                                                                    <option value="<?= _escapeRequestValue($test['test_result']); ?>"
                                                                        selected="selected">
                                                                        <?php echo $test['test_result']; ?>
                                                                    </option>
                                                                <?php } ?>
                                                            </select>
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="comments<?php echo $n; ?>">
                                                                <?php echo _translate("Comments"); ?>
                                                            </label>
                                                            <textarea class="form-control" id="comments<?php echo $n; ?>"
                                                                name="testResult[comments][]"
                                                                placeholder="<?= _htmlTranslate("Enter comments"); ?>"
                                                                title="<?php echo _htmlTranslate("Enter comments"); ?>"><?php echo $test['comments']; ?></textarea>
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td style="width: 33.33%;" class="tested-field-td">
                                                            <label class="label-control" for="testedBy<?php echo $n; ?>">
                                                                <?php echo _translate("Tested By"); ?>
                                                            </label>
                                                            <select name="testResult[testedBy][]" id="testedBy<?php echo $n; ?>"
                                                                class="form-control test-required-field"
                                                                title="<?php echo _htmlTranslate("Select tested by"); ?>">
                                                                <?= $general->generateSelectOptions($userInfo, $test['tested_by'], '-- Select --'); ?>
                                                            </select>
                                                        </td>
                                                        <td style="width: 33.33%;" class="tested-field-td">
                                                            <label class="label-control"
                                                                for="sampleTestedDateTime<?php echo $n; ?>">
                                                                <?php echo _translate("Tested On"); ?>
                                                            </label>
                                                            <input type="text"
                                                                value="<?php echo DateUtility::humanReadableDateFormat($test['sample_tested_datetime'], true); ?>"
                                                                class="date-time form-control test-required-field"
                                                                id="sampleTestedDateTime<?php echo $n; ?>"
                                                                name="testResult[sampleTestedDateTime][]"
                                                                placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                                title="<?php echo _htmlTranslate("Enter tested date"); ?>" />
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="reviewedBy<?php echo $n; ?>">
                                                                <?php echo _translate("Reviewed By"); ?>
                                                            </label>
                                                            <select name="testResult[reviewedBy][]" id="reviewedBy<?php echo $n; ?>"
                                                                class="form-control test-required-field"
                                                                title="<?php echo _htmlTranslate("Select reviewed by"); ?>">
                                                                <?= $general->generateSelectOptions($userInfo, $test['result_reviewed_by'], '-- Select --'); ?>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                    <tr>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="reviewedOn<?php echo $n; ?>">
                                                                <?php echo _translate("Reviewed On"); ?>
                                                            </label>
                                                            <input type="text"
                                                                value="<?php echo DateUtility::humanReadableDateFormat($test['result_reviewed_datetime'], true); ?>"
                                                                name="testResult[reviewedOn][]" id="reviewedOn<?php echo $n; ?>"
                                                                class="date-time disabled-field form-control test-required-field"
                                                                placeholder="<?php echo _htmlTranslate("Reviewed On"); ?>"
                                                                title="<?php echo _htmlTranslate("Enter reviewed date"); ?>" />
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="approvedBy<?php echo $n; ?>">
                                                                <?php echo _translate("Approved By"); ?>
                                                            </label>
                                                            <select name="testResult[approvedBy][]" id="approvedBy<?php echo $n; ?>"
                                                                class="form-control test-required-field"
                                                                title="<?php echo _htmlTranslate("Select approved by"); ?>">
                                                                <?= $general->generateSelectOptions($userInfo, $test['result_approved_by'], '-- Select --'); ?>
                                                            </select>
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="approvedOn<?php echo $n; ?>">
                                                                <?php echo _translate("Approved On"); ?>
                                                            </label>
                                                            <input type="text"
                                                                value="<?php echo DateUtility::humanReadableDateFormat($test['result_approved_datetime'], true); ?>"
                                                                name="testResult[approvedOn][]" id="approvedOn<?php echo $n; ?>"
                                                                class="date-time form-control test-required-field"
                                                                placeholder="<?php echo _htmlTranslate("Approved On"); ?>"
                                                                title="<?php echo _htmlTranslate("Enter approved date"); ?>" />
                                                        </td>
                                                    </tr>
                                                    <tr style="display: none;" class="revisedFields">
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="revisedBy<?php echo $n; ?>">
                                                                <?php echo _translate("Result Modified By"); ?>
                                                            </label>
                                                            <select name="testResult[revisedBy][]" id="revisedBy<?php echo $n; ?>"
                                                                class="form-control"
                                                                title="<?php echo _htmlTranslate("Select result modified by"); ?>">
                                                                <?= $general->generateSelectOptions($userInfo, $test['revised_by'], '-- Select --'); ?>
                                                            </select>
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="revisedOn<?php echo $n; ?>">
                                                                <?php echo _translate("Result Modified On"); ?>
                                                            </label>
                                                            <input
                                                                value="<?php echo DateUtility::humanReadableDateFormat($test['revised_on'], true); ?>"
                                                                type="text" name="testResult[revisedOn][]"
                                                                id="revisedOn<?php echo $n; ?>" class="date-time form-control"
                                                                placeholder="<?php echo _htmlTranslate("Result Modified On"); ?>"
                                                                title="<?php echo _htmlTranslate("Enter result modified date"); ?>" />
                                                        </td>
                                                        <td style="width: 33.33%;">
                                                            <label class="label-control" for="reasonForChange<?php echo $n; ?>">
                                                                <?php echo _translate('Reason for Result Modification'); ?>
                                                            </label>
                                                            <textarea class="form-control" name="testResult[reasonForChange][]"
                                                                id="reasonForChange<?php echo $n; ?>"
                                                                placeholder="<?= _htmlTranslate("Reason for changing the result"); ?>"
                                                                title="<?= _htmlTranslate("Enter the reason for changing the result"); ?>"></textarea>
                                                            <input type="hidden" name="testResult[testId][]" value="<?php echo htmlspecialchars((string) ($test['tb_test_id'] ?? '')); ?>" />
                                                            <?php echo \App\Utilities\MiscUtility::renderResultChangeHistoryHtml($test['reason_for_result_change'] ?? null, $usersService); ?>
                                                        </td>
                                                    </tr>
                                                </table>
                                            </div>
                                            <?php $n += 1;
                                        } ?>
                                    <?php } else { ?>
                                        <!-- Initial test section -->
                                        <div class="test-section" data-count="1">
                                            <div class="section-header"><strong>Test #<span
                                                        class="section-number">1</span></strong></div>
                                            <table class="table" style="width:100%; margin-top: 15px;">
                                                <?php
                                                $emptyLabId = $tbInfo['lab_id'] ?? null;
                                                $emptyReceivedDate = $tbInfo['sample_received_at_lab_datetime'] ?? '';
                                                ?>
                                                <tr>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="labId1">
                                                            <?php echo _translate("Testing Lab"); ?>
                                                        </label>
                                                        <?php if (!empty($emptyLabId)) { ?>
                                                            <select id="labId1" class="form-control select2" disabled="disabled">
                                                                <?= $general->generateSelectOptions($testingLabs, $emptyLabId, '-- Select lab --'); ?>
                                                            </select>
                                                            <input type="hidden" name="testResult[labId][]"
                                                                value="<?= _escapeRequestValue($emptyLabId); ?>" />
                                                        <?php } else { ?>
                                                            <select name="testResult[labId][]" id="labId1"
                                                                class="form-control select2"
                                                                title="<?php echo _htmlTranslate("Select testing laboratory"); ?>">
                                                                <?= $general->generateSelectOptions($testingLabs, $currentLabId, '-- Select lab --'); ?>
                                                            </select>
                                                        <?php } ?>
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="sampleReceivedDate1">
                                                            <?php echo _translate("Date specimen received at TB testing site"); ?>
                                                        </label>
                                                        <?php if (!empty($emptyReceivedDate)) { ?>
                                                            <input type="text" class="form-control"
                                                                value="<?= _escapeRequestValue($emptyReceivedDate); ?>" id="sampleReceivedDate1"
                                                                readonly="readonly" />
                                                            <input type="hidden" name="testResult[sampleReceivedDate][]"
                                                                value="<?= _escapeRequestValue($emptyReceivedDate); ?>" />
                                                        <?php } else { ?>
                                                            <input type="text" class="date-time form-control"
                                                                id="sampleReceivedDate1" name="testResult[sampleReceivedDate][]"
                                                                placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                                title="<?php echo _htmlTranslate("Enter sample receipt date"); ?>" />
                                                        <?php } ?>
                                                    </td>
                                                    <td style="width: 33.33%;"></td>
                                                </tr>
                                                <tr>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="testType1">
                                                            <?php echo _translate("Test Type"); ?>
                                                        </label>
                                                        <select class="form-control test-type-select test-required-field"
                                                            name="testResult[testType][]" id="testType1"
                                                            title="<?php echo _htmlTranslate("Select the test type"); ?>"
                                                            onchange="updateTestResults(1);updateTestFieldsRequired(this);">
                                                            <option value="">
                                                                <?php echo _translate("Select test type"); ?>
                                                            </option>
                                                            <option value="Smear Microscopy">Smear Microscopy</option>
                                                            <option value="TB LAM test">TB LAM test</option>
                                                            <option value="MTB/ RIF Ultra">MTB/ RIF Ultra</option>
                                                            <option value="MTB/ XDR (if RIF detected)">MTB/ XDR (if RIF
                                                                detected)</option>
                                                            <option value="TB culture and Drug susceptibility test (DST)">TB
                                                                culture and Drug susceptibility test (DST)</option>
                                                        </select>
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="testResult1">
                                                            <?php echo _translate("Test Result"); ?>
                                                        </label>
                                                        <select class="form-control test-result-select test-required-field"
                                                            name="testResult[testResult][]" id="testResult1"
                                                            title="<?php echo _htmlTranslate("Select the test result"); ?>"
                                                            onchange="updateTestFieldsRequired(this);">
                                                            <option value="">
                                                                <?php echo _translate("Select test result"); ?>
                                                            </option>
                                                        </select>
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="comments1">
                                                            <?php echo _translate("Comments"); ?>
                                                        </label>
                                                        <textarea class="form-control" id="comments1"
                                                            name="testResult[comments][]"
                                                            placeholder="<?= _htmlTranslate("Enter comments"); ?>"
                                                            title="<?php echo _htmlTranslate("Enter comments"); ?>"></textarea>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td style="width: 33.33%;" class="tested-field-td">
                                                        <label class="label-control" for="testedBy1">
                                                            <?php echo _translate("Tested By"); ?>
                                                        </label>
                                                        <select name="testResult[testedBy][]" id="testedBy1"
                                                            class="form-control test-required-field"
                                                            title="<?php echo _htmlTranslate("Select tested by"); ?>">
                                                            <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                        </select>
                                                    </td>
                                                    <td style="width: 33.33%;" class="tested-field-td">
                                                        <label class="label-control" for="sampleTestedDateTime1">
                                                            <?php echo _translate("Tested On"); ?>
                                                        </label>
                                                        <input type="text" class="date-time form-control test-required-field"
                                                            id="sampleTestedDateTime1" name="testResult[sampleTestedDateTime][]"
                                                            placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                            title="<?php echo _htmlTranslate("Enter tested date"); ?>" />
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="reviewedBy1">
                                                            <?php echo _translate("Reviewed By"); ?>
                                                        </label>
                                                        <select name="testResult[reviewedBy][]" id="reviewedBy1"
                                                            class="form-control test-required-field"
                                                            title="<?php echo _htmlTranslate("Select reviewed by"); ?>">
                                                            <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                        </select>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="reviewedOn1">
                                                            <?php echo _translate("Reviewed On"); ?>
                                                        </label>
                                                        <input type="text" name="testResult[reviewedOn][]" id="reviewedOn1"
                                                            class="date-time disabled-field form-control test-required-field"
                                                            placeholder="<?php echo _htmlTranslate("Reviewed On"); ?>"
                                                            title="<?php echo _htmlTranslate("Enter reviewed date"); ?>" />
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="approvedBy1">
                                                            <?php echo _translate("Approved By"); ?>
                                                        </label>
                                                        <select name="testResult[approvedBy][]" id="approvedBy1"
                                                            class="form-control test-required-field"
                                                            title="<?php echo _htmlTranslate("Select approved by"); ?>">
                                                            <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                        </select>
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="approvedOn1">
                                                            <?php echo _translate("Approved On"); ?>
                                                        </label>
                                                        <input type="text" name="testResult[approvedOn][]" id="approvedOn1"
                                                            class="date-time form-control test-required-field"
                                                            placeholder="<?php echo _htmlTranslate("Approved On"); ?>"
                                                            title="<?php echo _htmlTranslate("Enter approved date"); ?>" />
                                                    </td>
                                                </tr>
                                                <tr style="display: none;" class="revisedFields">
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="revisedBy1">
                                                            <?php echo _translate("Result Modified By"); ?>
                                                        </label>
                                                        <select name="testResult[revisedBy][]" id="revisedBy1"
                                                            class="form-control"
                                                            title="<?php echo _htmlTranslate("Select result modified by"); ?>">
                                                            <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                        </select>
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="revisedOn1">
                                                            <?php echo _translate("Result Modified On"); ?>
                                                        </label>
                                                        <input type="text" name="testResult[revisedOn][]" id="revisedOn1"
                                                            class="date-time form-control"
                                                            placeholder="<?php echo _htmlTranslate("Result Modified On"); ?>"
                                                            title="<?php echo _htmlTranslate("Enter result modified date"); ?>" />
                                                    </td>
                                                    <td style="width: 33.33%;">
                                                        <label class="label-control" for="reasonForChange1">
                                                            <?php echo _translate('Reason for Result Modification'); ?>
                                                        </label>
                                                        <textarea class="form-control" name="testResult[reasonForChange][]"
                                                            id="reasonForChange1"
                                                            placeholder="<?= _htmlTranslate("Reason for changing the result"); ?>"
                                                            title="<?= _htmlTranslate("Enter the reason for changing the result"); ?>"></textarea>
                                                        <input type="hidden" name="testResult[testId][]" value="" />
                                                    </td>
                                                </tr>
                                            </table>
                                        </div>
                                    <?php } ?>
                                </div>

                                <div id="deletedTestIds"></div>
                                <div class="controls test-controls" style="margin-top: 20px;">
                                    <button type="button" class="btn btn-success" onclick="addTestSection()">+
                                        <?php echo _translate("Add Test"); ?>
                                    </button>
                                    <button type="button" id="removeTestBtn" class="btn btn-danger" style="display: none;"
                                        onclick="removeTestSection()">-
                                        <?php echo _translate("Remove Test"); ?>
                                    </button>
                                </div>
                                <div class="row pr-5">
                                    <div class="col-md-4">
                                        <label class="label-control"
                                            for="isSampleRejected"><?php echo _translate("Is Sample Rejected?"); ?></label>
                                        <select class="form-control" name="isSampleRejected" id="isSampleRejected"
                                            title="<?php echo _htmlTranslate("Select whether the sample was rejected"); ?>">
                                            <option value=""> -- <?php echo _translate("Select"); ?> -- </option>
                                            <option value="yes" <?php echo (($tbInfo['is_sample_rejected'] ?? '') == 'yes') ? 'selected="selected"' : ''; ?>><?php echo _translate("Yes"); ?></option>
                                            <option value="no" <?php echo (($tbInfo['is_sample_rejected'] ?? '') == 'no') ? 'selected="selected"' : ''; ?>><?php echo _translate("No"); ?></option>
                                        </select>
                                    </div>
                                    <div class="col-md-4 rejection-detail-field" style="display:none;">
                                        <label class="label-control"
                                            for="sampleRejectionReason"><?php echo _translate("Reason for Rejection"); ?><span
                                                class="mandatory">*</span></label>
                                        <select class="form-control" name="sampleRejectionReason"
                                            id="sampleRejectionReason"
                                            title="<?php echo _htmlTranslate("Select the reason for rejection"); ?>">
                                            <option value=""> -- <?php echo _translate("Select"); ?> -- </option>
                                            <?php foreach ($rejectionTypeResult as $type) { ?>
                                                <optgroup label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                    <?php foreach ($rejectionResult as $reject) {
                                                        if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                            <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>"
                                                                <?php echo (($tbInfo['reason_for_sample_rejection'] ?? '') == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>>
                                                                <?= $reject['rejection_reason_name']; ?>
                                                            </option>
                                                        <?php }
                                                    } ?>
                                                </optgroup>
                                            <?php } ?>
                                            <option value="9999" <?php echo (($tbInfo['reason_for_sample_rejection'] ?? '') == 9999) ? 'selected="selected"' : ''; ?>><?php echo _translate("Unspecified"); ?></option>
                                        </select>
                                    </div>
                                    <div class="col-md-4 rejection-detail-field" style="display:none;">
                                        <label class="label-control"
                                            for="rejectionDate"><?php echo _translate("Rejection Date"); ?><span
                                                class="mandatory">*</span></label>
                                        <input class="form-control date" type="text" name="rejectionDate"
                                            id="rejectionDate"
                                            value="<?php echo DateUtility::humanReadableDateFormat($tbInfo['rejection_on'] ?? ''); ?>"
                                            placeholder="<?php echo _htmlTranslate("Select rejection date"); ?>"
                                            title="<?php echo _htmlTranslate("Select the rejection date"); ?>" />
                                    </div>
                                </div>
                                <br>
                                <div class="row pr-5 fnal-result" style="display:none;">
                                    <div class="col-md-6">
                                        <label class="label-control"
                                            for="isResultFinalized"><?php echo _translate("Do you want to enter the Final Interpretation?"); ?></label>
                                        <select class="form-control" name="isResultFinalized" id="isResultFinalized"
                                            title="<?php echo _htmlTranslate("Is result finalized"); ?>"
                                            onchange="$('.finalResult').toggle();$('.finalResult').val('');">
                                            <option value="no" <?php echo (isset($tbInfo['is_result_finalized']) && !empty($tbInfo['is_result_finalized']) && $tbInfo['is_result_finalized'] == "no") ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("No"); ?>
                                            </option>
                                            <option value="yes" <?php echo (isset($tbInfo['is_result_finalized']) && !empty($tbInfo['is_result_finalized']) && $tbInfo['is_result_finalized'] == "yes") ? 'selected="selected"' : ''; ?>>
                                                <?php echo _translate("Yes"); ?>
                                            </option>
                                        </select>
                                    </div>
                                   <!-- <div class="col-md-6 finalResult" <?php echo (isset($tbInfo['is_result_finalized']) && $tbInfo['is_result_finalized'] == "yes") ? '' : 'style="display:none;"'; ?>>
                                        <label class="label-control" for="finalResult">
                                            <?php echo _translate("Final Interpretation"); ?>
                                        </label>
                                        <div class="resultInputContainer">
                                            <input type="text" list="possibleFinalResults" class="form-control"
                                                id="finalResult" name="finalResult"
                                                value="<?= _escapeRequestValue($tbInfo['result'] ?? ''); ?>"
                                                placeholder="<?php echo _htmlTranslate('Select or Type Final Interpretation'); ?>"
                                                title="<?php echo _htmlTranslate('Enter the final interpretation'); ?>"
                                                onchange="if(confirmFinalInterpretation(this)) { (this.value != '') ? $('.refer-inputs').hide(): $('.refer-inputs').show(); }" />
                                            <datalist id="possibleFinalResults">
                                                <?php foreach ($tbResults as $resultValue) { ?>
                                                    <option value="<?= _escapeRequestValue($resultValue); ?>">
                                                        <?php echo $resultValue; ?>
                                                    </option>
                                                <?php } ?>
                                            </datalist>
                                        </div>
                                    </div>-->
                                    <div class="col-md-6 finalResult" <?php echo (isset($tbInfo['is_result_finalized']) && $tbInfo['is_result_finalized'] == "yes") ? '' : 'style="display:none;"'; ?>>
                                        <label class="label-control" for="finalResult">
                                            <?php echo _translate("Final Interpretation"); ?>
                                        </label>
                                        <div class="resultInputContainer">
                                            <?php $resultValues = implode(',',$tbResults); ?>
                                            <input id="finalResult" name="finalResult" value="<?= _escapeRequestValue($resultValues); ?>" title="<?php echo _htmlTranslate('Enter the final interpretation'); ?>" autocomplete="off"
                                            placeholder="<?php echo _htmlTranslate('Select or Type Final Interpretation'); ?>" onchange="handleFinalInterpretationChange(this);">
                                        </div>
                                    </div>

                                </div>
                            </div>
                        </div>
                    <?php } ?>

                    <!-- Form Footer -->
                    <div class="box-footer">
                        <?php if ($arr['tb_sample_code'] == 'auto' || $arr['tb_sample_code'] == 'YY' || $arr['tb_sample_code'] == 'MMYY') { ?>
                            <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat"
                                value="<?= _escapeRequestValue($sFormat); ?>" />
                            <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                        <?php } ?>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);"
                            onclick="validateNow();return false;">
                            <?php echo _translate("Save"); ?>
                        </a>
                        <input type="hidden" name="formId" id="formId" value="7" />
                        <input type="hidden" name="tbSampleId" id="tbSampleId" value="<?= _escapeRequestValue($id); ?>" />
                        <input type="hidden" name="cardsToken" value="<?= _escapeRequestValue(\App\Services\TbTestsService::cardsToken($tbInfo, $tbTestInfo)); ?>" />
                        <a href="/tb/requests/tb-requests.php" class="btn btn-default">
                            <?php echo _translate("Cancel"); ?>
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </section>
</div>

<div class="modal fade" id="finalInterpretationConfirmModal" tabindex="-1" role="dialog" aria-labelledby="finalInterpretationConfirmModalLabel" aria-hidden="true" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h4 class="modal-title" id="finalInterpretationConfirmModalLabel"><?php echo _translate('Confirm Final Interpretation'); ?></h4>
                <button type="button" class="close" data-dismiss="modal" aria-label="<?php echo _translate('Close'); ?>"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <p id="finalInterpretationConfirmMessage"><?php echo _translate('Once a Final Interpretation is entered, this test can no longer be referred to another lab. Are you sure you want to continue?'); ?></p>
                <p style="margin-bottom:8px;"><?php echo _translate('Type the word below to proceed:'); ?> <strong>Yes</strong></p>
                <input type="text" class="form-control" id="finalInterpretationConfirmInput" autocomplete="off" />
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal"><?php echo _translate('Cancel'); ?></button>
                <button type="button" class="btn btn-primary" id="finalInterpretationConfirmBtn" disabled><?php echo _translate('Confirm'); ?></button>
            </div>
        </div>
    </div>
</div>

<script type="text/javascript"
    src="<?= _asset('/assets/js/tom-select.complete.min.js') ?>"></script>
<script type="text/javascript">
    let testCount = $('.test-section').length || 1;
    let provinceName = true;
    let facilityName = true;
    let isFirstChange = true;

    // Test result options for each test type
    const testResultOptions = {
        "Smear Microscopy": [
            "Negative",
            "Scanty",
            "AFB Positive 1+",
            "AFB Positive 2+",
            "AFB Positive 3+"
        ],
        "TB LAM test": [
            "TB-LAM Negative",
            "TB-LAM Positive",
            "TB-LAM Invalid"
        ],
        "MTB/ RIF Ultra": [
            "MTB not detected",
            "MTB detected TRACE/RIF indeterminate",
            "MTB Detected Very Low/RIF not detected",
            "MTB Detected Very Low/RIF detected",
            "MTB Detected Low/RIF not detected",
            "MTB Detected Low/RIF detected",
            "MTB Detected Medium/RIF Not Detected",
            "MTB Detected Medium/RIF Detected",
            "MTB Detected High/RIF Not Detected",
            "MTB Detected High/RIF Detected",
            "No result/ invalid"
        ],
        "MTB/ XDR (if RIF detected)": [
            "XDR not detected",
            "XDR detected",
            "No result/ invalid",
            "INH Resistance Detected",
            "INH Resistance Not Detected",
            "INH Resistance Indeterminate",
            "FLQ Resistance Detected",
            "FLQ Resistance Not Detected",
            "FLQ Resistance Indeterminate",
            "KAN Resistance Detected",
            "KAN Resistance Not Detected",
            "KAN Resistance Indeterminate",
            "CAP Resistance Detected",
            "CAP Resistance Not Detected",
            "CAP Resistance Indeterminate",
            "ETH Resistance Detected",
            "ETH Resistance Not Detected",
            "ETH Resistance Indeterminate"
        ],
        "TB culture and Drug susceptibility test (DST)": [
            "TB culture Negative",
            "TB culture Contaminated",
            "TB culture Positive with DST profile"
        ]
    };

    $('#riskFactors').on('change', function () {
        let selectedValues = $(this).val(); // array
        if (selectedValues && selectedValues.includes('No information provided')) {
            // Keep only "No information provided"
            $(this).val(['No information provided']).trigger('change.select2');

            // Disable other options
            $(this).find('option').each(function () {
                if (this.value !== 'No information provided') {
                    $(this).prop('disabled', true);
                }
            });
        } else {
            // Enable all options
            $(this).find('option').prop('disabled', false);
            if (selectedValues && selectedValues.includes('Others'))
                $('#riskFactorsOther').show();
            else
                $('#riskFactorsOther').hide();

        }

        // Refresh Select2
        $(this).trigger('change.select2');
    });

    // Update test results dropdown based on selected test type
    function updateTestResults(rowNumber) {
        const testTypeSelect = document.getElementById(`testType${rowNumber}`);
        const testResultSelect = document.getElementById(`testResult${rowNumber}`);

        if (!testTypeSelect || !testResultSelect) {
            console.log(`Elements not found for row ${rowNumber}`);
            return;
        }

        const selectedTestType = testTypeSelect.value;

        // Clear existing options
        testResultSelect.innerHTML = '<option value=""><?php echo _jsTranslate("Select test result"); ?></option>';

        // Populate based on selected test type
        if (selectedTestType && testResultOptions[selectedTestType]) {
            testResultOptions[selectedTestType].forEach(option => {
                const optionElement = document.createElement('option');
                optionElement.value = option;
                optionElement.textContent = option;
                testResultSelect.appendChild(optionElement);
            });
        }
    }

    // Initialize date pickers for a section
    function initializeDatePickers(section) {
        // Regular date picker
        $(section).find('.date:not(.hasDatepicker)').datepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            maxDate: "Today",
            yearRange: <?= DateUtility::getYearMinus(100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
        });

        // DateTime picker  
        $(section).find('.date-time:not(.hasDateTimePicker)').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            timeFormat: "HH:mm",
            maxDate: "Today",
            yearRange: <?= DateUtility::getYearMinus(100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
        });
    }


    // A stored result is being changed: the card's type or result differs from what was saved.
    // Entering a first result, or touching a field and putting it back, is not a change.
    function isStoredResultChanged($section) {
        var originalResult = $section.attr('data-original-test-result') || '';
        if (originalResult === '') {
            return false;
        }
        var originalType = $section.attr('data-original-test-type') || '';
        return ($section.find('.test-type-select').val() || '') !== originalType
            || ($section.find('.test-result-select').val() || '') !== originalResult;
    }

    // Show revised fields only when a stored result is changed
    function showRevisedFields(el) {
        var $section = $(el).closest('.test-section');
        var changed = isStoredResultChanged($section);
        $section.find('.revisedFields').toggle(changed);
        // Only a card drawn from a saved test has its own defaults to go back to.
        if (!changed && $section.is("[data-original-test-result]")) {
            resetRevisedFields($section);
        }
    }

    // Put the revision fields back as the page drew them, so a change that was undone
    // posts no reason and leaves the stored modified-by/on as they were.
    function resetRevisedFields($section) {
        $section.find('.revisedFields').find('input, textarea').each(function () {
            this.value = this.defaultValue;
        });
        $section.find('.revisedFields select').each(function () {
            $(this).find('option').each(function () {
                this.selected = this.defaultSelected;
            });
            $(this).trigger('change.select2');
        });
    }

    // Make all test fields required once testType + testResult are both selected.
    function updateTestFieldsRequired(el) {
        var $section = $(el).closest('.test-section');
        var testType = $section.find('.test-type-select').val();
        var testResult = $section.find('.test-result-select').val();

        if (testType && testResult && !isSampleRejected()) {
            $section.find('.test-required-field:not(:disabled)').addClass('isRequired');
        } else {
            $section.find('.test-required-field').removeClass('isRequired');
        }
    }

    // Initialize event handlers for a test section
    function initializeTestSection(section, sectionNumber) {
        const $section = $(section);

        // Initialize Select2 for dropdowns
        $section.find('.select2').each(function () {
            const $this = $(this);
            $this.removeClass('select2-hidden-accessible');
            $this.select2({
                placeholder: "Select option",
                width: '100%'
            });
        });

        // Test type change handler
        $section.find('.test-type-select').off('change.testSection').on('change.testSection', function () {
            const sectionNum = $(this).closest('.test-section').attr('data-count');
            updateTestResults(sectionNum);
            showRevisedFields(this);
            updateTestFieldsRequired(this);
        });

        // Test result change handler
        $section.find('.test-result-select').off('change.testSection').on('change.testSection', function () {
            showRevisedFields(this);
            updateTestFieldsRequired(this);
            updateFinalInterpretationVisibility();
        });

        // Initialize date pickers
        initializeDatePickers(section);
    }

    function updateFinalInterpretationVisibility() {
        var hasAnyResult = false;
        $('.test-result-select').each(function () {
            if ($(this).val()) hasAnyResult = true;
        });
        if (hasAnyResult && !isSampleRejected()) {
            $('.fnal-result').show();
        } else {
            $('.fnal-result').hide();
            $('#isResultFinalized').val('no');
            $('.finalResult').hide();
        }
    }

    function isSampleRejected() {
        return $('#isSampleRejected').val() === 'yes';
    }

    // A rejected specimen is rejected for the whole request: it is one sample moving
    // from lab to lab, so there is no test it can still be used for. Rejecting hides
    // the test cards rather than leaving a half-filled result behind that the helper
    // would only null out on save.
    function applySampleRejection() {
        var rejected = isSampleRejected();
        $('.rejection-detail-field').toggle(rejected);
        $('#sampleRejectionReason, #rejectionDate').toggleClass('isRequired', rejected);
        if (rejected) {
            $('#testSections, .test-controls').hide();
            $('#testSections').find('.test-required-field').removeClass('isRequired');
        } else {
            $('#sampleRejectionReason, #rejectionDate').val('');
            $('#testSections, .test-controls').show();
            $('.test-result-select').each(function () {
                updateTestFieldsRequired(this);
            });
        }
        updateFinalInterpretationVisibility();
    }

    $(function () {
        $('#isSampleRejected').on('change', applySampleRejection);
        applySampleRejection();
    });

    // Update Remove Test button visibility
    function updateRemoveButtonVisibility() {
        const removeBtn = document.getElementById('removeTestBtn');
        if (removeBtn) {
            removeBtn.style.display = (testCount > 1) ? '' : 'none';
        }
    }

    // Add new test section
    function addTestSection() {
        if ($('#isResultFinalized').val() === 'yes' && $('#finalResult').val()) {
            showFinalInterpretationConfirmModal({
                message: '<?= _jsTranslate("The Final Interpretation is already recorded. Do you still want to add a new test?"); ?>',
                onConfirm: function () { _appendTestSection(); }
            });
            return;
        }
        _appendTestSection();
    }

    function _appendTestSection() {
        testCount++;
        const container = document.getElementById('testSections');
        const firstSection = container.querySelector('.test-section');
        const newSection = firstSection.cloneNode(true);

        // Update section attributes
        newSection.setAttribute('data-count', testCount);
        newSection.querySelector('.section-number').textContent = testCount;

        // Update all IDs and names
        updateElementIds(newSection, testCount);

        // Clear form values
        clearSectionValues(newSection);
        // Remove stale Select2 container spans from cloned section
        $(newSection).find('.select2-container').remove();

        // Default values from form_tb (editable — user can change if test is from another lab)
        var formLabId = '<?= _jsStringEscape($tbInfo['lab_id'] ?? '') ?>';
        var formReceivedDate = '<?= _jsStringEscape(!empty($tbInfo['sample_received_at_lab_datetime']) ? DateUtility::humanReadableDateFormat($tbInfo['sample_received_at_lab_datetime'], true) : '') ?>';

        // Clean up cloned lab field
        $(newSection).find('input[type="hidden"][name="testResult[labId][]"]').remove();
        var $labSelect = $(newSection).find('select[id^="labId"]');
        $labSelect.attr('id', 'labId' + testCount);
        if (formLabId) {
            $labSelect.val(formLabId).prop('disabled', true).removeAttr('name');
            $labSelect.after('<input type="hidden" name="testResult[labId][]" value="' + formLabId + '" />');
        } else {
            $labSelect.prop('disabled', false).attr('name', 'testResult[labId][]');
        }

        // Clean up cloned date field
        $(newSection).find('input[type="hidden"][name="testResult[sampleReceivedDate][]"]').remove();
        var $dateInput = $(newSection).find('input[id^="sampleReceivedDate"]');
        $dateInput.attr('id', 'sampleReceivedDate' + testCount);
        if (formReceivedDate) {
            $dateInput.val(formReceivedDate).prop('readonly', true).removeAttr('name')
                .removeClass('date-time').removeAttr('placeholder');
            $dateInput.after('<input type="hidden" name="testResult[sampleReceivedDate][]" value="' + formReceivedDate + '" />');
        } else {
            $dateInput.prop('readonly', false).attr('name', 'testResult[sampleReceivedDate][]')
                .addClass('date-time')
                .attr('placeholder', '<?= _jsTranslate("Enter date"); ?>');
        }

        // A new card has no stored result to change
        newSection.removeAttribute('data-original-test-type');
        newSection.removeAttribute('data-original-test-result');

        // Hide conditional fields
        $(newSection).find('.revisedFields').hide();
        $(newSection).find('.test-required-field').removeClass('isRequired');

        container.appendChild(newSection);

        // Initialize the new section
        initializeTestSection(newSection, testCount);

        // Update Remove button visibility
        updateRemoveButtonVisibility();
    }

    // Remove test section
    function removeTestSection() {
        if (testCount > 1) {
            if (!confirm('Are you sure you want to remove this test? This cannot be undone.')) {
                return;
            }
            const container = document.getElementById('testSections');
            const lastSection = container.querySelector('.test-section:last-child');
            if (lastSection) {
                // A saved test is deleted only because its card was removed here:
                // send its id. A test not on this page is never touched.
                const savedTestId = $(lastSection).find('input[name="testResult[testId][]"]').val() || '';
                if (savedTestId.trim() !== '') {
                    $('#deletedTestIds').append($('<input>', {
                        type: 'hidden',
                        name: 'deletedTestIds[]',
                        value: savedTestId.trim()
                    }));
                }
                lastSection.remove();
                testCount--;
            }
        }
        // Update Remove button visibility
        updateRemoveButtonVisibility();
        updateFinalInterpretationVisibility();
    }

    // Update element IDs and names for new section
    function updateElementIds(section, count) {
        // Update labels
        $(section).find('label[for]').each(function () {
            const oldFor = $(this).attr('for');
            if (oldFor && /\d+$/.test(oldFor)) {
                const newFor = oldFor.replace(/\d+$/, count);
                $(this).attr('for', newFor);
            }
        });

        // Update form elements
        $(section).find('input[id], select[id], textarea[id]').each(function () {
            const oldId = $(this).attr('id');
            if (oldId && /\d+$/.test(oldId)) {
                const newId = oldId.replace(/\d+$/, count);
                $(this).attr('id', newId);

                // Remove datepicker classes to allow re-initialization
                $(this).removeClass('hasDatepicker hasDateTimePicker');
            }
        });

    }

    // Clear all values in a section
    function clearSectionValues(section) {
        $(section).find('input, select, textarea').each(function () {
            if (this.type === 'checkbox' || this.type === 'radio') {
                this.checked = false;
            } else if (this.tagName === 'SELECT') {
                this.selectedIndex = 0;
            } else {
                this.value = '';
            }
        });
    }

    // Other utility functions (keeping existing ones for compatibility)

    function getfacilityDetails(obj) {
        $.blockUI();
        var pName = $("#province").val();

        if ($.trim(pName) != '') {
            $.post("/internal/site-options", {
                pName: pName,
                testType: 'tb'
            }, function (data) {
                if (data != "") {
                    details = data.split("###");
                    $("#facilityId").html(details[0]);
                    $("#district").html(details[1]);
                }
            });
        } else if (pName == '') {
            $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
            $("#district").html("<option value=''> -- Select -- </option>");
        }
        $.unblockUI();
    }

    function getfacilityDistrictwise(obj) {
        $.blockUI();
        var dName = $("#district").val();
        var cName = $("#facilityId").val();

        if (dName != '') {
            $.post("/internal/site-options", {
                dName: dName,
                cliName: cName,
                testType: 'tb'
            }, function (data) {
                if (data != "") {
                    details = data.split("###");
                    $("#facilityId").html(details[0]);
                }
            });
        } else {
            $("#facilityId").html("<option value=''> -- Select -- </option>");
        }
        $.unblockUI();
    }

    function getfacilityProvinceDetails(obj) {
        $.blockUI();
        var cName = $("#facilityId").val();

        if (cName != '' && provinceName && facilityName) {
            provinceName = false;
        }

        if (cName != '' && facilityName) {
            $.post("/internal/site-options", {
                cName: cName,
                testType: 'tb'
            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#province").html(details[0]);
                        $("#district").html(details[1]);
                        $("#clinicianName").val(details[2]);
                    }
                });
        } else if (cName == '') {
            provinceName = true;
            facilityName = true;
            $("#province").html("<?php echo _jsStringEscape($province); ?>");
            $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
        }
        $.unblockUI();
    }

    function validateNow() {
        flag = deforayValidator.init({
            formId: 'editTbRequestForm'
        });

        if ($("#dob").val() == "" && $("#patientAge").val() == "") {
            alert("Please select or enter patient DOB or Age");
            return false;
        }
        if (dataCheckValidation() == false)
            return false;

        if (flag) {
            document.getElementById('editTbRequestForm').submit();
        }
    }

    function dataCheckValidation() {
        let dob = new Date(document.getElementById("dob").value);
        let treatment = new Date(document.getElementById("treatmentDate").value);
        let regimen = new Date(document.getElementById("regimenDate").value);
        let sampleCollectionDate = new Date(document.getElementById("sampleCollectionDate").value);

        if (dob > treatment) {
            alert("Date of Treatment Initiation must be on or after the Date of Birth");
            $("#treatmentDate").val('');
            return false;
        }
        if (dob > regimen) {
            alert("Date of Initiation of Current Regimen must be on or after the Date of Birth");
            $("#regimenDate").val('');
            return false;
        }
        if (dob > sampleCollectionDate) {
            alert("Date and Time of Specimen Collection must be on or after the Date of Birth");
            $("#sampleCollectionDate").val('');
            return false;
        }
        for (let i = 1; i <= testCount; i++) {
            let receivedEl = document.getElementById("sampleReceivedDate" + i);
            let testedEl = document.getElementById("sampleTestedDateTime" + i);
            if (receivedEl && receivedEl.value) {
                let received = new Date(receivedEl.value);
                if (sampleCollectionDate > received) {
                    alert("Test #" + i + ": Date Sample Received must be on or after the Date and Time of Specimen Collection");
                    $(receivedEl).val('');
                    return false;
                }
                if (testedEl && testedEl.value) {
                    let tested = new Date(testedEl.value);
                    if (received > tested) {
                        alert("Test #" + i + ": Date of Testing must be on or after the Date Sample Received");
                        $(testedEl).val('');
                        return false;
                    }
                }
            }
        }
        return true;
    }

    function showOther(obj, othersId) {
        if (obj == 'other') {
            $('.' + othersId).show();
        } else {
            $('.' + othersId).hide();
        }
    }

    function setPatientDetails(pDetails) {
        patientArray = JSON.parse(pDetails);
        $("#firstName").val(patientArray['firstname']);
        $("#lastName").val(patientArray['lastname']);
        $("#patientGender").val(patientArray['gender']);
        $("#patientAge").val(patientArray['age']);
        $("#dob").val(patientArray['dob']);
        $("#patientId").val(patientArray['patient_id']);
    }

    // Document ready initialization
    $(document).ready(function () {
        if (document.getElementById('finalResult')) {
            window.finalResultTS = new TomSelect("#finalResult",{
                maxItems: 1,
                closeAfterSelect: true,
                allowEmptyOption: true
            });
            window.finalResultTS.setValue("<?php echo _jsStringEscape($tbInfo['result']); ?>");
        }
        //TS.clear();
        // Initialize Select2 for main form elements
        $("#facilityId, #province, #district").select2({
            placeholder: "<?php echo _jsTranslate('Select option'); ?>",
            width: '100%'
        });

        $('#typeOfPatient').select2({
            placeholder: "<?php echo _jsTranslate('Select case type'); ?>",
            width: '100%'
        });

        $('#riskFactors').select2({
            placeholder: "<?php echo _jsTranslate('Select risk factor'); ?>",
            width: '100%'
        });


        $('#specimenType').select2({
            placeholder: "<?php echo _jsTranslate('Select specimen type'); ?>",
            width: '100%'
        });

        $('#affiliatedLabId').select2({
            placeholder: "<?php echo _jsTranslate('Select affiliated TB testing site'); ?>",
            width: '100%'
        });

        $("#riskFactors").trigger('change');

        <?php if ($_SESSION['accessType'] == 'collection-site') { ?>
            $('#labId').select2({
                placeholder: "<?php echo _jsTranslate('Select testing lab'); ?>"
            });
        <?php } ?>

        // Initialize all existing test sections
        $('.test-section').each(function (index) {
            const sectionNumber = $(this).attr('data-count') || (index + 1);
            initializeTestSection(this, sectionNumber);

            // Initialize test results for existing sections
            const testTypeSelect = $(this).find('.test-type-select');
            if (testTypeSelect.length && testTypeSelect.val()) {
                // updateTestResults(sectionNumber);
            }
        });

        // Show final interpretation block if any test results exist
        updateFinalInterpretationVisibility();

        // Update Remove Test button visibility on page load
        updateRemoveButtonVisibility();

        // Initialize Purpose of TB Test Select2
        $('#purposeOfTbTest').select2({
            placeholder: "Select purpose of test",
            width: '100%'
        });

        // Initialize TB Tests Requested Select2
        $('#tbTestsRequested').select2({
            placeholder: "Select TB test(s) requested",
            width: '100%'
        });

        // Treatment initiation change handler
        $('#isPatientInitiatedTreatment').on('change', function () {
            if (this.value === 'yes') {
                $('.treatmentSelected').show();
                $('#currentRegimen').addClass('isRequired');
            } else {
                $('.treatmentSelected').hide();
                $('#currentRegimen').removeClass('isRequired').val('');
            }
        });

        // Lab and facility change handlers
        $("#labId, #facilityId, #sampleCollectionDate").on('change', function () {
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleDispatchedDate").val() == "") {
                $('#sampleDispatchedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }
        });

        $("#labId").change(function (e) {
            if ($(this).val() != "") {
                $.post("/tb/requests/get-attributes-data.php", {
                    id: this.value,
                }, function (data) {
                    if (data != "" && data != false) {
                        _data = jQuery.parseJSON(data);
                        $(".platform").hide();
                        $.each(_data, function (index, value) {
                            $("." + value).show();
                        });
                    }
                });
            }
        });
        getfacilityProvinceDetails($('facilityId'));
    });

    function handleFinalInterpretationChange(input) {
        if (isFirstChange) {
            isFirstChange = false;
            input.dataset.previousValue = input.value;
            (input.value !== '') ? $('.refer-inputs').hide() : $('.refer-inputs').show();
            return;
        }
        var newVal = input.value;
        var prevVal = input.dataset.previousValue || '';

        if (newVal === '' || newVal === prevVal) {
            input.dataset.previousValue = newVal;
            (newVal !== '') ? $('.refer-inputs').hide() : $('.refer-inputs').show();
            return;
        }

        showFinalInterpretationConfirmModal({
            onConfirm: function () {
                input.dataset.previousValue = newVal;
                $('.refer-inputs').hide();
            },
            onCancel: function () {
                if (window.finalResultTS) {
                    window.finalResultTS.setValue(prevVal, true);
                } else {
                    input.value = prevVal;
                }
                input.dataset.previousValue = prevVal;
                (prevVal !== '') ? $('.refer-inputs').hide() : $('.refer-inputs').show();
            }
        });
    }

    function showFinalInterpretationConfirmModal(opts) {
        var $modal = $('#finalInterpretationConfirmModal');
        var $input = $('#finalInterpretationConfirmInput');
        var $btn = $('#finalInterpretationConfirmBtn');
        var $msg = $('#finalInterpretationConfirmMessage');
        var confirmed = false;

        if (opts.message) {
            $msg.text(opts.message);
        }
        $input.val('');
        $btn.prop('disabled', true);

        $input.off('input.fic keypress.fic')
            .on('input.fic', function () {
                $btn.prop('disabled', $(this).val().trim().toLowerCase() !== 'yes');
            })
            .on('keypress.fic', function (e) {
                if (e.which === 13) {
                    e.preventDefault();
                    if ($(this).val().trim().toLowerCase() === 'yes') {
                        $btn.trigger('click');
                    }
                }
            });

        $btn.off('click.fic').on('click.fic', function () {
            if ($input.val().trim().toLowerCase() !== 'yes') return;
            confirmed = true;
            $modal.modal('hide');
        });

        $modal.off('shown.bs.modal.fic hidden.bs.modal.fic')
            .on('shown.bs.modal.fic', function () {
                $input.trigger('focus');
            })
            .on('hidden.bs.modal.fic', function () {
                if (confirmed) {
                    opts.onConfirm && opts.onConfirm();
                } else {
                    opts.onCancel && opts.onCancel();
                }
            });

        $modal.modal('show');
    }

    // Store initial value on focus
    document.getElementById('finalResult')?.addEventListener('focus', function () {
        this.dataset.previousValue = this.value;
    });
</script>
<script type="text/javascript"
    src="<?= _asset('/assets/js/datalist-css.min.js') ?>"></script>