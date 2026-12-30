<?php
// imported in eid-add-request.php based on country in global config

use App\Services\EidService;
use App\Utilities\DateUtility;
use App\Registries\ContainerRegistry;



// Getting the list of Provinces, Districts and Facilities

$eidObj = ContainerRegistry::get(EidService::class);
$eidResults = $eidObj->getEidResults();

$specimenTypeResult = $eidObj->getEidSampleTypes();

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
$artRegimenQuery = "SELECT DISTINCT headings FROM r_vl_art_regimen";
$artRegimenResult = $db->rawQuery($artRegimenQuery);
$aQuery = "SELECT * FROM r_vl_art_regimen where art_status ='active'";
$aResult = $db->query($aQuery);


?>

<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("EARLY INFANT DIAGNOSIS (EID) LABORATORY REQUEST FORM"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li class="active"><?= _htmlTranslate("Add EID Request"); ?></li>
        </ol>
    </section>
    <!-- Main content -->
    <section class="content">
        <div class="box box-default">
            <div class="box-header with-border">
                <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> indicates required
                    field &nbsp;</div>
            </div>
            <!-- /.box-header -->
            <div class="box-body">
                <!-- form start -->
                <form class="form-horizontal" method="post" name="addEIDRequestForm" id="addEIDRequestForm" autocomplete="off" action="eid-add-request-helper.php">
                    <div class="box-body">
                        <div class="box box-default">
                            <div class="box-body">
                                <div class="box-header with-border">
                                    <h3 class="box-title">SITE INFORMATION</h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title" style="font-size:1em;">To be filled by requesting
                                        Clinician/Nurse</h3>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr>
                                        <?php if ($_SESSION['accessType'] == 'collection-site') { ?>
                                            <td class="labels"><label for="sampleCode">Sample ID </label></td>
                                            <td>
                                                <span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;"></span>
                                                <input type="hidden" id="sampleCode" name="sampleCode" />
                                            </td>
                                        <?php } else { ?>
                                            <td class="labels"><label for="sampleCode">Sample ID </label><span class="mandatory">*</span></td>
                                            <td>
                                                <input type="text" class="form-control" id="sampleCode" name="sampleCode" placeholder="<?= _htmlTranslate("Sample ID"); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" style="width:100%;" readonly="readonly" />
                                            </td>
                                        <?php } ?>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                    <tr>
                                        <td class="labels"><label for="province">Health Facility/POE Region </label><span class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate("Select the region"); ?>" onchange="getfacilityDetails(this);" style="width:100%;">
                                                <?php echo $province; ?>
                                            </select>
                                        </td>
                                        <td class="labels"><label for="district">Health Facility/POE District
                                            </label><span class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control isRequired" name="district" id="district" title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;" onchange="getfacilityDistrictwise(this);">
                                                <option value=""> -- Select -- </option>
                                            </select>
                                        </td>
                                        <td class="labels"><label for="facilityId">Health Facility/POE </label><span class="mandatory">*</span></td>
                                        <td>
                                            <select class="form-control isRequired " name="facilityId" id="facilityId" title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;" onchange="getfacilityProvinceDetails(this);">
                                                <?php echo $facility; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <td class="labels"><label for="supportPartner">Implementing Partner <span class="mandatory">*</span></label></td>
                                        <td>
                                            <!-- <input type="text" class="form-control" id="supportPartner" name="supportPartner" placeholder="<?= _htmlTranslate("Support partner"); ?>" title="<?= _htmlTranslate("Enter the support partner"); ?>" style="width:100%;"/> -->
                                            <select class="form-control isRequired" name="implementingPartner" id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <?php
                                                foreach ($implementingPartnerList as $implementingPartner) {
                                                ?>
                                                    <option value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>">
                                                        <?= $implementingPartner['i_partner_name']; ?></option>
                                                <?php } ?>
                                            </select>
                                        </td>
                                        <td class="labels"><label for="fundingSource">Funding Partner<span class="mandatory">*</span></label></td>
                                        <td>
                                            <select class="form-control isRequired" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate("Select the funding source"); ?>" style="width:100%;">
                                                <option value=""> -- Select -- </option>
                                                <?php
                                                foreach ($fundingSourceList as $fundingSource) {
                                                ?>
                                                    <option value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>"><?= $fundingSource['funding_source_name']; ?></option>
                                                <?php } ?>
                                            </select>
                                        </td>

                                        <td class="labels"><label for="labId">Testing Laboratory <span class="mandatory">*</span></label> </td>
                                        <td>
                                            <select name="labId" id="labId" class="select2 form-control isRequired" title="<?= _htmlTranslate("Select the testing laboratory"); ?>" style="width:100%;">
                                                <?= $general->generateSelectOptions($testingLabs, null, '-- Select --'); ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                    <tr>
                                        <th scope="row"><?= _translate('Requesting Clinician Name'); ?></th>
                                        <td> <input type="text" class="form-control" id="clinicianName" name="clinicianName" placeholder="<?= _htmlTranslate("Requesting Clinician Name"); ?>" title="<?= _htmlTranslate("Enter request clinician"); ?>" /></td>
                                    </tr>
                                    <tr class="testingPoint" style="display:none;">
                                        <td class="labels"><label for="labTestingPoint">Lab Testing Points <span class="mandatory">*</span></label> </td>
                                        <td>
                                            <select name="labTestingPoint" id="labTestingPoint" class="select2 form-control" title="<?= _htmlTranslate("Select the lab testing points"); ?>" style="width:100%;">

                                            </select>
                                        </td>
                                    </tr>
                                </table>
                                <br>
                                <hr style="border: 1px solid #ccc;">

                                <div class="box-header with-border">
                                    <h3 class="box-title">CHILD and MOTHER INFORMATION</h3>
                                </div>
                                <div class="box-header with-border">
                                    <h3 class="box-title">Patient Information</h3>&nbsp;&nbsp;&nbsp;
                                    <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo" class="" placeholder="<?= _htmlTranslate("Infant ID or infant name"); ?>" title="Enter ART number or patient name" />&nbsp;&nbsp;
                                    <a style="margin-top:-0.35%;" href="javascript:void(0);" class="btn btn-default btn-sm" onclick="showPatientList($('#artPatientNo').val(),0);"><em class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a><span id="showEmptyResult" style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;No Patient
                                            Found</strong></span>
                                </div>
                                <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                    <tr class="encryptPIIContainer">
                                        <th scope="row" style="width:15% !important"><label for="encryptPII"><?= _translate('Encrypt PII'); ?> </label></th>
                                        <td>
                                            <select name="encryptPII" id="encryptPII" class="form-control" title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                                <option value=""><?= _translate('--Select--'); ?></option>
                                                <option value="no" selected='selected'><?= _translate('No'); ?></option>
                                                <option value="yes"><?= _translate('Yes'); ?></option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important" class="labels"><label for="childId">Infant Code <span class="mandatory">*</span> </label></th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control isRequired patientId" id="childId" name="childId" placeholder="<?= _htmlTranslate("Infant Identification (Patient)"); ?>" title="<?= _htmlTranslate("Enter Exposed Infant Identification"); ?>" style="width:100%;" oninput="showPatientList($(this).val(), 1500);" />
                                        </td>
                                        <th scope="row" style="width:15% !important" class="labels"><label for="childName">Infant name </label>
                                        </th>
                                        <td style="width:35% !important">
                                            <input type="text" class="form-control" id="childName" name="childName" placeholder="<?= _htmlTranslate("Infant name"); ?>" title="<?= _htmlTranslate("Enter Infant Name"); ?>" style="width:100%;" onchange="" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels"><label for="childDob">Date of Birth <span class="mandatory">*</span></label></th>
                                        <td>
                                            <input type="text" class="form-control isRequired date" id="childDob" name="childDob" placeholder="<?= _htmlTranslate("Date of birth"); ?>" title="<?= _htmlTranslate("Enter Date of birth"); ?>" style="width:100%;" onchange="calculateAgeInMonths();" />
                                        </td>
                                        <th scope="row" class="labels"><label for="childGender"><?= _translate("Sex"); ?> <span class="mandatory">*</span> </label></th>
                                        <td>
                                            <select class="form-control isRequired" name="childGender" id="childGender">
                                                <option value=''> -- Select -- </option>
                                                <option value='male'> Male </option>
                                                <option value='female'> Female </option>
                                                <option value='unreported'> Unreported </option>

                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Infant Age (months) <span class="mandatory">*</span></th>
                                        <td><input type="number" step=".1" max="60" maxlength="4" class="form-control isRequired" id="childAge" name="childAge" placeholder="<?= _htmlTranslate("Age"); ?>" title="<?= _htmlTranslate("Enter the age"); ?>" style="width:100%;" onchange="" /></td>
                                        <th scope="row" class="labels">Caretaker phone number<span class="mandatory">*</span></th>
                                        <td><input type="text" class="form-control isRequired phone-number" id="caretakerPhoneNumber" name="caretakerPhoneNumber" placeholder="<?= _htmlTranslate("Caretaker Phone Number"); ?>" title="<?= _htmlTranslate("Enter the phone number of the caretaker"); ?>" style="width:100%;" onchange="" /></td>

                                    </tr>
                                </table>
                                <br><br>
                                <div class="box-header with-border">
                                    <h3 class="box-title"><?= _translate("Infant and Mother's Health Information"); ?></h3>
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
                                        <th scope="row" style="width:15% !important" class="labels">Is Mother on ART?
                                            <span class="mandatory">*</span>
                                        </th>
                                        <td style="width:35% !important">
                                            <select class="form-control isRequired" name="motherTreatment" id="motherTreatment" onchange="showRegimen();">
                                                <option value=''> -- Select -- </option>
                                                <option value="yes"> Yes </option>
                                                <option value="no"> No </option>
                                            </select>
                                        </td>
                                        <th scope="row" class="labels motherRegimen" style="display:none;">Mother's Regimen</th>
                                        <td class="motherRegimen" style="display:none;">
                                            <select class="form-control" id="motherRegimen" name="motherRegimen" title="<?= _htmlTranslate("Select the mother's ART regimen"); ?>" style="width:100%;" onchange="checkMotherARTRegimenValue();">
                                                <option value="">-- Select --</option>
                                                <?php foreach ($artRegimenResult as $heading) { ?>
                                                    <optgroup label="<?= $heading['headings']; ?>">
                                                        <?php
                                                        foreach ($aResult as $regimen) {
                                                            if ($heading['headings'] == $regimen['headings']) {
                                                        ?>
                                                                <option value="<?= _escapeRequestValue($regimen['art_code']); ?>"><?php echo $regimen['art_code']; ?></option>
                                                        <?php
                                                            }
                                                        }
                                                        ?>
                                                    </optgroup>
                                                <?php }
                                                if ($general->isLISInstance() === false) { ?>
                                                    <option value="other">Other</option>
                                                <?php } ?>
                                            </select>
                                            <input type="text" class="form-control newArtRegimen" name="newArtRegimen" id="newArtRegimen" placeholder="<?= _htmlTranslate("ART Regimen"); ?>" title="<?= _htmlTranslate("Enter ART regimen"); ?>" style="width:100%;display:none;margin-top:2px;">
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Infant Rapid HIV Test Done</th>
                                        <td>
                                            <select class="form-control" name="rapidTestPerformed" id="rapidTestPerformed">
                                                <option value=''> -- Select -- </option>
                                                <option value="yes"> Yes </option>
                                                <option value="no"> No </option>
                                                <option value="unknown"> Unknown </option>
                                            </select>
                                        </td>

                                        <th scope="row" class="labels">If yes, test date :</th>
                                        <td>
                                            <input class="form-control date" type="text" name="rapidtestDate" id="rapidtestDate" placeholder="<?= _htmlTranslate("If yes, test date"); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Rapid Test Result
                                        </th>
                                        <td>
                                            <select class="form-control" name="rapidTestResult" id="rapidTestResult">
                                                <option value=''> -- Select -- </option>
                                                <?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
                                                    <option value="<?= _escapeRequestValue($eidResultKey); ?>"> <?php echo $eidResultValue; ?> </option>
                                                <?php } ?>
                                            </select>
                                        </td>

                                        <th scope="row" class="labels">Infant still breastfeeding?<span class="mandatory">*</span></th>
                                        <td>
                                            <select class="form-control isRequired" name="hasInfantStoppedBreastfeeding" id="hasInfantStoppedBreastfeeding">
                                                <option value=''> -- Select -- </option>
                                                <option value="yes"> Yes </option>
                                                <option value="no"> No </option>
                                                <option value="unknown"> Unknown </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Infant On PMTCT Prophylaxis<span class="mandatory">*</span></th>
                                        <td>
                                            <select class="form-control isRequired" name="infantOnPMTCTProphylaxis" id="infantOnPMTCTProphylaxis">
                                                <option value=''> -- Select -- </option>
                                                <option value="yes"> Yes </option>
                                                <option value="no"> No </option>
                                            </select>
                                        </td>
                                        <th scope="row" class="labels">Infant On CTX Prophylaxis<span class="mandatory">*</span></th>
                                        <td>
                                            <select class="form-control isRequired" name="infantOnCTXProphylaxis" id="infantOnCTXProphylaxis">
                                                <option value=''> -- Select -- </option>
                                                <option value="yes"> Yes </option>
                                                <option value="no"> No </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Age (months) breastfeeding stopped :</th>
                                        <td>
                                            <input type="number" class="form-control" style="max-width:200px;display:inline;" placeholder="<?= _htmlTranslate("Age (months) breastfeeding stopped"); ?>" type="text" name="ageBreastfeedingStopped" id="ageBreastfeedingStopped" />
                                        </td>

                                        <th scope="row" class="labels">Type of Test :<span class="mandatory">*</span>
                                        </th>
                                        <td>
                                            <select class="form-control isRequired" name="pcrTestNumber" id="pcrTestNumber">
                                                <option value=''> -- Select -- </option>
                                                <option value="1"> 1st PCR </option>
                                                <option value="2"> 2nd PCR </option>
                                                <option value="3"> 3rd PCR </option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr class="pcrBox">
                                        <th scope="row" class="labels">Previous PCR Test Result :</th>
                                        <td>
                                            <select class="form-control" name="prePcrTestResult" id="prePcrTestResult">
                                                <option value=''> -- Select -- </option>
                                                <option value="positive"> Positive </option>
                                                <option value="negative"> Negative </option>
                                                <option value="indeterminate"> Inderterminate </option>
                                            </select>
                                        </td>

                                        <th scope="row" class="labels">Previous PCR test date :</th>
                                        <td>
                                            <input class="form-control date" type="text" name="previousPCRTestDate" id="previousPCRTestDate" placeholder="<?= _htmlTranslate("If yes, test date"); ?>" />
                                        </td>
                                    </tr>
                                    <tr class="pcrBox">
                                        <th scope="row" class="labels">Reason for Repeat PCR :</th>
                                        <td>
                                            <select class="form-control" name="pcrTestReason" id="pcrTestReason" onchange="checkPCRTestReason();">
                                                <option value=''> -- Select -- </option>
                                                <option value="Confirmation of positive first EID PCR test result">
                                                    Confirmation of positive first EID PCR test result </option>
                                                <option value="Repeat EID PCR test 6 weeks after stopping breastfeeding for children < 9 months">
                                                    Repeat EID PCR test 6 weeks after stopping breastfeeding for
                                                    children < 9 months </option>
                                                <option value="Positive HIV rapid test result at 9 months or later">
                                                    Positive HIV rapid test result at 9 months or later </option>
                                                <option value="Other"> Other </option>
                                            </select>
                                            <input type="text" name="reasonForRepeatPcrOther" id="reasonForRepeatPcrOther" placeholder="<?= _htmlTranslate("Reason for repeat PCR"); ?>" class="form-control reasonForRepeatPcrOther" style="display:none; margin-top:12px;" />

                                        </td>
                                        <th scope="row"></th>
                                        <td></td>
                                    </tr>
                                </table>

                                <br><br>
                                <table aria-describedby="table" class="table" aria-hidden="true">
                                    <tr>
                                        <th scope="row" colspan=4 style="border-top:#ccc 2px solid;">
                                            <h4>Sample Information</h4>
                                        </th>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important" class="labels">Sample Collection
                                            Date <span class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control dateTime isRequired" type="text" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>" onchange="generateSampleCode(); checkCollectionDate(this.value);" />
                                            <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                        </td>
                                        <th scope="row" style="width:15% !important" class="labels">Sample Dispatched On
                                            <span class="mandatory">*</span>
                                        </th>
                                        <td style="width:35% !important;">
                                            <input class="form-control dateTime isRequired" type="text" name="sampleDispatchedDate" id="sampleDispatchedDate" placeholder="<?= _htmlTranslate("Sample Dispatched On"); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" style="width:15% !important" class="labels">Sample Type <span class="mandatory">*</span> </th>
                                        <td style="width:35% !important;">
                                            <select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate("Select specimen type"); ?>" style="width:100%">
                                                <?php echo $general->generateSelectOptions($specimenTypeResult, null, '-- Select --'); ?>
                                            </select>
                                        </td>
                                        <th scope="row" class="labels">Requesting Officer<span class="mandatory">*</span></th>
                                        <td>
                                            <input class="form-control isRequired" type="text" name="sampleRequestorName" id="sampleRequestorName" placeholder="<?= _htmlTranslate("Requesting Officer"); ?>" />
                                        </td>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Sample Requestor Phone<span class="mandatory">*</span></th>
                                        <td>
                                            <input class="form-control isRequired phone-number" type="text" name="sampleRequestorPhone" id="sampleRequestorPhone" placeholder="<?= _htmlTranslate("Requesting Officer Phone"); ?>" />
                                        </td>
                                        <?php if (_isAllowed('/eid/results/eid-manual-results.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                                            <th scope="row" class="labels">Sample Received Date (at Testing Lab) <span class="mandatory">*</span></th>
                                            <td>
                                                <input type="text" class="form-control dateTime isRequired" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="<?= _htmlTranslate("Enter the sample received date"); ?>" <?php echo $labFieldDisabled; ?> onchange="" style="width:100%;" />
                                            </td>
                                        <?php } ?>
                                    </tr>
                                    <tr>
                                        <th scope="row" class="labels">Sample Dispatcher Name</th>
                                        <td>
                                            <input class="form-control" type="text" name="sampleDispatcherName" id="sampleDispatcherName" placeholder="<?= _htmlTranslate("Sample dispatcher's name"); ?>" />
                                        </td>
                                        <th scope="row" class="labels">Sample Dispatcher Phone</th>
                                        <td>
                                            <input class="form-control phone-number" type="text" name="sampleDispatcherPhone" id="sampleDispatcherPhone" placeholder="<?= _htmlTranslate("Sample dispatcher's phone number"); ?>" />
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                        <?php if (_isAllowed('/eid/results/eid-manual-results.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                            <div class="box box-primary">
                                <div class="box-body">
                                    <div class="box-header with-border">
                                        <h3 class="box-title" class="labels">Reserved for Laboratory Use </h3>
                                    </div>
                                    <table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
                                        <tr>
                                            <th scope="row" class="labels">Testing Platform </th>
                                            <td><select name="eidPlatform" id="eidPlatform" class="form-control result-optional" title="<?= _htmlTranslate("Select the testing platform"); ?>">
                                                    <?= $general->generateSelectOptions($testPlatformList, null, '-- Select --'); ?>
                                                </select>
                                            </td>


                                            <th scope="row" class="labels">Machine used to test </th>
                                            <td><select name="machineName" id="machineName" class="form-control result-optional" title="<?= _htmlTranslate("Select the instrument"); ?>">
                                                    <option value="">-- Select --</option>
                                                </select>
                                            </td>
                                        <tr>
                                            <th scope="row" class="labels">Is Sample Rejected?</th>
                                            <td>
                                                <select class=" form-control" name="isSampleRejected" id="isSampleRejected" title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
                                                    <option value=''> -- Select -- </option>
                                                    <option value="yes"> Yes </option>
                                                    <option value="no"> No </option>
                                                </select>
                                            </td>
                                            <th scope="row" class="rejected labels" style="display: none;">Reason for
                                                Rejection</th>
                                            <td class="rejected" style="display: none;">
                                                <select class="form-control" name="sampleRejectionReason" id="sampleRejectionReason" title="<?= _htmlTranslate("Select the rejection reason"); ?>" onchange="checkRejectionReason();">
                                                    <option value=''> -- Select -- </option>
                                                    <?php echo $rejectionReason; ?>
                                                    <option value="other">Other (Please Specify) </option>
                                                </select>
                                                <input type="text" class="form-control newRejectionReason" name="newRejectionReason" id="newRejectionReason" placeholder="<?= _htmlTranslate("Rejection Reason"); ?>" title="<?= _htmlTranslate("Enter rejection reason"); ?>" style="width:100%;display:none;margin-top:2px;">

                                            </td>
                                        </tr>
                                        <tr class="show-rejection rejected" style="display:none;">
                                            <td class="labels">Recommended Corrective Action</td>
                                            <td><select name="correctiveAction" id="correctiveAction" class="form-control" title="<?= _htmlTranslate("Select the recommended corrective action"); ?>">
                                                    <option value="">-- Select --</option>
                                                    <?php foreach ($correctiveActions as $action) { ?>
                                                        <option value="<?= _escapeRequestValue($action['recommended_corrective_action_id']); ?>"><?= _escapeRequestValue($action['recommended_corrective_action_name']); ?></option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                            <td class="labels">Rejection Date<span class="mandatory">*</span></td>
                                            <td><input class="form-control date rejection-date" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>" /></td>
                                            <td></td>
                                            <td></td>
                                        </tr>
                                        <tr>
                                            <th scope="row" style="width:25%;" class="labels">Sample Test Date </th>
                                            <td style="width:25%;">
                                                <input type="text" class="form-control dateTime" id="sampleTestedDateTime" name="sampleTestedDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="<?= _htmlTranslate("Enter the sample test date and time"); ?>" <?php echo $labFieldDisabled; ?> onchange="" style="width:100%;" />
                                            </td>
                                            <th scope="row" class="labels">Result</th>
                                            <td>
                                                <select class="form-control" name="result" id="result" title="<?= _htmlTranslate("Select the test result"); ?>">
                                                    <option value=''> -- Select -- </option>
                                                    <?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
                                                        <option value="<?= _escapeRequestValue($eidResultKey); ?>"> <?php echo $eidResultValue; ?> </option>
                                                    <?php } ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels">Tested By</th>
                                            <td>
                                                <select name="testedBy" id="testedBy" class="select2 form-control" title="<?= _htmlTranslate("Select tested by"); ?>">
                                                    <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                </select>
                                            </td>
                                            <th scope="row" class="labels">Reviewed By</th>
                                            <td>
                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control" title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
                                                    <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels">Reviewed on</th>
                                            <td><input type="text" name="reviewedOn" id="reviewedOn" class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>" title="<?= _htmlTranslate("Enter the review date"); ?>" /></td>
                                            <th scope="row" class="labels">Approved By</th>
                                            <td>
                                                <select name="approvedBy" id="approvedBy" class="form-control labSection" title="<?= _htmlTranslate("Select approved by"); ?>">
                                                    <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
                                                </select>
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels">Approved On </th>
                                            <td style="width:25%;">
                                                <input type="text" value="" class="form-control dateTime" id="approvedOnDateTime" name="approvedOnDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" <?php echo $labFieldDisabled; ?>style="width:100%;" title="<?= _htmlTranslate("Select the approval date"); ?>" />
                                            </td>
                                            <th scope="row" class="labels">Results Dispatched Date</th>
                                            <td>
                                                <input type="text" class="form-control dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate("Result Dispatch Date"); ?>" title="<?= _htmlTranslate("Select result dispatched date"); ?>" />
                                            </td>
                                        </tr>
                                        <tr>
                                            <th scope="row" class="labels">Lab Tech. Comments </th>
                                            <td style="width:25%;">
                                                <textarea class="form-control" id="labTechCmt" name="labTechCmt" <?php echo $labFieldDisabled; ?> style="width:100%;" placeholder="<?= _htmlTranslate("Lab technician's comments"); ?>" title="<?= _htmlTranslate("Enter the lab technician's comments"); ?>"></textarea>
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
                        <?php if ($arr['eid_sample_code'] == 'auto' || $arr['eid_sample_code'] == 'YY' || $arr['eid_sample_code'] == 'MMYY') { ?>
                            <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat" value="<?= _escapeRequestValue($sFormat); ?>" />
                            <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                            <input type="hidden" name="saveNext" id="saveNext" />
                            <!-- <input type="hidden" name="pageURL" id="pageURL" value="<?php echo htmlspecialchars((string) $_SERVER['PHP_SELF']); ?>" /> -->
                        <?php } ?>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);" onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);" onclick="validateNow();$('#saveNext').val('next');return false;"><?= _htmlTranslate("Save and Next"); ?></a>
                        <input type="hidden" name="formId" id="formId" value="1" />
                        <input type="hidden" name="eidSampleId" id="eidSampleId" value="" />
                        <input type="hidden" name="sampleCodeTitle" id="sampleCodeTitle" value="<?= _escapeRequestValue($arr['sample_code']); ?>" />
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

    function showRegimen() {
        if ($("#motherTreatment").val() == "yes")
            $(".motherRegimen").show();
        else
            $(".motherRegimen").hide();
    }

    function checkMotherARTRegimenValue() {
        var motherRegimen = $("#motherRegimen").val();
        if (motherRegimen == 'other') {
            $(".newArtRegimen").show();
            $("#newArtRegimen").addClass("isRequired");
            $("#newArtRegimen").focus();
        } else {

            $("#newArtRegimen").removeClass("isRequired");
            $(".newArtRegimen").hide();
            $('#newArtRegimen').val("");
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
            generateSampleCode();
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
        // Before the ID box is filled: the user can type another ID after a pick
        const pick = patientPick(pDetails, JSON.parse(pDetails)['child_id'], '#childId');
        var patientArray = JSON.parse(pDetails);
        // Only ever switched on: a pick must not undo the choice to encrypt
        if (patientArray['is_encrypted'] === 'yes') {
            $("#encryptPII").val('yes');
        }
        $("#childId").val(patientArray['child_id']);
        // The first pick keeps the answers that the user typed. A pick of another child does not.
        if (pick === 'another') {
            $("#motherTreatment, #motherRegimen").val('').trigger('change');
            $("#rapidTestPerformed, #rapidtestDate, #rapidTestResult").val('');
            $("#hasInfantStoppedBreastfeeding, #ageBreastfeedingStopped").val('');
            $("#infantOnPMTCTProphylaxis, #infantOnCTXProphylaxis").val('');
            $("#newArtRegimen, #prePcrTestResult, #previousPCRTestDate, #reasonForRepeatPcrOther").val('');
            $("#pcrTestNumber, #pcrTestReason").val('').trigger('change');
        }
        $("#childName").val(patientArray['name']);
        $("#childGender").val(patientArray['gender']);
        setPickedChildAge(patientArray['dob'], patientArray['age']);
        $("#mothersId").val(patientArray['mother_id']);
        $("#caretakerPhoneNumber").val(patientArray['caretaker_no']);
        $("#caretakerAddress").val(patientArray['caretaker_address'] || '');

        /* setTimeout(function() {
             $("#patientDistrict").val(patientArray[15]).trigger('change');
         }, 3000);*/
    }

    function generateSampleCode() {
        var pName = $("#province").val();
        var sDate = $("#sampleCollectionDate").val();
        var provinceCode = $("#province").find(":selected").attr("data-code");
        $("#provinceId").val($("#province").find(":selected").attr("data-province-id"));

        if (pName != '' && sDate != '') {
            $.post("/eid/requests/generate-sample-code.php", {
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


        var provinceCode = $("#province").find(":selected").attr("data-code");
        var provinceId = $("#province").find(":selected").attr("data-province-id");
        $("#provinceId").val(provinceId);

        flag = deforayValidator.init({
            formId: 'addEIDRequestForm'
        });


        if (flag) {
            // $('.btn-disabled').attr('disabled', 'yes');
            // $(".btn-disabled").prop("onclick", null).off("click");
            //$.blockUI();
            <?php
            if ($arr['eid_sample_code'] == 'auto' || $arr['eid_sample_code'] == 'YY' || $arr['eid_sample_code'] == 'MMYY') {
            ?>
                insertSampleCode('addEIDRequestForm', 'eidSampleId', 'sampleCode', 'sampleCodeKey', 'sampleCodeFormat', 3, 'sampleCollectionDate', provinceCode, provinceId);
            <?php
            } else {
            ?>
                document.getElementById('addEIDRequestForm').submit();
            <?php
            } ?>
        }
    }

    function updateMotherViralLoad() {
        //var motherVl = $("#motherViralLoadCopiesPerMl").val();
        var motherVlText = $("#motherViralLoadText").val();
        if (motherVlText != '') {
            $("#motherViralLoadCopiesPerMl").val('');
        }
    }

    function checkPCRTestReason() {
        var otherReason = $("#pcrTestReason").val();
        if (otherReason == 'Other') {
            $(".reasonForRepeatPcrOther").show();
            $("#reasonForRepeatPcrOther").addClass("isRequired");
            $("#reasonForRepeatPcrOther").focus();
        } else {

            $("#reasonForRepeatPcrOther").removeClass("isRequired");
            $(".reasonForRepeatPcrOther").hide();
            $('#reasonForRepeatPcrOther').val("");
        }
    }
    $(document).ready(function() {
        // $('#rapidTestPerformed').on('change', function() {
        //     if ($(this).val() == 'yes')
        //         $('#rapidtestDate').addClass('isRequired');
        //     else
        //         $('#rapidtestDate').removeClass('isRequired');
        // });
        $('.pcrBox').hide();
        $("#labId,#facilityId,#sampleCollectionDate").on('change', function() {
            if ($("#labId").val() != '' && $("#labId").val() == $("#facilityId").val() && $("#sampleReceivedDate").val() == "") {
                // $('#sampleReceivedDate').datetimepicker("setDate", new Date($('#sampleCollectionDate').datetimepicker('getDate')));
            }
        });

        $("#labId").on('change', function() {
            var labId = $("#labId").val();
            // The last lab's points are not this lab's
            $("#labTestingPoint").html('');
            if (labId != "") {
                $.post("/internal/sample-types", {
                        facilityId: labId,
                        testType: 'eid'
                    },
                    function(data) {
                        if (data != "") {
                            $("#specimenType").html(data);
                        }
                    });
            }

            // Only the newest request may fill the drop-down
            window.testingPointRequest = (window.testingPointRequest || 0) + 1;
            var request = window.testingPointRequest;
            $.post("/internal/testing-points", {
                    labId: labId
                },
                function(data) {
                    // A newer request answers, or the lab is no longer chosen
                    if (request !== window.testingPointRequest || $("#labId").val() != labId) {
                        return;
                    }
                    if (data != 0) {
                        $('.testingPoint').css('display', 'block');
                        $("#labTestingPoint").addClass("isRequired");
                        $("#labTestingPoint").html(data);
                    } else {

                        $("#labTestingPoint").removeClass("isRequired");
                        $('.testingPoint').css('display', 'none');
                        $("#labTestingPoint").html("");
                    }
                });

        });

        $("#pcrTestNumber").on("change", function() {
            if ($(this).val() == 1) {
                // $("#prePcrTestResult").removeClass("isRequired");
                //  $("#previousPCRTestDate").removeClass("isRequired");
                //  $("#pcrTestReason").removeClass("isRequired");
                $('.pcrBox').hide();
            } else {
                $('.pcrBox').show();
                //  $("#prePcrTestResult").addClass("isRequired");
                //   $("#previousPCRTestDate").addClass("isRequired");
                // $("#pcrTestReason").addClass("isRequired");
            }
        });

        $('.select2').mentat();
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
        // $('#district').mentat({
        //     placeholder: "District"
        // });
        // $('#province').mentat({
        //     placeholder: "Province"
        // });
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

    });


    function getMachine(value) {
        if (value !== '') {
            var platForm = value.split("##");
            var testingPlatform = platForm[0];
            var instrumentId = platForm[1];
            $.post("/instruments/get-machine-names-by-instrument.php", {
                    instrumentId: testingPlatform,
                    machine: '',
                    testType: 'eid'
                },
                function(data) {
                    $('#machineName').html('');
                    if (data != "") {
                        $('#machineName').append(data);
                    }
                });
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