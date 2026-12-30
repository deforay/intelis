<?php

// imported in covid-19-edit-request.php based on country in global config

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\Covid19Service;
use App\Utilities\DateUtility;



// Sanitized values from $request object

/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());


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
if ($general->isSTSInstance()) {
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
$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $covid19Info['facility_id'], '-- Select --');

?>


<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em>
            <?php echo _translate("COVID-19 VIRUS LABORATORY TEST REQUEST FORM"); ?></h1>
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
                                        <?php if ($general->isSTSInstance()) { ?>
                                            <td><label for="sampleCode">Sample ID </label> </td>
                                            <td colspan="5">
                                                <span id="sampleCodeInText"
                                                    style="width:30%;border-bottom:1px solid #333;"><?php echo $covid19Info[$sampleCode]; ?></span>
                                                <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode"
                                                    name="sampleCode" value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>" />
                                            </td>
                                        <?php } else { ?>
                                            <td><label for="sampleCode">Sample ID </label><span class="mandatory">*</span>
                                            </td>
                                            <td colspan="5">
                                                <input type="text" readonly value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>"
                                                    class="form-control isRequired" id="sampleCode" name="sampleCode"
                                                    placeholder="<?= _htmlTranslate("Sample ID"); ?>"
                                                    title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>"
                                                    style="width:30%;" onchange="" />
                                            </td>
                                        <?php } ?>
                                    </tr>
                                    <tr>
                                        <td><label for="province">Province </label><span class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control isRequired" name="province" id="province"
                                                title="<?= _htmlTranslate("Select province"); ?>" onchange="getfacilityDetails(this);"
                                                style="width:100%;">
                                                <?php echo $province; ?>
                                            </select>
                                        </td>
                                        <td><label for="district">District </label><span class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control isRequired" name="district" id="district"
                                                title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
                                                onchange="getfacilityDistrictwise(this);">
                                                <option value=""> -- Select -- </option>
                                            </select>
                                        </td>
                                        <td><label for="facilityId">Health Facility </label><span
                                                class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control isRequired " name="facilityId" id="facilityId"
                                                title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;"
                                                onchange="getfacilityProvinceDetails(this);">
                                                <?php echo $facility; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td><label for="supportPartner">Implementing Partner </label></td>
                                        <td>

                                            <select class="form-control" name="implementingPartner"
                                                id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>"
                                                style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <?php
                                                foreach ($implementingPartnerList as $implementingPartner) {
                                                    ?>
                                                    <option
                                                        value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>"
                                                        <?php echo ($covid19Info['implementing_partner'] == $implementingPartner['i_partner_id']) ? "selected='selected'" : ""; ?>>
                                                        <?= $implementingPartner['i_partner_name']; ?></option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td><label for="fundingSource">Funding Partner</label></td>
                                        <td>
                                            <select class="form-control" name="fundingSource" id="fundingSource"
                                                title="<?= _htmlTranslate("Select funding source"); ?>" style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <?php
                                                foreach ($fundingSourceList as $fundingSource) {
                                                    ?>
                                                    <option
                                                        value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>"
                                                        <?php echo ($covid19Info['funding_source'] == $fundingSource['funding_source_id']) ? "selected='selected'" : ""; ?>>
                                                        <?= $fundingSource['funding_source_name']; ?></option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <?php if ($general->isSTSInstance() && $_SESSION['accessType'] == 'collection-site') { ?>
                                            <!-- <tr> -->
                                            <td><label for="labId">Lab Name <span class="mandatory">*</span></label> </td>
                                            <td>
                                                <select name="labId" id="labId" class="form-control isRequired"
                                                    title="<?= _htmlTranslate("Select Testing Lab name"); ?>" style="width:100%;">
                                                    <?= $general->generateSelectOptions($testingLabs, $covid19Info['lab_id'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <!-- </tr> -->
                                        <?php } ?>
                                    </tr>
                                </table>

                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">PATIENT INFORMATION</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">

                                    <tr>
                                        <th scope="row" style="width:15% !important"><label for="firstName">First Name
                                                <span class="mandatory">*</span> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control isRequired" id="firstName"
                                                name="firstName" placeholder="<?= _htmlTranslate("First Name"); ?>"
                                                title="<?= _htmlTranslate("Enter the patient's first name"); ?>" style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_name']); ?>" />
                                        </td>
                                        <th scope="row" style="width:15% !important"><label for="lastName">Last name
                                            </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control " id="lastName" name="lastName"
                                                placeholder="<?= _htmlTranslate("Last name"); ?>" title="<?= _htmlTranslate("Enter patient last name"); ?>"
                                                style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_surname']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important"><label for="patientId">Patient ID
                                                <span class="mandatory">*</span> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control isRequired patientId" id="patientId"
                                                name="patientId" placeholder="<?= _htmlTranslate("Patient ID"); ?>"
                                                title="<?= _htmlTranslate("Enter Patient ID"); ?>" style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_id']); ?>" />
                                        </td>
                                        <th scope="row"><label for="dob">Date of Birth <span class="mandatory">*</span>
                                            </label></th>
                                        <td>
                                            <input type="text" class="form-control isRequired" id="dob" name="dob"
                                                placeholder="<?= _htmlTranslate("Date of Birth"); ?>" title="<?= _htmlTranslate("Enter Date of birth"); ?>"
                                                style="width:100%;" onchange="calculateAgeInYears('dob', 'patientAge');"
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['patient_dob']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Patient Age (years)</th>
                                        <td><input type="number" max="150" maxlength="3"
                                                oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))"
                                                class="form-control " id="patientAge" name="patientAge"
                                                placeholder="<?= _htmlTranslate("Patient age (years)"); ?>" title="Patient Age"
                                                style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_age']); ?>" /></td>
                                        <th scope="row"><label for="patientGender">Sex <span class="mandatory">*</span>
                                            </label></th>
                                        <td>
                                            <select class="form-control isRequired" name="patientGender"
                                                id="patientGender">
                                                <option value=''> -- Select -- </option>
                                                <option value='male' <?php echo ($covid19Info['patient_gender'] == 'male') ? "selected='selected'" : ""; ?>> Male </option>
                                                <option value='female' <?php echo ($covid19Info['patient_gender'] == 'female') ? "selected='selected'" : ""; ?>> Female </option>
                                                <option value='other' <?php echo ($covid19Info['patient_gender'] == 'other') ? "selected='selected'" : ""; ?>> Other </option>

                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Phone number</th>
                                        <td><input type="text" class="form-control phone-number" id="patientPhoneNumber"
                                                name="patientPhoneNumber" placeholder="<?= _htmlTranslate("Patient Phone Number"); ?>"
                                                title="Patient Phone Number" style="width:100%;"
                                                value="<?= _escapeRequestValue($covid19Info['patient_phone_number']); ?>" /></td>

                                        <th scope="row">Patient address</th>
                                        <td><textarea class="form-control " id="patientAddress" name="patientAddress"
                                                placeholder="<?= _htmlTranslate("Patient Address"); ?>" title="Patient Address"
                                                style="width:100%;"
                                                onchange=""><?php echo $covid19Info['patient_address']; ?></textarea>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Patient Province</th>
                                        <td><input type="text" value="<?= _escapeRequestValue($covid19Info['patient_province']); ?>"
                                                class="form-control " id="patientProvince" name="patientProvince"
                                                placeholder="<?= _htmlTranslate("Patient Province"); ?>" title="<?= _htmlTranslate("Enter the patient's province"); ?>"
                                                style="width:100%;" /></td>

                                        <th scope="row">Patient District</th>
                                        <td><input class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['patient_district']); ?>"
                                                id="patientDistrict" name="patientDistrict"
                                                placeholder="<?= _htmlTranslate("Patient's district"); ?>" title="<?= _htmlTranslate("Enter the patient's district"); ?>"
                                                style="width:100%;"></td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Country of Residence</th>
                                        <td><input type="text" class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['patient_nationality']); ?>"
                                                id="patientNationality" name="patientNationality"
                                                placeholder="<?= _htmlTranslate("Country of residence"); ?>" title="<?= _htmlTranslate("Enter the transit location"); ?>"
                                                style="width:100%;" /></td>

                                        <th scope="row"></th>
                                        <td></td>
                                    </tr>
                                    <tr>
                                        <td colspan="4">
                                            <h4>Flight Details</h4>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Airline</th>
                                        <td><input type="text" class="form-control "
                                                value="<?= _escapeRequestValue($covid19Info['flight_airline']); ?>" id="airline"
                                                name="airline" placeholder="<?= _htmlTranslate("Airline"); ?>" title="<?= _htmlTranslate("Enter the airline"); ?>"
                                                style="width:100%;" /></td>

                                        <th scope="row">Seat Number</th>
                                        <td><input type="text" class="form-control "
                                                value="<?= _escapeRequestValue($covid19Info['flight_seat_no']); ?>" id="seatNo"
                                                name="seatNo" placeholder="<?= _htmlTranslate("Seat number"); ?>"
                                                title="<?= _htmlTranslate("Enter the seat number"); ?>" style="width:100%;" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Arrival Date and Time</th>
                                        <td><input type="text" class="form-control dateTime"
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['flight_arrival_datetime'], true); ?>"
                                                id="arrivalDateTime" name="arrivalDateTime"
                                                placeholder="<?= _htmlTranslate("Arrival date and time"); ?>"
                                                title="<?= _htmlTranslate("Enter the arrival date and time"); ?>" style="width:100%;" />
                                        </td>

                                        <th scope="row">Airport of Departure</th>
                                        <td><input type="text" class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['flight_airport_of_departure']); ?>"
                                                id="airportOfDeparture" name="airportOfDeparture"
                                                placeholder="<?= _htmlTranslate("Departure airport"); ?>"
                                                title="<?= _htmlTranslate("Enter the departure airport"); ?>" style="width:100%;" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Transit</th>
                                        <td><input type="text" class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['flight_transit']); ?>" id="transit"
                                                name="transit" placeholder="<?= _htmlTranslate("Transit"); ?>" title="<?= _htmlTranslate("Enter the transit location"); ?>"
                                                style="width:100%;" /></td>
                                        <th scope="row">Reason of Visit (if applicable)</th>
                                        <td><input type="text" class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['reason_of_visit']); ?>"
                                                id="reasonOfVisit" name="reasonOfVisit" placeholder="<?= _htmlTranslate("Reason of Visit"); ?>"
                                                title="<?= _htmlTranslate("Enter the reason for the visit"); ?>" style="width:100%;" /></td>

                                    </tr>
                                </table>

                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">CLINICAL SIGNS AND SYMPTOMS</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true">
                                    <tr>
                                        <th scope="row" style="width:15% !important">Date of Symptom Onset <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control date isRequired" type="text"
                                                name="dateOfSymptomOnset" id="dateOfSymptomOnset"
                                                placeholder="<?= _htmlTranslate("Date of symptom onset"); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['date_of_symptom_onset']); ?> " />
                                        </td>
                                        <th scope="row" style="width:15% !important">Date of Initial Consultation</th>
                                        <td style="width:35% !important;">
                                            <input class="form-control date" type="text"
                                                name="dateOfInitialConsultation" id="dateOfInitialConsultation"
                                                placeholder="<?= _htmlTranslate("Date of Initial Consultation"); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['date_of_initial_consultation']); ?> " />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important">Fever/Temperature (&deg;C) <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control isRequired" type="number"
                                                value="<?= _escapeRequestValue($covid19Info['fever_temp']); ?>" name="feverTemp"
                                                id="feverTemp" placeholder="<?= _htmlTranslate("Fever/temperature (°C)"); ?>" />
                                        </td>
                                        <th scope="row" style="width:15% !important"></th>
                                        <td style="width:35% !important;"></td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important">Symptoms Presented in last 14 days
                                            <span class="mandatory">*</span> </th>
                                        <td colspan="3">
                                            <table style="width:60%;" class="table table-bordered" aria-hidden="true">
                                                <?php foreach ($covid19Symptoms as $symptomId => $symptomName) { ?>
                                                    <tr>
                                                        <th style="width:50%;"><?php echo $symptomName; ?></th>
                                                        <td>
                                                            <input name="symptomId[]" type="hidden"
                                                                value="<?= _escapeRequestValue($symptomId); ?>">
                                                            <select name="symptomDetected[]" class="form-control isRequired"
                                                                title="<?= _htmlTranslate("Select a value for"); ?> <?php echo $symptomName; ?>"
                                                                style="width:100%">
                                                                <option value="">-- Select --</option>
                                                                <option value='yes' <?php echo (isset($covid19SelectedSymptoms[$symptomId]) && $covid19SelectedSymptoms[$symptomId] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                                <option value='no' <?php echo (isset($covid19SelectedSymptoms[$symptomId]) && $covid19SelectedSymptoms[$symptomId] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                                                <option value='unknown' <?php echo (isset($covid19SelectedSymptoms[$symptomId]) && $covid19SelectedSymptoms[$symptomId] == 'unknown') ? "selected='selected'" : ""; ?>> Unknown </option>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                <?php } ?>
                                            </table>
                                        </td>
                                    </tr>
                                </table>

                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">OTHER CO-MORBIDITIES</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true">
                                    <tr>
                                        <th scope="row" style="width:15% !important">Co-morbidities <span
                                                class="mandatory">*</span> </th>
                                        <td colspan="3">
                                            <table style="width:60%;" class="table table-bordered" aria-hidden="true">
                                                <?php foreach ($covid19Comorbidities as $comId => $comName) { ?>
                                                    <tr>
                                                        <th style="width:50%;"><?php echo $comName; ?></th>
                                                        <td>
                                                            <input name="comorbidityId[]" type="hidden"
                                                                value="<?= _escapeRequestValue($comId); ?>">
                                                            <select name="comorbidityDetected[]"
                                                                class="form-control isRequired"
                                                                title="<?= _htmlTranslate("Select a value for"); ?> <?php echo $comName; ?>"
                                                                style="width:100%">
                                                                <option value="">-- Select --</option>
                                                                <option value='yes' <?php echo (isset($covid19SelectedComorbidities[$comId]) && $covid19SelectedComorbidities[$comId] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                                <option value='no' <?php echo (isset($covid19SelectedComorbidities[$comId]) && $covid19SelectedComorbidities[$comId] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                                                <option value='unknown' <?php echo (isset($covid19SelectedComorbidities[$comId]) && $covid19SelectedComorbidities[$comId] == 'unknown') ? "selected='selected'" : ""; ?>> Unknown </option>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                <?php } ?>
                                            </table>
                                        </td>
                                    </tr>
                                </table>

                                <div class="box-header with-border sectionHeader">
                                    <h3 class="box-title">EPIDEMIOLOGICAL RISK FACTORS AND EXPOSURES</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true">
                                    <tr>
                                        <th scope="row" style="width:15% !important">Close contacts of the Patient <span
                                                class="mandatory">*</span></th>
                                        <td colspan="3">
                                            <textarea name="closeContacts" class="form-control"
                                                style="width:100%;min-height:100px;"><?php echo $covid19Info['close_contacts']; ?></textarea>
                                            <span class="text-danger">
                                                Add close contact names and phone numbers (household, family members,
                                                friends you have been in contact with in the last 14 days)
                                            </span>
                                        </td>

                                    </tr>
                                    <tr>
                                        <th scope="row">Patient's Occupation</th>
                                        <td>
                                            <input class="form-control"
                                                value="<?= _escapeRequestValue($covid19Info['patient_occupation']); ?>" type="text"
                                                name="patientOccupation" id="patientOccupation"
                                                placeholder="<?= _htmlTranslate("Patient's occupation"); ?>" />
                                        </td>
                                        <th scope="row"></th>
                                        <td></td>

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
                                        <th scope="row" style="width:15% !important">Lab Sample Collected? <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <select name="isSampleCollected" id="isSampleCollected"
                                                class="form-control isRequired" title="<?= _htmlTranslate("Select whether the sample is collected"); ?>"
                                                style="width:100%">
                                                <option value="">-- Select --</option>
                                                <option value='yes' <?php echo ($covid19Info['is_sample_collected'] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                <option value='no' <?php echo ($covid19Info['is_sample_collected'] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                            </select>
                                        </td>
                                        <th scope="row">Reason for Covid-19 Testing <span class="mandatory">*</span>
                                        </th>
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
                                        <th scope="row">Specimen Type <span class="mandatory">*</span></th>
                                        <td>
                                            <select name="specimenType" id="specimenType"
                                                class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>"
                                                style="width:100%">
                                                <option value="">-- Select --</option>
                                                <?php echo $general->generateSelectOptions($specimenTypeResult, $covid19Info['specimen_type']); ?>

                                            </select>
                                        </td>
                                    </tr>


                                </table>




                            </div>
                        </div>
                        <?php if (_isAllowed('/covid-19/results/covid-19-update-result.php') && $_SESSION['accessType'] != 'collection-site') { ?>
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
                                            <td class="lab-show"><label for="labId">Lab Name </label> </td>
                                            <td class="lab-show">
                                                <select name="labId" id="labId" class="form-control"
                                                    title="<?= _htmlTranslate("Select Testing Lab name"); ?>" style="width:100%;">
                                                    <?= $general->generateSelectOptions($testingLabs, $covid19Info['lab_id'], '-- Select --'); ?>
                                                </select>
                                            </td>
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
                                                    id="sampleRejectionReason" title="<?= _htmlTranslate("Select reason for rejection"); ?>">
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($rejectionTypeResult as $type) { ?>
                                                        <optgroup
                                                            label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                            <?php
                                                            foreach ($rejectionResult as $reject) {
                                                                if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                                    <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($covid19Info['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>>
                                                                        <?= _escapeRequestValue($reject['rejection_reason_name']); ?></option>
                                                                <?php }
                                                            } ?>
                                                        </optgroup>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr class="show-rejection" style="display:none;">
                                            <th scope="row">Rejection Date<span class="mandatory">*</span></th>
                                            <td><input
                                                    value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['rejection_on']); ?>"
                                                    class="form-control date rejection-date" type="text"
                                                    name="rejectionDate" id="rejectionDate"
                                                    placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>"
                                                    title="<?= _htmlTranslate("Select the Rejection Date"); ?>" /></td>
                                            <td></td>
                                            <td></td>
                                        </tr>
                                        <tr>
                                            <td colspan="4">
                                                <table aria-describedby="table" class="table table-bordered table-striped"
                                                    aria-hidden="true" id="testNameTable">
                                                    <thead>
                                                        <tr>
                                                            <th scope="row" class="text-center">Test No.</th>
                                                            <th scope="row" class="text-center">Name of the Testkit (or)
                                                                Test Method used</th>
                                                            <th scope="row" class="text-center">Date of Testing</th>
                                                            <th scope="row" class="text-center">Test Result</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody id="testKitNameTable">
                                                        <?php if (!empty($covid19TestInfo)) {
                                                            foreach ($covid19TestInfo as $indexKey => $rows) { ?>
                                                                <tr>
                                                                    <td class="text-center"><?= ($indexKey + 1); ?><input
                                                                            type="hidden" name="testId[]"
                                                                            value="<?php echo base64_encode((string) $rows['test_id']); ?>">
                                                                    </td>
                                                                    <td><input type="text" value="<?= _escapeRequestValue($rows['test_name']); ?>"
                                                                            name="testName[]" id="testName<?= ($indexKey + 1); ?>"
                                                                            class="form-control test-name-table-input"
                                                                            placeholder="<?= _htmlTranslate("Test name"); ?>"
                                                                            title="<?= sprintf(_htmlTranslate("Enter the test name for row %d"), $indexKey + 1); ?>" />
                                                                    </td>
                                                                    <td><input type="text"
                                                                            value="<?php echo DateUtility::humanReadableDateFormat($rows['sample_tested_datetime'], true); ?>"
                                                                            name="testDate[]" id="testDate<?= ($indexKey + 1); ?>"
                                                                            class="form-control test-name-table-input dateTime"
                                                                            placeholder="<?= _htmlTranslate("Tested on"); ?>"
                                                                            title="<?= sprintf(_htmlTranslate("Enter the test date for row %d"), $indexKey + 1); ?>" />
                                                                    </td>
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
                                                                    <td style="vertical-align:middle;text-align: center;">
                                                                        <a class="btn btn-xs btn-primary test-name-table"
                                                                            href="javascript:void(0);" onclick="insRow();"><em
                                                                                class="fa-solid fa-plus"></em></a>&nbsp;
                                                                        <a class="btn btn-xs btn-default test-name-table"
                                                                            href="javascript:void(0);"
                                                                            onclick="removeAttributeRow(this.parentNode.parentNode);deleteRow('<?php echo base64_encode((string) $rows['test_id']); ?>');"><em
                                                                                class="fa-solid fa-minus"></em></a>
                                                                    </td>
                                                                </tr>
                                                            <?php }
                                                        } else { ?>
                                                            <tr>
                                                                <td class="text-center">1</td>
                                                                <td><input type="text" name="testName[]" id="testName1"
                                                                        class="form-control test-name-table-input"
                                                                        placeholder="<?= _htmlTranslate("Test name"); ?>"
                                                                        title="<?= _htmlTranslate("Enter the test name for row 1"); ?>" /></td>
                                                                <td><input type="text" name="testDate[]" id="testDate1"
                                                                        class="form-control test-name-table-input dateTime"
                                                                        placeholder="<?= _htmlTranslate("Tested on"); ?>"
                                                                        title="<?= _htmlTranslate("Enter the test date for row 1"); ?>" /></td>
                                                                <td><select
                                                                        class="form-control test-result test-name-table-input"
                                                                        name="testResult[]" id="testResult1"
                                                                        title="<?= _htmlTranslate("Select the result for row 1"); ?>">
                                                                        <option value=''> -- Select -- </option>
                                                                        <?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?>
                                                                            <option value="<?= _escapeRequestValue($c19ResultKey); ?>">
                                                                                <?php echo $c19ResultValue; ?> </option>
                                                                        <?php } ?>
                                                                    </select>
                                                                </td>
                                                                <td style="vertical-align:middle;text-align: center;">
                                                                    <a class="btn btn-xs btn-primary test-name-table"
                                                                        href="javascript:void(0);" onclick="insRow();"><em
                                                                            class="fa-solid fa-plus"></em></a>&nbsp;
                                                                    <a class="btn btn-xs btn-default test-name-table"
                                                                        href="javascript:void(0);"
                                                                        onclick="removeAttributeRow(this.parentNode.parentNode);"><em
                                                                            class="fa-solid fa-minus"></em></a>
                                                                </td>
                                                            </tr>
                                                        <?php } ?>
                                                    </tbody>
                                                    <!-- < ?php if (_isAllowed("record-final-result.php")) { ?>
                                                    < ?php }?> -->
                                                    <tfoot>
                                                        <tr>
                                                            <th scope="row" colspan="3" class="text-right">Final Result</th>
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
                                            <th scope="row">Reviewed On</th>
                                            <td><input type="text"
                                                    value="<?= _escapeRequestValue($covid19Info['result_reviewed_datetime']); ?>"
                                                    name="reviewedOn" id="reviewedOn"
                                                    class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>"
                                                    title="<?= _htmlTranslate("Enter the Reviewed on"); ?>" /></td>
                                            <th scope="row">Reviewed By</th>
                                            <td>
                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['result_reviewed_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row">Approved On</th>
                                            <td><input type="text"
                                                    value="<?= _escapeRequestValue($covid19Info['result_approved_datetime']); ?>"
                                                    name="approvedOn" id="approvedOn"
                                                    class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>"
                                                    title="<?= _htmlTranslate("Enter the approval date"); ?>" /></td>
                                            <th scope="row">Approved By</th>
                                            <td>
                                                <select name="approvedBy" id="approvedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate("Select approved by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['result_approved_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr class="change-reason" style="display: none;">
                                            <th scope="row">Reason for Changing <span class="mandatory">*</span></th>
                                            <td colspan="3"><textarea name="reasonForChanging" id="reasonForChanging"
                                                    class="form-control" placeholder="<?= _htmlTranslate("Enter the reason for changing"); ?>"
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
                                        <!-- <tr>
                                            <td style="width:25%;"><label for="">Sample Test Date </label></td>
                                            <td style="width:25%;">
                                                <input type="text" class="form-control dateTime" id="sampleTestedDateTime" name="sampleTestedDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="Test effectué le" <?php echo $labFieldDisabled; ?> onchange="" value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['sample_tested_datetime'], true) ?>" style="width:100%;" />
                                            </td>


                                            <th scope="row">Result</th>
                                            <td>
                                                <select class="form-control" name="result" id="result">
                                                    <option value=''> -- Select -- </option>
                                                    <?php foreach ($covid19Results as $covid19ResultKey => $covid19ResultValue) { ?>
                                                        <option value="<?= _escapeRequestValue($covid19ResultKey); ?>" <?php echo ($covid19Info['result'] == $covid19ResultKey) ? "selected='selected'" : ""; ?>> <?php echo $covid19ResultValue; ?> </option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                        </tr> -->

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
    tableRowId = <?php echo (empty($covid19TestInfo)) ? (2) : count($covid19TestInfo) + 1; ?>;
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
                        $("#clinicianName").val(details[2]);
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
        if ($('#isResultAuthorized').val() != "yes") {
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

    $(document).ready(function () {

        checkCollectionDate('<?php echo _jsStringEscape($covid19Info['sample_collection_date']); ?>');
        $('.result-focus').change(function (e) {
            var status = false;
            $(".result-focus").each(function (index) {
                if ($(this).val() != "") {
                    status = true;
                }
            });
            if (status) {
                $('.change-reason').show();
                $('#reasonForChanging').addClass('isRequired');
            } else {
                $('.change-reason').hide();
                $('#reasonForChanging').removeClass('isRequired');
            }
        });

        $('#facilityId').mentat({
            placeholder: "Select Clinic/Health Center"
        });
        $('#district').mentat({
            placeholder: "District"
        });
        $('#province').mentat({
            placeholder: "Province"
        });
        $('#labId').mentat({
            placeholder: "Select Lab Name"
        });
        $('#reviewedBy').mentat({
            placeholder: "Select Reviewed By"
        });
        $('#approvedBy').mentat({
            placeholder: "Select Approved By"
        });
        $('#authorizedBy').mentat({
            placeholder: "Select Authorized By"
        });
        getfacilityProvinceDetails($("#facilityId").val());
        <?php if (isset($covid19Info['mother_treatment']) && in_array('Other', $covid19Info['mother_treatment'])) { ?>
            $('#motherTreatmentOther').prop('disabled', false);
        <?php } ?>

        <?php if (!empty($covid19Info['mother_vl_result'])) { ?>
            updateMotherViralLoad();
        <?php } ?>

        $('#isResultAuthorized').change(function (e) {
            checkIsResultAuthorized();
        });
        checkIsResultAuthorized();
        <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).on('change', '.test-result, #result', function (e) {
                checkPostive();
            });
            checkPostive();
        <?php } ?>

    });

    function insRow() {
        rl = document.getElementById("testKitNameTable").rows.length;
        var a = document.getElementById("testKitNameTable").insertRow(rl);
        a.setAttribute("style", "display:none");
        var b = a.insertCell(0);
        var c = a.insertCell(1);
        var d = a.insertCell(2);
        var e = a.insertCell(3);
        var f = a.insertCell(4);
        f.setAttribute("align", "center");
        b.setAttribute("align", "center");
        f.setAttribute("style", "vertical-align:middle");

        b.innerHTML = tableRowId;
        c.innerHTML = '<input type="text" name="testName[]" id="testName' + tableRowId + '" class="form-control test-name-table-input" placeholder="<?= _jsTranslate("Test name"); ?>" title="Enter the test name for row ' + tableRowId + '"/>';
        d.innerHTML = '<input type="text" name="testDate[]" id="testDate' + tableRowId + '" class="form-control test-name-table-input dateTime" placeholder="<?= _jsTranslate("Tested on"); ?>"  title="Enter the test date for row ' + tableRowId + '"/>';
        e.innerHTML = '<select class="form-control test-result test-name-table-input" name="testResult[]" id="testResult' + tableRowId + '" title="Select the result for row ' + tableRowId + '"><option value=""> -- Select -- </option><?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?> <option value="<?= _jsStringEscape(_escapeRequestValue($c19ResultKey)); ?>"> <?php echo _jsStringEscape($c19ResultValue); ?> </option> <?php } ?> </select>';
        f.innerHTML = '<a class="btn btn-xs btn-primary test-name-table" href="javascript:void(0);" onclick="insRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;<a class="btn btn-xs btn-default test-name-table" href="javascript:void(0);" onclick="removeAttributeRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>';
        $(a).fadeIn(800);

        tableRowId++;

        <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).on('change', '.test-result, #result', function (e) {
                checkPostive();
            });
        <?php } ?>
    }

    function removeAttributeRow(el) {
        $(el).fadeOut("slow", function () {
            el.parentNode.removeChild(el);
            rl = document.getElementById("testKitNameTable").rows.length;
            if (rl == 0) {
                insRow();
            }
        });
    }

    function deleteRow(id) {
        deletedRow.push(id);
        $('#deletedRow').val(deletedRow);
    }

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
                $('#result,.disabled-field').addClass('isRequired');
            }
            if (itemLength[i].value != '') {
                $('#labId').addClass('isRequired');
            }
        }
    }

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
</script>