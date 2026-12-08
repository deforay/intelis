<?php
// imported in eid-add-request.php based on country in global config
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\EidService;
use App\Utilities\DateUtility;
// Getting the list of Provinces, Districts and Facilities

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);
$eidResults = $eidService->getEidResults();

$specimenTypeResult = $eidService->getEidSampleTypes();

$labFieldDisabled = '';
// $rejectionReason = '';
$rKey = '';
$sKey = '';
$sFormat = '';
if ($general->isSTSInstance()) {
    $sampleCodeKey = 'remote_sample_code_key';
    $sampleCode = 'remote_sample_code';
    $rKey = 'R';
} else {
    $sampleCodeKey = 'sample_code_key';
    $sampleCode = 'sample_code';
    $rKey = '';
}
$cpyReq = $general->getGlobalConfig('eid_copy_request_save_and_next');
$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, null, '-- Select --');
?>
<style>
    .prevResult {
        margin-right: 5px;
    }
</style>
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
                <form class="form-horizontal" method="post" name="addEIDRequestForm" id="addEIDRequestForm"
                    autocomplete="off" action="eid-add-request-helper.php">
                    <div class="box-body">
                        <div class="box box-default">
                            <div class="box-body">
                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate('HEALTH FACILITY INFORMATION'); ?></h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title" style="font-size:1em;">To be filled by requesting
                                        Clinician/Nurse</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr>
                                        <?php if ($general->isSTSInstance()) { ?>
                                            <td><label for="sampleCode"><?= _translate('Sample ID'); ?> </label></td>
                                            <td>
                                                <span id="sampleCodeInText"
                                                    style="width:100%;border-bottom:1px solid #333;"></span>
                                                <input type="hidden" id="sampleCode" name="sampleCode" />
                                            </td>
                                        <?php } else { ?>
                                            <td><label for="sampleCode"><?= _translate('Sample ID'); ?> </label><span
                                                    class="mandatory">*</span></td>
                                            <td>
                                                <input type="text" class="form-control isRequired" id="sampleCode"
                                                    name="sampleCode" placeholder="<?= _htmlTranslate('Sample ID'); ?>"
                                                    title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>"
                                                    style="width:100%;" readonly="readonly" />
                                            </td>
                                        <?php } ?>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                    <tr>
                                        <td style="width:25%"><label for="province"><?= _translate('Region'); ?>
                                            </label><span class="mandatory">*</span><br>
                                            <select class="form-control isRequired" name="province" id="province"
                                                title="<?= _htmlTranslate('Select province'); ?>" style="width:100%;"
                                                onchange="getfacilityDetails(this);">
                                                <?php echo $province; ?>
                                            </select>
                                        </td>
                                        <td style="width:25%"><label for="district"><?= _translate('District'); ?>
                                            </label><span class="mandatory">*</span><br>
                                            <select class="form-control isRequired" name="district" id="district"
                                                title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
                                                onchange="getfacilityDistrictwise(this);">
                                                <option value=""> -- Select -- </option>
                                            </select>
                                        </td>
                                        <td style="width:25%">
                                            <label for="facilityId"><?= _translate('Facility'); ?> </label><span
                                                class="mandatory">*</span><br>
                                            <select class="form-control isRequired " name="facilityId" id="facilityId"
                                                title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;"
                                                onchange="getfacilityProvinceDetails(this),fillFacilityDetails();">
                                                <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                <?php foreach ($healthFacilitiesAllColumns as $hFacility) { ?>
                                                    <option value="<?= _escapeRequestValue($hFacility['facility_id']); ?>"
                                                        data-code="<?php echo $hFacility['facility_code']; ?>" <?php echo (isset($_SESSION['eidData']['facility_id']) && $_SESSION['eidData']['facility_id'] == $hFacility['facility_id']) ? 'selected="selected"' : ''; ?>>
                                                        <?php echo $hFacility['facility_name']; ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td style="width:25%">
                                            <label for="facilityCode"><?= _translate('Facility Code'); ?> </label><br>
                                            <input type="text" class="form-control" style="width:100%;"
                                                name="facilityCode" id="facilityCode"
                                                placeholder="<?= _htmlTranslate('Clinic/Health Center Code'); ?>"
                                                title="<?= _htmlTranslate('Enter clinic/health center code'); ?>">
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
                                                        <?php echo (isset($_SESSION['eidData']['funding_source']) && $_SESSION['eidData']['funding_source'] == $fundingSource['funding_source_id']) ? 'selected="selected"' : ''; ?>>
                                                        <?= $fundingSource['funding_source_name']; ?>
                                                    </option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td style="width:25%">
                                            <label for="implementingPartner"><?= _translate('Implementing Partner'); ?>
                                            </label><br>

                                            <select class="form-control" name="implementingPartner"
                                                id="implementingPartner"
                                                title="<?= _htmlTranslate('Select implementing partner'); ?>"
                                                style="width:100%;">
                                                <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                <?php
                                                foreach ($implementingPartnerList as $implementingPartner) {
                                                    ?>
                                                    <option
                                                        value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>"
                                                        <?php echo (isset($_SESSION['eidData']['implementing_partner']) && $_SESSION['eidData']['implementing_partner'] == $implementingPartner['i_partner_id']) ? 'selected="selected"' : ''; ?>>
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
                                                <?= $general->generateSelectOptions($testingLabs, $_SESSION['eidData']['lab_id'], '-- Select --'); ?>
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
                                        title="<?= _htmlTranslate('Enter art number or patient name'); ?>" />&nbsp;&nbsp;
                                    <a style="margin-top:-0.35%;" href="javascript:void(0);"
                                        class="btn btn-default btn-sm"
                                        onclick="showPatientList($('#childIdNo').val(), 0);"><em
                                            class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search by Child"); ?></a>
                                            <span id="showEmptyResult"
                                        style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;<?= _translate('No Patient Found'); ?></strong></span>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr class="encryptPIIContainer">
                                        <th scope="row" style="width:15% !important"><label
                                                for="encryptPII"><?= _translate('Encrypt PII'); ?> </label></th>
                                        <td>
                                            <select name="encryptPII" id="encryptPII" class="form-control"
                                                title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                                <option value=""><?= _translate('--Select--'); ?></option>
                                                <option value="no" selected='selected'><?= _translate('No'); ?></option>
                                                <option value="yes"><?= _translate('Yes'); ?></option>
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
                                                style="width:100%;" onchange="" />
                                            <span class="artNoGroup"></span>
                                        </td>
                                        <th scope="row" style="width:15% !important"><label
                                                for="childName"><?= _translate('Infant name'); ?> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control " id="childName" name="childName"
                                                placeholder="<?= _htmlTranslate('Infant name'); ?>"
                                                title="<?= _htmlTranslate('Enter Infant Name'); ?>"
                                                style="width:100%;" onchange="" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="childDob"><?= _translate('Date of Birth'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td>
                                            <input type="text" class="form-control date" id="childDob" name="childDob"
                                                placeholder="<?= _htmlTranslate('Date of birth'); ?>"
                                                title="<?= _htmlTranslate('Enter Date of birth'); ?>"
                                                style="width:100%;" onchange="calculateAgeInMonths();" />
                                            <input type="checkbox" name="ageUnreported" id="ageUnreported"
                                                onclick="updateAgeInfo();" /> <label
                                                for="dob"><?= _translate('Unreported'); ?> </label>

                                        </td>
                                        <th scope="row"><?= _translate('Infant Age (months)'); ?></th>
                                        <td><input type="number" max="24" maxlength="2"
                                                oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))"
                                                class="form-control" id="childAge" name="childAge"
                                                placeholder="<?= _htmlTranslate('Age'); ?>"
                                                title="<?= _htmlTranslate('Age'); ?>" style="width:100%;" /></td>

                                    </tr>
                                    <tr>
                                        <th scope="row"><label for="childGender"><?= _translate('Sex'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td>
                                            <select class="form-control isRequired" name="childGender" id="childGender">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value='male'> <?= _translate('Male'); ?> </option>
                                                <option value='female'> <?= _translate('Female'); ?> </option>
                                                <option value='unreported'> <?= _translate('Unreported'); ?> </option>

                                            </select>
                                        </td>

                                        <th scope="row"><?= _translate('Universal Health Coverage'); ?></th>
                                        <td><input type="text" name="healthInsuranceCode" id="healthInsuranceCode"
                                                class="form-control"
                                                placeholder="<?= _htmlTranslate('Enter Universal Health Coverage'); ?>"
                                                title="<?= _htmlTranslate('Enter Universal Health Coverage'); ?>"
                                                maxlength="32" /></td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Weight of the day'); ?></th>
                                        <td><input type="text" class="form-control forceNumeric" id="childWeight"
                                                name="childWeight"
                                                placeholder="<?= _htmlTranslate('Infant weight of the day in Kg'); ?>"
                                                title="<?= _htmlTranslate('Infant weight of the day in Kg'); ?>"
                                                style="width:100%;" /></td>

                                        <th scope="row"><?= _translate('Caretaker phone number'); ?></th>
                                        <td><input type="text" class="form-control phone-number"
                                                id="caretakerPhoneNumber" name="caretakerPhoneNumber"
                                                maxlength="<?= $maxPhoneLength; ?>"
                                                placeholder="<?= _htmlTranslate('Caretaker Phone Number'); ?>"
                                                title="<?= _htmlTranslate('Caretaker Phone Number'); ?>"
                                                style="width:100%;" /></td>


                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Infant caretaker address'); ?></th>
                                        <td><textarea class="form-control " id="caretakerAddress"
                                                name="caretakerAddress"
                                                placeholder="<?= _htmlTranslate('Caretaker Address'); ?>"
                                                title="<?= _htmlTranslate('Caretaker Address'); ?>"
                                                style="width:100%;"></textarea></td>

                                        <th scope="row"><?= _translate('Prophylactic ARV given to child'); ?><span
                                                class="mandatory">*</span></th>
                                        <td>
                                            <select class="form-control isRequired" name="childProphylacticArv"
                                                id="childProphylacticArv"
                                                title="<?= _htmlTranslate('Prophylactic ARV given to child'); ?>"
                                                onchange="showOtherARV();">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value='nothing'> <?= _translate('Nothing'); ?> </option>
                                                <option value='nvp'> <?= _translate('NVP'); ?> </option>
                                                <option value='azt'> <?= _translate('AZT'); ?> </option>
                                                <option value='other'> <?= _translate('Other'); ?> </option>
                                            </select>
                                            <input type="text" name="childProphylacticArvOther"
                                                id="childProphylacticArvOther" class="form-control"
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
                                                placeholder="<?= _htmlTranslate('Enter date of initiation'); ?>" />
                                        </td>
                                    </tr>
                                </table>

                                <br><br>
                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("MOTHER'S INFORMATION"); ?></h3>
                                    &nbsp;&nbsp;&nbsp;
                                    <input style="width:30%;" type="text" name="matherNo" id="matherNo" class=""
                                        placeholder="<?= _htmlTranslate('Enter Infant Identification Number or Mother Name'); ?>"
                                        title="<?= _htmlTranslate('Enter art number or patient name'); ?>" />&nbsp;&nbsp;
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
                                            <input type="text" class="form-control" id="mothersName" name="mothersName"
                                                placeholder="<?= _htmlTranslate('Mother name'); ?>"
                                                title="<?= _htmlTranslate('Enter Infant Name'); ?>"
                                                style="width:100%;" onchange="" />
                                        </td>
                                        <th scope="row"><label for="dob"><?= _translate('Date of Birth'); ?> <span
                                                    class="mandatory">*</span> </label></th>
                                        <td>
                                            <input type="text" class="form-control isRequired" id="mothersDob"
                                                name="mothersDob" placeholder="<?= _htmlTranslate('Date of birth'); ?>"
                                                title="<?= _htmlTranslate('Enter Date of birth'); ?>"
                                                style="width:100%;" onchange="calculateAgeInMonths();" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Date of next appointment'); ?>
                                        </th>
                                        <td>
                                            <input class="form-control" type="text" name="nextAppointmentDate"
                                                id="nextAppointmentDate"
                                                placeholder="<?= _htmlTranslate('Date of next appointment'); ?>" />
                                        </td>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Mode of Delivery'); ?>
                                        </th>
                                        <td>
                                            <select class="form-control" name="modeOfDelivery" id="modeOfDelivery"
                                                onchange="showOtherOption(this.value)">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="Normal"> <?= _translate('Normal'); ?> </option>
                                                <option value="Caesarean"> <?= _translate('Caesarean'); ?> </option>
                                                <option value="Unknown"> <?= _translate('Gravidity N*'); ?>' </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Number of exposed children'); ?>
                                        </th>
                                        <td>
                                            <input class="form-control forceNumeric" type="text"
                                                name="noOfExposedChildren" id="noOfExposedChildren"
                                                placeholder="<?= _htmlTranslate('Number of exposed children'); ?>" />
                                        </td>
                                        <th scope="row" style="width:18% !important">
                                            <?= _translate('Number of infected children'); ?>
                                        </th>
                                        <td>
                                            <input class="form-control forceNumeric" type="text"
                                                name="noOfInfectedChildren" id="noOfInfectedChildren"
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
                                                <option value="Nothing"> <?= _translate('Nothing'); ?> </option>
                                                <option value="TELE (TDF+TC+EFV)">
                                                    <?= _translate('TELE (TDF+TC+EFV)'); ?>
                                                </option>
                                                <option value="other"><?= _translate('Other'); ?></option>
                                            </select>
                                            <input type="text" class="form-control" name="motherArvProtocolOther"
                                                id="motherArvProtocolOther" style="display:none;" />

                                        </td>
                                        <th scope="row"><?= _translate('Date of Initiation'); ?></th>
                                        <td>
                                            <input type="text" class="form-control date"
                                                name="motherTreatmentInitiationDate" id="motherTreatmentInitiationDate"
                                                placeholder="<?= _htmlTranslate('Enter date of initiation'); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate("Date of HIV diagnosis"); ?></th>
                                        <td>
                                            <input type="text" class="form-control date" name="motherHivTestDate"
                                                id="motherHivTestDate"
                                                placeholder="<?= _htmlTranslate("Enter date of Mother's Hiv Test"); ?>"
                                                title="<?= _htmlTranslate("Enter date of Mother's Hiv Test"); ?>" />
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
                                                <option value="yes" <?php echo (isset($_SESSION['eidData']['is_child_symptomatic']) && !empty($_SESSION['eidData']['is_child_symptomatic']) && $_SESSION['eidData']['is_child_symptomatic'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo (isset($_SESSION['eidData']['is_child_symptomatic']) && !empty($_SESSION['eidData']['is_child_symptomatic']) && $_SESSION['eidData']['is_child_symptomatic'] == 'no') ? 'selected="selected"' : ''; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Date of Weaning?'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <input type="text"
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['date_of_weaning']); ?>"
                                                class="form-control date" name="dateOfWeaning" id="dateOfWeaning"
                                                title="<?= _htmlTranslate('Enter date of weaning'); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of weaning'); ?>" />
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
                                                <option value="yes" <?php echo (isset($_SESSION['eidData']['was_child_breastfed']) && !empty($_SESSION['eidData']['was_child_breastfed']) && $_SESSION['eidData']['was_child_breastfed'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo (isset($_SESSION['eidData']['was_child_breastfed']) && !empty($_SESSION['eidData']['was_child_breastfed']) && $_SESSION['eidData']['was_child_breastfed'] == 'no') ? 'selected="selected"' : ''; ?>> <?= _translate('No'); ?> </option>
                                                <option value="unknown" <?php echo (isset($_SESSION['eidData']['was_child_breastfed']) && !empty($_SESSION['eidData']['was_child_breastfed']) && $_SESSION['eidData']['was_child_breastfed'] == 'unknown') ? 'selected="selected"' : ''; ?>> <?= _translate('Unknown'); ?>
                                                </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important"><?= _translate('If Yes,'); ?> </th>
                                        <td style="width:30% !important">
                                            <select class="form-control" name="choiceOfFeeding" id="choiceOfFeeding">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="Exclusive" <?php echo (isset($_SESSION['eidData']['choice_of_feeding']) && !empty($_SESSION['eidData']['choice_of_feeding']) && $_SESSION['eidData']['choice_of_feeding'] == 'Exclusive') ? 'selected="selected"' : ''; ?>><?= _translate('Exclusive'); ?>
                                                </option>
                                                <option value="Mixed" <?php echo (isset($_SESSION['eidData']['choice_of_feeding']) && !empty($_SESSION['eidData']['choice_of_feeding']) && $_SESSION['eidData']['choice_of_feeding'] == 'Mixed') ? 'selected="selected"' : ''; ?>><?= _translate('Mixed'); ?></option>
                                                <option value="Exclusive formula feeding" <?php echo (isset($_SESSION['eidData']['choice_of_feeding']) && !empty($_SESSION['eidData']['choice_of_feeding']) && $_SESSION['eidData']['choice_of_feeding'] == 'Exclusive formula feeding') ? 'selected="selected"' : ''; ?>>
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
                                                <option value="yes" <?php echo (isset($_SESSION['eidData']['is_child_on_cotrim']) && !empty($_SESSION['eidData']['is_child_on_cotrim']) && $_SESSION['eidData']['is_child_on_cotrim'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo (isset($_SESSION['eidData']['is_child_on_cotrim']) && !empty($_SESSION['eidData']['is_child_on_cotrim']) && $_SESSION['eidData']['is_child_on_cotrim'] == 'no') ? 'selected="selected"' : ''; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('If Yes, Date of Initiation'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <input type="text"
                                                value="<?php echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['child_started_cotrim_date']); ?>"
                                                class="form-control date" name="childStartedCotrimDate"
                                                id="childStartedCotrimDate"
                                                title="<?= _htmlTranslate('Enter date of Initiation'); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of Initiation'); ?>" />

                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('Is the child on ART?'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <select class="form-control" name="infantArtStatus" id="infantArtStatus">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo (isset($_SESSION['eidData']['infant_art_status']) && !empty($_SESSION['eidData']['infant_art_status']) && $_SESSION['eidData']['infant_art_status'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo (isset($_SESSION['eidData']['infant_art_status']) && !empty($_SESSION['eidData']['infant_art_status']) && $_SESSION['eidData']['infant_art_status'] == 'no') ? 'selected="selected"' : ''; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row" style="width:16% !important">
                                            <?= _translate('If Yes, Date of Initiation'); ?>
                                        </th>
                                        <td style="width:30% !important">
                                            <input type="text"
                                                value="<?php echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['child_started_art_date']); ?>"
                                                class="form-control date" name="childStartedArtDate"
                                                id="childStartedArtDate"
                                                title="<?= _htmlTranslate('Enter date of Initiation'); ?>"
                                                placeholder="<?= _htmlTranslate('Enter date of Initiation'); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Stopped breastfeeding ?'); ?></th>
                                        <td>
                                            <select class="form-control" name="hasInfantStoppedBreastfeeding"
                                                id="hasInfantStoppedBreastfeeding">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo (isset($_SESSION['eidData']['has_infant_stopped_breastfeeding']) && !empty($_SESSION['eidData']['has_infant_stopped_breastfeeding']) && $_SESSION['eidData']['has_infant_stopped_breastfeeding'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo (isset($_SESSION['eidData']['has_infant_stopped_breastfeeding']) && !empty($_SESSION['eidData']['has_infant_stopped_breastfeeding']) && $_SESSION['eidData']['has_infant_stopped_breastfeeding'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('No'); ?> </option>
                                                <option value="unknown" <?php echo (isset($_SESSION['eidData']['has_infant_stopped_breastfeeding']) && !empty($_SESSION['eidData']['has_infant_stopped_breastfeeding']) && $_SESSION['eidData']['has_infant_stopped_breastfeeding'] == 'yes') ? 'selected="selected"' : ''; ?>> <?= _translate('Unknown'); ?>
                                                </option>
                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Age (months) breastfeeding stopped'); ?> </th>
                                        <td>
                                            <input type="number"
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['age_breastfeeding_stopped_in_months'] ?? ''); ?>"
                                                class="form-control" style="max-width:200px;display:inline;"
                                                placeholder="<?= _htmlTranslate('Age (months) breastfeeding stopped'); ?>"
                                                type="text" name="ageBreastfeedingStopped"
                                                id="ageBreastfeedingStopped" />
                                        </td>
                                    </tr>

                                    <tr>
                                        <th scope="row"><?= _translate('Requesting Clinician Name'); ?> <i
                                                class="fa fa-pen-to-square" aria-hidden="true"></i></th>
                                        <td> <select
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['clinician_name'] ?? null); ?>"
                                                class="form-control editableSelectClinician" id="clinicianName"
                                                name="clinicianName"
                                                placeholder="<?= _htmlTranslate('Requesting Clinician Name'); ?>"
                                                title="<?= _htmlTranslate('Enter request clinician'); ?>">
                                                <option value=""> --Choose Request Clinician--</option>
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
                                            <input type="radio" class="form-check" name="serologicalTest"
                                                id="serologicalTestPositive" value="positive" <?php echo (isset($_SESSION['eidData']['serological_test']) && !empty($_SESSION['eidData']['serological_test']) && $_SESSION['eidData']['serological_test'] == 'positive') ? 'selected="selected"' : ''; ?> />&nbsp;&nbsp;<label
                                                for="serologicalTestPositive"><?= _translate('Positive'); ?></label>&nbsp;&nbsp;&nbsp;
                                            <input type="radio" class="form-check" name="serologicalTest"
                                                id="serologicalTestNegative" value="negative" <?php echo (isset($_SESSION['eidData']['serological_test']) && !empty($_SESSION['eidData']['serological_test']) && $_SESSION['eidData']['serological_test'] == 'negative') ? 'selected="selected"' : ''; ?> />&nbsp;&nbsp;<label
                                                for="serologicalTestNegative"><?= _translate('Negative'); ?>&nbsp;&nbsp;&nbsp;
                                                <input type="radio" class="form-check" name="serologicalTest"
                                                    id="serologicalTestNotDone" value="notdone" <?php echo (isset($_SESSION['eidData']['serological_test']) && !empty($_SESSION['eidData']['serological_test']) && $_SESSION['eidData']['serological_test'] == 'notdone') ? 'selected="selected"' : ''; ?> />&nbsp;&nbsp;<label
                                                    for="serologicalTestNotDone"><?= _translate('Not Done'); ?>&nbsp;&nbsp;&nbsp;
                                        </td>
                                    </tr>
                                    <tr>
                                        <td style="text-align:center;" scope="row">
                                            <?= _translate('Previous PCR Tests'); ?> <br><br>PCR
                                            1<br><br><br>PCR2<br><br><br>PCR 3
                                        </td>
                                        <td>
                                            <?= _translate('Date of sample collection'); ?><br> <br>
                                            <input class="form-control date" type="text"
                                                value="<?php echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['pcr_1_test_date']); ?>"
                                                name="pcr1TestDate" id="pcr1TestDate"
                                                placeholder="<?= _htmlTranslate('Test date'); ?>" /><br>
                                            <input class="form-control date" type="text"
                                                value="<?php echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['pcr_21_test_date']); ?>"
                                                name="pcr2TestDate" id="pcr2TestDate"
                                                placeholder="<?= _htmlTranslate('Test date'); ?>" /><br>
                                            <input class="form-control date" type="text"
                                                value="<?php echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['pcr_3_test_date']); ?>"
                                                name="pcr3TestDate" id="pcr3TestDate"
                                                placeholder="<?= _htmlTranslate('Test date'); ?>" />
                                        </td>
                                        <td>
                                            <?= _translate('Results'); ?><br><br>
                                            <input type="text" class="form-control input-sm"
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['pcr_1_test_result']); ?>"
                                                name="pcr1TestResult" id="pcr1TestResult" /><br>
                                            <input type="text" class="form-control input-sm"
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['pcr_2_test_result']); ?>"
                                                name="pcr2TestResult" id="pcr2TestResult" /><br>
                                            <input type="text" class="form-control input-sm"
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['pcr_3_test_result']); ?>"
                                                name="pcr3TestResult" id="pcr3TestResult" /><br>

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
                                                <option value="1st Test for well child born of HIV+ mother" <?php echo (isset($_SESSION['eidData']['sample_collection_reason']) && !empty($_SESSION['eidData']['sample_collection_reason']) && $_SESSION['eidData']['sample_collection_reason'] == '1st Test for well child born of HIV+ mother') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('1st Test for well child born of HIV+ mother'); ?>
                                                </option>
                                                <option value="1st Test for sick child" <?php echo (isset($_SESSION['eidData']['sample_collection_reason']) && !empty($_SESSION['eidData']['sample_collection_reason']) && $_SESSION['eidData']['sample_collection_reason'] == '1st Test for sick child') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('1st Test for sick child'); ?>
                                                </option>
                                                <option value="Repeat Testing for 6 weeks after weaning" <?php echo (isset($_SESSION['eidData']['sample_collection_reason']) && !empty($_SESSION['eidData']['sample_collection_reason']) && $_SESSION['eidData']['sample_collection_reason'] == 'Repeat Testing for 6 weeks after weaning') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('Repeat Testing for 6 weeks after weaning'); ?>
                                                </option>
                                                <option value="Repeat Testing due to loss of 1st sample" <?php echo (isset($_SESSION['eidData']['sample_collection_reason']) && !empty($_SESSION['eidData']['sample_collection_reason']) && $_SESSION['eidData']['sample_collection_reason'] == 'Repeat Testing due to loss of 1st sample') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('Repeat Testing due to loss of 1st sample'); ?>
                                                </option>
                                                <option
                                                    value="Repeat due to clinical suspicion following negative 1st test"
                                                    <?php echo (isset($_SESSION['eidData']['sample_collection_reason']) && !empty($_SESSION['eidData']['sample_collection_reason']) && $_SESSION['eidData']['sample_collection_reason'] == 'Repeat due to clinical suspicion following negative 1st test') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('Repeat due to clinical suspicion following negative 1st test'); ?>
                                                </option>
                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Point of Entry'); ?></th>
                                        <td>
                                            <select class="form-control" name="labTestingPoint" id="labTestingPoint"
                                                onchange="showTestingPointOther();">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="PMTCT(PT)" <?php echo (isset($_SESSION['eidData']['lab_testing_point']) && !empty($_SESSION['eidData']['lab_testing_point']) && $_SESSION['eidData']['lab_testing_point'] == 'PMTCT(PT)') ? 'selected="selected"' : ''; ?>><?= _translate('PMTCT(PT)'); ?>
                                                </option>
                                                <option value="IWC(IC)" <?php echo (isset($_SESSION['eidData']['lab_testing_point']) && !empty($_SESSION['eidData']['lab_testing_point']) && $_SESSION['eidData']['lab_testing_point'] == 'IWC(IC)') ? 'selected="selected"' : ''; ?>> <?= _translate('IWC(IC)'); ?>
                                                </option>
                                                <option value="Hospitalization (HO)" <?php echo (isset($_SESSION['eidData']['lab_testing_point']) && !empty($_SESSION['eidData']['lab_testing_point']) && $_SESSION['eidData']['lab_testing_point'] == 'Hospitalization (HO)') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('Hospitalization (HO)'); ?>'
                                                </option>
                                                <option value="Consultation (CS)" <?php echo (isset($_SESSION['eidData']['lab_testing_point']) && !empty($_SESSION['eidData']['lab_testing_point']) && $_SESSION['eidData']['lab_testing_point'] == 'Consultation (CS)') ? 'selected="selected"' : ''; ?>>
                                                    <?= _translate('Consultation (CS)'); ?>
                                                </option>
                                                <option value="EPI(PE)" <?php echo (isset($_SESSION['eidData']['lab_testing_point']) && !empty($_SESSION['eidData']['lab_testing_point']) && $_SESSION['eidData']['lab_testing_point'] == 'EPI(PE)') ? 'selected="selected"' : ''; ?>> <?= _translate('EPI(PE)'); ?>
                                                </option>
                                                <option value="other"><?= _translate('Other'); ?></option>
                                            </select>
                                            <input type="text" name="labTestingPointOther" id="labTestingPointOther"
                                                class="form-control"
                                                title="<?= _htmlTranslate('Enter the other point of entry') ?>"
                                                placeholder="<?= _htmlTranslate('Enter the other point of entry') ?>"
                                                style="display:none;" />
                                        </td>
                                    </tr>
                                        <tr>
                                            <th scope="row"><label for=""><?= _translate('Lab Assigned Code'); ?> </label>
                                            </th>
                                            <td>
                                                <input type="text"
                                                    value="<?= _escapeRequestValue($_SESSION['eidData']['lab_assigned_code']); ?>"
                                                    class="form-control" id="labAssignedCode" name="labAssignedCode"
                                                    placeholder="<?= _htmlTranslate("Enter Lab Assigned Code"); ?>"
                                                    title="Enter Lab Assigned Code" <?php echo $labFieldDisabled; ?>
                                                    onchange="" style="width:100%;"
                                                    onblur='checkNameValidation("form_eid","lab_assigned_code",this,null,"<?= _jsTranslate("This lab assigned code already exists. Enter a different code."); ?>",null)' />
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
                                            <input class="form-control dateTime isRequired" value="<?php if (isset($_SESSION['eidData']['sample_collection_date']) && !empty($_SESSION['eidData']['sample_collection_date'])) {
                                                echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['sample_collection_date'], true);
                                            } ?>" type="text" name="sampleCollectionDate" id="sampleCollectionDate"
                                                placeholder="<?= _htmlTranslate('Sample Collection Date'); ?>"
                                                onchange="generateSampleCode(); checkCollectionDate(this.value);" />
                                            <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                        </td>
                                        <th scope="row" style="width:15% !important" class="labels">Sample Type <span
                                                class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <select name="specimenType" id="specimenType"
                                                class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>"
                                                style="width:100%">
                                                <?php echo $general->generateSelectOptions($specimenTypeResult, $_SESSION['eidData']['specimen_type'], '-- Select --'); ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th style="width:15% !important;"><?= _translate('Recollected'); ?></th>
                                        <td style="width:35% !important;">
                                            <select class="form-control" name="isSampleRecollected"
                                                id="isSampleRecollected">
                                                <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                <option value="yes" <?php echo (isset($_SESSION['eidData']['is_sample_recollected']) && !empty($_SESSION['eidData']['is_sample_recollected']) && $_SESSION['eidData']['is_sample_recollected'] == 'yes') ? "selected='selected'" : ""; ?>> <?= _translate('Yes'); ?> </option>
                                                <option value="no" <?php echo (isset($_SESSION['eidData']['is_sample_recollected']) && !empty($_SESSION['eidData']['is_sample_recollected']) && $_SESSION['eidData']['is_sample_recollected'] == 'no') ? "selected='selected'" : ""; ?>> <?= _translate('No'); ?> </option>
                                            </select>
                                        </td>
                                        <th scope="row"><?= _translate('Name of health personnel'); ?></th>
                                        <td>
                                            <input
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['sample_requestor_name'] ?? null); ?>"
                                                class="form-control" type="text" name="sampleRequestorName"
                                                id="sampleRequestorName"
                                                placeholder="<?= _htmlTranslate('Requesting Officer'); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Contact Number'); ?></th>
                                        <td>
                                            <input
                                                value="<?= _escapeRequestValue($_SESSION['eidData']['sample_requestor_phone'] ?? null); ?>"
                                                class="form-control phone-number" type="text"
                                                name="sampleRequestorPhone" id="sampleRequestorPhone"
                                                maxlength="<?= $maxPhoneLength; ?>"
                                                placeholder="<?= _htmlTranslate('Requesting Officer Phone'); ?>" />
                                        </td>
                                        <?php if ($general->isLISInstance()) { ?>
                                            <th scope="row"><label for=""><?= _translate('Sample Received Date'); ?>
                                                </label></th>
                                            <td>
                                                <input type="text" class="form-control dateTime" id="sampleReceivedDate"
                                                    name="sampleReceivedDate"
                                                    placeholder="<?= _htmlTranslate("Sample Reception Date"); ?>"
                                                    title="<?= _htmlTranslate("Enter Sample Reception Date"); ?>" value="<?php if (isset($_SESSION['eidData']['sample_received_at_lab_datetime']) && !empty($_SESSION['eidData']['sample_received_at_lab_datetime'])) {
                                                          echo DateUtility::humanReadableDateFormat($_SESSION['eidData']['sample_received_at_lab_datetime'], true);
                                                      } ?>" onchange="" style="width:100%;" />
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
                                        <h3 class="box-title"><?= _translate('Reserved for Laboratory Use'); ?> </h3>
                                    </div>
                                    <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                        <tr>
                                            <th><?= _translate('EID Number'); ?> </th>
                                            <td>
                                                <input name="eidNumber" id="eidNumber" class="form-control"
                                                    placeholder="<?= _htmlTranslate('Enter EID Number'); ?>"
                                                    title="<?= _htmlTranslate('Enter EID Number'); ?>">
                                            </td>
                                            <th><?= _translate('Testing Platform'); ?> </th>
                                            <td>
                                                <select name="eidPlatform" id="eidPlatform" class="form-control"
                                                    title="<?= _htmlTranslate('Select VL Testing Platform'); ?>" <?php echo $labFieldDisabled; ?> onchange="hivDetectionChange();">
                                                    <?= $general->generateSelectOptions($testPlatformList, null, '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row"><?= _translate('Is Sample Rejected?'); ?></th>
                                            <td>
                                                <select class="form-control" name="isSampleRejected" id="isSampleRejected">
                                                    <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                    <option value="yes"> <?= _translate('Yes'); ?> </option>
                                                    <option value="no"> <?= _translate('No'); ?> </option>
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
                                                    <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                    <?php echo $rejectionReason; ?>
                                                </select>
                                            </td>
                                            <td><label for="rejectionDate"><?= _translate('Rejection Date'); ?></label><span
                                                    class="mandatory">*</span></td>
                                            <td><input class="form-control date rejection-date" type="text"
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
                                                    title="<?= _htmlTranslate("Enter date"); ?>" <?php echo $labFieldDisabled; ?> onchange="" style="width:100%;" />
                                            </td>


                                            <th scope="row"><?= _translate('Result'); ?></th>
                                            <td>
                                                <select class="form-control" name="result" id="result">
                                                    <option value=''> <?= _translate('-- Select --'); ?> </option>
                                                    <?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
                                                        <option value="<?= _escapeRequestValue($eidResultKey); ?>">
                                                            <?php echo $eidResultValue; ?>
                                                        </option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row"><?= _translate('Reviewed On'); ?></th>
                                            <td><input type="text" name="reviewedOn" id="reviewedOn"
                                                    class="dateTime disabled-field form-control"
                                                    placeholder="<?= _htmlTranslate('Reviewed on'); ?>"
                                                    title="<?= _htmlTranslate('Enter the Reviewed on'); ?>" /></td>
                                            <th scope="row"><?= _translate('Reviewed By'); ?></th>
                                            <td>
                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate('Select reviewed by'); ?>"
                                                    style="width: 100%;">
                                                    <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row"><?= _translate('Approved On'); ?></th>
                                            <td><input type="text" name="approvedOnDateTime" id="approvedOnDateTime"
                                                    class="dateTime disabled-field form-control"
                                                    placeholder="<?= _htmlTranslate('Approved on'); ?>"
                                                    title="<?= _htmlTranslate('Enter the Approved on'); ?>" /></td>
                                            <th scope="row"><?= _translate('Approved By'); ?></th>
                                            <td>
                                                <select name="approvedBy" id="approvedBy" class="select2 form-control"
                                                    title="<?= _htmlTranslate('Select approved by'); ?>"
                                                    style="width: 100%;">
                                                    <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        <?php } ?>

                    </div>
                    <!-- /.box-body -->
                    <div class="box-footer">
                        <?php if ($arr['eid_sample_code'] == 'auto' || $arr['eid_sample_code'] == 'YY' || $arr['eid_sample_code'] == 'MMYY') { ?>
                            <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat"
                                value="<?= _escapeRequestValue($sFormat); ?>" />
                            <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                            <input type="hidden" name="saveNext" id="saveNext" />
                            <!-- <input type="hidden" name="pageURL" id="pageURL" value="<?php echo htmlspecialchars((string) $_SERVER['PHP_SELF']); ?>" /> -->
                        <?php } ?>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);"
                            onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);"
                            onclick="validateNow();$('#saveNext').val('next');return false;"><?= _htmlTranslate("Save and Next"); ?></a>
                        <input type="hidden" name="formId" id="formId" value="7" />
                        <input type="hidden" name="eidSampleId" id="eidSampleId" value="" />
                        <input type="hidden" name="sampleCodeTitle" id="sampleCodeTitle"
                            value="<?= _escapeRequestValue($arr['sample_code']); ?>" />
                        <a href="/eid/requests/eid-requests.php" class="btn btn-default"> <?= _htmlTranslate("Cancel"); ?></a>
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

    function checkPatientDetails(tableName, fieldName, obj, fnct) {
        //if ($.trim(obj.value).length == 10) {
        if ($.trim(obj.value) != '') {
            $.post("/includes/checkDuplicate.php", {
                tableName: tableName,
                fieldName: fieldName,
                value: obj.value,
                fnct: fnct,
                format: "html"
            },
                function (data) {
                    if (data === '1') {
                        showModal('patientModal.php?artNo=' + obj.value, 900, 520);
                    }
                });
        }
    }

    function getfacilityDetails(obj) {

        $.blockUI();
        var cName = $("#facilityId").val();
        var pName = $("#province").val();
        if (pName != '' && provinceName && facilityName) {
            facilityName = false;
        }
        if ($.trim(pName) != '') {
            //if (provinceName) {
            $.post("/includes/siteInformationDropdownOptions.php", {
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

    function generateSampleCode() {
        var pName = $("#province").val();
        var sDate = $("#sampleCollectionDate").val();
        if (pName != '' && sDate != '') {
            $.post("/eid/requests/generateSampleCode.php", {
                sampleCollectionDate: sDate,
                pName: pName
            },
                function (data) {
                    var sCodeKey = JSON.parse(data);
                    $("#sampleCode").val(sCodeKey.sampleCode);
                    $("#sampleCodeInText").html(sCodeKey.sampleCodeInText);
                    $("#sampleCodeFormat").val(sCodeKey.sampleCodeFormat);
                    $("#sampleCodeKey").val(sCodeKey.sampleCodeKey);
                });
        }
    }

    function getfacilityDistrictwise(obj) {
        $.blockUI();
        var dName = $("#district").val();
        var cName = $("#facilityId").val();
        if (dName != '') {
            $.post("/includes/siteInformationDropdownOptions.php", {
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
            $.post("/includes/siteInformationDropdownOptions.php", {
                cName: cName,
                testType: 'eid'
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

        clearDatePlaceholderValues('input.date, input.dateTime');


        flag = deforayValidator.init({
            formId: 'addEIDRequestForm'
        });
        if (flag) {
            $('.btn-disabled').attr('disabled', 'yes');
            $(".btn-disabled").prop("onclick", null).off("click");
            $.blockUI();
            <?php
            if ($arr['eid_sample_code'] == 'auto' || $arr['eid_sample_code'] == 'YY' || $arr['eid_sample_code'] == 'MMYY') {
                ?>
                insertSampleCode('addEIDRequestForm', 'eidSampleId', 'sampleCode', 'sampleCodeKey', 'sampleCodeFormat', 3, 'sampleCollectionDate');
                <?php
            } else {
                ?>
                document.getElementById('addEIDRequestForm').submit();
                <?php
            } ?>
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
            $("#motherArvProtocolOther").addClass('isRequired');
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

        $("#childId").val(patientArray['child_id']);
        $("#childName").val(patientArray['name']);
        $("#childWeight").val(patientArray['child_weight']);


        $("#patientPhoneNumber").val(patientArray['mobile']);
        if ($.trim(patientArray['dob']) != '') {
            $("#childDob").val(patientArray['dob']);
            getAge();
        }
        if ($.trim(patientArray['mother_dob']) != '') {
            $("#mothersDob").val(patientArray['mother_dob']);
            getAge();
        }

        if ($.trim(patientArray['age']) != '' && $.trim(patientArray['age']) > 0) {
            $("#childAge").val(patientArray['age']);
        }

        $("#childGender").val(patientArray['gender']);


        if ($.trim(patientArray['is_encrypted']) != '') {
            if (patientArray['is_encrypted'] == 'yes') {
                $("#encryptPII").val('yes');
            } else {
                $("#encryptPII").val('no');
            }
        }

        if ($.trim(patientArray['caretaker_address']) != '') {
            $("#caretakerAddress").val($.trim(patientArray['caretaker_address']));
        }

        if ($.trim(patientArray['caretaker_no']) != '') {
            $("#caretakerPhoneNumber").val($.trim(patientArray['caretaker_no']));
        }

        if ($.trim(patientArray['mother_name']) != '') {
            $("#mothersName").val($.trim(patientArray['mother_name']));
        }

    }

    $(document).ready(function () {
        editableSelectClinician('clinicianName', 'clinician_name', 'form_eid');

        Utilities.autoSelectSingleOption('facilityId');
        $("#sampleCollectionDate").trigger('change');
        $("#childId").on('input', function () {
            $.post("/common/patient-last-request-details.php", {
                patientId: $.trim($(this).val()),
                testType: 'eid'
            },
                function (data) {
                    if (data != "0") {
                        obj = $.parseJSON(data);
                        $(".artNoGroup").html('<small style="color:red">No. of times Test Requested for this Patient : ' + obj.no_of_req_time +
                            '<br>Last Test Request Added On LIS/STS : ' + obj.request_created_datetime +
                            '<br>Sample Collection Date for Last Request : ' + obj.sample_collection_date +
                            '<br>Total No. of times Patient tested for EID : ' + obj.no_of_tested_time +
                            '</small>');
                    } else {
                        $(".artNoGroup").html('');
                    }
                });

        });
        $('#province').select2({
            placeholder: "<?= _jsTranslate('Select Province'); ?>"
        });
        $('#district').select2({
            placeholder: "<?= _jsTranslate('Select District'); ?>"
        });
        $('#facilityId').select2({
            placeholder: "<?= _jsTranslate('Select Clinic/Health Center'); ?>"
        });
        $('#labId').select2({
            placeholder: "<?= _jsTranslate('Select Lab Name'); ?>"
        });
        $('#reviewedBy').select2({
            placeholder: "<?= _jsTranslate('Select Reviewed By'); ?>"
        });
        $('#approvedBy').select2({
            placeholder: "<?= _jsTranslate('Select Approved By'); ?>"
        });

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
        <?php if (isset($cpyReq) && !empty($cpyReq) && $cpyReq == 'yes') {
            unset($_SESSION['vlData']); ?>
            getfacilityProvinceDetails($('#facilityId'));
        <?php } ?>
    });

    function editableSelectClinician(id, _fieldName, table, _placeholder) {
        $("#" + id).select2({
            placeholder: _placeholder,
            minimumInputLength: 0,
            width: '100%',
            allowClear: true,
            id: function (bond) {
                return bond._id;
            },
            ajax: {
                placeholder: "<?= _jsStringEscape(_translate("Type one or more character to search", escapeTextOrContext: true)); ?>",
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
            escapeMarkup: function (markup) {
                return select2Text(markup);
            }
        });
    }

    function checkNameValidation(tableName, fieldName, obj, fnct, alrt, callback) {
        var removeDots = obj.value.replace(/\./g, "");
        removeDots = removeDots.replace(/\,/g, "");
        //str=obj.value;
        removeDots = removeDots.replace(/\s{2,}/g, ' ');

        $.post("/includes/checkDuplicate.php", {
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


    $('#addEIDRequestForm').keypress((e) => {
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