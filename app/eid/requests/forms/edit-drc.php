<?php

// imported in eid-edit-request.php based on country in global config

use App\Services\EidService;
use App\Utilities\DateUtility;
use App\Services\StorageService;
use App\Registries\ContainerRegistry;


/** @var EidService $eidService */
$eidService = ContainerRegistry::get(EidService::class);
$eidResults = $eidService->getEidResults();

/** @var StorageService $storageService */
$storageService = ContainerRegistry::get(StorageService::class);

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
$facility = $general->generateSelectOptions($healthFacilities, $eidInfo['facility_id'], '-- Sélectionner --');

$eidInfo['mother_treatment'] = isset($eidInfo['mother_treatment']) ? explode(",", (string) $eidInfo['mother_treatment']) : [];
$eidInfo['child_treatment'] = isset($eidInfo['child_treatment']) ? explode(",", (string) $eidInfo['child_treatment']) : [];

$formAttributes = json_decode((string) $eidInfo['form_attributes']);

$storageObj = json_decode($formAttributes->storage);
$storageInfo = $storageService->getLabStorage();


?>

<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-pen-to-square"></em>
			<?php echo _translate("EARLY INFANT DIAGNOSIS (EID) LABORATORY REQUEST FORM"); ?>
		</h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em>
					<?php echo _translate("Home"); ?>
				</a></li>
			<li class="active">
				<?php echo _translate("Edit EID Request"); ?>
			</li>
		</ol>
	</section>
	<!-- Main content -->
	<section class="content">

		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span> <?= _translate("indicates required fields"); ?> &nbsp;</div>
			</div>
			<!-- /.box-header -->
			<div class="box-body">
				<!-- form start -->
				<form class="form-horizontal" method="post" name="editEIDRequestForm" id="editEIDRequestForm" autocomplete="off" action="eid-edit-request-helper.php">
					<div class="box-body">
						<div class="box box-default">
							<div class="box-body">
								<div class="box-header with-border">
									<h3 class="box-title">A. Réservé à la structure de soins</h3>
								</div>
								<div class="box-header with-border">
									<h3 class="box-title">Information sur la structure de soins</h3>
								</div>

								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>

										<?php if ($general->isSTSInstance()) { ?>
											<td style=" width: 20%; "><label for="sampleCode">Échantillon ID <span class="mandatory">*</span>
												</label></td>
											<td>
												<span id="sampleCodeInText" style="width:100%;border-bottom:1px solid #333;">
													<?php echo $eidInfo[$sampleCode]; ?>
												</span>
												<input type="hidden" class="<?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" value="<?= _escapeRequestValue($eidInfo[$sampleCode]); ?>" />
											</td>
										<?php } else { ?>
											<td style=" width: 20%; "><label for="sampleCode">Échantillon ID <span class="mandatory">*</span></label></td>
											<td>
												<input type="text" class="form-control isRequired <?php echo $sampleClass; ?>" id="sampleCode" name="sampleCode" <?php echo $maxLength; ?> placeholder="<?= _htmlTranslate("Enter Sample ID"); ?>" title="<?= _htmlTranslate("Select the sample collection date and the requesting facility first"); ?>" value="<?= _escapeRequestValue($eidInfo[$sampleCode]); ?>" style="width:100%;" readonly="readonly" />
												<input type="hidden" name="sampleCodeCol" value="<?= htmlspecialchars((string) $eidInfo['sample_code']); ?>" />
											</td>
										<?php } ?>

										<td></td>
										<td></td>
									</tr>
									<tr>
										<td><label for="province">Province <span class="mandatory">*</span></label></td>
										<td>
											<select class="form-control isRequired" name="province" id="province" title="<?= _htmlTranslate("Select province"); ?>" onchange="getfacilityDetails(this);" style="width:100%;">
												<?php echo $province; ?>
											</select>
										</td>
										<td><label for="district">Zone de Santé <span class="mandatory">*</span></label>
										</td>
										<td>
											<select class="form-control isRequired" name="district" id="district" title="<?= _htmlTranslate("Select the district"); ?>" style="width:100%;" onchange="getfacilityDistrictwise(this);">
												<option value=""><?= _translate("-- Select --"); ?> </option>
											</select>
										</td>
									</tr>
									<tr>
										<td><label for="facilityId">POINT DE COLLECT <span class="mandatory">*</span></label></td>
										<td>
											<select class="form-control isRequired" name="facilityId" id="facilityId" title="<?= _htmlTranslate("Select facility"); ?>" style="width:100%;" onchange="getfacilityProvinceDetails(this);">
												<?php echo $facility; ?>
											</select>
										</td>
										<th scope="row"><label for="email">Adresse Email</label></th>
										<td>
											<input type="email" value="<?= _escapeRequestValue($eidInfo['infant_email']); ?>" class="form-control isEmail" id="email" name="email" placeholder="<?= _htmlTranslate("Email address"); ?>" title="<?= _htmlTranslate("Enter the email address"); ?>" style="width:100%;" />
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="testRequestDate">Date de la demande</label></th>
										<td>
											<input type="text" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['test_request_date']); ?>" class="form-control date" id="testRequestDate" name="testRequestDate" placeholder="<?= _htmlTranslate("Request date"); ?>" title="<?= _htmlTranslate("Enter the request date"); ?>" style="width:100%;" />
										</td>
										<td><label for="supportPartner">Partnaire d'appui <span class="mandatory">*</span></label></td>
										<td>
											<!-- <input type="text" class="form-control" id="supportPartner" name="supportPartner" placeholder="<?= _htmlTranslate("Support partner"); ?>" title="<?= _htmlTranslate("Enter the support partner"); ?>" style="width:100%;"/> -->
											<select class="form-control select2" name="implementingPartner" id="implementingPartner" title="<?= _htmlTranslate("Select implementing partner"); ?>" style="width:100%;">
												<option value=""><?= _translate("-- Select --"); ?> </option>
												<?php
												foreach ($implementingPartnerList as $implementingPartner) {
												?>
													<option value="<?php echo base64_encode((string) $implementingPartner['i_partner_id']); ?>" <?php echo ($eidInfo['implementing_partner'] == $implementingPartner['i_partner_id']) ? "selected='selected'" : ""; ?>><?= $implementingPartner['i_partner_name']; ?></option>
												<?php } ?>
											</select>
										</td>
									</tr>
									<tr>
										<td><label for="fundingSource">Source de Financement<span class="mandatory">*</span></label></td>
										<td>
											<select class="form-control select2 isRequired" name="fundingSource" id="fundingSource" title="<?= _htmlTranslate("Select the funding source"); ?>" style="width:100%;">
												<option value=""><?= _translate("-- Select --"); ?> </option>
												<?php
												foreach ($fundingSourceList as $fundingSource) {
												?>
													<option value="<?php echo base64_encode((string) $fundingSource['funding_source_id']); ?>" <?php echo ($eidInfo['funding_source'] == $fundingSource['funding_source_id']) ? "selected='selected'" : ""; ?>><?= $fundingSource['funding_source_name']; ?></option>
												<?php } ?>
											</select>
										</td>
										<td><label for="clinicianName">Demandeur <span class="mandatory">*</span></label></td>
										<td>
											<input type="text" class="form-control isRequired" id="clinicianName" name="clinicianName" placeholder="<?= _htmlTranslate("Requester"); ?>" title="<?= _htmlTranslate("Enter requesting clinician name"); ?>" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['clinician_name']); ?>" />
										</td>
									</tr>
									<tr>
										<td><label for="reqClinicianPhoneNumber">Demander le numéro de téléphone du clinicien <span class="mandatory">*</span></label></td>
										<td>
											<input type="text" class="form-control phone-number isRequired" id="reqClinicianPhoneNumber" name="reqClinicianPhoneNumber" placeholder="<?= _htmlTranslate("Phone number"); ?>" title="<?= _htmlTranslate("Enter phone number"); ?>" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['request_clinician_phone_number']); ?>" />
										</td>
										<td><label for="labId">Nom du Laboratoire <span class="mandatory">*</span></label> </td>
										<td>
											<select name="labId" id="labId" class="form-control isRequired" title="<?= _htmlTranslate("Select the laboratory"); ?>" style="width:100%;">
												<?= $general->generateSelectOptions($testingLabs, $eidInfo['lab_id'], '-- Sélectionner --'); ?>
											</select>
										</td>
									</tr>
								</table>
								<br><br>
								<div class="box-header with-border">
									<h4>1. Données démographiques mère / enfant </h4><br>
									<h4 class="box-title">Information sur le patient </h4>&nbsp;&nbsp;&nbsp;
									<input style="width:30%;font-size: smaller;" type="text" name="artPatientNo" id="artPatientNo" placeholder="<?= _htmlTranslate("Patient code"); ?>" title="<?= _htmlTranslate("Enter the Patient ID"); ?>" />&nbsp;&nbsp;
									<a style="margin-top:-0.35%;font-weight:500;" href="javascript:void(0);" class="btn btn-default btn-sm" onclick="showPatientList($('#artPatientNo').val(),0);"><em class="fa-solid fa-magnifying-glass"></em><?= _htmlTranslate("Search"); ?></a><span id="showEmptyResult" style="display:none;color: #ff0000;font-size: 15px;"><strong>&nbsp;No
											Patient Found</strong></span>
								</div>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr class="encryptPIIContainer">
										<th scope="row" style="width:15% !important"><label for="encryptPII">chiffrer pii </label></th>
										<td>
											<select name="encryptPII" id="encryptPII" class="form-control" title="<?= _htmlTranslate('Encrypt PII'); ?>">
												<option value=""><?= _translate('--Select--'); ?></option>
												<option value="no" <?php echo ($eidInfo['is_encrypted'] == "no") ? "selected='selected'" : ""; ?>>Non</option>
												<option value="yes" <?php echo ($eidInfo['is_encrypted'] == "yes") ? "selected='selected'" : ""; ?>>Oui</option>
											</select>
										</td>
									</tr>

									<tr>
										<th scope="row">
											<h5 style="font-weight:bold;font-size:1.1em;">ID de la mère</h5>
										</th>
									</tr>
									<tr>
										<th scope="row" style="width:15%;"><label for="mothersId">Code (si applicable) <span class="mandatory">*</span></label></th>
										<td style="width:35%;">
											<input type="text" class="form-control isRequired" id="mothersId" name="mothersId" placeholder="<?= _htmlTranslate("Mother's code"); ?>" title="<?= _htmlTranslate("Enter the mother's code"); ?>" style="width:100%;" value="<?= htmlspecialchars((string) $eidInfo['mother_id']); ?>" />
										</td>
										<th scope="row" style="width:15%;"><label for="mothersName">Nom <span class="mandatory">*</span></label></th>
										<td style="width:35%;">
											<input type="text" class="form-control isRequired" id="mothersName" name="mothersName" placeholder="<?= _htmlTranslate("Mother's name"); ?>" title="<?= _htmlTranslate("Enter the mother's name"); ?>" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['mother_name']); ?>" />
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="mothersDob">Date de naissance <span class="mandatory">*</span></label></th>
										<td>
											<input type="text" class="form-control date isRequired" id="mothersDob" name="mothersDob" placeholder="<?= _htmlTranslate("Date of birth"); ?>" title="<?= _htmlTranslate("Enter the date of birth"); ?>" style="width:100%;" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['mother_dob']); ?>" />
										</td>
										<th scope="row"><label for="mothersMaritalStatus">Etat civil <span class="mandatory">*</span></label></th>
										<td>
											<select class="form-control isRequired" name="mothersMaritalStatus" id="mothersMaritalStatus">
												<option value=''> -- Sélectionner -- </option>
												<option value='single' <?php echo ($eidInfo['mother_marital_status'] == 'single') ? "selected='selected'" : ""; ?>> Single </option>
												<option value='married' <?php echo ($eidInfo['mother_marital_status'] == 'married') ? "selected='selected'" : ""; ?>> Married </option>
												<option value='cohabitating' <?php echo ($eidInfo['mother_marital_status'] == 'cohabitating') ? "selected='selected'" : ""; ?>> Cohabitating </option>
												<option value='widow' <?php echo ($eidInfo['mother_marital_status'] == 'widow') ? "selected='selected'" : ""; ?>> Widow </option>
												<option value='unknown' <?php echo ($eidInfo['mother_marital_status'] == 'unknown') ? "selected='selected'" : ""; ?>> Unknown </option>
											</select>
										</td>
									</tr>

									<tr>
										<th scope="row">
											<h5 style="font-weight:bold;font-size:1.1em;">ID de l'enfant </h5>
										</th>
									</tr>
									<tr>
										<th scope="row"><label for="childId">Code de l’enfant (Patient) <span class="mandatory">*</span></label></th>
										<td>
											<input type="text" class="form-control isRequired patientId" id="childId" name="childId" placeholder="<?= _htmlTranslate("Patient code"); ?>" title="<?= _htmlTranslate("Enter the child's code"); ?>" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['child_id']); ?>" />
										</td>
										<th scope="row"><label for="childName">Nom <span class="mandatory">*</span></label></th>
										<td>
											<input type="text" class="form-control isRequired" id="childName" name="childName" placeholder="<?= _htmlTranslate("Name"); ?>" title="<?= _htmlTranslate("Enter the child's name"); ?>" style="width:100%;" value="<?= htmlspecialchars((string) $eidInfo['child_name']); ?>" />
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="phone">N° Téléphone</label></th>
										<td>
											<input type="text" value="<?= _escapeRequestValue($eidInfo['infant_phone']); ?>" class="form-control isMobile" id="phone" name="phone" placeholder="<?= _htmlTranslate("Phone number"); ?>" title="<?= _htmlTranslate("Enter the phone number"); ?>" style="width:100%;" />
										</td>
										<th scope="row"><label for="childGender"><?= _translate("Sex"); ?> <span class="mandatory">*</span></label></th>
										<td>
											<select class="form-control isRequired" name="childGender" id="childGender">
												<option value=''> -- Sélectionner -- </option>
												<option value='male' <?php echo ($eidInfo['child_gender'] == 'male') ? "selected='selected'" : ""; ?>> <?= _translate("Male"); ?> </option>
												<option value='female' <?php echo ($eidInfo['child_gender'] == 'female') ? "selected='selected'" : ""; ?>> <?= _translate("Female"); ?> </option>
												<option value='unreported' <?php echo ($eidInfo['child_gender'] == 'unreported') ? "selected='selected'" : ""; ?>> <?= _translate("Unreported"); ?> </option>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="childDob">Date de naissance <span class="mandatory">*</span></label></th>
										<td>
											<input type="text" class="form-control date isRequired" id="childDob" name="childDob" placeholder="<?= _htmlTranslate("Date of birth"); ?>" title="<?= _htmlTranslate("Enter the date of birth"); ?>" style="width:100%;" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['child_dob']) ?>" onchange="calculateAgeInMonths();" />
										</td>
										<th scope="row">Age en Jour</th>
										<td><input type="number" value="<?= _escapeRequestValue($eidInfo['child_age_in_days']); ?>" class="form-control " id="childAgeInDays" name="childAgeInDays" placeholder="<?= _htmlTranslate("Age in days"); ?>" title="Age en Jour" style="width:100%;" /></td>
									</tr>
									<tr>
										<th scope="row">Age en mois <span class="mandatory">*</span></th>
										<td><input type="number" value="<?= htmlspecialchars((string) $eidInfo['child_age']); ?>" maxlength="3" oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))" class="form-control isRequired" id="childAge" name="childAge" placeholder="<?php echo _htmlTranslate("Age in years"); ?>" title="<?= _htmlTranslate("Enter the age in years"); ?>" style="width:100%;" onchange="$('#childDob').val('')" /></td>
										<th scope="row">Age en semaines</th>
										<td><input type="number" value="<?= htmlspecialchars((string) $eidInfo['child_age_in_weeks']); ?>" maxlength="5" oninput="this.value=this.value.slice(0,$(this).attr('maxlength'))" class="form-control " id="childAgeInWeeks" name="childAgeInWeeks" placeholder="<?php echo _htmlTranslate("Age in weeks"); ?>" title="<?php echo _htmlTranslate("Age in weeks"); ?>" style="width:100%;" /></td>
									</tr>
								</table>
								<br><br>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<th scope="row" colspan=6>
											<h4>2. Management de la mère</h4>
										</th>
									</tr>
									<tr>
										<th scope="row" colspan=2>ARV donnés à la maman pendant la grossesse:<span class="mandatory">*</span></th>
										<td colspan=4>
											<input type="checkbox" class="isRequired" title="<?= _htmlTranslate("Select the ART given to the mother"); ?>" name="motherTreatment[]" value="Nothing" <?php echo in_array('Nothing', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> Rien &nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="ARV Initiated during Pregnancy" <?php echo in_array('ARV Initiated during Pregnancy', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> ARV débutés durant la grossesse
											&nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="ARV Initiated prior to Pregnancy" <?php echo in_array('ARV Initiated prior to Pregnancy', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> ARV débutés avant la grossesse
											&nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="ARV at Child Birth" <?php echo in_array('ARV at Child Birth', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> ARV à l’accouchement
											&nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="Option B plus" <?php echo in_array('Option B plus', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> Option B plus <br><br>
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="AZT/3TC/NVP" <?php echo in_array('AZT/3TC/NVP', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> AZT/3TC/NVP &nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="TDF/3TC/EFV" <?php echo in_array('TDF/3TC/EFV', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> TDF/3TC/EFV &nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="Other" <?php echo in_array('Other', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> onclick="$('#motherTreatmentOther').prop('disabled', function(i, v) { return !v; });" />
											Autres (à préciser): <input class="form-control" style="max-width:200px;display:inline;" disabled="disabled" placeholder="<?= _htmlTranslate("Others"); ?>" type="text" name="motherTreatmentOther" id="motherTreatmentOther" value="<?= _escapeRequestValue($eidInfo['mother_treatment_other']); ?>" />
											&nbsp;&nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="motherTreatment[]" value="Unknown" <?php echo in_array('Unknown', $eidInfo['mother_treatment']) ? "checked='checked'" : ""; ?> /> Inconnu
										</td>
									</tr>
									<tr>
										<th scope="row" style="vertical-align:middle;">CD4</th>
										<td style="vertical-align:middle;">
											<div class="input-group">
												<input type="text" class="form-control" id="mothercd4" name="mothercd4" placeholder="<?= _htmlTranslate("CD4"); ?>" title="CD4" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['mother_cd4']); ?>" />
												<div class="input-group-addon">/mm3</div>
											</div>
										</td>
										<th scope="row" style="vertical-align:middle;">Viral Load</th>
										<td style="vertical-align:middle;">
											<div class="input-group">
												<input type="number" class="form-control" id="motherViralLoadCopiesPerMl" name="motherViralLoadCopiesPerMl" placeholder="<?= _htmlTranslate("Viral load (copies/mL)"); ?>" title="Mother's Viral Load" style="width:100%;" value="<?= _escapeRequestValue($eidInfo['mother_vl_result']); ?>" />
												<div class="input-group-addon">copies/mL</div>
											</div>
										</td>
										<td style="vertical-align:middle;">- OR -</td>
										<td style="vertical-align:middle;">
											<select class="form-control" title="Mother's Viral Load" name="motherViralLoadText" id="motherViralLoadText" onchange="updateMotherViralLoad();">
												<option value=''> -- Sélectionner -- </option>
												<option value='tnd' <?php echo ($eidInfo['mother_vl_result'] == 'tnd') ? "selected='selected'" : ""; ?>> Target Not Detected </option>
												<option value='bdl' <?php echo ($eidInfo['mother_vl_result'] == 'bdl') ? "selected='selected'" : ""; ?>> Below Detection Limit </option>
												<option value='< 20' <?php echo ($eidInfo['mother_vl_result'] == '< 20') ? "selected='selected'" : ""; ?>>
													< 20 </option>
												<option value='< 40' <?php echo ($eidInfo['mother_vl_result'] == '< 40') ? "selected='selected'" : ""; ?>>
													< 40 </option>
												<option value='invalid' <?php echo ($eidInfo['mother_vl_result'] == 'invalid') ? "selected='selected'" : ""; ?>> Invalid
												</option>
											</select>
										</td>
									</tr>

								</table>

								<br><br>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<th scope="row" colspan=2>
											<h4>3. Mangement de l’enfant</h4>
										</th>
									</tr>
									<tr>
										<th scope="row">Bébé a reçu:<br>(Cocher tout ce qui est reçu, Rien, ou inconnu)<span class="mandatory">*</span>
										</th>
										<td>
											<input type="checkbox" class="isRequired" title="<?= _htmlTranslate("Select the ART given to the child"); ?>" name="childTreatment[]" value="Nothing" <?php echo in_array('Nothing', $eidInfo['child_treatment']) ? "checked='checked'" : ""; ?> />&nbsp;Rien &nbsp; &nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="childTreatment[]" value="AZT" <?php echo in_array('AZT', $eidInfo['child_treatment']) ? "checked='checked'" : ""; ?> />&nbsp;AZT &nbsp; &nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="childTreatment[]" value="NVP" <?php echo in_array('NVP', $eidInfo['child_treatment']) ? "checked='checked'" : ""; ?> />&nbsp;NVP &nbsp; &nbsp;&nbsp;&nbsp;
											<input type="checkbox" class="isRequired" name="childTreatment[]" value="Unknown" <?php echo in_array('Unknown', $eidInfo['child_treatment']) ? "checked='checked'" : ""; ?> />&nbsp;Inconnu &nbsp; &nbsp;&nbsp;&nbsp;
										</td>

										<th scope="row">
											<label for="isInfantReceivingTratment">Bébé reçoit-il le traitement?</label>
										</th>
										<td>
											<select class="form-control" id="isInfantReceivingTratment" name="isInfantReceivingTratment" title="<?= _htmlTranslate("Select whether the baby is receiving treatment"); ?>" style="width:100%;" onchange="var display = this.value === 'Oui' ? '' : 'none'; var elements = document.getElementsByClassName('specific-infant-treatment'); for(var i=0; i<elements.length; i++) elements[i].style.display = display;">
												<option value=""> -- Sélectionner -- </option>
												<option value="Oui" <?php echo ($eidInfo['is_infant_receiving_treatment'] == 'Oui') ? "selected='selected'" : ""; ?>>Oui</option>
												<option value="Non" <?php echo ($eidInfo['is_infant_receiving_treatment'] == 'Non') ? "selected='selected'" : ""; ?>>Non</option>
												<option value="Inconnu" <?php echo ($eidInfo['is_infant_receiving_treatment'] == 'Inconnu') ? "selected='selected'" : ""; ?>>Inconnu</option>
											</select>
										</td>
									</tr>
									<tr>
										<th class="specific-infant-treatment" style="display: <?php echo ($eidInfo['is_infant_receiving_treatment'] == 'Oui') ? "" : "none"; ?>;" scope="row">
											<label for="specificInfantTreatment">Si Oui à préciser<span class="mandatory">*</span></label>
										</th>
										<td class="specific-infant-treatment" style="display: <?php echo ($eidInfo['is_infant_receiving_treatment'] == 'Oui') ? "" : "none"; ?>;">
											<select class="form-control" name="specificInfantTreatment" id="specificInfantTreatment" title="<?= _htmlTranslate("Select the details"); ?>" onchange="document.getElementById('specificInfantTreatmentOther').style.display = this.value === 'Autres' ? '' : 'none';">
												<option value="">-- Raison de la PCR (cocher une) --</option>
												<option value="1st test pour bébé exposé (4 à 6 semaines)" <?php echo ($eidInfo['specific_infant_treatment'] == '1st test pour bébé exposé (4 à 6 semaines)') ? "selected='selected'" : ""; ?>>1st test pour bébé exposé (4 à 6 semaines)</option>
												<option value="1st test pour bébé exposé (plus de 6 semaines)" <?php echo ($eidInfo['specific_infant_treatment'] == '1st test pour bébé exposé (plus de 6 semaines)') ? "selected='selected'" : ""; ?>>1st test pour bébé exposé (plus de 6 semaines)</option>
												<option value="Test à 9 mois" <?php echo ($eidInfo['specific_infant_treatment'] == 'Test à 9 mois') ? "selected='selected'" : ""; ?>>Test à 9 mois</option>
												<option value="Test à plus de 9 mois" <?php echo ($eidInfo['specific_infant_treatment'] == 'Test à plus de 9 mois') ? "selected='selected'" : ""; ?>>Test à plus de 9 mois</option>
												<option value="1st test pour bébé malade" <?php echo ($eidInfo['specific_infant_treatment'] == '1st test pour bébé malade') ? "selected='selected'" : ""; ?>>1st test pour bébé malade</option>
												<option value="Répéter car problème avec 1er test" <?php echo ($eidInfo['specific_infant_treatment'] == 'Répéter car problème avec 1er test') ? "selected='selected'" : ""; ?>>Répéter car problème avec 1er test</option>
												<option value="Répéter pour confirmer 1er résultat" <?php echo ($eidInfo['specific_infant_treatment'] == 'Répéter pour confirmer 1er résultat') ? "selected='selected'" : ""; ?>>Répéter pour confirmer 1er résultat</option>
												<option value="Répéter test après arrêt allaitement" <?php echo ($eidInfo['specific_infant_treatment'] == 'Répéter test après arrêt allaitement') ? "selected='selected'" : ""; ?>>Répéter test après arrêt allaitement</option>
												<option value="maternel (6 semaines au moins après arrêt allaitement)" <?php echo ($eidInfo['specific_infant_treatment'] == 'maternel (6 semaines au moins après arrêt allaitement)') ? "selected='selected'" : ""; ?>>maternel (6 semaines au moins après arrêt allaitement)</option>
												<option value="Autres" <?php echo ($eidInfo['specific_infant_treatment'] == 'Autres') ? "selected='selected'" : ""; ?>>Autres (à préciser)</option>
											</select>
											<input type="text" placeholder="<?= _htmlTranslate("Other, specify"); ?>" title="Veuillez préciser si autre" id="specificInfantTreatmentOther" name="specificInfantTreatmentOther" class="form-control" value="<?= _escapeRequestValue($eidInfo['specific_infant_treatment_other'] ?? ''); ?>" style="display: <?php echo ($eidInfo['specific_infant_treatment'] == 'Autres') ? 'block' : 'none'; ?>;" />
										</td>
										<th scope="row">Bébé a arrêté allaitement maternel ?<span class="mandatory">*</span></th>
										<td>
											<select class="form-control isRequired" name="hasInfantStoppedBreastfeeding" id="hasInfantStoppedBreastfeeding">
												<option value=''> -- Sélectionner -- </option>
												<option value="yes" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
												<option value="no" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == 'no') ? "selected='selected'" : ""; ?> /> Non </option>
												<option value="unknown" <?php echo ($eidInfo['has_infant_stopped_breastfeeding'] == 'unknown') ? "selected='selected'" : ""; ?> /> Inconnu </option>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row"><label for="ageBreastfeedingStopped">Age (mois) arrêt allaitement : <span class="mandatory" style="display:none;">*</span></label></th>
										<td>
											<input type="number" class="form-control" style="max-width:200px;display:inline;" placeholder="<?= _htmlTranslate("Age (months) breastfeeding stopped"); ?>" type="text" name="ageBreastfeedingStopped" id="ageBreastfeedingStopped" value="<?= _escapeRequestValue($eidInfo['age_breastfeeding_stopped_in_months']); ?>" />
										</td>

										<th scope="row"><label for="choiceOfFeeding">Choix d’allaitement de bébé : <span class="mandatory" style="display:none;">*</span></label></th>
										<td>
											<select class="form-control" name="choiceOfFeeding" id="choiceOfFeeding">
												<option value=''> -- Sélectionner -- </option>
												<option value="Breastfeeding only" <?php echo ($eidInfo['choice_of_feeding'] == 'Breastfeeding only') ? "selected='selected'" : ""; ?>> Allaitement seul </option>
												<option value="Milk substitute" <?php echo ($eidInfo['choice_of_feeding'] == 'Milk substitute') ? "selected='selected'" : ""; ?>> Substitut de lait </option>
												<option value="Combination" <?php echo ($eidInfo['choice_of_feeding'] == 'Combination') ? "selected='selected'" : ""; ?>> Mixte </option>
												<option value="Other" <?php echo ($eidInfo['choice_of_feeding'] == 'Other') ? "selected='selected'" : ""; ?>> Autre </option>
											</select>
										</td>
									</tr>
									<tr>
										<th scope="row">Cotrimoxazole donné au bébé?<span class="mandatory">*</span></th>
										<td>
											<select class="form-control isRequired" name="isCotrimoxazoleBeingAdministered" id="isCotrimoxazoleBeingAdministered">
												<option value=''> -- Sélectionner -- </option>
												<option value="no" <?php echo ($eidInfo['is_cotrimoxazole_being_administered_to_the_infant'] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
												<option value="Yes, takes CTX everyday" <?php echo ($eidInfo['is_cotrimoxazole_being_administered_to_the_infant'] == 'Yes, takes CTX everyday') ? "selected='selected'" : ""; ?>> Oui, prend
													CTX chaque jour </option>
												<option value="Starting on CTX today" <?php echo ($eidInfo['is_cotrimoxazole_being_administered_to_the_infant'] == 'Starting on CTX today') ? "selected='selected'" : ""; ?>> Commence CTX
													aujourd’hui </option>
											</select>

										</td>
									</tr>
								</table>

								<br><br>
								<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
									<tr>
										<th scope="row" colspan=2>
											<h4>4. Information sur l’échantillon</h4>
										</th>
									</tr>
									<tr>
										<th scope="row">Date de collecte <span class="mandatory">*</span></th>
										<td>
											<input class="form-control isRequired" type="text" name="sampleCollectionDate" id="sampleCollectionDate" placeholder="<?= _htmlTranslate("Collection date"); ?>" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['sample_collection_date']); ?>" onchange="checkCollectionDate(this.value);" />
											<span class="expiredCollectionDate" style="color:red; display:none;"></span>
										</td>

										<th scope="row">Tel. du préleveur <span class="mandatory">*</span></th>
										<td>
											<input class="form-control isRequired" type="text" name="sampleRequestorPhone" id="sampleRequestorPhone" placeholder="<?= _htmlTranslate("Sample collector's phone number"); ?>" value="<?= htmlspecialchars((string) $eidInfo['sample_requestor_phone']); ?>" />
										</td>
									</tr>
									<tr>
										<th scope="row" style="width:15%;"> Type d'échantillon<span class="mandatory">*</span></th>
										<td style="width:35%;">
											<select name="specimenType" id="specimenType" class="form-control isRequired" title="<?= _htmlTranslate("Select the sample type"); ?>" style="width:100%">
												<option value="">-- Selecione --</option>
												<?php foreach ($sampleResult as $name) { ?>
													<option value="<?= _escapeRequestValue($name['sample_id']); ?>" <?php echo ($eidInfo['specimen_type'] == $name['sample_id']) ? "selected='selected'" : ""; ?>><?= $name['sample_name']; ?></option>
												<?php } ?>
											</select>
										</td>

										<th scope="row" style="width:15%;">Nom du demandeur<span class="mandatory">*</span></th>
										<td style="width:35%;">
											<input class="form-control isRequired" type="text" name="sampleRequestorName" id="sampleRequestorName" placeholder="<?= _htmlTranslate("Requester's name"); ?>" value="<?= htmlspecialchars((string) $eidInfo['sample_requestor_name']); ?>" />
										</td>
									</tr>
									<tr>
										<th scope="row">Raison de la PCR (cocher une):<span class="mandatory">*</span></th>
										<td>
											<select class="form-control isRequired" name="pcrTestReason" id="pcrTestReason">
												<option value=''> -- Sélectionner -- </option>
												<option value="Nothing" <?php echo ($eidInfo['reason_for_pcr'] == 'Nothing') ? "selected='selected'" : ""; ?>> Rien</option>
												<option value="First Test for exposed baby" <?php echo ($eidInfo['reason_for_pcr'] == 'First Test for exposed baby') ? "selected='selected'" : ""; ?>> 1st test pour bébé exposé</option>
												<option value="First test for sick baby" <?php echo ($eidInfo['reason_for_pcr'] == 'First test for sick baby') ? "selected='selected'" : ""; ?>> 1st test pour bébé malade</option>
												<option value="Test at 9 months" <?php echo ($eidInfo['reason_for_pcr'] == 'Test at 9 months') ? "selected='selected'" : ""; ?>> <?= _htmlTranslate("Test at 9 months"); ?></option>
												<option value="Test after 9 months" <?php echo ($eidInfo['reason_for_pcr'] == 'Test after 9 months') ? "selected='selected'" : ""; ?>> <?= _htmlTranslate("Test after 9 months"); ?></option>
												<option value="Repeat due to problem with first test" <?php echo ($eidInfo['reason_for_pcr'] == 'Repeat due to problem with first test') ? "selected='selected'" : ""; ?>> Répéter car problème avec
													1er test</option>
												<option value="Repeat to confirm the first result" <?php echo ($eidInfo['reason_for_pcr'] == 'Repeat to confirm the first result') ? "selected='selected'" : ""; ?>> Répéter pour confirmer 1er résultat
												</option>
												<option value="Repeat test once breastfeeding is stopped" <?php echo ($eidInfo['reason_for_pcr'] == 'Repeat test once breastfeeding is stopped') ? "selected='selected'" : ""; ?>> Répéter test après arrêt
													allaitement maternel (6 semaines au moins après arrêt allaitement)
												</option>
											</select>

										</td>
									</tr>
									<tr>
										<th scope="row" colspan=2><strong>Pour enfant de 9 mois ou plus</strong></th>
									</tr>
									<tr>
										<th scope="row">Test rapide effectué? </th>
										<td>
											<select class="form-control" name="rapidTestPerformed" id="rapidTestPerformed">
												<option value=''> -- Sélectionner -- </option>
												<option value="yes" <?php echo ($eidInfo['rapid_test_performed'] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
												<option value="no" <?php echo ($eidInfo['rapid_test_performed'] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
											</select>
										</td>

										<th scope="row">Si oui, date :</th>
										<td>
											<input class="form-control date" type="text" name="rapidtestDate" id="rapidtestDate" placeholder="<?= _htmlTranslate("If yes, date"); ?>" value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['rapid_test_date']); ?>" />
										</td>
									</tr>
									<tr>
										<th scope="row">Résultat test rapide</th>
										<td>
											<select class="form-control" name="rapidTestResult" id="rapidTestResult">
												<option value=''> -- Sélectionner -- </option>
												<?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
													<option value="<?= _escapeRequestValue($eidResultKey); ?>" <?php echo ($eidInfo['rapid_test_result'] == $eidResultKey) ? "selected='selected'" : ""; ?>> <?php echo $eidResultValue; ?>
													</option>
												<?php } ?>
											</select>
										</td>
									</tr>
								</table>
							</div>
						</div>
						<?php if (!$general->isSTSInstance()) { ?>
							<div class="box box-primary">
								<div class="box-body">
									<div class="box-header with-border">
										<h3 class="box-title">B. Réservé au laboratoire d’analyse </h3>
									</div>
									<table aria-describedby="table" class="table" aria-hidden="true" style="width:100%">
										<tr>
											<td style="width: 25%;"><label for="testingPlatform">Technique utilisée<span class="mandatory test-date-mandatory" style="display:none;">*</span> </label></td>
											<td style="width: 25%;">
												<select name="eidPlatform" id="eidPlatform" class="form-control" title="<?= _htmlTranslate("Select the EID testing platform"); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" onchange="getVlResults(this.value)">
													<?= $general->generateSelectOptions($testPlatformList, $eidInfo['eid_test_platform'] . '##' . $eidInfo['instrument_id'], '-- Select --'); ?>
												</select>
											</td>
											<th scope="row" style="width:15%;"><label for="">Date de réception de l'échantillon <span class="mandatory test-date-mandatory" style="display:none;">*</span></label></th>
											<td style="width:35%;">
												<input type="text" class="form-control dateTime" id="sampleReceivedDate" name="sampleReceivedDate" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="<?= _htmlTranslate("Enter the sample received date"); ?>" <?php echo $labFieldDisabled; ?> value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['sample_received_at_lab_datetime'], true) ?>" style="width:100%;" />
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label for=""><?php echo _translate('Freezer'); ?> <em class="fas fa-edit"></em> :</label></td>
											<td style="width: 25%;">
												<select class="form-control select2 editableSelect" id="freezer" name="freezer" placeholder="<?php echo _htmlTranslate('Enter Freezer'); ?>" title="<?php echo _htmlTranslate('Enter Freezer'); ?>">
													<?= $general->generateSelectOptions($storageInfo, $storageObj->storageId, '-- Select --') ?>
												</select>
											</td>
											<td style="width: 25%;"><label for="rack"><?php echo _translate('Rack'); ?> : </label> </td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="rack" name="rack" value="<?= _escapeRequestValue($storageObj->rack); ?>" placeholder="<?php echo _htmlTranslate('Rack'); ?>" title="<?php echo _htmlTranslate('Enter rack'); ?>" value="<?= _escapeRequestValue($storageObj->rack); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label for=""><?php echo _translate('Box'); ?> :
												</label></td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="box" name="box" value="<?= _escapeRequestValue($storageObj->box); ?>" placeholder="<?php echo _htmlTranslate('Box'); ?>" title="<?php echo _htmlTranslate('Enter box'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
											<td style="width: 25%;"><label for="position"><?php echo _translate('Position'); ?> : </label> </td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="position" name="position" value="<?= _escapeRequestValue($storageObj->position); ?>" placeholder="<?php echo _htmlTranslate('Position'); ?>" title="<?php echo _htmlTranslate('Enter position'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
										</tr>
										<tr>
											<td style="width: 25%;"><label for=""><?php echo _translate('Volume (ml)'); ?> :
												</label></td>
											<td style="width: 25%;">
												<input type="text" class="form-control" id="volume" name="volume" value="<?= _escapeRequestValue($storageObj->volume); ?>" placeholder="<?php echo _htmlTranslate('Volume'); ?>" title="<?php echo _htmlTranslate('Enter volume'); ?>" <?php echo $labFieldDisabled; ?> style="width:100%;" />
											</td>
											<th scope="row">Is Sample Rejected?<span class="mandatory decision-mandatory" style="display:none;">*</span></th>
											<td>
												<select class="form-control" name="isSampleRejected" id="isSampleRejected" onchange="checkTestStatus(true);">
													<option value=''> -- Sélectionner -- </option>
													<option value="yes" <?php echo ($eidInfo['is_sample_rejected'] == 'yes') ? "selected='selected'" : ""; ?>> Oui </option>
													<option value="no" <?php echo ($eidInfo['is_sample_rejected'] == 'no') ? "selected='selected'" : ""; ?>> Non </option>
												</select>
											</td>
										</tr>
										<tr class="rejected" style="display: none;">
											<th scope="row">Raison du rejet<span class="mandatory rejection-mandatory" style="display:none;">*</span></th>
											<td>
												<select name="sampleRejectionReason" id="sampleRejectionReason" class="form-control labSection" title="Veuillez choisir la raison du rejet" <?php echo $labFieldDisabled; ?>>
													<option value=""><?= _translate("-- Select --"); ?> </option>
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
											<th scope="row">Date de rejet<span class="mandatory rejection-mandatory" style="display:none;">*</span></th>
											<td><input value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['rejection_on']); ?>" class="form-control date" type="text" name="rejectionDate" id="rejectionDate" placeholder="<?= _htmlTranslate("Rejection date"); ?>" title="Veuillez choisir la date rejetée" /></td>
										</tr>
										<tr>
											<th scope="row"><label for="">Test effectué le<span class="mandatory test-date-mandatory" style="display:none;">*</span> </label></th>
											<td>
												<input type="text" class="form-control dateTime" id="sampleTestedDateTime" name="sampleTestedDateTime" placeholder="<?= _htmlTranslate("Enter date"); ?>" title="Test effectué le" <?php echo $labFieldDisabled; ?> value="<?php echo DateUtility::humanReadableDateFormat($eidInfo['sample_tested_datetime'], true) ?>" style="width:100%;" />
											</td>
											<th scope="row">Résultat<span class="mandatory test-date-mandatory" style="display:none;">*</span></th>
											<td>
												<select class="form-control result-focus" name="result" id="result">
													<option value=''> -- Sélectionner -- </option>
													<?php foreach ($eidResults as $eidResultKey => $eidResultValue) { ?>
														<option value="<?= _escapeRequestValue($eidResultKey); ?>" <?php echo ($eidInfo['result'] == $eidResultKey) ? "selected='selected'" : ""; ?>> <?php echo $eidResultValue; ?> </option>
													<?php } ?>

												</select>
											</td>
										</tr>
										<tr>
											<th scope="row">Revu le<span class="mandatory review-mandatory" style="display:none;">*</span></th>
											<td><input type="text" value="<?= _escapeRequestValue($eidInfo['result_reviewed_datetime']); ?>" name="reviewedOn" id="reviewedOn" class="dateTime disabled-field form-control" placeholder="<?= _htmlTranslate("Review date"); ?>" title="<?= _htmlTranslate("Enter the review date"); ?>" /></td>
											<th scope="row">Revu par<span class="mandatory review-mandatory" style="display:none;">*</span></th>
											<td>
												<select name="reviewedBy" id="reviewedBy" class="select2 form-control" title="<?= _htmlTranslate("Select who reviewed the result"); ?>" style="width: 100%;">
													<?= $general->generateSelectOptions($userInfo, $eidInfo['result_reviewed_by'], '-- Select --'); ?>
												</select>
											</td>
										</tr>
										<tr>
											<th scope="row">Approuvé le<span class="mandatory review-mandatory" style="display:none;">*</span></th>
											<td>
												<input type="text" name="approvedOnDateTime" id="approvedOnDateTime" value="<?= _escapeRequestValue($eidInfo['result_approved_datetime']); ?>" class="dateTime form-control" placeholder="<?= _htmlTranslate("Approved on"); ?>" title="<?= _htmlTranslate("Enter the approval date"); ?>" />
											</td>
											<th scope="row">Approuvé par<span class="mandatory review-mandatory" style="display:none;">*</span></th>
											<td>
												<select name="approvedBy" id="approvedBy" class="select2 form-control" title="<?= _htmlTranslate("Select who approved the result"); ?>" style="width: 100%;">
													<?= $general->generateSelectOptions($userInfo, $eidInfo['result_approved_by'], '-- Select --'); ?>
												</select>
											</td>
										</tr>
										<tr class="change-reason">
											<th scope="row" class="change-reason" style="display: none;">Raison du
												changement <span class="mandatory">*</span></th>
											<td class="change-reason" style="display: none;"><textarea name="reasonForChanging" id="reasonForChanging" class="form-control" placeholder="<?= _htmlTranslate("Reason for the change"); ?>" title="Veuillez saisir la raison du changement"></textarea></td>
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
						<input type="hidden" name="revised" id="revised" value="no" />
						<input type="hidden" name="formId" id="formId" value="3" />
						<input type="hidden" name="eidSampleId" id="eidSampleId" value="<?= htmlspecialchars((string) $eidInfo['eid_id']); ?>" />
						<input type="hidden" name="sampleCodeCol" id="sampleCodeCol" value="<?= htmlspecialchars((string) $eidInfo['sample_code']); ?>" />
						<input type="hidden" name="oldStatus" id="oldStatus" value="<?= htmlspecialchars((string) $eidInfo['result_status']); ?>" />
						<input type="hidden" name="provinceCode" id="provinceCode" />
						<input type="hidden" name="provinceId" id="provinceId" />

						<a class="btn btn-primary" href="javascript:void(0);" onclick="validateNow();return false;"><?= _htmlTranslate("Save"); ?></a>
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
			$("#district").html("<option value=''> -- Sélectionner -- </option>");
		}
		$.unblockUI();
	}

	function setPatientDetails(pDetails) {
		var patientArray = JSON.parse(pDetails);
		// Only ever switched on: a pick must not undo the choice to encrypt
		if (patientArray['is_encrypted'] === 'yes') {
			$("#encryptPII").val('yes');
		}
		//   //console.log(patientArray);
		// Nothing of the earlier child may stay behind when another child is picked.
		// Two records without an ID cannot be told apart, so they count as two children.
		const childId = String(patientArray['child_id'] ?? '').trim();
		if (isAnotherPatient(childId, '#childId') || childId === '') {
			$("#email, #phone, #mothercd4, #motherViralLoadCopiesPerMl, #motherViralLoadText").val('');
			$('input[name="motherTreatment[]"], input[name="childTreatment[]"]').prop('checked', false);
			$("#motherTreatmentOther").val('').prop('disabled', true);
			$("#specificInfantTreatmentOther").val('');
			$("#isInfantReceivingTratment, #specificInfantTreatment").val('').trigger('change');
			$("#ageBreastfeedingStopped, #choiceOfFeeding, #isCotrimoxazoleBeingAdministered").val('');
			$("#hasInfantStoppedBreastfeeding").val('').trigger('change');
			$("#pcrTestReason, #rapidTestPerformed, #rapidtestDate, #rapidTestResult").val('');
		}
		$("#childId").val(patientArray['child_id']);
		$("#childName").val(patientArray['name']);
		$("#childGender").val(patientArray['gender']);
		setPickedChildAge(patientArray['dob'], patientArray['age']);
		$("#mothersId").val(patientArray['mother_id']);
		$("#mothersName").val(patientArray['mother_name']);
		$("#mothersDob").val(patientArray['mother_dob']);
		$("#mothersMaritalStatus").val(patientArray['mother_marital_status']);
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
					testType: 'eid'
				},
				function(data) {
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
			$("#motherViralLoadCopiesPerMl").removeClass('isRequired');
		}

	}

	function storageEditableSelect(id, _fieldName, fieldId, table, _placeholder) {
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
						fieldId: fieldId,
						tableName: table,
						q: params.term, // search term
						page: params.page,
						labId: $("#labId").val(),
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

	$(document).ready(function() {
		checkCollectionDate('<?php echo _jsStringEscape($eidInfo['sample_collection_date']); ?>');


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
		getfacilityProvinceDetails($("#facilityId").val());
		<?php
		if (isset($eidInfo['mother_treatment']) && in_array('Other', $eidInfo['mother_treatment'])) {
		?>
			$('#motherTreatmentOther').prop('disabled', false);
		<?php
		}
		?>

		<?php
		if (!empty($eidInfo['mother_vl_result'])) {
		?>
			updateMotherViralLoad();
		<?php
		} ?>

		$("#motherViralLoadCopiesPerMl").on("change keyup paste", function() {
			var motherVl = $("#motherViralLoadCopiesPerMl").val();
			//var motherVlText = $("#motherViralLoadText").val();
			if (motherVl != '') {
				$("#motherViralLoadText").val('');
				$("#motherViralLoadText").removeClass('isRequired');

			}
		});

		storageEditableSelect('freezer', 'storage_code', 'storage_id', 'lab_storage', 'Freezer Code');
		checkBreastfeedingStatus();

		$("#result").on('change', function() { checkTestStatus(false); });
		checkTestStatus(false);
	});

	$("#hasInfantStoppedBreastfeeding").change(function() {
		checkBreastfeedingStatus();
	});

	function checkBreastfeedingStatus() {
		var status = $("#hasInfantStoppedBreastfeeding").val();
		if (status === 'yes') {
			addMandatoryField('ageBreastfeedingStopped');
			addMandatoryField('choiceOfFeeding');
		} else {
			removeMandatoryField('ageBreastfeedingStopped');
			removeMandatoryField('choiceOfFeeding');
		}
	}

	function addMandatoryField(fieldId) {
		$('label[for="' + fieldId + '"] .mandatory').show();
		$('#' + fieldId).addClass('isRequired');
	}

	function removeMandatoryField(fieldId) {
		$('label[for="' + fieldId + '"] .mandatory').hide();
		$('#' + fieldId).removeClass('isRequired');
	}

	function checkTestStatus(clearValues) {
		var status = $("#isSampleRejected").val();
		var resultVal = ($("#result").val() || '').trim();
		var $reviewApprove = $("#reviewedOn, #reviewedBy, #approvedOnDateTime, #approvedBy");
		var $testFields = $("#eidPlatform, #sampleReceivedDate, #sampleTestedDateTime, #result");
		var $rejectionFields = $("#sampleRejectionReason, #rejectionDate");

		$("#isSampleRejected").removeClass('isRequired');
		$testFields.removeClass('isRequired');
		$rejectionFields.removeClass('isRequired');
		$reviewApprove.removeClass('isRequired');
		$(".test-date-mandatory, .rejection-mandatory, .review-mandatory, .decision-mandatory").hide();

		var activated = (status === 'yes' || status === 'no' || resultVal !== '');

		if (!activated) {
			$(".rejected").hide();
			return;
		}

		$("#isSampleRejected").addClass('isRequired');
		$(".decision-mandatory").show();
		$reviewApprove.addClass('isRequired');
		$(".review-mandatory").show();

		if (status === 'yes') {
			$(".rejected").show();
			$rejectionFields.addClass('isRequired');
			$(".rejection-mandatory").show();
			if (clearValues) {
				$("#result, #sampleTestedDateTime").val('');
				$("#eidPlatform").val('').trigger('change.select2');
			}
		} else {
			$(".rejected").hide();
			$testFields.addClass('isRequired');
			$(".test-date-mandatory").show();
			if (clearValues) {
				$rejectionFields.val('');
			}
		}
	}
</script>