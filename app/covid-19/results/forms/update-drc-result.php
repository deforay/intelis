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

$covid19Symptoms = $covid19Service->getCovid19SymptomsDRC();
$covid19SelectedSymptomsData = $covid19Service->getCovid19SymptomsByFormId($covid19Info['covid19_id'], true);
$covid19SelectedSymptoms = [];
foreach ($covid19SelectedSymptomsData as $row) {
    $covid19SelectedSymptoms[$row['symptom_id']]['value'] = $row['symptom_detected'];
    $covid19SelectedSymptoms[$row['symptom_id']]['sDetails'] = json_decode((string) $row['symptom_details'], true);
}

$covid19ReasonsForTesting = $covid19Service->getCovid19ReasonsForTestingDRC();
$covid19SelectedReasonsForTesting = $covid19Service->getCovid19ReasonsForTestingByFormId($covid19Info['covid19_id']);
$covid19SelectedReasonsDetailsForTesting = $covid19Service->getCovid19ReasonsDetailsForTestingByFormId($covid19Info['covid19_id']);
// To get the reason details value
$reasonDetails = json_decode((string) $covid19SelectedReasonsDetailsForTesting['reason_details'], true);
if (!is_array($reasonDetails)) {
    $reasonDetails = [];
}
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
$facility = $general->generateSelectOptions($healthFacilities, $covid19Info['facility_id'], '-- Sélectionner --');

// Province
$pQuery = "SELECT DISTINCT patient_province FROM form_covid19 where patient_province is not null";
$pResult = $db->rawQuery($pQuery);
$patienProvince = [];
foreach ($pResult as $row) {
    $patienProvince[$row['patient_province']] = $row['patient_province'];
}
$patienProvince["other"] = "Other";
// District
$cQuery = "SELECT DISTINCT patient_district FROM form_covid19 where patient_district is not null";
$cResult = $db->rawQuery($cQuery);
$pateitnDistrict = [];
foreach ($cResult as $row) {
    $pateitnDistrict[$row['patient_district']] = $row['patient_district'];
}
$pateitnDistrict["other"] = "Other";

// Zones
$zQuery = "SELECT DISTINCT patient_zone FROM form_covid19 where patient_zone is not null";
$zResult = $db->rawQuery($zQuery);
$patienZones = [];
foreach ($zResult as $row) {
    $patienZones[$row['patient_zone']] = $row['patient_zone'];
}
$patienZones["other"] = "Other";
$sampleResult = $general->fetchDataFromTable('r_covid19_sample_type', "status = 'active'");

?>


