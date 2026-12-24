<?php

// imported in covid-19-edit-request.php based on country in global config

use App\Registries\ContainerRegistry;
use App\Services\Covid19Service;
use App\Utilities\DateUtility;



// Nationality
$nationalityQry = "SELECT * FROM `r_countries` ORDER BY `iso_name` ASC";
$nationalityResult = $db->query($nationalityQry);

foreach ($nationalityResult as $nrow) {
    $nationalityList[$nrow['id']] = ($nrow['iso_name']) . ' (' . $nrow['iso3'] . ')';
}



/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);


$covid19Results = $covid19Service->getCovid19Results();
$specimenTypeResult = $covid19Service->getCovid19SampleTypes();
$covid19ReasonsForTesting = $covid19Service->getCovid19ReasonsForTesting();

$covid19Symptoms = $covid19Service->getCovid19Symptoms();
$covid19SelectedSymptoms = $covid19Service->getCovid19SymptomsByFormId($covid19Info['covid19_id']);


$covid19Comorbidities = $covid19Service->getCovid19Comorbidities();
$covid19SelectedComorbidities = $covid19Service->getCovid19ComorbiditiesByFormId($covid19Info['covid19_id']);


// Getting the list of Provinces, Districts and Facilities

$rKey = '';
if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') {
    $sampleCodeKey = 'remote_sample_code_key';
    $sampleCode = 'remote_sample_code';
    if (!empty($covid19Info['remote_sample']) && $covid19Info['remote_sample'] == 'yes') {
        $sampleCode = 'remote_sample_code';
    } else {
        $sampleCode = 'sample_code';
    }
    $rKey = 'R';
} else {
    $sampleCodeKey = 'sample_code_key';
    $sampleCode = 'sample_code';
    $rKey = '';
}

$pdResult = $db->query("SELECT * FROM geographical_divisions WHERE geo_parent = 0 and geo_status='active'");
$provinceInfo = [];
foreach ($pdResult as $state) {
    $provinceInfo[$state['geo_name']] = ($state['geo_name']);
}

$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $covid19Info['facility_id'], '-- Select --');
$patientProvinceInfo = explode('##', (string) $covid19Info['patient_province']);
$patientProvince = $patientProvinceInfo[0];

?>


