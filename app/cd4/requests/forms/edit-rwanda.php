<?php

use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);


/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'alphanumeric') {
     $sampleClass = '';
     $maxLength = '';
     if ($arr['max_length'] != '' && $arr['sample_code'] == 'alphanumeric') {
          $maxLength = $arr['max_length'];
          $maxLength = "maxlength=" . $maxLength;
     }
} else {
     $sampleClass = '';
     $maxLength = '';
     if ($arr['max_length'] != '') {
          $maxLength = $arr['max_length'];
          $maxLength = "maxlength=" . $maxLength;
     }
}
// check if STS
if ($general->isSTSInstance()) {
     $sampleCode = 'remote_sample_code';
     if (!empty($cd4QueryInfo['remote_sample']) && $cd4QueryInfo['remote_sample'] == 'yes') {
          $sampleCode = 'remote_sample_code';
     } else {
          $sampleCode = 'sample_code';
     }
} else {
     $sampleCode = 'sample_code';
}

$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $cd4QueryInfo['facility_id'], '-- Select --');

//facility details
if (isset($cd4QueryInfo['facility_id']) && $cd4QueryInfo['facility_id'] > 0) {
     $facilityQuery = "SELECT * FROM facility_details WHERE facility_id= ? AND status='active'";
     $facilityResult = $db->rawQuery($facilityQuery, [$cd4QueryInfo['facility_id']]);
}

$facilityCode = $facilityResult[0]['facility_code'] ?? '';
$facilityMobileNumbers = $facilityResult[0]['facility_mobile_numbers'] ?? '';
$contactPerson = $facilityResult[0]['contact_person'] ?? '';
$facilityEmails = $facilityResult[0]['facility_emails'] ?? '';
$facilityState = $facilityResult[0]['facility_state'] ?? '';
$facilityDistrict = $facilityResult[0]['facility_district'] ?? '';

$contactUser = $usersService->getUserByID($contactPerson);
$user = '';
if (!empty($contactUser)) {
     $user = $contactUser['user_name'];
}

if (trim((string) $facilityResult[0]['facility_state']) !== '') {
     $stateResult = \App\Registries\ContainerRegistry::get(\App\Services\GeoLocationsService::class)->findByName($facilityResult[0]['facility_state']);
}
if (!isset($stateResult[0]['geo_code'])) {
     $stateResult[0]['geo_code'] = '';
}
//district details
$districtResult = [];
if (trim((string) $facilityResult[0]['facility_state']) !== '') {
     $districtQuery = "SELECT DISTINCT facility_district from facility_details
                         WHERE facility_state=? AND status='active'";
     $districtResult = $db->rawQuery($districtQuery, [$facilityResult[0]['facility_state']]);
}