<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em> COVID-19 VIRUS LABORATORY TEST DRC REQUEST FORM</h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li class="active"><?= _htmlTranslate("Add New Request"); ?></li>
        </ol>
    </section>
    <!-- Main content -->
    <section class="content">

        <div class="box box-default">
            <div class="box-header with-border">
                <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> indique un champ
                    obligatoire &nbsp;</div>
            </div>
            <!-- /.box-header -->
            <div class="box-body">
                <!-- form start -->

                <div class="box-body">
                    <div class="box box-default">
                        <div class="box-body disabledForm">
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">INFORMATIONS SUR LE SITE</h3>
                            </div>
                            <div class="box-header with-border">
                                <h3 class="box-title" style="font-size:1em;">À remplir par le clinicien / infirmier
                                    demandeur</h3>
                            </div>
                            <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                <tr>
                                    <?php if ($general->isSTSInstance()) { ?>
                                        <td><label for="sampleCode">Échantillon ID </label> </td>
                                        <td>
                                            <span id="sampleCodeInText"
                                                style="width:30%;border-bottom:1px solid #333;"><?php echo $covid19Info[$sampleCode]; ?></span>
                                            <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode"
                                                name="sampleCode" value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>" />
                                        </td>
                                    <?php } else { ?>
                                        <td><label for="sampleCode">Échantillon ID </label><span class="mandatory">*</span>
                                        </td>
                                        <td>
                                            <input type="text" readonly value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>"
                                                class="form-control isRequired" id="sampleCode" name="sampleCode"
                                                placeholder="<?= _htmlTranslate("EPID number"); ?>" title="<?= _htmlTranslate("Enter the EPID number"); ?>" style="width:100%;" onchange="" />
                                        </td>
                                    <?php } ?>
                                    <th scope="row"><label for="testNumber">Prélévement</label></th>
                                    <td>
                                        <select class="form-control" name="testNumber" id="testNumber"
                                            title="Prélévement" style="width:100%;">
                                            <option value="">--Select--</option>
                                            <?php foreach (range(1, 5) as $element) {
                                                $selected = (isset($covid19Info['test_number']) && $covid19Info['test_number'] == $element) ? "selected='selected'" : "";
                                                echo '<option value="' . $element . '" ' . $selected . '>' . $element . '</option>';
                                            } ?>
                                        </select>
                                    </td>
                                    <td></td>
                                    <td></td>
                                </tr>
                                <tr>
                                    <td><label for="province">Province </label><span class="mandatory">*</span></td>
                                    <td>
                                        <select class="form-control isRequired" name="province" id="province"
                                            title="<?= _htmlTranslate("Select province"); ?>" onchange="getfacilityDetails(this);" style="width:100%;">
                                            <?php echo $province; ?>
                                        </select>
                                    </td>
                                    <td><label for="district">Zone de Santé </label><span class="mandatory">*</span>
                                    </td>
                                    <td>
                                        <select class="form-control isRequired" name="district" id="district"
                                            title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
                                            onchange="getfacilityDistrictwise(this);">
                                            <option value=""><?= _translate("-- Select --"); ?> </option>
                                        </select>
                                    </td>
                                    <td><label for="facilityId">POINT DE COLLECT </label><span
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
                                    <td><label for="labId">LAB ID <span class="mandatory">*</span></label> </td>
                                    <td>
                                        <select name="labId" id="labId" class="form-control isRequired"
                                            title="<?= _htmlTranslate("Select Testing Lab name"); ?>" style="width:100%;">
                                            <?= $general->generateSelectOptions($testingLabs, $covid19Info['lab_id'], '-- Sélectionner --'); ?>
                                        </select>
                                    </td>
                                </tr>
                            </table>

                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">INFORMATION PATIENT</h3>
                            </div>
                            <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">

                                <tr>
                                    <th scope="row" style="width:15% !important"><label for="lastName">Nom de famille
                                            <span class="mandatory">*</span></label></th>
                                    <td style="width:35% !important">
                                        <input type="text" class="form-control isRequired" id="lastName" name="lastName"
                                            placeholder="<?= _htmlTranslate("Last name"); ?>" title="<?= _htmlTranslate("Enter the last name"); ?>" style="width:100%;"
                                            value="<?= _escapeRequestValue($covid19Info['patient_surname']); ?>" />
                                    </td>
                                    <th scope="row" style="width:15% !important"><label for="firstName">Prénom </label>
                                    </th>
                                    <td style="width:35% !important">
                                        <input type="text" class="form-control" id="firstName" name="firstName"
                                            placeholder="<?= _htmlTranslate("First name"); ?>" title="Prénom" style="width:100%;"
                                            value="<?= _escapeRequestValue($covid19Info['patient_name']); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width:15% !important"><label for="patientId">N&deg; EPID
                                            <span class="mandatory">*</span> </label></th>
                                    <td style="width:35% !important">
                                        <input type="text" class="form-control isRequired" id="patientId"
                                            name="patientId" placeholder="<?= _htmlTranslate("EPID number"); ?>" title="<?= _htmlTranslate("Enter the Patient ID"); ?>"
                                            style="width:100%;" value="<?= _escapeRequestValue($covid19Info['patient_id']); ?>" />
                                    </td>
                                    <th scope="row"><label for="dob">Date de naissance <span class="mandatory">*</span>
                                        </label></th>
                                    <td>
                                        <input type="text" class="form-control isRequired" id="dob" name="dob"
                                            placeholder="<?= _htmlTranslate("Date of birth"); ?>" title="<?= _htmlTranslate("Enter the Date of Birth"); ?>"
                                            style="width:100%;" onchange="calculateAgeInYears('dob', 'patientAge');"
                                            value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['patient_dob']); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Age (years)</th>
                                    <td><input type="number" max="150" maxlength="3"
                                            oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))"
                                            class="form-control " id="patientAge" name="patientAge"
                                            placeholder="<?= _htmlTranslate("Age (years)"); ?>" title="Age (years)" style="width:100%;"
                                            value="<?= _escapeRequestValue($covid19Info['patient_age']); ?>" /></td>
                                    <th scope="row"><label for="patientGender">Sexe <span class="mandatory">*</span>
                                        </label></th>
                                    <td>
                                        <select class="form-control isRequired" name="patientGender" id="patientGender">
                                            <option value=''> -- Sélectionner -- </option>
                                            <option value='male' <?php echo ($covid19Info['patient_gender'] == 'male') ? "selected='selected'" : ""; ?>> Homme </option>
                                            <option value='female' <?php echo ($covid19Info['patient_gender'] == 'female') ? "selected='selected'" : ""; ?>> Femme </option>
                                            <option value='other' <?php echo ($covid19Info['patient_gender'] == 'other') ? "selected='selected'" : ""; ?>> Other </option>

                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row"><label for="isPatientPregnant">Enceinte</label></th>
                                    <td>
                                        <select class="form-control" name="isPatientPregnant" id="isPatientPregnant">
                                            <option value=''> -- Sélectionner -- </option>
                                            <option value='yes' <?php echo ($covid19Info['is_patient_pregnant'] == 'yes') ? "selected='selected'" : ""; ?>> Enceinte </option>
                                            <option value='no' <?php echo ($covid19Info['is_patient_pregnant'] == 'no') ? "selected='selected'" : ""; ?>> Pas Enceinte </option>
                                            <option value='unknown' <?php echo ($covid19Info['is_patient_pregnant'] == 'unknown') ? "selected='selected'" : ""; ?>> Inconnue </option>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Numéro de téléphone</th>
                                    <td><input type="text" class="form-control phone-number" id="patientPhoneNumber"
                                            name="patientPhoneNumber" placeholder="<?= _htmlTranslate("Phone number"); ?>"
                                            title="Numéro de téléphone" style="width:100%;"
                                            value="<?= _escapeRequestValue($covid19Info['patient_phone_number']); ?>" /></td>
                                    <th scope="row">Courriel du patient</th>
                                    <td><input type="text" class="form-control " id="patientEmail" name="patientEmail"
                                            placeholder="<?= _htmlTranslate("Patient's email address"); ?>" title="Province du patient"
                                            style="width:100%;" value="<?= _escapeRequestValue($covid19Info['patient_email']); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Adresse du patient</th>
                                    <td><textarea class="form-control" id="patientAddress" name="patientAddress"
                                            placeholder="<?= _htmlTranslate("Patient address"); ?>" title="Adresse du patient"
                                            style="width:100%;"
                                            onchange=""><?php echo $covid19Info['patient_address']; ?></textarea></td>
                                    <th scope="row">Province du patient</th>
                                    <td>
                                        <select class="form-control ajax-select2" id="patientProvince"
                                            name="patientProvince" placeholder="<?= _htmlTranslate("Patient's province"); ?>"
                                            style="width:100%;">
                                            <?= $general->generateSelectOptions($patienProvince, $covid19Info['patient_province'], '-- Sélectionner --'); ?>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Commune</th>
                                    <td><select class="form-control ajax-select2" id="patientZone" name="patientZone"
                                            placeholder="<?= _htmlTranslate("Commune"); ?>" style="width:100%;">
                                            <?= $general->generateSelectOptions($patienZones, $covid19Info['patient_zone'], '-- Sélectionner --'); ?>
                                        </select>
                                    </td>
                                    <th scope="row">Zone de Santé du Patient</th>
                                    <td><select class="form-control ajax-select2" id="patientDistrict"
                                            name="patientDistrict" placeholder="<?= _htmlTranslate("Patient's health zone"); ?>"
                                            style="width:100%;">
                                            <?= $general->generateSelectOptions($pateitnDistrict, $covid19Info['patient_district'], '-- Sélectionner --'); ?>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Pays de résidence</th>
                                    <td>
                                        <select class="form-control select2" id="patientNationality"
                                            name="patientNationality" title="Commune">
                                            <?= $general->generateSelectOptions($countyData, $covid19Info['patient_nationality'], '-- Sélectionner --'); ?>
                                        </select>
                                        <!-- <input type="text" class="form-control" value="<?= _escapeRequestValue($covid19Info['patient_nationality']); ?>" id="patientNationality" name="patientNationality" placeholder="<?= _htmlTranslate("Country of residence"); ?>" title="Pays de résidence" style="width:100%;" /> -->
                                    </td>
                                </tr>
                            </table>
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    Definition de cas
                                </h3>
                            </div>
                            <table aria-describedby="table" id="responseTable" class="table table-bordered"
                                aria-hidden="true">
                                <tr>
                                    <td colspan="2">
                                        <label class="radio-inline" style="margin-left:0;">
                                            <input type="radio" class="" id="reason1" name="reasonForCovid19Test"
                                                value="1" title="<?= _htmlTranslate("Select the response"); ?>"
                                                onchange="checkSubReason(this,'Cas_suspect_de_COVID_19');" <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                            <strong>Cas suspect de COVID-19</strong>
                                        </label>

                                    </td>
                                </tr>
                                <tr class="Cas_suspect_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="suspect1" name="reasonDetails[]"
                                                value="Fièvre d'accès brutal (Inferieur ou égale à 38°C, vérifié à la salle d'urgence, la consultation externe, ou l'hôpital) ET(cochez une ou deux des cases suivantes)"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Fièvre d'accès brutal (Inferieur ou égale à 38°C, vérifié à la salle d'urgence, la consultation externe, ou l'hôpital) ET(cochez une ou deux des cases suivantes)", $reasonDetails)) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="suspect1"
                                            style="padding-left:17px !important;margin-left:0;">Fièvre d'accès brutal
                                            (Inferieur ou égale à 38°C, vérifié à la salle d'urgence, la consultation
                                            externe, ou l'hôpital) ET(cochez une ou deux des cases suivantes)</label>
                                    </td>
                                </tr>
                                <tr class="Cas_suspect_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <ul style=" display: inline-flex; list-style: none; padding: 0px; ">
                                            <li>
                                                <label class="radio-inline" style="width:4%;margin-left:0;">
                                                    <input type="checkbox" class="checkbox" id="suspect2"
                                                        name="reasonDetails[]" value="Toux"
                                                        title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Toux", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                                </label>
                                                <label class="radio-inline" for="suspect2"
                                                    style="padding-left:17px !important;margin-left:0;">Toux</label>
                                            </li>
                                            <li>
                                                <label class="radio-inline" style="width:4%;margin-left:0;">
                                                    <input type="checkbox" class="checkbox" id="suspect3"
                                                        name="reasonDetails[]" value="Rhume"
                                                        title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Rhume", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                                </label>
                                                <label class="radio-inline" for="suspect3"
                                                    style="padding-left:17px !important;margin-left:0;">Rhume</label>
                                            </li>
                                            <li>
                                                <label class="radio-inline" style="width:4%;margin-left:0;">
                                                    <input type="checkbox" class="checkbox" id="suspect4"
                                                        name="reasonDetails[]" value="Mal de gorge"
                                                        title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Mal de gorge", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                                </label>
                                                <label class="radio-inline" for="suspect4"
                                                    style="padding-left:17px !important;margin-left:0;">Mal de
                                                    gorge</label>
                                            </li>
                                            <li>
                                                <label class="radio-inline" style="width:4%;margin-left:0;">
                                                    <input type="checkbox" class="checkbox" id="suspect5"
                                                        name="reasonDetails[]" value="Difficulté respiratoire"
                                                        title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Difficulté respiratoire", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                                </label>
                                                <label class="radio-inline" for="suspect5"
                                                    style="padding-left:17px !important;margin-left:0;">Difficulté
                                                    respiratoire</label>
                                            </li>
                                        </ul>
                                    </td>
                                </tr>
                                <tr class="Cas_suspect_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="suspect6" name="reasonDetails[]"
                                                value="Notion de séjour ou voyage dans les zones a épidémie a COVID-19 dans les 14 jours précédant les symptômes ci-dessous."
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Notion de séjour ou voyage dans les zones a épidémie a COVID-19 dans les 14 jours précédant les symptômes ci-dessous.", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="suspect6"
                                            style="padding-left:17px !important;margin-left:0;">Notion de séjour ou
                                            voyage dans les zones a épidémie a COVID-19 dans les 14 jours précédant les
                                            symptômes ci-dessous.</label>
                                    </td>
                                </tr>
                                <tr class="Cas_suspect_de_COVID_19 hide-reasons text-center"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "grid" : "none"; ?>;">
                                    <td>
                                        <label class="radio-inline"
                                            style="padding-left:17px !important;margin-left:0;">OU</label>
                                    </td>
                                </tr>
                                <tr class="Cas_suspect_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="suspect7" name="reasonDetails[]"
                                                value="IRA d'intensité variable (simple a sévère) ayant été en contact étroite avec cas probable ou un cas confirmé de la maladie a COVID-19"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("IRA d'intensité variable (simple a sévère) ayant été en contact étroite avec cas probable ou un cas confirmé de la maladie a COVID-19", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="suspect7"
                                            style="padding-left:17px !important;margin-left:0;">IRA d'intensité variable
                                            (simple a sévère) ayant été en contact étroite avec cas probable ou un cas
                                            confirmé de la maladie a COVID-19</label>
                                    </td>
                                </tr>

                                <tr>
                                    <td colspan="2">
                                        <label class="radio-inline" style="margin-left:0;">
                                            <input type="radio" id="reason2" name="reasonForCovid19Test" value="2"
                                                title="<?= _htmlTranslate("Select the response"); ?>"
                                                onchange="checkSubReason(this,'Cas_probable_de_COVID_19');" <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "checked" : ""; ?>>
                                            <strong>Cas probable de COVID-19</strong>
                                        </label>

                                    </td>
                                </tr>
                                <tr class="Cas_probable_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="probable1"
                                                name="reasonDetails[]"
                                                value="Tout cas suspects dont le résultat de laboratoire pour le diagnostic de COVID-19 n'est pas concluant (indéterminé)"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Tout cas suspects dont le résultat de laboratoire pour le diagnostic de COVID-19 n'est pas concluant (indéterminé)", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="probable1"
                                            style="padding-left:17px !important;margin-left:0;">Tout cas suspects dont
                                            le résultat de laboratoire pour le diagnostic de COVID-19 n'est pas
                                            concluant (indéterminé)</label>
                                    </td>
                                </tr>
                                <tr class="Cas_probable_de_COVID_19 hide-reasons text-center"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "grid" : "none"; ?>;">
                                    <td>
                                        <label class="radio-inline"
                                            style="padding-left:17px !important;margin-left:0;">OU</label>
                                    </td>
                                </tr>
                                <tr class="Cas_probable_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="probable2"
                                                name="reasonDetails[]"
                                                value="Tout décès dans un tableau d'IRA pour lequel il n'a pas été possible d'obtenir des échantillons biologiques pour confirmation au laboratoire mais dont les investigations ont révélé un lien épidémiologique avec un cas confirmé ou probable"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Tout décès dans un tableau d'IRA pour lequel il n'a pas été possible d'obtenir des échantillons biologiques pour confirmation au laboratoire mais dont les investigations ont révélé un lien épidémiologique avec un cas confirmé ou probable", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="probable2"
                                            style="padding-left:17px !important;margin-left:0;">Tout décès dans un
                                            tableau d'IRA pour lequel il n'a pas été possible d'obtenir des échantillons
                                            biologiques pour confirmation au laboratoire mais dont les investigations
                                            ont révélé un lien épidémiologique avec un cas confirmé ou probable</label>
                                    </td>
                                </tr>
                                <tr class="Cas_probable_de_COVID_19 hide-reasons text-center"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 1) ? "grid" : "none"; ?>;">
                                    <td>
                                        <label class="radio-inline"
                                            style="padding-left:17px !important;margin-left:0;">OU</label>
                                    </td>
                                </tr>
                                <tr class="Cas_probable_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="probable4"
                                                name="reasonDetails[]"
                                                value="Une notion de séjour ou voyage dans les 14 jours précédant le décès dans les zones a épidémie de la maladie a COVID-19"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Notion de séjour ou voyage dans les 14 jours précédant le décès dans les zones a épidémie de la maladie a COVID-19", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 2) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="probable4"
                                            style="padding-left:17px !important;margin-left:0;">Une notion de séjour ou
                                            voyage dans les 14 jours précédant le décès dans les zones a épidémie de la
                                            maladie a COVID-19</label>
                                    </td>
                                </tr>

                                <tr>
                                    <td colspan="2">
                                        <label class="radio-inline" style="margin-left:0;">
                                            <input type="radio" id="reason3" name="reasonForCovid19Test" value="3"
                                                title="<?= _htmlTranslate("Select the response"); ?>"
                                                onchange="checkSubReason(this,'Cas_confirme_de_COVID_19');" <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 3) ? "checked" : ""; ?>>
                                            <strong>Cas confirme de covid-19</strong>
                                        </label>

                                    </td>
                                </tr>
                                <tr class="Cas_confirme_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 3) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="confirme1"
                                                name="reasonDetails[]"
                                                value="Toute personne avec une confirmation en laboratoire de l'infection au COVID-19, quelles que soient les signes et symptômes cliniques"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Toute personne avec une confirmation en laboratoire de l'infection au COVID-19, quelles que soient les signes et symptômes cliniques", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 3) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="confirme1"
                                            style="padding-left:17px !important;margin-left:0;">Toute personne avec une
                                            confirmation en laboratoire de l'infection au COVID-19, quelles que soient
                                            les signes et symptômes cliniques</label>
                                    </td>
                                </tr>

                                <tr>
                                    <td colspan="2">
                                        <label class="radio-inline" style="margin-left:0;">
                                            <input type="radio" id="reason4" name="reasonForCovid19Test" value="4"
                                                title="<?= _htmlTranslate("Select the response"); ?>"
                                                onchange="checkSubReason(this,'Non_cas_contact_de_COVID_19');" <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 4) ? "checked" : ""; ?>>
                                            <strong>Non cas contact de COVID-19</strong>
                                        </label>

                                    </td>
                                </tr>
                                <tr class="Non_cas_contact_de_COVID_19 hide-reasons"
                                    style="display: <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 4) ? "grid" : "none"; ?>;">
                                    <td colspan="2" style="padding-left: 70px;display: flex;">
                                        <label class="radio-inline" style="width:4%;margin-left:0;">
                                            <input type="checkbox" class="checkbox" id="contact1" name="reasonDetails[]"
                                                value="Tout cas suspects avec deux résultats de laboratoire négatifs au COVID-19 a au moins 48 heures d'intervalle"
                                                title="<?= _htmlTranslate("Select the response"); ?>" <?php echo (in_array("Tout cas suspects avec deux résultats de laboratoire négatifs au COVID-19 a au moins 48 heures d'intervalle", $reasonDetails) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 4) ? "checked" : ""; ?>>
                                        </label>
                                        <label class="radio-inline" for="contact1"
                                            style="padding-left:17px !important;margin-left:0;">Tout cas suspects avec
                                            deux résultats de laboratoire négatifs au COVID-19 a au moins 48 heures
                                            d'intervalle</label>
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="2">
                                        <label class="radio-inline" style="margin-left:0;">
                                            <input type="radio" id="reason5" name="reasonForCovid19Test" value="5"
                                                title="Diagnostique">
                                            <input type="radio" id="reason5" name="reasonForCovid19Test" value="5"
                                                title="Diagnostique" <?php echo (isset($covid19SelectedReasonsDetailsForTesting['reasons_id']) && $covid19SelectedReasonsDetailsForTesting['reasons_id'] == 5) ? "checked" : ""; ?>>
                                            <strong>Diagnostique</strong>
                                        </label>
                                    </td>
                                </tr>
                            </table>

                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    Signes vitaux du patient
                                </h3>
                            </div>
                            <table aria-describedby="table" class="table" aria-hidden="true">
                                <tr>
                                    <th scope="row" style="width:15% !important">Fever/Temperature (&deg;C) <span
                                            class="mandatory">*</span> </th>
                                    <td style="width:35% !important;">
                                        <input class="form-control isRequired" type="number"
                                            value="<?= _escapeRequestValue($covid19Info['fever_temp']); ?>" name="feverTemp"
                                            id="feverTemp" placeholder="<?= _htmlTranslate("Fever/temperature (°C)"); ?>" />
                                    </td>
                                    <th scope="row" style="width:15% !important"><label
                                            for="temperatureMeasurementMethod">Température</label></th>
                                    <td style="width:35% !important;">
                                        <select name="temperatureMeasurementMethod" id="temperatureMeasurementMethod"
                                            class="form-control" title="Température">
                                            <option value="">--Select--</option>
                                            <option value="auxillary" <?php echo ($covid19Info['temperature_measurement_method'] == 'auxillary') ? "selected='selected'" : ""; ?>>Axillaire</option>
                                            <option value="oral" <?php echo ($covid19Info['temperature_measurement_method'] == 'oral') ? "selected='selected'" : ""; ?>>Orale</option>
                                            <option value="rectal" <?php echo ($covid19Info['temperature_measurement_method'] == 'rectal') ? "selected='selected'" : ""; ?>>Rectale</option>
                                            <option value="unknown" <?php echo ($covid19Info['temperature_measurement_method'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width:15% !important"><label for="respiratoryRate"> Fréquence
                                            Respiratoire</label></th>
                                    <td style="width:35% !important;">
                                        <input class="form-control" type="number"
                                            value="<?= _escapeRequestValue($covid19Info['respiratory_rate']); ?>"
                                            name="respiratoryRate" id="respiratoryRate"
                                            placeholder="<?= _htmlTranslate("Respiratory rate"); ?>" title="Fréquence Respiratoire" />
                                    </td>
                                    <th scope="row" style="width:15% !important"><label for="oxygenSaturation">
                                            Saturation en oxygène</label></th>
                                    <td style="width:35% !important;">
                                        <input class="form-control" type="number"
                                            value="<?= _escapeRequestValue($covid19Info['oxygen_saturation']); ?>"
                                            name="oxygenSaturation" id="oxygenSaturation"
                                            placeholder="<?= _htmlTranslate("Oxygen saturation"); ?>" title="Saturation en oxygène" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width: 15%;"><label for="specimenType"> Type(s) d'
                                            échantillon(s) dans le tube (cochez au moins une des cases suivants) <span
                                                class="mandatory">*</span></label></th>
                                    <td style="width: 35%;">
                                        <select class="form-control isRequired" id="specimenType" name="specimenType"
                                            title="<?= _htmlTranslate("Select the sample type"); ?>">
                                            <option value="">--Select--</option>
                                            <?php echo $general->generateSelectOptions($specimenTypeResult, $covid19Info['specimen_type']); ?>
                                        </select>
                                    </td>
                                    <th scope="row" style="width: 15% !important;"><label for="numberOfDaysSick">Depuis
                                            combien de jours êtes-vous malade?</label></th>
                                    <td style="width:35% !important;">
                                        <input type="text" value="<?= _escapeRequestValue($covid19Info['number_of_days_sick']); ?>"
                                            class="form-control" id="numberOfDaysSick" name="numberOfDaysSick"
                                            placeholder="<?= _htmlTranslate("Number of days ill"); ?>"
                                            title="Date de Result PCR" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width:15% !important">Date d'apparition des symptômes </th>
                                    <td style="width:35% !important;">
                                        <input class="form-control date" type="text" name="dateOfSymptomOnset"
                                            id="dateOfSymptomOnset" placeholder="<?= _htmlTranslate("Date of symptom onset"); ?>"
                                            value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['date_of_symptom_onset']); ?> " />
                                    </td>
                                    <th scope="row" style="width:15% !important">Date de la consultation initiale</th>
                                    <td style="width:35% !important;">
                                        <input class="form-control date" type="text" name="dateOfInitialConsultation"
                                            id="dateOfInitialConsultation" placeholder="<?= _htmlTranslate("Date of Initial Consultation"); ?>"
                                            value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['date_of_initial_consultation']); ?> " />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width:15% !important"><label for="sampleCollectionDate">Date
                                            de prélèvement de l'échantillon <span class="mandatory">*</span></label>
                                    </th>
                                    <td style="width:35% !important;">
                                        <input class="form-control isRequired"
                                            value="<?php echo date('d-M-Y H:i:s', strtotime((string) $covid19Info['sample_collection_date'])); ?>"
                                            type="text" name="sampleCollectionDate" id="sampleCollectionDate"
                                            placeholder="<?= _htmlTranslate("Sample collection date"); ?>"
                                            title="<?= _htmlTranslate("Enter the sample collection date"); ?>" />
                                    </td>
                                    <th scope="row" style="width:15% !important">Échantillon expédié le <span
                                            class="mandatory">*</span> </th>
                                    <td style="width:35% !important;">
                                        <input class="form-control dateTime isRequired" type="text"
                                            name="sampleDispatchedDate" id="sampleDispatchedDate"
                                            placeholder="<?= _htmlTranslate("Sample dispatched on"); ?>"
                                            value="<?php echo date('d-M-Y H:i:s', strtotime((string) $covid19Info['sample_dispatched_datetime'])); ?>" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" colspan="4" style="width:15% !important">Symptômes <span
                                            class="mandatory">*</span> </th>
                                </tr>
                                <tr>
                                    <th scope="row" style="width:15% !important"><label for="asymptomatic">Asymptomatic
                                            <span class="mandatory">*</span></label></th>
                                    <td style="width:35% !important;">
                                        <select name="asymptomatic" id="asymptomatic" class="form-control isRequired"
                                            title="<?= _htmlTranslate("Select whether the patient is asymptomatic"); ?>" onchange="asymptomaticFn(this.value);">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['asymptomatic'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['asymptomatic'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['asymptomatic'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                </tr>
                                <tr class="symptoms"
                                    style="display: <?php echo ($covid19Info['asymptomatic'] == 'yes') ? "none" : "contents"; ?>;">
                                    <td colspan="4">
                                        <table aria-describedby="table" id="symptomsTable"
                                            class="table table-bordered table-striped" aria-hidden="true">
                                            <?php $index = 0;
                                            foreach ($covid19Symptoms as $symptomId => $symptomName) {
                                                $diarrhea = "";
                                                $display = "display:none;";
                                                if ($symptomId == 13) {
                                                    $diarrhea = "diarrhée";
                                                    $display = (isset($covid19SelectedSymptoms[$symptomId]['value']) && $covid19SelectedSymptoms[$symptomId]['value'] == "yes") ? "" : 'display:none;';
                                                } ?>
                                                <tr class="row<?php echo $index; ?>">
                                                    <!-- <td style="display: flex;">
                                                            <label class="radio-inline" style="width:4%;margin-left:0;">
                                                                <input type="checkbox" class="checkSymptoms" id="xsymptom<?php echo $symptomId; ?>" name="symptom[]" value="<?= _escapeRequestValue($symptomId); ?>" title="Veuillez choisir la valeur pour <?php echo $symptomName; ?>" onclick="checkSubSymptoms(this.value,<?= (int) $symptomId; ?>,<?= (int) $index; ?>);">
                                                            </label>
                                                            <label class="radio-inline" for="symptom<?php echo $symptomId; ?>" style="padding-left:17px !important;margin-left:0;"><strong><?php echo $symptomName; ?></strong></label>
                                                        </td> -->
                                                    <th style="width:50%;"><?php echo $symptomName; ?></th>
                                                    <td style="width:50%;">
                                                        <input name="symptomId[]" type="hidden"
                                                            value="<?= _escapeRequestValue($symptomId); ?>">
                                                        <select name="symptomDetected[]"
                                                            id="symptomDetected<?php echo $symptomId; ?>"
                                                            class="form-control <?php echo $diarrhea; ?>"
                                                            title="Veuillez choisir la valeur pour <?php echo $symptomName; ?>"
                                                            style="width:100%">
                                                            <option value=""><?= _translate("-- Select --"); ?> </option>
                                                            <option value='yes' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['value']) && $covid19SelectedSymptoms[$symptomId]['value'] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
                                                            <option value='no' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['value']) && $covid19SelectedSymptoms[$symptomId]['value'] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
                                                            <option value='unknown' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['value']) && $covid19SelectedSymptoms[$symptomId]['value'] == 'unknown') ? "selected='selected'" : ""; ?>> Inconnu </option>
                                                        </select>

                                                        <br>
                                                        <?php
                                                        if ($symptomId == 13) {
                                                            ?>
                                                            <label class="diarrhée-sub" for=""
                                                                style="margin-left:0;<?php echo $display; ?>">Si oui:<br>
                                                                Sanglante?</label>
                                                            <select name="symptomDetails[13][]"
                                                                class="form-control diarrhée-sub"
                                                                style="width:100%;<?php echo $display; ?>">
                                                                <option value=""><?= _translate("-- Select --"); ?> </option>
                                                                <option value='yes' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['sDetails'][0]) && $covid19SelectedSymptoms[$symptomId]['sDetails'][0] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
                                                                <option value='no' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['sDetails'][0]) && $covid19SelectedSymptoms[$symptomId]['sDetails'][0] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
                                                                <option value='unknown' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['sDetails'][0]) && $covid19SelectedSymptoms[$symptomId]['sDetails'][0] == 'unknown') ? "selected='selected'" : ""; ?>> Inconnu </option>
                                                            </select>
                                                            <label class="diarrhée-sub" for=""
                                                                style="margin-left:0;<?php echo $display; ?>">Aqueuse?</label>
                                                            <select name="symptomDetails[13][]"
                                                                class="form-control diarrhée-sub"
                                                                style="width:100%;<?php echo $display; ?>">
                                                                <option value=""><?= _translate("-- Select --"); ?> </option>
                                                                <option value='yes' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['sDetails'][1]) && $covid19SelectedSymptoms[$symptomId]['sDetails'][1] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
                                                                <option value='no' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['sDetails'][1]) && $covid19SelectedSymptoms[$symptomId]['sDetails'][1] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
                                                                <option value='unknown' <?php echo (isset($covid19SelectedSymptoms[$symptomId]['sDetails'][1]) && $covid19SelectedSymptoms[$symptomId]['sDetails'][1] == 'unknown') ? "selected='selected'" : ""; ?>> Inconnu </option>
                                                            </select>
                                                            <label class="diarrhée-sub" for=""
                                                                style="margin-left:0;<?php echo $display; ?>">Nombre De Selles
                                                                Par /24h</label>
                                                            <input type="text" style="<?php echo $display; ?>"
                                                                class="form-control reason-checkbox symptoms-checkbox diarrhée-sub"
                                                                id="" name="symptomDetails[13][]"
                                                                placeholder="<?= _htmlTranslate("Stools per 24 hours"); ?>"
                                                                title="Nombre de selles par /24h"
                                                                value="<?= _escapeRequestValue($covid19SelectedSymptoms[$symptomId]['sDetails'][2]); ?>">

                                                        <?php } ?>
                                                    </td>
                                                </tr>
                                                <?php $index++;
                                            } ?>
                                        </table>
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width:15% !important"><label
                                            for="medicalHistory"></label>Antécédents Médicaux</th>
                                    <td style="width:35% !important;">
                                        <select name="medicalHistory" id="medicalHistory" class="form-control"
                                            title="Antécédents Médicaux">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['medical_history'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['medical_history'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['medical_history'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                </tr>
                                <tr class="comorbidities-row"
                                    style="<?php echo ($covid19Info['medical_history'] != 'yes') ? 'display:none' : ''; ?>">
                                    <td colspan="4">
                                        <table aria-describedby="table" id="comorbiditiesTable"
                                            class="table table-bordered" aria-hidden="true">
                                            <?php $index = 0;
                                            foreach ($covid19Comorbidities as $comorbiditiesId => $comorbiditiesName) { ?>
                                                <tr>
                                                    <th style="width:50%;"><?php echo $comorbiditiesName; ?></th>
                                                    <td style="width:50%;">
                                                        <input name="comorbidityId[]" type="hidden"
                                                            value="<?= _escapeRequestValue($comorbiditiesId); ?>">
                                                        <select name="comorbidityDetected[]"
                                                            class="form-control comorbidity-select"
                                                            title="<?php echo $comorbiditiesName; ?>" style="width:100%">
                                                            <option value=""><?= _translate("-- Select --"); ?> </option>
                                                            <option value='yes' <?php echo (isset($covid19SelectedComorbidities[$comorbiditiesId]) && $covid19SelectedComorbidities[$comorbiditiesId] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
                                                            <option value='no' <?php echo (isset($covid19SelectedComorbidities[$comorbiditiesId]) && $covid19SelectedComorbidities[$comorbiditiesId] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
                                                            <option value='unknown' <?php echo (isset($covid19SelectedComorbidities[$comorbiditiesId]) && $covid19SelectedComorbidities[$comorbiditiesId] == 'unknown') ? "selected='selected'" : ""; ?>> Inconnu </option>
                                                        </select>
                                                    </td>
                                                </tr>
                                                <?php $index++;
                                            } ?>
                                        </table>
                                    </td>
                                </tr>
                            </table>

                            <table aria-describedby="table" class="table" aria-hidden="true">
                                <tr>
                                    <th scope="row" style="width:15% !important"><label
                                            for="recentHospitalization"></label>Avez-vous été hospitalisé durant les 12
                                        derniers mois ? Have you been hospitalized in the past 12 months ? </th>
                                    <td style="width:35% !important;">
                                        <select name="recentHospitalization" id="recentHospitalization"
                                            class="form-control"
                                            title="Avez-vous été hospitalisé durant les 12 derniers mois ? Have you been hospitalized in the past 12 months ? ">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['recent_hospitalization'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['recent_hospitalization'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['recent_hospitalization'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                    <th scope="row" style="width:15% !important"><label
                                            for="patientLivesWithChildren"></label>Habitez-vous avec les enfants ?</th>
                                    <td style="width:35% !important;">
                                        <select name="patientLivesWithChildren" id="patientLivesWithChildren"
                                            class="form-control" title="Habitez-vous avec les enfants ?">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['patient_lives_with_children'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['patient_lives_with_children'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['patient_lives_with_children'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                </tr>

                                <tr>
                                    <th scope="row" style="width:15% !important"><label
                                            for="patientCaresForChildren"></label>Prenez-vous soins des enfants ?</th>
                                    <td style="width:35% !important;">
                                        <select name="patientCaresForChildren" id="patientCaresForChildren"
                                            class="form-control" title="prenez-vous soins des enfants ?">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['patient_cares_for_children'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['patient_cares_for_children'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['patient_cares_for_children'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                    <th scope="row" style="width:15% !important">Avez-vous eu des contacts étroits avec
                                        toute personne une maladie similaire a la vôtre durant ces 3 derniers semaines?
                                    </th>
                                    <td colspan="3">
                                        <select name="closeContacts" id="closeContacts" class="form-control"
                                            title="prenez-vous soins des enfants ?">
                                            <option value="yes" <?php echo ($covid19Info['close_contacts'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['close_contacts'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['close_contacts'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                </tr>
                            </table>
                            <div class="box-header with-border sectionHeader">
                                <h3 class="box-title">
                                    VOYAGE ET CONTACT
                                </h3>
                            </div>
                            <table aria-describedby="table" class="table" aria-hidden="true">
                                <tr>
                                    <th scope="row" style="width: 15% !important;"><label
                                            for="hasRecentTravelHistory">Avez-vous voyagé au cours des 14 derniers jours
                                            ? </label></th>
                                    <td style="width:35% !important;">
                                        <select class="form-control" id="hasRecentTravelHistory"
                                            name="hasRecentTravelHistory"
                                            title="Avez-vous voyagé au cours des 14 derniers jours ?">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['has_recent_travel_history'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['has_recent_travel_history'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['has_recent_travel_history'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                    <th scope="row" style="width: 15% !important;"><label for="countryName">Si oui, dans
                                            quels pays?</label></th>
                                    <td style="width:35% !important;">
                                        <input type="text" value="<?= _escapeRequestValue($covid19Info['travel_country_names']); ?>"
                                            class="form-control" id="countryName" name="countryName"
                                            placeholder="<?= _htmlTranslate("If yes, which countries?"); ?>" title="Si oui, dans quels pays?" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width: 15% !important;"><label for="returnDate">Date de
                                            retour</label></th>
                                    <td style="width:35% !important;">
                                        <input type="text"
                                            value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['travel_return_date']); ?>"
                                            class="form-control date" id="returnDate" name="returnDate"
                                            placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                            title="Date de retour" />
                                    </td>

                                    <th scope="row">Compagnie aérienne</th>
                                    <td><input type="text" class="form-control "
                                            value="<?= _escapeRequestValue($covid19Info['flight_airline']); ?>" id="airline"
                                            name="airline" placeholder="<?= _htmlTranslate("Airline"); ?>" title="Compagnie aérienne"
                                            style="width:100%;" /></td>
                                </tr>
                                <tr>
                                    <th scope="row">Numéro de siège</th>
                                    <td><input type="text" class="form-control "
                                            value="<?= _escapeRequestValue($covid19Info['flight_seat_no']); ?>" id="seatNo"
                                            name="seatNo" placeholder="<?= _htmlTranslate("Seat number"); ?>" title="Numéro de siège"
                                            style="width:100%;" /></td>

                                    <th scope="row">Date et heure d'arrivée</th>
                                    <td><input type="text" class="form-control dateTime"
                                            value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['flight_arrival_datetime'], true); ?>"
                                            id="arrivalDateTime" name="arrivalDateTime"
                                            placeholder="<?= _htmlTranslate("Arrival date and time"); ?>" title="Date et heure d'arrivée"
                                            style="width:100%;" /></td>
                                </tr>
                                <tr>
                                    <th scope="row">Aeroport DE DEPART</th>
                                    <td><input type="text" class="form-control"
                                            value="<?= _escapeRequestValue($covid19Info['flight_airport_of_departure']); ?>"
                                            id="airportOfDeparture" name="airportOfDeparture"
                                            placeholder="<?= _htmlTranslate("Departure airport"); ?>" title="Aeroport DE DEPART"
                                            style="width:100%;" /></td>

                                    <th scope="row">Transit</th>
                                    <td><input type="text" class="form-control"
                                            value="<?= _escapeRequestValue($covid19Info['flight_transit']); ?>" id="transit"
                                            name="transit" placeholder="<?= _htmlTranslate("Transit"); ?>" title="Transit" style="width:100%;" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row">Raison de la visite (le cas échéant)</th>
                                    <td><input type="text" class="form-control"
                                            value="<?= _escapeRequestValue($covid19Info['reason_of_visit']); ?>" id="reasonOfVisit"
                                            name="reasonOfVisit" placeholder="<?= _htmlTranslate("Reason for the visit (if any)"); ?>"
                                            title="Raison de la visite (le cas échéant)" style="width:100%;" /></td>

                                    <th scope="row">Occupation du patient</th>
                                    <td>
                                        <input class="form-control"
                                            value="<?= _escapeRequestValue($covid19Info['patient_occupation']); ?>" type="text"
                                            name="patientOccupation" id="patientOccupation"
                                            placeholder="<?= _htmlTranslate("Patient's occupation"); ?>" title="Occupation du patient" />
                                    </td>
                                </tr>
                                <tr>
                                    <th scope="row" style="width: 15% !important;"><label
                                            for="hasRecentTravelHistory">Patiend fume-t-il? </label></th>
                                    <td style="width:35% !important;">
                                        <select class="form-control" id="doesPatientSmoke" name="doesPatientSmoke"
                                            title="Patiend fume-t-il?">
                                            <option value="">--Select--</option>
                                            <option value="yes" <?php echo ($covid19Info['does_patient_smoke'] == 'yes') ? "selected='selected'" : ""; ?>>Oui</option>
                                            <option value="no" <?php echo ($covid19Info['does_patient_smoke'] == 'no') ? "selected='selected'" : ""; ?>>Non</option>
                                            <option value="unknown" <?php echo ($covid19Info['does_patient_smoke'] == 'unknown') ? "selected='selected'" : ""; ?>>Inconnu</option>
                                        </select>
                                    </td>
                                    <th scope="row"></th>
                                    <td></td>
                                </tr>
                            </table>
                        </div>
                    </div>

                    <form class="form-horizontal" method="post" name="updateCovid19ConfirmatoryRequestForm"
                        id="updateCovid19ConfirmatoryRequestForm" autocomplete="off"
                        action="covid-19-update-result-helper.php">
                        <div class="box box-primary enable-input">
                            <div class="box-body">
                                <div class="box-header with-border">
                                    <h3 class="box-title">Réservé à une utilisation en laboratoire </h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr>
                                        <th scope="row"><label for="">Date de réception de l'échantillon <span
                                                    class="mandatory">*</span></label></th>
                                        <td>
                                            <input type="text" class="form-control isRequired" id="sampleReceivedDate"
                                                name="sampleReceivedDate"
                                                placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                title="<?= _htmlTranslate("Enter the sample received date"); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['sample_received_at_lab_datetime']) ?>"
                                                onchange="" style="width:100%;" />
                                        </td>
                                        <th scope="row"><label for="sampleCondition">Condition de l'échantillon</label>
                                        </th>
                                        <td>
                                            <select class="form-control isRequired" name="sampleCondition"
                                                id="sampleCondition" title="<?= _htmlTranslate("Select the condition of the sample"); ?>">
                                                <option value=''> -- Sélectionner -- </option>
                                                <option value="adequate" <?php echo ($covid19Info['sample_condition'] == 'adequate') ? "selected='selected'" : ""; ?>> Adéquat </option>
                                                <option value="not-adequate" <?php echo ($covid19Info['sample_condition'] == 'not-adequate') ? "selected='selected'" : ""; ?>> Non Adéquat </option>
                                                <option value="autres" <?php echo ($covid19Info['sample_condition'] == 'autres') ? "selected='selected'" : ""; ?>> Autres </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate("Is Sample Rejected?"); ?> <span
                                                class="mandatory">*</span></th>
                                        <td>
                                            <select class="form-control result-focus isRequired" name="isSampleRejected"
                                                id="isSampleRejected" title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
                                                <option value=''> -- Sélectionner -- </option>
                                                <option value="yes" <?php echo ($covid19Info['is_sample_rejected'] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
                                                <option value="no" <?php echo ($covid19Info['is_sample_rejected'] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="show-rejection" style="display:none;">Raison du rejet
                                            <span class="mandatory">*</span>
                                        </th>
                                        <td class="show-rejection" style="display:none;">
                                            <select class="form-control" name="sampleRejectionReason"
                                                id="sampleRejectionReason" title="Raison du rejet">
                                                <option value=""><?= _translate("-- Select --"); ?> </option>
                                                <?php foreach ($rejectionTypeResult as $type) { ?>
                                                    <optgroup
                                                        label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                        <?php
                                                        foreach ($rejectionResult as $reject) {
                                                            if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                                <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($covid19Info['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>>
                                                                    <?= $reject['rejection_reason_name']; ?>
                                                                </option>
                                                            <?php }
                                                        } ?>
                                                    </optgroup>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <th scope="row" class="show-rejection" style="display: none;">Date de rejet<span
                                                class="mandatory">*</span></th>
                                        <td class="show-rejection" style="display: none;"><input
                                                value="<?php echo DateUtility::humanReadableDateFormat($covid19Info['rejection_on']); ?>"
                                                class="form-control date rejection-date" type="text"
                                                name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Rejection date"); ?>"
                                                title="Date de rejet" /></td>
                                    </tr>
                                    <tr>
                                        <td colspan="4">
                                            <table aria-describedby="table" class="table table-bordered table-striped"
                                                aria-hidden="true" id="testNameTable">
                                                <thead>
                                                    <tr>
                                                        <th scope="row" class="text-center">Test non</th>
                                                        <th scope="row" class="text-center">Nom du Testkit (ou) Méthode
                                                            de test utilisée</th>
                                                        <th scope="row" class="text-center">Date de l'analyse</th>
                                                        <th scope="row" class="text-center">Résultat du test</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="testKitNameTable">
                                                    <?php if (!empty($covid19TestInfo)) {
                                                        $testMethod = ["PCR/RT-PCR", "RdRp-SARS Cov-2", "GeneXpert", "Rapid Antigen Test", "other"];
                                                        foreach ($covid19TestInfo as $indexKey => $rows) { ?>
                                                            <tr>
                                                                <td class="text-center"><?= ($indexKey + 1); ?><input
                                                                        type="hidden" name="testId[]"
                                                                        value="<?php echo base64_encode((string) $rows['test_id']); ?>">
                                                                </td>
                                                                <td>
                                                                    <select
                                                                        onchange="otherCovidTestName(this.value,<?= (int) ($indexKey + 1); ?>)"
                                                                        class="form-control test-name-table-input isRequired"
                                                                        id="testName<?= ($indexKey + 1); ?>" name="testName[]"
                                                                        title="<?= sprintf(_htmlTranslate("Enter the test name for row %d"), $indexKey + 1); ?>">
                                                                        <option value="">--Select--</option>
                                                                        <option value="PCR/RT-PCR" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'PCR/RT-PCR') ? "selected='selected'" : ""; ?>>PCR/RT-PCR</option>
                                                                        <option value="RdRp-SARS Cov-2" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'RdRp-SARS Cov-2') ? "selected='selected'" : ""; ?>>RdRp-SARS Cov-2
                                                                        </option>
                                                                        <option value="GeneXpert" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'GeneXpert') ? "selected='selected'" : ""; ?>>GeneXpert</option>
                                                                        <option value="Rapid Antigen Test" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'Rapid Antigen Test') ? "selected='selected'" : ""; ?>>Rapid Antigen Test
                                                                        </option>
                                                                        <option value="other" <?php echo (isset($rows['test_name']) && $rows['test_name'] == 'other') ? "selected='selected'" : ""; ?>>Others</option>
                                                                    </select>
                                                                    <?php $show = (isset($rows['test_name']) && $rows['test_name'] == 'other') ? "block" : "none";
                                                                    $value = '';
                                                                    if (!in_array($rows['test_name'], $testMethod)) {
                                                                        $value = 'value="' . $rows['test_name'] . '"';
                                                                        $show = "block";
                                                                    } else {
                                                                        $show = "none";
                                                                    } ?>
                                                                    <input <?php echo $value; ?> type="text"
                                                                        name="testNameOther[]"
                                                                        id="testNameOther<?= ($indexKey + 1); ?>"
                                                                        class="form-control  testInputOther<?= ($indexKey + 1); ?>"
                                                                        title="<?= sprintf(_htmlTranslate("Enter the test name for row %d"), $indexKey + 1); ?>"
                                                                        placeholder="<?= sprintf(_translate("Enter the name of the test %d"), $indexKey + 1); ?>"
                                                                        style="display: <?php echo $show; ?>;margin-top: 10px;" />
                                                                </td>
                                                                <td><input type="text"
                                                                        value="<?php echo DateUtility::humanReadableDateFormat($rows['sample_tested_datetime'], true); ?>"
                                                                        name="testDate[]" id="testDate<?= ($indexKey + 1); ?>"
                                                                        class="form-control test-name-table-input dateTime isRequired"
                                                                        placeholder="<?= _htmlTranslate("Tested on"); ?>"
                                                                        title="<?= sprintf(_htmlTranslate("Enter the test date for row %d"), $indexKey + 1); ?>" />
                                                                </td>
                                                                <td><select
                                                                        class="form-control test-result test-name-table-input result-focus isRequired"
                                                                        name="testResult[]"
                                                                        id="testResult<?= ($indexKey + 1); ?>"
                                                                        title="<?= sprintf(_htmlTranslate("Select the result for row %d"), $indexKey + 1); ?>">
                                                                        <option value=''> -- Sélectionner -- </option>
                                                                        <?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?>
                                                                            <option value="<?= _escapeRequestValue($c19ResultKey); ?>" <?php echo ($rows['result'] == $c19ResultKey) ? "selected='selected'" : ""; ?>>
                                                                                <?php echo $c19ResultValue; ?>
                                                                            </option>
                                                                        <?php } ?>
                                                                    </select>
                                                                </td>
                                                                <td style="vertical-align:middle;text-align: center;">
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
                                                    } else { ?>
                                                        <tr>
                                                            <td class="text-center">1</td>
                                                            <td>
                                                                <select onchange="otherCovidTestName(this.value,1)"
                                                                    class="form-control test-name-table-input isRequired"
                                                                    id="testName1" name="testName[]"
                                                                    title="Veuillez saisir le nom du test pour les lignes 1">
                                                                    <option value="">--Select--</option>
                                                                    <option value="PCR/RT-PCR">PCR/RT-PCR</option>
                                                                    <option value="RdRp-SARS Cov-2">RdRp-SARS Cov-2</option>
                                                                    <option value="GeneXpert">GeneXpert</option>
                                                                    <option value="Rapid Antigen Test">Rapid Antigen Test
                                                                    </option>
                                                                    <option value="other">Others</option>
                                                                </select>
                                                                <input type="text" name="testNameOther[]"
                                                                    id="testNameOther1" class="form-control testInputOther1"
                                                                    title="Veuillez saisir le nom du test pour les lignes 1"
                                                                    placeholder="<?= _htmlTranslate("Test name"); ?>"
                                                                    style="display: none;margin-top: 10px;" />
                                                            </td>
                                                            <td><input type="text" name="testDate[]" id="testDate1"
                                                                    class="form-control test-name-table-input dateTime isRequired"
                                                                    placeholder="<?= _htmlTranslate("Tested on"); ?>"
                                                                    title="Veuillez saisir le test pour la ligne 1" /></td>
                                                            <td><select
                                                                    class="form-control test-result test-name-table-input isRequired"
                                                                    name="testResult[]" id="testResult1"
                                                                    title="Veuillez sélectionner le résultat pour la ligne 1">
                                                                    <option value=''> -- Sélectionner -- </option>
                                                                    <?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?>
                                                                        <option value="<?= _escapeRequestValue($c19ResultKey); ?>">
                                                                            <?php echo $c19ResultValue; ?>
                                                                        </option>
                                                                    <?php } ?>
                                                                </select>
                                                            </td>
                                                            <td style="vertical-align:middle;text-align: center;">
                                                                <a class="btn btn-xs btn-primary test-name-table"
                                                                    href="javascript:void(0);" onclick="addTestRow();"><em
                                                                        class="fa-solid fa-plus"></em></a>&nbsp;
                                                                <a class="btn btn-xs btn-default test-name-table"
                                                                    href="javascript:void(0);"
                                                                    onclick="removeTestRow(this.parentNode.parentNode);"><em
                                                                        class="fa-solid fa-minus"></em></a>
                                                            </td>
                                                        </tr>
                                                    <?php } ?>
                                                </tbody>
                                                <tfoot>
                                                    <tr>
                                                        <th scope="row" colspan="3" class="text-right">Résultat final
                                                        </th>
                                                        <td>
                                                            <select class="form-control result-focus isRequired"
                                                                name="result" id="result" title="<?= _htmlTranslate("Select the final result"); ?>">
                                                                <option value=''> -- Sélectionner -- </option>
                                                                <?php foreach ($covid19Results as $c19ResultKey => $c19ResultValue) { ?>
                                                                    <option value="<?= _escapeRequestValue($c19ResultKey); ?>" <?php echo ($covid19Info['result'] == $c19ResultKey) ? "selected='selected'" : ""; ?>>
                                                                        <?php echo $c19ResultValue; ?>
                                                                    </option>
                                                                <?php } ?>
                                                            </select>
                                                        </td>
                                                    </tr>
                                                </tfoot>
                                            </table>
                                        </td>
                                    </tr>
                                    <?php $otherDiseases = (isset($covid19Info['result']) && $covid19Info['result'] != 'positive' && !empty($covid19TestInfo)) ? 'display' : 'none'; ?>
                                    <tr>
                                        <th scope="row" class="other-diseases"
                                            style="display: <?php echo $otherDiseases; ?>;"><label
                                                for="otherDiseases">Autres maladies<span
                                                    class="mandatory">*</span></label></th>
                                        <td class="other-diseases" style="display: <?php echo $otherDiseases; ?>;">
                                            <select name="otherDiseases" id="otherDiseases" class="form-control"
                                                title="Autres maladies">
                                                <option value="">--Select--</option>
                                                <optgroup label="Coronavirus">
                                                    <option value="E-Sars-CoV" <?php echo ($covid19Info['other_diseases'] == 'E-Sars-CoV') ? "selected='selected'" : ""; ?>>E-Sars-CoV</option>
                                                    <option value="N-Sars-Cov" <?php echo ($covid19Info['other_diseases'] == 'N-Sars-Cov') ? "selected='selected'" : ""; ?>>N-Sars-Cov</option>
                                                    <option value="Other respiratory pathogens" <?php echo ($covid19Info['other_diseases'] == 'Other respiratory pathogens') ? "selected='selected'" : ""; ?>>Autres Pathogens Respiratories
                                                    </option>
                                                    <option value="Other Coronavirus" <?php echo ($covid19Info['other_diseases'] == 'Other Coronavirus') ? "selected='selected'" : ""; ?>>Autres Coronavirus</option>
                                                </optgroup>
                                                <optgroup label="Influenza">
                                                    <option value="A/H1N1pdm09" <?php echo ($covid19Info['other_diseases'] == 'A/H1N1pdm09') ? "selected='selected'" : ""; ?>>A/H1N1pdm09</option>
                                                    <option value="A/H3N2" <?php echo ($covid19Info['other_diseases'] == 'A/H3N2') ? "selected='selected'" : ""; ?>>A/H3N2</option>
                                                    <option value="A/H5N1" <?php echo ($covid19Info['other_diseases'] == 'A/H5N1') ? "selected='selected'" : ""; ?>>A/H5N1</option>
                                                    <option value="B/Yan" <?php echo ($covid19Info['other_diseases'] == 'B/Yan') ? "selected='selected'" : ""; ?>>B/Yan</option>
                                                    <option value="B/Vic" <?php echo ($covid19Info['other_diseases'] == 'B/Vic') ? "selected='selected'" : ""; ?>>B/Vic</option>
                                                </optgroup>
                                            </select>
                                        </td>
                                        <th scope="row" class="change-reason" style="display: none;">Raison du
                                            changement<span class="mandatory">*</span></th>
                                        <td class="change-reason" style="display: none;"><textarea
                                                name="reasonForChanging" id="reasonForChanging" class="form-control"
                                                placeholder="<?= _htmlTranslate("Reason for the change"); ?>"
                                                title="Raison du changement"></textarea></td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Revu par</th>
                                        <td>
                                            <select name="reviewedBy" id="reviewedBy"
                                                class="select2 isRequired form-control" title="<?= _htmlTranslate("Select who reviewed the result"); ?>"
                                                style="width: 100%;">
                                                <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['result_reviewed_by'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                        <th scope="row">Date de Revu</th>
                                        <td><input type="text"
                                                value="<?= _escapeRequestValue($covid19Info['result_reviewed_datetime']); ?>"
                                                name="reviewedOn" id="reviewedOn"
                                                class="dateTime disabled-field form-control isRequired"
                                                placeholder="<?= _htmlTranslate("Review date"); ?>" title="<?= _htmlTranslate("Enter the review date"); ?>" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Le résultat est-il autorisé?</th>
                                        <td>
                                            <select name="isResultAuthorized" id="isResultAuthorized"
                                                class="disabled-field form-control isRequired"
                                                title="<?= _htmlTranslate("Select whether the result is authorized"); ?>" style="width:100%">
                                                <option value=""><?= _translate("-- Select --"); ?> </option>
                                                <option value='yes' <?php echo ($covid19Info['is_result_authorised'] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
                                                <option value='no' <?php echo ($covid19Info['is_result_authorised'] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
                                            </select>
                                        </td>
                                        <th scope="row">Approuvé par</th>
                                        <td>
                                            <select name="approvedBy" id="approvedBy" class="select2 form-control"
                                                title="<?= _htmlTranslate("Select who approved the result"); ?>" style="width: 100%;">
                                                <?= $general->generateSelectOptions($labTechniciansResults, $covid19Info['result_approved_by'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row">Approuvé le</th>
                                        <td>
                                            <input type="text" name="approvedOn" id="approvedOn"
                                                value="<?php echo date('d-M-Y H:i:s', strtotime((string) $covid19Info['result_approved_datetime'])); ?>"
                                                class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>"
                                                title="<?= _htmlTranslate("Enter the approval date"); ?>" />
                                        </td>
                                        <th scope="row"></th>
                                        <td></td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                        <div class="box-footer">
                            <a class="btn btn-primary" href="javascript:void(0);"
                                onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
                            <input type="hidden" id="sampleCode" name="sampleCode"
                                value="<?= _escapeRequestValue($covid19Info[$sampleCode]); ?>" />
                            <input type="hidden" name="patientId" id="patientId"
                                value="<?= _escapeRequestValue($covid19Info['patient_id']); ?>" />
                            <input type="hidden" name="revised" id="revised" value="no" />
                            <input type="hidden" name="formId" id="formId" value="7" />
                            <input type="hidden" name="deletedRow" id="deletedRow" value="" />
                            <input type="hidden" name="covid19SampleId" id="covid19SampleId"
                                value="<?= _escapeRequestValue($covid19Info['covid19_id']); ?>" />
                            <input type="hidden" name="sampleCodeCol" id="sampleCodeCol"
                                value="<?= _escapeRequestValue($covid19Info['sample_code']); ?>" />
                            <input type="hidden" name="oldStatus" id="oldStatus"
                                value="<?= _escapeRequestValue($covid19Info['result_status']); ?>" />
                            <input type="hidden" name="provinceCode" id="provinceCode" />
                            <input type="hidden" name="provinceId" id="provinceId" />
                            <input type="hidden" name="labId" id="labId" value="<?= _escapeRequestValue($covid19Info['lab_id']); ?>" />
                            <a href="/covid-19/results/covid-19-manual-results.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
                        </div>
                        <!-- /.box-footer -->
                    </form>

                </div>
                <!-- /.box-body -->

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
        if ($.trim(pName) != '') {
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
            $("#facilityId").select2("val", "");
            $("#district").html("<option value=''> -- Sélectionner -- </option>");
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
            $("#facilityId").html("<option value=''> -- Sélectionner -- </option>");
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

        checkIsResultAuthorized();


        $("#provinceCode").val($("#province").find(":selected").attr("data-code"));
        $("#provinceId").val($("#province").find(":selected").attr("data-province-id"));
        flag = deforayValidator.init({
            formId: 'updateCovid19ConfirmatoryRequestForm'
        });
        if (flag) {
            document.getElementById('updateCovid19ConfirmatoryRequestForm').submit();
        }
    }


    $('#isResultAuthorized').change(function (e) {
        checkIsResultAuthorized();
    });



    $(document).ready(function () {

        checkIsResultAuthorized();

        $("#sampleCollectionDate").datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            timeFormat: "HH:mm",
            maxDate: "Today",
            onSelect: function (date) {
                var dt2 = $('#sampleDispatchedDate');
                var startDate = $(this).datetimepicker('getDate');
                var minDate = $(this).datetimepicker('getDate');
                ////dt2.datetimepicker('setDate', minDate);
                startDate.setDate(startDate.getDate() + 1000000);
                dt2.datetimepicker('option', 'maxDate', "Today");
                dt2.datetimepicker('option', 'minDate', minDate);
                dt2.datetimepicker('option', 'minDateTime', minDate);
            }
        });
        $('#sampleDispatchedDate').datetimepicker({
            changeMonth: true,
            changeYear: true,
            dateFormat: '<?= _jsStringEscape($_SESSION['jsDateFieldFormat'] ?? 'dd-M-yy'); ?>',
            timeFormat: "HH:mm",
            yearRange: "-100:+100",
        });
        <?php if (count($covid19TestInfo) > 0) { ?>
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
        <?php } ?>

        $('#facilityId').select2({
            placeholder: "Select Clinic/Health Center"
        });
        $('#district').select2({
            placeholder: "District"
        });
        $('#province').select2({
            placeholder: "Province"
        });
        $('#labId').select2({
            placeholder: "Select Nom du laboratoire"
        });
        $('#patientNationality').select2({
            placeholder: "Nationalité du patient"
        });
        getfacilityProvinceDetails($("#facilityId").val());
        <?php if (isset($covid19Info['mother_treatment']) && in_array('Other', $covid19Info['mother_treatment'])) { ?>
            $('#motherTreatmentOther').prop('disabled', false);
        <?php } ?>

        <?php if (!empty($covid19Info['mother_vl_result'])) { ?>
            updateMotherViralLoad();
        <?php } ?>
        $('#medicalHistory').change(function (e) {
            if ($(this).val() == "yes") {
                $('.comorbidities-row').show();
            } else {
                $('.comorbidities-row').hide();
            }
        });
        <?php if (isset($covid19Info['result']) && $covid19Info['result'] != "") { ?>
            $("#updateCovid19ConfirmatoryRequestForm :input").prop("disabled", true);
            $("#updateCovid19ConfirmatoryRequestForm :input").removeClass("isRequired");
            $('.submit-btn').remove();
        <?php } else { ?>
            $('.disabledForm input, .disabledForm select , .disabledForm textarea, .test-name-table-input').attr('disabled', true);
            $('.test-name-table-input').prop('disabled', true);
        <?php } ?>

        $('.enable-input input, .enable-input select , .enable-input textarea').attr('disabled', false);
        $('#sampleCode').attr('disabled', false);


        <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).change('.test-result, #result', function (e) {
                checkPostive();
            });
            checkPostive();
        <?php } else { ?>
            $('#result').addClass('isRequired');
            $('#isResultAuthorized').val('yes');
        <?php } ?>
        if ($('#result').val() != "") {
            $('#isResultAuthorized').val('yes');
        }
        <?php $index = 0;
        if (!empty($covid19Symptoms)) {
            foreach ($covid19Symptoms as $symptomId => $symptomName) {
                if ($covid19SelectedSymptoms[$symptomId] == "yes") { ?>
                    checkSubSymptoms($('#symptom<?php echo _jsStringEscape($symptomId); ?>').val(), <?php echo $symptomId; ?>, <?php echo $index; ?>);
                <?php }
                $index++;
            }
        } ?>

        <?php $index = 0;
        if (!empty($covid19ReasonsForTesting)) {
            foreach ($covid19ReasonsForTesting as $reasonId => $responseName) { ?>
                checkSubResponse($('#symptomDetected<?php echo _jsStringEscape($reasonId); ?>').val(), <?php echo $reasonId; ?>, <?php echo $index; ?>);
                <?php $index++;
            }
        } ?>

        $("#patientProvince").select2({
            placeholder: "Entrez le province du patient",
            minimumInputLength: 0,
            width: '100%',
            allowClear: true,
            ajax: {
                placeholder: "Tapez le nom du province à rechercher",
                url: "/covid-19/requests/get-province-district-list.php",
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        type: 'province',
                        q: params.term, // search term
                        page: params.page
                    };
                },
                processResults: function (data, params) {
                    params.page = params.page || 1;
                    return {
                        results: data.result,
                        pagination: {
                            more: (params.page * 30) < data.total_count
                        }
                    };
                },
                //cache: true
            },
            escapeMarkup: function (markup) {
                return select2Text(markup);
            }
        });

        $("#patientProvince").change(function () {
            $.blockUI();
            var pName = $(this).val();
            if ($.trim(pName) != '') {
                $.post("/covid-19/requests/get-province-district-list.php", {
                    pName: pName,
                },
                    function (data) {
                        if (data != "") {
                            $("#patientZone").html(data);
                        }
                    });
            }
            $.unblockUI();
        });

        $("#patientDistrict").select2({
            placeholder: "Entrez le Zone de Santé du patient",
            minimumInputLength: 0,
            width: '100%',
            allowClear: true,
            ajax: {
                placeholder: "Tapez le Zone de Santé à rechercher",
                url: "/covid-19/requests/get-province-district-list.php",
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        zName: $("#patientZone").val(),
                        type: 'district',
                        q: params.term, // search term
                        page: params.page
                    };
                },
                processResults: function (data, params) {
                    params.page = params.page || 1;
                    return {
                        results: data.result,
                        pagination: {
                            more: (params.page * 30) < data.total_count
                        }
                    };
                },
                //cache: true
            },
            escapeMarkup: function (markup) {
                return select2Text(markup);
            }
        });

        $("#patientZone").select2({
            placeholder: "Entrez le commune du patient",
            minimumInputLength: 0,
            width: '100%',
            allowClear: true,
            ajax: {
                placeholder: "Tapez le nom du commune à rechercher",
                url: "/covid-19/requests/get-province-district-list.php",
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        pName: $("#patientProvince").val(),
                        type: 'zone',
                        q: params.term, // search term
                        page: params.page
                    };
                },
                processResults: function (data, params) {
                    params.page = params.page || 1;
                    return {
                        results: data.result,
                        pagination: {
                            more: (params.page * 30) < data.total_count
                        }
                    };
                },
                //cache: true
            },
            escapeMarkup: function (markup) {
                return select2Text(markup);
            }
        });

        $("#patientZone").change(function () {
            $.blockUI();
            var zName = $(this).val();
            if ($.trim(zName) != '') {
                $.post("/covid-19/requests/get-province-district-list.php", {
                    zName: zName,
                },
                    function (data) {
                        if (data != "") {
                            $("#patientDistrict").html(data);
                        }
                    });
            }
            $.unblockUI();
        });
    });

    function checkSubSymptoms(obj, parent, row, sub = "") {
        if (obj.value != '') {
            $.post("/covid-19/requests/get-symptoms-by-parent-id.php", {
                symptomParent: parent,
                from: 'update-result',
                covid19Id: <?php echo $covid19Info['covid19_id']; ?>
            },
                function (data) {
                    if (data != "") {
                        if ($('.hide-symptoms').hasClass('symptomRow' + parent)) {
                            $('.symptomRow' + parent).remove();
                        }
                        $(".row" + row).after(data);
                    }
                });
        } else {
            $('.symptomRow' + parent).remove();
        }
    }

    function checkSubResponse(val, parent, row) {
        if (val == 'yes') {
            $.post("/covid-19/requests/get-response-by-parent-id.php", {
                responseParent: parent,
                covid19Id: <?php echo $covid19Info['covid19_id']; ?>
            },
                function (data) {
                    if (data != "") {
                        $("#responseTable").find("tr:eq(" + row + ")").after(data);
                        $(".reason-input").prop("disabled", true);
                    }
                });
        } else {
            $('.responseRow' + parent).remove();
        }
    }

    function addTestRow() {
        let rowString = `<tr>
                    <td class="text-center">${tableRowId}</td>
                    <td>
                    <select onchange="otherCovidTestName(this.value,${tableRowId})" class="form-control test-name-table-input" id="testName${tableRowId}" name="testName[]" title="<?= _jsTranslate("Enter the name of the Testkit (or) Test Method used"); ?>">
                    <option value="">--Select--</option>
                    <option value="PCR/RT-PCR">PCR/RT-PCR</option>
                    <option value="RdRp-SARS Cov-2">RdRp-SARS Cov-2</option>
                    <option value="GeneXpert">GeneXpert</option>
                    <option value="Rapid Antigen Test">Rapid Antigen Test</option>
                    <option value="other">Others</option>
                </select>
                <input type="text" name="testNameOther[]" id="testNameOther${tableRowId}" class="form-control testInputOther' + tableRowId + '" title="<?= _jsTranslate("Enter the name of the Testkit (or) Test Method used"); ?>" placeholder="<?= _jsTranslate("Test kit or test method used"); ?>" style="display: none;margin-top: 10px;" />
            </td>
            <td><input type="text" name="testDate[]" id="testDate${tableRowId}" class="form-control test-name-table-input dateTime" placeholder="<?= _jsTranslate("Tested on"); ?>" title="<?= _jsTranslate("Enter the test date for row"); ?> ${tableRowId}" /></td>
            <td>
                <select class="form-control test-result test-name-table-input" name="testResult[]" id="testResult${tableRowId}" title="<?= _jsTranslate("Select the result"); ?>"><?= _jsStringEscape($general->generateSelectOptions($covid19Results, null, '-- Sélectionner --')); ?></select>
            </td>
            <td style="vertical-align:middle;text-align: center;">
                <a class="btn btn-xs btn-primary test-name-table" href="javascript:void(0);" onclick="addTestRow(this);"><em class="fa-solid fa-plus"></em></a>&nbsp;
                <a class="btn btn-xs btn-default test-name-table" href="javascript:void(0);" onclick="removeTestRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>
            </td>
        </tr>`;

        $("#testKitNameTable").append(rowString);



        <?php if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') { ?>
            $(document).change('.test-result, #result', function (e) {
                checkPostive();
            });
            checkPostive();
        <?php } ?>
        showcomorbidities();
    }

    function removeTestRow(el) {
        $(el).fadeOut("slow", function () {
            el.parentNode.removeChild(el);
            rl = document.getElementById("testKitNameTable").rows.length;
            if (rl == 0) {
                tableRowId = 0;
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
                    $('#result,.disabled-field').addClass('isRequired');
                }
                if (itemLength[i].value != '') {
                    $('#labId').addClass('isRequired');
                }
            }
        }
    <?php } ?>

    function checkIsResultAuthorized() {
        if ($('#isResultAuthorized').val() == 'yes') {
            $('#approvedBy,#approvedOn').prop('disabled', false);
            $('#approvedBy,#approvedOn').removeClass('disabled');
            $('#approvedBy,#approvedOn').addClass('isRequired');
        } else {
            $('#approvedBy,#approvedOn').val('');
            $('#approvedBy,#approvedOn').prop('disabled', true);
            $('#approvedBy,#approvedOn').addClass('disabled');
            $('#approvedBy,#approvedOn').removeClass('isRequired');
        }
    }

    function otherCovidTestName(val, id) {
        if (val == 'other') {
            $('.testInputOther' + id).show();
        } else {
            $('.testInputOther' + id).hide();
        }
    }

    function checkSubReason(obj, show) {
        $('.checkbox').prop("checked", false);
        if ($(obj).prop("checked", true)) {
            $('.' + show).show();
            $('.' + show).removeClass('hide-reasons');
            $('.hide-reasons').hide();
            $('.' + show).addClass('hide-reasons');
        }
    }
</script>