<?php

use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);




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
     if (!empty($vlQueryInfo['remote_sample']) && $vlQueryInfo['remote_sample'] == 'yes') {
          $sampleCode = 'remote_sample_code';
     } else {
          $sampleCode = 'sample_code';
     }
} else {
     $sampleCode = 'sample_code';
}

$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $vlQueryInfo['facility_id'], '-- Select --');

//facility details
if (isset($vlQueryInfo['facility_id']) && $vlQueryInfo['facility_id'] > 0) {
     $facilityQuery = "SELECT * FROM facility_details WHERE facility_id= ? AND status='active'";
     $facilityResult = $db->rawQuery($facilityQuery, [$vlQueryInfo['facility_id']]);
}

$facilityCode = $facilityResult[0]['facility_code'] ?? '';
$facilityMobileNumbers = $facilityResult[0]['facility_mobile_numbers'] ?? '';
$contactPerson = $facilityResult[0]['contact_person'] ?? '';
$facilityEmails = $facilityResult[0]['facility_emails'] ?? '';
$facilityState = $facilityResult[0]['facility_state'] ?? '';
$facilityDistrict = $facilityResult[0]['facility_district'] ?? '';

$user = '';
if ($contactPerson != '') {
     $contactUser = $usersService->getUserByID($contactPerson);
     if (!empty($contactUser)) {
          $user = $contactUser['user_name'];
     }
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


// Result-change history table (tolerant of canonical JSON array + every legacy shape).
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

     #sampleCode {
          background-color: #fff;
     }
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
     <!-- Content Header (Page header) -->
     <section class="content-header">
          <h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("VIRAL LOAD LABORATORY REQUEST FORM"); ?> </h1>
          <ol class="breadcrumb">
               <li><a href="/dashboard/index.php"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
               <li class="active"><?= _htmlTranslate("Edit HIV VL Test Request"); ?></li>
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
                    <form class="form-inline" method="post" name="vlRequestFormRwd" id="vlRequestFormRwd" autocomplete="off" action="edit-vl-request-helper.php">
                         <div class="box-body">
                              <div class="box box-primary">
                                   <div class="box-header with-border">
                                        <h3 class="box-title">Clinic Information: (To be filled by requesting Clinician/Nurse)</h3>
                                   </div>
                                   <div class="">

                                        <div class="box-body">
                                             <div class="row">
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="">
                                                            <?php if ($general->isSTSInstance()) { ?>
                                                                 <label for="sampleCode">Sample ID </label><br>
                                                                 <span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;"><?php echo $vlQueryInfo[$sampleCode]; ?></span>
                                                                 <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" value="<?= _escapeRequestValue($vlQueryInfo[$sampleCode]); ?>" />
                                                            <?php } else { ?>
                                                                 <label for="sampleCode">Sample ID <span class="mandatory">*</span></label>
                                                                 <input type="text" class="form-control isRequired <?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" <?php echo $maxLength; ?> placeholder="<?= _htmlTranslate("Enter Sample ID"); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" value="<?= _escapeRequestValue($vlQueryInfo[$sampleCode]); ?>" style="width:100%;" readonly="readonly" onchange="checkSampleNameValidation('form_vl','<?= _jsStringEscape($sampleCode); ?>',this.id,'<?= _jsStringEscape("vl_sample_id##" . $vlQueryInfo["vl_sample_id"]); ?>','<?= _jsTranslate("This sample ID already exists. Enter a different sample ID."); ?>',null)" />
                                                                 <input type="hidden" name="sampleCodeCol" value="<?= _escapeRequestValue($vlQueryInfo['sample_code']); ?>" />
                                                            <?php } ?>
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="">
                                                            <label for="sampleReordered">
                                                                 <input type="checkbox" class="" id="sampleReordered" name="sampleReordered" value="yes" <?php echo (trim((string) $vlQueryInfo['sample_reordered']) === 'yes') ? 'checked="checked"' : '' ?> title="<?= _htmlTranslate("Select whether this is a reordered sample"); ?>"> <?= _translate("Sample Reordered"); ?>
                                                            </label>
                                                       </div>
                                                  </div>


                                             </div>
                                             <div class="row">
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="">
                                                            <label for="province">Province <span class="mandatory">*</span></label>
                                                            <select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate("Select a province"); ?>" style="width:100%;" onchange="getProvinceDistricts(this);">
                                                                 <?= $province; ?>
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
                                                            <label for="facilityId">Clinic/Health Center <span class="mandatory">*</span></label>
                                                            <select class="form-control isRequired" id="facilityId" name="facilityId" title="<?= _htmlTranslate("Select clinic/health center name"); ?>" style="width:100%;" onchange="fillFacilityDetails(this);">
                                                                 <?= $facility; ?>
                                                            </select>
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="facilityCode">Clinic/Health Center Code </label>
                                                            <input type="text" class="form-control" style="width:100%;" name="facilityCode" id="facilityCode" placeholder="<?= _htmlTranslate("Clinic/Health Center Code"); ?>" title="<?= _htmlTranslate("Enter clinic/health center code"); ?>" value="<?= _escapeRequestValue($facilityResult[0]['facility_code']); ?>">
                                                       </div>
                                                  </div>
                                             </div>
                                             <div class="row facilityDetails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '' || trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '' || trim((string) $facilityResult[0]['contact_person']) !== '') ? '' : 'none'; ?>;">
                                                  <div class="col-xs-2 col-md-2 femails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Email(s)</strong></div>
                                                  <div class="col-xs-2 col-md-2 femails facilityEmails" style="display:<?php echo (trim((string) $facilityResult[0]['facility_emails']) !== '') ? '' : 'none'; ?>;"><?php echo $facilityResult[0]['facility_emails']; ?></div>
                                                  <div class="col-xs-2 col-md-2 fmobileNumbers" style="display:<?php echo (trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Mobile No.(s)</strong></div>
                                                  <div class="col-xs-2 col-md-2 fmobileNumbers facilityMobileNumbers" style="display:<?php echo (trim((string) $facilityResult[0]['facility_mobile_numbers']) !== '') ? '' : 'none'; ?>;"><?php echo $facilityResult[0]['facility_mobile_numbers']; ?></div>
                                                  <div class="col-xs-2 col-md-2 fContactPerson" style="display:<?php echo (trim((string) $facilityResult[0]['contact_person']) !== '') ? '' : 'none'; ?>;"><strong>Clinic Contact Person -</strong></div>
                                                  <div class="col-xs-2 col-md-2 fContactPerson facilityContactPerson" style="display:<?php echo (trim((string) $user) !== '') ? '' : 'none'; ?>;"><?php echo ($user); ?></div>
                                             </div>
                                             <div class="row">
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="">
                                                            <label for="labId">VL Testing Hub <span class="mandatory">*</span></label>
                                                            <select name="labId" id="labId" class="form-control isRequired" title="<?= _htmlTranslate("Select a VL testing hub"); ?>">
                                                                 <?= $general->generateSelectOptions($testingLabs, $vlQueryInfo['lab_id'], '-- Select --'); ?>
                                                            </select>
                                                       </div>
                                                  </div>
                                             </div>
                                        </div>
                                   </div>
                                   <div class="box box-primary">
                                        <div class="box-header with-border">
                                             <h3 class="box-title">Patient Information</h3>
                                        </div>
                                        <div class="box-body">
                                             <div class="row">
                                                  <div class="col-md-12 encryptPIIContainer">
                                                       <label class="col-lg-5 control-label" for="encryptPII"><?= _translate('Patient is from Defence Forces (Patient Name and Patient ID will not be synced between LIS and STS)'); ?> <span class="mandatory">*</span></label>
                                                       <div class="col-lg-5">
                                                            <select name="encryptPII" id="encryptPII" class="form-control" title="<?= _htmlTranslate('Encrypt Patient Identifying Information'); ?>">
                                                                 <option value=""><?= _translate('--Select--'); ?></option>
                                                                 <option value="no" <?php echo ($vlQueryInfo['is_encrypted'] == "no") ? "selected='selected'" : ""; ?>><?= _translate('No'); ?></option>
                                                                 <option value="yes" <?php echo ($vlQueryInfo['is_encrypted'] == "yes") ? "selected='selected'" : ""; ?>><?= _translate('Yes'); ?></option>
                                                            </select>
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="artNo">ART (TRACNET) No. <span class="mandatory">*</span></label>
                                                            <input type="text" name="artNo" id="artNo" class="form-control isRequired patientId" placeholder="<?= _htmlTranslate("Enter ART Number"); ?>" title="Enter art number" value="<?= _escapeRequestValue($vlQueryInfo['patient_art_no']); ?>" />
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="dob">Date of Birth <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                            <input type="text" name="dob" id="dob" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" placeholder="<?= _htmlTranslate("Enter DOB"); ?>" title="Enter dob" value="<?= _escapeRequestValue($vlQueryInfo['patient_dob']); ?>" onchange="getAge();checkARTInitiationDate();" />
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="ageInYears">If DOB unknown, Age in Years </label>
                                                            <input type="text" name="ageInYears" id="ageInYears" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Year"); ?>" title="Enter age in years" value="<?= _escapeRequestValue($vlQueryInfo['patient_age_in_years']); ?>" />
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="ageInMonths">If Age
                                                                 < 1, Age in Months </label> <input type="text" name="ageInMonths" id="ageInMonths" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Month"); ?>" title="Enter age in months" value="<?= _escapeRequestValue($vlQueryInfo['patient_age_in_months']); ?>" />
                                                       </div>
                                                  </div>
                                             </div>
                                             <div class="row">
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="patientFirstName">Patient Name / Code </label>
                                                            <input type="text" name="patientFirstName" id="patientFirstName" class="form-control" placeholder="<?= _htmlTranslate("Enter Patient Name"); ?>" title="Enter patient name" value="<?= _escapeRequestValue($patientFirstName); ?>" />
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="gender"><?= _translate("Sex"); ?> <span class="mandatory">*</span></label><br>
                                                            <label class="radio-inline" style="margin-left:0px;">
                                                                 <input type="radio" class="isRequired" id="genderMale" name="gender" value="male" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'male') ? "checked='checked'" : "" ?>> Male
                                                            </label>&nbsp;&nbsp;
                                                            <label class="radio-inline" style="margin-left:0px;">
                                                                 <input type="radio" id="genderFemale" name="gender" value="female" title="<?= _htmlTranslate("Select sex"); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "checked='checked'" : "" ?>> Female
                                                            </label>
                                                            <!--<label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" id="genderNotRecorded" name="gender" value="not_recorded" title="<?= _htmlTranslate("Select sex"); ?>" < ?php echo ($vlQueryInfo['patient_gender']=='not_recorded')?"checked='checked'":""?>>Not Recorded
                                                       </label>-->
                                                       </div>
                                                  </div>
                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="patientPhoneNumber">Phone Number</label>
                                                            <input type="text" name="patientPhoneNumber" id="patientPhoneNumber" class="form-control phone-number" maxlength="15" placeholder="<?= _htmlTranslate("Enter Phone Number"); ?>" title="Enter phone number" value="<?= _escapeRequestValue($vlQueryInfo['patient_mobile_number']); ?>" />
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
                                                                 <input type="text" class="form-control isRequired dateTime" style="width:100%;" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>" title="<?= _htmlTranslate("Select sample collection date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_collection_date']); ?>" onchange="checkSampleTestingDate(); checkCollectionDate(this.value);">
                                                                 <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                                            </div>
                                                       </div>
                                                       <div class="col-xs-3 col-md-3">
                                                            <div class="form-group">
                                                                 <label for="specimenType">Sample Type <span class="mandatory">*</span></label>
                                                                 <select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate("Select a sample type"); ?>">
                                                                      <option value=""> -- Select -- </option>
                                                                      <?php foreach ($sResult as $name) { ?>
                                                                           <option value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($vlQueryInfo['specimen_type'] == $name['sample_id']) ? "selected='selected'" : "" ?>><?= $name['sample_name']; ?></option>
                                                                      <?php } ?>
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
                                                                      <label for="">Date of Treatment Initiation</label>
                                                                      <input type="text" class="form-control date" name="dateOfArtInitiation" id="dateOfArtInitiation" placeholder="<?= _htmlTranslate("Treatment start date"); ?>" title="Date of treatment initiation" value="<?= _escapeRequestValue($vlQueryInfo['treatment_initiated_date']); ?>" style="width:100%;" onchange="checkARTInitiationDate();">
                                                                 </div>
                                                            </div>
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for="artRegimen">Current Regimen <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <select class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="artRegimen" name="artRegimen" title="<?= _htmlTranslate("Select an ART regimen"); ?>" style="width:100%;" onchange="checkARTRegimenValue();">
                                                                           <option value="">-- Select --</option>
                                                                           <?php foreach ($artRegimenResult as $heading) { ?>
                                                                                <optgroup label="<?= $heading['headings']; ?>">
                                                                                     <?php
                                                                                     foreach ($aResult as $regimen) {
                                                                                          if ($heading['headings'] == $regimen['headings']) { ?>
                                                                                               <option value="<?= _escapeRequestValue($regimen['art_code']); ?>" <?php echo ($vlQueryInfo['current_regimen'] == $regimen['art_code']) ? "selected='selected'" : "" ?>><?php echo $regimen['art_code']; ?></option>
                                                                                     <?php }
                                                                                     } ?>
                                                                                </optgroup>
                                                                           <?php }
                                                                           if ($general->isLISInstance() === false) { ?>
                                                                                <!-- <option value="other">Other</option> -->
                                                                           <?php } ?>
                                                                           <option value="not_reported" <?php echo ($vlQueryInfo['current_regimen'] == 'not_reported') ? "selected='selected'" : "" ?>>No Information Provided</option>
                                                                      </select>
                                                                      <input type="text" class="form-control newArtRegimen" name="newArtRegimen" id="newArtRegimen" placeholder="<?= _htmlTranslate("ART Regimen"); ?>" title="<?= _htmlTranslate("Enter the ART regimen"); ?>" style="width:100%;display:none;margin-top:2px;">
                                                                 </div>
                                                            </div>
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for="" class="curRegimenDate">Date of Initiation of Current Regimen<?php echo ($general->isSTSInstance() && $vlQueryInfo['current_regimen'] != 'not_reported') ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <input type="text" class="form-control date  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" style="width:100%;" name="regimenInitiatedOn" id="regimenInitiatedOn" placeholder="<?= _htmlTranslate("Current Regimen Initiated On"); ?>" title="<?= _htmlTranslate("Enter current regimen initiated on"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['date_of_initiation_of_current_regimen']); ?>">
                                                                 </div>
                                                            </div>
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for="arvAdherence">ARV Adherence <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <select name="arvAdherence" id="arvAdherence" class="form-control  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" title="<?= _htmlTranslate("Select the adherence percentage"); ?>">
                                                                           <option value=""> -- Select -- </option>
                                                                           <option value="good" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'good') ? "selected='selected'" : "" ?>>Good >= 95%</option>
                                                                           <option value="fair" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'fair') ? "selected='selected'" : "" ?>>Fair (85-94%)</option>
                                                                           <option value="poor" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'poor') ? "selected='selected'" : "" ?>>Poor < 85%</option>
                                                                           <option value="not_reported" <?php echo ($vlQueryInfo['arv_adherance_percentage'] == 'not_reported') ? "selected='selected'" : "" ?>>No Information Provided</option>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row femaleSection" style="display:<?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "" : "none" ?>" ;>
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for="patientPregnant">Is Patient Pregnant? <span class="mandatory">*</span></label><br>
                                                                      <label class="radio-inline">
                                                                           <input type="radio" class="<?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "isRequired" : ""; ?>" id="pregYes" name="patientPregnant" value="yes" title="<?= _htmlTranslate("Select whether the patient is pregnant"); ?>" <?php echo ($vlQueryInfo['is_patient_pregnant'] == 'yes') ? "checked='checked'" : "" ?>> Yes
                                                                      </label>
                                                                      <label class="radio-inline">
                                                                           <input type="radio" class="" id="pregNo" name="patientPregnant" value="no" <?php echo ($vlQueryInfo['is_patient_pregnant'] == 'no') ? "checked='checked'" : "" ?>> No
                                                                      </label>
                                                                 </div>
                                                            </div>
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for="breastfeeding">Is Patient Breastfeeding? <span class="mandatory">*</span></label><br>
                                                                      <label class="radio-inline">
                                                                           <input type="radio" class="<?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "isRequired" : ""; ?>" id="breastfeedingYes" name="breastfeeding" value="yes" title="<?= _htmlTranslate("Select whether the patient is breastfeeding"); ?>" <?php echo ($vlQueryInfo['is_patient_breastfeeding'] == 'yes') ? "checked='checked'" : "" ?>> Yes
                                                                      </label>
                                                                      <label class="radio-inline">
                                                                           <input type="radio" class="" id="breastfeedingNo" name="breastfeeding" value="no" <?php echo ($vlQueryInfo['is_patient_breastfeeding'] == 'no') ? "checked='checked'" : "" ?>> No
                                                                      </label>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <div class="box box-primary">
                                                       <div class="box-header with-border">
                                                            <h3 class="box-title">Indication for Viral Load Testing <span class="mandatory">*</span></h3><small> (Please tick one):(To be completed by clinician)</small>
                                                       </div>
                                                       <div class="box-body">
                                                            <div class="row">
                                                                 <div class="col-md-6">
                                                                      <div class="form-group">
                                                                           <div class="col-lg-12">
                                                                                <label class="radio-inline">
                                                                                     <?php
                                                                                     $vlTestReasonResultRow = \App\Registries\ContainerRegistry::get(\App\Repositories\Reference\ReferenceDataRepository::class)
                                                                                          ->findByIdOrName('test-reason', 'vl', trim((string) $vlQueryInfo['reason_for_vl_testing']));
                                                                                     $checked = '';
                                                                                     $display = '';
                                                                                     $vlValue = '';
                                                                                     if (trim((string) $vlQueryInfo['reason_for_vl_testing']) === 'routine' || isset($vlTestReasonResultRow[0]['test_reason_id']) && $vlTestReasonResultRow[0]['test_reason_name'] == 'routine') {
                                                                                          $checked = 'checked="checked"';
                                                                                          $display = 'block';
                                                                                          if ($vlQueryInfo['last_vl_result_routine'] != null && trim((string) $vlQueryInfo['last_vl_result_routine']) !== '' && trim((string) $vlQueryInfo['last_vl_result_routine']) !== '<20' && trim((string) $vlQueryInfo['last_vl_result_routine']) !== 'tnd') {
                                                                                               $vlValue = $vlQueryInfo['last_vl_result_routine'];
                                                                                          }
                                                                                     } else {
                                                                                          $checked = '';
                                                                                          $display = 'none';
                                                                                     }
                                                                                     ?>
                                                                                     <input type="radio" class="isRequired" id="rmTesting" name="reasonForVLTesting" value="routine" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" <?php echo $checked; ?> onclick="showTesting('rmTesting');">
                                                                                     <strong>Routine Monitoring</strong>
                                                                                </label>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <div class="row rmTesting hideTestData well" style="display:<?php echo $display; ?>;">
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label">Last VL date if available</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control date viralTestData" id="rmTestingLastVLDate" name="rmTestingLastVLDate" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_routine']) !== '' && $vlQueryInfo['last_vl_date_routine'] != null && $vlQueryInfo['last_vl_date_routine'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_routine']) : ''; ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6">
                                                                      <label for="rmTestingVlValue" class="col-lg-3 control-label">Result Value</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control forceNumeric viralTestData" id="rmTestingVlValue" name="rmTestingVlValue" placeholder="<?= _htmlTranslate("Enter VL Result"); ?>" title="<?= _htmlTranslate("Enter VL Result"); ?>" <?php echo (($vlQueryInfo['last_vl_result_routine'] == null || trim((string) $vlQueryInfo['last_vl_result_routine']) === '') || trim((string) $vlValue) !== '') ? '' : 'readonly="readonly"'; ?> value="<?= _escapeRequestValue($vlValue); ?>" />
                                                                           (copies/mL)<br>
                                                                           <input type="checkbox" id="rmTestingVlCheckValuelt20" name="rmTestingVlValue" <?php echo ($vlQueryInfo['last_vl_result_routine'] == '<20') ? 'checked="checked"' : ''; ?> value="<20" <?php echo (($vlQueryInfo['last_vl_result_routine'] == null || trim((string) $vlQueryInfo['last_vl_result_routine']) === '') || trim((string) $vlQueryInfo['last_vl_result_routine']) === '<20') ? '' : 'disabled="disabled"'; ?> title="<?= _htmlTranslate("Select the VL result"); ?>">
                                                                           < 20<br>
                                                                                <input type="checkbox" id="rmTestingVlCheckValueTnd" name="rmTestingVlValue" <?php echo ($vlQueryInfo['last_vl_result_routine'] == 'tnd') ? 'checked="checked"' : ''; ?> value="tnd" <?php echo (($vlQueryInfo['last_vl_result_routine'] == null || trim((string) $vlQueryInfo['last_vl_result_routine']) === '') || trim((string) $vlQueryInfo['last_vl_result_routine']) === 'tnd') ? '' : 'disabled="disabled"'; ?> title="<?= _htmlTranslate("Select the VL result"); ?>"> Target Not Detected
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
                                                                                     $vlValue = '';
                                                                                     if (trim((string) $vlQueryInfo['reason_for_vl_testing']) === 'suspect' || isset($vlTestReasonResultRow[0]['test_reason_id']) && $vlTestReasonResultRow[0]['test_reason_name'] == 'suspect') {
                                                                                          $checked = 'checked="checked"';
                                                                                          $display = 'block';
                                                                                          if ($vlQueryInfo['last_vl_result_failure'] != null && trim((string) $vlQueryInfo['last_vl_result_failure']) !== '' && trim((string) $vlQueryInfo['last_vl_result_failure']) !== '<20' && trim((string) $vlQueryInfo['last_vl_result_failure']) !== 'tnd') {
                                                                                               $vlValue = $vlQueryInfo['last_vl_result_failure'];
                                                                                          }
                                                                                     } else {
                                                                                          $checked = '';
                                                                                          $display = 'none';
                                                                                     }
                                                                                     ?>
                                                                                     <input type="radio" id="suspendTreatment" name="reasonForVLTesting" value="suspect" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" <?php echo $checked; ?> onclick="showTesting('suspendTreatment');">
                                                                                     <strong>Suspect Treatment Failure</strong>
                                                                                </label>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <div class="row suspendTreatment hideTestData well" style="display: <?php echo $display; ?>;">
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label">Last VL date if available</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control date viralTestData" id="suspendTreatmentLastVLDate" name="suspendTreatmentLastVLDate" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_failure']) !== '' && $vlQueryInfo['last_vl_date_failure'] != null && $vlQueryInfo['last_vl_date_failure'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_failure']) : ''; ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6">
                                                                      <label for="suspendTreatmentVlValue" class="col-lg-3 control-label">Result Value</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control forceNumeric viralTestData" id="suspendTreatmentVlValue" name="suspendTreatmentVlValue" placeholder="<?= _htmlTranslate("Enter VL Result"); ?>" title="<?= _htmlTranslate("Enter VL Result"); ?>" <?php echo (($vlQueryInfo['last_vl_result_failure'] == null || trim((string) $vlQueryInfo['last_vl_result_failure']) === '') || trim((string) $vlValue) !== '') ? '' : 'readonly="readonly"'; ?> value="<?= _escapeRequestValue($vlValue); ?>" />
                                                                           (copies/mL)<br>
                                                                           <input type="checkbox" id="suspendTreatmentVlCheckValuelt20" name="suspendTreatmentVlValue" <?php echo ($vlQueryInfo['last_vl_result_failure'] == '<20') ? 'checked="checked"' : ''; ?> value="<20" <?php echo (($vlQueryInfo['last_vl_result_failure'] == null || trim((string) $vlQueryInfo['last_vl_result_failure']) === '') || trim((string) $vlQueryInfo['last_vl_result_failure']) === '<20') ? '' : 'disabled="disabled"'; ?> title="<?= _htmlTranslate("Select the VL result"); ?>">
                                                                           < 20<br>
                                                                                <input type="checkbox" id="suspendTreatmentVlCheckValueTnd" name="suspendTreatmentVlValue" <?php echo ($vlQueryInfo['last_vl_result_failure'] == 'tnd') ? 'checked="checked"' : ''; ?> value="tnd" <?php echo (($vlQueryInfo['last_vl_result_failure'] == null || trim((string) $vlQueryInfo['last_vl_result_failure']) === '') || trim((string) $vlQueryInfo['last_vl_result_failure']) === 'tnd') ? '' : 'disabled="disabled"'; ?> title="<?= _htmlTranslate("Select the VL result"); ?>"> Target Not Detected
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
                                                                                     $vlValue = '';
                                                                                     if (trim((string) $vlQueryInfo['reason_for_vl_testing']) === 'failure' || isset($vlTestReasonResultRow[0]['test_reason_id']) && $vlTestReasonResultRow[0]['test_reason_name'] == 'failure') {
                                                                                          $checked = 'checked="checked"';
                                                                                          $display = 'block';
                                                                                          if ($vlQueryInfo['last_vl_result_failure_ac'] != null && trim((string) $vlQueryInfo['last_vl_result_failure_ac']) !== '' && trim((string) $vlQueryInfo['last_vl_result_failure_ac']) !== '<20' && trim((string) $vlQueryInfo['last_vl_result_failure_ac']) !== 'tnd') {
                                                                                               $vlValue = $vlQueryInfo['last_vl_result_failure_ac'];
                                                                                          }
                                                                                     } else {
                                                                                          $checked = '';
                                                                                          $display = 'none';
                                                                                     }
                                                                                     ?>
                                                                                     <input type="radio" id="repeatTesting" name="reasonForVLTesting" value="failure" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" <?php echo $checked; ?> onclick="showTesting('repeatTesting');">
                                                                                     <strong>Control VL test after adherence counselling addressing suspected treatment failure </strong>
                                                                                </label>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <div class="row repeatTesting hideTestData well" style="display: <?php echo $display; ?>;">
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label">Last VL date if available</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control date viralTestData" id="repeatTestingLastVLDate" name="repeatTestingLastVLDate" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_failure_ac']) !== '' && $vlQueryInfo['last_vl_date_failure_ac'] != null && $vlQueryInfo['last_vl_date_failure_ac'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_failure_ac']) : ''; ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6">
                                                                      <label for="repeatTestingVlValue" class="col-lg-3 control-label">Result Value</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control forceNumeric viralTestData" id="repeatTestingVlValue" name="repeatTestingVlValue" placeholder="<?= _htmlTranslate("Enter VL Result"); ?>" title="<?= _htmlTranslate("Enter VL Result"); ?>" <?php echo (($vlQueryInfo['last_vl_result_failure_ac'] == null || trim((string) $vlQueryInfo['last_vl_result_failure_ac']) === '') || trim((string) $vlValue) !== '') ? '' : 'readonly="readonly"'; ?> value="<?= _escapeRequestValue($vlValue); ?>" />
                                                                           (copies/mL)<br>
                                                                           <input type="checkbox" id="repeatTestingVlCheckValuelt20" name="repeatTestingVlValue" <?php echo ($vlQueryInfo['last_vl_result_failure_ac'] == '<20') ? 'checked="checked"' : ''; ?> value="<20" <?php echo (($vlQueryInfo['last_vl_result_failure_ac'] == null || trim((string) $vlQueryInfo['last_vl_result_failure_ac']) === '') || trim((string) $vlQueryInfo['last_vl_result_failure_ac']) === '<20') ? '' : 'disabled="disabled"'; ?> title="<?= _htmlTranslate("Select the VL result"); ?>">
                                                                           < 20<br>
                                                                                <input type="checkbox" id="repeatTestingVlCheckValueTnd" name="repeatTestingVlValue" <?php echo ($vlQueryInfo['last_vl_result_failure_ac'] == 'tnd') ? 'checked="checked"' : ''; ?> value="tnd" <?php echo (($vlQueryInfo['last_vl_result_failure_ac'] == null || trim((string) $vlQueryInfo['last_vl_result_failure_ac']) === '') || trim((string) $vlQueryInfo['last_vl_result_failure_ac']) === 'tnd') ? '' : 'disabled="disabled"'; ?> title="<?= _htmlTranslate("Select the VL result"); ?>"> Target Not Detected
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
                                                                                     $vlValue = '';
                                                                                     if (trim((string) $vlQueryInfo['reason_for_vl_testing']) === 'recency' || isset($vlTestReasonResultRow[0]['test_reason_id']) && $vlTestReasonResultRow[0]['test_reason_name'] == 'recency') {
                                                                                          $checked = 'checked="checked"';
                                                                                          $display = 'block';
                                                                                          if ($vlQueryInfo['last_vl_result_recency'] != null && trim((string) $vlQueryInfo['last_vl_result_recency']) !== '' && trim((string) $vlQueryInfo['last_vl_result_recency']) !== '<20' && trim((string) $vlQueryInfo['last_vl_result_recency']) !== 'tnd') {
                                                                                               $vlValue = $vlQueryInfo['last_vl_result_recency'];
                                                                                          }
                                                                                     } else {
                                                                                          $checked = '';
                                                                                          $display = 'none';
                                                                                     }
                                                                                     ?>
                                                                                     <input type="radio" class="" id="confirmRecencyTesting" name="reasonForVLTesting" value="recency" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" <?php echo $checked; ?> onclick="showTesting('confirmRecencyTesting');">
                                                                                     <strong> Confirmation Test for Recency </strong>
                                                                                </label>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <!-- <div class="row confirmRecencyTesting hideTestData well" style="display: <?php echo $display; ?>;">
                                                            <div class="col-md-6">
                                                                 <label class="col-lg-5 control-label">Date of Last VL Test</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control date viralTestData" id="confirmRecencyTestingLastVLDate" name="confirmRecencyTestingLastVLDate" value="<?php echo (trim((string) $vlQueryInfo['last_vl_date_recency']) !== '' && $vlQueryInfo['last_vl_date_recency'] != null && $vlQueryInfo['last_vl_date_recency'] != '0000-00-00') ? DateUtility::humanReadableDateFormat($vlQueryInfo['last_vl_date_recency']) : ''; ?>" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-6">
                                                                 <label for="confirmRecencyTestingVlValue" class="col-lg-3 control-label">VL Result</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control forceNumeric viralTestData" id="confirmRecencyTestingVlValue" name="confirmRecencyTestingVlValue" placeholder="<?= _htmlTranslate("Enter VL Result"); ?>" title="<?= _htmlTranslate("Enter VL Result"); ?>" <?php echo (($vlQueryInfo['last_vl_result_recency'] == null || trim((string) $vlQueryInfo['last_vl_result_recency']) === '') || trim((string) $vlValue) !== '') ? '' : 'readonly="readonly"'; ?> value="<?= _escapeRequestValue($vlValue); ?>" />
                                                                      (copies/mL)<br>
                                                                      <input type="checkbox" id="confirmRecencyTestingVlCheckValuelt20" name="confirmRecencyTestingVlValue" <?php echo ($vlQueryInfo['last_vl_result_recency'] == '<20') ? 'checked="checked"' : ''; ?> value="<20" title="<?= _htmlTranslate("Select the VL result"); ?>">
                                                                      < 20<br>
                                                                           <input type="checkbox" id="confirmRecencyTestingVlCheckValueTnd" name="confirmRecencyTestingVlValue" <?php echo ($vlQueryInfo['last_vl_result_recency'] == 'tnd') ? 'checked="checked"' : ''; ?> value="tnd" title="<?= _htmlTranslate("Select the VL result"); ?>"> Target Not Detected
                                                                 </div>
                                                            </div>
                                                       </div> -->

                                                            <?php if (isset(SYSTEM_CONFIG['recency']['vlsync']) && SYSTEM_CONFIG['recency']['vlsync']) { ?>
                                                                 <div class="row">
                                                                      <div class="col-md-6">
                                                                           <div class="form-group">
                                                                                <div class="col-lg-12">
                                                                                     <label class="radio-inline">
                                                                                          <input type="radio" class="" id="recencyTest" name="reasonForVLTesting" value="recency" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" <?php echo trim((string) $vlQueryInfo['reason_for_vl_testing']) === '9999' ? "checked='checked'" : ""; ?> onclick="showTesting('recency')">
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
                                                                      <label for="reqClinician" class="col-lg-5 control-label">Request Clinician <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="reqClinician" name="reqClinician" placeholder="<?= _htmlTranslate("Requesting Clinician"); ?>" title="<?= _htmlTranslate("Enter request clinician"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['request_clinician_name']); ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-4">
                                                                      <label for="reqClinicianPhoneNumber" class="col-lg-5 control-label">Phone Number <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control phone-number  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="reqClinicianPhoneNumber" name="reqClinicianPhoneNumber" maxlength="15" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter request clinician phone number"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['request_clinician_phone_number']); ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <!--  <div class="col-md-4">
                                                                      <label class="col-lg-5 control-label" for="requestDate">Request Date <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control date  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="requestDate" name="requestDate" placeholder="<?= _htmlTranslate("Request Date"); ?>" title="<?= _htmlTranslate("Select request date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['test_requested_on']); ?>" />
                                                                      </div>
                                                                 </div>-->
                                                            </div>
                                                            <div class="row">
                                                                 <div class="col-md-4">
                                                                      <label for="vlFocalPerson" class="col-lg-5 control-label">Shipper Name<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="vlFocalPerson" name="vlFocalPerson" placeholder="<?= _htmlTranslate("VL Focal Person"); ?>" title="<?= _htmlTranslate("Enter the shipper's name"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['vl_focal_person']); ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-4">
                                                                      <label for="vlFocalPersonPhoneNumber" class="col-lg-5 control-label">VL Shipper Phone Number <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control phone-number  <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="vlFocalPersonPhoneNumber" name="vlFocalPersonPhoneNumber" maxlength="15" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter the VL shipper's phone number"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['vl_focal_person_phone_number']); ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <!-- <div class="col-md-4">
                                                                      <label class="col-lg-5 control-label" for="emailHf">Email for HF </label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control isEmail" id="emailHf" name="emailHf" placeholder="<?= _htmlTranslate("Email for HF"); ?>" title="<?= _htmlTranslate("Enter email for hf"); ?>" value="<?= _escapeRequestValue($facilityResult[0]['facility_emails']); ?>" />
                                                                      </div>
                                                                 </div>-->
                                                            </div>
                                                       </div>
                                                  </div>
                                                  <?php if (_isAllowed('/vl/results/update-vl-test-result.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                                                       <div class="box box-primary">
                                                            <div class="box-header with-border">
                                                                 <h3 class="box-title">Laboratory Information</h3>
                                                            </div>
                                                            <div class="box-body">
                                                                 <div class="row">
                                                                      <div class="col-md-4">
                                                                           <label for="testingPlatform" class="col-lg-5 control-label">VL Testing Platform </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="testingPlatform" id="testingPlatform" class="form-control labSection" title="<?= _htmlTranslate("Select VL Testing Platform"); ?>" <?php echo $labFieldDisabled; ?> onchange="hivDetectionChange();">
                                                                                     <option value="">-- Select --</option>
                                                                                     <?php foreach ($importResult as $mName) { ?>
                                                                                          <option value="<?= _escapeRequestValue($mName['machine_name'] . '##' . $mName['lower_limit'] . '##' . $mName['higher_limit'] . '##' . $mName['instrument_id']); ?>" <?php echo ($vlQueryInfo['vl_test_platform'] == $mName['machine_name']) ? 'selected="selected"' : ''; ?>><?php echo $mName['machine_name']; ?><?php echo (($mName['status'] ?? '') !== 'active') ? ' (' . _translate('Inactive') . ')' : ''; ?></option>
                                                                                     <?php } ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="sampleReceivedDate">Date Sample Received at Testing Lab</label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control labSection dateTime" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Sample Received Date"); ?>" title="<?= _htmlTranslate("Select sample received date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_received_at_lab_datetime']); ?>" <?php echo $labFieldDisabled; ?> />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="sampleTestingDateAtLab">Sample Testing Date </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control labSection dateTime" id="sampleTestingDateAtLab" name="sampleTestingDateAtLab" placeholder="<?= _htmlTranslate("Sample Testing Date"); ?>" title="<?= _htmlTranslate("Select sample testing date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_tested_datetime']); ?>" <?php echo $labFieldDisabled; ?> onchange="checkSampleTestingDate();" />
                                                                           </div>
                                                                      </div>
                                                                      <br>

                                                                 </div>
                                                                 <div class="row">

                                                                      <div class="col-md-4 rejectionReason" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? '' : 'none'; ?>;">
                                                                           <label class="col-lg-5 control-label" for="rejectionReason">Rejection Reason <span class="mandatory">*</span></label>
                                                                           <div class="col-lg-7">
                                                                                <select name="rejectionReason" id="rejectionReason" class="form-control labSection" title="<?= _htmlTranslate("Select a rejection reason"); ?>" <?php echo $labFieldDisabled; ?> onchange="checkRejectionReason();">
                                                                                     <option value="">-- Select --</option>
                                                                                     <?php foreach ($rejectionTypeResult as $type) { ?>
                                                                                          <optgroup label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                                                               <?php
                                                                                               foreach ($rejectionResult as $reject) {
                                                                                                    if ($type['rejection_type'] == $reject['rejection_type']) { ?>
                                                                                                         <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($vlQueryInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>><?= $reject['rejection_reason_name']; ?></option>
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
                                                                      <div class="col-md-4 vlResult" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'none' : 'block'; ?>;">
                                                                           <label class="col-lg-5 control-label" for="vlResult">Viral Load Result (copies/mL) </label>
                                                                           <div class="col-lg-7 resultInputContainer">
                                                                                <input list="possibleVlResults" autocomplete="off" class="form-control result-fields labSection" id="vlResult" data-has-saved-result="<?= trim((string) ($vlQueryInfo['result'] ?? '')) !== '' ? 'yes' : 'no'; ?>" name="vlResult" placeholder="<?= _htmlTranslate("Select or Type VL Result"); ?>" title="<?= _htmlTranslate("Enter viral load result"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result']); ?>" onchange="calculateLogValue(this)">
                                                                                <datalist id="possibleVlResults">

                                                                                </datalist>
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4 vlResult" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'none' : 'block'; ?>;">
                                                                           <label class="col-lg-5 control-label" for="vlLog">Viral Load Log </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control labSection" id="vlLog" name="vlLog" placeholder="<?= _htmlTranslate("Viral Load Log"); ?>" title="<?= _htmlTranslate("Enter viral load log"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result_value_log']); ?>" <?php echo ($vlQueryInfo['result'] == 'Target Not Detected' || $vlQueryInfo['result'] == 'Below Detection Level') ? 'readonly="readonly"' : $labFieldDisabled; ?> style="width:100%;" onchange="calculateLogValue(this);" />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="isSampleRejected">Is Sample Rejected? </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="isSampleRejected" id="isSampleRejected" class="form-control" title="<?= _htmlTranslate("Select whether the sample is rejected"); ?>">
                                                                                     <option value="">-- Select --</option>
                                                                                     <option value="yes" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'selected="selected"' : ''; ?>>Yes</option>
                                                                                     <option value="no" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'no') ? 'selected="selected"' : ''; ?>>No</option>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row">


                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="reviewedOn">Reviewed On </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" value="<?= _escapeRequestValue($vlQueryInfo['result_reviewed_datetime']); ?>" name="reviewedOn" id="reviewedOn" class="dateTime form-control" placeholder="<?= _htmlTranslate("Reviewed on"); ?>" title="<?= _htmlTranslate("Enter the Reviewed on"); ?>" />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="reviewedBy">Reviewed By </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control" title="<?= _htmlTranslate("Select reviewed by"); ?>" style="width: 100%;">
                                                                                     <?= $general->generateSelectOptions($userInfo, $vlQueryInfo['result_reviewed_by'], '-- Select --'); ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="approvedOnDateTime">Approved On </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" name="approvedOnDateTime" id="approvedOnDateTime" class="dateTime form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result_approved_datetime']); ?>" title="<?= _htmlTranslate("Enter the approval date"); ?>" />
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row">

                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="approvedBy">Approved By </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="approvedBy" id="approvedBy" class="form-control labSection" title="<?= _htmlTranslate("Select approved by"); ?>" <?php echo $labFieldDisabled; ?>>
                                                                                     <option value="">-- Select --</option>
                                                                                     <?php foreach ($userInfo as $userId => $userName) { ?>
                                                                                          <option value="<?= htmlspecialchars((string) $userId); ?>" <?php echo ($vlQueryInfo['result_approved_by'] == $userId) ? "selected=selected" : ""; ?>><?= htmlspecialchars((string) $userName); ?></option>
                                                                                     <?php } ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="resultDispatchedOn">Date Results Dispatched </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control labSection dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate("Result Dispatched Date"); ?>" title="<?= _htmlTranslate("Select result dispatched date"); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result_dispatched_datetime']); ?>" <?php echo $labFieldDisabled; ?> />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-4">
                                                                           <label class="col-lg-5 control-label" for="labComments">Lab Tech. Comments </label>
                                                                           <div class="col-lg-7">
                                                                                <textarea class="form-control labSection" name="labComments" id="labComments" placeholder="<?= _htmlTranslate("Lab comments"); ?>" <?php echo $labFieldDisabled; ?>><?php echo trim((string) $vlQueryInfo['lab_tech_comments']); ?></textarea>
                                                                           </div>
                                                                      </div>
                                                                 </div>


                                                                 <div class="row">
                                                                      <div class="col-md-8 reasonForResultChanges" style="display:none;">
                                                                           <label class="col-lg-2 control-label" for="reasonForResultChanges">Reason For Changes in Result<span class="mandatory">*</span> </label>
                                                                           <div class="col-lg-10">
                                                                                <textarea class="form-control" name="reasonForResultChanges" id="reasonForResultChanges" placeholder="<?= _htmlTranslate("Enter Reason For Result Changes"); ?>" title="<?= _htmlTranslate("Enter reason for result changes"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;"></textarea>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                  <?php } ?>
                                             </div>
                                             <div class="box-footer">
                                                  <input type="hidden" name="revised" id="revised" value="no" />
                                                  <input type="hidden" name="vlSampleId" id="vlSampleId" value="<?= _escapeRequestValue($vlQueryInfo['vl_sample_id']); ?>" />
                                                  <input type="hidden" name="isRemoteSample" value="<?= _escapeRequestValue($vlQueryInfo['remote_sample']); ?>" />
                                                  <input type="hidden" name="reasonForResultChangesHistory" id="reasonForResultChangesHistory" value="<?= _escapeRequestValue($vlQueryInfo['reason_for_result_changes']); ?>" />
                                                  <input type="hidden" name="oldStatus" value="<?= _escapeRequestValue($vlQueryInfo['result_status']); ?>" />
                                                  <input type="hidden" name="countryFormId" id="countryFormId" value="<?= _escapeRequestValue($arr['vl_form']); ?>" />
                                                  <a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>&nbsp;
                                                  <a href="/vl/requests/vl-requests.php" class="btn btn-default"> <?= _htmlTranslate("Cancel"); ?></a>
                                             </div>
                    </form>
               </div>
     </section>
</div>
<script>
     provinceName = true;
     facilityName = true;
     $(document).ready(function() {
          checkCollectionDate('<?php echo _jsStringEscape($vlQueryInfo['sample_collection_date']); ?>');

          if ($(".specialResults:checked").length > 0) {
               $('#vlResult, #vlLog').val('');
               $('#vlResult,#vlLog').attr('readonly', true);
               $('#vlResult, #vlLog').removeClass('isRequired');
               $(".specialResults").attr('disabled', false);
               $(".specialResults").not($(".specialResults:checked")).attr('disabled', true);
               $('.specialResults').not($(".specialResults:checked")).prop('checked', false).removeAttr('checked');
          }
          if ($('#vlResult, #vlLog').val() != '') {
               $('.specialResults').prop('checked', false).removeAttr('checked');
               $(".specialResults").attr('disabled', true);
               $('#vlResult').addClass('isRequired');
          }
          $('#facilityId').select2({
               placeholder: "Select Clinic/Health Center"
          });
          $('#labId').select2({
               placeholder: "Select Lab Name"
          });
          $('#reviewedBy').select2({
               placeholder: "Select Reviewed By"
          });
          $('#approvedBy').select2({
               placeholder: "Select Approved By"
          });

          $('#artRegimen').select2({
               placeholder: "ART Code"
          });

          getfacilityProvinceDetails($("#facilityId").val());

          getAge();
          __clone = $("#vlRequestFormRwd .labSection").clone();
          reason = ($("#reasonForResultChanges").length) ? $("#reasonForResultChanges").val() : '';
          result = ($("#vlResult").length) ? $("#vlResult").val() : '';
          //logVal = ($("#vlLog").length)?$("#vlLog").val():'';

          $("#vlLog").on('keyup keypress blur change paste', function() {
               if ($(this).val() != '') {
                    if ($(this).val() != $(this).val().replace(/[^\d\.]/g, "")) {
                         $(this).val('');
                         alert('Please enter only numeric values for Viral Load Log Result')
                    }
               }
          });
          //hivDetectionChange();
          loadPossibleVlResults();
     });

     // Fill the result suggestions for the saved platform without hivDetectionChange()'s
     // side effects (it resets the rejection decision)
     function loadPossibleVlResults() {
          var text = $('#testingPlatform').val();
          if (!text) {
               return;
          }
          $.post("/vl/requests/get-vl-results.php", {
                    instrumentId: text.split("##")[3],
               },
               function(data) {
                    $("#possibleVlResults").html(data);
               });
     }

     // A disabled input is not submitted. Disable the result box only while it is empty and
     // never held a saved result, so a result cleared on purpose is still saved as cleared.
     function disableEmptyVlResult() {
          var vlResultBox = $("#vlResult");
          var isEmpty = (vlResultBox.val() || '').trim() === '';
          vlResultBox.attr("disabled", isEmpty && vlResultBox.attr("data-has-saved-result") !== "yes");
     }

     function hivDetectionChange() {

          var text = $('#testingPlatform').val();
          if (!text) {
               disableEmptyVlResult();
               return;
          }
          var str1 = text.split("##");
          var str = str1[0];

          $(".vlResult, .vlLog").show();
          $("#isSampleRejected").val("");
          //Get VL results by platform id
          var platformId = str1[3];
          $("#possibleVlResults").html('');
          $.post("/vl/requests/get-vl-results.php", {
                    instrumentId: platformId,
               },
               function(data) {
                    // alert(data);
                    $("#vlResult").attr("disabled", false);
                    if (data != "") {
                         $("#possibleVlResults").html(data);
                    }
               });

     }

     function showTesting(chosenClass) {
          $(".viralTestData").val('');
          $(".hideTestData").hide();
          $("." + chosenClass).show();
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
               $.post("/includes/site-information-dropdown-options.php", {
                         pName: pName,
                         testType: 'vl'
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
               //}

          } else if (pName == '') {
               provinceName = true;
               facilityName = true;
               $("#province").html("<?php echo _jsStringEscape($province); ?>");
               $("#district").html("<option value=''> -- Select -- </option>");
               $("#facilityId").html("<?php echo _jsStringEscape($facility); ?>");
               $("#facilityId").select2("val", "");
          }
          $.unblockUI();
     }

     function getFacilities(obj) {
          $.blockUI();
          var dName = $("#district").val();
          var cName = $("#facilityId").val();
          if (dName != '') {
               $.post("/includes/site-information-dropdown-options.php", {
                         dName: dName,
                         cliName: cName,
                         testType: 'vl'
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

     function getfacilityProvinceDetails(obj) {
          $.blockUI();
          //check facility name
          var cName = $("#facilityId").val();
          var pName = $("#province").val();
          if (cName != '' && provinceName && facilityName) {
               provinceName = false;
          }
          if (cName != '' && facilityName) {
               $.post("/includes/site-information-dropdown-options.php", {
                         cName: cName,
                         testType: 'vl'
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

     function fillFacilityDetails(obj) {
          getfacilityProvinceDetails(obj)
          $("#facilityCode").val($('#facilityId').find(':selected').data('code'));
          var femails = $('#facilityId').find(':selected').data('emails');
          var fmobilenos = $('#facilityId').find(':selected').data('mobile-nos');
          var fContactPerson = $('#facilityId').find(':selected').data('contact-person');
          if ($.trim(femails) != '' || $.trim(fmobilenos) != '' || fContactPerson != '') {
               $(".facilityDetails").show();
          } else {
               $(".facilityDetails").hide();
          }
          ($.trim(femails) != '') ? $(".femails").show(): $(".femails").hide();
          ($.trim(femails) != '') ? $(".facilityEmails").html(femails): $(".facilityEmails").html('');
          ($.trim(fmobilenos) != '') ? $(".fmobileNumbers").show(): $(".fmobileNumbers").hide();
          ($.trim(fmobilenos) != '') ? $(".facilityMobileNumbers").html(fmobilenos): $(".facilityMobileNumbers").html('');
          ($.trim(fContactPerson) != '') ? $(".fContactPerson").show(): $(".fContactPerson").hide();
          ($.trim(fContactPerson) != '') ? $(".facilityContactPerson").html(fContactPerson): $(".facilityContactPerson").html('');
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
               $('.vlResult').css('display', 'none');
               $('#rejectionReason').addClass('isRequired');
               $('#vlResult').removeClass('isRequired');
          } else {
               $('.vlResult').css('display', 'block');
               $('.rejectionReason').hide();
               $('#rejectionReason').removeClass('isRequired');
               // $('#vlResult').addClass('isRequired');
               // if any of the special results like tnd,bld are selected then remove isRequired from vlResult
               if ($('.specialResults:checkbox:checked').length) {
                    $('#vlResult').removeClass('isRequired');
               }
               $('#rejectionReason').val('');
          }

     });


     $('.specialResults').change(function() {
          if ($(this).is(':checked')) {
               $('#vlResult,#vlLog').attr('readonly', true);
               $('#vlResult').removeClass('isRequired');
               $(".specialResults").not(this).attr('disabled', true);
               $("#sampleTestingDateAtLab").addClass('isRequired');
          } else {
               $('#vlResult,#vlLog').attr('readonly', false);
               $(".specialResults").not(this).attr('disabled', false);
          }
     });

     $('#vlResult,#vlLog').on('keyup keypress blur change paste input', function(e) {
          if (this.value != '') {
               $(".specialResults").not(this).attr('disabled', true);
               $("#sampleTestingDateAtLab").addClass('isRequired');
          } else {
               $(".specialResults").not(this).attr('disabled', false);
               $("#sampleTestingDateAtLab").removeClass('isRequired');
          }
     });

     $('#rmTestingVlValue').on('input', function(e) {
          if (this.value != '') {
               $('#rmTestingVlCheckValuelt20').attr('disabled', true);
               $('#rmTestingVlCheckValueTnd').attr('disabled', true);
          } else {
               $('#rmTestingVlCheckValuelt20').attr('disabled', false);
               $('#rmTestingVlCheckValueTnd').attr('disabled', false);
          }
     });

     $('#rmTestingVlCheckValuelt20').change(function() {
          if ($('#rmTestingVlCheckValuelt20').is(':checked')) {
               $('#rmTestingVlValue').attr('readonly', true);
               $('#rmTestingVlCheckValueTnd').attr('disabled', true);
          } else {
               $('#rmTestingVlValue').attr('readonly', false);
               $('#rmTestingVlCheckValueTnd').attr('disabled', false);
          }
     });

     $('#rmTestingVlCheckValueTnd').change(function() {
          if ($('#rmTestingVlCheckValueTnd').is(':checked')) {
               $('#rmTestingVlValue').attr('readonly', true);
               $('#rmTestingVlCheckValuelt20').attr('disabled', true);
          } else {
               $('#rmTestingVlValue').attr('readonly', false);
               $('#rmTestingVlCheckValuelt20').attr('disabled', false);
          }
     });

     $('#repeatTestingVlValue').on('input', function(e) {
          if (this.value != '') {
               $('#repeatTestingVlCheckValuelt20').attr('disabled', true);
               $('#repeatTestingVlCheckValueTnd').attr('disabled', true);
          } else {
               $('#repeatTestingVlCheckValuelt20').attr('disabled', false);
               $('#repeatTestingVlCheckValueTnd').attr('disabled', false);
          }
     });

     $('#repeatTestingVlCheckValuelt20').change(function() {
          if ($('#repeatTestingVlCheckValuelt20').is(':checked')) {
               $('#repeatTestingVlValue').attr('readonly', true);
               $('#repeatTestingVlCheckValueTnd').attr('disabled', true);
          } else {
               $('#repeatTestingVlValue').attr('readonly', false);
               $('#repeatTestingVlCheckValueTnd').attr('disabled', false);
          }
     });

     $('#repeatTestingVlCheckValueTnd').change(function() {
          if ($('#repeatTestingVlCheckValueTnd').is(':checked')) {
               $('#repeatTestingVlValue').attr('readonly', true);
               $('#repeatTestingVlCheckValuelt20').attr('disabled', true);
          } else {
               $('#repeatTestingVlValue').attr('readonly', false);
               $('#repeatTestingVlCheckValuelt20').attr('disabled', false);
          }
     });

     $('#suspendTreatmentVlValue').on('input', function(e) {
          if (this.value != '') {
               $('#suspendTreatmentVlCheckValuelt20').attr('disabled', true);
               $('#suspendTreatmentVlCheckValueTnd').attr('disabled', true);
          } else {
               $('#suspendTreatmentVlCheckValuelt20').attr('disabled', false);
               $('#suspendTreatmentVlCheckValueTnd').attr('disabled', false);
          }
     });

     $('#suspendTreatmentVlCheckValuelt20').change(function() {
          if ($('#suspendTreatmentVlCheckValuelt20').is(':checked')) {
               $('#suspendTreatmentVlValue').attr('readonly', true);
               $('#suspendTreatmentVlCheckValueTnd').attr('disabled', true);
          } else {
               $('#suspendTreatmentVlValue').attr('readonly', false);
               $('#suspendTreatmentVlCheckValueTnd').attr('disabled', false);
          }
     });

     $('#suspendTreatmentVlCheckValueTnd').change(function() {
          if ($('#suspendTreatmentVlCheckValueTnd').is(':checked')) {
               $('#suspendTreatmentVlValue').attr('readonly', true);
               $('#suspendTreatmentVlCheckValuelt20').attr('disabled', true);
          } else {
               $('#suspendTreatmentVlValue').attr('readonly', false);
               $('#suspendTreatmentVlCheckValuelt20').attr('disabled', false);
          }
     });

     $(".labSection").on("change", function() {
          if ($.trim(result) != '') {
               if ($(".labSection").serialize() == $(__clone).serialize()) {
                    $(".reasonForResultChanges").css("display", "none");
                    $("#reasonForResultChanges").removeClass("isRequired");
               } else {
                    $(".reasonForResultChanges").css("display", "block");
                    $("#reasonForResultChanges").addClass("isRequired");
               }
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

     function calculateLogValue(obj) {
          if (obj.id == "vlResult") {
               absValue = $("#vlResult").val();
               absValue = Number.parseFloat(absValue).toFixed();
               if (absValue != '' && absValue != 0 && !isNaN(absValue)) {
                    //$("#vlResult").val(absValue);
                    $("#vlLog").val(Math.round(Math.log10(absValue) * 100) / 100);
               } else {
                    $("#vlLog").val('');
               }
          }
          if (obj.id == "vlLog") {
               // The log is the same result in another unit. The result box it fills has to be
               // sent with it, or the entry is lost when that box was disabled.
               $("#vlResult").attr("disabled", false);
               logValue = $("#vlLog").val();
               // Same bound as VlService::MAX_PLAUSIBLE_VL_LOG: a larger log is a typo, not a result.
               if (logValue != '' && !isNaN(logValue) && logValue > 0 && logValue <= 10) {
                    var absVal = Math.round(Math.pow(10, logValue) * 100) / 100;
                    if (absVal != 'Infinity' && !isNaN(absVal)) {
                         $("#vlResult").val(Math.round(Math.pow(10, logValue) * 100) / 100);
                    }
               } else {
                    $("#vlResult").val('');
               }
          }
     }

     function validateNow() {

          clearDatePlaceholderValues('input.date, input.dateTime');

          flag = deforayValidator.init({
               formId: 'vlRequestFormRwd'
          });

          $('.isRequired').each(function() {
               ($(this).val() == '') ? $(this).css('background-color', '#FFFF99'): $(this).css('background-color', '#FFFFFF')
          });

          if ($.trim($("#dob").val()) == '' && $.trim($("#ageInYears").val()) == '' && $.trim($("#ageInMonths").val()) == '') {
               alert("<?= _translate("Please enter the Patient Date of Birth or Age", true); ?>");
               return false;
          }

          if (flag) {
               $.blockUI();
               document.getElementById('vlRequestFormRwd').submit();
          }
     }
</script>