//set reason for changes history
$rch = '';
?>
<style>
     .table>tbody>tr>td {
          border-top: none;
     }

     .form-control {
          width: 100% !important;
     }

     .row {
          margin-top: 6px;
     }
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
     <!-- Content Header (Page header) -->
     <section class="content-header">
          <h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("CD4 LABORATORY REQUEST FORM"); ?> </h1>
          <ol class="breadcrumb">
               <li><a href="/dashboard/index.php"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
               <li class="active"><?= _htmlTranslate("Add VL Request"); ?></li>
          </ol>
     </section>
     <!-- Main content -->
     <section class="content">
          <div class="box box-default">
               <div class="box-header with-border">
                    <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> <?= _translate("indicates required fields"); ?> &nbsp;</div>
               </div>
               <div class="box-body">
                    <!-- form start -->
                    <form class="form-inline" method="post" name="cd4RequestFormRwd" id="cd4RequestFormRwd" autocomplete="off" action="cd4-edit-request-helper.php">
                         <div class="box-body">
                              <div class="box box-primary">
                                   <div class="box-header with-border">
                                        <h3 class="box-title">Clinic Information: (To be filled by requesting Clinician/Nurse)</h3>
                                   </div>
                                   <div class="box-body">
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <?php if ($general->isSTSInstance()) { ?>
                                                            <label for="sampleCode">Sample ID </label><br>
                                                            <span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;"><?php echo $cd4QueryInfo[$sampleCode]; ?></span>
                                                            <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" value="<?= _escapeRequestValue($cd4QueryInfo[$sampleCode]); ?>" />
                                                       <?php } else { ?>
                                                            <label for="sampleCode">Sample ID <span class="mandatory">*</span></label>
                                                            <input type="text" class="form-control isRequired <?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" <?php echo $maxLength; ?> placeholder="<?= _htmlTranslate("Enter Sample ID"); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo[$sampleCode]); ?>" style="width:100%;" readonly="readonly" />
                                                            <input type="hidden" name="sampleCodeCol" value="<?= _escapeRequestValue($cd4QueryInfo['sample_code']); ?>" />
                                                       <?php } ?>
                                                  </div>
                                             </div>
                                        </div>
                                   </div>
                                   <div class="row">
                                        <div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="province">Province <span class="mandatory">*</span></label>
                                                  <select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate("Select a province"); ?>" style="width:100%;" onchange="getProvinceDistricts(this);">
                                                       <?php echo $province; ?>
                                                  </select>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="district">District <span class="mandatory">*</span></label>
                                                  <select class="form-control isRequired" name="district" id="district" title="<?= _htmlTranslate("Select a district"); ?>" style="width:100%;" onchange="getFacilities(this);">
                                                       <option value=""> -- Select -- </option>
                                                  </select>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="facilityId">Health Facility Name <span class="mandatory">*</span></label>
                                                  <select class="form-control isRequired" id="facilityId" name="facilityId" title="<?= _htmlTranslate("Select a clinic/health center name"); ?>" style="width:100%;" onchange="fillFacilityDetails();">
                                                       <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                       <?php //echo $facility;
                                                       foreach ($healthFacilitiesAllColumns as $hFacility) {
                                                       ?>
                                                            <option value="<?= _escapeRequestValue($hFacility['facility_id']); ?>" <?php echo ($cd4QueryInfo['facility_id'] == $hFacility['facility_id']) ? "selected='selected'" : ""; ?> data-code="<?php echo _escapeRequestValue($hFacility['facility_code']); ?>"><?php echo _escapeRequestValue($hFacility['facility_name']); ?></option>
                                                       <?php
                                                       }
                                                       ?>
                                                  </select>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="facilityCode">Faility Code </label>
                                                  <input type="text" class="form-control" style="width:100%;" name="facilityCode" id="facilityCode" placeholder="<?= _htmlTranslate("Clinic/Health Center Code"); ?>" title="<?= _htmlTranslate("Enter clinic/health center code"); ?>" value="<?= _escapeRequestValue($facilityResult[0]['facility_code']); ?>">
                                             </div>
                                        </div>
                                   </div>
                                   <div class="row facilityDetails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '' || trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '' || trim((string) $facilityResult[0]['contact_person']) !== '') ? '' : 'none'; ?>;">
                                        <div class="col-xs-2 col-md-2 femails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Email(s) -</strong></div>
                                        <div class="col-xs-2 col-md-2 femails facilityEmails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '') ? '' : 'none'; ?>;"><?php echo $facilityResult[0]['facility_emails']; ?></div>
                                        <div class="col-xs-2 col-md-2 fmobileNumbers" style="display:<?php echo (trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Mobile No.(s) -</strong></div>
                                        <div class="col-xs-2 col-md-2 fmobileNumbers facilityMobileNumbers" style="display:<?php echo (trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '') ? '' : 'none'; ?>;"><?php echo _escapeRequestValue($facilityResult[0]['facility_mobile_numbers']); ?></div>
                                        <div class="col-xs-2 col-md-2 fContactPerson" style="display:<?php echo (trim((string) $user) !== '') ? '' : 'none'; ?>;"><strong>Clinic Contact Person -</strong></div>
                                        <div class="col-xs-2 col-md-2 fContactPerson facilityContactPerson" style="display:<?php echo (trim((string) $user) !== '') ? '' : 'none'; ?>;"><?php echo ($user); ?></div>
                                   </div>
                                   <div class="row">
                                        <!--<div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="facilityCode">Affiliated District Hospital </label>
                                                       <input type="text" class="form-control" style="width:100%;" name="facilityCode" id="facilityCode" placeholder="<?= _htmlTranslate("Affiliated District Hospital"); ?>" title="<?= _htmlTranslate("Enter the affiliated district hospital"); ?>">
                                                  </div>
                                             </div>-->
                                        <div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="labId">Affiliated CD4 Testing Hub <span class="mandatory">*</span></label>
                                                  <select name="labId" id="labId" class="form-control isRequired" title="<?= _htmlTranslate("Select a CD4 testing hub"); ?>" style="width:100%;">
                                                       <?= $general->generateSelectOptions($testingLabs, $cd4QueryInfo['lab_id'], '-- Select --'); ?>
                                                  </select>
                                             </div>
                                        </div>
                                        <!--<div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="facilityCode">Implementing Partner </label>
                                                  <select class="form-control" name="implementingPartner" id="implementingPartner" title="< ?= _translate("Select implementing partner"); ?>" style="width:100%;">
                                                       <option value=""> -- Select -- </option>
                                                       < ?php
                                                       foreach ($implementingPartnerList as $implementingPartner) {
                                                       ?>
                                                            <option value="< ?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>" < ?php echo ($cd4QueryInfo['implementing_partner'] == $implementingPartner['i_partner_id']) ? "selected='selected'" : ""; ?>><?= $implementingPartner['i_partner_name']; ?></option>
                                                       < ?php } ?>
                                                  </select>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="">
                                                  <label for="labId">Funding Partner </label>
                                                  <select class="form-control" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate("Select the funding source"); ?>" style="width:100%;">
                                                       <option value=""> -- Select -- </option>
                                                       < ?php
                                                       foreach ($fundingSourceList as $fundingSource) {
                                                       ?>
                                                            <option value="< ?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>" < ?php echo ($cd4QueryInfo['funding_source'] == $fundingSource['funding_source_id']) ? "selected='selected'" : ""; ?>><?= $fundingSource['funding_source_name']; ?></option>
                                                       < ?php } ?>
                                                  </select>
                                             </div>
                                        </div>-->
                                   </div>
                              </div>
                         </div>
                         <div class="box box-primary">
                              <div class="box-header with-border">
                                   <h3 class="box-title">Patient Information</h3>&nbsp;&nbsp;&nbsp;
                                   <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo" class="" placeholder="<?= _htmlTranslate("ART number or patient name"); ?>" title="Enter ART number or patient name" />&nbsp;&nbsp;
                                   <a style="margin-top:-0.35%;" href="javascript:void(0);" class="btn btn-default btn-sm" onclick="showPatientList();"><em class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a><span id="showEmptyResult" style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;No Patient Found</strong></span>
                              </div>
                              <div class="box-body">
                                   <div class="row">
                                        <div class="col-md-12 encryptPIIContainer">
                                             <label class="col-lg-5 control-label" for="encryptPII"><?= _translate('Patient is from Defence Forces (Patient Name and Patient ID will not be synced between LIS and STS)'); ?> <span class="mandatory">*</span></label>
                                             <div class="col-lg-5">
                                                  <select name="encryptPII" id="encryptPII" class="form-control" title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                                       <option value=""><?= _translate('--Select--'); ?></option>
                                                       <option value="no" <?= ($cd4QueryInfo['is_encrypted'] ?? '') !== 'yes' ? "selected='selected'" : ''; ?>><?= _translate('No'); ?></option>
                                                       <option value="yes" <?= ($cd4QueryInfo['is_encrypted'] ?? '') === 'yes' ? "selected='selected'" : ''; ?>><?= _translate('Yes'); ?></option>
                                                  </select>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="artNo">Unique ART No. <span class="mandatory">*</span></label>
                                                  <input type="text" name="artNo" id="artNo" class="form-control isRequired patientId" placeholder="<?= _htmlTranslate("Enter ART Number"); ?>" title="<?= _htmlTranslate("Enter the ART number"); ?>" onchange="showPatientIfKnown('form-cd4.patient-art-no', this)" value="<?= _escapeRequestValue($cd4QueryInfo['patient_art_no']); ?>" />
                                                  <span class="artNoGroup" id="artNoGroup"></span>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="dob">Date of Birth <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                  <input type="text" name="dob" id="dob" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired requiredWithoutAge" : ''; ?>" placeholder="<?= _htmlTranslate("Enter DOB"); ?>" title="<?= _htmlTranslate("Enter the Date of Birth"); ?>" onchange="getAge();checkARTInitiationDate();" value="<?= DateUtility::humanReadableDateFormat($cd4QueryInfo['patient_dob']); ?>" />
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="ageInYears">If DOB unknown, Age in Year(s) </label>
                                                  <input type="text" name="ageInYears" id="ageInYears" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Year(s)"); ?>" title="Enter age in years" value="<?= _escapeRequestValue($cd4QueryInfo['patient_age_in_years']); ?>" />
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="ageInMonths">If Age
                                                       < 1, Age in Month(s) </label> <input type="text" name="ageInMonths" id="ageInMonths" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Month(s)"); ?>" title="Enter age in months" value="<?= _escapeRequestValue($cd4QueryInfo['patient_age_in_months']); ?>" />
                                             </div>
                                        </div>
                                   </div>
                                   <div class="row">
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="patientFirstName">Patient Name / Code </label>
                                                  <input type="text" name="patientFirstName" id="patientFirstName" class="form-control" placeholder="<?= _htmlTranslate("Enter Patient Name"); ?>" title="Enter patient name" value="<?= _escapeRequestValue($cd4QueryInfo['patient_first_name']); ?>" />
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="gender"><?= _translate("Sex"); ?> <span class="mandatory">*</span></label><br>
                                                  <label class="radio-inline" style="margin-left:0px;">
                                                       <input type="radio" class="isRequired" id="genderMale" name="gender" value="male" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo (isset($cd4QueryInfo['patient_gender']) && $cd4QueryInfo['patient_gender'] == 'male') ? "checked='checked'" : ""; ?>>Male
                                                  </label>&nbsp;&nbsp;
                                                  <label class="radio-inline" style="margin-left:0px;">
                                                       <input type="radio" id="genderFemale" name="gender" value="female" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo (isset($cd4QueryInfo['patient_gender']) && $cd4QueryInfo['patient_gender'] == 'female') ? "checked='checked'" : ""; ?>>Female
                                                  </label>&nbsp;&nbsp;
                                                  <!-- <label class="radio-inline" style="margin-left:0px;">
                                                       <input type="radio" class="" id="genderNotRecorded" name="gender" value="unreported" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo (isset($cd4QueryInfo['patient_gender']) && $cd4QueryInfo['patient_gender'] == 'unreported') ? "checked='checked'" : ""; ?>>Unreported
                                                  </label>-->
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="patientPhoneNumber">Phone Number</label>
                                                  <input type="text" name="patientPhoneNumber" id="patientPhoneNumber" class="form-control phone-number" maxlength="15" placeholder="<?= _htmlTranslate("Enter Phone Number"); ?>" title="Enter phone number" value="<?= _escapeRequestValue($cd4QueryInfo['patient_mobile_number']); ?>" />
                                             </div>
                                        </div>
                                   </div>
                                   <div class="row femaleSection" style="display:<?php echo ($cd4QueryInfo['patient_gender'] == 'female') ? "" : "none" ?>" ;>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="patientPregnant">Is Patient Pregnant? <span class="mandatory">*</span></label><br>
                                                  <label class="radio-inline">
                                                       <input type="radio" class="<?php echo ($cd4QueryInfo['patient_gender'] == 'female') ? "isRequired" : ""; ?>" id="pregYes" name="patientPregnant" value="yes" title="<?= _htmlTranslate("Select whether the patient is pregnant"); ?>" <?php echo ($cd4QueryInfo['is_patient_pregnant'] == 'yes') ? "checked='checked'" : "" ?>> Yes
                                                  </label>
                                                  <label class="radio-inline">
                                                       <input type="radio" class="" id="pregNo" name="patientPregnant" value="no" <?php echo ($cd4QueryInfo['is_patient_pregnant'] == 'no') ? "checked='checked'" : "" ?>> No
                                                  </label>
                                             </div>
                                        </div>
                                        <div class="col-xs-3 col-md-3">
                                             <div class="form-group">
                                                  <label for="breastfeeding">Is Patient Breastfeeding? <span class="mandatory">*</span></label><br>
                                                  <label class="radio-inline">
                                                       <input type="radio" class="<?php echo ($cd4QueryInfo['patient_gender'] == 'female') ? "isRequired" : ""; ?>" id="breastfeedingYes" name="breastfeeding" value="yes" title="<?= _htmlTranslate("Select whether the patient is breastfeeding"); ?>" <?php echo ($cd4QueryInfo['is_patient_breastfeeding'] == 'yes') ? "checked='checked'" : "" ?>> Yes
                                                  </label>
                                                  <label class="radio-inline">
                                                       <input type="radio" class="" id="breastfeedingNo" name="breastfeeding" value="no" <?php echo ($cd4QueryInfo['is_patient_breastfeeding'] == 'no') ? "checked='checked'" : "" ?>> No
                                                  </label>
                                             </div>
                                        </div>
                                   </div>
                              </div>
                              <div class="box box-primary">
                                   <div class="box-header with-border">
                                        <h3 class="box-title">Sample Information</h3>
                                   </div>
                                   <div class="box-body">
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="">Date of Sample Collection <span class="mandatory">*</span></label>
                                                       <input type="text" class="form-control isRequired dateTime" style="width:100%;" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>" title="<?= _htmlTranslate("Select sample collection date"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['sample_collection_date']); ?>" onchange="checkCollectionDate(this.value);">
                                                       <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="specimenType">Sample Type <span class="mandatory">*</span></label>
                                                       <select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate("Select sample type"); ?>">
                                                            <option value=""> -- Select -- </option>
                                                            <?php
                                                            $selected = '';
                                                            if (count($sResult) == 1) {
                                                                 $selected = "selected='selected'";
                                                            }
                                                            foreach ($sResult as $name) { ?>
                                                                 <option <?= $selected; ?> value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($cd4QueryInfo['specimen_type'] == $name['sample_id']) ? "selected='selected'" : "" ?>><?= $name['sample_name']; ?></option>
                                                            <?php } ?>
                                                       </select>
                                                  </div>
                                             </div>

                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="">Is sample re-ordered as part of corrective action? <span class="mandatory">*</span></label>
                                                       <select name="isSampleReordered" id="isSampleReordered" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" title="<?= _htmlTranslate("Select adherence"); ?>">
                                                            <option value=""> -- Select -- </option>
                                                            <option value="yes" <?php echo $cd4QueryInfo['sample_reordered'] == 'yes' ? 'selected="selected"' : ''; ?>>Yes</option>
                                                            <option value="no" <?php echo $cd4QueryInfo['sample_reordered'] == 'no' ? 'selected="selected"' : ''; ?>>No</option>
                                                       </select>
                                                  </div>
                                             </div>
                                        </div>
                                   </div>
                                   <div class="box box-primary">
                                        <div class="box-header with-border">
                                             <h3 class="box-title">Treatment Information</h3>
                                        </div>
                                        <div class="box-body">
                                             <div class="row">
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="">Is patient initiated on ART?</label>
                                                            <select name="isPatientInitiatedOnArt" id="isPatientInitiatedOnArt" class="form-control" onchange="showArtSection(this.value);">
                                                                 <option value=""> -- Select -- </option>
                                                                 <option value="yes" <?php echo ($cd4QueryInfo['is_patient_initiated_on_art'] == 'yes') ? "selected='selected'" : "" ?>>Yes</option>
                                                                 <option value="no" <?php echo ($cd4QueryInfo['is_patient_initiated_on_art'] == 'no') ? "selected='selected'" : "" ?>>No</option>
                                                            </select>
                                                       </div>
                                                  </div>
                                             </div>
                                             <div class="row ARTSection" style="display:<?php echo ($cd4QueryInfo['is_patient_initiated_on_art'] == 'yes') ? "block" : "none"; ?>;">
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="arvAdherence">ARV Adherence <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <select name="arvAdherence" id="arvAdherence" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" title="<?= _htmlTranslate("Select adherence"); ?>">
                                                                 <option value=""> -- Select -- </option>
                                                                 <option value="good" <?php echo ($cd4QueryInfo['arv_adherance_percentage'] == 'good') ? "selected='selected'" : "" ?>>Good >= 95%</option>
                                                                 <option value="fair" <?php echo ($cd4QueryInfo['arv_adherance_percentage'] == 'fair') ? "selected='selected'" : "" ?>>Fair (85-94%)</option>
                                                                 <option value="poor" <?php echo ($cd4QueryInfo['arv_adherance_percentage'] == 'poor') ? "selected='selected'" : "" ?>>Poor < 85%</option>
                                                                 <?php // Only the Add form offers this answer. Keep it when it is the saved one.
                                                                 if ($cd4QueryInfo['arv_adherance_percentage'] === 'no_information_provided') { ?>
                                                                      <option value="no_information_provided" selected="selected"><?= _htmlTranslate("No Information Provided"); ?></option>
                                                                 <?php } ?>
                                                            </select>
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="">Date of Treatment Initiation</label>
                                                            <input type="text" class="form-control date" name="dateOfArtInitiation" id="dateOfArtInitiation" placeholder="<?= _htmlTranslate("Date of Treatment Initiation"); ?>" title="Date of treatment initiation" style="width:100%;" value="<?= _escapeRequestValue($cd4QueryInfo['treatment_initiated_date']); ?>" onchange="checkARTInitiationDate();">
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="artRegimen">Current Regimen <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <select class="form-control  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="artRegimen" name="artRegimen" title="<?= _htmlTranslate("Select an ART regimen"); ?>" style="width:100%;" onchange="checkARTRegimenValue();">
                                                                 <option value="">-- Select --</option>
                                                                 <?php foreach ($artRegimenResult as $heading) { ?>
                                                                      <optgroup label="<?= $heading['headings']; ?>">
                                                                           <?php
                                                                           foreach ($aResult as $regimen) {

                                                                                if ($heading['headings'] == $regimen['headings']) { ?>
                                                                                     <option value="<?= _escapeRequestValue($regimen['art_code']); ?>" <?php echo ($cd4QueryInfo['current_regimen'] == $regimen['art_code']) ? "selected='selected'" : "" ?>><?php echo $regimen['art_code']; ?></option>
                                                                           <?php
                                                                                }
                                                                           }
                                                                           ?>
                                                                      </optgroup>
                                                                 <?php }
                                                                 if ($general->isLISInstance() === false) { ?>
                                                                      <!-- <option value="other">Other</option> -->
                                                                 <?php }
                                                                 // Only the Add form offers this answer. Keep it when it is the saved one.
                                                                 if ($cd4QueryInfo['current_regimen'] === 'no_information_provided') { ?>
                                                                      <option value="no_information_provided" selected="selected"><?= _htmlTranslate("No Information Provided"); ?></option>
                                                                 <?php } ?>
                                                            </select>
                                                            <input type="text" class="form-control newArtRegimen" name="newArtRegimen" id="newArtRegimen" placeholder="<?= _htmlTranslate("ART Regimen"); ?>" title="<?= _htmlTranslate("Enter the ART regimen"); ?>" style="width:100%;display:none;margin-top:2px;">
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="">Date of Initiation of Current Regimen<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <input type="text" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" style="width:100%;" name="regimenInitiatedOn" id="regimenInitiatedOn" placeholder="<?= _htmlTranslate("Current Regimen Initiated On"); ?>" title="<?= _htmlTranslate("Enter current regimen initiated on"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['date_of_initiation_of_current_regimen']); ?>">
                                                       </div>
                                                  </div>

                                             </div>

                                        </div>
                                        <div class="box box-primary">
                                             <div class="box-header with-border">
                                                  <h3 class="box-title">INDICATION FOR CD4 COUNT TESTING <span class="mandatory">*</span></h3><small> (Please pick one): (To be completed by clinician)</small>
                                             </div>
                                             <div class="box-body">
                                                  <div class="row">
                                                       <div class="col-md-6">
                                                            <div class="form-group">
                                                                 <div class="col-lg-12">
                                                                      <label class="radio-inline">
                                                                           <?php
                                                                           $cd4TestReasonResultRow = \App\Registries\ContainerRegistry::get(\App\Repositories\Reference\ReferenceDataRepository::class)
                                                                                ->findByIdOrName('test-reason', 'cd4', trim((string) $cd4QueryInfo['reason_for_cd4_testing']));
                                                                           $checked = '';
                                                                           $display = '';
                                                                           $cd4Date = '';
                                                                           $cd4Value = '';
                                                                           $cd4ValuePercentage = '';
                                                                           $cragResult = '';
                                                                           if (trim((string) $cd4QueryInfo['reason_for_cd4_testing']) === 'baselineInitiation' || isset($cd4TestReasonResultRow[0]['test_reason_id']) && $cd4TestReasonResultRow[0]['test_reason_name'] == 'baselineInitiation') {
                                                                                $checked = 'checked="checked"';
                                                                                $display = 'block';
                                                                                $cd4Date = $cd4QueryInfo['last_cd4_date'];
                                                                                $cd4Value = $cd4QueryInfo['last_cd4_result'];
                                                                                $cd4ValuePercentage = $cd4QueryInfo['last_cd4_result_percentage'];
                                                                                $cragResult = $cd4QueryInfo['last_cd4_crag_result'];
                                                                           } else {
                                                                                $checked = '';
                                                                                $display = 'none';
                                                                           }
                                                                           ?>
                                                                           <input type="radio" class="isRequired" id="baselineInitiation" name="reasonForCD4Testing" value="baselineInitiation" title="<?= _htmlTranslate("Select the CD4 testing indication"); ?>" onclick="showTesting('baselineInitiation');" <?= $checked; ?>>
                                                                           <strong>Baseline at ART initiation or re-initiation</strong>
                                                                      </label>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="row baselineInitiation hideTestData well" style="display:<?php echo $display; ?>;">
                                                       <div class="col-md-4">
                                                            <label class="col-lg-5 control-label">Last CD4 date</label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control date viralTestData" id="baselineInitiationLastCd4Date" name="baselineInitiationLastCd4Date" placeholder="<?= _htmlTranslate("Last CD4 date"); ?>" title="<?= _htmlTranslate("Select the last CD4 date"); ?>" value="<?= DateUtility::humanReadableDateFormat($cd4Date); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="baselineInitiationLastCd4Result" class="col-lg-5 control-label"> Absolute value & Percentage :</label>
                                                            <div class="col-lg-7">
                                                                 <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData input-sm" id="baselineInitiationLastCd4Result" name="baselineInitiationLastCd4Result" placeholder="<?= _htmlTranslate("Enter CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" value="<?= _escapeRequestValue($cd4Value); ?>" />(cells/ml)</div>
                                                                 <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData input-sm" id="baselineInitiationLastCd4ResultPercentage" name="baselineInitiationLastCd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" value="<?= _escapeRequestValue($cd4ValuePercentage); ?>" /></div>
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="baselineInitiationLastCd4Result" class="col-lg-5 control-label">CrAg Result</label>
                                                            <div class="col-lg-7">
                                                                 <div class="col-lg-7">
                                                                      <select class="form-control viralTestData" id="baselineInitiationLastCrAgResult" name="baselineInitiationLastCrAgResult" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                           <option value="">--Select--</option>
                                                                           <option <?= ($cragResult == 'positive') ? 'selected="selected"' : ''; ?> value="positive">Positive</option>
                                                                           <option <?= ($cragResult == 'negative') ? 'selected="selected"' : ''; ?> value="negative">Negative</option>
                                                                           <option <?= ($cragResult == 'intermediate') ? 'selected="selected"' : ''; ?> value="intermediate">Indeterminate</option>
                                                                           <option <?= ($cragResult == 'testNotDone') ? 'selected="selected"' : ''; ?> value="testNotDone">Test not done</option>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="row">
                                                       <div class="col-md-6">
                                                            <div class="form-group">
                                                                 <div class="col-lg-12">
                                                                      <label class="radio-inline">
                                                                           <?php
                                                                           $checked = '';
                                                                           $display = '';
                                                                           if (trim((string) $cd4QueryInfo['reason_for_cd4_testing']) === 'assessmentAHD' || isset($cd4TestReasonResultRow[0]['test_reason_id']) && $cd4TestReasonResultRow[0]['test_reason_name'] == 'assessmentAHD') {
                                                                                $checked = 'checked="checked"';
                                                                                $display = 'block';
                                                                                $cd4Date = $cd4QueryInfo['last_cd4_date'];
                                                                                $cd4Value = $cd4QueryInfo['last_cd4_result'];
                                                                                $cd4ValuePercentage = $cd4QueryInfo['last_cd4_result_percentage'];
                                                                                $cragResult = $cd4QueryInfo['last_cd4_crag_result'];
                                                                           } else {
                                                                                $checked = '';
                                                                                $display = 'none';
                                                                           }
                                                                           ?>
                                                                           <input type="radio" class="" id="assessmentAHD" name="reasonForCD4Testing" value="assessmentAHD" title="<?= _htmlTranslate("Select the CD4 testing indication"); ?>" onclick="showTesting('assessmentAHD');" <?= $checked; ?>>
                                                                           <strong>Assessment for Advanced HIV Disease (AHD)</strong>
                                                                      </label>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="row assessmentAHD hideTestData well" style="display: <?= $display; ?>;margin-bottom:20px;">
                                                       <div class="col-md-4">
                                                            <label class="col-lg-5 control-label">Last CD4 date</label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control date viralTestData" id="assessmentAHDLastCd4Date" name="assessmentAHDLastCd4Date" placeholder="<?= _htmlTranslate("Last CD4 date"); ?>" title="<?= _htmlTranslate("Select the last CD4 date"); ?>" value="<?= DateUtility::humanReadableDateFormat($cd4Date); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="assessmentAHDLastCd4Result" class="col-lg-5 control-label">Absolute value & Percentage</label>
                                                            <div class="col-lg-7">
                                                                 <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="assessmentAHDLastCd4Result" name="assessmentAHDLastCd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" value="<?= _escapeRequestValue($cd4Value); ?>" />(cells/ml)</div>
                                                                 <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="assessmentAHDLastCd4ResultPercentage" name="assessmentAHDLastCd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" value="<?= _escapeRequestValue($cd4ValuePercentage); ?>" /></div>
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="assessmentAHDLastCd4Result" class="col-lg-5 control-label">CrAg Result</label>
                                                            <div class="col-lg-7">
                                                                 <div class="col-lg-7">
                                                                      <select class="form-control viralTestData" id="assessmentAHDLastCrAgResult" name="assessmentAHDLastCrAgResult" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                           <option value="">--Select--</option>
                                                                           <option <?= ($cragResult == 'positive') ? 'selected="selected"' : ''; ?> value="positive">Positive</option>
                                                                           <option <?= ($cragResult == 'negative') ? 'selected="selected"' : ''; ?> value="negative">Negative</option>
                                                                           <option <?= ($cragResult == 'intermediate') ? 'selected="selected"' : ''; ?> value="intermediate">Indeterminate</option>
                                                                           <option <?= ($cragResult == 'testNotDone') ? 'selected="selected"' : ''; ?> value="testNotDone">Test not done</option>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="row">
                                                       <div class="col-md-8">
                                                            <div class="form-group">
                                                                 <div class="col-lg-12">
                                                                      <label class="radio-inline">
                                                                           <?php
                                                                           $checked = '';
                                                                           $display = '';
                                                                           if (trim((string) $cd4QueryInfo['reason_for_cd4_testing']) === 'treatmentCoinfection' || isset($cd4TestReasonResultRow[0]['test_reason_id']) && $cd4TestReasonResultRow[0]['test_reason_name'] == 'treatmentCoinfection') {
                                                                                $checked = 'checked="checked"';
                                                                                $display = 'block';
                                                                                $cd4Date = $cd4QueryInfo['last_cd4_date'];
                                                                                $cd4Value = $cd4QueryInfo['last_cd4_result'];
                                                                                $cd4ValuePercentage = $cd4QueryInfo['last_cd4_result_percentage'];
                                                                                $cragResult = $cd4QueryInfo['last_cd4_crag_result'];
                                                                           } else {
                                                                                $checked = '';
                                                                                $display = 'none';
                                                                           }
                                                                           ?>
                                                                           <input type="radio" class="" id="treatmentCoinfection" name="reasonForCD4Testing" value="treatmentCoinfection" title="<?= _htmlTranslate("Select the CD4 testing indication"); ?>" onclick="showTesting('treatmentCoinfection');" <?= $checked; ?>>
                                                                           <strong>Treatment follow up of TB-HIV co-infection </strong>
                                                                      </label>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="row treatmentCoinfection hideTestData well" style="display:<?= $display; ?>;">
                                                       <div class="col-md-6">
                                                            <label class="col-lg-5 control-label">Last CD4 date</label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control date viralTestData" id="treatmentCoinfectionLastCd4Date" name="treatmentCoinfectionLastCd4Date" placeholder="<?= _htmlTranslate("Last CD4 date"); ?>" title="<?= _htmlTranslate("Select the last CD4 date"); ?>" value="<?= DateUtility::humanReadableDateFormat($cd4Date); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-6">
                                                            <label for="treatmentCoinfectionLastCd4Result" class="col-lg-5 control-label">Absolute value & Percentage</label>
                                                            <div class="col-lg-7">
                                                                 <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="treatmentCoinfectionLastCd4Result" name="treatmentCoinfectionLastCd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" value="<?= _escapeRequestValue($cd4Value); ?>" />(cells/ml)</div>
                                                                 <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="treatmentCoinfectionLastCd4ResultPercentage" name="treatmentCoinfectionLastCd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" value="<?= _escapeRequestValue($cd4ValuePercentage); ?>" /></div>
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="assessmentAHDLastCd4Result" class="col-lg-5 control-label">CrAg Result</label>
                                                            <div class="col-lg-7">
                                                                 <div class="col-lg-7">
                                                                      <select class="form-control viralTestData" id="treatmentCoinfectionLastCrAgResult" name="treatmentCoinfectionLastCrAgResult" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                           <option value="">--Select--</option>
                                                                           <option <?= ($cragResult == 'positive') ? 'selected="selected"' : ''; ?> value="positive">Positive</option>
                                                                           <option <?= ($cragResult == 'negative') ? 'selected="selected"' : ''; ?> value="negative">Negative</option>
                                                                           <option <?= ($cragResult == 'intermediate') ? 'selected="selected"' : ''; ?> value="intermediate">Indeterminate</option>
                                                                           <option <?= ($cragResult == 'testNotDone') ? 'selected="selected"' : ''; ?> value="testNotDone">Test not done</option>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>

                                                  <?php if (isset(SYSTEM_CONFIG['recency']['vlsync']) && SYSTEM_CONFIG['recency']['vlsync']) { ?>
                                                       <div class="row">
                                                            <div class="col-md-6">
                                                                 <div class="form-group">
                                                                      <div class="col-lg-12">
                                                                           <label class="radio-inline">
                                                                                <input type="radio" class="" id="recencyTest" name="reasonForCD4Testing" value="recency" title="<?= _htmlTranslate("Select the CD4 testing indication"); ?>" onclick="showTesting('recency')">
                                                                                <strong>Confirmation Test for Recency</strong>
                                                                           </label>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  <?php } ?>
                                                  <hr>
                                                  <div class="row">
                                                       <div class="col-md-4">
                                                            <label for="reqClinician" class="col-lg-5 control-label">Requesting Clinician <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="reqClinician" name="reqClinician" placeholder="<?= _htmlTranslate("Requesting Clinician Name"); ?>" title="<?= _htmlTranslate("Enter request clinician"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['request_clinician_name']); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="reqClinicianPhoneNumber" class="col-lg-5 control-label">Phone Contact <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control phone-number <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="reqClinicianPhoneNumber" name="reqClinicianPhoneNumber" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter request clinician phone number"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['request_clinician_phone_number']); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label class="col-lg-5 control-label" for="requestDate">Date Requested <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="requestDate" name="requestDate" placeholder="<?= _htmlTranslate("Request Date"); ?>" title="<?= _htmlTranslate("Select request date"); ?>" value="<?= DateUtility::humanReadableDateFormat($cd4QueryInfo['test_requested_on']); ?>" />
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="row">
                                                       <div class="col-md-4">
                                                            <label for="cd4FocalPerson" class="col-lg-5 control-label">CD4 Focal Person at Transport Transit site (DH):<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="cd4FocalPerson" name="cd4FocalPerson" placeholder="<?= _htmlTranslate("CD4 focal person's name"); ?>" title="<?= _htmlTranslate("Enter the CD4 focal person's name"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['cd4_focal_person']); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label for="cd4FocalPersonPhoneNumber" class="col-lg-5 control-label"> Phone Contact<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control phone-number <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="cd4FocalPersonPhoneNumber" name="cd4FocalPersonPhoneNumber" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter phone number"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['cd4_focal_person_phone_number']); ?>" />
                                                            </div>
                                                       </div>
                                                       <div class="col-md-4">
                                                            <label class="col-lg-5 control-label" for="emailHf">Email for HF Lab results</label>
                                                            <div class="col-lg-7">
                                                                 <input type="text" class="form-control isEmail" id="emailHf" name="emailHf" placeholder="<?= _htmlTranslate("Email for HF"); ?>" title="<?= _htmlTranslate("Enter email for hf"); ?>" value="<?= _escapeRequestValue($facilityEmails); ?>" />
                                                            </div>
                                                       </div>
                                                  </div>
                                             </div>
                                        </div>
                                        <?php if (_isAllowed('/cd4/results/cd4-update-result.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                                             <div class="box box-primary">
                                                  <div class="box-header with-border">
                                                       <h3 class="box-title">Laboratory Information</h3>
                                                  </div>
                                                  <div class="box-body">
                                                       <div class="row">
                                                            <div class="col-md-6">
                                                                 <label for="testingPlatform" class="col-lg-5 control-label">CD4 Testing Platform </label>
                                                                 <div class="col-lg-7">
                                                                      <select name="testingPlatform" id="testingPlatform" class="form-control" title="<?= _htmlTranslate("Select VL Testing Platform"); ?>" <?php echo $labFieldDisabled; ?>>
                                                                           <option value="">-- Select --</option>
                                                                           <?php foreach ($importResult as $mName) { ?>
                                                                                <option value="<?= _escapeRequestValue($mName['machine_name'] . '##' . $mName['lower_limit'] . '##' . $mName['higher_limit'] . '##' . $mName['instrument_id']); ?>" <?php echo ($cd4QueryInfo['cd4_test_platform'] == $mName['machine_name']) ? 'selected="selected"' : ''; ?>><?php echo $mName['machine_name']; ?></option>
                                                                           <?php } ?>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="sampleReceivedDate">Date Sample Received at Testing Lab </label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control dateTime" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Sample Received Date"); ?>" title="<?= _htmlTranslate("Select sample received date"); ?>" <?php echo $labFieldDisabled; ?> value="<?= _escapeRequestValue($cd4QueryInfo['sample_received_at_lab_datetime']); ?>" />
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row">
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="sampleTestingDateAtLab">Sample Testing Date </label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control dateTime" id="sampleTestingDateAtLab" name="sampleTestingDateAtLab" placeholder="<?= _htmlTranslate("Sample Testing Date"); ?>" title="<?= _htmlTranslate("Select sample testing date"); ?>" <?php echo $labFieldDisabled; ?> onchange="checkSampleTestingDate();" value="<?= _escapeRequestValue($cd4QueryInfo['sample_tested_datetime']); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="reviewedBy">Tested By </label>
                                                                 <div class="col-lg-7">
                                                                      <select name="testedBy" id="testedBy" class="select2 form-control" title="<?= _htmlTranslate("Select tested by"); ?>" style="width: 100%;">
                                                                           <?= $general->generateSelectOptions($userInfo, $cd4QueryInfo['tested_by'], '-- Select --'); ?>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row">
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="isSampleRejected">Is Sample Rejected? </label>
                                                                 <div class="col-lg-7">
                                                                      <select name="isSampleRejected" id="isSampleRejected" class="form-control" title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
                                                                           <option value="">-- Select --</option>
                                                                           <option value="yes" <?= ($cd4QueryInfo['is_sample_rejected'] === 'yes') ? 'selected="selected"' : ''; ?>>Yes</option>
                                                                           <option value="no" <?= ($cd4QueryInfo['is_sample_rejected'] === 'no') ? 'selected="selected"' : ''; ?>>No</option>
                                                                      </select>
                                                                 </div>
                                                            </div>

                                                            <div class="col-md-6 rejectionReason" style="display:none;">
                                                                 <label class="col-lg-5 control-label" for="rejectionReason">Rejection Reason </label>
                                                                 <div class="col-lg-7">
                                                                      <select name="rejectionReason" id="rejectionReason" class="form-control" title="<?= _htmlTranslate("Select reason"); ?>" <?php echo $labFieldDisabled; ?> onchange="checkRejectionReason();">
                                                                           <option value="">-- Select --</option>
                                                                           <?php foreach ($rejectionTypeResult as $type) { ?>
                                                                                <optgroup label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                                                     <?php foreach ($rejectionResult as $reject) {
                                                                                          if ($type['rejection_type'] == $reject['rejection_type']) {
                                                                                     ?>
                                                                                               <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($cd4QueryInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>><?= _escapeRequestValue($reject['rejection_reason_name']); ?></option>
                                                                                     <?php }
                                                                                     } ?>
                                                                                </optgroup>
                                                                           <?php }
                                                                           if ($general->isLISInstance() === false) { ?>
                                                                                <option value="other">Other (Please Specify) </option>
                                                                           <?php } ?>
                                                                      </select>
                                                                      <input type="text" class="form-control newRejectionReason" name="newRejectionReason" id="newRejectionReason" placeholder="<?= _htmlTranslate("Rejection Reason"); ?>" title="<?= _htmlTranslate("Enter rejection reason"); ?>" style="width:100%;display:none;margin-top:2px;">
                                                                 </div>
                                                            </div>

                                                            <div class="col-md-6 rejectionReason" style="display:none;">
                                                                 <label class="col-lg-5 control-label labels" for="rejectionDate">Rejection Date </label>
                                                                 <div class="col-lg-7">
                                                                      <input value="<?php echo DateUtility::humanReadableDateFormat($cd4QueryInfo['rejection_on']); ?>" class="form-control date rejection-date" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>" title="<?= _htmlTranslate("Select rejection date"); ?>" />
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row">
                                                            <div class="col-md-6 cd4Result">
                                                                 <label class="col-lg-5 control-label" for="cd4Result">Sample Results (CD4 count -Absolute value): </label>
                                                                 <div class="col-lg-7 resultInputContainer">
                                                                      <input value="<?= _escapeRequestValue($cd4QueryInfo['cd4_result']); ?>" class="form-control" id="cd4Result" name="cd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter the CD4 result"); ?>" style="width:100%;" onchange="getCrAgResults(this.value);" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-6 cd4Result">
                                                                 <label class="col-lg-5 control-label" for="cd4ResultPercentage">Sample Results (Percentage) :</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" value="<?= _escapeRequestValue($cd4QueryInfo['cd4_result_percentage']); ?>" class="form-control" id="cd4ResultPercentage" name="cd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter the CD4 result as a percentage"); ?>" style="width:100%;" />
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row crAgResults" style="display:none;">
                                                            <div class="col-md-6 cd4Result">
                                                                 <label class="col-lg-5 control-label" for="crAgResults">CrAg test Result (If CD4 Count <= 200)</label>
                                                                           <div class="col-lg-7">
                                                                                <select class="form-control" id="crAgResults" name="crAgResults" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                                     <option value="">--Select--</option>
                                                                                     <option value="positive" <?php echo ($cd4QueryInfo['crag_test_results'] == "positive") ? 'selected="selected"' : ''; ?>>Positive</option>
                                                                                     <option value="negative" <?php echo ($cd4QueryInfo['crag_test_results'] == "negative") ? 'selected="selected"' : ''; ?>>Negative</option>
                                                                                     <option value="intermediate" <?php echo ($cd4QueryInfo['crag_test_results'] == "intermediate") ? 'selected="selected"' : ''; ?>>Indeterminate</option>
                                                                                     <option value="testNotDone" <?php echo ($cd4QueryInfo['crag_test_results'] == "testNotDone") ? 'selected="selected"' : ''; ?>>Test not done</option>
                                                                                </select>
                                                                           </div>
                                                            </div>
                                                       </div>
                                                       <div class="row">
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="approvedOnDateTime">Approved On </label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" name="approvedOnDateTime" id="approvedOnDateTime" class="dateTime form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>" title="<?= _htmlTranslate("Enter the approval date"); ?>" value="<?= _escapeRequestValue($cd4QueryInfo['result_approved_datetime']); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="approvedBy">Approved By </label>
                                                                 <div class="col-lg-7">
                                                                      <select name="approvedBy" id="approvedBy" class="form-control" title="<?= _htmlTranslate("Select approved by"); ?>" <?php echo $labFieldDisabled; ?>>
                                                                           <option value="">-- Select --</option>
                                                                           <?php foreach ($userInfo as $userId => $userName) { ?>
                                                                                <option value="<?= htmlspecialchars((string) $userId); ?>" <?php echo ($cd4QueryInfo['result_approved_by'] == $userId) ? "selected=selected" : ""; ?>><?= htmlspecialchars((string) $userName); ?></option>
                                                                           <?php } ?>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row">
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="resultDispatchedOn">Date Results Dispatched </label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate("Result Dispatched Date"); ?>" title="<?= _htmlTranslate("Select result dispatched date"); ?>" <?php echo $labFieldDisabled; ?> value="<?= _escapeRequestValue($cd4QueryInfo['result_dispatched_datetime']); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label" for="labComments">Lab Tech. Comments </label>
                                                                 <div class="col-lg-7">
                                                                      <textarea class="form-control" name="labComments" id="labComments" placeholder="<?= _htmlTranslate("Lab comments"); ?>" <?php echo $labFieldDisabled; ?>><?php echo trim((string) $cd4QueryInfo['lab_tech_comments']); ?></textarea>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                             </div>
                                        <?php } ?>
                                   </div>
                                   <div class="box-footer">
                                        <!-- BARCODESTUFF START -->
                                        <?php if (isset($global['bar_code_printing']) && $global['bar_code_printing'] == 'zebra-printer') { ?>
                                             <div id="printer_data_loading" style="display:none"><span id="loading_message">Loading Printer Details...</span><br />
                                                  <div class="progress" style="width:100%">
                                                       <div class="progress-bar progress-bar-striped active" role="progressbar" aria-valuenow="100" aria-valuemin="0" aria-valuemax="100" style="width: 100%">
                                                       </div>
                                                  </div>
                                             </div> <!-- /printer_data_loading -->
                                             <div id="printer_details" style="display:none">
                                                  <span id="selected_printer">No printer selected!</span>
                                                  <button type="button" class="btn btn-success" onclick="changePrinter()"><?= _htmlTranslate("Change/Retry"); ?></button>
                                             </div><br /> <!-- /printer_details -->
                                             <div id="printer_select" style="display:none">
                                                  Zebra Printer Options<br />
                                                  Printer: <select id="printers"></select>
                                             </div> <!-- /printer_select -->
                                        <?php } ?>
                                        <!-- BARCODESTUFF END -->
                                        <a class="btn btn-primary btn-disabled" href="javascript:void(0);" onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
                                        <input type="hidden" name="saveNext" id="saveNext" />
                                        <?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
                                             <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat" value="<?= _escapeRequestValue($sFormat); ?>" />
                                             <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                                        <?php } ?>
                                        <input type="hidden" name="cd4SampleId" id="cd4SampleId" value="<?= _escapeRequestValue($cd4QueryInfo['cd4_id']); ?>" />
                                        <input type="hidden" id="selectedSample" value="" name="selectedSample" />
                                        <input type="hidden" name="isRemoteSample" value="<?= _escapeRequestValue($cd4QueryInfo['remote_sample']); ?>" />
                                        <input type="hidden" name="provinceId" id="provinceId" />
                                        <input type="hidden" name="oldStatus" id="oldStatus" value="<?= _escapeRequestValue($cd4QueryInfo['result_status']); ?>" />
                                        <a href="/cd4/requests/cd4-requests.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
                                   </div>
                                   <input type="hidden" name="countryFormId" id="countryFormId" value="<?= _escapeRequestValue($arr['vl_form']); ?>" />

                    </form>
               </div>
     </section>
