<?php

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$arr = $general->getGlobalConfig();

if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'alphanumeric' || $arr['sample_code'] == 'MMYY' || $arr['sample_code'] == 'YY') {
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
$rKey = '';
if ($general->isSTSInstance()) {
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


$sKey = '';
$sFormat = '';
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
                    <form class="form-inline" method="post" name="cd4RequestFormRwd" id="cd4RequestFormRwd" autocomplete="off" action="cd4-add-request-helper.php">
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
                                                            <span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;"></span>
                                                            <input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" />
                                                       <?php } else { ?>
                                                            <label for="sampleCode">Sample ID <span class="mandatory">*</span></label>
                                                            <input type="text" class="form-control isRequired <?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" readonly="readonly" <?php echo $maxLength; ?> placeholder="<?= _htmlTranslate("Enter Sample ID"); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" style="width:100%;" />
                                                       <?php } ?>
                                                  </div>
                                             </div>
                                             <!-- BARCODESTUFF START -->
                                             <?php if (isset($global['bar_code_printing']) && $global['bar_code_printing'] != "off") { ?>
                                                  <div class="col-xs-3 col-md-3 pull-right">
                                                       <div class="">
                                                            <label for="printBarCode">Print Barcode Label <span class="mandatory">*</span> </label>
                                                            <input type="checkbox" class="" id="printBarCode" name="printBarCode" checked />
                                                       </div>
                                                  </div>
                                             <?php } ?>
                                             <!-- BARCODESTUFF END -->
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
                                                       <select class="form-control isRequired" id="facilityId" name="facilityId" title="<?= _htmlTranslate("Select a clinic/health center name"); ?>" style="width:100%;" onchange="getfacilityProvinceDetails(this),fillFacilityDetails();">
                                                            <option value=""> <?= _translate('-- Select --'); ?> </option>
                                                            <?php //echo $facility;
                                                            foreach ($healthFacilitiesAllColumns as $hFacility) {
                                                            ?>
                                                                 <option value="<?= _escapeRequestValue($hFacility['facility_id']); ?>" data-code="<?php echo $hFacility['facility_code']; ?>"><?php echo $hFacility['facility_name']; ?></option>
                                                            <?php
                                                            }
                                                            ?>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="facilityCode">Faility Code </label>
                                                       <input type="text" class="form-control" style="width:100%;" name="facilityCode" id="facilityCode" placeholder="<?= _htmlTranslate("Clinic/Health Center Code"); ?>" title="<?= _htmlTranslate("Enter clinic/health center code"); ?>">
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row facilityDetails" style="display:none;">
                                             <div class="col-xs-2 col-md-2 femails" style="display:none;"><strong>Clinic Email(s) -</strong></div>
                                             <div class="col-xs-2 col-md-2 femails facilityEmails" style="display:none;"></div>
                                             <div class="col-xs-2 col-md-2 fmobileNumbers" style="display:none;"><strong>Clinic Mobile No.(s) -</strong></div>
                                             <div class="col-xs-2 col-md-2 fmobileNumbers facilityMobileNumbers" style="display:none;"></div>
                                             <div class="col-xs-2 col-md-2 fContactPerson" style="display:none;"><strong>Clinic Contact Person -</strong></div>
                                             <div class="col-xs-2 col-md-2 fContactPerson facilityContactPerson" style="display:none;"></div>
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
                                                            <?= $general->generateSelectOptions($testingLabs, null, '-- Select --'); ?>
                                                       </select>
                                                  </div>
                                             </div>

                                             <!----  <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="facilityCode">Implementing Partner </label>
                                                       <select class="form-control" name="implementingPartner" id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
                                                            <option value=""> -- Select -- </option>
                                                            < ?php
                                                            foreach ($implementingPartnerList as $implementingPartner) {
                                                            ?>
                                                                 <option value="< ?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>"><?= $implementingPartner['i_partner_name']; ?></option>
                                                            < ?php } ?>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="">
                                                       <label for="labId">Funding Partner</label>
                                                       <select class="form-control" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate("Select the funding source"); ?>" style="width:100%;">
                                                            <option value=""> -- Select -- </option>
                                                            < ?php
                                                            foreach ($fundingSourceList as $fundingSource) {
                                                            ?>
                                                                 <option value="< ?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>"><?= $fundingSource['funding_source_name']; ?></option>
                                                            < ?php } ?>
                                                       </select>
                                                  </div>
                                             </div>--->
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
                                                            <option value="no" selected='selected'><?= _translate('No'); ?></option>
                                                            <option value="yes"><?= _translate('Yes'); ?></option>
                                                       </select>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="artNo">Unique ART No. <span class="mandatory">*</span></label>
                                                       <input type="text" name="artNo" id="artNo" class="form-control isRequired patientId" placeholder="<?= _htmlTranslate("Enter ART Number"); ?>" title="<?= _htmlTranslate("Enter the ART number"); ?>" onchange="showPatientIfKnown('form-cd4.patient-art-no', this)" />
                                                       <span class="artNoGroup" id="artNoGroup"></span>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="dob">Date of Birth <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                       <input type="text" name="dob" id="dob" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired requiredWithoutAge" : ''; ?>" placeholder="<?= _htmlTranslate("Enter DOB"); ?>" title="<?= _htmlTranslate("Enter the Date of Birth"); ?>" onchange="getAge();checkARTInitiationDate();" />
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="ageInYears">If DOB unknown, Age in Year(s) </label>
                                                       <input type="text" name="ageInYears" id="ageInYears" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Year(s)"); ?>" title="Enter age in years" />
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="ageInMonths">If Age
                                                            < 1, Age in Month(s) </label> <input type="text" name="ageInMonths" id="ageInMonths" class="form-control forceNumeric" maxlength="2" placeholder="<?= _htmlTranslate("Age in Month(s)"); ?>" title="Enter age in months" />
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientFirstName">Patient Name / Code </label>
                                                       <input type="text" name="patientFirstName" id="patientFirstName" class="form-control" placeholder="<?= _htmlTranslate("Enter Patient Name"); ?>" title="Enter patient name" />
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="gender"><?= _translate("Sex"); ?> <span class="mandatory">*</span></label><br>
                                                       <label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" class="isRequired" id="genderMale" name="gender" value="male" title="<?= _htmlTranslate("Select sex"); ?>">Male
                                                       </label>&nbsp;&nbsp;
                                                       <label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" id="genderFemale" name="gender" value="female" title="<?= _htmlTranslate("Select sex"); ?>">Female
                                                       </label>&nbsp;&nbsp;
                                                       <!-- <label class="radio-inline" style="margin-left:0px;">
                                                            <input type="radio" class="" id="genderUnreported" name="gender" value="unreported" title="<?= _htmlTranslate("Select sex"); ?>">Unreported
                                                       </label>-->
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientPhoneNumber">Phone Number</label>
                                                       <input type="text" name="patientPhoneNumber" id="patientPhoneNumber" class="form-control phone-number" maxlength="15" placeholder="<?= _htmlTranslate("Enter Phone Number"); ?>" title="Enter phone number" />
                                                  </div>
                                             </div>
                                        </div>
                                        <div class="row femaleSection" style="display:none;">
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="patientPregnant">Is Patient Pregnant? <span class="mandatory">*</span></label><br>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="" id="pregYes" name="patientPregnant" value="yes" title="<?= _htmlTranslate("Select whether the patient is pregnant"); ?>"> Yes
                                                       </label>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="" id="pregNo" name="patientPregnant" value="no"> No
                                                       </label>
                                                  </div>
                                             </div>
                                             <div class="col-xs-3 col-md-3">
                                                  <div class="form-group">
                                                       <label for="breastfeeding">Is Patient Breastfeeding? <span class="mandatory">*</span></label><br>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="" id="breastfeedingYes" name="breastfeeding" value="yes" title="<?= _htmlTranslate("Select whether the patient is breastfeeding"); ?>"> Yes
                                                       </label>
                                                       <label class="radio-inline">
                                                            <input type="radio" class="" id="breastfeedingNo" name="breastfeeding" value="no"> No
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
                                                            <input type="text" class="form-control isRequired dateTime" style="width:100%;" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Sample Collection Date"); ?>" title="<?= _htmlTranslate("Select sample collection date"); ?>" onchange="generateSampleCode(); checkCollectionDate(this.value);">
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
                                                                      <option <?= $selected; ?> value="<?= _escapeRequestValue($name['sample_id']); ?>"><?= $name['sample_name']; ?></option>
                                                                 <?php } ?>
                                                            </select>
                                                       </div>
                                                  </div>

                                                  <div class="col-xs-3 col-md-3">
                                                       <div class="form-group">
                                                            <label for="">Is sample re-ordered as part of corrective action? <span class="mandatory">*</span></label>
                                                            <select name="isSampleReordered" id="isSampleReordered" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" title="<?= _htmlTranslate("Select whether the sample is reordered"); ?>">
                                                                 <option value=""> -- Select -- </option>
                                                                 <option value="yes">Yes</option>
                                                                 <option value="no">No</option>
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
                                                                      <option value="yes">Yes</option>
                                                                      <option value="no">No</option>
                                                                 </select>
                                                            </div>
                                                       </div>
                                                  </div>

                                                  <div class="row ARTSection" style="display:none;">
                                                       <div class="col-xs-3 col-md-3">
                                                            <div class="form-group">
                                                                 <label for="arvAdherence">ARV Adherence <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                 <select name="arvAdherence" id="arvAdherence" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" title="<?= _htmlTranslate("Select adherence"); ?>">
                                                                      <option value=""> -- Select -- </option>
                                                                      <option value="good">Good >= 95%</option>
                                                                      <option value="fair">Fair (85-94%)</option>
                                                                      <option value="poor">Poor < 85%</option>
                                                                      <option value="no_information_provided">No Information Provided</option>
                                                                 </select>
                                                            </div>
                                                       </div>
                                                       <div class="col-xs-3 col-md-3">
                                                            <div class="form-group">
                                                                 <label for="">Date of Treatment Initiation</label>
                                                                 <input type="text" class="form-control date" name="dateOfArtInitiation" id="dateOfArtInitiation" placeholder="<?= _htmlTranslate("Date of Treatment Initiation"); ?>" title="Date of treatment initiation" style="width:100%;" onchange="checkARTInitiationDate();">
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
                                                                                          <option value="<?= _escapeRequestValue($regimen['art_code']); ?>"><?php echo $regimen['art_code']; ?></option>
                                                                                <?php
                                                                                     }
                                                                                }
                                                                                ?>
                                                                           </optgroup>
                                                                      <?php }
                                                                      if ($general->isLISInstance() === false) { ?>
                                                                           <!-- <option value="other">Other</option> -->
                                                                      <?php } ?>
                                                                      <option value="no_information_provided">No Information Provided</option>

                                                                 </select>
                                                                 <input type="text" class="form-control newArtRegimen" name="newArtRegimen" id="newArtRegimen" placeholder="<?= _htmlTranslate("ART Regimen"); ?>" title="<?= _htmlTranslate("Enter the ART regimen"); ?>" style="width:100%;display:none;margin-top:2px;">
                                                            </div>
                                                       </div>
                                                       <div class="col-xs-3 col-md-3">
                                                            <div class="form-group">
                                                                 <label for="">Date of Initiation of Current Regimen<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                 <input type="text" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" style="width:100%;" name="regimenInitiatedOn" id="regimenInitiatedOn" placeholder="<?= _htmlTranslate("Current Regimen Initiated On"); ?>" title="<?= _htmlTranslate("Enter current regimen initiated on"); ?>">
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
                                                                                <input type="radio" class="isRequired" id="baselineInitiation" name="reasonForCD4Testing" value="baselineInitiation" title="<?= _htmlTranslate("Select the CD4 testing indication"); ?>" onclick="showTesting('baselineInitiation');">
                                                                                <strong>Baseline at ART initiation or re-initiation</strong>
                                                                           </label>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row baselineInitiation hideTestData well" style="display:none;">
                                                            <div class="col-md-4">
                                                                 <label class="col-lg-5 control-label">Last CD4 date</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control date viralTestData" id="baselineInitiationLastCD4Date" name="baselineInitiationLastCd4Date" placeholder="<?= _htmlTranslate("Last CD4 date"); ?>" title="<?= _htmlTranslate("Select the last CD4 date"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="baselineInitiationLastCd4Result" class="col-lg-5 control-label"> Absolute value & Percentage :</label>
                                                                 <div class="col-lg-7">
                                                                      <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData input-sm" id="baselineInitiationLastCd4Result" name="baselineInitiationLastCd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" />(cells/ml)</div>
                                                                      <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData input-sm" id="baselineInitiationLastCd4ResultPercentage" name="baselineInitiationLastCd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" /></div>
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="baselineInitiationLastCd4Result" class="col-lg-5 control-label">CrAg Result</label>
                                                                 <div class="col-lg-7">
                                                                      <div class="col-lg-7">
                                                                           <select class="form-control viralTestData" id="baselineInitiationLastCrAgResult" name="baselineInitiationLastCrAgResult" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                                <option value="">--Select--</option>
                                                                                <option value="positive">Positive</option>
                                                                                <option value="negative">Negative</option>
                                                                                <option value="intermediate">Indeterminate</option>
                                                                                <option value="testNotDone">Test not done</option>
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
                                                                                <input type="radio" class="" id="assessmentAHD" name="reasonForCD4Testing" value="assessmentAHD" title="<?= _htmlTranslate("Select the CD4 testing indication"); ?>" onclick="showTesting('assessmentAHD');">
                                                                                <strong>Assessment for Advanced HIV Disease (AHD)</strong>
                                                                           </label>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row assessmentAHD hideTestData well" style="display: none;margin-bottom:20px;">
                                                            <div class="col-md-4">
                                                                 <label class="col-lg-5 control-label">Last CD4 date</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control date viralTestData" id="assessmentAHDLastCD4Date" name="assessmentAHDLastCd4Date" placeholder="<?= _htmlTranslate("Last CD4 date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="assessmentAHDLastCrAgResult" class="col-lg-5 control-label">Absolute value & Percentage</label>
                                                                 <div class="col-lg-7">
                                                                      <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="assessmentAHDLastCd4Result" name="assessmentAHDLastCd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" />(cells/ml)</div>
                                                                      <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="assessmentAHDLastCd4ResultPercentage" name="assessmentAHDLastCd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" /></div>
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="assessmentAHDLastCd4Result" class="col-lg-5 control-label">CrAg Result</label>
                                                                 <div class="col-lg-7">
                                                                      <div class="col-lg-7">
                                                                           <select class="form-control viralTestData" id="assessmentAHDLastCrAgResult" name="assessmentAHDLastCrAgResult" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                                <option value="">--Select--</option>
                                                                                <option value="positive">Positive</option>
                                                                                <option value="negative">Negative</option>
                                                                                <option value="intermediate">Indeterminate</option>
                                                                                <option value="testNotDone">Test not done</option>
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
                                                                                <input type="radio" class="" id="treatmentCoinfection" name="reasonForCD4Testing" value="treatmentCoinfection" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" onclick="showTesting('treatmentCoinfection');">
                                                                                <strong>Treatment follow up of TB-HIV co-infection </strong>
                                                                           </label>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row treatmentCoinfection hideTestData well" style="display:none;">
                                                            <div class="col-md-4">
                                                                 <label class="col-lg-5 control-label">Last CD4 date</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control date viralTestData" id="treatmentCoinfectionLastCD4Date" name="treatmentCoinfectionLastCd4Date" placeholder="<?= _htmlTranslate("Select Last VL Date"); ?>" title="<?= _htmlTranslate("Select Last VL Date"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="treatmentCoinfectionLastCd4Result" class="col-lg-5 control-label">Absolute value & Percentage</label>
                                                                 <div class="col-lg-7">
                                                                      <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="treatmentCoinfectionLastCd4Result" name="treatmentCoinfectionLastCd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" />(cells/ml)</div>
                                                                      <div class="col-xs-6"><input type="text" class="form-control forceNumeric viralTestData" id="treatmentCoinfectionLastCd4ResultPercentage" name="treatmentCoinfectionLastCd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter CD4 Result"); ?>" /></div>
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="assessmentAHDLastCd4Result" class="col-lg-5 control-label">CrAg Result</label>
                                                                 <div class="col-lg-7">
                                                                      <div class="col-lg-7">
                                                                           <select class="form-control viralTestData" id="treatmentCoinfectionLastCrAgResult" name="treatmentCoinfectionLastCrAgResult" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                                <option value="">--Select--</option>
                                                                                <option value="positive">Positive</option>
                                                                                <option value="negative">Negative</option>
                                                                                <option value="intermediate">Indeterminate</option>
                                                                                <option value="testNotDone">Test not done</option>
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
                                                                                     <input type="radio" class="" id="recencyTest" name="reasonForCD4Testing" value="recency" title="<?= _htmlTranslate("Select the viral load testing indication"); ?>" onclick="showTesting('recency')">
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
                                                                      <input type="text" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="reqClinician" name="reqClinician" placeholder="<?= _htmlTranslate("Requesting Clinician Name"); ?>" title="<?= _htmlTranslate("Enter request clinician"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="reqClinicianPhoneNumber" class="col-lg-5 control-label">Phone Contact <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control phone-number <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="reqClinicianPhoneNumber" name="reqClinicianPhoneNumber" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter request clinician phone number"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label class="col-lg-5 control-label" for="requestDate">Date Requested <?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control date <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="requestDate" name="requestDate" placeholder="<?= _htmlTranslate("Request Date"); ?>" title="<?= _htmlTranslate("Select request date"); ?>" />
                                                                 </div>
                                                            </div>
                                                       </div>
                                                       <div class="row">
                                                            <div class="col-md-4">
                                                                 <label for="cd4FocalPerson" class="col-lg-5 control-label">CD4 Focal Person at Transport Transit site (DH):<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="cd4FocalPerson" name="cd4FocalPerson" placeholder="<?= _htmlTranslate("CD4 focal person's name"); ?>" title="<?= _htmlTranslate("Enter the CD4 focal person's name"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label for="cd4FocalPersonPhoneNumber" class="col-lg-5 control-label"> Phone Contact<?php echo ($general->isSTSInstance()) ? "<span class='mandatory'>*</span>" : ''; ?></label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control phone-number <?php echo ($general->isSTSInstance()) ? "isRequired" : ''; ?>" id="cd4FocalPersonPhoneNumber" name="cd4FocalPersonPhoneNumber" maxlength="<?= $maxPhoneLength; ?>" placeholder="<?= _htmlTranslate("Phone Number"); ?>" title="<?= _htmlTranslate("Enter phone number"); ?>" />
                                                                 </div>
                                                            </div>
                                                            <div class="col-md-4">
                                                                 <label class="col-lg-5 control-label" for="emailHf">Email for HF Lab results</label>
                                                                 <div class="col-lg-7">
                                                                      <input type="text" class="form-control isEmail" id="emailHf" name="emailHf" placeholder="<?= _htmlTranslate("Email for HF"); ?>" title="<?= _htmlTranslate("Enter email for hf"); ?>" />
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
                                                                                     <option value="<?= _escapeRequestValue($mName['machine_name'] . '##' . $mName['lower_limit'] . '##' . $mName['higher_limit'] . '##' . $mName['instrument_id']); ?>"><?php echo $mName['machine_name']; ?></option>
                                                                                <?php } ?>
                                                                           </select>
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="sampleReceivedDate">Date Sample Received at Testing Lab </label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control dateTime" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Sample Received Date"); ?>" title="<?= _htmlTranslate("Select sample received date"); ?>" <?php echo $labFieldDisabled; ?> />
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <div class="row">
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="sampleTestingDateAtLab">Sample Testing Date </label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control dateTime" id="sampleTestingDateAtLab" name="sampleTestingDateAtLab" placeholder="<?= _htmlTranslate("Sample Testing Date"); ?>" title="<?= _htmlTranslate("Select sample testing date"); ?>" <?php echo $labFieldDisabled; ?> onchange="checkSampleTestingDate();" />
                                                                      </div>
                                                                 </div>

                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="reviewedBy">Tested By </label>
                                                                      <div class="col-lg-7">
                                                                           <select name="testedBy" id="testedBy" class="select2 form-control" title="<?= _htmlTranslate("Select tested by"); ?>" style="width: 100%;">
                                                                                <?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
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
                                                                                <option value="yes">Yes</option>
                                                                                <option value="no">No</option>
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
                                                                                                    <option value="<?= _escapeRequestValue($reject['rejection_reason_id']); ?>"><?= $reject['rejection_reason_name']; ?></option>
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
                                                                           <input class="form-control date rejection-date" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>" title="<?= _htmlTranslate("Select rejection date"); ?>" />
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <div class="row">
                                                                 <div class="col-md-6 cd4Result">
                                                                      <label class="col-lg-5 control-label" for="cd4Result">Sample Results (CD4 count -Absolute value): </label>
                                                                      <div class="col-lg-7 resultInputContainer">
                                                                           <input class="form-control" id="cd4Result" name="cd4Result" placeholder="<?= _htmlTranslate("CD4 Result"); ?>" title="<?= _htmlTranslate("Enter the CD4 result"); ?>" style="width:100%;" onchange="getCrAgResults(this.value);" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6 cd4Result">
                                                                      <label class="col-lg-5 control-label" for="cd4ResultPercentage">Sample Results (Percentage) :</label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control" id="cd4ResultPercentage" name="cd4ResultPercentage" placeholder="<?= _htmlTranslate("CD4 result (%)"); ?>" title="<?= _htmlTranslate("Enter the CD4 result as a percentage"); ?>" style="width:100%;" />
                                                                      </div>
                                                                 </div>
                                                            </div>

                                                            <div class="row crAgResults" style="display:none;">
                                                                 <div class="col-md-6 cd4Result">
                                                                      <label class="col-lg-5 control-label" for="cd4Result">CrAg test Result (If CD4 Count <= 200)</label>
                                                                                <div class="col-lg-7">
                                                                                     <select class="form-control" id="crAgResults" name="crAgResults" placeholder="<?= _htmlTranslate("CrAg test result"); ?>" title="<?= _htmlTranslate("Select the CrAg test result"); ?>" style="width:100%;">
                                                                                          <option value="">--Select--</option>
                                                                                          <option value="positive">Positive</option>
                                                                                          <option value="negative">Negative</option>
                                                                                          <option value="intermediate">Indeterminate</option>
                                                                                          <option value="testNotDone">Test not done</option>
                                                                                     </select>
                                                                                </div>
                                                                 </div>
                                                            </div>

                                                            <div class="row">

                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="approvedOnDateTime">Approved On </label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" name="approvedOnDateTime" id="approvedOnDateTime" class="dateTime form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>" title="<?= _htmlTranslate("Enter the approval date"); ?>" />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="approvedBy">Approved By </label>
                                                                      <div class="col-lg-7">
                                                                           <select name="approvedBy" id="approvedBy" class="form-control" title="<?= _htmlTranslate("Select approved by"); ?>" <?php echo $labFieldDisabled; ?>>
                                                                                <option value="">-- Select --</option>
                                                                                <?php foreach ($userInfo as $userId => $userName) { ?>
                                                                                     <option value="<?= htmlspecialchars((string) $userId); ?>"><?= htmlspecialchars((string) $userName); ?></option>
                                                                                <?php } ?>
                                                                           </select>
                                                                      </div>
                                                                 </div>
                                                            </div>
                                                            <div class="row">
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="resultDispatchedOn">Date Results Dispatched </label>
                                                                      <div class="col-lg-7">
                                                                           <input type="text" class="form-control dateTime" id="resultDispatchedOn" name="resultDispatchedOn" placeholder="<?= _htmlTranslate("Result Dispatched Date"); ?>" title="<?= _htmlTranslate("Select result dispatched date"); ?>" <?php echo $labFieldDisabled; ?> />
                                                                      </div>
                                                                 </div>
                                                                 <div class="col-md-6">
                                                                      <label class="col-lg-5 control-label" for="labComments">Lab Tech. Comments </label>
                                                                      <div class="col-lg-7">
                                                                           <textarea class="form-control" name="labComments" id="labComments" placeholder="<?= _htmlTranslate("Lab comments"); ?>" <?php echo $labFieldDisabled; ?>></textarea>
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
                                             <a class="btn btn-primary btn-disabled" href="javascript:void(0);" onclick="validateNow('save');return false;"><?= _htmlTranslate("Save"); ?></a>
                                             <input type="hidden" name="saveNext" id="saveNext" />
                                             <?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
                                                  <input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat" value="<?= _escapeRequestValue($sFormat); ?>" />
                                                  <input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
                                             <?php } ?>
                                             <input type="hidden" name="cd4SampleId" id="cd4SampleId" value="" />
                                             <input type="hidden" name="provinceId" id="provinceId" />
                                             <a class="btn btn-primary btn-disabled" href="javascript:void(0);" onclick="validateNow('next');return false;"><?= _htmlTranslate("Save and Next"); ?></a>
                                             <a href="/cd4/requests/cd4-requests.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
                                        </div>
                                        <input type="hidden" id="selectedSample" value="" name="selectedSample" class="" />
                                        <input type="hidden" name="countryFormId" id="countryFormId" value="<?= _escapeRequestValue($arr['vl_form']); ?>" />

                    </form>
               </div>
     </section>
