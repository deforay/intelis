<?php

// imported in add-vl-request.php based on country in global config

use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);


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
$facility = $general->generateSelectOptions($healthFacilities, null, _translate("-- Select --"));

//get ART list
$aQuery = "SELECT * from r_vl_art_regimen WHERE art_status like 'active' ORDER by parent_art ASC, art_code ASC";
$aResult = $db->query($aQuery);

$sKey = '';
$sFormat = '';


?>

<style>
	.translate-content {
		color: #0000FF;
		font-size: 12.5px;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-pen-to-square"></em> <?= _htmlTranslate("VIRAL LOAD LABORATORY REQUEST FORM"); ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
			<li class="active"><?= _htmlTranslate("Add VL Request"); ?></li>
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
				<form class="form-horizontal" method="post" name="addVlRequestForm" id="addVlRequestForm"
					autocomplete="off" action="add-vl-request-helper.php">
					<div class="box-body">
						<div class="box box-default">
							<div class="box-body">
								<div class="box-header with-border">
									<h3 class="box-title">1. Réservé à la structure de soins</h3>
								</div>
								<div class="box-header with-border">
									<h3 class="box-title">Information sur la structure de soins</h3>

								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<?php if ($general->isSTSInstance()) { ?>
											<td><label for="sampleCode">Échantillon ID </label></td>
											<td>
												<span id="sampleCodeInText"
													style="width:100%;border-bottom:1px solid #333;"></span>
												<input type="hidden" id="sampleCode" name="sampleCode" />
											</td>
										<?php } else { ?>
											<td><label for="sampleCode">Échantillon ID </label><span
													class="mandatory">*</span></td>
											<td>
												<input type="text" class="form-control isRequired" id="sampleCode"
													name="sampleCode" readonly placeholder="<?= _htmlTranslate("Sample ID"); ?>"
													title="<?= _htmlTranslate("Enter the sample ID"); ?>" style="width:100%;" />
											</td>
										<?php } ?>
										<td><label for="serialNo">
												<?= _translate("Recency ID"); ?>
											</label></td>
										<td><input type="text" class="form-control" id="serialNo" name="serialNo"
												placeholder="<?= _htmlTranslate("Recency ID"); ?>"
												title="<?= _htmlTranslate("Recency ID"); ?>" style="width:100%;" /></td>
										<td></td>
										<td></td>
									</tr>
									<tr>
										<td><label for="province"><?= _translate("Province"); ?> </label><span
												class="mandatory">*</span></td>
										<td>
											<select class="form-control isRequired" name="province" id="province"
												title="<?= _htmlTranslate("Select province"); ?>" onchange="getfacilityDetails(this);"
												style="width:100%;">
												<?php echo $province; ?>
											</select>
										</td>
										<td><label for="district">Zone de santé </label><span class="mandatory">*</span>
										</td>
										<td>
											<select class="form-control isRequired" name="district" id="district"
												title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;"
												onchange="getfacilityDistrictwise(this);">
												<option value=""><?= _translate("-- Select --"); ?> </option>
											</select>
										</td>
										<td><label for="facilityId">POINT DE COLLECT </label><span
												class="mandatory">*</span>
										</td>
										<td>
											<select class="form-control isRequired " name="facilityId" id="facilityId"
												title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;"
												onchange="getfacilityProvinceDetails(this);">
												<?php echo $facility; ?>
											</select>
										</td>
									</tr>
									<tr>
										<td><label for="reqClinician">Demandeur <span class="mandatory">*</span></label>
										</td>
										<td>
											<input type="text" class="form-control isRequired" id="reqClinician"
												name="reqClinician" placeholder="<?= _htmlTranslate("Requester"); ?>"
												title="<?= _htmlTranslate("Enter requesting clinician name"); ?>"
												style="width:100%;" />
										</td>
										<td><label for="reqClinicianPhoneNumber">Téléphone <span
													class="mandatory">*</span></label></td>
										<td>
											<input type="text" class="form-control phone-number isRequired"
												id="reqClinicianPhoneNumber" name="reqClinicianPhoneNumber"
												placeholder="<?= _htmlTranslate("Phone number"); ?>"
												title="<?= _htmlTranslate("Enter phone number"); ?>"
												style="width:100%;" />
										</td>
										<td><label for="implementingPartner">Partnaire d'appui <span
													class="mandatory">*</span></label></td>
										<td>
											<!-- <input type="text" class="form-control" id="supportPartner" name="supportPartner" placeholder="<?= _htmlTranslate("Support partner"); ?>" title="<?= _htmlTranslate("Enter the support partner"); ?>" style="width:100%;"/> -->
											<select class="form-control select2 isRequired" name="implementingPartner"
												id="implementingPartner"
												title="<?= _htmlTranslate("Select implementing partner"); ?>"
												style="width:100%;">
												<option value=""><?= _translate("-- Select --"); ?> </option>
												<?php
												foreach ($implementingPartnerList as $implementingPartner) {
													?>
													<option
														value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>">
														<?= $implementingPartner['i_partner_name']; ?>
													</option>
												<?php } ?>
											</select>
										</td>
									</tr>
									<tr>
										<td><label for="">Date de la demande <span class="mandatory">*</span></label>
										</td>
										<td>
											<input type="text" class="form-control date isRequired" id="dateOfDemand"
												name="dateOfDemand"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the request date"); ?>" style="width:100%;" />
										</td>
										<td><label for="fundingSource">Source de financement<span
													class="mandatory">*</span> </label></td>
										<td>
											<select class="form-control isRequired" name="fundingSource"
												id="fundingSource" title="<?= _htmlTranslate("Select the funding source"); ?>"
												style="width:100%;">
												<option value=""><?= _translate("-- Select --"); ?> </option>
												<?php
												foreach ($fundingSourceList as $fundingSource) {
													?>
													<option
														value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>">
														<?= $fundingSource['funding_source_name']; ?>
													</option>
												<?php } ?>
											</select>
										</td>
										<td><label for="labId">Nom du laboratoire <span
													class="mandatory">*</span></label> </td>
										<td>
											<select name="labId" id="labId" class="form-control isRequired"
												title="<?= _htmlTranslate("Select the laboratory"); ?>" style="width:100%;">
												<?= $general->generateSelectOptions($testingLabs, null, '-- Sélectionner --'); ?>
											</select>
										</td>
									</tr>
								</table>
								<div class="box-header with-border">
									<h3 class="box-title">Information sur le patient </h3>&nbsp;&nbsp;&nbsp;
									<input style="width:30%;" type="text" name="artPatientNo" id="artPatientNo"
										placeholder="<?= _htmlTranslate("Patient code"); ?>"
										title="<?= _htmlTranslate("Enter the Patient ID"); ?>" />&nbsp;&nbsp;
									<a style="margin-top:-0.35%;" href="javascript:void(0);"
										class="btn btn-default btn-sm" onclick="showPatientList();"><em
											class="fa-solid fa-magnifying-glass"></em>
										<?= _translate("Search"); ?>
									</a><span id="showEmptyResult"
										style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;
											<?= _translate("No Patient Found"); ?>
										</strong></span>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr class="encryptPIIContainer">
										<th scope="row" style="width:15% !important"><label
												for="childId"><?= _translate('Encrypt PII'); ?> </label></th>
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
										<td style="width: 15% !important;"><label for="artNo">Code du Patient <span
													class="mandatory">*</span></label>
										</td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control isRequired patientId" id="artNo"
												name="artNo" placeholder="<?= _htmlTranslate("Patient code"); ?>"
												title="<?= _htmlTranslate("Enter the Patient ID"); ?>"
												onchange="showPatientIfKnown('form-vl.patient-art-no', this)" />
											<span class="artNoGroup" id="artNoGroup"></span>
										</td>
										<td style="width: 15% !important;"><label for="">Date de naissance <span
													class="mandatory">*</span></label></td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control date isRequired" id="dob" name="dob"
												placeholder="<?= _htmlTranslate("Enter the Date of Birth"); ?>"
												title="<?= _htmlTranslate("Enter the Date of Birth"); ?>"
												onchange="getAge();checkARTInitiationDate();" />
										</td>
									</tr>
									<tr>
										<td style="width: 15% !important;"><label for="ageInYears">Âge en années <span
													class="mandatory">*</span></label></td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control forceNumeric isRequired"
												id="ageInYears" name="ageInYears" placeholder="<?= _htmlTranslate("Years"); ?>"
												title="<?= _htmlTranslate("Enter Patient age") ?>"
												onchange="clearDOB(this.value);" />
										</td>
										<td style="width:15% !important;"><label for="ageInMonths">Âge en mois </label>
										</td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control forceNumeric" id="ageInMonths"
												name="ageInMonths" placeholder="<?= _htmlTranslate("Months"); ?>" title="<?= _htmlTranslate("Enter the age in months"); ?>"
												onchange="clearDOB(this.value);" />
										</td>
									</tr>
									<tr>
										<td style="width: 15% !important;"><label for="sex">Sexe<span
													class="mandatory">*</span>
											</label></td>
										<td style="width: 35% !important;">
											<!--<label class="radio-inline" style="padding-left:17px !important;margin-left:0;">M</label>
											<label class="radio-inline" style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="" id="genderMale" name="gender" value="male" title="<?= _htmlTranslate("Select sex"); ?>">
											</label>
											<label class="radio-inline" style="padding-left:17px !important;margin-left:0;">F</label>
											<label class="radio-inline" style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="" id="genderFemale" name="gender" value="female" title="<?= _htmlTranslate("Select sex"); ?>">
											</label>
											<label class="radio-inline" style="padding-left:17px !important;margin-left:0;">KP</label>
											<label class="radio-inline" style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="" id="genderKp" name="gender" value="kp" title="<?= _htmlTranslate("Select sex"); ?>">
											</label> -->
											<select name="gender" id="gender" class="form-control isRequired"
												title="<?= _htmlTranslate("Select sex"); ?>">
												<option value=""><?= _translate("-- Select --"); ?></option>
												<option value="male"><?= _translate("M"); ?></option>
												<option value="female"><?= _translate("F"); ?></option>
											</select>
										</td>
										<!-- <td style="width: 15% !important;"><label>KP </label></td>
										<td style="width: 35% !important;">
											<select class="form-control" name="keyPopulation" id="keyPopulation" title="<?= _htmlTranslate('Select KP'); ?>">

											</select>
										</td> -->
									</tr>
									<tr class="femaleSection" style="display:none;">
										<td style="width:10% !important;"><strong>Si Femme : </strong></td>
										<td style="width:20% !important;">
											<label for="breastfeeding">Allaitante ?<span class="mandatory"
													style="display:none;">*</span></label>
											<select class="form-control" id="breastfeeding" name="breastfeeding"
												title="<?= _htmlTranslate('Select Allaitante'); ?>">
												<option value=""> -- Select -- </option>
												<option id="breastfeedingYes" value="yes">Oui</option>
												<option id="breastfeedingNo" value="no">Non</option>
											</select>
										</td>
										<td style="width:15% !important;">
											<label for="pregnant">Ou enceinte ?<span class="mandatory"
													style="display:none;">*</span></label>
											<select class="form-control" id="pregnant" name="patientPregnant"
												title="<?= _htmlTranslate('Select Ou enceinte'); ?>">
												<option value=""> -- Select -- </option>
												<option id="pregYes" value="yes">Oui</option>
												<option id="pregNo" value="no">Non</option>
											</select>
										</td>
										<td class="trimesterSection" style="display:none; width:30% !important;">
											<label for="trimester">Si Femme enceinte :<span class="mandatory"
													style="display:none;">*</span></label>
											<select class="form-control" id="trimester" name="trimester"
												title="<?= _htmlTranslate('Select Si Femme enceinte'); ?>">
												<option value=""> -- Select -- </option>
												<option id="trimester1" value="1">Trimestre 1</option>
												<option id="trimester2" value="2">Trimestre 2</option>
												<option id="trimester3" value="3">Trimestre 3</option>
											</select>
										</td>
									</tr>
									<tr>
										<td style="width: 15% !important;"><label>Régime ARV en cours <span
													class="mandatory">*</span></label></td>
										<td style="width: 35% !important;">
											<select class="form-control isRequired" name="artRegimen" id="artRegimen"
												title="<?= _htmlTranslate("Select the current ART regimen"); ?>"
												onchange="checkARTRegimenValue();">
												<option value=""><?= _translate("-- Select --"); ?> </option>
												<?php foreach ($aResult as $arv) { ?>
													<option value="<?= _escapeRequestValue($arv['art_code']); ?>">
														<?php echo $arv['art_code']; ?></option>
												<?php }
												if ($general->isLISInstance() === false) { ?>
													<option value="other">Autre</option>
												<?php } ?>
											</select>
											<input type="text" class="form-control newArtRegimen" name="newArtRegimen"
												id="newArtRegimen" placeholder="<?= _htmlTranslate("ART regimen"); ?>"
												title="<?= _htmlTranslate("Enter the ART regimen"); ?>" style="margin-top:1vh;display:none;">
										</td>
										<td><label for="patientPhoneNumber">Numéro de portable du patient </label></td>
										<td>
											<input type="text" class="form-control phone-number" id="patientPhoneNumber"
												name="patientPhoneNumber" placeholder="<?= _htmlTranslate("Phone number"); ?>"
												title="Veuillez entrer le téléphone" style="width:100%;" />
										</td>
									</tr>
									<tr>
										<td style="width: 15% !important;"><label for="isPatientNew">Si S/ARV <span
													class="mandatory">*</span></label></td>
										<td style="width: 35% !important;"><label class="radio-inline"
												style="padding-left:17px !important;margin-left:0;">Oui</label>
											<label class="radio-inline"
												style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="isRequired" id="isPatientNewYes"
													name="isPatientNew" value="yes" title="<?= _htmlTranslate("Select whether the patient is on ARV"); ?>">
											</label>
											<label class="radio-inline"
												style="padding-left:17px !important;margin-left:0;">Non</label>
											<label class="radio-inline"
												style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="isRequired" id="isPatientNewNo"
													name="isPatientNew" value="no">
											</label>
										</td>
										<td class="du" style="display:none; width: 15% !important;"><label for="">Date
												du début des ARV
											</label></td>
										<td class="du" style="display:none; width: 35% !important;">
											<input type="text" class="form-control date" id="dateOfArtInitiation"
												name="dateOfArtInitiation"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the ART start date"); ?>"
												onchange="checkARTInitiationDate();checkLastVLTestDate();" />
											&nbsp;(Jour/Mois/Année)
										</td>
									</tr>
									<tr>
										<td style="width: 15% !important;">
											<label for="hasChangedRegimen">Ce patient a-t-il déjà changé de régime de
												traitement? <span class="mandatory">*</span></label>
										</td>
										<td style="width: 35% !important;"><label class="radio-inline">Oui </label>
											<label class="radio-inline"
												style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="isRequired" id="changedRegimenYes"
													name="hasChangedRegimen" value="yes"
													title="<?= _htmlTranslate("Select whether the ARV regimen changed"); ?>">
											</label>
											<label class="radio-inline"
												style="padding-left:17px !important;margin-left:0;">Non </label>
											<label class="radio-inline"
												style="width:4%;padding-bottom:22px;margin-left:0;">
												<input type="radio" class="isRequired" id="changedRegimenNo"
													name="hasChangedRegimen" value="no"
													title="<?= _htmlTranslate("Select whether the ARV regimen changed"); ?>">
											</label>
										</td>
									</tr>
									<tr style="display:none;" class="arvChangedElement">
										<td style="width: 15% !important;"><label for="reasonForArvRegimenChange"
												class="arvChangedElement" style="display:none;">Motif de changement de
												régime ARV </label></td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control arvChangedElement"
												id="reasonForArvRegimenChange" name="reasonForArvRegimenChange"
												placeholder="<?= _htmlTranslate("Reason for ART regimen change"); ?>"
												title="<?= _htmlTranslate("Enter the reason for the ART regimen change"); ?>"
												style="display:none;" />
										</td>
										<td style="width: 15% !important;"><label for="" class="arvChangedElement">Date
												du changement de régime ARV </label></td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control date arvChangedElement"
												id="dateOfArvRegimenChange" name="dateOfArvRegimenChange"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the date the ART regimen changed"); ?>" />
											&nbsp;(Jour/Mois/Année)
										</td>
									</tr>
									<tr>
										<td style="width: 15% !important;"><label for="reasonForRequest">Motif de la
												demande <span class="mandatory">*</span></label></td>
										<td style="width: 35% !important;">
											<select name="reasonForVLTesting" id="reasonForVLTesting"
												class="form-control isRequired"
												title="<?= _htmlTranslate("Select the reason for the request"); ?>"
												onchange="checkreasonForVLTesting();">
												<option value=""><?= _translate("-- Select --"); ?> </option>
												<?php
												foreach ($testReason as $tReason) {
													?>
													<option value="<?= _escapeRequestValue($tReason['test_reason_id']); ?>">
														<?php echo ($tReason['test_reason_name']); ?></option>
												<?php } ?>
												<option value="other">Autre</option>
											</select>
										</td>
										<td style="width: 15% !important;"><label for="viralLoadNo">Charge virale N
												<span class="mandatory">*</span></label>
										</td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control isRequired" id="viralLoadNo"
												name="viralLoadNo" placeholder="<?= _htmlTranslate("Viral load number"); ?>"
												title="<?= _htmlTranslate("Enter the viral load number"); ?>" />
										</td>
									</tr>
									<tr>
										<td style="width:15% !important;"><label for="">Date dernière charge virale
												(demande) </label></td>
										<td style="width:35% !important;">
											<input type="text" class="form-control date" id="lastViralLoadTestDate"
												name="lastViralLoadTestDate"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the date of the last viral load"); ?>"
												onchange="checkLastVLTestDate();" />
										</td>
										<td style="width:15% !important;"><label for="lastViralLoadResult">Résultat
												dernière charge virale </label></td>
										<td style="width:35% !important;">
											<input type="text" class="form-control" id="lastViralLoadResult"
												name="lastViralLoadResult" placeholder="<?= _htmlTranslate("Last viral load result"); ?>"
												title="<?= _htmlTranslate("Enter the last viral load result"); ?>" />copies/mL
										</td>
									</tr>
									<tr style="display:none;" class="newreasonForVLTesting">
										<td style="width: 15% !important;"><label for="newreasonForVLTesting"
												class="newreasonForVLTesting" style="display:none;">Autre, à préciser
												<span class="mandatory">*</span></label></td>
										<td style="width: 35% !important;">
											<input type="text" class="form-control newreasonForVLTesting"
												name="newreasonForVLTesting" id="newreasonForVLTesting"
												placeholder="<?= _htmlTranslate("Reason for the viral load request"); ?>"
												title="<?= _htmlTranslate("Enter the reason for the viral load request"); ?>"
												style="width:100%;display:none;">
										</td>
									</tr>
									<tr>
										<td colspan="8"><label class="radio-inline" style="margin:0;padding:0;">A
												remplir par le service demandeur dans la structure de soins</label></td>
									</tr>
								</table>
								<div class="box-header with-border">
									<h3 class="box-title">Informations sur le prélèvement <small>(A remplir par le
											préleveur)</small> </h3>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<td><label for="">Date du prélèvement <span class="mandatory">*</span></label>
										</td>
										<td>
											<input type="text" class="form-control dateTime isRequired"
												id="sampleCollectionDate" name="sampleCollectionDate"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the sample collection date"); ?>"
												onchange="generateSampleCode(); checkCollectionDate(this.value);"
												style="width:100%;" />
											<span class="expiredCollectionDate" style="color:red; display:none;"></span>
										</td>
										<td></td>
										<td></td>
									</tr>
									<?php if (isset($arr['sample_type']) && trim((string) $arr['sample_type']) === "enabled") { ?>
										<tr>
											<td><label for="specimenType">Type d'échantillon <span
														class="mandatory">*</span> </label></td>
											<td>
												<select name="specimenType" id="specimenType"
													class="form-control isRequired" title="<?= _htmlTranslate("Select a sample type"); ?>"
													onchange="checkSpecimenType();" style="width:100%;">
													<option value=""><?= _translate("-- Select --"); ?> </option>
													<?php foreach ($sResult as $type) { ?>
														<option value="<?= _escapeRequestValue($type['sample_id']); ?>">
															<?php echo ($type['sample_name']); ?></option>
													<?php } ?>
												</select>
											</td>
											<td></td>
											<td></td>
										</tr>
									<?php } ?>
									<tr class="plasmaElement" style="display:none;">
										<td><label for="conservationTemperature">Si
												plasma,&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;Température de conservation
											</label></td>
										<td>
											<input type="text" class="form-control forceNumeric"
												id="conservationTemperature" name="conservationTemperature"
												placeholder="<?= _htmlTranslate("Storage temperature"); ?>"
												title="<?= _htmlTranslate("Enter the storage temperature"); ?>"
												style="width:100%;" />&nbsp;(°C)
										</td>
										<td style="text-align:center;"><label for="durationOfConservation">Durée de
												conservation </label></td>
										<td>
											<input type="text" class="form-control" id="durationOfConservation"
												name="durationOfConservation" placeholder="e.g 9/1"
												title="<?= _htmlTranslate("Enter the storage duration"); ?>"
												style="width:100%;" />&nbsp;(Jour/Heures)
										</td>
									</tr>
									<tr>
										<td><label for="">Date de départ au Labo biomol <span
													class="mandatory">*</span></label></td>
										<td>
											<input type="text" class="form-control dateTime isRequired"
												id="sampleDispatchedDate" name="sampleDispatchedDate"
												placeholder="<?= _htmlTranslate("Enter date"); ?>"
												title="<?= _htmlTranslate("Enter the date sent to the molecular biology lab"); ?>"
												style="width:100%;" />
										</td>
										<td></td>
										<td></td>
									</tr>
									<tr>
										<td colspan="4">
											<label class="radio-inline" style="margin:0;padding:0;">A remplir par le
												préleveur </label>
										</td>
									</tr>
								</table>
							</div>
						</div>
						<?php if (!$general->isSTSInstance()) { ?>
							<div class="box box-primary">
								<div class="box-body">
									<div class="box-header with-border">
										<h3 class="box-title">2. Réservé au Laboratoire de biologie moléculaire </h3>
									</div>
									<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
										<tr>
											<td style="width: 25%;"><label for="">Date de réception de l'échantillon <span class="mandatory test-date-mandatory" style="display:none;">*</span></label>
											</td>
											<td style="width: 25%;">
												<input type="text" class="form-control dateTime" id="sampleReceivedDate"
													name="sampleReceivedDate"
													placeholder="<?= _htmlTranslate("Enter date"); ?>"
													title="<?= _htmlTranslate("Enter the sample received date"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
											<td style="width: 25%;"><label for=""><?php echo _translate('Freezer'); ?> <em
														class="fas fa-edit"></em> :</label></td>
											<td style="width: 25%;">
												<select class="form-control select2 editableSelect" id="freezer"
													name="freezer" placeholder="<?php echo _htmlTranslate('Enter Freezer'); ?>"
													title="<?php echo _htmlTranslate('Enter Freezer'); ?>">
												</select>
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label for="rack"><?php echo _translate('Rack'); ?> :
												</label> </td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="rack" name="rack"
													placeholder="<?php echo _htmlTranslate('Rack'); ?>"
													title="<?php echo _htmlTranslate('Enter rack'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
											<td style="width: 25%;"><label for=""><?php echo _translate('Box'); ?> :</label>
											</td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="box" name="box"
													placeholder="<?php echo _htmlTranslate('Box'); ?>"
													title="<?php echo _htmlTranslate('Enter box'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label
													for="position"><?php echo _translate('Position'); ?> : </label> </td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="position" name="position"
													placeholder="<?php echo _htmlTranslate('Position'); ?>"
													title="<?php echo _htmlTranslate('Enter position'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
											<td style="width: 25%;"><label for=""><?php echo _translate('Volume (ml)'); ?>
													:</label></td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="volume" name="volume"
													placeholder="<?php echo _htmlTranslate('Volume'); ?>"
													title="<?php echo _htmlTranslate('Enter volume'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label for="sampleTestingDateAtLab">Date de réalisation
													de la charge virale <span class="mandatory test-date-mandatory" style="display:none;">*</span></label></td>
											<td style="width: 25%;">
												<input type="text" class="form-control dateTime" id="sampleTestingDateAtLab"
													name="sampleTestingDateAtLab"
													placeholder="<?= _htmlTranslate("Enter date"); ?>"
													title="<?= _htmlTranslate("Enter the viral load test date"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
											<td style="width: 25%;"><label for="testingPlatform"
													id="testingPlatformLabel">Technique utilisée <span class="mandatory test-date-mandatory" style="display:none;">*</span></label> </label>
											</td>
											<td style="width: 25%;">
												<select name="testingPlatform" id="testingPlatform" class="form-control"
													title="<?= _htmlTranslate("Select VL Testing Platform"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" onchange="getVlResults(this.value)">
													<option value=""><?= _translate("-- Select --"); ?> </option>
													<?php foreach ($importResult as $mName) { ?>
														<option
															value="<?= _escapeRequestValue($mName['machine_name'] . '##' . $mName['lower_limit'] . '##' . $mName['higher_limit'] . '##' . $mName['instrument_id']); ?>">
															<?php echo $mName['machine_name']; ?>
														</option>
													<?php } ?>
												</select>
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label for="">Décision prise <span class="mandatory decision-mandatory" style="display:none;">*</span></label></td>
											<td style="width: 25%;">
												<select class="form-control" id="isSampleRejected" name="isSampleRejected"
													title="<?= _htmlTranslate("Select the decision taken"); ?>" <?php echo $labFieldDisabled; ?>
													onchange="checkTestStatus(true);" style="width:100%;">
													<option value=""><?= _translate("-- Select --"); ?> </option>
													<option value="no">Echantillon accepté</option>
													<option value="yes">Echantillon rejeté</option>
												</select>
											</td>
										</tr>
										<tr class="rejectionReason" style="display:none;">
											<td class="rejectionReason" style="display:none;"><label
													for="rejectionReason">Motifs de rejet <span class="mandatory rejection-mandatory" style="display:none;">*</span></label></td>
											<td class="rejectionReason" style="display:none;">
												<select class="form-control" id="rejectionReason" name="rejectionReason"
													title="<?= _htmlTranslate("Select the rejection reason"); ?>" <?php echo $labFieldDisabled; ?>
													onchange="checkRejectionReason();" style="width:100%;">
													<option value=""><?= _translate("-- Select --"); ?> </option>
													<?php foreach ($rejectionResult as $rjctReason) { ?>
														<option value="<?= _escapeRequestValue($rjctReason['rejection_reason_id']); ?>">
															<?php echo _escapeRequestValue($rjctReason['rejection_reason_name']); ?></option>
													<?php }
													if ($general->isLISInstance() === false) { ?>
														<option value="other">Autre</option>
													<?php } ?>
												</select>
											</td>
											<td class="newRejectionReason" style="text-align:center;display:none;"><label
													for="newRejectionReason" class="newRejectionReason"
													style="display:none;">Autre, à préciser <span
														class="mandatory">*</span></label></td>
											<td class="newRejectionReason" style="display:none;"><input type="text"
													class="form-control newRejectionReason" id="newRejectionReason"
													name="newRejectionReason" placeholder="<?= _htmlTranslate("Rejection reason"); ?>"
													title="<?= _htmlTranslate("Enter the rejection reason"); ?>" <?php echo $labFieldDisabled; ?>
													style="width:100%;display:none;" /></td>
											<th scope="row" class="rejectionReason" style="display:none;">
												<?php echo _translate("Rejection Date"); ?> <span class="mandatory rejection-mandatory" style="display:none;">*</span>
											</th>
											<td class="rejectionReason" style="display:none;"><input
													class="form-control date rejection-date" type="text"
													name="rejectionDate" id="rejectionDate"
													placeholder="<?= _htmlTranslate("Select Rejection Date"); ?>" /></td>
										</tr>
										<tr class="resultSection">
											<td class="vlResult" style="width: 25%;"><label for="vlResult">Résultat <span class="mandatory test-date-mandatory" style="display:none;">*</span></label>
											</td>
											<td class="resultInputContainer">
												<input data-editable autocomplete="off"
													class="form-control labSection" id="vlResult" name="vlResult"
													placeholder="<?= _htmlTranslate("Select or Type VL Result"); ?>" title="<?= _htmlTranslate("Enter the result"); ?>"
													<?php echo $labFieldDisabled; ?> onchange="calculateLogValue(this);">
											</td>
											<td style="text-align:center;"><label for="vlLog">Log </label></td>
											<td>
												<input type="text"
													class="vlLog form-control forceNumeric other-failed-results" id="vlLog"
													name="vlLog" placeholder="<?= _htmlTranslate("Log"); ?>" title="<?= _htmlTranslate("Enter the log value"); ?>" <?php echo $labFieldDisabled; ?> onchange="calculateLogValue(this)"
													style="width:100%;" />
											</td>
										</tr>
										<?php if (count($reasonForFailure) > 0) { ?>
											<tr class="reasonForFailure vlResult" style="display: none;">
												<td class="reasonForFailure" style="display: none;"><label
														for="reasonForFailure">
														<?php echo _translate("Reason for Failure"); ?>
													</label></td>
												<td class="reasonForFailure" style="display: none;">
													<select name="reasonForFailure" id="reasonForFailure" class="form-control"
														title="<?= _htmlTranslate("Select reason for failure"); ?>" style="width: 100%;">
														<?= $general->generateSelectOptions($reasonForFailure, null, '-- Select --'); ?>
													</select>
												</td>
											</tr>
										<?php } ?>
										<tr>
											<td style="width:14%;"><label for="reviewedOn"> Revu le <span class="mandatory review-mandatory" style="display:none;">*</span></label></td>
											<td style="width:14%;">
												<input type="text" name="reviewedOn" id="reviewedOn"
													class="dateTime authorisation form-control" placeholder="<?= _htmlTranslate("Review date"); ?>"
													title="<?= _htmlTranslate("Enter the review date"); ?>" />
											</td>
											<td style="width:14%;"><label for="reviewedBy"> Revu par <span class="mandatory review-mandatory" style="display:none;">*</span></label></td>
											<td style="width:14%;">
												<select name="reviewedBy" id="reviewedBy"
													class="select2 authorisation form-control"
													title="<?= _htmlTranslate("Select who reviewed the result"); ?>" style="width: 100%;">
													<?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
												</select>
											</td>
										</tr>
										<tr>
											<th scope="row">Approuvé le <span class="mandatory review-mandatory" style="display:none;">*</span></th>
											<td>
												<input type="text" name="approvedOnDateTime" id="approvedOnDateTime"
													class="dateTime authorisation form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>"
													title="<?= _htmlTranslate("Enter the approval date"); ?>" />
											</td>
											<th scope="row">Approuvé par <span class="mandatory review-mandatory" style="display:none;">*</span></th>
											<td>
												<select name="approvedBy" id="approvedBy"
													class="select2 authorisation form-control"
													title="<?= _htmlTranslate("Select who approved the result"); ?>" style="width: 100%;">
													<?= $general->generateSelectOptions($userInfo, null, '-- Select --'); ?>
												</select>
											</td>
										</tr>
									</table>
								</div>
							</div>
						<?php } ?>
						<div class="box-header with-border">
							<label class="radio-inline" style="margin:0;padding:0;">1. Biffer la mention inutile <br>2.
								Sélectionner un seul régime de traitement </label>
						</div>
					</div>
					<!-- /.box-body -->
					<div class="box-footer">
						<?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
							<input type="hidden" name="sampleCodeFormat" id="sampleCodeFormat"
								value="<?= _escapeRequestValue($sFormat); ?>" />
							<input type="hidden" name="sampleCodeKey" id="sampleCodeKey" value="<?= _escapeRequestValue($sKey); ?>" />
						<?php } ?>
						<a class="btn btn-primary btn-disabled" href="javascript:void(0);"
							onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
						<input type="hidden" name="formId" id="formId" value="3" />
						<input type="hidden" name="vlSampleId" id="vlSampleId" value="" />
						<input type="hidden" name="provinceId" id="provinceId" />
						<input type="hidden" name="sampleCodeTitle" id="sampleCodeTitle"
							value="<?= _escapeRequestValue($arr['sample_code']); ?>" />
						<input type="hidden" name="countryFormId" id="countryFormId"
							value="<?= _escapeRequestValue($arr['vl_form']); ?>" />
						<a href="/vl/requests/vl-requests.php" class="btn btn-default"><?= _htmlTranslate("Cancel"); ?></a>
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
				testType: 'vl'
			},
				function (data) {
					if (data != "") {
						details = data.split("###");
						$("#facilityId").html(details[0]);
						$("#district").html(details[1]);
						$("#reqClinician").val(details[2]);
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
				testType: 'vl'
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
				testType: 'vl'
			},
				function (data) {
					if (data != "") {
						details = data.split("###");
						$("#province").html(details[0]);
						$("#district").html(details[1]);
						$("#reqClinician").val(details[2]);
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
	$("input:radio[name=isPatientNew]").click(function () {
		if ($(this).val() == 'yes') {
			$(".du").show();
			$(".du label").append(' <span class="mandatory">*</span>');
			$("#dateOfArtInitiation").addClass('isRequired');
		} else if ($(this).val() == 'no') {
			$(".du").hide();
			$(".du label .mandatory").remove();
			$("#dateOfArtInitiation").removeClass('isRequired');
			$("#dateOfArtInitiation").val('');
		}
	});
	$("#gender").change(function () {
		if ($(this).val() == 'female') {
			//$('#keyPopulation').html('<option value=""><?= _jsTranslate("-- Select --"); ?> </option><option value="ps"><?= _jsTranslate("PS"); ?> </option>');
			showFemaleSection();
		} else if ($(this).val() == 'male') {
			//$('#keyPopulation').html('<option value=""><?= _jsTranslate("-- Select --"); ?> </option><option value="cps"><?= _jsTranslate("CPS"); ?> </option><option value="msm"><?= _jsTranslate("MSM"); ?> </option>');
			hideFemaleSection();
		}
	});

	function showFemaleSection() {
		$(".femaleSection").show();
		addMandatoryField('breastfeeding');
		addMandatoryField('pregnant');
	}

	function hideFemaleSection() {
		$(".femaleSection").hide();
		removeMandatoryField('breastfeeding');
		removeMandatoryField('pregnant');
		removeMandatoryField('trimester');
	}

	function addMandatoryField(fieldId) {
		$('label[for="' + fieldId + '"] .mandatory').show();
		$('#' + fieldId).addClass('isRequired');
	}

	function removeMandatoryField(fieldId) {
		$('label[for="' + fieldId + '"] .mandatory').hide();
		$('#' + fieldId).removeClass('isRequired');
		$('#' + fieldId).val('');
	}
	$("#pregnant").change(function () {
		if ($(this).val() == 'yes') {
			$(".trimesterSection").show();
			addMandatoryField('trimester');
		} else {
			removeMandatoryField('trimester');
			$(".trimesterSection").hide();
		}
	});
	$("input:radio[name=hasChangedRegimen]").click(function () {
		if ($(this).val() == 'yes') {
			$(".arvChangedElement").show();
			$(".arvChangedElement label").append(' <span class="mandatory">*</span>');
			$(".arvChangedElement input").addClass('isRequired');
		} else if ($(this).val() == 'no') {
			$(".arvChangedElement label .mandatory").remove();
			$(".arvChangedElement input").removeClass('isRequired');
			$(".arvChangedElement input").val('');
			$(".arvChangedElement").hide();
		}
	});

	function checkreasonForVLTesting() {
		var reasonForVLTesting = $("#reasonForVLTesting").val();
		if (reasonForVLTesting == "other") {
			$(".newreasonForVLTesting").show();
			$("#newreasonForVLTesting").addClass("isRequired");
		} else {
			$(".newreasonForVLTesting").hide();
			$("#newreasonForVLTesting").removeClass("isRequired");
		}
	}

	function checkSpecimenType() {
		var specimenType = $("#specimenType").val();
		if (specimenType == 2) {
			$(".plasmaElement").show();
		} else {
			$(".plasmaElement").hide();
		}
	}

	function checkTestStatus(clearValues) {
		var status = $("#isSampleRejected").val();
		var resultVal = ($("#vlResult").val() || '').trim();
		var $reviewApprove = $("#reviewedOn, #reviewedBy, #approvedOnDateTime, #approvedBy");
		var activated = (status === 'yes' || status === 'no' || resultVal !== '');

		// Reset all conditional state
		$("#isSampleRejected, #rejectionReason, #rejectionDate, #newRejectionReason, #sampleReceivedDate, #vlResult, #sampleTestingDateAtLab, #testingPlatform").removeClass('isRequired');
		$reviewApprove.removeClass('isRequired');
		$(".test-date-mandatory, .rejection-mandatory, .review-mandatory, .decision-mandatory").hide();

		if (!activated) {
			$(".rejectionReason").hide();
			$(".newRejectionReason").hide();
			$(".resultSection").show();
			$("#vlResult, #vlLog").css('pointer-events', 'auto');
			return;
		}

		// Activated: décision must be picked, review/approve required
		$("#isSampleRejected").addClass('isRequired');
		$(".decision-mandatory").show();
		$reviewApprove.addClass('isRequired');
		$(".review-mandatory").show();

		if (status === 'yes') {
			$(".rejectionReason").show();
			$("#rejectionReason, #rejectionDate").addClass('isRequired');

			$(".resultSection").hide();
			$("#vlResult").css('pointer-events', 'none');
			$("#vlLog").css('pointer-events', 'none');

			$('#reasonForFailure').val('').removeClass('isRequired');
			$('.reasonForFailure').hide();

			$(".rejection-mandatory").show();

			if (clearValues) {
				$("#vlResult, #vlLog").val('');
			}
		} else {
			// status === 'no' OR result entered without decision
			$(".rejectionReason").hide();
			$(".newRejectionReason").hide();

			$(".resultSection").show();
			$("#sampleReceivedDate, #vlResult, #sampleTestingDateAtLab, #testingPlatform").addClass('isRequired');
			$("#vlResult").css('pointer-events', 'auto');
			$("#vlLog").css('pointer-events', 'auto');

			$(".test-date-mandatory").show();

			if (clearValues) {
				$("#rejectionReason, #rejectionDate, #newRejectionReason").val('');
			}
		}
	}

	$('#vlResult').on('change', function () {
		//if ($(this).val().trim().toLowerCase() == 'failed' || $(this).val().trim().toLowerCase() == 'no result' || $(this).val().trim().toLowerCase() == 'error' || $(this).val().trim().toLowerCase() == 'below detection level') {
		if ($(this).val().trim().toLowerCase() == 'failed' || $(this).val().trim().toLowerCase() == 'error') {
			if ($(this).val().trim().toLowerCase() == 'failed') {
				$('.reasonForFailure').show();
				$('#reasonForFailure').addClass('isRequired');
			}
			$('#vlLog').attr('readonly', true);
		} else {
			$('.reasonForFailure').hide();
			$('#reasonForFailure').removeClass('isRequired');
			$('#vlLog').attr('readonly', false);
		}
		checkTestStatus(false);
	});

	$('#serialNo').on('change', function () {
		$(".du").show();
		if ($(this).val() != "") {
			$("#reasonForVLTesting").removeClass("isRequired");
			$("#artRegimen").removeClass("isRequired");
			$("#dateOfArtInitiation").removeClass("isRequired");
			$("#viralLoadNo").removeClass("isRequired");
		} else {
			$("#reasonForVLTesting").addClass("isRequired");
			$("#artRegimen").addClass("isRequired");
			$("#dateOfArtInitiation").addClass("isRequired");
			$("#viralLoadNo").addClass("isRequired");
		}
	});

	function checkRejectionReason() {
		var rejectionReason = $("#rejectionReason").val();
		if (rejectionReason == "other") {
			$(".newRejectionReason").show();
			$("#newRejectionReason").addClass('isRequired');
		} else {
			$(".newRejectionReason").hide();
			$("#newRejectionReason").removeClass('isRequired');
		}
	}

	function checkLastVLTestDate() {
		var artInitiationDate = $("#dateOfArtInitiation").val();
		var dateOfLastVLTest = $("#lastViralLoadTestDate").val();
		if (String(artInitiationDate ?? '').trim() != '' && String(dateOfLastVLTest ?? '').trim() != '') {
			if (moment(artInitiationDate).isAfter(dateOfLastVLTest)) {
				alert("Dernier test de charge virale Les données ne peuvent pas être antérieures à la date d'initiation de l'ARV!");
				$("#lastViralLoadTestDate").val("");
			}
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
				$("#vlLog").val("");
			}
		}
		if (obj.id == "vlLog") {
			logValue = $("#vlLog").val();
            // Same bound as VlService::MAX_PLAUSIBLE_VL_LOG: a larger log is a typo, not a result.
			if (logValue != '' && !isNaN(logValue) && logValue > 0 && logValue <= 10) {
				var absVal = Math.round(Math.pow(10, logValue) * 100) / 100;
				if (absVal != 'Infinity' && !isNaN(absVal)) {
					$("#vlResult").val(Math.round(Math.pow(10, logValue) * 100) / 100);
				} else {
					$("#vlResult").val('');
				}
			}
		}
	}

	function validateNow() {

		clearDatePlaceholderValues('input.date, input.dateTime');

		if ($("#sampleCode").val() == '') {
			generateSampleCode();
		}
		$("#provinceId").val($("#province").find(":selected").attr("data-province-id"));
		flag = deforayValidator.init({
			formId: 'addVlRequestForm'
		});
		if (flag) {
			$('.btn-disabled').attr('disabled', 'yes');
			$(".btn-disabled").prop("onclick", null).off("click");
			$.blockUI();
			<?php if ($arr['sample_code'] == 'auto' || $arr['sample_code'] == 'YY' || $arr['sample_code'] == 'MMYY') { ?>
				insertSampleCode('addVlRequestForm', 'vlSampleId', 'sampleCode', 'sampleCodeKey', 'sampleCodeFormat', 3, 'sampleCollectionDate');
			<?php } else { ?>
				document.getElementById('addVlRequestForm').submit();
			<?php } ?>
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
			// A pick does not fill the phone number on this form
			fillBlankDetails({ ...patientArray, mobile: '' });
			return;
		}
		if (pick === 'another') {
			// Nothing of the earlier patient may stay behind
			clearPickedPatient(patientArray['patient_art_no']);
			// The input event makes the date of birth compulsory again
			$("#ageInYears").trigger('input');
			$("#gender").val('');
			$("#pregnant").val('').trigger('change');
			hideFemaleSection();
			// These answers show or hide the fields that follow them, and make them compulsory
			$('input[name="isPatientNew"], input[name="hasChangedRegimen"]').prop('checked', false);
			$(".du, .arvChangedElement").hide();
			$(".du label .mandatory, .arvChangedElement label .mandatory").remove();
			$("#dateOfArtInitiation, #reasonForArvRegimenChange, #dateOfArvRegimenChange").removeClass('isRequired');
			$("#reasonForArvRegimenChange, #dateOfArvRegimenChange").val('');
			$("#viralLoadNo, #lastViralLoadTestDate, #lastViralLoadResult").val('');
		}
		if (String(patientArray['dob'] ?? '').trim() != '') {
			$("#dob").val(patientArray['dob']);
			getAge();
		} else if (String(patientArray['age_in_years'] ?? '').trim() != '' && String(patientArray['age_in_years'] ?? '').trim() != 0) {
			// The input event makes the date of birth optional
			$("#ageInYears").val(patientArray['age_in_years']).trigger('input');
		} else if (String(patientArray['age_in_months'] ?? '').trim() != '') {
			$("#ageInMonths").val(patientArray['age_in_months']);
		}
		if (String(patientArray['gender'] ?? '').trim() != '') {
			if (patientArray['gender'] == 'male') {
				$("#gender").val('male').trigger('change');
			} else if (patientArray['gender'] == 'female') {
				$("#gender").val('female').trigger('change');
				if (String(patientArray['is_breastfeeding'] ?? '').trim() != '') {
					$("#breastfeeding").val(String(patientArray['is_breastfeeding'] ?? '').trim());
				}
				if (String(patientArray['is_pregnant'] ?? '').trim() != '') {
					$("#pregnant").val(String(patientArray['is_pregnant'] ?? '').trim());
					$('#pregnant').trigger('change');
					if (String(patientArray['is_pregnant'] ?? '').trim() == 'yes') {
						if (String(patientArray['trimester'] ?? '').trim() != '') {
							$("#trimester").val(String(patientArray['trimester'] ?? '').trim());
						}
					}
				}
			}
		}
		if (String(patientArray['patient_art_no'] ?? '').trim() != '') {
			$("#artNo").val(String(patientArray['patient_art_no'] ?? '').trim());
		}
		if (String(patientArray['current_regimen'] ?? '').trim() != '') {
			$("#artRegimen").val(String(patientArray['current_regimen'] ?? '').trim());
			$('#artRegimen').trigger('change');
		}
		if (String(patientArray['is_patient_new'] ?? '').trim() != '') {
			if (patientArray['is_patient_new'] == 'yes') {
				$("#isPatientNewYes").trigger('click');
			} else if (patientArray['is_patient_new'] == 'no') {
				$("#isPatientNewNo").trigger('click');
			}
		}
		if (String(patientArray['treatment_initiated_date'] ?? '').trim() != '' && patientArray['is_patient_new'] == 'yes') {
			$("#dateOfArtInitiation").val(String(patientArray['treatment_initiated_date'] ?? '').trim());
		}
	}


	$(document).ready(function () {

		checkTestStatus();
		checkRejectionReason();

		$("#sampleCollectionDate").trigger('change');
		$(".select2").mentat();
		$(".select2").mentat({
			tags: true
		});
		storageEditableSelect('freezer', 'storage_code', 'storage_id', 'lab_storage', 'Freezer Code');

		$("#freezer").on('change', function () {
			storage = $("#freezer option:selected").text().split('-');
			$("#freezerCode").val(String(storage[0] ?? '').trim());
		});

		$("#artNo").on('input', function () {

			let artNo = String($(this).val() ?? '').trim();


			if (artNo.length > 3) {

				$.post("/common/patient-last-request-details.php", {
					testType: 'vl',
					patientId: artNo,
				},
					function (data) {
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
			placeholder: "Select Nom du laboratoire"
		});
		$('#reviewedBy').mentat({
			placeholder: "Select Revu par"
		});
		$('#approvedBy').mentat({
			placeholder: "Select Approuvé par"
		});
		$('#artRegimen').mentat({
			placeholder: "Select régime ARV en cours"
		});
		$('#reasonForVLTesting').mentat({
			placeholder: "Select motif de la demande"
		});

		$("#ageInYears").on('input', function () {
			if ($(this).val()) {
				// If Age is entered, make DoB non-mandatory
				makeDOBNonMandatory();
			} else {
				// If Age is cleared, make DoB mandatory again
				makeDOBMandatory();
			}
		});
	});

	function makeDOBNonMandatory() {
		$("#dob").removeClass('isRequired');
		$("#dob").closest('td').prev('td').find('label .mandatory').remove();
	}

	function makeDOBMandatory() {
		$("#dob").addClass('isRequired');
		if ($("#dob").closest('td').prev('td').find('label .mandatory').length === 0) {
			$("#dob").closest('td').prev('td').find('label').append(' <span class="mandatory">*</span>');
		}
	}

	function getVlResults(platformInfo) {
		if (!platformInfo) {
			$("#vlResult").attr("disabled", true);
			return;
		} else {
			$("#vlResult").attr("disabled", false);

			var str1 = platformInfo.split("##");
			//Get VL results by platform id
			var platformId = str1[3];
			$("#vlResult").mentat('presets', '');
			$.post("/vl/requests/get-vl-results.php", {
				instrumentId: platformId,
			},
				function (data) {
					if (data != "") {
						$("#vlResult").mentat('presets', data);
					}
				});
		}
	}

	function storageEditableSelect(id, _fieldName, fieldId, table, _placeholder) {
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
						fieldId: fieldId,
						tableName: table,
						q: params.term, // search term
						page: params.page,
						labId: $("#labId").val(),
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
</script>