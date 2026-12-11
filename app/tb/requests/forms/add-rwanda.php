<link rel="stylesheet" media="all" type="text/css" href="<?= _asset('/assets/css/tom-select.css') ?>" />
<?php
// imported in tb-add-request.php based on country in global config

use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Services\TbService;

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
$facility = $general->generateSelectOptions($healthFacilities, null, '-- Select --');
$microscope = ["No AFB" => "No AFB", "1+" => "1+", "2+" => "2+", "3+" => "3+"];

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
        <h1><em class="fa-solid fa-pen-to-square"></em> <?php echo _translate("TB LABORATORY TEST REQUEST FORM"); ?>
        </h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
            <li class="active"><?php echo _translate("Add New Request"); ?></li>
        </ol>
    </section>

    <!-- Main content -->
    <section class="content">
        <div class="box box-default">
            <div class="box-header with-border">
                <div class="pull-right" style="font-size:15px;">
                    <span class="mandatory">*</span> <?= _translate("indicates required fields"); ?>
                </div>
            </div>

            <div class="box-body">
                <form class="form-horizontal" method="post" name="addTbRequestForm" id="addTbRequestForm"
                    autocomplete="off" action="tb-add-request-helper.php">

                    <!-- FACILITY INFORMATION -->
                    <div class="box box-default">
                        <div class="box-body">
                            <div class="box-header with-border sectionHeader" style="display: flex;">
                                <div class="col-md-7">
                                    <h3 class="box-title"><?php echo _translate("FACILITY INFORMATION"); ?></h3>
                                </div>
                                <div class="col-md-5" style="display: flex;">
                                    <?php if ($_SESSION['accessType'] == 'collection-site') { ?>
                                        <span style="width: 20%;"><label class="label-control"
                                                for="sampleCode"><?php echo _translate("Sample ID"); ?></label></span>
                                        <span style="width: 80%;" id="sampleCodeInText"></span>
                                        <input type="hidden" id="sampleCode" name="sampleCode" />
                                    <?php } else { ?>
                                        <span style="width: 20%;"><label class="label-control"
                                                for="sampleCode"><?php echo _translate("Sample ID"); ?><span
                                                    class="mandatory">*</span></label></span>
                                        <input style="width: 80%;" type="text" class="form-control isRequired"
                                            id="sampleCode" name="sampleCode" readonly placeholder="<?= _htmlTranslate("Sample ID"); ?>"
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
                                        <label class="label-control"
                                            for="province"><?php echo _translate("Province"); ?><span
                                                class="mandatory">*</span></label>
                                        <select class="form-control select2 isRequired" name="province" id="province"
                                            title="<?php echo _htmlTranslate("Select State"); ?>"
                                            onchange="getfacilityDetails(this);">
                                            <?php echo $province; ?>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="district"><?php echo _translate("District"); ?><span
                                                class="mandatory">*</span></label>
                                        <select class="form-control select2 isRequired" name="district" id="district"
                                            title="<?php echo _htmlTranslate("Select County"); ?>"
                                            onchange="getfacilityDistrictwise(this);">
                                            <option value=""> -- <?php echo _translate("Select"); ?> -- </option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="facilityId"><?php echo _translate("Health Facility Name"); ?><span
                                                class="mandatory">*</span></label>
                                        <select class="form-control isRequired" name="facilityId" id="facilityId"
                                            title="<?php echo _htmlTranslate("Select facility"); ?>"
                                            onchange="getfacilityProvinceDetails(this);">
                                            <?php echo $facility; ?>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <!-- <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="affiliatedDistrictHospital"><?php echo _translate("Affiliated District Hospital"); ?></label>
                                        <input type="text" class="form-control" id="affiliatedDistrictHospital"
                                            name="affiliatedDistrictHospital"
                                            placeholder="<?php echo _htmlTranslate("Enter affiliated district hospital"); ?>"
                                            title="<?php echo _htmlTranslate("Enter affiliated district hospital"); ?>" />
                                    </td> -->
                                    <!-- <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="affiliatedLabId"><?php echo _translate("Affiliated TB Testing Site"); ?></label>
                                        <select name="affiliatedLabId" id="affiliatedLabId" class="form-control select2"
                                            title="<?php echo _htmlTranslate("Select affiliated TB testing site"); ?>">
                                            <?= $general->generateSelectOptions($testingLabs, null, '-- Select --'); ?>
                                        </select>
                                    </td> -->
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="labId"><?php echo _translate("Testing Laboratory"); ?><span
                                                class="mandatory">*</span></label>
                                        <select name="labId" id="labId" class="form-control select2 isRequired"
                                            title="<?php echo _htmlTranslate("Select Testing Laboratory"); ?>">
                                            <?= $general->generateSelectOptions($testingLabs, null, '-- Select --'); ?>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <?php if ($_SESSION['accessType'] != 'collection-site') { ?>
                                            <label class="label-control" for="labAssignedCode"><?= _translate("Lab Assigned Code"); ?></label>
                                            <input type="text" class="form-control" id="labAssignedCode" name="labAssignedCode" maxlength="32"
                                                value=""
                                                placeholder="<?= _htmlTranslate("Enter Lab Assigned Code"); ?>"
                                                title="<?= _htmlTranslate("Enter Lab Assigned Code"); ?>"
                                                onblur="checkNameValidation('form_tb', 'lab_assigned_code', this, null, '<?= _jsTranslate("This lab assigned code already exists. Enter a different code."); ?>', null)" />
                                        <?php } ?>
                                    </td>
                                    <td style="width: 33.33%;"></td>
                                </tr>
                            </table>

                            <!-- PATIENT DETAILS -->
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title"><?php echo _translate("PATIENT DETAILS"); ?>:</h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Enter patient identification, contact details, and type of patient"); ?>
                                </h3>
                                <a style="margin-top:-0.35%;margin-left:10px;" href="javascript:void(0);"
                                    class="btn btn-default pull-right btn-sm" onclick="showPatientList();"><em
                                        class="fa-solid fa-magnifying-glass"></em><?php echo _translate("Search"); ?></a>
                                <span id="showEmptyResult"
                                    style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;<?php echo _translate("No Patient Found"); ?></strong></span>
                                <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo"
                                    class="pull-right"
                                    placeholder="<?php echo _htmlTranslate("Enter Patient ID or Patient Name"); ?>"
                                    title="<?php echo _htmlTranslate("Enter ART number or patient name"); ?>" />
                            </div>

                            <table class="table" style="width:100%">
                                <tr class="encryptPIIContainer">
                                    <td style="width: 33.33%;">
                                        <label for="encryptPII"><?= _translate('Encrypt PII'); ?></label>
                                        <select name="encryptPII" id="encryptPII" class="form-control"
                                            title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                            <option value=""><?= _translate('--Select--'); ?></option>
                                            <option value="no" selected><?= _translate('No'); ?></option>
                                            <option value="yes"><?= _translate('Yes'); ?></option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;"></td>
                                    <td style="width: 33.33%;"></td>
                                </tr>
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="trackerNo"><?= _translate('e-TB tracker No.'); ?></label>
                                        <input type="text" class="form-control" id="trackerNo" name="trackerNo"
                                            placeholder="<?php echo _htmlTranslate("Enter the e-TB tracker number"); ?>"
                                            title="<?php echo _htmlTranslate("Enter the e-TB tracker number"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="dob"><?= _translate('Date of Birth'); ?><span
                                                class="mandatory">*</span></label>
                                        <input type="text" class="form-control date isRequired" id="dob" name="dob"
                                            placeholder="<?php echo _htmlTranslate("Date of Birth"); ?>"
                                            title="<?php echo _htmlTranslate("Enter Date of Birth"); ?>"
                                            onchange="calculateAgeInYears('dob', 'patientAge');" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="patientAge"><?= _translate('Age (years)'); ?><span
                                                class="mandatory">*</span></label>
                                        <input type="number" max="150" maxlength="3" class="form-control isRequired"
                                            id="patientAge" name="patientAge"
                                            placeholder="<?php echo _htmlTranslate("Age (in years)"); ?>"
                                            title="<?php echo _htmlTranslate("Patient Age"); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="patientId"><?php echo _translate("Patient ID"); ?></label>
                                        <input type="text" class="form-control patientId" id="patientId"
                                            name="patientId" placeholder="<?= _htmlTranslate("Patient ID"); ?>"
                                            title="<?php echo _htmlTranslate("Enter Patient ID"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="patientGender"><?php echo _translate("Sex"); ?><span
                                                class="mandatory">*</span></label>
                                        <select class="form-control isRequired" name="patientGender" id="patientGender"
                                            title="<?php echo _htmlTranslate("Select sex"); ?>">
                                            <option value=''> -- <?php echo _translate("Select"); ?> -- </option>
                                            <option value='male'> <?php echo _translate("Male"); ?> </option>
                                            <option value='female'> <?php echo _translate("Female"); ?> </option>
                                            <option value='other'> <?php echo _translate("Other"); ?> </option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="firstName"><?php echo _translate("First Name"); ?><span
                                                class="mandatory">*</span></label>
                                        <input type="text" class="form-control isRequired" id="firstName"
                                            name="firstName" placeholder="<?php echo _htmlTranslate("First Name"); ?>"
                                            title="<?php echo _htmlTranslate("Enter First name"); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label for="lastName"><?php echo _translate("Surname"); ?></label>
                                        <input type="text" class="form-control" id="lastName" name="lastName"
                                            placeholder="<?php echo _htmlTranslate("Last name"); ?>"
                                            title="<?php echo _htmlTranslate("Enter Last name"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label
                                            for="patientPhoneNumber"><?php echo _translate("Phone contact"); ?>:</label>
                                        <input type="text" pattern="[0-9]+" class="form-control checkNum"
                                            id="patientPhoneNumber" name="patientPhoneNumber"
                                            placeholder="<?php echo _htmlTranslate("Phone Number"); ?>"
                                            title="<?php echo _htmlTranslate("Enter phone number"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="typeOfPatient"><?php echo _translate("Case Type"); ?><span
                                                class="mandatory">*</span></label>
                                        <select class="select2 form-control isRequired" name="typeOfPatient"
                                            id="typeOfPatient"
                                            title="<?php echo _htmlTranslate("Select the case type"); ?>"
                                            onchange="showOther(this.value,'typeOfPatientOther');">
                                            <option value=''> -- <?php echo _translate("Select"); ?> -- </option>
                                            <option value='new'> New </option>
                                            <option value='loss-to-follow-up'> Loss to Follow Up </option>
                                            <option value='treatment-failure'> Treatment Failure </option>
                                            <option value='relapse'>Relapse</option>
                                            <option value='MDR-TB'>MDR-TB</option>
                                            Risk Factors
                                            <!-- <option value='other'> <?php echo _translate("Other"); ?> </option> -->
                                        </select>
                                        <input type="text" class="form-control typeOfPatientOther"
                                            id="typeOfPatientOther" name="typeOfPatientOther"
                                            placeholder="<?php echo _htmlTranslate("Enter case type if other"); ?>"
                                            title="<?php echo _htmlTranslate("Enter case type if other"); ?>"
                                            style="display: none;" />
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
                                        <label
                                            for="isPatientInitiatedTreatment"><?php echo _translate("Is Patient initiated on TB treatment?"); ?><span
                                                class="mandatory">*</span></label>
                                        <select name="isPatientInitiatedTreatment" id="isPatientInitiatedTreatment"
                                            class="form-control isRequired" title="<?= _htmlTranslate("Select the treatment status"); ?>">
                                            <option value=''>-- <?php echo _translate("Select"); ?> --</option>
                                            <option value='no'><?php echo _translate("No"); ?></option>
                                            <option value='yes'><?php echo _translate("Yes"); ?></option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="riskFactors"><?php echo _translate("Risk Factors"); ?></label>
                                        <select id="riskFactors" name="riskFactors[]" multiple
                                            class="form-control select2"
                                            title="<?= _htmlTranslate("Select a risk factor"); ?>">
                                            <option value="No information provided">No information provided</option>
                                            <option value="TB Contact">TB Contact</option>
                                            <option value="PLHIV">PLHIV</option>
                                            <option value="Healthcare provider">Healthcare provider</option>
                                            <option value="CHW">CHW</option>
                                            <option value="Prisoner inmate">Prisoner/inmate</option>
                                            <option value="Tobacco smoking">Tobacco smoking</option>
                                            <option value="Crowded habitant">Crowded habitant</option>
                                            <option value="Diabetic">Diabetic</option>
                                            <option value="Miner">Miner</option>
                                            <option value="Refugee camp">Refugee camp</option>
                                            <option value="Age > 55 years">Age > 55 years</option>
                                            <option value="Others">Others</option>
                                        </select>
                                        <input style="display: none;" type="text" id="riskFactorsOther"
                                            name="riskFactorsOther" class="form-control"
                                            placeholder="<?= _htmlTranslate("Enter the other risk factor"); ?>"
                                            title="<?= _htmlTranslate("Enter the other risk factor"); ?>" />
                                    </td>
                                    <td style="width: 33.33%;"></td>
                                </tr>
                                <tr class="treatmentSelected" style="display: none;">
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="treatmentDate"><?php echo _translate("Date of Treatment Initiation"); ?></label>
                                        <input type="text" name="treatmentDate" id="treatmentDate"
                                            placeholder="<?= _htmlTranslate("Treatment start date"); ?>"
                                            class="treatmentSelectedInput form-control date"
                                            title="<?= _htmlTranslate("Select the treatment date"); ?>" onchange="dataCheckValidation();" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label for="currentRegimen"
                                            class="label-control"><?php echo _translate("Current regimen"); ?>
                                            <span class="mandatory">*</span>
                                        </label>
                                        <select id="currentRegimen" name="currentRegimen"
                                            class="form-control treatmentSelectedInput"
                                            title="<?php echo _htmlTranslate('Select the current regimen'); ?>">
                                            <option value="">--Select--</option>
                                            <option value="No information provided">No information provided</option>
                                            <option value="First-line TB Treatment">First-line TB Treatment</option>
                                            <option value="Second-line TB Treatment">Second-line TB Treatment</option>
                                        </select>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="regimenDate"><?php echo _translate("Date of Initiation of Current Regimen"); ?></label>
                                        <input type="text" name="regimenDate" id="regimenDate"
                                            placeholder="<?= _htmlTranslate("Current regimen start date"); ?>"
                                            class="treatmentSelectedInput form-control date"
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
                                        <label class="label-control"
                                            for="purposeOfTbTest"><?php echo _translate("Purpose of TB test(s)"); ?><span
                                                class="mandatory">*</span></label>
                                        <select id="purposeOfTbTest" name="purposeOfTbTest"
                                            class="form-control isRequired"
                                            title="<?= _htmlTranslate("Select the test purpose"); ?>">
                                            <option value="">Select purpose of TB test...</option>
                                            <option value="Initial TB diagnosis">Initial TB diagnosis</option>
                                            <option value="DS-TB Treatment Follow-Up">DS-TB Treatment Follow-Up</option>
                                            <option value="C2">C2</option>
                                            <option value="C5">C5</option>
                                            <option value="End of TB treatment">End of TB treatment</option>
                                            <option value="DR-TB Patient Baseline tests">DR-TB Patient Baseline tests
                                            </option>
                                            <option value="DR-TB patient Follow up">DR-TB patient Follow up</option>
                                        </select>
                                    </td>
                                    <td style="width: 50%;">
                                        <label class="label-control"
                                            for="tbTestsRequested"><?php echo _translate("TB test(s) requested"); ?></label>
                                        <select id="tbTestsRequested" multiple name="tbTestsRequested[]"
                                            class="form-control" title="<?= _htmlTranslate("Select the TB tests requested"); ?>">
                                            <option value="">Select TB test(s) requested...</option>
                                            <option value="LED microscopy">LED microscopy</option>
                                            <option value="TB LAM test">TB LAM test</option>
                                            <option value="MTB/ RIF Ultra">MTB/ RIF Ultra</option>
                                            <option value="MTB/ XDR (if RIF detected)">MTB/ XDR (if RIF detected)
                                            </option>
                                            <option value="TB culture and Drug susceptibility test (DST)">TB culture and
                                                Drug susceptibility test (DST)</option>
                                        </select>
                                    </td>
                                </tr>
                            </table>

                            <!-- SPECIMEN INFORMATION -->
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title"><?php echo _translate("SPECIMEN INFORMATION"); ?></h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">
                                    <?php echo _translate("Enter specimen collection details"); ?>
                                </h3>
                            </div>

                            <table class="table">
                                <tr>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="sampleCollectionDate"><?php echo _translate("Date and Time of Specimen Collection"); ?><span
                                                class="mandatory">*</span></label>
                                        <input class="form-control isRequired date-time" type="text"
                                            name="sampleCollectionDate" id="sampleCollectionDate"
                                            placeholder="<?php echo _htmlTranslate("Sample Collection Date"); ?>"
                                            onchange="generateSampleCode(); checkCollectionDate(this.value);" />
                                        <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="specimenType"><?php echo _translate("Specimen Type"); ?><span
                                                class="mandatory">*</span></label>
                                        <select name="specimenType" id="specimenType"
                                            class="form-control isRequired select2"
                                            title="<?php echo _htmlTranslate("Select specimen type"); ?>"
                                            onchange="showOther(this.value,'specimenTypeOther')">
                                            <?php echo $general->generateSelectOptions($specimenTypeResult, null, '-- Select --'); ?>
                                            <option value='other'> <?php echo _translate("Other"); ?> </option>
                                        </select>
                                        <input type="text" class="form-control specimenTypeOther" id="specimenTypeOther"
                                            name="specimenTypeOther"
                                            placeholder="<?php echo _htmlTranslate("Enter specimen type of others"); ?>"
                                            title="<?php echo _htmlTranslate("Enter the specimen type if other"); ?>"
                                            style="display: none;" />
                                    </td>
                                    <td style="width: 33.33%;">
                                        <label class="label-control"
                                            for="reOrderedCorrectiveAction"><?php echo _translate("Is Specimen re-ordered as part of Corrective Action?"); ?></label>
                                        <select class="form-control" name="reOrderedCorrectiveAction"
                                            id="reOrderedCorrectiveAction"
                                            title="<?php echo _htmlTranslate("Is specimen re-ordered as part of corrective action"); ?>">
                                            <option value="">--<?php echo _translate("Select"); ?>--</option>
                                            <option value="no"><?php echo _translate("No"); ?></option>
                                            <option value="yes"><?php echo _translate("Yes"); ?></option>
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
                                    <h3 class="box-title"><?php echo _translate("TEST RESULTS INFORMATION"); ?></h3>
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

                                    datalist {
                                        position: absolute;
                                        z-index: 9999;
                                    }
                                </style>
                                <div id="testSections">
                                    <!-- Initial test section -->
                                    <div class="test-section" data-count="1">
                                        <div class="section-header"><strong>Test #<span
                                                    class="section-number">1</span></strong></div>
                                        <table class="table" style="width:100%; margin-top: 15px;">
                                            <tr>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="labId1"><?php echo _translate("Testing Lab"); ?></label>
                                                    <select name="testResult[labId][]" id="labId1"
                                                        class="form-control select2"
                                                        title="<?php echo _htmlTranslate("Select testing laboratory"); ?>">
                                                        <?= $general->generateSelectOptions($testingLabs, $currentLabId, '-- Select lab --'); ?>
                                                    </select>
                                                </td>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="sampleReceivedDate1"><?php echo _translate("Date specimen received at TB testing site"); ?></label>
                                                    <input type="text" class="date-time form-control"
                                                        id="sampleReceivedDate1" name="testResult[sampleReceivedDate][]"
                                                        placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                        title="<?php echo _htmlTranslate("Enter sample receipt date"); ?>" />
                                                </td>
                                                <td style="width: 33.33%;"></td>
                                            </tr>
                                            <tr>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="testType1"><?php echo _translate("Test Type"); ?></label>
                                                    <select
                                                        class="form-control test-type-select resultSectionInput test-required-field"
                                                        name="testResult[testType][]" id="testType1"
                                                        title="<?php echo _htmlTranslate("Select the test type"); ?>">
                                                        <option value=""><?php echo _translate("Select test type"); ?>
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
                                                    <label class="label-control"
                                                        for="testResult1"><?php echo _translate("Test Result"); ?></label>
                                                    <select
                                                        class="form-control test-result-select resultSectionInput test-required-field"
                                                        name="testResult[testResult][]" id="testResult1"
                                                        title="<?php echo _htmlTranslate("Select the test result"); ?>">
                                                        <option value=""><?php echo _translate("Select test result"); ?>
                                                        </option>
                                                    </select>
                                                </td>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="comments1"><?php echo _translate("Comments"); ?></label>
                                                    <textarea class="form-control" id="comments1"
                                                        name="testResult[comments][]"
                                                        placeholder="<?= _htmlTranslate("Enter comments"); ?>"
                                                        title="<?php echo _htmlTranslate("Enter comments"); ?>"></textarea>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td style="width: 33.33%;" class="tested-field-td">
                                                    <label class="label-control"
                                                        for="testedBy1"><?php echo _translate("Tested By"); ?></label>
                                                    <select name="testResult[testedBy][]" id="testedBy1"
                                                        class="form-control test-required-field"
                                                        title="<?php echo _htmlTranslate("Select tested by"); ?>">
                                                        <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                    </select>
                                                </td>
                                                <td style="width: 33.33%;" class="tested-field-td">
                                                    <label class="label-control"
                                                        for="sampleTestedDateTime1"><?php echo _translate("Tested On"); ?></label>
                                                    <input type="text" class="date-time form-control test-required-field"
                                                        id="sampleTestedDateTime1" name="testResult[sampleTestedDateTime][]"
                                                        placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                        title="<?php echo _htmlTranslate("Enter tested date"); ?>" />
                                                </td>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="reviewedBy1"><?php echo _translate("Reviewed By"); ?></label>
                                                    <select name="testResult[reviewedBy][]" id="reviewedBy1"
                                                        class="form-control test-required-field"
                                                        title="<?php echo _htmlTranslate("Select reviewed by"); ?>">
                                                        <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                    </select>
                                                </td>
                                            </tr>
                                            <tr>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="reviewedOn1"><?php echo _translate("Reviewed On"); ?></label>
                                                    <input type="text" name="testResult[reviewedOn][]" id="reviewedOn1"
                                                        class="date-time disabled-field form-control test-required-field"
                                                        placeholder="<?php echo _htmlTranslate("Reviewed On"); ?>"
                                                        title="<?php echo _htmlTranslate("Enter reviewed date"); ?>" />
                                                </td>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="approvedBy1"><?php echo _translate("Approved By"); ?></label>
                                                    <select name="testResult[approvedBy][]" id="approvedBy1"
                                                        class="form-control test-required-field"
                                                        title="<?php echo _htmlTranslate("Select approved by"); ?>">
                                                        <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                    </select>
                                                </td>
                                                <td style="width: 33.33%;">
                                                    <label class="label-control"
                                                        for="approvedOn1"><?php echo _translate("Approved On"); ?></label>
                                                    <input type="text" name="testResult[approvedOn][]" id="approvedOn1"
                                                        class="date-time form-control test-required-field"
                                                        placeholder="<?php echo _htmlTranslate("Approved On"); ?>"
                                                        title="<?php echo _htmlTranslate("Enter approved date"); ?>" />
                                                </td>
                                            </tr>
                                        </table>
                                    </div>
                                </div>

                                <div class="controls test-controls" style="margin-top: 20px;">
                                    <button type="button" class="btn btn-success" onclick="addTestSection()">+
                                        <?php echo _translate("Add Test"); ?></button>
                                    <button type="button" id="removeTestBtn" class="btn btn-danger" style="display: none;"
                                        onclick="removeTestSection()">-
                                        <?php echo _translate("Remove Test"); ?></button>
                                </div>
                                <br>
                                <div class="row pr-5">
                                    <div class="col-md-4">
                                        <label class="label-control"
                                            for="isSampleRejected"><?php echo _translate("Is Sample Rejected?"); ?></label>
                                        <select class="form-control" name="isSampleRejected" id="isSampleRejected"
                                            title="<?php echo _htmlTranslate("Select whether the sample was rejected"); ?>">
                                            <option value=""> -- <?php echo _translate("Select"); ?> -- </option>
                                            <option value="yes"><?php echo _translate("Yes"); ?></option>
                                            <option value="no"><?php echo _translate("No"); ?></option>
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
                                            <?php echo $rejectionReason; ?>
                                            <option value="9999"><?php echo _translate("Unspecified"); ?></option>
                                        </select>
                                    </div>
                                    <div class="col-md-4 rejection-detail-field" style="display:none;">
                                        <label class="label-control"
                                            for="rejectionDate"><?php echo _translate("Rejection Date"); ?><span
                                                class="mandatory">*</span></label>
                                        <input class="form-control date" type="text" name="rejectionDate"
                                            id="rejectionDate"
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
                                            onchange="$('.finalResult').toggle();">
                                            <option value="yes"><?php echo _translate("Yes"); ?></option>
                                            <option value="no"><?php echo _translate("No"); ?></option>
                                        </select>
                                    </div>
                                    <!--<div class="col-md-6 finalResult" style="display: none;">
                                        <label class="label-control"
                                            for="finalResult"><?php echo _translate("Final Interpretation"); ?></label>
                                        <div class="resultInputContainer">
                                            <input type="text" list="possibleFinalResults" class="form-control"
                                                id="finalResult" name="finalResult"
                                                placeholder="<?php echo _htmlTranslate('Select or Type Final Interpretation'); ?>"
                                                title="<?php echo _htmlTranslate('Enter the final interpretation'); ?>" />
                                            <datalist id="possibleFinalResults">
                                                <?php foreach ($tbResults as $resultValue) { ?>
                                                    <option value="<?= _escapeRequestValue($resultValue); ?>"><?php echo $resultValue; ?>
                                                    </option>
                                                <?php } ?>
                                            </datalist>
                                        </div>
                                    </div>-->
                                    <div class="col-md-6 finalResult" style="display: block;">
                                        <label class="label-control"
                                            for="finalResult"><?php echo _translate("Final Interpretation"); ?></label>
                                        <div class="resultInputContainer">
                                            <?php $resultValues = implode(',', $tbResults); ?>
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
                            <input type="hidden" name="saveNext" id="saveNext" />
                        <?php } ?>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);"
                            onclick="validateNow();return false;"><?php echo _translate("Save"); ?></a>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);"
                            onclick="validateNow();$('#saveNext').val('next');return false;"><?php echo _translate("Save and Next"); ?></a>
                        <input type="hidden" name="formId" id="formId" value="7" />
                        <input type="hidden" name="tbSampleId" id="tbSampleId" value="" />
                        <a href="/tb/requests/tb-requests.php"
                            class="btn btn-default"><?php echo _translate("Cancel"); ?></a>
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
    let provinceName = true;
    let facilityName = true;
    let testCount = 1;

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

    $('#riskFactors').on('change', function() {
        let selectedValues = $(this).val(); // array
        if (selectedValues && selectedValues.includes('No information provided')) {
            // Keep only "No information provided"
            $(this).val(['No information provided']).trigger('change.select2');

            // Disable other options
            $(this).find('option').each(function() {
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

    // Initialize plugins for a specific section
    function initializePluginsForSection(section, count) {
        const $section = $(section);

        // Initialize Select2 for dropdowns
        $section.find('.resultSelect2, .select2').each(function() {
            const $this = $(this);
            if (!$this.hasClass('select2-hidden-accessible')) {
                $this.select2({
                    placeholder: "Select option",
                    width: '100%'
                });
            }
        });

        // Initialize date pickers
        $('.date:not(.hasDatePicker)').each(function() {
            $(this).datepicker({
                changeMonth: true,
                changeYear: true,
                onSelect: function() {
                    $(this).change();
                },
                dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
                maxDate: "Today",
                yearRange: <?= DateUtility::getYearMinus(100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
            }).click(function() {
                $('.ui-datepicker-calendar').show();
            });
        });

        // Initialize datetime pickers  
        $('.dateTime:not(.hasDateTimePicker), .date-time:not(.hasDateTimePicker)').each(function() {
            $(this).datetimepicker({
                changeMonth: true,
                changeYear: true,
                dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
                timeFormat: "HH:mm",
                maxDate: "Today",
                onChangeMonthYear: function(year, month, widget) {
                    setTimeout(function() {
                        $('.ui-datepicker-calendar').show();
                    });
                },
                yearRange: <?= DateUtility::getYearMinus(100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
            }).click(function() {
                $('.ui-datepicker-calendar').show();
            });
        });

        // Bind test type change event
        $section.find('.test-type-select').on('change', function() {
            updateTestResults(count);
            updateTestFieldsRequired(this);
        });

        // Bind test result change event
        $section.find('.test-result-select').on('change', function() {
            updateTestFieldsRequired(this);
            updateFinalInterpretationVisibility();
        });
    }

    function updateFinalInterpretationVisibility() {
        var hasAnyResult = false;
        $('.test-result-select').each(function() {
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
    // and clears the test cards rather than leaving a half-filled result behind that
    // the helper would only null out on save.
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
            $('.test-result-select').each(function() {
                updateTestFieldsRequired(this);
            });
        }
        updateFinalInterpretationVisibility();
    }

    $(function() {
        $('#isSampleRejected').on('change', applySampleRejection);
        applySampleRejection();
    });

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

    // Update test results based on selected test type
    function updateTestResults(rowNumber) {
        const testTypeSelect = document.getElementById(`testType${rowNumber}`);
        const testResultSelect = document.getElementById(`testResult${rowNumber}`);

        if (!testTypeSelect || !testResultSelect) return;

        const selectedTestType = testTypeSelect.value;

        // Clear existing options
        testResultSelect.innerHTML = '<option value="">Select Test Result</option>';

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
                onConfirm: function() {
                    _appendTestSection();
                }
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

        // Update data-count attribute
        newSection.setAttribute('data-count', testCount);

        // Update section header
        newSection.querySelector('.section-number').textContent = testCount;

        // Update all IDs, names and labels
        updateIdsAndLabels(newSection, testCount);

        // Clear all form values
        clearFormValues(newSection);

        // Lab: from FACILITY INFORMATION section, date: from previous test
        var facilityLabId = $('#labId').val();
        var $lastSection = $(container).find('.test-section').last();
        var lastDateVal = $lastSection.find('input[name="testResult[sampleReceivedDate][]"]').val() ||
            $lastSection.find('input[type="hidden"][name="testResult[sampleReceivedDate][]"]').val();

        var $labSelect = $(newSection).find('select[name="testResult[labId][]"]');
        if (facilityLabId) {
            $labSelect.val(facilityLabId).prop('disabled', true).removeAttr('name');
            $labSelect.after('<input type="hidden" name="testResult[labId][]" value="' + facilityLabId + '" />');
        }

        var $dateInput = $(newSection).find('input[name="testResult[sampleReceivedDate][]"]');
        if (lastDateVal) {
            $dateInput.val(lastDateVal).prop('readonly', true).removeAttr('name')
                .removeClass('date-time').removeAttr('placeholder');
            $dateInput.after('<input type="hidden" name="testResult[sampleReceivedDate][]" value="' + lastDateVal + '" />');
        }

        // Clear required state
        $(newSection).find('.test-required-field').removeClass('isRequired');

        container.appendChild(newSection);

        // Initialize plugins for new section
        initializePluginsForSection(newSection, testCount);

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
                // Destroy Select2 instances before removing
                $(lastSection).find('select.select2-hidden-accessible').each(function() {
                    $(this).select2('destroy');
                });
                lastSection.remove();
                testCount--;
            }
        }
        // Update Remove button visibility
        updateRemoveButtonVisibility();
        updateFinalInterpretationVisibility();
    }

    // Update IDs and labels for new section
    function updateIdsAndLabels(section, count) {
        // Update all labels with 'for' attribute
        const labels = section.querySelectorAll('label[for]');
        labels.forEach(label => {
            const oldFor = label.getAttribute('for');
            if (oldFor && /\d+$/.test(oldFor)) {
                const newFor = oldFor.replace(/\d+$/, count);
                label.setAttribute('for', newFor);
            }
        });
        $(section).find('.hasDatepicker, .hasDateTimePicker').removeClass('hasDatepicker hasDateTimePicker');
        // Update all input/select IDs and names
        const formElements = section.querySelectorAll('input[id], select[id]');
        formElements.forEach(element => {
            const oldId = element.getAttribute('id');
            if (oldId && /\d+$/.test(oldId)) {
                const newId = oldId.replace(/\d+$/, count);
                element.setAttribute('id', newId);

                // Update name attribute for array fields
                if (element.hasAttribute('name')) {
                    const oldName = element.getAttribute('name');
                    if (oldName.includes('[]')) {
                        // Keep array notation as is
                        element.setAttribute('name', oldName);
                    }
                }
                $(element).find('.hasDatepicker, .hasDateTimePicker').removeClass('hasDatepicker hasDateTimePicker');

                // Clean Select2 attributes
                if (element.tagName === 'SELECT') {
                    $(element).removeClass('select2-hidden-accessible')
                        .removeAttr('data-select2-id tabindex aria-hidden')
                        .siblings('.select2-container').remove();
                }

            }
        });
    }

    // Clear form values in section
    function clearFormValues(section) {
        const inputs = section.querySelectorAll('input, select, textarea');
        inputs.forEach(input => {
            if (input.type === 'checkbox' || input.type === 'radio') {
                input.checked = false;
            } else if (input.tagName === 'SELECT') {
                input.selectedIndex = 0;
            } else {
                input.value = '';
            }
        });
    }

    // Utility functions
    function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
        var removeDots = obj.value.replace(/\./g, "").replace(/\,/g, "").replace(/\s{2,}/g, ' ');

        $.post("/includes/check-duplicate.php", {
                tableName: tableName,
                fieldName: fieldName,
                value: removeDots.trim(),
                fnct: fnct,
                format: "html"
            },
            function(data) {
                if (data === '1') {
                    alert(alrt);
                    document.getElementById(obj.id).value = "";
                }
            });
    }

    function getfacilityDetails(obj) {
        $.blockUI();
        var pName = $("#province").val();

        if (pName != '' && provinceName && facilityName) {
            facilityName = false;
        }

        if ($.trim(pName) != '') {
            $.post("/includes/site-information-dropdown-options.php", {
                    pName: pName,
                    testType: 'tb'
                },
                function(data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#facilityId").html(details[0]);
                        $("#district").html(details[1]);
                    }
                });
            generateSampleCode();
        } else if (pName == '') {
            provinceName = true;
            facilityName = true;
            $("#province").html("<?php echo _jsStringEscape($province); ?>");
            $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
            $("#facilityId").select2("val", "");
            $("#district").html("<option value=''> -- Select -- </option>");
        }
        $.unblockUI();
    }

    function getfacilityDistrictwise(obj) {
        $.blockUI();
        var dName = $("#district").val();
        var cName = $("#facilityId").val();

        if (dName != '') {
            $.post("/includes/site-information-dropdown-options.php", {
                    dName: dName,
                    cliName: cName,
                    testType: 'tb'
                },
                function(data) {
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
            $.post("/includes/site-information-dropdown-options.php", {
                    cName: cName,
                    testType: 'tb'
                },
                function(data) {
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

    function setPatientDetails(pDetails) {
        patientArray = JSON.parse(pDetails);
        $("#firstName").val(patientArray['firstname']);
        $("#lastName").val(patientArray['lastname']);
        $("#patientGender").val(patientArray['gender']);
        $("#patientAge").val(patientArray['age']);
        $("#dob").val(patientArray['dob']);
        $("#patientId").val(patientArray['patient_id']);
    }

    function generateSampleCode() {
        var pName = $("#province").val();
        var sDate = $("#sampleCollectionDate").val();
        var provinceCode = $("#province").find(":selected").attr("data-code");

        if (pName != '' && sDate != '') {
            $.post("/tb/requests/generate-sample-code.php", {
                    sampleCollectionDate: sDate,
                    provinceCode: provinceCode
                },
                function(data) {
                    var sCodeKey = JSON.parse(data);
                    $("#sampleCode").val(sCodeKey.sampleCode);
                    $("#sampleCodeInText").html(sCodeKey.sampleCodeInText);
                    $("#sampleCodeFormat").val(sCodeKey.sampleCodeFormat);
                    $("#sampleCodeKey").val(sCodeKey.sampleCodeKey);
                });
        }
    }

    function validateNow() {
        flag = deforayValidator.init({
            formId: 'addTbRequestForm'
        });

        if (dataCheckValidation() == false)
            return false;

        if (flag) {
            $('.btn-disabled').attr('disabled', 'yes');
            $(".btn-disabled").prop("onclick", null).off("click");

            <?php if ($arr['tb_sample_code'] == 'auto' || $arr['tb_sample_code'] == 'YY' || $arr['tb_sample_code'] == 'MMYY') { ?>
                insertSampleCode('addTbRequestForm', 'tbSampleId', 'sampleCode', 'sampleCodeKey', 'sampleCodeFormat', 3, 'sampleCollectionDate');
            <?php } else { ?>
                document.getElementById('addTbRequestForm').submit();
            <?php } ?>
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

    function checkSubReason(obj, show, opUncheck, hide) {
        $('.reason-checkbox').prop("checked", false);
        if (opUncheck == "followup-uncheck") {
            $('#followUp').val("");
            $("#xPertMTMResult").prop('disabled', false);
        } else {
            $("#xPertMTMResult").prop('disabled', true);
        }
        $('.' + opUncheck).prop("checked", false);
        if ($(obj).prop("checked", true)) {
            $('.' + show).show(300);
            $('.' + show).removeClass(hide);
            $('.' + hide).hide(300);
            $('.' + show).addClass(hide);
        }
    }

    // Document ready function
    $(document).ready(function() {

        if (document.getElementById('finalResult')) {
            window.finalResultTS = new TomSelect("#finalResult", {
                persist: false,
                createOnBlur: true,
                create: true,
                maxItems: 1,
                closeAfterSelect: true,
                allowEmptyOption: true
            });
            window.finalResultTS.clear();
        }
        // Initialize Select2 for main form elements
        $("#facilityId, #province, #district").select2({
            placeholder: "<?php echo _jsTranslate('Select'); ?>",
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

        <?php if ($_SESSION['accessType'] == 'collection-site') { ?>
            $('#labId').select2({
                placeholder: "<?php echo _jsTranslate('Select testing lab'); ?>"
            });
        <?php } ?>

        // Initialize first test section
        initializePluginsForSection(document.querySelector('.test-section'), 1);

        // Treatment initiation change handler
        $('#isPatientInitiatedTreatment').on('change', function() {
            if (this.value === 'yes') {
                $('.treatmentSelected').show();
                $('#currentRegimen').addClass('isRequired');
            } else {
                $('.treatmentSelected').hide();
                $('#currentRegimen').removeClass('isRequired').val('');
            }
        });

        $('#purposeOfTbTest').select2({
            placeholder: "Select purpose of test",
            width: '100%'
        });

        $('#tbTestsRequested').select2({
            placeholder: "Select TB test(s) requested",
            width: '100%'
        });

        // Lab and facility change handlers
        $("#labId, #facilityId, #sampleCollectionDate").on('change', function() {
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleDispatchedDate").val() == "") {
                $('#sampleDispatchedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }
        });

        <?php if (isset($arr['tb_positive_confirmatory_tests_required_by_central_lab']) && $arr['tb_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).on('change', '.test-result, #result', function(e) {
                checkPostive();
            });
        <?php } ?>

        $("#labId").change(function(e) {
            let labVal = $(this).val();
            if (labVal != "") {
                $.post("/tb/requests/get-attributes-data.php", {
                        id: labVal,
                    },
                    function(data) {
                        if (data != "" && data != false) {
                            _data = jQuery.parseJSON(data);
                            $(".platform").hide();
                            $.each(_data, function(index, value) {
                                $("." + value).show();
                            });
                        }
                    });
            }
            // Auto-populate Testing Lab in test results sections
            $('#testSections select[name="testResult[labId][]"]').val(labVal).trigger('change.select2');
        });
    });

    function handleFinalInterpretationChange(input) {
        var newVal = input.value;
        var prevVal = input.dataset.previousValue || '';

        if (newVal === '' || newVal === prevVal) {
            input.dataset.previousValue = newVal;
            (newVal !== '') ? $('.refer-inputs').hide(): $('.refer-inputs').show();
            return;
        }

        showFinalInterpretationConfirmModal({
            onConfirm: function() {
                input.dataset.previousValue = newVal;
                $('.refer-inputs').hide();
            },
            onCancel: function() {
                if (window.finalResultTS) {
                    window.finalResultTS.setValue(prevVal, true);
                } else {
                    input.value = prevVal;
                }
                input.dataset.previousValue = prevVal;
                (prevVal !== '') ? $('.refer-inputs').hide(): $('.refer-inputs').show();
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
            .on('input.fic', function() {
                $btn.prop('disabled', $(this).val().trim().toLowerCase() !== 'yes');
            })
            .on('keypress.fic', function(e) {
                if (e.which === 13) {
                    e.preventDefault();
                    if ($(this).val().trim().toLowerCase() === 'yes') {
                        $btn.trigger('click');
                    }
                }
            });

        $btn.off('click.fic').on('click.fic', function() {
            if ($input.val().trim().toLowerCase() !== 'yes') return;
            confirmed = true;
            $modal.modal('hide');
        });

        $modal.off('shown.bs.modal.fic hidden.bs.modal.fic')
            .on('shown.bs.modal.fic', function() {
                $input.trigger('focus');
            })
            .on('hidden.bs.modal.fic', function() {
                if (confirmed) {
                    opts.onConfirm && opts.onConfirm();
                } else {
                    opts.onCancel && opts.onCancel();
                }
            });

        $modal.modal('show');
    }

    // Store initial value on focus
    document.getElementById('finalResult')?.addEventListener('focus', function() {
        this.dataset.previousValue = this.value;
    });
</script>
<!--<script type="text/javascript"
    src="<?= _asset('/assets/js/datalist-css.min.js') ?>"></script>-->