</div>
<?= CommonService::barcodeScripts(); ?>
<script>
     let provinceName = true;
     let facilityName = true;

     $(document).ready(function() {
          Utilities.autoSelectSingleOption('facilityId');
          Utilities.autoSelectSingleOption('specimenType');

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


     function showTesting(chosenClass) {
          $(".viralTestData").val('');
          $(".hideTestData").hide();
          $("." + chosenClass).show();
          if ($("#selectedSample").val() != "") {
               patientInfo = JSON.parse($("#selectedSample").val());

               if (String(patientInfo['sample_tested_datetime'] ?? '').trim() != '') {
                    $("#baselineInitiationLastCD4Date").val(String(patientInfo['sample_tested_datetime'] ?? '').trim());
                    $("#treatmentCoinfectionLastCD4Date").val(String(patientInfo['sample_tested_datetime'] ?? '').trim());
                    $("#assessmentAHDLastCD4Date").val(String(patientInfo['sample_tested_datetime'] ?? '').trim());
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
               //}
               generateSampleCode();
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

     function generateSampleCode() {
          var sDate = $("#sampleCollectionDate").val();
          if (sDate != '') {
               $.post("/cd4/requests/generate-sample-code.php", {
                         sampleCollectionDate: sDate
                    },
                    function(data) {
                         var sCodeKey = JSON.parse(data);
                         $("#sampleCode").val(sCodeKey.sampleCode);
                         $("#sampleCodeInText").html(sCodeKey.sampleCode);
                         $("#sampleCodeFormat").val(sCodeKey.sampleCodeFormat);
                         $("#sampleCodeKey").val(sCodeKey.maxId);
                    });
          }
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

     function validateNow(nextStep) {

          $("#saveNext").val(nextStep);

          let formId = 'cd4RequestFormRwd';

          $("#provinceId").val($("#province").find(":selected").attr("data-province-id"));
          var format = '<?php echo _jsStringEscape($arr['sample_code']); ?>';
          var sCodeLentgh = $("#sampleCode").val();

          var minLength = '<?php echo _jsStringEscape($arr['min_length']); ?>';
          if ((format == 'alphanumeric' || format == 'numeric') && sCodeLentgh.length < minLength && sCodeLentgh != '') {
               alert("Sample ID length must be a minimum length of " + minLength + " characters");
               return false;
          }

          if (String($("#dob").val() ?? '').trim() == '' && String($("#ageInYears").val() ?? '').trim() == '' && String($("#ageInMonths").val() ?? '').trim() == '') {
               alert("<?= _translate("Please enter the Patient Date of Birth or Age", true); ?>");
               return false;
          }

          requireDobWithoutAge();
          flag = deforayValidator.init({
               formId: formId
          });

          $('.isRequired').each(function() {
               ($(this).val() == '') ? $(this).css('background-color', '#FFFF99'): $(this).css('background-color', '#FFFFFF')
          });

          if (flag) {
               $('.btn-disabled').attr('disabled', 'yes');
               $(".btn-disabled").prop("onclick", null).off("click");
               $.blockUI();
               insertSampleCode(formId);
          }
     }

     function setPatientDetails(pDetails) {
          var patientArray = JSON.parse(pDetails);
          // Only ever switched on: a pick must not undo the choice to encrypt
          if (patientArray['is_encrypted'] === 'yes') {
               $("#encryptPII").val('yes');
          }
          const pick = patientPick(pDetails, patientArray['patient_art_no']);
          if (pick === 'repeated') {
               fillBlankDetails(patientArray);
               return;
          }
          $("#selectedSample").val(pDetails);
          if (pick === 'another') {
               // Nothing of the earlier patient may stay behind
               clearPickedPatient(patientArray['patient_art_no']);
               $('#breastfeedingYes, #pregYes').removeClass('isRequired');
               $('.femaleSection').hide();
          }
          if (String(patientArray['name'] ?? '').trim() != '') {
               $("#patientFirstName").val(String(patientArray['name']).trim());
          }
          if (String(patientArray['mobile'] ?? '').trim() != '') {
               $("#patientPhoneNumber").val(patientArray['mobile']);
          }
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

          // The treatment fields are hidden until this question is answered with yes
          if (['treatment_initiated_date', 'current_regimen'].some(key => String(patientArray[key] ?? '').trim() != '') &&
               !$("#isPatientInitiatedOnArt").val()) {
               $("#isPatientInitiatedOnArt").val('yes').trigger('change');
          }
          if (String(patientArray['treatment_initiated_date'] ?? '').trim() != '') {
               $("#dateOfArtInitiation").val(String(patientArray['treatment_initiated_date'] ?? '').trim());
          }

          if (String(patientArray['current_regimen'] ?? '').trim() != '') {
               $("#artRegimen").val(String(patientArray['current_regimen'] ?? '').trim());
               $('#artRegimen').trigger('change');
          }

     }
</script>