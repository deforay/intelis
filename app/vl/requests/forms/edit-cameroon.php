<?php

use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

//$_SESSION['dateFormat'] = 'dd-m-yy';
//$_SESSION['jsDateFormatMask'] = '99-99-9999';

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
// Keep the sample's own stored lab selectable even if that lab has since been
// deactivated. Without it the required Testing Lab select renders empty and the
// user must pick some OTHER lab just to save, silently reassigning the sample.
$lResult = $facilitiesService->getTestingLabs('vl', byPassFacilityMap: true, allColumns: true, alwaysIncludeLabId: $vlQueryInfo['lab_id'] ?? null);
$province = $general->getUserMappedProvinces($_SESSION['facilityMap']);
$facility = $general->generateSelectOptions($healthFacilities, $vlQueryInfo['facility_id'], _translate("-- Select --"));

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
$testReasonsResultDetails = $general->getDataByTableAndFields("r_vl_test_reasons", ['test_reason_id', 'test_reason_name', 'parent_reason'], false, " test_reason_status like 'active' ");
$subTestReasons = $testReasonsResult = [];
foreach ($testReasonsResultDetails as $row) {
     if ($row['parent_reason'] == 0) {
          $testReasonsResult[$row['test_reason_id']] = $row['test_reason_name'];
     } else {
          $subTestReasons[$row['parent_reason']][$row['test_reason_id']] = $row['test_reason_name'];
     }
}
$ageInfo = "";
if ($general->isLISInstance() && $vlQueryInfo['patient_dob'] == null && $vlQueryInfo['patient_age_in_years'] == null) {
     $ageInfo = "ageUnreported";
}
$facilityId = $vlQueryInfo['facility_id'];
$reqClinicianList =  $general->getDataByTableAndFields("form_vl", ["request_clinician_name", "request_clinician_name"], true, "facility_id= $facilityId ");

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
          <h1><em class="fa-solid fa-pen-to-square"></em> <?= _translate('VIRAL LOAD LABORATORY REQUEST FORM'); ?> </h1>
          <ol class="breadcrumb">
               <li><a href="/dashboard/index.php"><em class="fa-solid fa-chart-pie"></em> <?= _translate('Home'); ?></a></li>
               <li class="active"><?= _translate('Edit VL Request'); ?></li>
          </ol>
     </section>
     <!-- Main content -->
     <section class="content">
          <div class="box box-default">
               <div class="box-header with-border">
                    <div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> <?= _translate('indicates required fields'); ?> &nbsp;</div>
               </div>
               <div class="box-body">
                    <!-- form start -->
                    <form class="form-inline" method="post" name="vlRequestFormCameroon" id="vlRequestFormCameroon" autocomplete="off" action="edit-vl-request-helper.php">
                         <div class="box-body">
                              <div class="box box-primary">
                                   <div class="box-header with-border">
                                        <h3 class="box-title"><?= _translate('Clinic Information: (To be filled by requesting Clinician/Nurse)'); ?></h3>
                                   </div>
                                   <div class="box-body">
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <?php if ($general->isSTSInstance()) { ?>
                                                            <label for="sampleCode"><?= _translate('Sample ID'); ?> </label><br>
                                                            <span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;"><?php echo $vlQueryInfo[$sampleCode]; ?></span>
                                                            <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" value="<?= _escapeRequestValue($vlQueryInfo[$sampleCode]); ?>" />
                                                       <?php } else { ?>
                                                            <label for="sampleCode"><?= _translate('Sample ID'); ?> <span class="mandatory">*</span></label>
                                                            <input type="text" value="<?= _escapeRequestValue($vlQueryInfo['sample_code']); ?>" class="form-control isRequired <?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" readonly="readonly" <?php echo $maxLength; ?> placeholder="<?= _htmlTranslate('Enter Sample ID'); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" style="width:100%;" />
                                                       <?php } ?>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="sampleReordered">
                                                            <input type="checkbox" class="" id="sampleReordered" name="sampleReordered" value="yes" title="<?= _htmlTranslate('Select whether this is a reordered sample'); ?>"> <?= _translate('Sample Reordered'); ?>
                                                       </label>
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="province"><?= _translate('Region'); ?> <span class="mandatory">*</span></label>
                                                       <select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate('Select a province'); ?>" style="width:100%;" onchange="getProvinceDistricts(this);">
                                                            <?php echo $province; ?>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="district"><?= _translate('District'); ?> <span class="mandatory">*</span></label>
                                                       <select class="form-control isRequired" name="district" id="district" title="<?= _htmlTranslate('Select a district'); ?>" style="width:100%;" onchange="getFacilities(this);">
                                                            <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="facilityId"><?= _translate('Facility'); ?> <span class="mandatory">*</span></label>
                                                       <select class="form-control isRequired" id="facilityId" name="facilityId" title="<?= _htmlTranslate('Select a clinic/health center name'); ?>" style="width:100%;" onchange="fillFacilityDetails();">
                                                            <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                            <?php //echo $facility;
                                                            foreach ($healthFacilitiesAllColumns as $hFacility) {
                                                            ?>
                                                                 <option value="<?= _escapeRequestValue($hFacility['facility_id']); ?>" <?php echo ($vlQueryInfo['facility_id'] == $hFacility['facility_id']) ? "selected='selected'" : ""; ?> data-code="<?php echo $hFacility['facility_code']; ?>"><?php echo $hFacility['facility_name']; ?></option>
                                                            <?php
                                                            }
                                                            ?>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="facilityCode"><?= _translate('Facility code'); ?> </label>
                                                       <input type="text" class="form-control" style="width:100%;" name="facilityCode" id="facilityCode" placeholder="<?= _htmlTranslate('Clinic/Health Center Code'); ?>" title="<?= _htmlTranslate('Enter clinic/health center code'); ?>" value="<?= _escapeRequestValue($facilityResult[0]['facility_code']); ?>">
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row facilityDetails" style="display:none;">
                                             <div class="col-xs-2 col-md-2 femails" style="display:none;"><strong><?= _translate('Clinic Email(s) -'); ?></strong></div>
                                             <div class="col-xs-2 col-md-2 femails facilityEmails" style="display:none;"></div>
                                             <div class="col-xs-2 col-md-2 fmobileNumbers" style="display:none;"><strong><?= _translate('Clinic Mobile No.(s) -'); ?></strong></div>
                                             <div class="col-xs-2 col-md-2 fmobileNumbers facilityMobileNumbers" style="display:none;"></div>
                                             <div class="col-xs-2 col-md-2 fContactPerson" style="display:none;"><strong><?= _translate('Clinic Contact Person -'); ?></strong></div>
                                             <div class="col-xs-2 col-md-2 fContactPerson facilityContactPerson" style="display:none;"></div>
                                        </div>
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="fundingSource"><?= _translate("Project Name"); ?></label>
                                                       <select class="form-control" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate('Select implementing partner'); ?>" style="width:100%;">
                                                            <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                            <?php
                                                            foreach ($fundingSourceList as $fundingSource) {
                                                            ?>
                                                                 <option value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>" <?php echo ($fundingSource['funding_source_id'] == $vlQueryInfo['funding_source']) ? 'selected="selected"' : ''; ?>><?= $fundingSource['funding_source_name']; ?></option>
                                                            <?php } ?>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="implementingPartner"><?= _translate("Implementing Partner"); ?></label>
                                                       <select class="form-control" name="implementingPartner" id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
                                                            <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                            <?php
                                                            foreach ($implementingPartnerList as $implementingPartner) {
                                                            ?>
                                                                 <option value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>" <?php echo ($implementingPartner['i_partner_id'] == $vlQueryInfo['implementing_partner']) ? 'selected="selected"' : ''; ?>><?= $implementingPartner['i_partner_name']; ?></option>
                                                            <?php } ?>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-md-3 col-md-3">
                                                  <label for="labId">Testing Lab <span class="mandatory">*</span></label>
                                                  <select name="labId" id="labId" class="select2 form-control isRequired" title="<?= _htmlTranslate("Select lab"); ?>" style="width:100%;">
                                                       <option value="">-- Select --</option>
                                                       <?php foreach ($lResult as $labName) { ?>
                                                            <option data-focalperson="<?php echo $labName['contact_person']; ?>" data-focalphone="<?php echo $labName['facility_mobile_numbers']; ?>" value="<?= _escapeRequestValue($labName['facility_id']); ?>" <?php echo ($labName['facility_id'] == $vlQueryInfo['lab_id']) ? 'selected="selected"' : ''; ?>><?= $labName['facility_name']; ?></option>
                                                       <?php } ?>
                                                  </select>
                                             </div>
                                        </div>
                                             <div class="row">
                                                  <div class="col-xs-3 col-md-3">
                                                       <label for="labAssignedCode"><?= _translate('Lab Assigned Code'); ?> </label>
                                                       <input name="labAssignedCode" id="labAssignedCode" class="form-control" placeholder="<?= _htmlTranslate('Enter Lab Assigned Code'); ?>" title="<?= _htmlTranslate('Enter Lab Assigned Code'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['lab_assigned_code']); ?>" <?php echo $labFieldDisabled; ?> onblur="warnIfValueInUse('form-vl.lab-assigned-code', this, '<?= _jsStringEscape((string) $id); ?>','<?= _jsTranslate("This lab assigned code already exists. Enter a different code."); ?>',null)">
                                                  </div>
                                             </div>
                                   </div>
                              </div>
                              <div class="box box-primary">
                                   <div class="box-header with-border">
                                        <h3 class="box-title"><?= _translate('Patient Information'); ?></h3>&nbsp;&nbsp;&nbsp;
                                        <input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo" class="" placeholder="<?= _htmlTranslate('Enter Unique ART Number or Patient Name'); ?>" title="<?= _htmlTranslate('Enter ART number or patient name'); ?>" />&nbsp;&nbsp;
                                        <a style="margin-top:-0.35%;" href="javascript:void(0);" class="btn btn-default btn-sm" onclick="showPatientList();"><em class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a><span id="showEmptyResult" style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;No Patient Found</strong></span>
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
                                        </div>
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="artNo"><?= _translate('Unique ART (TRACNET) No.'); ?> <span class="mandatory">*</span></label>
                                                       <input type="text" name="artNo" id="artNo" value="<?= _escapeRequestValue($vlQueryInfo['patient_art_no']); ?>" class="form-control isRequired patientId" placeholder="<?= _htmlTranslate('Enter ART Number'); ?>" title="<?= _htmlTranslate('Enter ART number'); ?>" onchange="showPatientIfKnown('form-vl.patient-art-no', this)" />
                                                       <span class="artNoGroup" id="artNoGroup"></span>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="dob"><?= _translate('Date of Birth'); ?> <span class='mandatory'>*</span></label>
                                                       <input type="text" name="dob" id="dob" value="<?= _escapeRequestValue($vlQueryInfo['patient_dob']); ?>" class="form-control date" placeholder="<?= _htmlTranslate('Enter DOB'); ?>" title="Enter DOB" onchange="getAge();checkARTInitiationDate();" <?php if ($ageInfo === "ageUnreported") {
                                                                                                                                                                                                                                                                                        echo "readonly";
                                                                                                                                                                                                                                                                                   } ?> />
                                                       <?php if ($general->isLISInstance()) { ?>
                                                            <input type="checkbox" name="ageUnreported" id="ageUnreported" onclick="updateAgeInfo();" <?php if ($ageInfo === "ageUnreported") {
                                                                                                                                                           echo "checked='checked'";
                                                                                                                                                      } ?> /> <label for="dob"><?= _translate('Unreported'); ?> </label>
                                                       <?php } ?>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="ageInYears"><?= _translate('If DOB unknown, Age in Year(s)'); ?><span class='mandatory'>*</span> </label>
                                                       <input type="text" name="ageInYears" id="ageInYears" value="<?= _escapeRequestValue($vlQueryInfo['patient_age_in_years']); ?>" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate('Age in Year(s)'); ?>" title="<?= _htmlTranslate('Enter age in years'); ?>" <?php if ($ageInfo === "ageUnreported") {
                                                                                                                                                                                                                                                                                                                           echo "readonly";
                                                                                                                                                                                                                                                                                                                      } ?> />
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="ageInMonths"><?= _translate('If Age < 1, Age in Month(s)'); ?> </label> <input type="text" name="ageInMonths" id="ageInMonths" value="<?= _escapeRequestValue($vlQueryInfo['patient_age_in_months']); ?>" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate('Age in Month(s)'); ?>" title="<?= _htmlTranslate('Enter age in months'); ?>" />
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientFirstName"><?= _translate('Patient First Name'); ?> </label>
                                                       <input type="text" name="patientFirstName" id="patientFirstName" value="<?= _escapeRequestValue($vlQueryInfo['patient_first_name']); ?>" class="form-control" placeholder="<?= _htmlTranslate('Enter Patient First Name'); ?>" title="<?= _htmlTranslate('Enter patient First name'); ?>" />
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientLastName"><?= _translate('Patient Last Name'); ?> </label>
                                                       <input type="text" name="patientLastName" id="patientLastName" value="<?= _escapeRequestValue($vlQueryInfo['patient_last_name']); ?>" class="form-control" placeholder="<?= _htmlTranslate('Enter Patient Last Name'); ?>" title="<?= _htmlTranslate('Enter patient last name'); ?>" />
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="gender"><?= _translate('Sex'); ?> <span class="mandatory">*</span></label><br>
                                                       <label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" class="isRequired" id="genderMale" name="gender" value="male" title="<?= _htmlTranslate('Select sex'); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'male') ? "checked='checked'" : "" ?>><?= _translate('Male'); ?>
                                                       </label>&nbsp;&nbsp;
                                                       <label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" id="genderFemale" name="gender" value="female" title="<?= _htmlTranslate('Select sex'); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "checked='checked'" : "" ?>><?= _translate('Female'); ?>
                                                       </label>&nbsp;&nbsp;
                                                       <label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" id="genderUnreported" name="gender" value="unreported" title="<?= _htmlTranslate('Select sex'); ?>" <?php echo ($vlQueryInfo['patient_gender'] == 'unreported') ? "checked='checked'" : "" ?>><?= _translate('Unreported'); ?>
                                                       </label>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="healthInsuranceCode"><?= _translate('Universal Health Coverage'); ?></label>
                                                       <input type="text" name="healthInsuranceCode" id="healthInsuranceCode" value="<?= _escapeRequestValue($vlQueryInfo['health_insurance_code']); ?>" class="form-control" placeholder="<?= _htmlTranslate('Enter Universal Health Coverage'); ?>" title="<?= _htmlTranslate('Enter Universal Health Coverage'); ?>" maxlength="32" />
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientPhoneNumber"><?= _translate('Phone Number'); ?></label>
                                                       <input type="text" name="patientPhoneNumber" id="patientPhoneNumber" value="<?= _escapeRequestValue($vlQueryInfo['patient_mobile_number']); ?>" class="form-control phone-number" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate('Enter Phone Number'); ?>" title="<?= _htmlTranslate('Enter phone number'); ?>" />
                                                  </div>
                                             </div>

                                        </div>
                                        <div class="row femaleSection" style="display:<?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "" : "none" ?>" ;>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientPregnant"><?= _translate('Is Patient Pregnant?'); ?> <span class="mandatory">*</span></label><br>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="<?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "isRequired" : ""; ?>" id="pregYes" name="patientPregnant" value="yes" title="<?= _htmlTranslate('Select whether the patient is pregnant'); ?>" <?php echo ($vlQueryInfo['is_patient_pregnant'] == 'yes') ? "checked='checked'" : "" ?>> <?= _translate('Yes'); ?>
                                                       </label>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="" id="pregNo" name="patientPregnant" value="no" <?php echo ($vlQueryInfo['is_patient_pregnant'] == 'no') ? "checked='checked'" : "" ?>> <?= _translate('No'); ?>
                                                       </label>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientPregnant"><?= _translate('If Yes, Number of weeks of pregnancy?'); ?> </label>
                                                       <input type="text" class="forceNumeric form-control" id="noOfPregnancyWeeks" name="noOfPregnancyWeeks" value="<?= _escapeRequestValue($vlQueryInfo['no_of_pregnancy_weeks']); ?>" title="<?= _htmlTranslate('Number of weeks of pregnancy'); ?>" placeholder="<?= _htmlTranslate('Number of weeks of pregnancy'); ?>">
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="breastfeeding"><?= _translate('Is Patient Breastfeeding?'); ?> <span class="mandatory">*</span></label><br>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="<?php echo ($vlQueryInfo['patient_gender'] == 'female') ? "isRequired" : ""; ?>" id="breastfeedingYes" name="breastfeeding" value="yes" title="<?= _htmlTranslate('Select whether the patient is breastfeeding'); ?>" <?php echo ($vlQueryInfo['is_patient_breastfeeding'] == 'yes') ? "checked='checked'" : "" ?>> <?= _translate('Yes'); ?>
                                                       </label>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="" id="breastfeedingNo" name="breastfeeding" value="no" <?php echo ($vlQueryInfo['is_patient_breastfeeding'] == 'no') ? "checked='checked'" : "" ?>> <?= _translate('No'); ?>
                                                       </label>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientPregnant"><?= _translate('If Yes, For how many weeks?'); ?> </label>
                                                       <input type="text" class="forceNumeric form-control" id="noOfBreastfeedingWeeks" name="noOfBreastfeedingWeeks" value="<?= _escapeRequestValue($vlQueryInfo['no_of_breastfeeding_weeks']); ?>" title="<?= _htmlTranslate('Number of weeks of breastfeeding'); ?>" placeholder="<?= _htmlTranslate('Number of weeks of breastfeeding'); ?>">
                                                  </div>
                                             </div>
                                        </div>
                                   </div>
                                   <div class="box box-primary">
                                        <div class="box-header with-border">
                                             <h3 class="box-title"><?= _translate('Sample Information'); ?></h3>
                                        </div>
                                        <div class="box-body">
                                             <div class="row">
                                                  <div class="col-md-3">
                                                       <div class="form-group">
                                                            <label for=""><?= _translate('Date of Sample Collection'); ?> <span class="mandatory">*</span></label>
                                                            <input type="text" class="form-control isRequired dateTime" style="width:100%;" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate('Sample Collection Date'); ?>" title="<?= _htmlTranslate('Select sample collection date'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_collection_date']); ?>" onchange="checkSampleTestingDate(); checkCollectionDate(this.value);">
                                                            <span class="expiredCollectionDate" style="color:red; display:none;"></span>
                                                       </div>
                                                  </div>
                                                  <div class="col-md-3">
                                                       <div class="form-group">
                                                            <label for="specimenType"><?= _translate('Sample Type'); ?> <span class="mandatory">*</span></label>
                                                            <select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate('Select sample type'); ?>">
                                                                 <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                                 <?php
                                                                 $selected = '';
                                                                 if (count($sResult) == 1) {
                                                                      $selected = "selected='selected'";
                                                                 }
                                                                 foreach ($sResult as $name) { ?>
                                                                      <option <?= $selected; ?> <?php if ($name['sample_id'] == $vlQueryInfo['specimen_type']) {
                                                                                                         echo "selected='selected'";
                                                                                                    } else {
                                                                                                         echo "";
                                                                                                    } ?> value="<?= _escapeRequestValue($name['sample_id']); ?>"><?= _translate($name['sample_name']); ?></option>
                                                                 <?php } ?>
                                                            </select>
                                                       </div>
                                                  </div>

                                                  <div class="col-md-3">
                                                       <div class="form-group">
                                                            <label for="reqClinician" class=""><?= _translate('Requesting Clinician Name'); ?> <i class="fa fa-pen-to-square" aria-hidden="true"></i></label>

                                                            <select class="form-control editableSelectClinician" id="reqClinician" name="reqClinician" placeholder="<?= _htmlTranslate('Requesting Clinician name'); ?>" title="<?= _htmlTranslate('Enter request clinician'); ?>">
                                                                 <?= $general->generateSelectOptions($reqClinicianList, $vlQueryInfo['request_clinician_name'], '-- Choose Requesting Clinician --') ?>
                                                            </select>
                                                       </div>
                                                  </div>
                                                  <div class="col-md-3">
                                                       <div class="form-group">
                                                            <label for="reqClinicianPhoneNumber" class=""><?= _translate('Contact Number'); ?> </label>
                                                            <input type="text" class="form-control phone-number" id="reqClinicianPhoneNumber" value="<?= _escapeRequestValue($vlQueryInfo['request_clinician_phone_number']); ?>" name="reqClinicianPhoneNumber" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate('Phone Number'); ?>" title="<?= _htmlTranslate('Enter request clinician phone number'); ?>" />
                                                       </div>
                                                  </div>
                                             </div>
                                             <?php if ($general->isLISInstance()) { ?>
                                                  <div class="row">
                                                       <div class="col-md-3">
                                                            <div class="form-group">
                                                                 <label class="" for="sampleReceivedDate"><?= _translate('Date Sample Received at Testing Lab'); ?> </label>
                                                                 <input type="text" class="form-control dateTime" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate('Sample Received Date'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_received_at_lab_datetime']); ?>" title="<?= _htmlTranslate('Select sample received date'); ?>" <?php echo $labFieldDisabled; ?> />
                                                            </div>
                                                       </div>
                                                  </div>

                                             <?php } ?>
                                             <br>
                                             <div class="box box-primary">
                                                  <div class="box-header with-border">
                                                       <h3 class="box-title"><?= _translate('Treatment Information'); ?></h3>
                                                  </div>
                                                  <div class="box-body">
                                                       <div class="row">
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for=""><?= _translate('Treatment Start Date'); ?></label>
                                                                      <input type="text" class="form-control date" name="dateOfArtInitiation" id="dateOfArtInitiation" value="<?= _escapeRequestValue($vlQueryInfo['treatment_initiated_date']); ?>" placeholder="<?= _htmlTranslate('Treatment Start Date'); ?>" title="<?= _htmlTranslate('Treatment Start Date'); ?>" style="width:100%;" onchange="checkARTInitiationDate();">
                                                                 </div>
                                                            </div>

                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="form-group">
                                                                      <label for=""> <?= _translate('Current ARV Protocol'); ?></label>
                                                                      <select class="select2 form-control" id="artRegimen" name="artRegimen" title="<?= _htmlTranslate('Select ART Regimen'); ?>" style="width:100%;" onchange="checkARTRegimenValue(); getTreatmentLine(this.value)">
                                                                           <option value="">-- Select --</option>
                                                                           <?php foreach ($artRegimenResult as $heading) { ?>
                                                                                <optgroup label="<?= $heading['headings']; ?>">
                                                                                     <?php foreach ($aResult as $regimen) {
                                                                                          if ($heading['headings'] == $regimen['headings']) { ?>
                                                                                               <option value="<?= _escapeRequestValue($regimen['art_code']); ?>" <?php echo ($vlQueryInfo['current_regimen'] == $regimen['art_code']) ? "selected='selected'" : "" ?>><?php echo $regimen['art_code']; ?></option>
                                                                                     <?php }
                                                                                     } ?>
                                                                                </optgroup>
                                                                           <?php } ?>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                            <div class="col-xs-3 col-md-3">
                                                                 <div class="">
                                                                      <label for="lineOfTreatment" class="labels"><?= _translate('Line of Treatment'); ?> </label>
                                                                      <select class="form-control" name="lineOfTreatment" id="lineOfTreatment" title="<?= _htmlTranslate('Line Of Treatment'); ?>">
                                                                           <option value=""><?= _translate('--Select--'); ?></option>
                                                                           <option value="1" <?php echo ($vlQueryInfo['line_of_treatment'] == '1') ? "selected='selected' " : "" ?>><?= _translate('1st Line'); ?></option>
                                                                           <option value="2" <?php echo ($vlQueryInfo['line_of_treatment'] == '2') ? "selected='selected' " : "" ?>><?= _translate('2nd Line'); ?></option>
                                                                           <option value="3" <?php echo ($vlQueryInfo['line_of_treatment'] == '3') ? "selected='selected' " : "" ?>><?= _translate('3rd Line'); ?></option>
                                                                           <option value="n/a" <?php echo ($vlQueryInfo['line_of_treatment'] == 'n/a') ? "selected='selected' " : "" ?>><?= _translate('N/A'); ?></option>
                                                                      </select>
                                                                 </div>
                                                            </div>
                                                            <!--  <div class="col-xs-3 col-md-3">
                                                            <div class="form-group">
                                                                 <label for="arvAdherence"><?= _translate('Reason of Request of the Viral Load'); ?></label>
                                                                 <select name="reasonForVLTesting" id="reasonForVLTesting" class="form-control" title="<?= _htmlTranslate('Select a reason for VL testing'); ?>" onchange="checkreasonForVLTesting();">
                                                                    <option value="">  <?= _translate("-- Select --"); ?>  </option>
                                                                    <?php
                                                                      foreach ($vlTestReasonResult as $tReason) {
                                                                      ?>
                                                                        <option value="<?= _escapeRequestValue($tReason['test_reason_id']); ?>" <?php echo ($vlQueryInfo['reason_for_vl_testing'] == $tReason['test_reason_id']) ? 'selected="selected"' : ''; ?>><?php echo ($tReason['test_reason_name']); ?></option>
                                                                    <?php } ?>
                                                                    <option value="other">Other</option>
                                                                </select>
                                                                <input type="text" class="form-control" name="newreasonForVLTesting" id="newreasonForVLTesting" placeholder="<?= _htmlTranslate('Enter new reason of testing'); ?>" title="<?= _htmlTranslate('Enter new reason of testing'); ?>" style="width:100%; display:none;">
                                                            </div>
                                                       </div>-->
                                                       </div>
                                                  </div>
                                                  <div class="box box-primary">
                                                       <div class="box-header with-border">
                                                            <h3 class="box-title"><?= _translate('Reason for Viral Load Testing'); ?> <span class="mandatory">*</span></h3><small> <?= _translate('(Please pick one): (To be completed by clinician)'); ?></small>
                                                       </div>
                                                       <div class="box-body">
                                                            <?php if (isset($testReasonsResult) && $testReasonsResult !== []) {
                                                                 foreach ($testReasonsResult as $key => $title) { ?>
                                                                      <div class="row">
                                                                           <div class="col-md-6">
                                                                                <div class="form-group">
                                                                                     <div class="col-lg-12">
                                                                                          <label class="radio-inline">
                                                                                               <input type="radio" <?php echo ($vlQueryInfo['reason_for_vl_testing'] == $key || (isset($subTestReasons[$key]) && in_array($vlQueryInfo['reason_for_vl_testing'], array_keys($subTestReasons[$key])))) ? "checked='checked'" : ""; ?> class="isRequired" id="rmTesting<?php echo $key; ?>" name="reasonForVLTesting" value="<?= _escapeRequestValue($key); ?>" title="<?= _htmlTranslate('Select the viral load testing indication'); ?>" onclick="showTesting('rmTesting<?= _jsStringEscape($key); ?>', <?= (int) $key; ?>);">
                                                                                               <strong><?= _translate($title); ?></strong>
                                                                                          </label>
                                                                                     </div>
                                                                                </div>
                                                                           </div>
                                                                      </div>
                                                                      <?php if ($key == 5) { ?>
                                                                           <div class="row rmTesting5 hideTestData well" style="display:<?php echo (isset($vlQueryInfo['reason_for_vl_testing_other']) && !empty($vlQueryInfo['reason_for_vl_testing_other'])) ? "block" : "none"; ?>;">
                                                                                <div class="col-md-6">
                                                                                     <label class="col-lg-5 control-label"><?= _translate('Please specify other reasons'); ?></label>
                                                                                     <div class="col-lg-7">
                                                                                          <input type="text" value="<?= _escapeRequestValue($vlQueryInfo['reason_for_vl_testing_other'] ?? null); ?>" class="form-control" id="newreasonForVLTesting" name="newreasonForVLTesting" placeholder="<?= _htmlTranslate('Enter the other test reason') ?>" title="<?= _htmlTranslate('Enter the other test reason') ?>" />
                                                                                     </div>
                                                                                </div>
                                                                           </div>
                                                                      <?php } ?>
                                                                      <?php if (isset($subTestReasons[$key]) && (isset($subTestReasons[$key]) && $subTestReasons[$key] !== [])) { ?>
                                                                           <div class="row rmTesting<?php echo $key; ?> hideTestData well" style="display:<?php echo ($vlQueryInfo['reason_for_vl_testing'] == $key || in_array($vlQueryInfo['reason_for_vl_testing'], array_keys($subTestReasons[$key]))) ? "block" : "none"; ?>;">
                                                                                <div class="col-md-6">
                                                                                     <label class="col-lg-5 control-label"><?= _translate('Choose reason for testing'); ?></label>
                                                                                     <div class="col-lg-7">
                                                                                          <select name="controlVlTestingType[<?php echo $key; ?>]" id="controlVlType<?php echo $key; ?>" class="form-control controlVlTypeFields" title="<?= _htmlTranslate('Select a reason for VL testing'); ?>" onchange="checkreasonForVLTesting();">
                                                                                               <option value=""> <?= _translate("-- Select --"); ?> </option>
                                                                                               <?php foreach ($subTestReasons[$key] as $testReasonId => $row) { ?>
                                                                                                    <option value="<?= _escapeRequestValue($testReasonId); ?>" <?php echo ($vlQueryInfo['reason_for_vl_testing'] == $testReasonId) ? "selected='selected'" : ""; ?>><?php echo _translate($row); ?></option>
                                                                                               <?php } ?>
                                                                                          </select>
                                                                                     </div>
                                                                                </div>
                                                                           </div>
                                                            <?php }
                                                                 }
                                                            } ?>
                                                            <hr>

                                                       </div>
                                                  </div>

                                                  <?php if (_isAllowed('/vl/results/update-vl-test-result.php') && $_SESSION['accessType'] != 'collection-site') { ?>
                                                       <div class="box box-primary">
                                                            <div class="box-header with-border">
                                                                 <h3 class="box-title"><?= _translate('Laboratory Information'); ?></h3>
                                                            </div>
                                                            <div class="box-body">
                                                                 <div class="row">
                                                                      <div class="col-md-6">
                                                                           <label for="cvNumber" class="col-lg-5 control-label"><?= _translate('CV Number'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input name="cvNumber" id="cvNumber" class="form-control" placeholder="<?= _htmlTranslate('Enter CV Number'); ?>" title="<?= _htmlTranslate('Enter CV Number'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['cv_number']); ?>" <?php echo $labFieldDisabled; ?>>
                                                                           </div>
                                                                      </div>

                                                                      <div class="col-md-6">
                                                                           <label for="testingPlatform" class="col-lg-5 control-label"><?= _translate('VL Testing Platform'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="testingPlatform" id="testingPlatform" class="form-control" title="<?= _htmlTranslate('Select VL Testing Platform'); ?>" <?php echo $labFieldDisabled; ?> onchange="hivDetectionChange();">
                                                                                     <option value=""><?= _translate('-- Select --'); ?></option>
                                                                                     <?php foreach ($importResult as $mName) { ?>
                                                                                          <option value="<?= _escapeRequestValue($mName['machine_name'] . '##' . $mName['lower_limit'] . '##' . $mName['higher_limit'] . '##' . $mName['instrument_id']); ?>" <?php echo ($vlQueryInfo['vl_test_platform'] == $mName['machine_name']) ? 'selected="selected"' : ''; ?>><?php echo $mName['machine_name']; ?><?php echo (($mName['status'] ?? '') !== 'active') ? ' (' . _translate('Inactive') . ')' : ''; ?></option>
                                                                                     <?php } ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>

                                                                 </div>
                                                                 <div class="row">
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="sampleTestingDateAtLab"><?= _translate('Sample Testing Date'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control dateTime" id="sampleTestingDateAtLab" name="sampleTestingDateAtLab" placeholder="<?= _htmlTranslate('Sample Testing Date'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['sample_tested_datetime']); ?>" title="<?= _htmlTranslate('Select sample testing date'); ?>" <?php echo $labFieldDisabled; ?> onchange="checkSampleTestingDate();" />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="isSampleRejected"><?= _translate('Is Sample Rejected?'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="isSampleRejected" id="isSampleRejected" class="form-control" title="<?= _htmlTranslate('Select whether the sample is rejected'); ?>">
                                                                                     <option value=""><?= _translate('-- Select --'); ?></option>
                                                                                     <option value="yes" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'selected="selected"' : ''; ?>><?= _translate('Yes'); ?></option>
                                                                                     <option value="no" <?php echo ($vlQueryInfo['is_sample_rejected'] == 'no') ? 'selected="selected"' : ''; ?>><?= _translate('No'); ?></option>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row rejectionReason" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? '' : 'none'; ?>;">
                                                                      <div class="col-md-6 rejectionReason" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? '' : 'none'; ?>;">
                                                                           <label class="col-lg-5 control-label" for="rejectionReason"><?= _translate('Rejection Reason'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="rejectionReason" id="rejectionReason" class="form-control" title="<?= _htmlTranslate('Select reason'); ?>" <?php echo $labFieldDisabled; ?> onchange="checkRejectionReason();">
                                                                                     <option value=""><?= _translate('-- Select --'); ?></option>
                                                                                     <?php foreach ($rejectionTypeResult as $type) { ?>
                                                                                          <optgroup label="<?php echo strtoupper((string) $type['rejection_type']); ?>">
                                                                                               <?php foreach ($rejectionResult as $reject) {
                                                                                                    if ($type['rejection_type'] == $reject['rejection_type']) {
                                                                                               ?>
                                                                                                         <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>" <?php echo ($vlQueryInfo['reason_for_sample_rejection'] == $reject['rejection_reason_id']) ? 'selected="selected"' : ''; ?>> <?= $reject['rejection_reason_name']; ?></option>
                                                                                               <?php }
                                                                                               } ?>
                                                                                          </optgroup>
                                                                                     <?php } ?>

                                                                                </select>
                                                                           </div>
                                                                      </div>

                                                                      <div class="col-md-6 rejectionReason" style="display:none;">
                                                                           <label class="col-lg-5 control-label labels" for="rejectionDate"><?= _translate('Rejection Date'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input class="form-control date rejection-date" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate('Select Rejection Date'); ?>" title="<?= _htmlTranslate('Select rejection date'); ?>" />
                                                                           </div>
                                                                      </div>
                                                                 </div>

                                                                 <div class="row">
                                                                      <div class="col-md-6 vlResult">
                                                                           <label class="col-lg-5 control-label" for="vlResult"><?= _translate('Viral Load Result (copies/mL)'); ?> </label>
                                                                           <div class="col-lg-7 resultInputContainer">
                                                                                <input data-editable autocomplete="off" class="form-control" id="vlResult" data-has-saved-result="<?= trim((string) ($vlQueryInfo['result'] ?? '')) !== '' ? 'yes' : 'no'; ?>" name="vlResult" placeholder="<?= _htmlTranslate('Viral Load Result'); ?>" title="<?= _htmlTranslate('Enter viral load result'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result']); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" onchange="calculateLogValue(this)" disabled />
                                                                                <!--   <input type="checkbox" class="labSection specialResults" name="lt20" value="yes" title="Select <20">
                                                                           &lt; 20<br>
                                                                           <input type="checkbox" class="labSection specialResults" name="lt40" value="yes" title="Select <40">
                                                                           &lt; 40<br>
                                                                           <input type="checkbox" class="specialResults" name="tnd" value="yes" title="<?= _htmlTranslate("Select TND"); ?>" <?php echo $labFieldDisabled; ?>> Target Not Detected<br>
                                                                           <input type="checkbox" class="specialResults" name="bdl" value="yes" title="<?= _htmlTranslate("Select BDL"); ?>" <?php echo $labFieldDisabled; ?>> Below Detection Level<br>
                                                                           <input type="checkbox" class="specialResults" name="failed" value="yes" title="<?= _htmlTranslate("Select Failed"); ?>" <?php echo $labFieldDisabled; ?>> Failed<br>
                                                                           <input type="checkbox" class="specialResults" name="invalid" value="yes" title="<?= _htmlTranslate("Select Invalid"); ?>" <?php echo $labFieldDisabled; ?>> Invalid-->
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-6 vlResult" style="display:<?php echo ($vlQueryInfo['is_sample_rejected'] == 'yes') ? 'none' : 'block'; ?>;">
                                                                           <label class="col-lg-5 control-label" for="vlLog"><?= _translate('Viral Load (Log)'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control labSection" id="vlLog" name="vlLog" placeholder="<?= _htmlTranslate('Viral Load Log'); ?>" title="<?= _htmlTranslate('Enter viral load log'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" onchange="calculateLogValue(this);" />
                                                                           </div>
                                                                      </div>
                                                                 </div>

                                                                 <div class="row">
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="reviewedOn"><?= _translate('Reviewed On'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" name="reviewedOn" id="reviewedOn" value="<?= _escapeRequestValue($vlQueryInfo['result_reviewed_datetime']); ?>" class="dateTime form-control" placeholder="<?= _htmlTranslate('Reviewed on'); ?>" title="<?= _htmlTranslate('Enter the Reviewed on'); ?>" />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="reviewedBy"><?= _translate('Reviewed By'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="reviewedBy" id="reviewedBy" class="select2 form-control" title="<?= _htmlTranslate('Select reviewed by'); ?>" style="width: 100%;">
                                                                                     <?= $general->generateSelectOptions($userInfo, $vlQueryInfo['result_reviewed_by'], _translate("-- Select --")); ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row">
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="approvedOnDateTime"><?= _translate('Approved On'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" name="approvedOnDateTime" id="approvedOnDateTime" value="<?= _escapeRequestValue($vlQueryInfo['result_approved_datetime']); ?>" class="dateTime form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>" title="<?= _htmlTranslate("Enter the approval date"); ?>" />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="approvedBy"><?= _translate('Approved By'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="approvedBy" id="approvedBy" class="form-control" title="<?= _htmlTranslate("Select approved by"); ?>" <?php echo $labFieldDisabled; ?>>
                                                                                     <option value=""><?= _translate('-- Select --'); ?></option>
                                                                                     <?php foreach ($userInfo as $userId => $userName) { ?>
                                                                                          <option value="<?= htmlspecialchars((string) $userId); ?>" <?php echo ($vlQueryInfo['result_approved_by'] == $userId) ? "selected=selected" : ""; ?>><?= htmlspecialchars((string) $userName); ?></option>
                                                                                     <?php } ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row">

                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="resultDispatchedOn"><?= _translate('Date Results Dispatched'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <input type="text" class="form-control dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate('Result Dispatched Date'); ?>" value="<?= _escapeRequestValue($vlQueryInfo['result_dispatched_datetime']); ?>" title="<?= _htmlTranslate('Select result dispatched date'); ?>" <?php echo $labFieldDisabled; ?> />
                                                                           </div>
                                                                      </div>
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="testedBy"><?= _translate('Tested By'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <select name="testedBy" id="testedBy" class="select2 form-control" title="<?= _htmlTranslate("Select tested by"); ?>" style="width: 100%;">
                                                                                     <?= $general->generateSelectOptions($userInfo, $vlQueryInfo['tested_by'], '-- Select --'); ?>
                                                                                </select>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row">
                                                                      <div class="col-md-6">
                                                                           <label class="col-lg-5 control-label" for="labComments"><?= _translate('Lab Tech. Comments'); ?> </label>
                                                                           <div class="col-lg-7">
                                                                                <textarea class="form-control" name="labComments" id="labComments" placeholder="<?= _htmlTranslate('Lab comments'); ?>" <?php echo $labFieldDisabled; ?>><?php echo trim((string) $vlQueryInfo['lab_tech_comments']); ?></textarea>
                                                                           </div>
                                                                      </div>
                                                                 </div>
                                                                 <div class="row">
                                                                      <div class="col-md-6 reasonForResultChanges" style="display:none;">
                                                                           <label class="col-lg-5 control-label" for="reasonForResultChanges">Reason For Changes in Result<span class="mandatory">*</span></label>
                                                                           <div class="col-lg-7">
                                                                                <textarea class="form-control" name="reasonForResultChanges" id="reasonForResultChanges" placeholder="<?= _htmlTranslate("Enter Reason For Result Changes"); ?>" title="<?= _htmlTranslate("Enter reason for result changes"); ?>" style="width:100%;"></textarea>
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
                                                            <span id="selected_printer"><?= _translate('No printer selected!'); ?></span>
                                                            <button type="button" class="btn btn-success" onclick="changePrinter()"><?= _htmlTranslate("Change/Retry"); ?></button>
                                                       </div><br /> <!-- /printer_details -->
                                                       <div id="printer_select" style="display:none">
                                                            <?= _translate('Zebra Printer Options'); ?><br />
                                                            <?= _translate('Printer:'); ?> <select id="printers"></select>
                                                       </div> <!-- /printer_select -->
                                                  <?php } ?>
                                                  <!-- BARCODESTUFF END -->
                                                  <a class="btn btn-primary btn-disabled" href="javascript:void(0);" onclick="validateNow();return false;"><?= _translate('Save'); ?></a>
                                                  <input type="hidden" name="saveNext" id="saveNext" />
                                                  <?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
                                                       <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat" value="<?= _escapeRequestValue($sFormat); ?>" />
                                                       <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                                                  <?php } ?>
                                                  <input type="hidden" name="vlSampleId" id="vlSampleId" value="<?= _escapeRequestValue($vlQueryInfo['vl_sample_id']); ?>" />
                                                  <input type="hidden" name="isRemoteSample" value="<?= _escapeRequestValue($vlQueryInfo['remote_sample']); ?>" />
                                                  <input type="hidden" name="oldStatus" value="<?= _escapeRequestValue($vlQueryInfo['result_status']); ?>" />
                                                  <input type="hidden" name="countryFormId" id="countryFormId" value="<?= _escapeRequestValue($arr['vl_form']); ?>" />

                                                  <input type="hidden" name="provinceId" id="provinceId" />
                                                  <a href="/vl/requests/vl-requests.php" class="btn btn-default"> <?= _translate('Cancel'); ?></a>
                                             </div>
                                             <input type="hidden" id="selectedSample" value="" name="selectedSample" class="" />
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
          checkCollectionDate('<?php echo _jsStringEscape($vlQueryInfo['sample_collection_date']); ?>');
          editableSelectClinician('reqClinician', 'request_clinician_name', 'form_vl', 'Requesting Clinician');

          $("#vlResult").trigger('change');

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
          $('#province').mentat({
               placeholder: "<?= _jsTranslate('Select Province'); ?>"
          });
          $('#district').mentat({
               placeholder: "<?= _jsTranslate('Select District'); ?>"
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

          $('#testedBy').mentat({
               placeholder: "<?= _jsTranslate('Select Tested By'); ?>"
          });
          $('#artRegimen').mentat({
               placeholder: "<?= _jsTranslate('Select Current ARV Protocol'); ?>"
          });

          getfacilityProvinceDetails($("#facilityId").val());

          getAge();
          __clone = $("#vlRequestFormCameroon .labSection").clone();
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
          var text = $('#testingPlatform').val();
          // A disabled input is not submitted, so keep a saved result enabled too
          if (text || ($("#vlResult").val() || '').trim() !== '') {
               $("#vlResult").attr("disabled", false);
          }
          loadPossibleVlResults();

     });

     function editableSelectClinician(id, _fieldName, table, _placeholder) {
          $("#" + id).mentat({
               placeholder: _placeholder,
               minimumInputLength: 0,
               width: '100%',
               allowClear: true,
               id: function(bond) {
                    return bond._id;
               },
               ajax: {
                    placeholder: "<?= _jsTranslate("Type one or more characters to search"); ?>",
                    url: "/includes/get-data-list-for-generic.php",
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                         return {
                              fieldName: _fieldName,
                              tableName: table,
                              q: params.term, // search term
                              page: params.page,
                              facilityId: $("#facilityId").val(),
                         };
                    },
                    processResults: function(data, params) {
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
                    $("#vlResult").mentat('presets', data);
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
          $("#vlResult").mentat('presets', '');
          $.post("/vl/requests/get-vl-results.php", {
                    instrumentId: platformId,
               },
               function(data) {
                    // alert(data);
                    $("#vlResult").attr("disabled", false);
                    if (data != "") {
                         $("#vlResult").mentat('presets', data);
                    }
               });

     }

     function showTesting(chosenClass, id) {
          $('.controlVlTypeFields').removeClass('isRequired');
          if ($('#controlVlType' + id).length) {
               $('#controlVlType' + id).addClass('isRequired');
          }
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
               $.post("/internal/site-options", {
                         pName: pName,
                         testType: 'vl'
                    },
                    function(data) {
                         if (data != "") {
                              details = data.split("###");
                              $("#district").html(details[1]);
                              $("#facilityId").html("<option data-code='' data-emails='' data-mobile-nos='' data-contact-person='' value=''> <?= _jsTranslate('-- Select --'); ?> </option>");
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
               $("#province").html("<?= _jsStringEscape($province); ?>");
               $("#district").html("<option value=''> <?= _jsTranslate('-- Select --'); ?> </option>");
               $("#facilityId").html("<?= _jsStringEscape($facility); ?>");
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

     // function getfacilityProvinceDetails(obj) {
     //      $.blockUI();
     //      //check facility name
     //      var cName = $("#facilityId").val();
     //      var pName = $("#province").val();
     //      if (cName != '' && provinceName && facilityName) {
     //           provinceName = false;
     //      }
     //      if (cName != '' && facilityName) {
     //           $.post("/internal/site-options", {
     //                     cName: cName,
     //                     testType: 'vl'
     //                },
     //                function(data) {
     //                     if (data != "") {
     //                          details = data.split("###");
     //                          $("#province").html(details[0]);
     //                          $("#district").html(details[1]);
     //                          $("#clinicianName").val(details[2]);
     //                     }
     //                });
     //      } else if (pName == '' && cName == '') {
     //           provinceName = true;
     //           facilityName = true;
     //           $("#province").html("<?php echo $province; ?>");
     //           $("#facilityId").html("<?php echo ((string) $facility); ?>");
     //      }
     //      $.unblockUI();
     // }

     function fillFacilityDetails(obj) {
          getfacilityProvinceDetails(obj)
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

     $("#isSampleRejected").change(function() {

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
          if (String(result ?? '').trim() != '') {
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

     // Fills the form with the patient picked in the search.
     function setPatientDetails(pDetails) {
          const patient = JSON.parse(pDetails);
          const valueOf = (key) => String(patient[key] ?? '').trim();
          const fill = (selector, value) => {
               if (value !== '') {
                    $(selector).val(value);
               }
          };
          $("#selectedSample").val(pDetails);

          // Nothing of the earlier patient may stay behind when another patient is picked
          if (valueOf('patient_art_no') !== String($("#artNo").val() ?? '').trim()) {
               $("#artNo, #patientFirstName, #patientLastName, #patientPhoneNumber, #healthInsuranceCode").val('');
               $("#dob, #ageInYears, #ageInMonths, #dateOfArtInitiation").val('');
               $("#artRegimen").val('').trigger('change');
               $('input[name="gender"]').prop('checked', false);
               $('input[name="breastfeeding"], input[name="patientPregnant"]').prop('checked', false);
               $('#breastfeedingYes, #pregYes').removeClass('isRequired');
               $('.femaleSection').hide();
          }

          fill("#artNo", valueOf('patient_art_no'));
          // The search gives the full name in one piece
          if (valueOf('name') !== '') {
               $("#patientFirstName").val(valueOf('name'));
               $("#patientLastName").val('');
          }
          fill("#patientPhoneNumber", valueOf('mobile'));

          const years = Number(valueOf('age_in_years')) > 0 ? valueOf('age_in_years') : '';
          const months = valueOf('age_in_months');
          if (valueOf('dob') !== '' || years !== '' || months !== '') {
               if ($("#ageUnreported").is(":checked")) {
                    $("#ageUnreported").prop('checked', false);
                    updateAgeInfo();
               }
               $("#dob").val(valueOf('dob'));
               $("#ageInYears").val(years);
               $("#ageInMonths").val(years === '' ? months : '');
               getAge();
          }

          const gender = valueOf('gender');
          if (gender === 'female') {
               $('.femaleSection').show();
               $("#genderFemale").prop('checked', true);
               $('#breastfeedingYes, #pregYes').addClass('isRequired');
               if (valueOf('is_pregnant') === 'yes') {
                    $("#pregYes").prop('checked', true);
               } else if (valueOf('is_pregnant') === 'no') {
                    $("#pregNo").prop('checked', true);
               }
               if (valueOf('is_breastfeeding') === 'yes') {
                    $("#breastfeedingYes").prop('checked', true);
               } else if (valueOf('is_breastfeeding') === 'no') {
                    $("#breastfeedingNo").prop('checked', true);
               }
          } else if (gender === 'male' || gender === 'unreported') {
               $('.femaleSection').hide();
               $('input[name="breastfeeding"], input[name="patientPregnant"]').prop('checked', false);
               $('#breastfeedingYes, #pregYes').removeClass('isRequired');
               $(gender === 'male' ? "#genderMale" : "#genderUnreported").prop('checked', true);
          }

          // Only ever switched on here: a search must not make a held-back patient open to syncing
          if (valueOf('is_encrypted') === 'yes') {
               $("#encryptPII").val('yes');
          }

          fill("#dateOfArtInitiation", valueOf('treatment_initiated_date'));
          if (valueOf('current_regimen') !== '') {
               $("#artRegimen").val(valueOf('current_regimen')).trigger('change');
          }
     }

     function validateNow() {

          clearDatePlaceholderValues('input.date, input.dateTime');

          if ($('#isSampleRejected').val() == "yes") {
               $('.vlResult, #vlResult').removeClass('isRequired');
          }
          var dob = $("#dob").val();
          var age = $("#ageInYears").val();

          flag = deforayValidator.init({
               formId: 'vlRequestFormCameroon'
          });

          var isChecked = $("#ageUnreported").is(":checked");
          if (isChecked == false) {

               if (dob == "" && age == "") {
                    alert("<?= _translate("Please enter the Patient Date of Birth or Age", true); ?>");
                    return false;
               }
               if (String($("#dob").val() ?? '').trim() == '' && String($("#ageInYears").val() ?? '').trim() == '' && String($("#ageInMonths").val() ?? '').trim() == '') {
                    alert("<?= _translate("Please enter the Patient Date of Birth or Age", true); ?>");
                    return false;
               }
          }


          $('.isRequired').each(function() {
               ($(this).val() == '') ? $(this).css('background-color', '#FFFF99'): $(this).css('background-color', '#FFFFFF')
          });


          if (flag) {
               $.blockUI();
               document.getElementById('vlRequestFormCameroon').submit();
          }
     }

     $('#vlRequestFormCameroon').keypress((e) => {
          // Enter key corresponds to number 13
          if (e.which === 13) {
               e.preventDefault();
               //console.log('form submitted');
               validateNow() // Trigger the validateNow function
          }
     });
     // Handle Enter key specifically for select2 elements
     $(document).on('keydown', '.select2-container--open', function(e) {
          if (e.which === 13) {
               e.preventDefault(); // Prevent the default form submission
               validateNow() // Trigger the validateNow function
          }
     });

     function updateAgeInfo() {
          var isChecked = $("#ageUnreported").is(":checked");
          if (isChecked == true) {
               $("#dob").val("");
               $("#ageInYears").val("");
               $('#dob').prop('readonly', true);
               $('#ageInYears').prop('readonly', true);
               $('#dob').removeClass('isRequired');
               $('#ageInYears').removeClass('isRequired');
          } else {
               $('#dob').prop('readonly', false);
               $('#ageInYears').prop('readonly', false);
               $('#dob').addClass('isRequired');
               $('#ageInYears').addClass('isRequired');

          }
     }
</script>