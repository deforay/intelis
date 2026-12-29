<?php

// imported in eid-edit-request.php based on country in global config

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\EidService;
use App\Utilities\DateUtility;


// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());


/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);

// A protocol the list does not hold was typed for "other".
$arvProtocol = EidService::arvProtocol($eidInfo['mother_arv_protocol']);
$arvProtocolIsOther = $arvProtocol !== null && !in_array($arvProtocol, EidService::MOTHER_ARV_PROTOCOLS, true);
$eidResults = $eidService->getEidResults();


// Getting the list of Provinces, Districts and Facilities

$rKey = '';
if ($general->isSTSInstance()) {
    $sampleCodeKey = 'remote_sample_code_key';
    $sampleCode = 'remote_sample_code';
    if (!empty($eidInfo['remote_sample']) && $eidInfo['remote_sample'] == 'yes') {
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
$facility = $general->generateSelectOptions($healthFacilities, $eidInfo['facility_id'], '-- Select --');

$eidInfo['mother_treatment'] = isset($eidInfo['mother_treatment']) ? explode(",", (string) $eidInfo['mother_treatment']) : [];
if (isset($eidInfo['facility_id']) && $eidInfo['facility_id'] > 0) {
    $facilityQuery = "SELECT * FROM facility_details WHERE facility_id= ? AND status='active'";
    $facilityResult = $db->rawQuery($facilityQuery, [$eidInfo['facility_id']]);
}

$specimenTypeResult = $eidService->getEidSampleTypes();
$ageInfo = "";
if (empty($eidInfo['child_dob']) && empty($eidInfo['child_age'])) {
    $ageInfo = "ageUnreported";
}
$facilityId = $eidInfo['facility_id'];
$reqClinicianList = $general->getDataByTableAndFields("form_eid", ["clinician_name", "clinician_name"], true, "facility_id= $facilityId ");

?>


<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em>
            <?php echo _translate("EARLY INFANT DIAGNOSIS (EID) LABORATORY REQUEST FORM"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
            <li class="active"><?php echo _translate("Add EID Request"); ?></li>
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
                <form class="form-horizontal" method="post" name="editEIDRequestForm" id="editEIDRequestForm"
                    autocomplete="off" action="eid-edit-request-helper.php">
                    <div class="box-body">
                        <div class="box box-default">
                            <div class="box-body">
                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate('HEALTH FACILITY INFORMATION'); ?></h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title" style="font-size:1em;">
                                        <?= _translate('To be filled by requesting Clinician/Nurse'); ?>
                                    </h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">

                                    <tr>
                                        <?php if ($general->isSTSInstance()) { ?>
                                            <td><label for="sampleCode"><?= _translate('Sample ID'); ?> </label></td>
                                            <td>
                                                <span id="sampleCodeInText"
                                                    style="width:100%;border-bottom:1px solid #333;"><?php echo $eidInfo[$sampleCode]; ?></span>
                                                <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode"
                                                    name="sampleCode" value="<?= _escapeRequestValue($eidInfo[$sampleCode]); ?>" />
                                            </td>
                                        <?php } else { ?>
                                            <td><label for="sampleCode"><?= _translate('Sample ID'); ?> </label><span
                                                    class="mandatory">*</span></td>
                                            <td>
                                                <input type="text" readonly value="<?= _escapeRequestValue($eidInfo[$sampleCode]); ?>"
                                                    class="form-control isRequired" id="sampleCode" name="sampleCode"
                                                    placeholder="<?= _htmlTranslate('Sample ID'); ?>"
                                                    title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>"
                                                    style="width:100%;" onchange="" />
                                            </td>
                                        <?php } ?>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                    <tr>
                                        <td style="width:25%"><label for="province"><?= _translate('Region'); ?>
                                            </label><span class="mandatory">*</span></br>
                                            <select class="form-control isRequired" name="province" id="province"
                                                title="<?= _htmlTranslate("Select province"); ?>" onchange="getfacilityDetails(this);"
                                                style="width:100%;">
                                                <?php echo $province; ?>
                                            </select>
                                        </td>
                                        <td style="width:25%"><label for="district"><?= _translate('District'); ?>
                                            </label><span class="mandatory">*</span><br>
                                            <select class="form-control isRequired" name="district" id="district"
                                                title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
                                                onchange="getfacilityDistrictwise(this);">
                                                <option value=""> <?= _translate('-- Select --'); ?> </option>
                                            </select>
                                        </td>
                                        <td style="width:25%"><label for="facilityId"><?= _translate('Facility'); ?>
                                            </label><span class="mandatory">*</span><br>
                                            <select class="form-control isRequired " name="facilityId" id="facilityId"
                                                title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;"
                                                onchange="getfacilityProvinceDetails(this),fillFacilityDetails();">
                                                <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                <?php //echo $facility;
                                                foreach ($healthFacilitiesAllColumns as $hFacility) {
                                                    ?>
                                                    <option value="<?= _escapeRequestValue($hFacility['facility_id']); ?>" <?php echo ($eidInfo['facility_id'] == $hFacility['facility_id']) ? "selected='selected'" : ""; ?>
                                                        data-code="<?php echo $hFacility['facility_code']; ?>">
                                                        <?php echo $hFacility['facility_name']; ?>
                                                    </option>
                                                    <?php
                                                }
                                                ?>
                                            </select>
                                        </td>
                                        <td style="width:25%">
                                            <label for="facilityCode"><?= _translate('Facility Code'); ?> </label><br>
                                            <input type="text" class="form-control" style="width:100%;"
                                                name="facilityCode" id="facilityCode"
                                                placeholder="<?= _htmlTranslate('Clinic/Health Center Code'); ?>"
                                                title="<?= _htmlTranslate('Enter clinic/health center code'); ?>"
                                                value="<?= _escapeRequestValue($facilityResult[0]['facility_code']); ?>">
                                        </td>
                                    </tr>

                                    <tr>
                                        <td style="width:25%">
                                            <label for="fundingSource"><?= _translate('Project Name'); ?> </label><br>
                                            <select class="form-control" name="fundingSource" id="fundingSource"
                                                title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
                                                <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                <?php
                                                foreach ($fundingSourceList as $fundingSource) {
                                                    ?>
                                                    <option
                                                        value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>"
                                                        <?php echo ($fundingSource['funding_source_id'] == $eidInfo['funding_source']) ? 'selected="selected"' : ''; ?>>
                                                        <?= $fundingSource['funding_source_name']; ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td style="width:25%">
                                            <label for="implementingPartner"><?= _translate('Implementing Partner'); ?>
                                            </label><br>

                                            <select class="form-control" name="implementingPartner"
                                                id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>"
                                                style="width:100%;">
                                                <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                <?php
                                                foreach ($implementingPartnerList as $implementingPartner) {
                                                    ?>
                                                    <option
                                                        value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>"
                                                        <?php echo ($implementingPartner['i_partner_id'] == $eidInfo['implementing_partner']) ? 'selected="selected"' : ''; ?>>
                                                        <?= $implementingPartner['i_partner_name']; ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td style="width:25%">
                                            <label for="labId"><?= _translate('Lab Name'); ?> <span
                                                    class="mandatory">*</span></label>
                                            <select name="labId" id="labId" class="form-control isRequired"
                                                title="<?= _htmlTranslate('Select Testing Lab name'); ?>"
                                                style="width:100%;">
                                                <?= $general->generateSelectOptions($testingLabs, $eidInfo['lab_id'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                    </tr>
                                </table>
                                <br>
                                <hr style="border: 1px solid #ccc;">

                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("CHILD'S IDENTIFICATION"); ?></h3>
                                    &nbsp;&nbsp;&nbsp;
                                    <input style="width:30%;" type="text" name="childIdNo" id="childIdNo" class=""
                                        placeholder="<?= _htmlTranslate('Enter Infant Identification Number or Child Name'); ?>"
                                        title="<?= _htmlTranslate('Enter ART number or patient name'); ?>" />&nbsp;&nbsp;
                                    <a style="margin-top:-0.35%;" href="javascript:void(0);"
                                        class="btn btn-default btn-sm"
                                        onclick="showPatientList($('#childIdNo').val(), 0);"><em
                                            class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a>
                                        <span
                                        id="showEmptyResult"
                                        style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;<?= _translate('No Patient Found'); ?></strong></span>

                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">

                                    <tr class="encryptPIIContainer">
                                        <th scope="row" style="width:15% !important"><label
                                                for="childId"><?= _translate('Encrypt PII'); ?> </label></th>
                                        <td>
                                            <select name="encryptPII" id="encryptPII" class="form-control"
                                                title="<?= _htmlTranslate('Encrypt PII'); ?>">
                                                <option value=""><?= _translate('--Select--'); ?></option>
                                                <option value="no" <?= $eidInfo['is_encrypted'] == "no" ? "selected" : ""; ?>><?= _translate('No'); ?></option>
                                                <option value="yes" <?= $eidInfo['is_encrypted'] == "yes" ? "selected" : ""; ?>><?= _translate('Yes'); ?></option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important"><label
                                                for="childId"><?= _translate('CRVS file name'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control isRequired patientId" id="childId"
                                                name="childId"
                                                placeholder="<?= _htmlTranslate('Infant Identification (Patient)'); ?>"
                                                title="<?= _htmlTranslate('Enter Exposed Infant Identification'); ?>"
                                                style="width:100%;" value="<?= _escapeRequestValue($eidInfo['child_id']); ?>"
                                                onchange="" />
                                        </td>
                                        <th scope="row" style="width:15% !important"><label
                                                for="childName"><?= _translate('Infant name'); ?> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control " id="childName" name="childName"
                                                placeholder="<?= _htmlTranslate('Infant name'); ?>"
                                                title="<?= _htmlTranslate('Enter Infant Name'); ?>"
                                                style="width:100%;"
                                                value="<?= htmlspecialchars((string) $eidInfo['child_name']); ?>"
                                                onchange="" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="childDob"><?= _translate('Date of Birth'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td>
                                            <input type="text" class="form-control date" id="childDob" name="childDob"
                                                placeholder="<?= _htmlTranslate('Date of birth'); ?>"
                                                title="<?= _htmlTranslate('Enter Date of birth'); ?>"
                                                style="width:100%;"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['child_dob']) ?>"
                                                onchange="calculateAgeInMonths();" <?php if ($ageInfo === "ageUnreported") {
                                                    echo "readonly";
                                                } ?> />
                                            <input type="checkbox" name="ageUnreported" id="ageUnreported"
                                                onclick="updateAgeInfo();" <?php if ($ageInfo === "ageUnreported") {
                                                    echo "checked='checked'";
                                                } ?> /> <label
                                                for="dob"><?= _translate('Unreported'); ?> </label>
                                        </td>
                                        <th scope="row"><?= _translate('Infant Age (months)'); ?></th>
                                        <td><input type="number" max=24 maxlength="2"
                                                oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))"
                                                class="form-control " id="childAge" name="childAge"
                                                placeholder="<?= _htmlTranslate('Age'); ?>"
                                                title="<?= _htmlTranslate('Age'); ?>" style="width:100%;" onchange=""
                                                value="<?= htmlspecialchars((string) $eidInfo['child_age']); ?>" <?php if ($ageInfo === "ageUnreported") {
                                                       echo "readonly";
                                                   } ?> /></td>

                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="childGender"><?= _translate('Sex'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td>
                                            <select class="form-control isRequired" name="childGender" id="childGender">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value='male' <?php echo ($eidInfo['child_gender'] == 'male') ? "selected='selected'" : ""; ?>> <?= _translate('Male'); ?> </option>
                                                <option value='female' <?php echo ($eidInfo['child_gender'] == 'female') ? "selected='selected'" : ""; ?>> <?= _translate('Female'); ?>
                                                </option>
                                                <option value='unreported' <?php echo ($eidInfo['child_gender'] == 'unreported') ? "selected='selected'" : ""; ?>> <?= _translate('Unreported'); ?> </option>

                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Universal Health Coverage'); ?></th>
                                        <td><input type="text" name="healthInsuranceCode" id="healthInsuranceCode"
                                                class="form-control" value="<?= _escapeRequestValue($eidInfo['health_insurance_code']); ?>"
                                                placeholder="<?= _htmlTranslate('Enter Universal Health Coverage'); ?>"
                                                title="<?= _htmlTranslate('Enter Universal Health Coverage'); ?>"
                                                maxlength="32" /></td>

                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Weight of the day'); ?></th>
                                        <td><input type="text" class="form-control forceNumeric" id="childWeight"
                                                oninput="this.value = this.value.replace(',', '.')"
                                                name="childWeight"
                                                placeholder="<?= _htmlTranslate('Infant weight of the day in Kg'); ?>"
                                                title="<?= _htmlTranslate('Infant weight of the day'); ?>"
                                                style="width:100%;" value="<?= _escapeRequestValue($eidInfo['child_weight']); ?>" /></td>

                                        <th scope="row"><?= _translate('Caretaker phone number'); ?></th>
                                        <td><input type="text" class="form-control phone-number"
                                                id="caretakerPhoneNumber" name="caretakerPhoneNumber"
                                                maxlength="<?= $maxPhoneLength; ?>"
                                                placeholder="<?= _htmlTranslate('Caretaker Phone Number'); ?>"
                                                title="Caretaker Phone Number" style="width:100%;"
                                                value="<?= htmlspecialchars((string) $eidInfo['caretaker_phone_number']); ?>"
                                                onchange="" /></td>


                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Infant caretaker address'); ?></th>
                                        <td><textarea class="form-control " id="caretakerAddress"
                                                name="caretakerAddress"
                                                placeholder="<?= _htmlTranslate('Caretaker Address'); ?>"
                                                title="<?= _htmlTranslate('Caretaker Address'); ?>" style="width:100%;"
                                                onchange=""><?= htmlspecialchars((string) $eidInfo['caretaker_address']); ?></textarea>
                                        </td>

                                        <th scope="row"><?= _translate('Prophylactic ARV given to child'); ?><span
                                                class="mandatory">*</span></th>
                                        <td>
                                            <select class="form-control isRequired" name="childProphylacticArv"
                                                id="childProphylacticArv"
                                                title="<?= _htmlTranslate("Select the prophylactic ARV given to the child"); ?>"
                                                onchange="showOtherARV();">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value='nothing' <?php echo ($eidInfo['child_prophylactic_arv'] == 'nothing') ? "selected='selected'" : ""; ?>> <?= _translate('Nothing'); ?>
                                                </option>
                                                <option value='nvp' <?php echo ($eidInfo['child_prophylactic_arv'] == 'nvp') ? "selected='selected'" : ""; ?>> <?= _translate('NVP'); ?> </option>
                                                <option value='azt' <?php echo ($eidInfo['child_prophylactic_arv'] == 'azt') ? "selected='selected'" : ""; ?>> <?= _translate('AZT'); ?> </option>
                                                <option value='other' <?php echo ($eidInfo['child_prophylactic_arv'] == 'other') ? "selected='selected'" : ""; ?>> <?= _translate('Other'); ?>
                                                </option>
                                            </select>
                                            <input type="text" name="childProphylacticArvOther"
                                                id="childProphylacticArvOther"
                                                value="<?= _escapeRequestValue($eidInfo['child_prophylactic_arv_other']); ?>"
                                                class="form-control"
                                                placeholder="<?= _htmlTranslate('Enter the other prophylactic ARV given'); ?>"
                                                title="<?= _htmlTranslate('Enter the other prophylactic ARV given'); ?>"
                                                style="display:none;" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Date of Initiation'); ?></th>
                                        <td>
                                            <input type="text" class="form-control date"
                                                name="childTreatmentInitiationDate" id="childTreatmentInitiationDate"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['child_treatment_initiation_date']); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of initiation'); ?>" />
                                        </td>

                                    </tr>
                                </table>

                                <br><br>
                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("MOTHER'S INFORMATION"); ?></h3>
                                    &nbsp;&nbsp;&nbsp;
                                    <input style="width:30%;" type="text" name="matherNo" id="matherNo" class=""
                                        placeholder="<?= _htmlTranslate('Enter Mother ART Number or Mother Name'); ?>"
                                        title="<?= _htmlTranslate('Enter Mother ART Number or Mother Name'); ?>" />&nbsp;&nbsp;
                                    <a style="margin-top:-0.35%;" href="javascript:void(0);"
                                        class="btn btn-default btn-sm"
                                        onclick="showPatientListByMother($('#matherNo').val(), 0);"><em
                                            class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search by Mother"); ?></a>
                                            <span id="showEmptyResultMother"
                                        style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;<?= _translate('No Patient Found'); ?></strong></span>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                     <tr>
                                        <th scope="row" style="width:15% !important"><label
                                                for="mothersName"><?= _translate('Mother name'); ?> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control " id="mothersName" name="mothersName"
                                                placeholder="<?= _htmlTranslate('Mother name'); ?>"
                                                title="<?= _htmlTranslate('Enter Infant Name'); ?>"
                                                style="width:100%;" onchange=""
                                                value="<?= _escapeRequestValue($eidInfo['mother_name']); ?>" />
                                        </td>
                                        <th scope="row"><label for="dob"><?= _translate('Date of Birth'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td>
                                            <input type="text" class="form-control isRequired" id="mothersDob"
                                                name="mothersDob" placeholder="<?= _htmlTranslate('Date of birth'); ?>"
                                                title="<?= _htmlTranslate('Enter Date of birth'); ?>"
                                                style="width:100%;" onchange="calculateAgeInMonths();"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['mother_dob']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Date of next appointment'); ?>
                                        </th>
                                        <td>
                                            <input class="form-control" type="text" name="nextAppointmentDate"
                                                id="nextAppointmentDate"
                                                placeholder="<?= _htmlTranslate('Date of next appointment'); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['next_appointment_date']); ?>" />
                                        </td>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Mode of Delivery'); ?>
                                        </th>
                                        <td>
                                            <select class="form-control" name="modeOfDelivery" id="modeOfDelivery"
                                                onchange="showOtherOption(this.value)">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="Normal" <?php echo ($eidInfo['mode_of_delivery'] == 'Normal') ? "selected='selected'" : ""; ?>> <?= _translate('Normal'); ?> </option>
                                                <option value="Caesarean" <?php echo ($eidInfo['mode_of_delivery'] == 'Caesarean') ? "selected='selected'" : ""; ?>> <?= _translate('Caesarean'); ?> </option>
                                                <option value="Unknown" <?php echo ($eidInfo['mode_of_delivery'] == 'Unknown') ? "selected='selected'" : ""; ?>> <?= _translate('Gravidity N*'); ?>' </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Number of exposed children'); ?>
                                        </th>
                                        <td>
                                            <input class="form-control forceNumeric" type="text"
                                                value="<?= _escapeRequestValue($eidInfo['no_of_exposed_children']); ?>"
                                                name="noOfExposedChildren" id="noOfExposedChildren"
                                                placeholder="<?= _htmlTranslate('Number of exposed children'); ?>" />
                                        </td>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Number of infected children'); ?>
                                        </th>
                                        <td>
                                            <input class="form-control forceNumeric" type="text"
                                                name="noOfInfectedChildren"
                                                value="<?= _escapeRequestValue($eidInfo['no_of_infected_children']); ?>"
                                                id="noOfInfectedChildren"
                                                placeholder="<?= _htmlTranslate('Number of infected children'); ?>" />
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('ARV protocol followed by mother'); ?>
                                        </th>
                                        <td>
                                            <select class="form-control" name="motherArvProtocol" id="motherArvProtocol"
                                                onchange="showArvProtocolOtherOption()">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="Nothing" <?php echo ($arvProtocol === 'Nothing') ? "selected='selected'" : ""; ?>> <?= _translate('Nothing'); ?> </option>
                                                <option value="TELE (TDF+TC+EFV)" <?php echo ($arvProtocol === 'TELE (TDF+TC+EFV)') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('TELE (TDF+TC+EFV)'); ?>
                                                </option>
                                                <option value="other" <?php echo $arvProtocolIsOther ? "selected='selected'" : ""; ?>><?= _translate('Other'); ?></option>
                                            </select>
                                            <input type="text" class="form-control" name="motherArvProtocolOther"
                                                id="motherArvProtocolOther" maxlength="200" style="display:none;"
                                                value="<?= _escapeRequestValue($arvProtocolIsOther && $arvProtocol !== 'other' ? $arvProtocol : ''); ?>" />

                                        </td>
                                        <th scope="row"><?= _translate('Date of Initiation'); ?></th>
                                        <td>
                                            <input type="text" class="form-control date"
                                                name="motherTreatmentInitiationDate" id="motherTreatmentInitiationDate"
                                                placeholder="<?= _htmlTranslate('Enter date of initiation'); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['mother_treatment_initiation_date']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate("Date of HIV diagnosis"); ?></th>
                                        <td>
                                            <input type="text" class="form-control date" name="motherHivTestDate"
                                                id="motherHivTestDate"
                                                placeholder="<?= _htmlTranslate("Enter date of Mother's HIV Test"); ?>"
                                                title="<?= _htmlTranslate("Enter date of Mother's HIV Test"); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['mother_hiv_test_date']); ?>" />
                                        </td>
                                    </tr>
                                </table>
                                <br>
                                <hr style="border: 1px solid #ccc;">

                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("CLINICAL INFORMATION"); ?></h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">

                                    <tr>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Is the child symptomatic?'); ?> <span
                                                class="mandatory">*</span>
                                        </th>
                                        <td style="width:30% !important">
                                            <select class="form-control isRequired" name="isChildSymptomatic"
                                                id="isChildSymptomatic">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo ($eidInfo['is_child_symptomatic'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?>
                                                </option>
                                                <option value="no" <?php echo ($eidInfo['is_child_symptomatic'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Date of Weaning?'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <input type="text" class="form-control date" name="dateOfWeaning"
                                                id="dateOfWeaning" title="<?= _htmlTranslate('Enter date of weaning'); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of weaning'); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['date_of_weaning']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Was the child breastfed?'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <select class="form-control" name="wasChildBreastfed"
                                                id="wasChildBreastfed">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo ($eidInfo['was_child_breastfed'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?>
                                                </option>
                                                <option value="no" <?php echo ($eidInfo['was_child_breastfed'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                                <option value="unknown" <?php echo ($eidInfo['was_child_breastfed'] == 'unknown') ? "selected='selected'" : ""; ?>> <?= _translate('Unknown'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important"><?= _translate('If Yes,'); ?> </th>
                                        <td style="width:30% !important">
                                            <select class="form-control" name="choiceOfFeeding" id="choiceOfFeeding">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="Exclusive" <?php echo ($eidInfo['choice_of_feeding'] == 'Exclusive') ? "selected='selected'" : ""; ?>><?= _translate('Exclusive'); ?></option>
                                                <option value="Mixed" <?php echo ($eidInfo['choice_of_feeding'] == 'Mixed') ? "selected='selected'" : ""; ?>><?= _translate('Mixed'); ?></option>
                                                <option value="Exclusive formula feeding" <?php echo ($eidInfo['choice_of_feeding'] == 'Exclusive formula feeding') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('Exclusive formula feeding'); ?>
                                                </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Is the child on Cotrim?'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <select class="form-control" name="isChildOnCotrim" id="isChildOnCotrim">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo ($eidInfo['is_child_on_cotrim'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo ($eidInfo['is_child_on_cotrim'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('If Yes, Date of Initiation'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <input type="text" class="form-control date" name="childStartedCotrimDate"
                                                id="childStartedCotrimDate"
                                                title="<?= _htmlTranslate('Enter date of Initiation'); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of Initiation'); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['child_started_cotrim_date']); ?>" />

                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Is the child on ART?'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <select class="form-control" name="infantArtStatus" id="infantArtStatus">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo ($eidInfo['infant_art_status'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo ($eidInfo['infant_art_status'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('If Yes, Date of Initiation'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <input type="text" class="form-control date" name="childStartedArtDate"
                                                id="childStartedArtDate"
                                                title="<?= _htmlTranslate('Enter date of Initiation'); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of Initiation'); ?>"
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['child_started_art_date']); ?>" />

                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Stopped breastfeeding ?'); ?></th>
                                        <td>
                                            <select class="form-control" name="hasInfantStoppedBreastfeeding"
                                                id="hasInfantStoppedBreastfeeding">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                                <option value="unknown" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == 'unknown') ? "selected='selected'" : ""; ?>> <?= _translate('Unknown'); ?>
                                                </option>
                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Age (months) breastfeeding stopped'); ?> </th>
                                        <td>
                                            <input type="number" class="form-control"
                                                style="max-width:200px;display:inline;"
                                                placeholder="<?= _htmlTranslate('Age (months) breastfeeding stopped'); ?>"
                                                type="text" name="ageBreastfeedingStopped" id="ageBreastfeedingStopped"
                                                value="<?= _escapeRequestValue($eidInfo['age_breastfeeding_stopped_in_months']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Requesting Clinician Name'); ?> <i
                                                class="fa fa-pen-to-square" aria-hidden="true"></i></th>
                                        <td><select class="form-control editableSelectClinician" id="clinicianName"
                                                name="clinicianName"
                                                title="<?= _htmlTranslate('Enter request clinician'); ?>"
                                                value="<?= _escapeRequestValue($eidInfo['clinician_name']); ?>">
                                                <?= $general->generateSelectOptions($reqClinicianList, $eidInfo['clinician_name'], '-- Choose Requesting Clinician --') ?>
                                            </select>
                                        </td>
                                    </tr>

                                    <tr>
                                        <th><?= _translate('Previous Results'); ?></th>
                                    </tr>
                                    <tr>
                                        <td style="text-align:center;" scope="row">
                                            <?= _translate('Serological Test'); ?>
                                        </td>
                                        <td colspan="2" style="text-align:center;">
                                            <input <?php echo ($eidInfo['serological_test'] == 'positive') ? "checked='checked'" : ""; ?> type="radio" class="form-check"
                                                name="serologicalTest" id="serologicalTest"
                                                value="positive" />&nbsp;&nbsp;<label
                                                for="positive"><?= _translate('Positive'); ?></label>&nbsp;&nbsp;&nbsp;
                                            <input <?php echo ($eidInfo['serological_test'] == 'negative') ? "checked='checked'" : ""; ?> type="radio" class="form-check"
                                                name="serologicalTest" id="serologicalTest"
                                                value="negative" />&nbsp;&nbsp;<label
                                                for="negative"><?= _translate('Negative'); ?>&nbsp;&nbsp;&nbsp;
                                                <input <?php echo ($eidInfo['serological_test'] == 'notdone') ? "checked='checked'" : ""; ?> type="radio" class="form-check"
                                                    name="serologicalTest" id="serologicalTest"
                                                    value="notdone" />&nbsp;&nbsp;<label
                                                    for="notdone"><?= _translate('Not Done'); ?>&nbsp;&nbsp;&nbsp;
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="text-align:center;" scope="row">
                                            <?= _translate('Previous PCR Tests'); ?> <br><br>PCR
                                            1<br><br><br>PCR2<br><br><br>PCR 3
                                        </td>
                                        <td>
                                            <?= _translate('Date of sample collection'); ?><br> <br>
                                            <input
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['pcr_1_test_date']); ?>"
                                                class="form-control date" type="text" name="pcr1TestDate"
                                                id="pcr1TestDate" placeholder="<?= _htmlTranslate('Test date'); ?>" /><br>
                                            <input
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['pcr_2_test_date']); ?>"
                                                class="form-control date" type="text" name="pcr2TestDate"
                                                id="pcr2TestDate" placeholder="<?= _htmlTranslate('Test date'); ?>" /><br>
                                            <input
                                                value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['pcr_3_test_date']); ?>"
                                                class="form-control date" type="text" name="pcr3TestDate"
                                                id="pcr3TestDate" placeholder="<?= _htmlTranslate('Test date'); ?>" />
                                        </td>
                                        <td>
                                            <?= _translate('Results'); ?><br><br>
                                            <input value="<?= _escapeRequestValue($eidInfo['pcr_1_test_result']); ?>" type="text"
                                                class="form-control input-sm" name="pcr1TestResult"
                                                id="pcr1TestResult" /><br>
                                            <input value="<?= _escapeRequestValue($eidInfo['pcr_2_test_result']); ?>" type="text"
                                                class="form-control input-sm" name="pcr2TestResult"
                                                id="pcr1TestResult" /><br>
                                            <input value="<?= _escapeRequestValue($eidInfo['pcr_3_test_result']); ?>" type="text"
                                                class="form-control input-sm" name="pcr3TestResult"
                                                id="pcr1TestResult" /><br>

                                        </td>
                                        <td><br><br><br>
                                            D = <?= _translate('Detected'); ?><br>
                                            ND = <?= _translate('Not Detected'); ?>
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row"><?= _translate('Reason for Sample Collection'); ?></th>
                                        <td>
                                            <select class="form-control" name="sampleCollectionReason"
                                                id="sampleCollectionReason">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="1st Test for well child born of HIV+ mother" <?php echo ($eidInfo['sample_collection_reason'] == '1st Test for well child born of HIV+ mother') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('1st Test for well child born of HIV+ mother'); ?>
                                                </option>
                                                <option value="1st Test for sick child" <?php echo ($eidInfo['sample_collection_reason'] == '1st Test for sick child') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('1st Test for sick child'); ?>
                                                </option>
                                                <option value="Repeat Testing for 6 weeks after weaning" <?php echo ($eidInfo['sample_collection_reason'] == 'Repeat Testing for 6 weeks after weaning') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('Repeat Testing for 6 weeks after weaning'); ?>
                                                </option>
                                                <option value="Repeat Testing due to loss of 1st sample" <?php echo ($eidInfo['sample_collection_reason'] == 'Repeat Testing due to loss of 1st sample') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('Repeat Testing due to loss of 1st sample'); ?>
                                                </option>
                                                <option
                                                    value="Repeat due to clinical suspicion following negative 1st test"
                                                    <?php echo ($eidInfo['sample_collection_reason'] == 'Repeat due to clinical suspicion following negative 1st test') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('Repeat due to clinical suspicion following negative 1st test'); ?>
                                                </option>
                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Point of Entry'); ?></th>
                                        <td>
                                            <select class="form-control" name="labTestingPoint" id="labTestingPoint"
                                                onchange="showTestingPointOther();">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="PMTCT(PT)" <?php echo ($eidInfo['lab_testing_point'] == 'PMTCT(PT)') ? "selected='selected'" : ""; ?>><?= _translate('PMTCT(PT)'); ?></option>
                                                <option value="IWC(IC)" <?php echo ($eidInfo['lab_testing_point'] == 'IWC(IC)') ? "selected='selected'" : ""; ?>> <?= _translate('IWC(IC)'); ?> </option>
                                                <option value="Hospitalization (HO)" <?php echo ($eidInfo['lab_testing_point'] == 'Hospitalization (HO)') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('Hospitalization (HO)'); ?>'
                                                </option>
                                                <option value="Consultation (CS)" <?php echo ($eidInfo['lab_testing_point'] == 'Consultation (CS)') ? "selected='selected'" : ""; ?>>
                                                    <?= _translate('Consultation (CS)'); ?>
                                                </option>
                                                <option value="EPI(PE)" <?php echo ($eidInfo['lab_testing_point'] == 'EPI(PE)') ? "selected='selected'" : ""; ?>> <?= _translate('EPI(PE)'); ?> </option>
                                                <option value="other" <?php echo ($eidInfo['lab_testing_point'] == 'other') ? "selected='selected'" : ""; ?>><?= _translate('Other'); ?></option>
                                            </select>
                                            <input type="text" name="labTestingPointOther" id="labTestingPointOther"
                                                class="form-control"
                                                title="<?= _htmlTranslate('Enter the other point of entry') ?>"
                                                placeholder="<?= _htmlTranslate('Enter the other point of entry') ?>"
                                                style="display:<?php echo ($eidInfo['lab_testing_point'] == 'other') ? 'none' : '' ?>;"
                                                value="<?= _escapeRequestValue($eidInfo['lab_testing_point_other']); ?>" />
                                        </td>
                                    </tr>
                                        <tr>
                                            <th scope="row"><label for=""><?= _translate('Lab Assigned Code'); ?> </label>
                                            </th>
                                            <td>
                                                <input type="text" class="form-control" id="labAssignedCode"
                                                    name="labAssignedCode"
                                                    placeholder="<?= _htmlTranslate("Enter Lab Assigned Code"); ?>"
                                                    title="Enter Lab Assigned Code" <?php echo $labFieldDisabled; ?>
                                                    value="<?= _escapeRequestValue($eidInfo['lab_assigned_code']); ?>" onchange=""
                                                    style="width:100%;"
                                                    onblur="warnIfValueInUse('form-eid.lab-assigned-code', this, '<?= _jsStringEscape((string) $id); ?>','<?= _jsTranslate("This lab assigned code already exists. Enter a different code."); ?>',null)" />
                                            </td>
                                        </tr>
                                </table>

                                <br><br>
                                <table aria-describedby="table" class="table" aria-hidden="true">
                                    <tr>
                                        <th scope="row" colspan=4 style="border-top:#ccc 2px solid;">
                                            <h4><?= _translate('QUALITY SAMPLE INFORMATION'); ?></h4>
                                        </th>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important">
                                            <?= _translate('Sample Collection Date'); ?> <span
                                                class="mandatory">*</span>
                                        </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control dateTime isRequired" type="text"
                                                name="sampleCollectionDate" id="sampleCollectionDate"
                                                placeholder="<?= _htmlTranslate('Sample Collection Date'); ?>"
                                                value="<?= _escapeRequestValue($eidInfo['sample_collection_date']); ?>"
                                                onchange="checkCollectionDate(this.value);" />
                                            <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                        </td>
                                        <th scope="row" style="width:15% !important" class="labels">Sample Type <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <select name="specimenType" id="specimenType"
                                                class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>"
                                                style="width:100%">
                                                <?php echo $general->generateSelectOptions($specimenTypeResult, $eidInfo['specimen_type'], '-- Select --'); ?>
                                            </select>
                                        </td>

                                    </tr>
                                    <tr>
                                        <th style="width:15% !important;"><?= _translate('Recollected'); ?></th>
                                        <td style="width:35% !important;">
                                            <select class="form-control" name="isSampleRecollected"
                                                id="isSampleRecollected">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo ($eidInfo['is_sample_recollected'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo ($eidInfo['is_sample_recollected'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Name of health personnel'); ?></th>
                                        <td>
                                            <input class="form-control" type="text" name="sampleRequestorName"
                                                id="sampleRequestorName"
                                                placeholder="<?= _htmlTranslate('Requesting Officer'); ?>"
                                                value="<?= _escapeRequestValue($eidInfo['sample_requestor_name']); ?>" />
                                        </td>

                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Contact Number'); ?></th>
                                        <td>
                                            <input class="form-control phone-number" type="text"
                                                name="sampleRequestorPhone" id="sampleRequestorPhone"
                                                maxlength="<?= $maxPhoneLength; ?>"
                                                placeholder="<?= _htmlTranslate('Requesting Officer Phone'); ?>"
                                                value="<?= _escapeRequestValue($eidInfo['sample_requestor_phone']); ?>" />
                                        </td>
                                        <?php if ($general->isLISInstance()) { ?>
                                            <th scope="row"><label for=""><?= _translate('Sample Received Date'); ?>
                                                </label></th>
                                            <td>
                                                <input type="text" class="form-control dateTime" id="sampleReceivedDate"
                                                    name="sampleReceivedDate"
                                                    placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                    title="<?= _htmlTranslate("Enter sample receipt date"); ?>"
                                                    value="<?= _escapeRequestValue($eidInfo['sample_received_at_lab_datetime']); ?>"
                                                    onchange="" style="width:100%;" />
                                            </td>

                                        <?php } ?>
                                    </tr>
                                </table>


                            </div>
                        </div>
                        <?php if (_isAllowed('/eid/results/eid-manual-results.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                            <div class="box box-primary">
                                <div class="box-body">
                                    <div class="box-header with-border">
                                        <h3 class="box-title">Reserved for Laboratory Use </h3>
                                    </div>
                                    <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                        <tr>
                                            <th><?= _translate('EID Number'); ?> </th>
                                            <td>
                                                <input name="eidNumber" id="eidNumber" class="form-control"
                                                    placeholder="<?= _htmlTranslate('Enter EID Number'); ?>"
                                                    title="<?= _htmlTranslate('Enter EID Number'); ?>"
                                                    value="<?= _escapeRequestValue($eidInfo['eid_number']); ?>">
                                            </td>
                                            <th><?= _translate('Testing Platform'); ?> </th>
                                            <td>
                                                <select class="form-control result-optional" name="eidPlatform"
                                                    id="eidPlatform" title="<?= _htmlTranslate("Select the testing platform"); ?>">
                                                    <?= $general->generateSelectOptions($testPlatformList, $eidInfo['eid_test_platform'] . '##' . $eidInfo['instrument_id'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row"><?= _translate('Is Sample Rejected?'); ?></th>
                                            <td>
                                                <select class="form-control" name="isSampleRejected" id="isSampleRejected">
                                                    <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                    <option value="yes" <?php echo ($eidInfo['is_sample_rejected'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?> </option>
                                                    <option value="no" <?php echo ($eidInfo['is_sample_rejected'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr class="show-rejection rejected" style="display:none;">
                                            <th scope="row" class="rejected" style="display: none;">
                                                <?= _translate('Reason for Rejection'); ?>
                                            </th>
                                            <td class="rejected" style="display: none;">
                                                <select class="form-control" name="sampleRejectionReason"
                                                    id="sampleRejectionReason"
                                                    title="<?= _htmlTranslate('Select reason for rejection'); ?>">
                                                    <option value=""><?= _translate('-- Select --'); ?></option>
                                                    <?php foreach ($rejectionTypeResult as $type) { ?>
                                                        <optgroup
                                                            label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                            <?php
                                                            foreach ($rejectionResult as $reject) {
                                                                if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                                    <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($eidInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>>
                                                                        <?= $reject['rejection_reason_name']; ?>
                                                                    </option>
                                                                <?php }
                                                            } ?>
                                                        </optgroup>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                            <td><?= _translate('Rejection Date'); ?><span class="mandatory">*</span></td>
                                            <td><input
                                                    value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['rejection_on']); ?>"
                                                    class="form-control date rejection-date" type="text"
                                                    name="rejectionDate" id="rejectionDate"
                                                    placeholder="<?= _htmlTranslate('Select Rejection Date'); ?>" /></td>

                                        </tr>
                                        <tr>
                                            <td style="width:25%;"><label for=""><?= _translate('Sample Test Date'); ?>
                                                </label></td>
                                            <td style="width:25%;">
                                                <input type="text" class="form-control dateTime" id="sampleTestedDateTime"
                                                    name="sampleTestedDateTime"
                                                    placeholder="<?= _htmlTranslate("Enter date"); ?>"
                                                    title="Test effectué le" <?php echo $labFieldDisabled; ?> onchange=""
                                                    value="<?= _escapeRequestValue($eidInfo['sample_tested_datetime']); ?>"
                                                    style="width:100%;" />
                                            </td>

                                            <th scope="row"><?= _translate('Result'); ?></th>
                                            <td>
                                                <select class="form-control result-focus" name="result" id="result">
                                                    <option value=''><?= _translate('-- Select --'); ?> </option>
                                                    <?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
                                                        <option value="<?= _escapeRequestValue($eidResultKey); ?>" <?php echo ($eidInfo['result'] == $eidResultKey) ? "selected='selected'" : ""; ?>> <?php echo $eidResultValue; ?> </option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row"><?= _translate('Reviewed On'); ?></th>
                                            <td><input type="text"
                                                    value="<?= _escapeRequestValue($eidInfo['result_reviewed_datetime']); ?>"
                                                    name="reviewedOn" id="reviewedOn"
                                                    class="dateTime disabled-field form-control"
                                                    placeholder="<?= _htmlTranslate('Reviewed on'); ?>"
                                                    title="<?= _htmlTranslate("Enter the Reviewed on"); ?>" /></td>
                                            <th scope="row"><?= _translate('Reviewed By'); ?></th>
                                            <td>
                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate('Select reviewed by'); ?>"
                                                    style="width: 100%;">
                                                    <?= $general->generateSelectOptions($userInfo, $eidInfo['result_reviewed_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row"><?= _translate('Approved On'); ?></th>
                                            <td><input type="text"
                                                    value="<?= _escapeRequestValue($eidInfo['result_approved_datetime']); ?>"
                                                    name="approvedOnDateTime" id="approvedOnDateTime"
                                                    class="dateTime disabled-field form-control"
                                                    placeholder="<?= _htmlTranslate('Approved on'); ?>"
                                                    title="<?= _htmlTranslate("Enter the approval date"); ?>" /></td>
                                            <th scope="row"><?= _translate('Approved By'); ?></th>
                                            <td>
                                                <select name="approvedBy" id="approvedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate("Select approved by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($userInfo, $eidInfo['result_approved_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr class="change-reason">
                                            <th scope="row" class="change-reason" style="display: none;">
                                                <?= _translate('Reason for Changing'); ?> <span class="mandatory">*</span>
                                            </th>
                                            <td class="change-reason" style="display: none;"><textarea
                                                    name="reasonForChanging" id="reasonForChanging" class="form-control"
                                                    placeholder="<?= _htmlTranslate('Enter the reason for changing'); ?>"
                                                    title="<?= _htmlTranslate('Enter the reason for changing'); ?>"></textarea>
                                            </td>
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
                                value="<?= _escapeRequestValue($sFormat); ?>" />
                            <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                        <?php } ?>
                        <a class="btn btn-primary" href="javascript:void(0);"
                            onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
                        <input type="hidden" name="revised" id="revised" value="no" />
                        <input type="hidden" name="formId" id="formId" value="7" />
                        <input type="hidden" name="eidSampleId" id="eidSampleId"
                            value="<?= htmlspecialchars((string) $eidInfo['eid_id']); ?>" />
                        <input type="hidden" name="sampleCodeCol" id="sampleCodeCol"
                            value="<?= htmlspecialchars((string) $eidInfo['sample_code']); ?>" />
                        <input type="hidden" name="oldStatus" id="oldStatus"
                            value="<?= htmlspecialchars((string) $eidInfo['result_status']); ?>" />
                        <input type="hidden" name="provinceCode" id="provinceCode" />
                        <input type="hidden" name="provinceId" id="provinceId" />
                        <a href="/eid/requests/eid-requests.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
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
                testType: 'eid'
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

    function getfacilityDistrictwise(obj) {
        $.blockUI();
        var dName = $("#district").val();
        var cName = $("#facilityId").val();
        if (dName != '') {
            $.post("/internal/site-options", {
                dName: dName,
                cliName: cName,
                testType: 'eid'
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
                testType: 'eid'
            },
                function (data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#province").html(details[0]);
                        $("#district").html(details[1]);
                        //$("#clinicianName").val(details[2]);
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

        clearDatePlaceholderValues('input.date, input.dateTime');


        $("#provinceCode").val($("#province").find(":selected").attr("data-code"));
        $("#provinceId").val($("#province").find(":selected").attr("data-province-id"));
        flag = deforayValidator.init({
            formId: 'editEIDRequestForm'
        });
        if (flag) {
            document.getElementById('editEIDRequestForm').submit();
        }
    }

    function updateMotherViralLoad() {
        var motherVl = $("#motherViralLoadCopiesPerMl").val();
        var motherVlText = $("#motherViralLoadText").val();
        if (motherVlText != '') {
            $("#motherViralLoadCopiesPerMl").val('');
        }
    }

    function setRelatedField(pcrVal) {
        if (pcrVal == 'yes') {
            $('#previousPCRTestDate').addClass('isRequired');
            $('#pcrTestReason').addClass('isRequired');
            $('#previousPCRTestDate').prop('disabled', false);
            $('#pcrTestReason').prop('disabled', false);
        } else {
            $('#previousPCRTestDate').prop('disabled', true);
            $('#pcrTestReason').prop('disabled', true);
            $('#previousPCRTestDate').removeClass('isRequired');
            $('#pcrTestReason').removeClass('isRequired');
        }
    }

    function fillFacilityDetails() {
        $.blockUI();
        //check facility name

        $.unblockUI();
        $("#facilityCode").val($('#facilityId').find(':selected').data('code'));

    }

    function showOtherARV() {
        arv = $("#childProphylacticArv").val();
        if (arv == "other") {
            $("#childProphylacticArvOther").show();
            $("#childProphylacticArvOther").addClass('isRequired');
        } else {
            $("#childProphylacticArvOther").removeClass('isRequired');
            $("#childProphylacticArvOther").hide();
        }
    }

    function showArvProtocolOtherOption() {
        arvMother = $("#motherArvProtocol").val();
        if (arvMother == "other") {
            $("#motherArvProtocolOther").show();
            //$("#motherArvProtocolOther").addClass('isRequired');
        } else {
            $("#motherArvProtocolOther").removeClass('isRequired');
            $("#motherArvProtocolOther").hide();
        }
    }

    function showTestingPointOther() {
        entryPoint = $("#labTestingPoint").val();
        if (entryPoint == "other") {
            $("#labTestingPointOther").show();
            $("#labTestingPointOther").addClass('isRequired');
        } else {
            $("#labTestingPointOther").removeClass('isRequired');
            $("#labTestingPointOther").hide();
        }
    }

    function updateAgeInfo() {
        var isChecked = $("#ageUnreported").is(":checked");
        if (isChecked == true) {
            $("#childDob").val("");
            $("#childAge").val("");
            $('#childDob').prop('readonly', true);
            $('#childAge').prop('readonly', true);
            $('#childDob').removeClass('isRequired');
        } else {
            $('#childDob').prop('readonly', false);
            $('#childAge').prop('readonly', false);
            $('#childDob').addClass('isRequired');
        }
    }

    function setPatientDetails(pDetails) {
        $("#selectedSample").val(pDetails);
        var patientArray = JSON.parse(pDetails);

        // Nothing of the earlier child may stay behind when another child is picked.
        // Two records without an ID cannot be told apart, so they count as two children.
        const childId = String(patientArray['child_id'] ?? '').trim();
        if (isAnotherPatient(childId, '#childId') || childId === '') {
            $("#ageUnreported").prop('checked', false);
            $("#childDob, #childAge").prop('readonly', false);
            $("#healthInsuranceCode, #childTreatmentInitiationDate, #nextAppointmentDate, #modeOfDelivery").val('');
            $("#noOfExposedChildren, #noOfInfectedChildren").val('');
            $("#motherTreatmentInitiationDate, #motherHivTestDate").val('');
            $("#childProphylacticArvOther, #motherArvProtocolOther").val('');
            $("#childProphylacticArv, #motherArvProtocol").val('').trigger('change');
            $("#isChildSymptomatic, #dateOfWeaning, #wasChildBreastfed, #choiceOfFeeding").val('');
            $("#childStartedCotrimDate, #childStartedArtDate").val('');
            $("#isChildOnCotrim, #infantArtStatus").val('').trigger('change');
            $("#hasInfantStoppedBreastfeeding, #ageBreastfeedingStopped").val('');
            $('input[name="serologicalTest"]').prop('checked', false);
            $("#pcr1TestDate, #pcr2TestDate, #pcr3TestDate").val('');
            // The three result boxes share one ID
            $('input[name="pcr1TestResult"], input[name="pcr2TestResult"], input[name="pcr3TestResult"]').val('');
        }

        $("#childId").val(patientArray['child_id']);
        $("#childName").val(patientArray['name']);
        $("#childWeight").val(patientArray['child_weight']);


        $("#patientPhoneNumber").val(patientArray['mobile']);
        // Blank values too: nothing of the child picked before may stay.
        $("#mothersDob").val(patientArray['mother_dob'] || '');

        setPickedChildAge(patientArray['dob'], patientArray['age']);

        $("#childGender").val(patientArray['gender']);


        if (String(patientArray['is_encrypted'] ?? '').trim() != '') {
            if (patientArray['is_encrypted'] == 'yes') {
                $("#encryptPII").val('yes');
            } else {
                $("#encryptPII").val('no');
            }
        }

        $("#caretakerAddress").val(String(patientArray['caretaker_address'] ?? '').trim());

        $("#caretakerPhoneNumber").val(String(patientArray['caretaker_no'] ?? '').trim());

        $("#mothersName").val(String(patientArray['mother_name'] ?? '').trim());

    }

    $(document).ready(function () {
        checkCollectionDate('<?php echo _jsStringEscape($eidInfo['sample_collection_date']); ?>');

        editableSelectClinician('clinicianName', 'clinician_name', 'form_eid', 'Requesting Clinician');

        setRelatedField($('#pcrTestPerformedBefore').val());
        $('#facilityId').mentat({
            placeholder: "Select Clinic/Health Center"
        });
        $('#province').mentat({
            placeholder: "<?= _jsTranslate('Select Province'); ?>"
        });
        $('#district').mentat({
            placeholder: "<?= _jsTranslate('Select District'); ?>"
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
        getfacilityProvinceDetails($("#facilityId").val());
        <?php if (isset($eidInfo['mother_treatment']) && in_array('Other', $eidInfo['mother_treatment'])) { ?>
            $('#motherTreatmentOther').prop('disabled', false);
        <?php } ?>

        <?php if (!empty($eidInfo['mother_vl_result'])) { ?>
            updateMotherViralLoad();
        <?php } ?>

        $("#motherViralLoadCopiesPerMl").on("change keyup paste", function () {
            var motherVl = $("#motherViralLoadCopiesPerMl").val();
            //var motherVlText = $("#motherViralLoadText").val();
            if (motherVl != '') {
                $("#motherViralLoadText").val('');
            }
        });
        showOtherARV();
        showArvProtocolOtherOption();
        showTestingPointOther();

        $('#isChildOnCotrim').change(function () {
            if ($(this).val() == "no") {
                $('#childStartedCotrimDate').val('');
                $('#childStartedCotrimDate').prop('disabled', true);
            } else {
                $('#childStartedCotrimDate').prop('disabled', false);
            }
        });

        $('#infantArtStatus').change(function () {
            if ($(this).val() == "no") {
                $('#childStartedArtDate').val('');
                $('#childStartedArtDate').prop('disabled', true);
            } else {
                $('#childStartedArtDate').prop('disabled', false);
            }
        });

        $('#isChildOnCotrim').trigger('change');
        $('#infantArtStatus').trigger('change');
    });

    function editableSelectClinician(id, _fieldName, table, _placeholder) {
        $("#" + id).mentat({
            placeholder: _placeholder,
            minimumInputLength: 0,
            width: '100%',
            allowClear: true,
            id: function (bond) {
                return bond._id;
            },
            ajax: {
                placeholder: "<?= _jsTranslate("Type one or more characters to search"); ?>",
                url: "/includes/get-data-list-for-generic.php",
                dataType: 'json',
                delay: 250,
                data: function (params) {
                    return {
                        fieldName: _fieldName,
                        tableName: table,
                        q: params.term, // search term
                        page: params.page,
                        facilityId: $("#facilityId").val(),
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
            decodeText: true
        });
    }

    $('#editEIDRequestForm').keypress((e) => {
        // Enter key corresponds to number 13
        if (e.which === 13) {
            e.preventDefault();
            validateNow(); // Trigger the validateNow function
        }
    });
    // Handle Enter key specifically for select2 elements
    $(document).on('keydown', '.select2-container--open', function (e) {
        if (e.which === 13) {
            e.preventDefault(); // Prevent the default form submission
            validateNow(); // Trigger the validateNow function
        }
    });
</script>