</div>
<?= CommonService::barcodeScripts(); ?>
<script>
     provinceName = true;
     facilityName = true;

     $(document).ready(function() {

          checkCollectionDate('<?php echo _jsStringEscape($cd4QueryInfo['sample_collection_date']); ?>');
          Utilities.autoSelectSingleOption('facilityId');
          Utilities.autoSelectSingleOption('specimenType');
          fillFacilityDetails();
          getCrAgResults($("#cd4Result").val());
          showArtSection($("#isPatientInitiatedOnArt").val());
          $("#artNo").on('input', function() {

               let artNo = String($(this).val() ?? '').trim();

               if (artNo.length > 3) {

                    $.post("/common/patient-last-request-details.php", {
                              testType: 'cd4',
                              patientId: artNo,
                         },
                         function(data) {
                              if (data != "0") {
                                   obj = JSON.parse(data);
                                   if (obj.no_of_req_time != null && obj.no_of_req_time > 0) {
                                        $("#artNoGroup").html("<small style='color: red'><?= _translate("No. of times Test Requested for this Patient", true); ?> : " + obj.no_of_req_time + "</small>");
                                   }
                                   if (obj.request_created_datetime != null) {
                                        $("#artNoGroup").append("<br><small style='color:red'><?= _translate("Last Test Request Added On LIS/STS", true); ?> : " + obj.request_created_datetime + "</small>");
                                   }
                                   if (obj.sample_collection_date != null) {
                                        $("#artNoGroup").append("<br><small style='color:red'><?= _translate("Sample Collection Date for Last Request", true); ?> : " + obj.sample_collection_date + "</small>");
                                   }
                                   if (obj.no_of_tested_time != null && obj.no_of_tested_time > 0) {
                                        $("#artNoGroup").append("<br><small style='color:red'><?= _translate("Total No. of times Patient tested for HIV VL", true); ?> : " + obj.no_of_tested_time + "</small >");
                                   }
                              } else {
                                   $("#artNoGroup").html('');
                              }
                         });
               }

          });

          getfacilityProvinceDetails($("#facilityId").val());

          $("#cd4ResultPercentage").on('keyup keypress blur change paste', function() {
               if ($(this).val() != '') {
                    if ($(this).val() != $(this).val().replace(/[^\d\.]/g, "")) {
                         $(this).val('');
                         alert('Please enter only numeric values for Sample Results (Percentage)')
                    }
               }
          });

          $('#facilityId').mentat({
               placeholder: "Select Clinic/Health Center"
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
          $('#artRegimen').mentat({
               placeholder: "Select ART Regimen"
          });
     });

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
                         testType: 'cd4'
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



     function showTesting(chosenClass) {
          $(".viralTestData").val('');
          $(".hideTestData").hide();
          $("." + chosenClass).show();
          if ($("#selectedSample").val()) {
               patientInfo = JSON.parse($("#selectedSample").val());

               if (String(patientInfo['sample_tested_datetime'] ?? '').trim() != '') {
                    $("#baselineInitiationLastCd4Date").val(String(patientInfo['sample_tested_datetime'] ?? '').trim());
                    $("#treatmentCoinfectionLastCd4Date").val(String(patientInfo['sample_tested_datetime'] ?? '').trim());
                    $("#assessmentAHDLastCd4Date").val(String(patientInfo['sample_tested_datetime'] ?? '').trim());
               }

               if (String(patientInfo['result'] ?? '').trim() != '') {
                    $("#baselineInitiationLastCd4Result").val(String(patientInfo['result'] ?? '').trim());
                    $("#treatmentCoinfectionLastCd4Result").val(String(patientInfo['result'] ?? '').trim());
                    $("#assessmentAHDLastCd4Result").val(String(patientInfo['result'] ?? '').trim());
               }
          }
     }

     function getProvinceDistricts(obj) {
          $.blockUI();
          var cName = $("#facilityId").val();
          var pName = $("#province").val();
          if (pName != '' && provinceName && facilityName) {
               facilityName = false;
          }
          if (pName != '') {
               //if (provinceName) {
               $.post("/internal/site-options", {
                         pName: pName,
                         testType: 'cd4'
                    },
                    function(data) {
                         if (data != "") {
                              details = data.split("###");
                              $("#district").html(details[1]);
                              $("#facilityId").html("<option data-code='' data-emails='' data-mobile-nos='' data-contact-person='' value=''> -- Select -- </option>");
                              $(".facilityDetails").hide();
                              $(".facilityEmails").html('');
                              $(".facilityMobileNumbers").html('');
                              $(".facilityContactPerson").html('');
                         }
                    });
          } else if (pName == '') {
               provinceName = true;
               facilityName = true;
               $("#province").html("<?php echo _jsStringEscape($province); ?>");
               $("#district").html("<option value=''> -- Select -- </option>");
               $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
               $("#facilityId").mentat("val", "");
          }
          $.unblockUI();
     }



     function getFacilities(obj) {
          $.blockUI();
          var dName = $("#district").val();
          var cName = $("#facilityId").val();
          if (dName != '') {
               $.post("/internal/site-options", {
                         dName: dName,
                         cliName: cName,
                         testType: 'cd4'
                    },
                    function(data) {
                         if (data != "") {
                              details = data.split("###");
                              $("#facilityId").html(details[0]);
                              //$("#labId").html(details[1]);
                              $(".facilityDetails").hide();
                              $(".facilityEmails").html('');
                              $(".facilityMobileNumbers").html('');
                              $(".facilityContactPerson").html('');
                         }
                    });
          }
          $.unblockUI();
     }

     function fillFacilityDetails() {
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
                         testType: 'cd4'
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
          $("#facilityCode").val($('#facilityId').find(':selected').data('code'));
          var femails = $('#facilityId').find(':selected').data('emails');
          var fmobilenos = $('#facilityId').find(':selected').data('mobile-nos');
          var fContactPerson = $('#facilityId').find(':selected').data('contact-person');
          if (String(femails ?? '').trim() != '' || String(fmobilenos ?? '').trim() != '' || fContactPerson != '') {
               $(".facilityDetails").show();
          } else {
               $(".facilityDetails").hide();
          }
          (String(femails ?? '').trim() != '') ? $(".femails").show(): $(".femails").hide();
          (String(femails ?? '').trim() != '') ? $(".facilityEmails").html(femails): $(".facilityEmails").html('');
          (String(fmobilenos ?? '').trim() != '') ? $(".fmobileNumbers").show(): $(".fmobileNumbers").hide();
          (String(fmobilenos ?? '').trim() != '') ? $(".facilityMobileNumbers").html(fmobilenos): $(".facilityMobileNumbers").html('');
          (String(fContactPerson ?? '').trim() != '') ? $(".fContactPerson").show(): $(".fContactPerson").hide();
          (String(fContactPerson ?? '').trim() != '') ? $(".facilityContactPerson").html(fContactPerson): $(".facilityContactPerson").html('');
     }

     function showArtSection(isPatientArt) {
          if (isPatientArt == "yes") {
               $(".ARTSection").show();
               $("#arvAdherence").addClass('isRequired');
               $("#artRegimen").addClass('isRequired');
               $("#regimenInitiatedOn").addClass('isRequired');
          } else {
               $(".ARTSection").hide();
               $("#arvAdherence").removeClass('isRequired');
               $("#artRegimen").removeClass('isRequired');
               $("#regimenInitiatedOn").removeClass('isRequired');
          }
     }

     function getCrAgResults(cd4Count) {
          if (cd4Count <= 200) {
               $(".crAgResults").show();
          } else {
               $(".crAgResults").hide();
          }
     }

     $("input:radio[name=gender]").click(function() {
          if ($(this).val() == 'male' || $(this).val() == 'unreported') {
               $('.femaleSection').hide();
               $('input[name="breastfeeding"]').prop('checked', false);
               $('input[name="patientPregnant"]').prop('checked', false);
               $('#breastfeedingYes').removeClass('isRequired');
               $('#pregYes').removeClass('isRequired');
          } else if ($(this).val() == 'female') {
               $('.femaleSection').show();
               $('#breastfeedingYes').addClass('isRequired');
               $('#pregYes').addClass('isRequired');
          }
     });

     $("#isSampleRejected").on("change", function() {
          if ($(this).val() == 'yes') {
               $('.rejectionReason').show();
               $('.cd4Result').css('display', 'none');
               $('#rejectionReason').addClass('isRequired');
          } else {
               $('.cd4Result').css('display', 'block');
               $('.rejectionReason').hide();
               $('#rejectionReason').removeClass('isRequired');
               $('#rejectionReason').val('');
               $('#rejectionDate').val('');
          }
     });

     $('#cd4Result').on('keyup keypress blur change paste input', function(e) {
          if (this.value != '') {
               $(".specialResults").not(this).attr('disabled', true);
               $("#sampleTestingDateAtLab").addClass('isRequired');
          } else {
               $(".specialResults").not(this).attr('disabled', false);
               $("#sampleTestingDateAtLab").removeClass('isRequired');
          }
     });

     function checkRejectionReason() {
          var rejectionReason = $("#rejectionReason").val();
          if (rejectionReason == "other") {
               $("#newRejectionReason").show();
               $("#newRejectionReason").addClass("isRequired");
          } else {
               $("#newRejectionReason").hide();
               $("#newRejectionReason").removeClass("isRequired");
               $('#newRejectionReason').val("");
          }
     }

     function validateNow() {
          requireDobWithoutAge();
          flag = deforayValidator.init({
               formId: 'cd4RequestFormRwd'
          });

          $('.isRequired').each(function() {
               ($(this).val() == '') ? $(this).css('background-color', '#FFFF99'): $(this).css('background-color', '#FFFFFF')
          });
          if (String($("#dob").val() ?? '').trim() == '' && String($("#ageInYears").val() ?? '').trim() == '' && String($("#ageInMonths").val() ?? '').trim() == '') {
               alert("<?= _translate("Please enter the Patient Date of Birth or Age", true); ?>");
               return false;
          }
          if (flag) {
               $.blockUI();
               document.getElementById('cd4RequestFormRwd').submit();
          }
     }



     function setPatientDetails(pDetails) {
          $("#selectedSample").val(pDetails);
          var patientArray = JSON.parse(pDetails);
          // Only ever switched on: a pick must not undo the choice to encrypt
          if (patientArray['is_encrypted'] === 'yes') {
               $("#encryptPII").val('yes');
          }
          if (isAnotherPatient(patientArray['patient_art_no'])) {
               // Another patient: nothing of the earlier one may stay behind
               $("#artNo, #dob, #ageInYears, #ageInMonths, #dateOfArtInitiation, #regimenInitiatedOn").val('');
               $("#artRegimen").val('').trigger('change');
               $('input[name="gender"], input[name="breastfeeding"], input[name="patientPregnant"]').prop('checked', false);
               $('#breastfeedingYes, #pregYes').removeClass('isRequired');
               $('.femaleSection').hide();
               $("#arvAdherence, .viralTestData").val('');
               $("#isPatientInitiatedOnArt").val('').trigger('change');
               // The click on the chosen reason fills in the previous result of the new patient
               $('input[name="reasonForCD4Testing"]:checked').trigger('click');
               answerArtFromPick(patientArray);
          }
          $("#patientFirstName").val(patientArray['name']);
          $("#patientPhoneNumber").val(patientArray['mobile']);
          if (String(patientArray['dob'] ?? '').trim() != '') {
               $("#dob").val(patientArray['dob']);
               getAge();
          } else if (String(patientArray['age_in_years'] ?? '').trim() != '' && String(patientArray['age_in_years'] ?? '').trim() != 0) {
               $("#ageInYears").val(patientArray['age_in_years']);
          } else if (String(patientArray['age_in_months'] ?? '').trim() != '') {
               $("#ageInMonths").val(patientArray['age_in_months']);
          }

          if (String(patientArray['gender'] ?? '').trim() != '') {
               $('#breastfeedingYes').removeClass('isRequired');
               $('#pregYes').removeClass('isRequired');
               if (patientArray['gender'] == 'male' || patientArray['gender'] == 'unreported') {
                    $('.femaleSection').hide();
                    $('input[name="breastfeeding"]').prop('checked', false);
                    $('input[name="patientPregnant"]').prop('checked', false);
                    if (patientArray['gender'] == 'male') {
                         $("#genderMale").prop('checked', true);
                    } else {
                         $("#genderNotRecorded").prop('checked', true);
                    }
               } else if (patientArray['gender'] == 'female') {
                    $('.femaleSection').show();
                    $("#genderFemale").prop('checked', true);
                    $('#breastfeedingYes').addClass('isRequired');
                    $('#pregYes').addClass('isRequired');
                    if (String(patientArray['is_pregnant'] ?? '').trim() != '') {
                         if (String(patientArray['is_pregnant'] ?? '').trim() == 'yes') {
                              $("#pregYes").prop('checked', true);
                         } else if (String(patientArray['is_pregnant'] ?? '').trim() == 'no') {
                              $("#pregNo").prop('checked', true);
                         }
                    }
                    if (String(patientArray['is_breastfeeding'] ?? '').trim() != '') {
                         if (String(patientArray['is_breastfeeding'] ?? '').trim() == 'yes') {
                              $("#breastfeedingYes").prop('checked', true);
                         } else if (String(patientArray['is_breastfeeding'] ?? '').trim() == 'no') {
                              $("#breastfeedingNo").prop('checked', true);
                         }
                    }
               }
          }
          if (String(patientArray['consent_to_receive_sms'] ?? '').trim() != '') {
               if (patientArray['consent_to_receive_sms'] == 'yes') {
                    $("#receivesmsYes").prop('checked', true);
               } else if (patientArray['consent_to_receive_sms'] == 'no') {
                    $("#receivesmsNo").prop('checked', true);
               }
          }
          if (String(patientArray['patient_art_no'] ?? '').trim() != '') {
               $("#artNo").val(String(patientArray['patient_art_no'] ?? '').trim());
          }

          if (String(patientArray['treatment_initiated_date'] ?? '').trim() != '') {
               $("#dateOfArtInitiation").val(String(patientArray['treatment_initiated_date'] ?? '').trim());
          }

          if (String(patientArray['current_regimen'] ?? '').trim() != '') {
               $("#artRegimen").val(String(patientArray['current_regimen'] ?? '').trim());
               $('#artRegimen').trigger('change');
               // The change asks for the start date of the regimen, also while the treatment section is hidden
               showArtSection($("#isPatientInitiatedOnArt").val());
          }

     }
</script>