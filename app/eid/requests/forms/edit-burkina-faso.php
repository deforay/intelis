<?php

use App\Registries\ContainerRegistry;
use App\Services\EidService;
use App\Utilities\DateUtility;

$eidObj = ContainerRegistry::get(EidService::class);
$eidResults = $eidObj->getEidResults();
$labFieldDisabled = '';

$specimenTypeResult = $eidObj->getEidSampleTypes();

$rKey = '';
$sKey = '';
$sFormat = '';

if ($_SESSION['accessType'] == 'collection-site') {
    $sampleCodeKey = 'remote_sample_code_key';
    $sampleCode = 'remote_sample_code';
    $rKey = 'R';
    if (!empty($eidInfo['remote_sample']) && $eidInfo['remote_sample'] == 'yes') {
        $sampleCode = 'remote_sample_code';
    } else {
        $sampleCode = 'sample_code';
    }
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

$eidInfo['child_dob'] = DateUtility::humanReadableDateFormat($eidInfo['child_dob']);
$eidInfo['mother_dob'] = DateUtility::humanReadableDateFormat($eidInfo['mother_dob']);
$eidInfo['mother_hiv_test_date'] = DateUtility::humanReadableDateFormat($eidInfo['mother_hiv_test_date']);
$eidInfo['child_treatment_initiation_date'] = DateUtility::humanReadableDateFormat($eidInfo['child_treatment_initiation_date']);
?>

<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em> <?= _translate("EARLY INFANT DIAGNOSIS (EID) LABORATORY REQUEST FORM"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _translate("Home"); ?></a></li>
            <li class="active"><?= _translate("Edit EID Request"); ?></li>
        </ol>
    </section>
    <!-- Main content -->
    <section class="content">
        <div class="box box-default">
            <div class="box-header with-border">
                <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> <?= _translate("indicates required field"); ?> &nbsp;</div>
            </div>
            <!-- /.box-header -->
            <div class="box-body">
                <!-- form start -->
                <form class="form-horizontal" method="post" name="editEIDRequestForm" id="editEIDRequestForm" autocomplete="off" action="eid-edit-request-helper.php">
                    <div class="box-body">
                        <div class="box box-default">
                            <div class="box-body">
                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("SITE INFORMATION"); ?></h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title" style="font-size:1em;"><?= _translate("To be filled by requesting Clinician/Nurse"); ?></h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr>
                                        <?php if ($general->isSTSInstance()) { ?>
                                            <td><label for="sampleCode"><?= _translate('Sample ID'); ?> </label></td>
                                            <td>
                                                <span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;"><?php echo $eidInfo[$sampleCode]; ?></span>
                                                <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" value="<?= _escapeRequestValue($eidInfo[$sampleCode]); ?>" />
                                            </td>
                                        <?php } else { ?>
                                            <td><label for="sampleCode"><?= _translate('Sample ID'); ?> </label><span class="mandatory">*</span></td>
                                            <td>
                                                <input type="text" readonly value="<?= _escapeRequestValue($eidInfo[$sampleCode]); ?>" class="form-control isRequired" id="sampleCode" name="sampleCode" placeholder="<?= _htmlTranslate('Sample ID'); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" style="width:100%;" onchange="" />
                                            </td>
                                        <?php } ?>
                                        <td class="labels" style="width:15%"><label for="province"><?= _translate("Health Facility/POE State"); ?> </label><span class="mandatory">*</span></td>
                                        <td style="width:35%">
                                            <select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate("Select State"); ?>" onchange="getfacilityDetails(this);" style="width:100%;">
                                                <?php echo $province; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="labels" style="width:15%"><label for="district"><?= _translate("Health Facility/POE County"); ?>
                                            </label><span class="mandatory">*</span></td>
                                        <td style="width:35%">
                                            <select class="form-control isRequired" name="district" id="district" title="<?= _htmlTranslate("Select County"); ?>" style="width:100%;" onchange="getfacilityDistrictwise(this);">
                                                <option value=""> -- Select -- </option>
                                            </select>
                                        </td>
                                        <td class="labels" style="width:15%"><label for="facilityId"><?= _translate("Health Facility/POE"); ?> </label><span class="mandatory">*</span></td>
                                        <td style="width:35%">
                                            <select class="form-control isRequired " name="facilityId" id="facilityId" title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;" onchange="getfacilityProvinceDetails(this);">
                                                <?php echo $facility; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="labels" style="width:15%"><label for="supportPartner"><?= _translate("Implementing Partner"); ?> </label></td>
                                        <td style="width:35%">
                                            <select class="form-control" name="implementingPartner" id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <?php foreach ($implementingPartnerList as $implementingPartner) { ?>
                                                    <option value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>" <?php echo ($implementingPartner['i_partner_id'] == $eidInfo['implementing_partner']) ? 'selected="selected"' : ''; ?>>
                                                        <?= $implementingPartner['i_partner_name']; ?></option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td class="labels" style="width:15%"><label for="fundingSource"><?= _translate("Funding Partner"); ?></label></td>
                                        <td style="width:35%">
                                            <select class="form-control" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate("Select the funding source"); ?>" style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <?php foreach ($fundingSourceList as $fundingSource) { ?>
                                                    <option value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>" <?php echo ($fundingSource['funding_source_id'] == $eidInfo['funding_source']) ? 'selected="selected"' : ''; ?>><?= $fundingSource['funding_source_name']; ?></option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="labels" style="width:15%"><label for="labId"><?= _translate("Testing Laboratory"); ?> <span class="mandatory">*</span></label> </td>
                                        <td style="width:35%">
                                            <select name="labId" id="labId" class="select2 form-control isRequired" title="<?= _htmlTranslate("Select the testing laboratory"); ?>" style="width:100%;">
                                                <?= $general->generateSelectOptions($testingLabs, $eidInfo['lab_id'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:15%"><?= _translate('Requesting Clinician Name'); ?></th>
                                        <td style="width:35%"> <input type="text" value="<?= _escapeRequestValue($eidInfo['clinician_name'] ?? null); ?>" class="form-control" id="clinicianName" name="clinicianName" placeholder="<?= _htmlTranslate("Requesting Clinician Name"); ?>" title="<?= _htmlTranslate("Enter request clinician"); ?>" /></td>
                                    </tr>
                                </table>
                                <br>
                                <hr style="border: 1px solid #ccc;">

                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("CHILD and MOTHER INFORMATION"); ?></h3>
                                    <h3 class="box-title"><?= _translate("Patient Information"); ?></h3>&nbsp;&nbsp;&nbsp;
                                    <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo" class="" placeholder="<?= _htmlTranslate("Infant ID or infant name"); ?>" title="Enter ART number or patient name" />&nbsp;&nbsp;
                                    <a style="margin-top:-0.35%;" href="javascript:void(0);" class="btn btn-default btn-sm" onclick="showPatientList($('#artPatientNo').val(),0);"><em class="fa-solid fa-magnifying-glass"></em><?= _translate("Search"); ?></a><span id="showEmptyResult" style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;<?= _translate("No Patient Found"); ?></strong></span>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr class="encryptPIIContainer">
                                        <th scope="row" style="width:15%"><label for="encryptPII"><?= _translate('Encrypt PII'); ?> </label></th>
                                        <td style="width:35%">
                                            <select name="encryptPII" id="encryptPII" class="form-control" title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                                <option value=""><?= _translate('--Select--'); ?></option>
                                                <option value="no" <?php echo ($eidInfo['is_encrypted'] == "no") ? 'selected="selected"' : ''; ?>><?= _translate('No'); ?></option>
                                                <option value="yes" <?php echo ($eidInfo['is_encrypted'] == "yes") ? 'selected="selected"' : ''; ?>><?= _translate('Yes'); ?></option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15%" class="labels"><label for="childId"><?= _translate("Infant Code"); ?> <span class="mandatory">*</span> </label></th>
                                        <td style="width:35%">
                                            <input type="text" class="form-control isRequired patientId" id="childId" name="childId" placeholder="<?= _htmlTranslate("Infant Identification (Patient)"); ?>" title="<?= _htmlTranslate("Enter Exposed Infant Identification"); ?>" value="<?= _escapeRequestValue($eidInfo['child_id'] ?? null); ?>" style="width:100%;" oninput="showPatientList($(this).val(), 1500);" />
                                        </td>
                                        <th scope="row" style="width:15%" class="labels"><label for="childName"><?= _translate("Infant name"); ?> </label></th>
                                        <td style="width:35%">
                                            <input type="text" class="form-control" value="<?= _escapeRequestValue($eidInfo['child_name'] ?? null); ?>" id="childName" name="childName" placeholder="<?= _htmlTranslate("Infant name"); ?>" title="<?= _htmlTranslate("Enter Infant Name"); ?>" style="width:100%;" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th style="width:15%" scope="row" class="labels"><label for="childDob"><?= _translate("Date of Birth"); ?> </label></th>
                                        <td style="width:35%">
                                            <input type="text" class="form-control date" value="<?= _escapeRequestValue($eidInfo['child_dob'] ?? null); ?>" id="childDob" name="childDob" placeholder="<?= _htmlTranslate("Date of birth"); ?>" title="<?= _htmlTranslate("Enter Date of birth"); ?>" style="width:100%;" onchange="calculateAgeInMonths();" />
                                        </td>
                                        <th style="width:15%" scope="row" class="labels"><label for="childGender"><?= _translate("Sex"); ?> <span class="mandatory">*</span> </label></th>
                                        <td style="width:35%">
                                            <select class="form-control isRequired" name="childGender" id="childGender">
                                                <option value=''> -- Select -- </option>
                                                <option value='male' <?php echo ($eidInfo['child_gender'] == "male") ? 'selected="selected"' : ''; ?>> <?= _translate("Male"); ?> </option>
                                                <option value='female' <?php echo ($eidInfo['child_gender'] == "female") ? 'selected="selected"' : ''; ?>> <?= _translate("Female"); ?> </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th style="width:15%" scope="row" class="labels"><?= _translate("Infant Age (months)"); ?> <span class="mandatory">*</span></th>
                                        <td style="width:35%"><input value="<?= _escapeRequestValue($eidInfo['child_age'] ?? null); ?>" type="number" step=".1" max="60" maxlength="4" class="form-control isRequired" id="childAge" name="childAge" placeholder="<?= _htmlTranslate("Age"); ?>" title="<?= _htmlTranslate("Enter the age"); ?>" style="width:100%;" /></td>
                                        <th style="width:15%" scope="row" class="labels"><?= _translate("Mother ART Number"); ?></th>
                                        <td style="width:35%"><input value="<?= _escapeRequestValue($eidInfo['mother_id'] ?? null); ?>" type="text" class="form-control " id="mothersId" name="mothersId" placeholder="<?= _htmlTranslate("Mother ART Number"); ?>" title="Mother ART Number" style="width:100%;" /></td>
                                    </tr>
                                    <tr>
                                        <th style="width:15%" scope="row" class="labels"><?= _translate("Caretaker phone number"); ?></th>
                                        <td style="width:35%"><input type="text" value="<?= _escapeRequestValue($eidInfo['caretaker_phone_number'] ?? null); ?>" class="form-control" id="caretakerPhoneNumber" name="caretakerPhoneNumber" placeholder="<?= _htmlTranslate("Caretaker Phone Number"); ?>" title="Caretaker Phone Number" style="width:100%;" /></td>

                                        <th style="width:15%" scope="row" class="labels"><?= _translate("Infant caretaker address"); ?></th>
                                        <td style="width:35%"><textarea class="form-control " id="caretakerAddress" name="caretakerAddress" placeholder="<?= _htmlTranslate("Caretaker Address"); ?>" title="Caretaker Address" style="width:100%;"><?= _escapeRequestValue($eidInfo['caretaker_address'] ?? null); ?></textarea></td>
                                    </tr>
                                </table>
                                <br>
                                <div class="box-header with-border">
                                    <h4 class="box-title"><?= _translate("Infant and Mother's Health Information"); ?></h4>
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
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("Is Mother Alive?"); ?>:</th>
                                        <td style="width:35%">
                                            <select class="form-control" name="isMotherAlive" id="isMotherAlive" title="<?= _htmlTranslate("Select whether the patient is alive"); ?>" style="width:100%;">
                                                <option value=''> -- Select -- </option>
                                                <option value="no" <?php echo ($eidInfo['is_mother_alive'] == "no") ? 'selected="selected"' : ''; ?>><?= _translate('No'); ?></option>
                                                <option value="yes" <?php echo ($eidInfo['is_mother_alive'] == "yes") ? 'selected="selected"' : ''; ?>><?= _translate('Yes'); ?></option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:15%"><label for="mothersName"><?= _translate('Mother name'); ?> </label></th>
                                        <td style="width:35%">
                                            <input type="text" class="form-control " id="mothersName" name="mothersName" placeholder="<?= _htmlTranslate('Mother name'); ?>" title="<?= _htmlTranslate('Enter Infant Name'); ?>" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['mother_name']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15%" class="labels"><label for="mothersDob"><?= _translate("Mother DOB"); ?> </label></th>
                                        <td style="width:35%">
                                            <input type="text" value="<?= _escapeRequestValue($eidInfo['mother_dob'] ?? null); ?>" class="form-control date" id="mothersDob" name="mothersDob" placeholder="<?= _htmlTranslate("Date of birth"); ?>" title="<?= _htmlTranslate("Enter Date of birth"); ?>" style="width:100%;" onchange="calculateAgeInYears('mothersDob', 'motherAgeInYears');" style="width:100%;" />
                                        </td>
                                        <th scope="row" style="width:15%" class="labels"><label for="motherAgeInYears"><?= _translate("Mother Age"); ?> <span class="mandatory">*</span></label></th>
                                        <td style="width:35%"><input value="<?= _escapeRequestValue($eidInfo['mother_age_in_years'] ?? null); ?>" type="number" step="1" max="60" maxlength="4" class="form-control isRequired" id="motherAgeInYears" name="motherAgeInYears" placeholder="<?= _htmlTranslate("Mother's age"); ?>" title="<?= _htmlTranslate("Enter the mother's age"); ?>" style="width:100%;" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("Infant On PMTCT Prophylaxis"); ?><span class="mandatory">*</span></th>
                                        <td style="width:35%">
                                            <select class="form-control isRequired" name="infantOnPMTCTProphylaxis" id="infantOnPMTCTProphylaxis" title="<?= _htmlTranslate("Select the PMTCT status"); ?>" style="width:100%;">
                                                <option value=''> -- Select -- </option>
                                                <option value="no" <?php echo ($eidInfo['infant_on_pmtct_prophylaxis'] == "no") ? 'selected="selected"' : ''; ?>><?= _translate('No'); ?></option>
                                                <option value="yes" <?php echo ($eidInfo['infant_on_pmtct_prophylaxis'] == "yes") ? 'selected="selected"' : ''; ?>><?= _translate('Yes'); ?></option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("Mother's HIV Status"); ?>:</th>
                                        <td style="width:35%">
                                            <select class="form-control" name="mothersHIVStatus" id="mothersHIVStatus" title="<?= _htmlTranslate("Select the HIV status"); ?>" style="width:100%;">
                                                <option value=''> -- Select -- </option>
                                                <option value="positive" <?php echo ($eidInfo['mother_hiv_status'] == "positive") ? 'selected="selected"' : ''; ?>> <?= _translate("Positive"); ?> </option>
                                                <option value="negative" <?php echo ($eidInfo['mother_hiv_status'] == "negative") ? 'selected="selected"' : ''; ?>> <?= _translate("Negative"); ?> </option>
                                                <option value="unknown" <?php echo ($eidInfo['mother_hiv_status'] == "unknown") ? 'selected="selected"' : ''; ?>> <?= _translate("Unknown"); ?> </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("ART given to the Mother during"); ?>:</th>
                                        <td style="width:35%;">
                                            <select data-count-after="0" class="form-control" multiple name="motherTreatment[]" id="motherTreatment" title="<?= _htmlTranslate("Select the ART given to the mother"); ?>" style="width:100%;">
                                                <option value="No ART given" <?php echo in_array('No ART given', $eidInfo['mother_treatment']) ? "selected='selected'" : ""; ?>><?= _translate("No ART given"); ?></option>
                                                <option value="Pregnancy" <?php echo in_array('Pregnancy', $eidInfo['mother_treatment']) ? "selected='selected'" : ""; ?>><?= _translate("Pregnancy"); ?></option>
                                                <option value="Labour/Delivery" <?php echo in_array('Labour/Delivery', $eidInfo['mother_treatment']) ? "selected='selected'" : ""; ?>><?= _translate("Labour/Delivery"); ?></option>
                                                <option value="Postnatal" <?php echo in_array('Postnatal', $eidInfo['mother_treatment']) ? "selected='selected'" : ""; ?>><?= _translate("Postnatal"); ?></option>
                                                <option value="Unknown" <?php echo in_array('Unknown', $eidInfo['mother_treatment']) ? "selected='selected'" : ""; ?>><?= _translate("Unknown"); ?></option>
                                            </select>
                                        </td>
                                        <th scope="row" class="labels" style="width:15%;"><?= _translate("Viral Load"); ?></th>
                                        <td style="width:35%;">
                                            <div class="input-group">
                                                <input type="number" class="form-control" value="<?= _escapeRequestValue($eidInfo['mother_vl_result'] ?? null); ?>" id="motherViralLoadCopiesPerMl" name="motherViralLoadCopiesPerMl" placeholder="<?= _htmlTranslate("Viral load (copies/mL)"); ?>" title="Viral Load" style="width:100%;" />
                                                <div class="input-group-addon"><?= _translate("copies/mL"); ?></div>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels" style="width:15%;"><?= _translate("Date of HIV diagnosis"); ?></th>
                                        <td style="width:35%">
                                            <input type="text" class="form-control date" value="<?= _escapeRequestValue($eidInfo['mother_hiv_test_date'] ?? null); ?>" name="motherHivTestDate" id="motherHivTestDate" placeholder="<?= _htmlTranslate("Enter date of Mother's HIV Test"); ?>" title="<?= _htmlTranslate("Enter date of Mother's HIV Test"); ?>" style="width:100%;" />
                                        </td>
                                        <th scope="row" class="labels" style="width:15%;"><?= _translate('Prophylactic ARV given to child'); ?><span class="mandatory">*</span></th>
                                        <td style="width:35%">
                                            <select class="form-control isRequired" name="childProphylacticArv" id="childProphylacticArv" title="<?= _htmlTranslate("Select the prophylactic ARV given to the child"); ?>" onchange="showOtherARV();" style="width:100%;">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value='nothing' <?php echo ($eidInfo['child_prophylactic_arv'] == "nothing") ? 'selected="selected"' : ''; ?>> <?= _translate('Nothing'); ?> </option>
                                                <option value='nvp' <?php echo ($eidInfo['child_prophylactic_arv'] == "nvp") ? 'selected="selected"' : ''; ?>> <?= _translate('NVP'); ?> </option>
                                                <option value='azt' <?php echo ($eidInfo['child_prophylactic_arv'] == "azt") ? 'selected="selected"' : ''; ?>> <?= _translate('AZT'); ?> </option>
                                                <option value='other' <?php echo ($eidInfo['child_prophylactic_arv'] == "other") ? 'selected="selected"' : ''; ?>> <?= _translate('Other'); ?> </option>
                                            </select>
                                            <input type="text" name="childProphylacticArvOther" value="<?= _escapeRequestValue($eidInfo['child_prophylactic_arv_other'] ?? null); ?>" id="childProphylacticArvOther" class="form-control" placeholder="<?= _htmlTranslate('Enter the other prophylactic ARV given'); ?>" title="<?= _htmlTranslate('Enter the other prophylactic ARV given'); ?>" style="display:none;width:100%;" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels" style="width:15%;"><?= _translate('Date of Initiation'); ?></th>
                                        <td style="width:35%">
                                            <input type="text" class="form-control date" value="<?= _escapeRequestValue($eidInfo['child_treatment_initiation_date'] ?? null); ?>" name="childTreatmentInitiationDate" id="childTreatmentInitiationDate" placeholder="<?= _htmlTranslate('Enter date of initiation'); ?>" style="width:100%;" />
                                        </td>
                                        <th scope="row" class="labels" style="width:15%;"><?= _translate("Infant still breastfeeding?"); ?></th>
                                        <td style="width:35%">
                                            <select class="form-control" name="hasInfantStoppedBreastfeeding" id="hasInfantStoppedBreastfeeding" title="Infant breastfeeding" style="width:100%;">
                                                <option value=''> -- Select -- </option>
                                                <option value="yes" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == "yes") ? 'selected="selected"' : ''; ?>> <?= _translate("Yes"); ?> </option>
                                                <option value="no" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == "no") ? 'selected="selected"' : ''; ?>> <?= _translate("No"); ?> </option>
                                                <option value="unknown" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == "unknown") ? 'selected="selected"' : ''; ?>> <?= _translate("Unknown"); ?> </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels" style="width:15%;"><?= _translate("Age (months) breastfeeding stopped"); ?> :</th>
                                        <td style="width:35%;">
                                            <input type="number" value="<?= _escapeRequestValue($eidInfo['age_breastfeeding_stopped_in_months'] ?? null); ?>" class="form-control" style="width:100%;display:inline;" placeholder="<?= _htmlTranslate("Age (months) breastfeeding stopped"); ?>" type="text" name="ageBreastfeedingStopped" id="ageBreastfeedingStopped" />
                                        </td>
                                        <th scope="row" style="width:15%"><?= _translate('Mode of Delivery'); ?> </th>
                                        <td style="width:35%">
                                            <select class="form-control" name="modeOfDelivery" id="modeOfDelivery" style="width:100%;">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="Normal" <?php echo ($eidInfo['mode_of_delivery'] == "Normal") ? 'selected="selected"' : ''; ?>> <?= _translate('Normal'); ?> </option>
                                                <option value="Caesarean" <?php echo ($eidInfo['mode_of_delivery'] == "Caesarean") ? 'selected="selected"' : ''; ?>> <?= _translate('Caesarean'); ?> </option>
                                                <option value="Unknown" <?php echo ($eidInfo['mode_of_delivery'] == "Unknown") ? 'selected="selected"' : ''; ?>> <?= _translate('Gravidity N*'); ?>' </option>
                                            </select>
                                        </td>
                                    </tr>
                                </table>

                                <br><br>
                                <table aria-describedby="table" class="table" aria-hidden="true">
                                    <tr>
                                        <th scope="row" colspan=4 style="border-top:#ccc 2px solid;">
                                            <h4><?= _translate("Sample Information"); ?></h4>
                                        </th>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("Sample Collection Date"); ?> <span class="mandatory">*</span> </th>
                                        <td style="width:35%;">
                                            <input class="form-control dateTime isRequired" type="text" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>" value="<?= _escapeRequestValue($eidInfo['sample_collection_date']); ?>" onchange="checkCollectionDate(this.value);" />
                                            <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                        </td>
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("Sample Dispatched On"); ?>
                                            <span class="mandatory">*</span>
                                        </th>
                                        <td style="width:35%;">
                                            <input class="form-control dateTime isRequired" type="text" name="sampleDispatchedDate" id="sampleDispatchedDate" placeholder="<?= _htmlTranslate("Sample Dispatched On"); ?>" value="<?= _escapeRequestValue($eidInfo['sample_dispatched_datetime']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15%" class="labels"><?= _translate("Sample Type"); ?> <span class="mandatory">*</span> </th>
                                        <td style="width:35%;">
                                            <select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>" style="width:100%">
                                                <?php echo $general->generateSelectOptions($specimenTypeResult, $eidInfo['specimen_type'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                        <th scope="row" class="labels"><?= _translate("Requesting Officer"); ?></th>
                                        <td>
                                            <input class="form-control" type="text" name="sampleRequestorName" id="sampleRequestorName" placeholder="<?= _htmlTranslate("Requesting Officer"); ?>" value="<?= htmlspecialchars((string) $eidInfo['sample_requestor_name']); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels"><?= _translate("Sample Requestor Phone"); ?></th>
                                        <td>
                                            <input class="form-control" type="text" name="sampleRequestorPhone" id="sampleRequestorPhone" placeholder="<?= _htmlTranslate("Requesting Officer Phone"); ?>" value="<?= htmlspecialchars((string) $eidInfo['sample_requestor_phone']); ?>" />
                                        </td>
                                        <?php if (_isAllowed('/eid/results/eid-manual-results.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                                            <th scope="row" class="labels"><?= _translate("Sample Received Date (at Testing Lab)"); ?> <span class="mandatory">*</span></th>
                                            <td>
                                                <input type="text" class="form-control dateTime isRequired" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="<?= _htmlTranslate("Enter the sample received date"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" value="<?= _escapeRequestValue($eidInfo['sample_received_at_lab_datetime']); ?>" />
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
                                        <h3 class="box-title" class="labels"><?= _translate("Reserved for Laboratory Use"); ?> </h3>
                                    </div>
                                    <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                        <tr>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Testing Platform"); ?> </th>
                                            <td style="width:35%;"><select name="eidPlatform" id="eidPlatform" class="form-control result-optional" title="<?= _htmlTranslate("Select the testing platform"); ?>">
                                                    <?= $general->generateSelectOptions($testPlatformList, $eidInfo['eid_test_platform'] . '##' . $eidInfo['instrument_id'], '-- Select --'); ?>
                                                </select>
                                            </td>

                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Machine used to test"); ?> </th>
                                            <td style="width:35%;"><select name="machineName" id="machineName" class="form-control result-optional" title="<?= _htmlTranslate("Select the instrument"); ?>">
                                                    <option value="">-- Select --</option>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Is Sample Rejected?"); ?></th>
                                            <td style="width:35%;">
                                                <select class=" form-control" name="isSampleRejected" id="isSampleRejected" title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
                                                    <option value=''> -- Select -- </option>
                                                    <option value="yes" <?php echo ($eidInfo['is_sample_rejected'] == 'yes') ? "selected='selected'" : ""; ?>> Yes </option>
                                                    <option value="no" <?php echo ($eidInfo['is_sample_rejected'] == 'no') ? "selected='selected'" : ""; ?>> No </option>
                                                </select>
                                            </td>
                                            <th scope="row" style="width:15%;" class="labels"><?= _translate("Sample Test Date"); ?> </th>
                                            <td style="width:35%;">
                                                <input type="text" class="form-control dateTime" id="sampleTestedDateTime" name="sampleTestedDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="<?= _htmlTranslate("Enter the sample test date and time"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['sample_tested_datetime'], true) ?>" />
                                            </td>
                                        </tr>
                                        <tr class=" show-rejection rejected" style="display: none">
                                            <td class="labels" style="width:15%;"><?= _translate("Rejection Date"); ?><span class="mandatory">*</span></td>
                                            <td style="width:35%;"><input class="show-rejection rejected form-control date rejection-date" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['rejection_on']); ?>" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>" /></td>
                                            <th scope="row" class="rejected labels" style="display: none;width:15%;"><?= _translate("Reason for Rejection"); ?></th>
                                            <td class="rejected" style="display: none;width:35%">
                                                <select class="form-control" name="sampleRejectionReason" id="sampleRejectionReason" title="<?= _htmlTranslate("Select the sample rejection reason"); ?>">
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($rejectionTypeResult as $type) { ?>
                                                        <optgroup label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                            <?php
                                                            foreach ($rejectionResult as $reject) {
                                                                if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                                    <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($eidInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>><?= _escapeRequestValue($reject['rejection_reason_name']); ?></option>
                                                            <?php }
                                                            } ?>
                                                        </optgroup>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>

                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Result"); ?></th>
                                            <td style="width:35%;">
                                                <select class="form-control" name="result" id="result" title="<?= _htmlTranslate("Select the test result"); ?>">
                                                    <option value=''> -- Select -- </option>
                                                    <?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
                                                        <option value="<?= _escapeRequestValue($eidResultKey); ?>" <?php echo ($eidInfo['result'] == $eidResultKey) ? "selected='selected'" : ""; ?>> <?php echo $eidResultValue; ?> </option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Tested By"); ?></th>
                                            <td style="width:35%;">
                                                <select name="testedBy" id="testedBy" class="select2 form-control" title="<?= _htmlTranslate("Select tested by"); ?>">
                                                    <?= $general->generateSelectOptions($userInfo, $eidInfo['tested_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Reviewed By"); ?></th>
                                            <td style="width:35%;">
                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control" title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($userInfo, $eidInfo['result_reviewed_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Reviewed on"); ?></th>
                                            <td style="width:35%;"><input type="text" value="<?= _escapeRequestValue($eidInfo['result_reviewed_datetime']); ?>" name="reviewedOn" id="reviewedOn" class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>" title="<?= _htmlTranslate("Enter the review date"); ?>" /></td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Approved By"); ?></th>
                                            <td style="width:35%;">
                                                <select name="approvedBy" id="approvedBy" class="form-control labSection" title="<?= _htmlTranslate("Select approved by"); ?>">
                                                    <?= $general->generateSelectOptions($userInfo, $eidInfo['result_approved_by'], '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Approved On"); ?></th>
                                            <td style="width:35%;">
                                                <input type="text" value="<?= _escapeRequestValue($eidInfo['result_approved_datetime']); ?>" class="form-control dateTime" id="approvedOnDateTime" name="approvedOnDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" <?php echo $labFieldDisabled; ?>style="width:100%;" title="<?= _htmlTranslate("Select the approval date"); ?>" />
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Results Dispatched Date"); ?></th>
                                            <td style="width:35%;">
                                                <input type="text" class="form-control dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate("Result Dispatch Date"); ?>" title="<?= _htmlTranslate("Select result dispatched date"); ?>" />
                                            </td>
                                            <th scope="row" class="labels" style="width:15%;"><?= _translate("Lab Tech. Comments"); ?> </th>
                                            <td style="width:35%;">
                                                <textarea class="form-control" id="labTechCmt" name="labTechCmt" <?php echo $labFieldDisabled; ?> style="width:100%;" placeholder="<?= _htmlTranslate("Lab technician's comments"); ?>" title="<?= _htmlTranslate("Enter the lab technician's comments"); ?>"><?= htmlspecialchars((string) $eidInfo['lab_tech_comments']); ?></textarea>
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        <?php } ?>

                    </div>
                    <!-- /.box-body -->
                    <div class="box-footer">
                        <?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
                            <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat" value="<?= _escapeRequestValue($sFormat); ?>" />
                            <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                        <?php } ?>
                        <a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();return false;"><?= _translate("Save"); ?></a>
                        <input type="hidden" name="revised" id="revised" value="no" />
                        <input type="hidden" name="formId" id="formId" value="1" />
                        <input type="hidden" name="eidSampleId" id="eidSampleId" value="<?= htmlspecialchars((string) $eidInfo['eid_id']); ?>" />
                        <input type="hidden" name="sampleCodeCol" id="sampleCodeCol" value="<?= htmlspecialchars((string) $eidInfo['sample_code']); ?>" />
                        <input type="hidden" name="oldStatus" id="oldStatus" value="<?= htmlspecialchars((string) $eidInfo['result_status']); ?>" />
                        <input type="hidden" name="provinceCode" id="provinceCode" />
                        <input type="hidden" name="provinceId" id="provinceId" />
                        <a href="/eid/requests/eid-requests.php" class="btn btn-default"> <?= _translate("Cancel"); ?></a>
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

    function checkPCRTestReason() {
        var otherReason = $("#pcrTestReason").val();
        if (otherReason == 'Other') {
            $(".reasonForRepeatPcrOther").show();
            $("#reasonForRepeatPcrOther").addClass("isRequired");
            $("#reasonForRepeatPcrOther").focus();
        } else {
            $(".reasonForRepeatPcrOther").hide();
            $("#reasonForRepeatPcrOther").removeClass("isRequired");
            $('#reasonForRepeatPcrOther').val("");
        }
    }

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
                function(data) {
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
        const child = JSON.parse(pDetails);
        // Only ever switched on: a pick must not undo the choice to encrypt
        if (child['is_encrypted'] === 'yes') {
            $("#encryptPII").val('yes');
        }
        const valueOf = (key) => String(child[key] ?? '').trim();
        // The same child keeps what is on the form when the record has nothing
        const fill = (selector, value) => {
            if (value !== '') {
                $(selector).val(value);
            }
        };
        // Two records without an ID cannot be told apart, so they count as two children
        const anotherChild = isAnotherPatient(valueOf('child_id'), '#childId') || valueOf('child_id') === '';
        if (anotherChild) {
            $("#childId, #childName, #childGender, #mothersId, #mothersName, #mothersDob, #motherAgeInYears").val('');
            $("#caretakerPhoneNumber, #caretakerAddress").val('');
            $("#isMotherAlive, #infantOnPMTCTProphylaxis, #mothersHIVStatus, #modeOfDelivery").val('');
            $("#motherTreatment").val([]).trigger('change');
            $("#motherViralLoadCopiesPerMl, #motherHivTestDate, #childTreatmentInitiationDate").val('');
            $("#childProphylacticArvOther").val('');
            $("#childProphylacticArv").val('').trigger('change');
            $("#hasInfantStoppedBreastfeeding, #ageBreastfeedingStopped").val('');
        }
        fill("#childId", valueOf('child_id'));
        fill("#childName", valueOf('name'));
        fill("#childGender", valueOf('gender'));
        // An age without a date of birth never replaces the date of birth of the same child
        if (anotherChild || valueOf('dob') !== '' || (valueOf('age') !== '' && $("#childDob").val() === '')) {
            setPickedChildAge(valueOf('dob'), valueOf('age'));
        }
        fill("#mothersId", valueOf('mother_id'));
        fill("#mothersName", valueOf('mother_name'));
        const motherDob = valueOf('mother_dob');
        if (motherDob !== '') {
            // The change also fills in the mother's age
            $("#mothersDob").val(motherDob).trigger('change');
        }
        fill("#caretakerPhoneNumber", valueOf('caretaker_no'));
        fill("#caretakerAddress", valueOf('caretaker_address'));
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
                function(data) {
                    if (data != "") {
                        details = data.split("###");
                        $("#province").html(details[0]);
                        $("#district").html(details[1]);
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
        var motherVlText = $("#motherViralLoadText").val();
        if (motherVlText != '') {
            $("#motherViralLoadCopiesPerMl").val('');
        }
    }

    $(document).ready(function() {
        checkCollectionDate('<?php echo _jsStringEscape($eidInfo['sample_collection_date']); ?>');

        $("#labId,#facilityId,#sampleCollectionDate").on('change', function() {
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleDispatchedDate").val() == "") {
                $('#sampleDispatchedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleReceivedDate").val() == "") {
                // $('#sampleReceivedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }

            if ($("#labId").val() != "") {
                $.post("/internal/sample-types", {
                        facilityId: $('#labId').val(),
                        testType: 'eid'
                    },
                    function(data) {
                        if (data != "") {
                            $("#specimenType").html(data);
                        }
                    });
            }
        });
        getfacilityProvinceDetails($("#facilityId").val());
        $('.select2').mentat();
        $('#motherTreatment').mentat({
            width: '100%',
            placeholder: "ART given to the Mother during"
        });
        $('#labId').mentat({
            width: '100%',
            placeholder: "Select Testing Lab"
        });
        $('#reviewedBy').mentat({
            width: '100%',
            placeholder: "Select Reviewed By"
        });
        $('#testedBy').mentat({
            width: '100%',
            placeholder: "Select Tested By"
        });

        $('#approvedBy').mentat({
            width: '100%',
            placeholder: "Select Approved By"
        });

        $('#district').mentat({
            placeholder: "District"
        });
        $('#province').mentat({
            placeholder: "Province"
        });
        $('#facilityId').mentat({
            placeholder: "Select Clinic/Health Center"
        });
        $("#motherViralLoadCopiesPerMl").on("change keyup paste", function() {
            var motherVl = $("#motherViralLoadCopiesPerMl").val();
            //var motherVlText = $("#motherViralLoadText").val();
            if (motherVl != '') {
                $("#motherViralLoadText").val('');
            }
        });

        $("#eidPlatform").on("change", function() {
            if (this.value != "") {
                getMachine(this.value);
            }
        });
        getMachine($("#eidPlatform").val());

    });

    function getMachine(value) {
        $.post("/instruments/get-machine-names-by-instrument.php", {
                instrumentId: value,
                machine: <?php echo empty($eidInfo['import_machine_name']) ? '""' : $eidInfo['import_machine_name']; ?>,
                testType: 'eid'
            },
            function(data) {
                $('#machineName').html('');
                if (data != "") {
                    $('#machineName').append(data);
                }
            });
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
</script>