<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("COVID-19 VIRUS LABORATORY TEST REQUEST FORM"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li class="active"><?= _htmlTranslate("Edit Request"); ?></li>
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
                <form class="form-horizontal" method="post" name="editCovid19RequestForm" id="editCovid19RequestForm"
                    autocomplete="off" action="covid-19-edit-request-helper.php">
                    <div class="box-body">
                        <div class="box box-default">
                            <div class="box-body">
                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">SITE INFORMATION</h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title" style="font-size:1em;">To be filled by requesting
                                        Clinician/Nurse</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr>
                                        <?php if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') { ?>
                                            <td><label for="sampleCode">Sample ID </label> </td>
                                            <td>
                                                <span id="sampleCodeInText"
                                                    style="width:100%;border-bottom:1px solid #333;"><?php echo $covid19Info[$sampleCode]; ?></span>
                                                <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode"
                                                    name="sampleCode" value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>" />
                                            </td>
                                        <?php } else { ?>
                                            <td><label for="sampleCode">Sample ID </label><span class="mandatory">*</span>
                                            </td>
                                            <td>
                                                <input type="text" readonly value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>"
                                                    class="form-control isRequired" id="sampleCode" name="sampleCode"
                                                    placeholder="<?= _htmlTranslate("Sample ID"); ?>"
                                                    title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>"
                                                    style="width:100%;" onchange="" />
                                            </td>
                                        <?php } ?>
                                        <td><label for="sourceOfAlertPOE">Source of Alert / POE</label></td>
                                        <td>
                                            <select class="form-control select2" name="sourceOfAlertPOE"
                                                id="sourceOfAlertPOE" title="<?= _htmlTranslate("Select source of Alert / POE"); ?>"
                                                style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <option value="hotline" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'hotline') ? "selected='selected'" : ""; ?>>Hotline</option>
                                                <option value="community-surveillance" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'community-surveillance') ? "selected='selected'" : ""; ?>>Community Surveillance</option>
                                                <option value="poe" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'poe') ? "selected='selected'" : ""; ?>>POE</option>
                                                <option value="contact-tracing" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'contact-tracing') ? "selected='selected'" : ""; ?>>Contact Tracing</option>
                                                <option value="clinic" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'clinic') ? "selected='selected'" : ""; ?>>Clinic</option>
                                                <option value="sentinel-site" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'sentinel-site') ? "selected='selected'" : ""; ?>>Sentinel Site</option>
                                                <option value="screening" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'screening') ? "selected='selected'" : ""; ?>>Screening</option>
                                                <option value="airport" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'airport') ? "selected='selected'" : ""; ?>>Airport</option>
                                                <option value="land-borders" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'land-borders') ? "selected='selected'" : ""; ?>>Land Borders</option>
                                                <option value="sea-borders" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'sea-borders') ? "selected='selected'" : ""; ?>>Sea Borders</option>
                                                <option value="others" <?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'others') ? "selected='selected'" : ""; ?>>Others</option>
                                            </select>
                                        </td>
                                        <td class="show-alert-poe"
                                            style="<?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'others') ? "" : "display:none;"; ?>">
                                            <label for="sourceOfAlertPOE">Source of Alert / POE Others<span
                                                    class="mandatory">*</span></label></td>
                                        <td class="show-alert-poe"
                                            style="<?php echo (isset($covid19Info['source_of_alert']) && $covid19Info['source_of_alert'] == 'others') ? "" : "display:none;"; ?>">
                                            <input type="text"
                                                value="<?= _escapeRequestValue($covid19Info['source_of_alert_other']); ?>"
                                                class="form-control" name="alertPoeOthers" id="alertPoeOthers"
                                                placeholder="<?= _htmlTranslate("Source of Alert / POE Others"); ?>"
                                                title="<?= _htmlTranslate("Select source of Alert / POE"); ?>" style="width:100%;">
                                        </td>
                                    </tr>
                                    <tr>
                                        <td><label for="province">Health Facility/POE Region </label><span
                                                class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control select2 isRequired" name="province"
                                                id="province" title="<?= _htmlTranslate("Select State"); ?>"
                                                onchange="getfacilityDetails(this);" style="width:100%;">
                                                <?php echo $province; ?>
                                            </select>
                                        </td>
                                        <td><label for="district">Health Facility/POE District </label><span
                                                class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control select2 isRequired" name="district"
                                                id="district" title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
                                                onchange="getfacilityDistrictwise(this);">
                                                <option value=""> -- Select -- </option>
                                            </select>
                                        </td>
                                        <td><label for="facilityId">Health Facility/POE </label><span
                                                class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control select2 isRequired " name="facilityId"
                                                id="facilityId" title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;"
                                                onchange="getfacilityProvinceDetails(this);">
                                                <?php echo $facility; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <?php if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') { ?>
                                            <!-- <tr> -->
                                            <td><label for="labId">Testing Laboratory <span
                                                        class="mandatory">*</span></label> </td>
                                            <td>
                                                <select name="labId" id="labId" class="form-control select2 isRequired"
                                                    title="<?= _htmlTranslate("Select the testing laboratory"); ?>" style="width:100%;">
                                                    <?= $general->generateSelectOptions($testingLabs, $covid19Info['lab_id'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <!-- </tr> -->
                                        <?php } else { ?>
                                            <th scope="row"></th>
                                            <td></td>
                                        <?php } ?>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                </table>

                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">CASE DETAILS/DEMOGRAPHICS</h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title">Patient Information</h3>&nbsp;&nbsp;&nbsp;
                                    <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo" class=""
                                        placeholder="<?= _htmlTranslate("Enter Case ID or Patient Name"); ?>"
                                        title="Enter ART number or patient name" />&nbsp;&nbsp;
                                    <a style="margin-top:-0.35%;" href="javascript:void(0);"
                                        class="btn btn-default btn-sm" onclick="showPatientList();"><em
                                            class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a><span
                                        id="showEmptyResult"
                                        style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;No Patient
                                            Found</strong></span>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">

                                    <tr>
                                        <th scope="row" style="width:15% !important"><label for="patientId">Case ID
                                            </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control patientId" id="patientId"
                                                name="patientId" placeholder="<?= _htmlTranslate("Identification"); ?>" title="<?= _htmlTranslate("Enter ID"); ?>"
                                                style="width:100%;" value="<?= _escapeRequestValue($covid19Info['patient_id']); ?>" />
                                        </td>
                                        <th scope="row" style="width:15% !important"><label
                                                for="externalSampleCode">DHIS2/EMR Case ID <span
                                                    class="mandatory">*</span> </label></th>
                                        <td style="width:35% !important"><input type="text" class="form-control"
                                                id="externalSampleCode" name="externalSampleCode"
                                                placeholder="<?= _htmlTranslate("DHIS2 Case ID"); ?>" title="<?= _htmlTranslate("Enter DHIS2 Case ID"); ?>"
                                                style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['external_sample_code']); ?>" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important"><label for="firstName">First Name
                                                <span class="mandatory">*</span> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control isRequired" id="firstName"
                                                name="firstName" placeholder="<?= _htmlTranslate("First Name"); ?>"
                                                title="<?= _htmlTranslate("Enter Case first name"); ?>" style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_name']); ?>" />
                                        </td>
                                        <th scope="row" style="width:15% !important"><label for="lastName">Last name
                                            </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control " id="lastName" name="lastName"
                                                placeholder="<?= _htmlTranslate("Last name"); ?>" title="<?= _htmlTranslate("Enter Case last name"); ?>"
                                                style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_surname']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="dob">Date of Birth </label></th>
                                        <td>
                                            <input type="text" class="form-control date" id="dob" name="dob"
                                                placeholder="<?= _htmlTranslate("Date of Birth"); ?>" title="<?= _htmlTranslate("Enter Date of birth"); ?>"
                                                style="width:100%;" onchange="calculateAgeInYears('dob', 'patientAge');"
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['patient_dob']); ?>" />
                                        </td>
                                        <th scope="row">Case Age (years)</th>
                                        <td><input type="number" max="150" maxlength="3"
                                                oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))"
                                                class="form-control " id="patientAge" name="patientAge"
                                                placeholder="<?= _htmlTranslate("Age (in years)"); ?>" title="Age" style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_age']); ?>" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="patientGender">Sex <span class="mandatory">*</span>
                                            </label></th>
                                        <td>
                                            <select class="form-control isRequired" name="patientGender"
                                                id="patientGender">
                                                <option value=''> -- Select -- </option>
                                                <option value='male' <?php echo ($covid19Info['patient_gender'] == 'male') ? "selected='selected'" : ""; ?>> Male </option>
                                                <option value='female' <?php echo ($covid19Info['patient_gender'] == 'female') ? "selected='selected'" : ""; ?>> Female </option>
                                                <option value='unreported' <?php echo ($covid19Info['patient_gender'] == 'unreported') ? "selected='selected'" : ""; ?>> Unreported </option>
                                                <!-- <option value='other' < ?php echo ($covid19Info['patient_gender'] == 'other') ? "selected='selected'" : ""; ?>> Other </option> -->

                                            </select>
                                        </td>
                                        <th scope="row">Phone number</th>
                                        <td><input type="text" class="form-control phone-number" id="patientPhoneNumber"
                                                name="patientPhoneNumber" placeholder="<?= _htmlTranslate("Phone Number"); ?>"
                                                title="Phone Number" style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_phone_number']); ?>" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Case address</th>
                                        <td><textarea class="form-control " id="patientAddress" name="patientAddress"
                                                placeholder="<?= _htmlTranslate("Address"); ?>" title="Address" style="width:100%;"
                                                onchange=""><?php echo $covid19Info['patient_address']; ?></textarea>
                                        </td>

                                        <th scope="row">Case Region</th>
                                        <td>
                                            <select class="form-control select2" name="patientProvince"
                                                id="patientProvince" title="<?= _htmlTranslate("Select the case state"); ?>"
                                                onchange="getPatientDistrictDetails(this.value);" style="width:100%;">
                                                <?= $general->generateSelectOptions($provinceInfo, $patientProvince, '-- Select --'); ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">District</th>
                                        <td>
                                            <select class="form-control select2" name="patientDistrict"
                                                id="patientDistrict" title="<?= _htmlTranslate("Select the case district"); ?>" style="width:100%;">
                                                <?= $general->generateSelectOptions($provinceInfo, $patientProvince, '-- Select --'); ?>
                                            </select>
                                        </td>
                                        <th scope="row">Chiefdom</th>
                                        <td><input class="form-control" id="patientZone"
                                                value="<?= _escapeRequestValue($covid19Info['patient_zone']); ?>" name="patientZone"
                                                placeholder="<?= _htmlTranslate("Case chiefdom"); ?>" title="<?= _htmlTranslate("Enter the case chiefdom"); ?>"
                                                style="width:100%;"></td>

                                    </tr>
                                    <tr>
                                        <th scope="row">Village</th>
                                        <td><input class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['patient_city']); ?>" id="patientCity"
                                                name="patientCity" placeholder="<?= _htmlTranslate("Case village"); ?>"
                                                title="<?= _htmlTranslate("Enter the case village"); ?>" style="width:100%;"></td>
                                        <th scope="row">Nationality</th>
                                        <td>
                                            <select name="patientNationality" id="patientNationality"
                                                class="form-control" title="<?= _htmlTranslate("Select nationality"); ?>"
                                                style="width:100%">
                                                <?= $general->generateSelectOptions($nationalityList, $covid19Info['patient_nationality'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Passport Number</th>
                                        <td><input class="form-control" id="patientPassportNumber"
                                                name="patientPassportNumber"
                                                value="<?= _escapeRequestValue($covid19Info['patient_passport_number']); ?>"
                                                placeholder="<?= _htmlTranslate("Passport Number"); ?>" title="<?= _htmlTranslate("Enter Passport Number"); ?>"
                                                style="width:100%;"></td>
                                        <th scope="row"><label for="vaccinationStatus">Vaccination Status </label></th>
                                        <td>
                                            <select class="form-control" name="vaccinationStatus" id="vaccinationStatus"
                                                title="<?= _htmlTranslate("Select the vaccination status"); ?>"
                                                onchange="vaccinationInfoShow();">
                                                <option value=''> -- Select -- </option>
                                                <option value='yes' <?php echo ($covid19Info['vaccination_status'] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                <option value='no' <?php echo ($covid19Info['vaccination_status'] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr class="vaccinationInfo" style="display:none;">
                                        <th scope="row"><label for="vaccinationDosage">Vaccination Dosage</label></th>
                                        <td>
                                            <select class="form-control" name="vaccinationDosage" id="vaccinationDosage"
                                                title="<?= _htmlTranslate("Select the vaccination dose"); ?>">
                                                <option value=''> -- Select -- </option>
                                                <option value='first' <?php echo ($covid19Info['vaccination_dosage'] == 'first') ? "selected='selected'" : ""; ?>> First </option>
                                                <option value='second' <?php echo ($covid19Info['vaccination_dosage'] == 'second') ? "selected='selected'" : ""; ?>> Second </option>
                                            </select>
                                        </td>
                                        <th scope="row"><label for="vaccinationType">Vaccination Type </label></th>
                                        <td>
                                            <select class="form-control" name="vaccinationType" id="vaccinationType"
                                                title="<?= _htmlTranslate("Select the type of vaccination"); ?>"
                                                onchange="addNewVaccinationType();">
                                                <option value=''> -- Select -- </option>
                                                <option value='johnson & johnson' <?php echo ($covid19Info['vaccination_type'] == 'johnson & johnson') ? "selected='selected'" : ""; ?>> JOHNSON & JOHNSON </option>
                                                <option value='astrazeneca' <?php echo ($covid19Info['vaccination_type'] == 'astrazeneca') ? "selected='selected'" : ""; ?>> ASTRAZENECA </option>
                                                <option value='sinopham' <?php echo ($covid19Info['vaccination_type'] == 'sinopham') ? "selected='selected'" : ""; ?>> SINOPHAM </option>
                                                <option value='pfizer' <?php echo ($covid19Info['vaccination_type'] == 'pfizer') ? "selected='selected'" : ""; ?>> PFIZER </option>
                                                <option value='other' <?php echo ($covid19Info['vaccination_type'] == 'other') ? "selected='selected'" : ""; ?>> OTHERS </option>
                                            </select>
                                            <input type="text" class="form-control vaccinationTypeOther"
                                                name="vaccinationTypeOther" id="vaccinationTypeOther"
                                                value="<?= _escapeRequestValue($covid19Info['vaccination_type_other']); ?>"
                                                placeholder="<?= _htmlTranslate("Type of vaccination"); ?>"
                                                title="<?= _htmlTranslate("Enter the type of vaccination"); ?>"
                                                style="margin-top:4px;display:none;" />
                                    </tr>
                                </table>

                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">SPECIMEN INFORMATION</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true">

                                    <tr>
                                        <td colspan=4>
                                            <ul>
                                                <li>All specimens collected should be regarded as potentially infectious
                                                    and you <u>MUST CONTACT</u> the reference laboratory before sending
                                                    samples.</li>
                                                <li>All samples must be sent in accordance with category B transport
                                                    requirements.</li>
                                            </ul>

                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Type of Test Request</th>
                                        <td>
                                            <select name="testTypeRequested" id="testTypeRequested" class="form-control"
                                                title="<?= _htmlTranslate("Select type of test request"); ?>" style="width:100%">
                                                <option value="">-- Select --</option>
                                                <option value="Real Time RT-PCR" <?php echo (isset($covid19Info['type_of_test_requested']) && $covid19Info['type_of_test_requested'] == 'Real Time RT-PCR') ? "selected='selected'" : ""; ?>>Real Time RT-PCR</option>
                                                <option value="RDT-Antibody" <?php echo (isset($covid19Info['type_of_test_requested']) && $covid19Info['type_of_test_requested'] == 'RDT-Antibody') ? "selected='selected'" : ""; ?>>RDT-Antibody</option>
                                                <option value="RDT-Antigen" <?php echo (isset($covid19Info['type_of_test_requested']) && $covid19Info['type_of_test_requested'] == 'RDT-Antigen') ? "selected='selected'" : ""; ?>>RDT-Antigen</option>
                                                <option value="ELISA" <?php echo (isset($covid19Info['type_of_test_requested']) && $covid19Info['type_of_test_requested'] == 'ELISA') ? "selected='selected'" : ""; ?>>ELISA</option>
                                            </select>
                                        </td>
                                        <th scope="row">Reason for Test Request <span class="mandatory">*</span></th>
                                        <td>
                                            <select name="reasonForCovid19Test" id="reasonForCovid19Test"
                                                class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>"
                                                style="width:100%">
                                                <option value="">-- Select --</option>
                                                <?php echo $general->generateSelectOptions($covid19ReasonsForTesting, $covid19Info['reason_for_covid19_test']); ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important">Sample Collection Date <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control isRequired" type="text"
                                                name="sampleCollectionDate" id="sampleCollectionDate"
                                                placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>"
                                                value="<?= _escapeRequestValue($covid19Info['sample_collection_date']); ?>"
                                                onchange="checkCollectionDate(this.value);" />
                                            <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                        </td>
                                        <th scope="row" style="width:15% !important">Sample Dispatched On <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control dateTime isRequired" type="text"
                                                name="sampleDispatchedDate" id="sampleDispatchedDate"
                                                placeholder="<?= _htmlTranslate("Sample Dispatched On"); ?>"
                                                value="<?php echo date('d-M-Y H:i:s', strtotime((string) $covid19Info['sample_dispatched_datetime'])); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Specimen Type <span class="mandatory">*</span></th>
                                        <td>
                                            <select name="specimenType" id="specimenType"
                                                class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>"
                                                style="width:100%">
                                                <option value="">-- Select --</option>
                                                <?php echo $general->generateSelectOptions($specimenTypeResult, $covid19Info['specimen_type']); ?>
                                            </select>
                                        </td>
                                        <th scope="row"></th>
                                        <td></td>

                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="testNumber">Number of Times Tested”</label></th>
                                        <td>
                                            <select class="form-control" name="testNumber" id="testNumber"
                                                title="Prélévement" style="width:100%;">
                                                <option value="">--Select--</option>
                                                <?php foreach (range(1, 5) as $element) {
                                                    $selected = "";
                                                    if ($element == $covid19Info['test_number']) {
                                                        $selected = "selected='selected'";
                                                    }
                                                    echo '<option value="' . $element . '" ' . $selected . '>' . $element . '</option>';
                                                } ?>
                                            </select>
                                        </td>

                                    </tr>
                                </table>
                            </div>
                        </div>
                        <?php if (_isAllowed('/covid-19/results/covid-19-update-result.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                            <?php //if (false) {
                                ?>
                            <div class="box box-primary">
                                <div class="box-body">
                                    <div class="box-header with-border">
                                        <h3 class="box-title">Reserved for Laboratory Use </h3>
                                    </div>
                                    <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                        <tr>
                                            <th scope="row"><label for="">Sample Received Date </label></th>
                                            <td>
                                                <input type="text" class="form-control" id="sampleReceivedDate"
                                                    name="sampleReceivedDate"
                                                    placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                    title="<?= _htmlTranslate("Enter sample receipt date"); ?>"
                                                    value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['sample_received_at_lab_datetime']) ?>"
                                                    onchange="" style="width:100%;" />
                                            </td>
                                            <td class="lab-show"><label for="labId">Testing Laboratory </label> </td>
                                            <td class="lab-show">
                                                <select name="labId" id="labId" class="form-control"
                                                    title="<?= _htmlTranslate("Select the testing laboratory"); ?>" style="width:100%;"
                                                    onchange="getTestingPoints();">
                                                    <?= $general->generateSelectOptions($testingLabs, $covid19Info['lab_id'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td><label for="specimenQuality">Specimen Quality</label></td>
                                            <td>
                                                <select class="form-control" id="specimenQuality" name="specimenQuality"
                                                    title="<?= _htmlTranslate("Enter the specimen quality"); ?>">
                                                    <option value="">--Select--</option>
                                                    <option value="good" <?php echo (isset($covid19Info['sample_condition']) && $covid19Info['sample_condition'] == 'good') ? "selected='selected'" : ""; ?>>Good</option>
                                                    <option value="poor" <?php echo (isset($covid19Info['sample_condition']) && $covid19Info['sample_condition'] == 'poor') ? "selected='selected'" : ""; ?>>Poor</option>
                                                </select>
                                            </td>
                                            <th scope="row"><label for="labTechnician">Lab Technician </label></th>
                                            <td>
                                                <select name="labTechnician" id="labTechnician" class="form-control"
                                                    title="<?= _htmlTranslate("Select a Lab Technician"); ?>" style="width:100%;">
                                                    <option value="">--Select--</option>
                                                    <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['lab_technician'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="testingPointField" style="display:none;"><label
                                                    for="">Testing Point </label></th>
                                            <td class="testingPointField" style="display:none;">
                                                <select name="testingPoint" id="testingPoint" class="form-control"
                                                    title="<?= _htmlTranslate("Select a Testing Point"); ?>" style="width:100%;">
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Is Sample Rejected?</th>
                                            <td>
                                                <select class="form-control result-focus" name="isSampleRejected"
                                                    id="isSampleRejected">
                                                    <option value=''> -- Select -- </option>
                                                    <option value="yes" <?php echo ($covid19Info['is_sample_rejected'] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                    <option value="no" <?php echo ($covid19Info['is_sample_rejected'] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                                </select>
                                            </td>

                                            <th scope="row" class="show-rejection" style="display:none;">Reason for
                                                Rejection</th>
                                            <td class="show-rejection" style="display:none;">
                                                <select class="form-control" name="sampleRejectionReason"
                                                    id="sampleRejectionReason"
                                                    title="<?= _htmlTranslate("Select the Reason for Rejection"); ?>"
                                                    onchange="checkRejectionReason();">
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($rejectionTypeResult as $type) { ?>
                                                        <optgroup
                                                            label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                            <?php
                                                            foreach ($rejectionResult as $reject) {
                                                                if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                                    <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($covid19Info['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>>
                                                                        <?= $reject['rejection_reason_name']; ?></option>
                                                                <?php }
                                                            } ?>
                                                        </optgroup>
                                                    <?php }
                                                    if ($covid19Info['reason_for_sample_rejection'] == 9999) {
                                                        echo '<option value="9999" selected="selected">Unspecified</option>';
                                                    } ?>
                                                    <option value="other">Other (Please Specify) </option>
                                                </select>
                                                <input type="text" class="form-control newRejectionReason"
                                                    name="newRejectionReason" id="newRejectionReason"
                                                    placeholder="<?= _htmlTranslate("Rejection Reason"); ?>" title="<?= _htmlTranslate("Enter rejection reason"); ?>"
                                                    style="width:100%;display:none;margin-top:2px;">

                                            </td>
                                        </tr>
                                        <tr class="show-rejection" style="display:none;">
                                            <th class="labels">Recommended Corrective Action</th>
                                            <td><select name="correctiveAction" id="correctiveAction" class="form-control"
                                                    title="<?= _htmlTranslate("Select the recommended corrective action"); ?>">
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($correctiveActions as $action) { ?>
                                                        <option
                                                            value="<?= _escapeRequestValue($action['recommended_corrective_action_id']); ?>"
                                                            <?php echo ($covid19Info['recommended_corrective_action'] == $action['recommended_corrective_action_id']) ? 'selected="selected"' : ''; ?>>
                                                            <?= $action['recommended_corrective_action_name']; ?></option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                            <th scope="row">Rejection Date<span class="mandatory">*</span></th>
                                            <td><input
                                                    value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['rejection_on']); ?>"
                                                    class="form-control date rejection-date" type="text"
                                                    name="rejectionDate" id="rejectionDate"
                                                    placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>"
                                                    title="<?= _htmlTranslate("Select the Rejection Date"); ?>" /></td>

                                        </tr>
                                        <tr>
                                            <td colspan="4">
                                                <table aria-describedby="table" class="table table-bordered table-striped"
                                                    aria-hidden="true" id="testNameTable">
                                                    <thead>
                                                        <tr>
                                                            <th scope="row" class="text-center">Test No.</th>
                                                            <th scope="row" class="text-center">Test Method</th>
                                                            <th scope="row" class="text-center">Date of Testing</th>
                                                            <th scope="row" class="text-center">Test Platform/Instrument
                                                            </th>
                                                            <th scope="row" class="text-center kitlabels"
                                                                style="display: none;">Kit Lot No</th>
                                                            <th scope="row" class="text-center kitlabels"
                                                                style="display: none;">Expiry Date</th>
                                                            <th scope="row" class="text-center">Test Result</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="testKitNameTable">
                                                        <?php $span = 4;
                                                        if (!empty($covid19TestInfo)) {
                                                            $kitShow = false;
                                                            foreach ($covid19TestInfo as $indexKey => $rows) { ?>
                                                                <tr>
                                                                    <td class="text-center"><?= ($indexKey + 1); ?><input
                                                                            type="hidden" name="testId[]"
                                                                            value="<?php echo base64_encode((string) $rows['test_id']); ?>">
                                                                    </td>
                                                                    <td>
                                                                        <?php
                                                                        $value = '';
                                                                        if (!in_array($rows['test_name'], ['Real Time RT-PCR', 'RDT-Antibody', 'RDT-Antigen', 'ELISA', 'other'])) {
                                                                            $value = 'value="' . $rows['test_name'] . '"';
                                                                            $show = "block";
                                                                        } else {
                                                                            $show = "none";
                                                                        } ?>
                                                                        <select
                                                                            onchange="testMethodChanged(this.value,<?= (int) ($indexKey + 1); ?>)"
                                                                            class="form-control test-name-table-input"
                                                                            id="testName<?= ($indexKey + 1); ?>" name="testName[]"
                                                                            title="<?= _htmlTranslate("Enter the name of the Testkit (or) Test Method used"); ?>">
                                                                            <option value="">--Select--</option>
                                                                            <option value="Real Time RT-PCR" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'Real Time RT-PCR') ? "selected='selected'" : ""; ?>>Real Time RT-PCR
                                                                            </option>
                                                                            <option value="RDT-Antibody" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'RDT-Antibody') ? "selected='selected'" : ""; ?>>RDT-Antibody</option>
                                                                            <option value="RDT-Antigen" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'RDT-Antigen') ? "selected='selected'" : ""; ?>>RDT-Antigen</option>
                                                                            <option value="ELISA" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'ELISA') ? "selected='selected'" : ""; ?>>ELISA</option>
                                                                            <option value="other" <?php echo (isset($show) && $show === 'block') ? "selected='selected'" : ""; ?>>
                                                                                Others</option>
                                                                        </select>
                                                                        <input <?php echo $value; ?> type="text"
                                                                            name="testNameOther[]"
                                                                            id="testNameOther<?= ($indexKey + 1); ?>"
                                                                            class="form-control testNameOther<?= ($indexKey + 1); ?>"
                                                                            title="<?= _htmlTranslate("Enter the name of the Testkit (or) Test Method used"); ?>"
                                                                            placeholder="<?= _htmlTranslate("Enter Test Method used"); ?>"
                                                                            style="display: <?php echo $show; ?>;margin-top: 10px;" />
                                                                    </td>
                                                                    <td><input type="text"
                                                                            value="<?php echo DateUtility::humanReadableDateFormat($rows['sample_tested_datetime']); ?>"
                                                                            name="testDate[]" id="testDate<?= ($indexKey + 1); ?>"
                                                                            class="form-control test-name-table-input date"
                                                                            placeholder="<?= _htmlTranslate("Tested on"); ?>"
                                                                            title="<?= sprintf(_htmlTranslate("Enter the test date for row %d"), $indexKey + 1); ?>" />
                                                                    </td>
                                                                    <td>
                                                                        <select name="testingPlatform[]"
                                                                            id="testingPlatform<?= ($indexKey + 1); ?>"
                                                                            class="form-control result-optional test-name-table-input"
                                                                            title="<?= sprintf(_htmlTranslate("Select the testing platform for row %d"), $indexKey + 1); ?>">
                                                                            <?php $display = "display:none;";
                                                                            if ((str_contains((string) $rows['test_name'], 'RDT'))) {
                                                                                $display = "";
                                                                                $span = 6;
                                                                                $kitShow = true; ?>
                                                                                <option value="">--Select--</option>
                                                                                <option value="Abbott Panbio™ COVID-19 Ag Test" <?php echo (isset($rows['testing_platform']) && $rows['testing_platform'] == 'Abbott Panbio™ COVID-19 Ag Test') ? "selected='selected'" : ""; ?>>Abbott
                                                                                    Panbio™ COVID-19 Ag Test</option>
                                                                                <option value="STANDARD™ Q COVID-19 Ag Test" <?php echo (isset($rows['testing_platform']) && $rows['testing_platform'] == 'STANDARD™ Q COVID-19 Ag Test') ? "selected='selected'" : ""; ?>>STANDARD™ Q
                                                                                    COVID-19 Ag Test</option>
                                                                                <option value="LumiraDx ™ SARS-CoV-2 Ag Test" <?php echo (isset($rows['testing_platform']) && $rows['testing_platform'] == 'LumiraDx ™ SARS-CoV-2 Ag Test') ? "selected='selected'" : ""; ?>>LumiraDx ™
                                                                                    SARS-CoV-2 Ag Test</option>
                                                                                <option value="Sure Status® COVID-19 Antigen Card Test"
                                                                                    <?php echo (isset($rows['testing_platform']) && $rows['testing_platform'] == 'Sure Status® COVID-19 Antigen Card Test') ? "selected='selected'" : ""; ?>>Sure Status® COVID-19 Antigen Card Test</option>
                                                                                <option value="other" <?php echo (isset($show) && $show === 'block') ? "selected='selected'" : ""; ?>>
                                                                                    Others</option>
                                                                            <?php } else { ?>
                                                                                <?= $general->generateSelectOptions($testPlatformList, $rows['testing_platform'] . '##' . $rows['instrument_id'], '-- Select --');
                                                                            } ?>
                                                                        </select>
                                                                    </td>
                                                                    <td class="kitlabels" style="display: none;"><input type="text"
                                                                            value="<?= _escapeRequestValue($rows['kit_lot_no']); ?>"
                                                                            name="lotNo[]" id="lotNo<?= ($indexKey + 1); ?>"
                                                                            class="form-control kit-fields<?= ($indexKey + 1); ?>"
                                                                            placeholder="<?= _htmlTranslate("Kit lot no"); ?>"
                                                                            title="<?= _htmlTranslate("Enter the kit lot no. for row 1"); ?>"
                                                                            style="<?php echo $display; ?>" /></td>
                                                                    <td class="kitlabels" style="display: none;"><input type="text"
                                                                            value="<?php echo DateUtility::humanReadableDateFormat($rows['kit_expiry_date']); ?>"
                                                                            name="expDate[]" id="expDate<?= ($indexKey + 1); ?>"
                                                                            class="form-control expDate kit-fields<?= ($indexKey + 1); ?>"
                                                                            placeholder="<?= _htmlTranslate("Expiry date"); ?>"
                                                                            title="<?= _htmlTranslate("Enter the expiry date for row 1"); ?>"
                                                                            style="<?php echo $display; ?>" /></td>
                                                                    <td><select
                                                                            class="form-control test-result test-name-table-input result-focus"
                                                                            name="testResult[]"
                                                                            id="testResult<?= ($indexKey + 1); ?>"
                                                                            title="<?= sprintf(_htmlTranslate("Select the result for row %d"), $indexKey + 1); ?>">
                                                                            <option value=''> -- Select -- </option>
                                                                            <?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?>
                                                                                <option value="<?= _escapeRequestValue($c19ResultKey); ?>" <?php echo ($rows['result'] == $c19ResultKey) ? "selected='selected'" : ""; ?>>
                                                                                    <?php echo $c19ResultValue; ?> </option>
                                                                            <?php } ?>
                                                                        </select>
                                                                    </td>
                                                                    <td
                                                                        style="vertical-align:middle;text-align: center;width:100px;">
                                                                        <a class="btn btn-xs btn-primary test-name-table"
                                                                            href="javascript:void(0);" onclick="addTestRow();"><em
                                                                                class="fa-solid fa-plus"></em></a>&nbsp;
                                                                        <a class="btn btn-xs btn-default test-name-table"
                                                                            href="javascript:void(0);"
                                                                            onclick="removeTestRow(this.parentNode.parentNode);deleteRow('<?php echo base64_encode((string) $rows['test_id']); ?>');"><em
                                                                                class="fa-solid fa-minus"></em></a>
                                                                    </td>
                                                                </tr>
                                                            <?php }
                                                        } ?>
                                                    </tbody>
                                                    <!-- < ?php if (_isAllowed("record-final-result.php")) { ?>
                                                    < ?php }?> -->
                                                    <tfoot>
                                                        <tr>
                                                            <th scope="row" colspan="<?php echo $span; ?>"
                                                                class="text-right final-result-row">Final Result</th>
                                                            <td>
                                                                <select class="form-control result-focus" name="result"
                                                                    id="result">
                                                                    <option value=''> -- Select -- </option>
                                                                    <?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?>
                                                                        <option value="<?= _escapeRequestValue($c19ResultKey); ?>" <?php echo ($covid19Info['result'] == $c19ResultKey) ? "selected='selected'" : ""; ?>>
                                                                            <?php echo $c19ResultValue; ?> </option>
                                                                    <?php } ?>
                                                                </select>
                                                            </td>
                                                        </tr>
                                                    </tfoot>
                                                </table>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Reviewed By</th>
                                            <td>
                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['result_reviewed_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <th scope="row">Reviewed On</th>
                                            <td><input type="text"
                                                    value="<?= _escapeRequestValue($covid19Info['result_reviewed_datetime']); ?>"
                                                    name="reviewedOn" id="reviewedOn"
                                                    class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>"
                                                    title="<?= _htmlTranslate("Enter the Reviewed on"); ?>" /></td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Tested By</th>
                                            <td>
                                                <select name="testedBy" id="testedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate("Select approved by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['tested_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <th scope="row" class="change-reason" style="display: none;">Reason for Changing
                                                <span class="mandatory">*</span></th>
                                            <td class="change-reason" style="display: none;"><textarea
                                                    name="reasonForChanging" id="reasonForChanging" class="form-control"
                                                    placeholder="<?= _htmlTranslate("Enter the reason for changing"); ?>"
                                                    title="<?= _htmlTranslate("Enter the reason for changing"); ?>"></textarea></td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Is Result Authorized ?</th>
                                            <td>
                                                <select name="isResultAuthorized" id="isResultAuthorized"
                                                    class="disabled-field form-control" title="Is Result authorized ?"
                                                    style="width:100%">
                                                    <option value="">-- Select --</option>
                                                    <option value='yes' <?php echo ($covid19Info['is_result_authorised'] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                    <option value='no' <?php echo ($covid19Info['is_result_authorised'] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                                </select>
                                            </td>
                                            <?php
                                            $disabled = (isset($covid19Info['is_result_authorised']) && $covid19Info['is_result_authorised'] == 'no') ? "disabled" : ""; ?>
                                            <th scope="row">Authorized By</th>
                                            <td>
                                                <select name="authorizedBy" <?php echo $disabled; ?> id="authorizedBy"
                                                    class="disabled-field form-control" title="<?= _htmlTranslate("Select authorized by"); ?>"
                                                    style="width: 100%;">
                                                    <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['authorized_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Authorized on</th>
                                            <td><input type="text" <?php echo $disabled; ?>
                                                    value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['authorized_on']); ?>"
                                                    name="authorizedOn" id="authorizedOn"
                                                    class="disabled-field form-control date" placeholder="<?= _htmlTranslate("Authorized on"); ?>"
                                                    title="<?= _htmlTranslate("Select the Authorized On"); ?>" /></td>
                                            <th scope="row"></th>
                                            <td></td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        <?php } ?>

                    </div>
                    <!-- /.box-body -->
                    <div class="box-footer">
                        <?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
                            <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat"
                                value="<?php echo (isset($sFormat) && $sFormat != '') ? $sFormat : ''; ?>" />
                            <input type="hidden" name="sampleCodeKey" id="sampleCodeKey"
                                value="<?php echo (isset($sKey) && $sKey != '') ? $sKey : ''; ?>" />
                        <?php } ?>
                        <a class="btn btn-primary" href="javascript:void(0);"
                            onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
                        <input type="hidden" name="revised" id="revised" value="no" />
                        <input type="hidden" name="formId" id="formId" value="7" />
                        <input type="hidden" name="deletedRow" id="deletedRow" value="" />
                        <input type="hidden" name="covid19SampleId" id="covid19SampleId"
                            value="<?= _escapeRequestValue($covid19Info['covid19_id']); ?>" />
                        <input type="hidden" name="sampleCodeCol" id="sampleCodeCol"
                            value="<?= _escapeRequestValue($arr['sample_code']); ?>" />
                        <?php // This form has no "Encrypt PII" list: an encrypted patient stays encrypted. ?>
                        <input type="hidden" name="encryptPII" value="<?= ($covid19Info['is_encrypted'] ?? '') === 'yes' ? 'yes' : 'no'; ?>" />
                        <input type="hidden" name="oldStatus" id="oldStatus"
                            value="<?= _escapeRequestValue($covid19Info['result_status']); ?>" />
                        <input type="hidden" name="provinceCode" id="provinceCode" />
                        <input type="hidden" name="provinceId" id="provinceId" />
                        <a href="/covid-19/requests/covid-19-requests.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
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
    changeProvince = true;
    changeFacility = true;
    provinceName = true;
    facilityName = true;
    machineName = true;
    let testCounter = <?php echo (empty($covid19TestInfo)) ? (0) : count($covid19TestInfo); ?>;
    deletedRow = [];

    function getfacilityDetails(obj) {
        $.blockUI();
        var cName = $("#facilityId").val();
        var pName = $("#province").val();
        if (pName != '' && provinceName && facilityName) {
            facilityName = false;
        }
        if (String(pName ?? '').trim() != '') {
            //if (provinceName) {
            $.post("/internal/site-options", {
                pName: pName,
                testType: 'covid19'
            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#facilityId").html(details[0]);
                        $("#district").html(details[1]);
                        //$("#clinicianName").val(details[2]);
                    }
                });
            //}
        } else if (pName == '') {
            provinceName = true;
            facilityName = true;
            $("#province").html("<?php echo _jsStringEscape($province); ?>");
            $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
            $("#facilityId").mentat("val", "");
            $("#district").html("<option value=''> -- Select -- </option>");
        }
        $.unblockUI();
    }

    function setPatientDetails(pDetails) {
        patientArray = JSON.parse(pDetails);

        $("#patientProvince").val(patientArray['geo_name']).trigger('change');
        $("#firstName").val(patientArray['firstname']);
        $("#lastName").val(patientArray['lastname']);
        $("#patientPhoneNumber").val(patientArray['patient_phone_number']);
        $("#patientGender").val(patientArray['gender']);
        $("#patientAge").val(patientArray['age']);
        $("#dob").val(patientArray['dob']);
        $("#patientId").val(patientArray['patient_id']);
        $("#patientPassportNumber").val(patientArray['patient_passport_number']);
        $("#patientAddress").text(patientArray['patient_address']);
        $("#patientNationality").val(patientArray['patient_nationality']).trigger('change');
        $("#patientDistrict").val(patientArray['patient_district']).trigger('change');
        $("#patientCity").val(patientArray['patient_city']);
        $("#patientZone").val(patientArray['patient_zone']);
        $("#externalSampleCode").val(patientArray['external_sample_code']);
        setTimeout(function () {
            $("#patientDistrict").val(patientArray['patient_district']).trigger('change');
        }, 3000);
    }

    function getPatientDistrictDetails(val) {

        $.blockUI();
        var pName = val;
        if (String(pName ?? '').trim() != '') {
            $.post("/internal/site-options", {
                pName: pName,
                requestType: 'patient',
                dName: '<?php echo _jsStringEscape($covid19Info['patient_district']); ?>',
                testType: 'covid19'

            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#patientDistrict").html(details[1]);
                    }
                });
        } else if (pName == '') {
            $("#province").html("<?php echo _jsStringEscape($province); ?>");
            $("#patientDistrict").html("<option value=''> -- Select -- </option>");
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
                testType: 'covid19'
            },
                function (data) {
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
        //check facility name
        var cName = $("#facilityId").val();
        var pName = $("#province").val();
        if (cName != '' && provinceName && facilityName) {
            provinceName = false;
        }
        if (cName != '' && facilityName) {
            $.post("/internal/site-options", {
                cName: cName,
                testType: 'covid19'
            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#province").html(details[0]);
                        $("#district").html(details[1]);
                        $("#clinicianName").val(details[2]);
                    }
                });
        } else if (pName == '' && cName == '') {
            provinceName = true;
            facilityName = true;
            $("#province").html("<?php echo _jsStringEscape($province); ?>");
            $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
        }
        $.unblockUI();
    }

    function validateNow() {
        if ($('#isResultAuthorized').val() == "no" || $('#isResultAuthorized').val() == '') {
            $('#authorizedBy,#authorizedOn').removeClass('isRequired');
        }
        $("#provinceCode").val($("#province").find(":selected").attr("data-code"));
        $("#provinceId").val($("#province").find(":selected").attr("data-province-id"));

        flag = deforayValidator.init({
            formId: 'editCovid19RequestForm'
        });
        if (flag) {
            document.getElementById('editCovid19RequestForm').submit();
        }
    }

    function getTestingPoints() {
        var labId = $("#labId").val();
        // The last lab's points are not this lab's
        $("#testingPoint").html('');
        var savedLab = '<?php echo _jsStringEscape((string) ($covid19Info['lab_id'] ?? '')); ?>';
        var savedPoint = '<?php echo _jsStringEscape((string) _plainText($covid19Info['testing_point'] ?? '')); ?>';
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
                    if (request !== window.testingPointRequest || $("#labId").val() != labId) {
                        return;
                    }
                    if (data != "") {
                        $(".testingPointField").show();
                        $("#testingPoint").html(data);
                    } else {
                        $(".testingPointField").hide();
                        $("#testingPoint").html('');
                    }
                });
        }
    }

    function addNewVaccinationType() {
        var vaccinationType = $("#vaccinationType").val();
        if (vaccinationType == 'other') {
            $(".vaccinationTypeOther").show();
            $("#vaccinationTypeOther").addClass("isRequired");
            $("#vaccinationTypeOther").focus();
        } else {
            $(".vaccinationTypeOther").hide();
            $("#vaccinationTypeOther").removeClass("isRequired");
            $('#vaccinationTypeOther').val("");
        }
    }

    function vaccinationInfoShow() {
        status = $("#vaccinationStatus").val();
        if (status == "yes") {
            $('.vaccinationInfo').show();
        } else {
            $('.vaccinationInfo').hide();
            $("#vaccinationTypeOther").val("");
            $("#vaccinationType").val("");
            $("#vaccinationDosage").val("");
        }
    }

    $(document).ready(function () {
        addNewVaccinationType();
        vaccinationInfoShow();
        $("#labId,#facilityId,#sampleCollectionDate").on('change', function () {
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleDispatchedDate").val() == "") {
                //$('#sampleDispatchedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleReceivedDate").val() == "") {
                // $('#sampleReceivedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }

            if ($("#labId").val() != "") {
                $.post("/internal/sample-types", {
                    facilityId: $('#labId').val(),
                    testType: 'covid19',
                    sampleId: '<?php echo _jsStringEscape($covid19Info['specimen_type']); ?>'
                },
                    function (data) {
                        if (data != "") {
                            $("#specimenType").html(data);
                        }
                    });
            }
        });

        $("#labId,#facilityId,#sampleCollectionDate").trigger('change');




        $('.expDate').datepicker({
            changeMonth: true,
            changeYear: true,
            onSelect: function () {
                $(this).change();
            },
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            timeFormat: "HH:mm",
            // minDate: "Today",
            yearRange: <?= (date('Y') - 100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });
        $(".select2").mentat();
        $(".select2").mentat({
            tags: true
        });
        $('#labId').mentat({
            width: '100%',
            placeholder: "Select Testing Lab"
        });
        $('#reviewedBy').mentat({
            width: '100%',
            placeholder: "Select Reviewed By"
        });
        if (testCounter == 0) {
            addTestRow();
        }
        $('#patientNationality').mentat({
            placeholder: "Select Nationality"
        });

        $('#patientProvince').mentat({
            placeholder: "Select Case Region"
        });

        $('#facilityId').mentat({
            placeholder: "Select Clinic/Health Center"
        });

        $('#labTechnician').mentat({
            placeholder: "Select Lab Technician"
        });
        $('#authorizedBy').mentat({
            width: '100%',
            placeholder: "Select Authorized By"
        });
        getfacilityProvinceDetails($("#facilityId").val());
        getTestingPoints();

        $('#isResultAuthorized').change(function (e) {
            checkIsResultAuthorized();
        });

        $('#sourceOfAlertPOE').change(function (e) {
            if (this.value == 'others') {
                $('.show-alert-poe').show();
                $('#alertPoeOthers').addClass('isRequired');
            } else {
                $('.show-alert-poe').hide();
                $('#alertPoeOthers').removeClass('isRequired');
            }
        });

        $('#result, .test-result').change(function (e) {
            if (this.value == 'positive') {
                $('.other-diseases').hide();
                $('#otherDiseases').removeClass('isRequired');
            } else {
                $('.other-diseases').show();
                $('#otherDiseases').addClass('isRequired');
            }
        });

        checkIsResultAuthorized();
        <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).on('change', '.test-result, #result', function (e) {
                checkPostive();
            });
            checkPostive();
        <?php } ?>
        getPatientDistrictDetails('<?php echo _jsStringEscape($covid19Info['patient_province']); ?>');

        <?php if ($kitShow) { ?>
            $('.kitlabels').show();
        <?php } ?>

    });



    function addTestRow() {
        testCounter++;
        let rowString = `<tr>
                    <td class="text-center">${testCounter}</td>
                    <td>
                    <select onchange="testMethodChanged(this.value,${testCounter})" class="form-control test-name-table-input" id="testName${testCounter}" name="testName[]" title="<?= _jsTranslate("Enter the name of the Testkit (or) Test Method used"); ?>">
                    <option value="">-- Select --</option>
                    <option value="Real Time RT-PCR">Real Time RT-PCR</option>
                    <option value="RDT-Antibody">RDT-Antibody</option>
                    <option value="RDT-Antigen">RDT-Antigen</option>
                    <option value="GeneXpert">GeneXpert</option>
                    <option value="ELISA">ELISA</option>
                    <option value="other">Others</option>
                </select>
                <input type="text" name="testNameOther[]" id="testNameOther${testCounter}" class="form-control testNameOther${testCounter}" title="<?= _jsTranslate("Enter the name of the Testkit (or) Test Method used"); ?>" placeholder="<?= _jsTranslate("Test kit or test method used"); ?>" style="display: none;margin-top: 10px;" />
            </td>
            <td><input type="text" name="testDate[]" id="testDate${testCounter}" class="form-control test-name-table-input dateTime" placeholder="<?= _jsTranslate("Tested on"); ?>" title="<?= _jsTranslate("Enter the test date for row"); ?> ${testCounter}" /></td>
            <td><select name="testingPlatform[]" id="testingPlatform${testCounter}" class="form-control test-name-table-input" title="<?= _jsTranslate("Select the testing platform for row"); ?> ${testCounter}"><?= _jsStringEscape($general->generateSelectOptions($testPlatformList, null, '-- Select --')); ?></select></td>
            <td class="kitlabels" style="display: none;"><input type="text" name="lotNo[]" id="lotNo${testCounter}" class="form-control kit-fields${testCounter}" placeholder="<?= _jsTranslate("Kit lot no"); ?>" title="<?= _jsTranslate("Enter the kit lot number for row"); ?> ${testCounter}" style="display:none;"/></td>
            <td class="kitlabels" style="display: none;"><input type="text" name="expDate[]" id="expDate${testCounter}" class="form-control expDate kit-fields${testCounter}" placeholder="<?= _jsTranslate("Expiry date"); ?>" title="<?= _jsTranslate("Enter the expiry date for row"); ?> ${testCounter}" style="display:none;"/></td>
            <td>
                <select class="form-control test-result test-name-table-input" name="testResult[]" id="testResult${testCounter}" title="<?= _jsTranslate("Select the result"); ?>"><?= _jsStringEscape($general->generateSelectOptions($covid19Results, null, '-- Select --')); ?></select>
            </td>
            <td style="vertical-align:middle;text-align: center;width:100px;">
                <a class="btn btn-xs btn-primary test-name-table" href="javascript:void(0);" onclick="addTestRow(this);"><em class="fa-solid fa-plus"></em></a>&nbsp;
                <a class="btn btn-xs btn-default test-name-table" href="javascript:void(0);" onclick="removeTestRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>
            </td>
        </tr>`;

        $("#testKitNameTable").append(rowString);





        $('.expDate').datepicker({
            changeMonth: true,
            changeYear: true,
            onSelect: function () {
                $(this).change();
            },
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            timeFormat: "HH:mm",
            // minDate: "Today",
            yearRange: <?= (date('Y') - 100); ?> + ":" + "<?= _jsStringEscape(date('Y')) ?>"
        }).click(function () {
            $('.ui-datepicker-calendar').show();
        });

        if ($('.kitlabels').is(':visible') == true) {
            $('.kitlabels').show();
        }
        <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).on('change', '.test-result, #result', function (e) {
                checkPostive();
            });
        <?php } ?>
    }

    function removeTestRow(el) {
        $(el).fadeOut("slow", function () {
            el.parentNode.removeChild(el);
            rl = document.getElementById("testKitNameTable").rows.length;
            if (rl == 0) {
                testCounter = 0;
                addTestRow();
            }
        });
    }

    function deleteRow(id) {
        deletedRow.push(id);
        $('#deletedRow').val(deletedRow);
    }
    <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>

        function checkPostive() {
            var itemLength = document.getElementsByName("testResult[]");
            for (i = 0; i < itemLength.length; i++) {

                if (itemLength[i].value == 'positive') {
                    $('#result,.disabled-field').val('');
                    $('#result,.disabled-field').prop('disabled', true);
                    $('#result,.disabled-field').addClass('disabled');
                    $('#result,.disabled-field').removeClass('isRequired');
                    return false;
                } else {
                    $('#result,.disabled-field').prop('disabled', false);
                    $('#result,.disabled-field').removeClass('disabled');
                    // $('#result,.disabled-field').addClass('isRequired');
                }
                if (itemLength[i].value != '') {
                    $('#labId').addClass('isRequired');
                }
            }
        }
    <?php } ?>

    function checkIsResultAuthorized() {
        if ($('#isResultAuthorized').val() == 'yes') {
            $('#authorizedBy,#authorizedOn').prop('disabled', false);
            $('#authorizedBy,#authorizedOn').removeClass('disabled');
            $('#authorizedBy,#authorizedOn').addClass('isRequired');
        } else if ($('#isResultAuthorized').val() == 'no') {
            $('#authorizedBy').val(null).trigger('change');
            $('#authorizedOn').val('');
            $('#authorizedBy,#authorizedOn').prop('disabled', true);
            $('#authorizedBy,#authorizedOn').addClass('disabled');
            $('#authorizedBy,#authorizedOn').removeClass('isRequired');
        }
        if ($('#isResultAuthorized').val() == '') {
            $('#authorizedBy').val(null).trigger('change');
            $('#authorizedOn').val('');
            $('#authorizedBy,#authorizedOn').prop('disabled', false);
            $('#authorizedBy,#authorizedOn').removeClass('disabled');
        }
    }

    function testMethodChanged(val, id) {
        var str = $("#testName" + id + " option:selected").text();
        var selected = $("#testingPlatform" + id + " option:selected").val();
        var show = true;

        if (~str.indexOf("RDT")) {
            let option = `<option value=''>-- Select --</option>
            <option value='Abbott Panbio™ COVID-19 Ag Test'>Abbott Panbio™ COVID-19 Ag Test</option>
            <option value='STANDARD™ Q COVID-19 Ag Test'>STANDARD™ Q COVID-19 Ag Test</option>
            <option value='LumiraDx ™ SARS-CoV-2 Ag Test'>LumiraDx ™ SARS-CoV-2 Ag Test</option>
            <option value='Sure Status® COVID-19 Antigen Card Test'>Sure Status® COVID-19 Antigen Card Test</option>`;
            $("#testingPlatform" + id).html(option);
            $('.kitlabels,.kit-fields' + id).show();
            $("#testingPlatform" + id).val(selected);
            $('.final-result-row').attr('colspan', 6);
            $('#expDate' + id + ', #lotNo' + id).show();
        } else {
            if ($('.kitlabels').is(':visible') == false) {
                $('.final-result-row').attr('colspan', 4);
            }
            $('.kit-label').text('Test Platform');
            $('#expDate' + id + ', #lotNo' + id).val('');
            $('#expDate' + id + ', #lotNo' + id).hide();
            $("#testingPlatform" + id).html("<?= _jsStringEscape($general->generateSelectOptions($testPlatformList, null, '-- Select --')); ?>");
        }
        if (val == 'other') {
            $('.testNameOther' + id).show();
        } else {
            $('.testNameOther' + id).hide();
        }
    }

    function checkRejectionReason() {
        var rejectionReason = $("#sampleRejectionReason").val();
        if (rejectionReason == "other") {
            $("#newRejectionReason").show();
            $("#newRejectionReason").addClass("isRequired");
        } else {
            $("#newRejectionReason").hide();
            $("#newRejectionReason").removeClass("isRequired");
            $('#newRejectionReason').val("");
        }
    }
</script>