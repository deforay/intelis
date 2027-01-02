<?php

use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\GlobalConfigFormService;
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\ContainerRegistry;

$title = _translate("General Configuration");

require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

$instanceQuery = "SELECT * FROM s_vlsm_instance
					WHERE vlsm_instance_id= ?";
$instanceResult = $db->rawQuery($instanceQuery, [$_SESSION['instanceId']]);


$formQuery = "SELECT * FROM s_available_country_forms
				ORDER by form_name ASC";
$formResult = $db->query($formQuery);
$globalConfigQuery = "SELECT * FROM global_config";
$configResult = $db->query($globalConfigQuery);
$arr = [];
// now we create an associative array so that we can easily create view variables
$counter = count($configResult);
// now we create an associative array so that we can easily create view variables
for ($i = 0; $i < $counter; $i++) {
	$arr[$configResult[$i]['name']] = $configResult[$i]['value'];
}

// As stored. A Sample ID prefix saved empty means no prefix, a missing one means the
// code of the test, and the next line makes both null.
$savedConfig = $arr;
$arr = MiscUtility::arrayEmptyStringsToNull($arr);

// Get locale directory list
$localeLists = $general->getLocaleList((int) ($arr['vl_form'] ?? 0));

$facilityReportFormat = (array) json_decode((string) $arr['report_format']);
$vlTestingLabs = $facilitiesService->getTestingLabs('vl');

// A row with the Yes/No choice for the QR code on printed results. A report without a saved
// choice prints no code.
$showQrCodeChoice = static function (string $setting, string $label) use ($arr): void {
	$chosen = ($arr[$setting] ?? '') === 'yes' ? 'yes' : 'no'; ?>
	<div class="row">
		<div class="col-md-6">
			<div class="form-group">
				<label for="<?= $setting; ?>" class="col-lg-4 control-label"><?= $label; ?></label>
				<div class="col-lg-4">
					<select id="<?= $setting; ?>" name="<?= $setting; ?>" class="form-control readPage"
						title="<?= $label; ?>">
						<option value="yes" <?= $chosen === 'yes' ? 'selected' : ''; ?>><?= _translate("Yes"); ?></option>
						<option value="no" <?= $chosen === 'no' ? 'selected' : ''; ?>><?= _translate("No"); ?></option>
					</select>
				</div>
			</div>
		</div>
	</div>
<?php };
// One half of a row: a Yes/No choice, or a number of days.
$showYesNo = static function (string $setting, string $label) use ($arr): void {
	$chosen = GlobalConfigFormService::isOn($setting, $arr[$setting] ?? null) ? 'yes' : 'no'; ?>
	<div class="col-md-6">
		<div class="form-group">
			<label for="<?= $setting; ?>" class="col-lg-4 control-label"><?= $label; ?></label>
			<div class="col-lg-8">
				<select id="<?= $setting; ?>" name="<?= $setting; ?>" class="form-control readPage">
					<option value="yes" <?= $chosen === 'yes' ? 'selected' : ''; ?>><?= _translate("Yes"); ?></option>
					<option value="no" <?= $chosen === 'no' ? 'selected' : ''; ?>><?= _translate("No"); ?></option>
				</select>
			</div>
		</div>
	</div>
<?php };
$showDays = static function (string $setting, string $label, string $help) use ($arr): void { ?>
	<div class="col-md-6">
		<div class="form-group">
			<label for="<?= $setting; ?>" class="col-lg-4 control-label"><?= $label; ?></label>
			<div class="col-lg-8">
				<input type="number" id="<?= $setting; ?>" name="<?= $setting; ?>"
					class="form-control readPage isRequired" title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>"
					min="<?= GlobalConfigFormService::DAYS[$setting]; ?>"
					max="<?= GlobalConfigFormService::MOST_DAYS; ?>" step="1"
					aria-describedby="<?= $setting; ?>_help"
					value="<?= _escapeRequestValue($arr[$setting] ?? ''); ?>" />
				<span class="help-block" id="<?= $setting; ?>_help"><?= $help; ?></span>
			</div>
		</div>
	</div>
<?php };
// A key is never sent to the browser, and no field saves it.
$showKey = static function (string $label, string $text, string $help = ''): void { ?>
	<div class="col-md-6">
		<div class="form-group">
			<span class="col-lg-4 control-label"><strong><?= $label; ?></strong></span>
			<div class="col-lg-8">
				<p class="form-control-static config-key"><?= htmlspecialchars($text); ?></p>
				<?php if ($help !== '') { ?>
					<span class="help-block"><?= $help; ?></span>
				<?php } ?>
			</div>
		</div>
	</div>
<?php };

/** @var GlobalConfigFormService $formRules */
$formRules = ContainerRegistry::get(GlobalConfigFormService::class);
$isSts = $general->isSTSInstance();
$isLis = $general->isLISInstance();
$sharedNames = $isSts || $isLis ? array_keys($formRules->sharedSettings()) : [];

// Only this form prints a code on these reports.
$qrCodeOnReports = (int) ($arr['vl_form'] ?? 0) === COUNTRY\RWANDA;

?>
<style>
	.select2-selection__choice {
		color: #000000 !important;
	}

	.boxWidth,
	.eid_boxWidth {
		width: 10%;
	}

	/* The layout hides what overflows this wrapper, which also stops the action bar
	   below from staying in view. "clip" hides the same without that effect. */
	.wrapper {
		overflow: clip;
	}

	.config-shared {
		display: block;
		font-weight: normal;
		color: #8a4b00;
	}

	.config-modern .config-key {
		min-height: 0;
		margin: 0;
		padding-top: 8px;
	}

	.all-labs-dialog {
		width: min(680px, calc(100vw - 30px));
		max-height: calc(100vh - 40px);
		padding: 20px;
		border: 0;
		border-top: 4px solid #c4320a;
		border-radius: 4px;
		box-shadow: 0 10px 40px rgba(0, 0, 0, 0.3);
	}

	.all-labs-dialog::backdrop {
		background: rgba(0, 0, 0, 0.5);
	}

	.all-labs-dialog h3 {
		margin-top: 0;
		color: #c4320a;
	}

	.all-labs-changes {
		max-height: 40vh;
		overflow: auto;
	}

	.all-labs-changes td {
		overflow-wrap: anywhere;
	}

	.all-labs-buttons {
		margin-top: 15px;
		text-align: right;
	}

	.config-modern {
		background: #fff;
		border-top: 3px solid #d2d6de;
		border-radius: 3px;
		padding: 15px 20px 20px;
		box-shadow: 0 1px 1px rgba(0, 0, 0, 0.1);
	}

	.config-box {
		border: none;
		box-shadow: none;
		margin-bottom: 0;
	}

	.config-box .box-body {
		padding: 0;
	}

	.config-toolbar {
		display: grid;
		grid-template-columns: repeat(2, minmax(0, 1fr));
		gap: 8px 15px;
	}

	.config-search {
		position: relative;
	}

	.config-search-icon {
		position: absolute;
		top: 50%;
		left: 14px;
		transform: translateY(-50%);
		color: #72777c;
		pointer-events: none;
	}

	.config-modern .config-search input,
	.config-modern .config-jump select {
		width: 100%;
		height: 40px;
	}

	.config-modern .config-search input {
		padding-left: 40px;
		padding-right: 40px;
	}

	/* The searchable jump menu, as high as the search box. */
	.config-modern .config-jump .select2-selection--single {
		height: 40px;
	}

	/* The page has its own button to clear the search. */
	.config-search input::-webkit-search-cancel-button {
		display: none;
	}

	.config-clear-search {
		position: absolute;
		top: 5px;
		right: 6px;
		display: none;
		width: 30px;
		height: 30px;
		padding: 0;
		border: none;
		border-radius: 50%;
		background: none;
		color: #72777c;
	}

	.config-clear-search:hover,
	.config-clear-search:focus {
		background: #eaf1f6;
		color: #23527c;
	}

	.config-toolbar-hint {
		min-height: 18px;
		font-size: 13px;
		color: #72777c;
	}

	/* Under the jump menu, against the right edge. */
	#configSearchHint {
		text-align: right;
	}

	/* Under the page header, which stays in place. The script below measures it. */
	.config-sticky-actions {
		position: sticky;
		top: 50px;
		z-index: 15;
		display: flex;
		align-items: center;
		justify-content: space-between;
		flex-wrap: wrap;
		gap: 10px;
		margin: 7px -20px 15px;
		padding: 10px 20px;
		background: #fff;
		border-bottom: 1px solid #e4e9ee;
	}

	.config-sticky-actions.is-stuck {
		box-shadow: 0 4px 10px rgba(15, 23, 42, 0.12);
	}

	.config-sticky-actions .btn {
		min-width: 100px;
	}

	.config-page-actions {
		display: flex;
		gap: 8px;
		margin-left: auto;
	}

	.config-section-actions .btn {
		color: #3c8dbc;
		background: #fff;
		border-color: #d5dbe1;
	}

	.config-section-actions .btn:hover,
	.config-section-actions .btn:focus {
		color: #23527c;
		background: #eaf1f6;
	}

	/* A section looks like the Filters panel of the request pages (style.css). */
	.config-modern .panel {
		border: 1px solid #d5dbe1;
		border-radius: 6px;
		box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
		margin-bottom: 12px;
	}

	.config-modern .panel-heading {
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 10px;
		min-height: 48px;
		padding: 8px 15px;
		background: #f4f7f9;
		border-bottom: 1px solid #d5dbe1;
		border-radius: 5px 5px 0 0;
		cursor: pointer;
	}

	.config-modern .panel-heading:hover {
		background: #eaf1f6;
	}

	.config-modern .is-collapsed .panel-heading {
		border-bottom-color: transparent;
		border-radius: 5px;
	}

	.config-modern .panel-title {
		font-size: 15px;
		font-weight: 600;
		color: #333;
	}

	.config-section-toggle {
		flex: 0 0 auto;
		padding: 5px;
		border: none;
		background: none;
		color: #3c8dbc;
		font-size: 14px;
	}

	.config-section-toggle span {
		margin-right: 4px;
		color: #72777c;
		font-size: 12px;
	}

	.panel-heading:hover .config-section-toggle,
	.panel-heading:hover .config-section-toggle span {
		color: #23527c;
	}

	.config-modern .panel-body {
		padding: 25px 25px 10px;
		background: #fff;
		border-radius: 0 0 5px 5px;
	}

	.config-match {
		background: #fef8e7;
		border-radius: 10px;
		padding-top: 12px;
		padding-bottom: 12px;
	}

	.config-found {
		padding: 1px 0;
		border-radius: 2px;
		background: #ffe14d;
		color: inherit;
	}

	.config-modern .form-group {
		margin-bottom: 14px;
	}

	.config-modern .form-group .control-label {
		font-size: 13px;
		color: #475569;
		font-weight: 600;
	}

	.config-modern .form-group .mandatory {
		color: #ef4444;
	}

	.config-modern .form-control,
	.config-modern .select2-selection {
		border-radius: 8px !important;
		border-color: #d0d7e6;
		box-shadow: none;
		min-height: 36px;
	}

	.config-modern .form-control:focus {
		border-color: #778de7;
		box-shadow: 0 0 0 3px rgba(119, 141, 231, 0.15);
	}

	.config-modern textarea.form-control {
		min-height: 80px;
	}

	.config-modern .panel-body .row+.row {
		margin-top: 10px;
	}

	.config-modern .help-block,
	.config-modern small {
		color: #7486a6;
	}

	@media (max-width: 767px) {
		.config-modern {
			padding: 15px;
		}

		.config-modern .panel-body {
			padding: 20px 15px 5px;
		}

		.config-toolbar {
			grid-template-columns: minmax(0, 1fr);
		}

		.config-toolbar-hint {
			min-height: 0;
		}

		#configSearchHint {
			text-align: left;
		}

		/* The result of a search stays next to the search box. */
		.config-jump,
		#configSearchHint {
			order: 1;
		}

		.config-sticky-actions {
			margin: 7px -15px 15px;
			padding: 10px 15px;
		}

		.config-sticky-actions .btn {
			min-width: 0;
		}

		/* Icons only, so that the bar keeps to one row. */
		.config-section-actions .btn span {
			display: none;
		}

		/* The arrow alone leaves room for the title. */
		.config-section-toggle span {
			display: none;
		}
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-solid fa-gears"></em> <?= _htmlTranslate("General Configuration"); ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
			<li class="active"><?= _htmlTranslate("General Configuration"); ?></li>
		</ol>
	</section>

	<!-- Main content -->
	<section class="content">

		<div class="config-modern">
			<div class="box box-default config-box">
				<div class="config-toolbar">
					<div class="config-search">
						<em class="fa-solid fa-magnifying-glass config-search-icon" aria-hidden="true"></em>
						<input type="search" name="configSearch" id="configSearch" class="form-control"
							placeholder="<?php echo _htmlTranslate('Search settings by keyword'); ?>"
							aria-label="<?php echo _htmlTranslate('Search settings'); ?>" autocomplete="off" />
						<button type="button" class="config-clear-search" id="clearConfigSearch"
							title="<?php echo _htmlTranslate('Clear'); ?>"
							aria-label="<?php echo _htmlTranslate('Clear'); ?>"><em class="fa-solid fa-xmark"
								aria-hidden="true"></em></button>
					</div>
					<div class="config-jump">
						<select id="configSectionJump" class="form-control"
							aria-label="<?php echo _htmlTranslate("Jump to a section"); ?>"
							data-placeholder="<?php echo _htmlTranslate("Jump to a section"); ?>">
							<option value=""><?php echo _translate("Jump to a section"); ?></option>
						</select>
					</div>
					<div class="config-toolbar-hint" aria-live="polite">
						<span id="configSearchFeedback" style="display:none;"></span>
						<span id="configSearchNoResults" class="text-danger"
							style="display:none;"><?php echo _translate("No settings match your search."); ?></span>
					</div>
					<div class="config-toolbar-hint" id="configSearchHint">
						<?php echo _translate("Use search or the jump menu to move directly to any configuration section."); ?>
					</div>
				</div>
				<div class="config-sticky-actions" id="configActions">
					<div class="btn-group config-section-actions">
						<button type="button" class="btn btn-default" id="expandAllConfigSections"
							title="<?php echo _htmlTranslate("Expand All"); ?>"
							aria-label="<?php echo _htmlTranslate("Expand All"); ?>">
							<em class="fa-solid fa-angles-down" aria-hidden="true"></em>
							<span><?php echo _translate("Expand All"); ?></span>
						</button>
						<button type="button" class="btn btn-default" id="collapseAllConfigSections"
							title="<?php echo _htmlTranslate("Collapse All"); ?>"
							aria-label="<?php echo _htmlTranslate("Collapse All"); ?>">
							<em class="fa-solid fa-angles-up" aria-hidden="true"></em>
							<span><?php echo _translate("Collapse All"); ?></span>
						</button>
					</div>
					<div class="config-page-actions">
						<?php if (isset($_GET['e'])) { ?>
							<button type="button" class="btn btn-primary hideFooter" onclick="validateNow();return false;">
								<em class="fa-solid fa-floppy-disk"></em> <?php echo _translate("Save"); ?>
							</button>
							<a href="edit-global-config.php" class="btn btn-default hideFooter">
								<em class="fa-solid fa-rotate-left"></em> <?php echo _translate("Cancel"); ?>
							</a>
						<?php } elseif (_isAllowed("/global-config/edit-global-config.php")) { ?>
							<a href="edit-global-config.php?e=1" class="btn btn-primary">
								<em class="fa-solid fa-pen-to-square"></em>
								<?= _htmlTranslate("Edit General Configuration"); ?>
							</a>
						<?php } ?>
					</div>
				</div>
				<div class="box-body">
					<!-- form start -->
					<form class="form-horizontal" method='post' name='editGlobalConfigForm' id='editGlobalConfigForm'
						enctype="multipart/form-data" autocomplete="off" action="global-config-helper.php">
						<div class="box-body">
							<div class="panel panel-default">
								<div class="panel-heading">
									<h3 class="panel-title"><?php echo _translate("Instance Settings"); ?></h3>
								</div>
								<div class="panel-body">
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="gui_date_format"
													class="col-lg-4 control-label"><?php echo _translate("Date Format"); ?>
													<span class="mandatory">*</span></label>
												<div class="col-lg-8">
													<select class="form-control isRequired readPage"
														name="gui_date_format" id="gui_date_format"
														title="<?php echo _htmlTranslate('Select the date format'); ?>">
														<option value="d-M-Y" <?php echo ('d-M-Y' == $arr['gui_date_format']) ? "selected='selected'" : "" ?>><?php echo date('d-M-Y') . " - DD-MMM-YYYY"; ?>
														</option>
														<option value="d-m-Y" <?php echo ('d-m-Y' == $arr['gui_date_format']) ? "selected='selected'" : "" ?>><?php echo date('d-m-Y') . " - DD-MM-YYYY"; ?>
														</option>
													</select>
												</div>
											</div>
										</div>
										<div class="col-md-6">
											<div class="form-group">
												<label for="gui_date_format"
													class="col-lg-4 control-label"><?php echo _translate("Display Encrypt PII Option"); ?>
													<span class="mandatory">*</span></label>
												<div class="col-lg-8">
													<select class="form-control isRequired readPage"
														name="display_encrypt_pii_option"
														id="display_encrypt_pii_option"
														title="<?php echo _htmlTranslate('Select the date format'); ?>">
														<option value="yes" <?php echo ('yes' == $arr['display_encrypt_pii_option']) ? "selected='selected'" : "" ?>>
															<?php echo _translate('Yes'); ?>
														</option>
														<option value="no" <?php echo ('no' == $arr['display_encrypt_pii_option']) ? "selected='selected'" : "" ?>>
															<?php echo _translate('No'); ?>
														</option>
													</select>
												</div>
											</div>
										</div>
									</div>
								</div>
							</div>
							<div class="panel panel-default">
								<div class="panel-heading">
									<h3 class="panel-title"><?php echo _translate("Global Settings"); ?></h3>
								</div>
								<div class="panel-body">
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="vl_form"
													class="col-lg-4 control-label"><?php echo _translate("Country of Installation"); ?>
													<span class="mandatory">*</span> </label>
												<div class="col-lg-8">
													<select class="form-control isRequired readPage select2"
														name="vl_form" id="vl_form"
														title="<?php echo _htmlTranslate('Select the country of installation'); ?>"
														onchange="showExportFormat();">
														<?php
														foreach ($formResult as $val) {
															?>
															<option value="<?= _escapeRequestValue($val['vlsm_country_id']); ?>" <?php echo ($val['vlsm_country_id'] == $arr['vl_form']) ? "selected='selected'" : "" ?>>
																<?php echo $val['form_name']; ?>
															</option>
															<?php
														}
														?>
													</select>
												</div>
											</div>
										</div>

										<div class="col-md-6">
											<div class="form-group">
												<label for="default_time_zone"
													class="col-lg-4 control-label"><?php echo _translate("Default Time Zone"); ?>
												</label>
												<div class="col-lg-8">
													<select class="form-control readPage select2 isRequired"
														id="default_time_zone" name="default_time_zone"
														placeholder="<?php echo _htmlTranslate('Timezone'); ?>"
														title="<?php echo _htmlTranslate('Select Timezone'); ?>">
														<option value=""><?= _translate("-- Select --"); ?></option>
														<?php
														$timezone_identifiers = DateTimeZone::listIdentifiers();

														foreach ($timezone_identifiers as $value) {
															?>
															<option <?= ($arr['default_time_zone'] == $value ? 'selected=selected' : ''); ?> value='<?= _escapeRequestValue($value); ?>'>
																<?= $value; ?>
															</option>;
															<?php
														}

														?>
													</select>
												</div>
											</div>
										</div>
									</div>

									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="app_locale"
													class="col-lg-4 control-label"><?php echo _translate("System Locale"); ?>
													<span class="mandatory">*</span> </label>
												<div class="col-lg-8">
													<select class="form-control isRequired readPage" name="app_locale"
														id="app_locale"
														title="<?php echo _htmlTranslate('Select the System Locale'); ?>">
														<?php foreach ($localeLists as $locale => $localeName) { ?>
															<option value="<?= _escapeRequestValue($locale); ?>" <?php echo (isset($arr['app_locale']) && $arr['app_locale'] == $locale) ? 'selected="selected"' : ''; ?>><?= $localeName; ?></option>
														<?php } ?>
													</select>
												</div>
											</div>
										</div>

										<div class="col-md-6">
											<div class="form-group">
												<label for="header"
													class="col-lg-4 control-label"><?php echo _translate("Header"); ?>
												</label>
												<div class="col-lg-8">
													<textarea class="form-control readPage" id="header" name="header"
														placeholder="<?php echo _htmlTranslate('Header'); ?>"
														title="<?php echo _htmlTranslate('Enter header'); ?>"
														style="width:100%;min-height:80px;max-height:100px;"><?php echo $arr['header']; ?></textarea>
												</div>
											</div>
										</div>
									</div>

									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for=""
													class="col-lg-4 control-label"><?php echo _translate("Logo Image"); ?>
												</label>
												<div class="col-lg-8">
													<div class="image-picker logo">
														<div class="image-picker-preview thumbnail" style="width:200px; height:100px;">
															<?php
															if (isset($arr['logo']) && trim((string) $arr['logo']) !== '' && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . $arr['logo'])) {
																?>
																<img src="/uploads/logo/<?php echo $arr['logo']; ?>"
																	alt="Logo image">
															<?php } else { ?>

															<?php } ?>
														</div>
														<div>
															<span class="btn btn-default btn-file"><span
																	class="if-empty"><?php echo _translate("Select image"); ?></span><span
																	class="if-chosen"><?php echo _translate("Change"); ?></span>
																<input type="file" class="readPage" id="logo"
																	name="logo"
																	title="<?php echo _htmlTranslate('Select logo image'); ?>"
																	onchange="getNewImage('<?= _jsStringEscape($arr['logo']); ?>');">
															</span>
															<?php
															if (isset($arr['logo']) && trim((string) $arr['logo']) !== '' && file_exists(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo" . DIRECTORY_SEPARATOR . $arr['logo'])) {
																?>
																<a id="clearImage" href="javascript:void(0);"
																	class="btn btn-default"
																	onclick="clearImage('<?= _jsStringEscape($arr['logo']); ?>')"><?php echo _translate("Clear"); ?></a>
															<?php } ?>
															<button type="button" class="btn btn-default if-chosen"
																data-image-remove><?php echo _translate("Remove"); ?></button>
														</div>
													</div>
													<div class="box-body">
														<?php echo _translate("Please make sure logo image size of"); ?>:
														<code>80x80</code>
													</div>
												</div>
											</div>
										</div>

										<div class="col-md-6">
											<div class="form-group">
												<label for="edit_profile"
													class="col-lg-4 control-label"><?php echo _translate("Allow users to Edit Profile"); ?>
												</label>
												<div class="col-lg-8">
													<input type="radio" class="readPage" id="edit_profile_yes"
														name="edit_profile" value="yes" <?php echo ($arr['edit_profile'] == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
													<input type="radio" class="readPage" id="edit_profile_no"
														name="edit_profile" value="no" <?php echo ($arr['edit_profile'] == 'no') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>
												</div>
											</div>
										</div>

										<div class="col-md-6">
											<div class="form-group">
												<label for="track_page_usage" class="col-lg-4 control-label"><?php echo _translate("Track Page Usage"); ?>
												</label>
												<div class="col-lg-8">
													<input type="radio" class="readPage" id="track_page_usage_yes" name="track_page_usage" value="yes" <?php echo (($arr['track_page_usage'] ?? 'yes') == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
											    	<input type="radio" class="readPage" id="track_page_usage_no" name="track_page_usage" value="no" <?php echo (($arr['track_page_usage'] ?? 'yes') == 'no') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>
												</div>
											</div>
										</div>

									</div>

									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="training_mode"
													class="col-lg-4 control-label"><?php echo _translate("Training Mode"); ?>
												</label>
												<div class="col-lg-8">
													<input type="radio" class="readPage" id="training_mode_yes"
														name="training_mode" value="yes" <?php echo ($arr['training_mode'] == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
													<input type="radio" class="readPage" id="training_mode_no"
														name="training_mode" value="no" <?php echo ($arr['training_mode'] == 'no') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>
													<input type="text" <?php echo ($arr['training_mode'] == 'yes') ? '' : 'style="display:none"'; ?>
														value="<?= _escapeRequestValue($arr['training_mode_text']); ?>"
														id="training_mode_text" name="training_mode_text"
														class="form-control readPage"
														placeholder="<?= _htmlTranslate("Enter the training mode text"); ?>"
														title="<?= _htmlTranslate("Enter the training mode text"); ?>" />
												</div>
											</div>
										</div>

										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="barcode_format"
													class="col-lg-4 control-label"><?php echo _translate("Barcode Format"); ?></label>
												<div class="col-lg-8">
													<select class="form-control isRequired readPage"
														name="barcode_format" id="barcode_format"
														title="<?php echo _htmlTranslate('Select the Barcode type'); ?>">
														<option value="C39" <?php echo ('C39' == $arr['barcode_format']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("C39"); ?>
														</option>
														<option value="C39+" <?php echo ('C39+' == $arr['barcode_format']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("C39+"); ?>
														</option>
														<option value="C128" <?php echo ('C128' == $arr['barcode_format']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("C128"); ?>
														</option>
														<option value="QRCODE" <?php echo ('QRCODE' == $arr['barcode_format']) ? "selected='selected'" : "" ?>><?php echo _translate("QRCODE"); ?></option>
													</select>
												</div>
											</div>
										</div>
									</div>

									<div class="row" style="margin-top:10px;">
										<div class="col-md-6">
											<div class="form-group">
												<label class="col-lg-4 control-label"><?php echo _translate("Same user can Review and Approve"); ?>
												</label>
												<div class="col-lg-8">
													<br>
													<input type="radio" class="readPage" id="user_review_yes"
														name="user_review_approve" value="yes" <?php echo ($arr['user_review_approve'] == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
													<input type="radio" class="readPage" id="user_review_no"
														name="user_review_approve" value="no" <?php echo ($arr['user_review_approve'] == 'no') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>
												</div>
											</div>
										</div>
									</div><br />
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="bar_code_printing"
													class="col-lg-4 control-label"><?php echo _translate("Sample ID Barcode Label Printing"); ?>
													<span class="mandatory">*</span> </label>
												<div class="col-lg-8">
													<select class="form-control isRequired readPage"
														name="bar_code_printing" id="bar_code_printing"
														title="<?php echo _htmlTranslate('Select the barcode printing'); ?>"
														onchange="showBarcodeFormatMessage(this.value);">
														<option value="off" <?php echo ('off' == $arr['bar_code_printing']) ? "selected='selected'" : "" ?>><?php echo _translate("Off"); ?></option>
														<option value="zebra-printer" <?php echo ('zebra-printer' == $arr['bar_code_printing']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("Zebra Printer"); ?>
														</option>
														<option value="dymo-labelwriter-450" <?php echo ('dymo-labelwriter-450' == $arr['bar_code_printing']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("Dymo LabelWriter 450"); ?>
														</option>
													</select>
												</div>
											</div>
										</div>

										<div class="barcodeFormat">
											<div class="col-md-6">
												<div class="form-group contentDiv">

												</div>
											</div>
										</div>
									</div>
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="import_non_matching_sample"
													class="col-lg-4 control-label"><?php echo _translate("Allow Samples not matching the System Sample IDs while importing results manually"); ?></label>
												<div class="col-lg-8">

													<input class="readPage" type="radio"
														id="import_non_matching_sample_yes"
														name="import_non_matching_sample" value="yes" <?php echo ($arr['import_non_matching_sample'] == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
													<input class="readPage" type="radio"
														id="import_non_matching_sample_no"
														name="import_non_matching_sample" value="no" <?php echo ($arr['import_non_matching_sample'] == 'no') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>

												</div>
											</div>
										</div>

										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="support_email"
													class="col-lg-4 control-label"><?php echo _translate("Support Email"); ?></label>
												<div class="col-lg-8">
													<input type="text" class="form-control readPage" id="support_email"
														name="support_email"
														placeholder="'e.g. manager1@example.com, manager2@example.com"
														title="<?php echo _htmlTranslate('Enter manager email'); ?>"
														value="<?= _escapeRequestValue($arr['support_email']); ?>" />
												</div>
											</div>
										</div>

									</div>

									<div class="row">
										<div class="col-md-6" style="text-align:center;">
											<code><?php echo _translate("While importing results from CSV/Excel file, should we import results of Sample IDs that do not match the Sample IDs present in System database"); ?></code>
										</div>
										<div class="col-md-6" style="text-align:center;">
											<code><?php echo _translate("You can enter multiple emails by separating them with commas"); ?></code>
										</div>
									</div>
									<br>
									<div class="row">
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="min_app_version"
													class="col-lg-4 control-label"><?php echo _htmlTranslate("Minimum Mobile App Version"); ?></label>
												<div class="col-lg-8">
													<input type="text" class="form-control readPage" id="min_app_version"
														name="min_app_version"
														placeholder="<?php echo _htmlTranslate("e.g. 1.5.0"); ?>"
														title="<?php echo _htmlTranslate('Enter the minimum mobile app version'); ?>"
														value="<?php echo htmlspecialchars((string) ($arr['min_app_version'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>" />
												</div>
											</div>
										</div>
										<div class="col-md-6" style="height:38px;">
											<div class="form-group">
												<label for="show_tablets_page" class="col-lg-4 control-label"><?= _htmlTranslate("Show Tablets Page"); ?></label>
												<div class="col-lg-8">
													<?php $showTablets = $arr['show_tablets_page'] ?? 'auto'; ?>
													<select class="form-control readPage" id="show_tablets_page" name="show_tablets_page" title="<?= _htmlTranslate('Show Tablets Page'); ?>">
														<option value="auto"><?= _htmlTranslate("Automatic: once a tablet has connected"); ?></option>
														<option value="yes" <?= $showTablets === 'yes' ? 'selected' : ''; ?>><?= _htmlTranslate("Yes"); ?></option>
														<option value="no" <?= $showTablets === 'no' ? 'selected' : ''; ?>><?= _htmlTranslate("No"); ?></option>
													</select>
												</div>
											</div>
										</div>
									</div>
									<div class="row">
										<div class="col-md-6" style="text-align:center;">
											<code><?php echo _htmlTranslate("Reported by the health endpoint as minAppVersion. Leave blank to allow every mobile app version."); ?></code>
										</div>
									</div>
									<br>
									<br>
									<div class="row">
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="default_csv_delimiter"
													class="col-lg-4 control-label"><?php echo _translate("CSV Delimiter"); ?></label>
												<div class="col-lg-8">
													<input type="text" class="form-control" id="default_csv_delimiter"
														name="default_csv_delimiter" style="max-width:60px;"
														title="<?php echo _htmlTranslate('Enter CSV delimiter'); ?>"
														value="<?= _escapeRequestValue($arr['default_csv_delimiter']); ?>" />
												</div>
											</div>
										</div>
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="default_csv_enclosure"
													class="col-lg-4 control-label"><?php echo _translate("CSV Enclosure"); ?></label>
												<div class="col-lg-8">
													<input type="text" class="form-control" id="default_csv_enclosure"
														name="default_csv_enclosure" style="max-width:60px;"
														title="<?php echo _htmlTranslate('Enter CSV enclosure'); ?>"
														value='<?= _escapeRequestValue($arr['default_csv_enclosure']); ?>' />
												</div>
											</div>
										</div>
									</div>
									<div class="row">

										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="support_email"
													class="col-lg-4 control-label"><?php echo _translate("Default Phone Prefix"); ?></label>
												<div class="col-lg-8">
													<input type="text" class="form-control readPage"
														id="default_phone_prefix" name="default_phone_prefix"
														placeholder="<?php echo _htmlTranslate('e.g. +232, +91'); ?>"
														title="<?php echo _htmlTranslate('Enter manager email'); ?>"
														value="<?= _escapeRequestValue($arr['default_phone_prefix']); ?>" />
												</div>
											</div>
										</div>

										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="support_email"
													class="col-lg-4 control-label"><?php echo _translate("Minimum Length of Phone Number"); ?></label>
												<div class="col-lg-8">
													<input type="text"
														class="form-control forceNumeric readPage isNumeric isRequired"
														id="min_phone_length" name="min_phone_length"
														placeholder="<?php echo _htmlTranslate('Min'); ?>"
														title="<?php echo _htmlTranslate('Enter minimun length of phone number'); ?>"
														value="<?php echo ($arr['min_phone_length'] == '') ? '' : $arr['min_phone_length']; ?>"
														style="max-width:60px;" />
												</div>
											</div>
										</div>

									</div>
									<div class="row">
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="support_email"
													class="col-lg-4 control-label"><?php echo _translate("Maximum Length of Phone Number"); ?></label>
												<div class="col-lg-8">
													<input type="text"
														class="form-control forceNumeric readPage isNumeric isRequired"
														id="max_phone_length" name="max_phone_length"
														placeholder="<?php echo _htmlTranslate('Max'); ?>"
														title="<?php echo _htmlTranslate('Enter maximum length of phone number'); ?>"
														value="<?php echo ($arr['max_phone_length'] == '') ? '' : $arr['max_phone_length']; ?>"
														style="max-width:60px;" />
												</div>
											</div>
										</div>
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="batch_pdf_layout"
													class="col-lg-4 control-label"><?php echo _translate("Batch PDF Layout"); ?>
												</label>
												<div class="col-lg-8">
													<input type="radio" class="readPage" id="standard_batch_pdf_layout"
														name="batch_pdf_layout" value="standard" <?php echo ($arr['batch_pdf_layout'] == 'standard' || $arr['batch_pdf_layout'] == '') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Standard"); ?>&nbsp;&nbsp;
													<input type="radio" class="readPage" id="compact_batch_pdf_layout"
														name="batch_pdf_layout" value="compact" <?php echo ($arr['batch_pdf_layout'] == 'compact') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Compact"); ?>
												</div>
											</div>
										</div>


									</div>
									<div class="row">
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="sample_expiry_after_days"
													class="col-lg-4 control-label"><?php echo _translate("Sample Expiry Days"); ?>
													<span class="mandatory">*</span> </label>
												<div class="col-lg-4">
													<input value="<?= _escapeRequestValue($arr['sample_expiry_after_days']); ?>"
														type="text" id="sample_expiry_after_days"
														name="sample_expiry_after_days"
														placeholder="<?php echo _htmlTranslate('Enter the sample expiry days'); ?>"
														class="form-control forceNumeric readPage isRequired"
														title="<?php echo _htmlTranslate('Enter the sample expiry days'); ?>"
														onblur="validateLessThanDays('expiry_days_error',90,'<?= _jsTranslate("Expiry days cannot be less than 90 days"); ?>')">
												</div>
												<div class="col-lg-4">
													<span id="expiry_days_error" class="text-danger"></span>
												</div>
											</div>
										</div>
										<div class="col-md-6" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="sample_lock_after_days"
													class="col-lg-4 control-label"><?php echo _translate("Sample Lock Days"); ?>
													<span class="mandatory">*</span> </label>
												<div class="col-lg-4">
													<input value="<?= _escapeRequestValue($arr['sample_lock_after_days']); ?>"
														type="text" id="sample_lock_after_days"
														name="sample_lock_after_days"
														placeholder="<?php echo _htmlTranslate('Enter the sample lock days'); ?>"
														class="form-control forceNumeric readPage isRequired"
														title="<?php echo _htmlTranslate('Enter the sample lock days'); ?>"
														onblur="validateLessThanDays('lock_days_error',7,'<?= _jsTranslate("Lock days cannot be less than 7 days"); ?>')">
												</div>
												<div class="col-lg-4">
													<span id="lock_days_error" class="text-danger"></span>
												</div>
											</div>
										</div>
									</div>
									<div class="row">
										<?php
										$showYesNo('auto_approve_interface_results', _translate("Approve Interface Tool Results Automatically"));
										$showDays(
											'data_sync_interval',
											_translate("Sync Requests of the Last (Days)"),
											_translate("Each sync looks for requests that changed in these days.")
										);
										?>
									</div>
									<div class="row">
										<div class="col-md-12">
											<div class="row testTypeFileSection">
												<div class="col-md-12">
													<hr>
													<h4 id="testTypeTemplatesTitle"><?php echo _translate("Test Type Templates"); ?></h4>
													<table class="table table-bordered" id="testTypeFileTable">
														<thead>
															<tr>
																<th
																	style="width:30%;vertical-align:middle;text-align: center;">
																	<?php echo _translate("Test Type"); ?>
																</th>
																<th
																	style="width:50%;vertical-align:middle;text-align: center;">
																	<?php echo _translate("Upload File (PDF)"); ?>
																</th>
																<th
																	style="width:10%;vertical-align:middle;text-align: center;">
																	<?php echo _translate("Header Margin"); ?>
																</th>
																<th
																	style="width:10%;vertical-align:middle;text-align: center;">
																	<?php echo _translate("Action"); ?>
																</th>
															</tr>
														</thead>
														<tbody id="testTypeFileDetails">
															<?php if (isset($facilityReportFormat) && $facilityReportFormat !== []) {
																$n = 1;
																foreach ($facilityReportFormat as $test => $file) {
																	$filePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $test . DIRECTORY_SEPARATOR . $file->file; ?>
																	<tr>
																		<td>
																			<select
																				class="form-control readPage testTypeFileSelect"
																				name="reportFormat[test_type][<?php echo ($n - 1); ?>]"
																				id="testTypeFile<?php echo $n; ?>"
																				onchange="handleTestTypeChange()">
																				<option value="">
																					<?php echo _translate("Select Test Type"); ?>
																				</option>
																				<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) { ?>
																					<option value="vl" <?php echo ($test == 'vl') ? 'selected="selected"' : ''; ?>>
																						<?php echo _translate("Viral Load"); ?>
																					</option>
																				<?php }
																				if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) { ?>
																					<option value="eid" <?php echo ($test == 'eid') ? 'selected="selected"' : ''; ?>>
																						<?php echo _translate("Early Infant Diagnosis"); ?>
																					</option>
																				<?php }
																				if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) { ?>
																					<option value="covid19" <?php echo ($test == 'covid19') ? 'selected="selected"' : ''; ?>><?php echo _translate("Covid-19"); ?>
																					</option>
																				<?php }
																				if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
																					<option value='hepatitis' <?php echo ($test == 'hepatitis') ? 'selected="selected"' : ''; ?>>
																						<?php echo _translate("Hepatitis"); ?>
																					</option>
																				<?php }
																				if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) { ?>
																					<option value='tb' <?php echo ($test == 'tb') ? 'selected="selected"' : ''; ?>>
																						<?php echo _translate("TB"); ?>
																					</option>
																				<?php }
																				if (isset(SYSTEM_CONFIG['modules']['cd4']) && SYSTEM_CONFIG['modules']['cd4'] === true) { ?>
																					<option value='cd4' <?php echo ($test == 'cd4') ? 'selected="selected"' : ''; ?>>
																						<?php echo _translate("CD4"); ?>
																					</option>
																				<?php }
																				if (isset(SYSTEM_CONFIG['modules']['generic-tests']) && SYSTEM_CONFIG['modules']['generic-tests'] === true) { ?>
																					<option value='generic-tests' <?php echo ($test == 'generic-tests') ? 'selected="selected"' : ''; ?>>
																						<?php echo _translate("Other Lab Tests"); ?>
																					</option>
																				<?php } ?>
																			</select>
																		</td>
																		<td
																			style="vertical-align:middle;text-align: center;margin-left:20px;">
																			<?php if (isset($file) && !empty($file) && (file_exists($filePath) && !is_dir($filePath))) { ?>
																				<div class="m-5">
																					<a href="/uploads/labs/report-template/<?php echo $test; ?>/<?php echo $file->file; ?>"
																						class="oldFile<?php echo $n; ?> btn btn-sm btn-primary"
																						title="View / Expend Current File"
																						target="_blank"
																						style="margin-left: -35px; "><i
																							class="fa fa-eye"></i> View</a>
																					<a href="javascript:void(0);"
																						class="btn readPage btn-warning oldFile<?php echo $n; ?>"
																						title="Replace Report Layout"
																						onclick="removeReport(<?= (int) $n; ?>);">Replace</a>
																					<a href="javascript:void(0);"
																						class="btn readPage btn-danger oldFile<?php echo $n; ?>"
																						title="Delete Report Template"
																						onclick="deleteReport(<?= (int) $n; ?>);removeReport(<?= (int) $n; ?>);"><i
																							class="icon-trash"></i> <?= _htmlTranslate("Remove"); ?></a>
																					<input type="hidden"
																						value="<?= _escapeRequestValue($file->file); ?>"
																						name="reportFormat[old_template][<?php echo ($n - 1); ?>]"
																						id="oldTemplate<?php echo $n; ?>" />
																				</div>
																			<?php } ?>
																			<input <?php echo (isset($file->file) && !empty($file->file) && file_exists($filePath)) ? 'style="display:none;"' : ''; ?> type="file"
																				class="form-control readPage newFile<?php echo $n; ?>"
																				name="reportFormat[report_template][<?php echo ($n - 1); ?>]"
																				id="reportTemplate<?php echo $n; ?>"
																				accept=".pdf"
																				title="<?php echo _htmlTranslate('Upload a PDF file'); ?>">
																		</td>
																		<td>
																			<input value="<?= _escapeRequestValue($file->mtop); ?>"
																				type="text" class="form-control"
																				name="reportFormat[header_margin][<?php echo ($n - 1); ?>]"
																				id="headerMargin<?php echo $n; ?>"
																				placeholder="<?php echo _htmlTranslate('Top margin'); ?>"
																				title="<?php echo _htmlTranslate('Enter the header margin'); ?>">
																		</td>
																		<td style="vertical-align:middle;text-align: center;">
																			<a class="btn btn-xs readPage btn-primary"
																				href="javascript:void(0);"
																				onclick="addTestTypeFileRow();"><em
																					class="fa-solid fa-plus"></em></a>&nbsp;
																			<a class="btn btn-xs readPage btn-default"
																				href="javascript:void(0);"
																				onclick="deleteReport(<?= (int) $n; ?>);removeReport(<?= (int) $n; ?>);removeTestTypeFileRow(this.parentNode.parentNode);"><em
																					class="fa-solid fa-minus"></em></a>
																		</td>
																	</tr>
																	<?php $n += 1;
																}
															} else { ?>
																<tr>
																	<td style="text-align: center;">
																		<select
																			class="form-control readPage testTypeFileSelect"
																			name="reportFormat[test_type][0]"
																			id="testTypeFile1"
																			onchange="handleTestTypeChange()">
																			<option value="">
																				<?php echo _translate("Select Test Type"); ?>
																			</option>
																			<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) { ?>
																				<option value="vl">
																					<?php echo _translate("Viral Load"); ?>
																				</option>
																			<?php }
																			if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) { ?>
																				<option value="eid">
																					<?php echo _translate("Early Infant Diagnosis"); ?>
																				</option>
																			<?php }
																			if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) { ?>
																				<option value="covid19">
																					<?php echo _translate("Covid-19"); ?>
																				</option>
																			<?php }
																			if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
																				<option value='hepatitis'>
																					<?php echo _translate("Hepatitis"); ?>
																				</option>
																			<?php }
																			if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) { ?>
																				<option value='tb'>
																					<?php echo _translate("TB"); ?>
																				</option>
																			<?php }
																			if (isset(SYSTEM_CONFIG['modules']['cd4']) && SYSTEM_CONFIG['modules']['cd4'] === true) { ?>
																				<option value='cd4'>
																					<?php echo _translate("CD4"); ?>
																				</option>
																			<?php }
																			if (isset(SYSTEM_CONFIG['modules']['generic-tests']) && SYSTEM_CONFIG['modules']['generic-tests'] === true) { ?>
																				<option value='generic-tests'>
																					<?php echo _translate("Other Lab Tests"); ?>
																				</option>
																			<?php } ?>
																		</select>
																	</td>
																	<td>
																		<input type="file" class="readPage form-control"
																			name="reportFormat[report_template][0]"
																			id="reportTemplate1" accept=".pdf"
																			title="<?php echo _htmlTranslate('Upload a PDF file'); ?>">
																	</td>
																	<td>
																		<input type="text" class="readPage form-control"
																			name="reportFormat[header_margin][0]"
																			id="headerMargin1"
																			placeholder="<?php echo _htmlTranslate('Top margin'); ?>"
																			title="<?php echo _htmlTranslate('Enter the header margin'); ?>">
																	</td>
																	<td style="vertical-align:middle;text-align: center;">
																		<a class="btn btn-xs readPage btn-primary"
																			href="javascript:void(0);"
																			onclick="addTestTypeFileRow();"><em
																				class="fa-solid fa-plus"></em></a>&nbsp;
																	</td>
																</tr>
															<?php } ?>
															<input type="hidden" name="reportFormat[deleteTemplate]"
																id="deleteTemplate" />
														</tbody>
													</table>
												</div>
											</div>
										</div>
									</div>
								</div>
							</div>
							<?php if (SYSTEM_CONFIG['modules']['vl']) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("Viral Load Settings"); ?></h3>
									</div>
									<div class="panel-body">

										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="viral_load_threshold_limit"
														class="col-lg-2 control-label"><?php echo _translate("Viral Load Threshold Limit"); ?><span
															class="mandatory">*</span></label>
													<div class="col-lg-10">
														<div class="input-group" style="max-width:200px;">
															<input type="text"
																class="form-control readPage forceNumeric isNumeric isRequired"
																id="viral_load_threshold_limit"
																name="viral_load_threshold_limit"
																placeholder="<?php echo _htmlTranslate('Viral Load Threshold Limit'); ?>"
																title="<?php echo _htmlTranslate('Enter VL threshold limit'); ?>"
																value="<?= _escapeRequestValue($arr['viral_load_threshold_limit']); ?>" />
															<span
																class="input-group-addon"><?php echo _translate("cp/mL"); ?></span>
														</div>

													</div>
												</div>
											</div>
										</div>

										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<?php
														$storedPrefix = $savedConfig['sample_code_prefix'] ?? 'VL';
														$sPrefixMMYY = $sPrefixYY = '';
														$sPrefixMMYYDisplay = 'disabled="disabled"';
														$sPrefixYYDisplay = 'disabled="disabled"';
														if ($arr['sample_code'] == 'YY') {
															$sPrefixYY = $storedPrefix;
															$sPrefixYYDisplay = '';
														} else {
															$sPrefixMMYY = $storedPrefix;
															// Every format except Auto starts the Sample ID with the prefix.
															$sPrefixMMYYDisplay = $arr['sample_code'] == 'auto' ? $sPrefixMMYYDisplay : '';
														}
														?>
														<input type="radio"
															title="<?php echo _htmlTranslate('Select the Viral Load Sample ID Format'); ?>"
															class="isRequired readPage" id="auto_generate_yy"
															name="sample_code" value="YY" <?php echo ($arr['sample_code'] == 'YY') ? 'checked' : ''; ?>
															onclick="makeReadonly('prefixMMYY','prefixYY')">&nbsp;<input
															<?php echo $sPrefixYYDisplay; ?> type="text"
															class="boxWidth prefixYY readPage" id="prefixYY"
															name="sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixYY); ?>" />
														<?php echo _translate("YY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio"
															title="<?php echo _htmlTranslate('Select the Viral Load Sample ID Format'); ?>"
															class="isRequired readPage" id="auto_generate_mmyy"
															name="sample_code" value="MMYY" <?php echo ($arr['sample_code'] == 'MMYY') ? 'checked' : ''; ?>
															onclick="makeReadonly('prefixYY','prefixMMYY')">&nbsp;<input
															<?php echo $sPrefixMMYYDisplay; ?> type="text"
															class="boxWidth prefixMMYY readPage" id="prefixMMYY" data-stored-prefix="<?= _escapeRequestValue($storedPrefix); ?>"
															name="sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixMMYY); ?>" />
														<?php echo _translate("MMYY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio"
															title="<?php echo _htmlTranslate('Select the Viral Load Sample ID Format'); ?>"
															class="isRequired readPage" id="auto_generate"
															name="sample_code" value="auto" <?php echo ($arr['sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio"
															title="<?php echo _htmlTranslate('Select the Viral Load Sample ID Format'); ?>"
															class="isRequired readPage" id="auto_generate2"
															name="sample_code" value="auto2" <?php echo ($arr['sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															<?php echo _translate("Auto"); ?> 2
															&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio"
															title="<?php echo _htmlTranslate('Select the Viral Load Sample ID Format'); ?>"
															class="isRequired readPage" id="numeric" name="sample_code"
															value="numeric" <?php echo ($arr['sample_code'] == 'numeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Numeric"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio"
															title="<?php echo _htmlTranslate('Select the Viral Load Sample ID Format'); ?>"
															class="isRequired readPage" id="alpha_numeric"
															name="sample_code" value="alphanumeric" <?php echo ($arr['sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Alpha Numeric"); ?>
													</div>
												</div>
											</div>
										</div>

										<div id="auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="auto-sample-code" class="autoSample"
													style="display:<?php echo ($arr['sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="auto-sample-code2" class="autoSample"
													style="display:<?php echo ($arr['sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+VL+Increment Counter (R18NCDVL0001)"); ?>
																															</code>
												<code id="auto-sample-code-MMYY" class="autoSample"
													style="display:<?php echo ($arr['sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (VL0517999)"); ?>
																															</code>
												<code id="auto-sample-code-YY" class="autoSample"
													style="display:<?php echo ($arr['sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (VL17999)"); ?>
																															</code>
											</div>
										</div><br />
										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="vl_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="vl_min_patient_id_length" name="vl_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['vl_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php
											if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['vl_copy_request_save_and_next']) && $arr['vl_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="vl_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="vl_copy_request_save_and_next"
																name="vl_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['vl_copy_request_save_and_next']) && $arr['vl_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['vl_copy_request_save_and_next']) && $arr['vl_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											</div>


											<div class="row">
											<?php }
											if (isset($arr['vl_suppression_target']) && $arr['vl_suppression_target'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="vl_suppression_target"
															class="col-lg-4 control-label"><?php echo _translate("VL Suppression Target"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="vl_suppression_target" name="vl_suppression_target"
																type="text" class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether to lock approved samples'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['vl_suppression_target']) && $arr['vl_suppression_target'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['vl_suppression_target']) && $arr['vl_suppression_target'] == 'no') ? "selected='selected'" : ''; ?>><?php echo _translate("Disable"); ?></option>
															</select>
														</div>
													</div>
												</div>
											<?php }
											if (isset($arr['vl_monthly_target']) && $arr['vl_monthly_target'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="vl_monthly_target"
															class="col-lg-4 control-label"><?php echo _translate("VL Monthly Target"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="vl_monthly_target" name="vl_monthly_target" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether to lock approved samples'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['vl_monthly_target']) && $arr['vl_monthly_target'] == 'yes') ? "selected='selected'" : ''; ?>><?php echo _translate("Enable"); ?></option>
																<option value="no" <?php echo (isset($arr['vl_monthly_target']) && $arr['vl_monthly_target'] == 'no') ? "selected='selected'" : ''; ?>><?php echo _translate("Disable"); ?></option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>


										<?php if ($qrCodeOnReports) {
											$showQrCodeChoice('vl_report_qr_code', _htmlTranslate("QR Code on VL and CD4 Reports"));
										} ?>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="vl_auto_approve_api_results"
														class="col-lg-4 control-label"><?php echo _translate("VL Auto Approve API Results"); ?></label>
													<div class="col-lg-4">
														<select id="vl_auto_approve_api_results"
															name="vl_auto_approve_api_results" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select VL Auto Approve API Results'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['vl_auto_approve_api_results']) && $arr['vl_auto_approve_api_results'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['vl_auto_approve_api_results']) && $arr['vl_auto_approve_api_results'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
											<div class="col-md-6">
												<div class="form-group">
													<label for="vl_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate("Show Participant Name in VL Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="vl_show_participant_name_in_manifest"
															name="vl_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Participant Name in VL Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['vl_show_participant_name_in_manifest']) && $arr['vl_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['vl_show_participant_name_in_manifest']) && $arr['vl_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="vl_interpret_and_convert_results"
														class="col-lg-4 control-label"><?php echo _translate("Interpret and Convert VL Results"); ?></label>
													<div class="col-lg-4">
														<select id="vl_interpret_and_convert_results"
															name="vl_interpret_and_convert_results" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Interpret and Convert VL Results'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['vl_interpret_and_convert_results']) && $arr['vl_interpret_and_convert_results'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['vl_interpret_and_convert_results']) && $arr['vl_interpret_and_convert_results'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
											<?php if ($arr['vl_form'] == COUNTRY\CAMEROON) { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="vl_excel_export_format"
															class="col-lg-4 control-label"><?php echo _translate("Viral Load Export Format"); ?></label>
														<div class="col-lg-4">
															<select id="vl_excel_export_format" name="vl_excel_export_format"
																type="text" class="form-control readPage"
																title="<?php echo _htmlTranslate('Select Interpret and Convert VL Results'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="default" <?php echo (isset($arr['vl_excel_export_format']) && $arr['vl_excel_export_format'] == 'default') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Default Format"); ?>
																</option>
																<option value="cresar" <?php echo (isset($arr['vl_excel_export_format']) && $arr['vl_excel_export_format'] == 'cresar') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("CRESAR Format"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>

									</div>
								</div>
							<?php }
							if (SYSTEM_CONFIG['modules']['eid']) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("EID Settings"); ?></h3>
									</div>
									<div class="panel-body">
										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="eid_sample_code"
														class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<?php
														$storedPrefix = $savedConfig['eid_sample_code_prefix'] ?? 'EID';
														$sPrefixMMYY = $sPrefixYY = '';
														$sPrefixMMYYDisplay = 'disabled="disabled"';
														$sPrefixYYDisplay = 'disabled="disabled"';
														if ($arr['eid_sample_code'] == 'YY') {
															$sPrefixYY = $storedPrefix;
															$sPrefixYYDisplay = '';
														} else {
															$sPrefixMMYY = $storedPrefix;
															// Every format except Auto starts the Sample ID with the prefix.
															$sPrefixMMYYDisplay = $arr['eid_sample_code'] == 'auto' ? $sPrefixMMYYDisplay : '';
														}
														?>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the EID Sample ID Format'); ?>"
															id="eid_auto_generate_yy" name="eid_sample_code" value="YY"
															<?php echo ($arr['eid_sample_code'] == 'YY') ? 'checked' : ''; ?>
															onclick="makeReadonly('eid_prefixMMYY','eid_prefixYY')">&nbsp;<input
															<?php echo $sPrefixYYDisplay; ?> type="text"
															class="eid_boxWidth eid_prefixYY readPage" id="eid_prefixYY"
															name="eid_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixYY); ?>" />
														<?php echo _translate("YY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the EID Sample ID Format'); ?>"
															id="eid_auto_generate_mmyy" name="eid_sample_code" value="MMYY"
															<?php echo ($arr['eid_sample_code'] == 'MMYY') ? 'checked' : ''; ?> onclick="makeReadonly('eid_prefixYY','eid_prefixMMYY')">&nbsp;<input
															<?php echo $sPrefixMMYYDisplay; ?> type="text"
															class="eid_boxWidth eid_prefixMMYY readPage" id="eid_prefixMMYY" data-stored-prefix="<?= _escapeRequestValue($storedPrefix); ?>"
															name="eid_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixMMYY); ?>" />
														<?php echo _translate("MMYY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the EID Sample ID Format'); ?>"
															id="eid_auto_generate" name="eid_sample_code" value="auto" <?php echo ($arr['eid_sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="eid_auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the EID Sample ID Format'); ?>"
															id="eid_auto_generate2" name="eid_sample_code" value="auto2"
															<?php echo ($arr['eid_sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="eid_auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															<?php echo _translate("Auto"); ?> 2
															&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the EID Sample ID Format'); ?>"
															id="eid_numeric" name="eid_sample_code" value="numeric" <?php echo ($arr['eid_sample_code'] == 'numeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Numeric"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the EID Sample ID Format'); ?>"
															id="eid_alpha_numeric" name="eid_sample_code"
															value="alphanumeric" <?php echo ($arr['eid_sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Alpha Numeric"); ?>
													</div>
												</div>
											</div>
										</div>

										<div id="eid_auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="eid_auto-sample-code" class="eid_autoSample"
													style="display:<?php echo ($arr['eid_sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="eid_auto-sample-code2" class="eid_autoSample"
													style="display:<?php echo ($arr['eid_sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+EID+Increment Counter (R18NCDEID0001)"); ?>
																															</code>
												<code id="eid_auto-sample-code-MMYY" class="eid_autoSample"
													style="display:<?php echo ($arr['eid_sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (EID0517999)"); ?>
																															</code>
												<code id="eid_auto-sample-code-YY" class="eid_autoSample"
													style="display:<?php echo ($arr['eid_sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (EID17999)"); ?>
																															</code>
											</div>
										</div><br />
										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="eid_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="eid_min_patient_id_length" name="eid_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['eid_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['eid_copy_request_save_and_next']) && $arr['eid_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="eid_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="eid_copy_request_save_and_next"
																name="eid_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['eid_copy_request_save_and_next']) && $arr['eid_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['eid_copy_request_save_and_next']) && $arr['eid_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>

										<?php if ($qrCodeOnReports) {
											$showQrCodeChoice('eid_report_qr_code', _htmlTranslate("QR Code on EID Reports"));
										} ?>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="eid_auto_approve_api_results"
														class="col-lg-4 control-label"><?php echo _translate("EID Auto Approve API Results"); ?></label>
													<div class="col-lg-4">
														<select id="eid_auto_approve_api_results"
															name="eid_auto_approve_api_results" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select EID Auto Approve API Results'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['eid_auto_approve_api_results']) && $arr['eid_auto_approve_api_results'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['eid_auto_approve_api_results']) && $arr['eid_auto_approve_api_results'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
											<div class="col-md-6">
												<div class="form-group">
													<label for="eid_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate("Show Participant Name in EID Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="eid_show_participant_name_in_manifest"
															name="eid_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Show Participant Name in EID Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['eid_show_participant_name_in_manifest']) && $arr['eid_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['eid_show_participant_name_in_manifest']) && $arr['eid_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>
									</div>
								</div>
							<?php }
							if (SYSTEM_CONFIG['modules']['covid19']) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("Covid-19 Settings"); ?></h3>
									</div>
									<div class="panel-body">
										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<?php
													if (isset($arr['covid19_positive_confirmatory_tests_required_by_central_lab']) && $arr['covid19_positive_confirmatory_tests_required_by_central_lab'] != '') { ?>
														<label for="covid19PositiveConfirmatoryTestsRequiredByCentralLab"
															class="col-lg-2 control-label"><?php echo _translate("Covid-19 Positive Confirmatory Tests Required"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select name="covid19PositiveConfirmatoryTestsRequiredByCentralLab"
																id="covid19PositiveConfirmatoryTestsRequiredByCentralLab"
																class="form-control readPage isRequired"
																title="<?php echo _htmlTranslate('Select covid19 report type'); ?>">
																<option value=""><?php echo _translate("-- Select --"); ?>
																</option>
																<option value='yes' <?php echo ($arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'yes') ? "selected='selected'" : ""; ?>>
																	<?php echo _translate("Yes"); ?>
																</option>
																<option value='no' <?php echo ($arr['covid19_positive_confirmatory_tests_required_by_central_lab'] == 'no') ? "selected='selected'" : ""; ?>>
																	<?php echo _translate("No"); ?>
																</option>
															</select>
														</div>
													<?php } ?>
												</div>
											</div>
										</div>

										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="covid19_sample_code"
														class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<?php
														$storedPrefix = $savedConfig['covid19_sample_code_prefix'] ?? 'C19';
														$sPrefixMMYY = $sPrefixYY = '';
														$sPrefixMMYYDisplay = 'disabled="disabled"';
														$sPrefixYYDisplay = 'disabled="disabled"';
														if ($arr['covid19_sample_code'] == 'YY') {
															$sPrefixYY = $storedPrefix;
															$sPrefixYYDisplay = '';
														} else {
															$sPrefixMMYY = $storedPrefix;
															// Every format except Auto starts the Sample ID with the prefix.
															$sPrefixMMYYDisplay = $arr['covid19_sample_code'] == 'auto' ? $sPrefixMMYYDisplay : '';
														}
														?>
														<input type="radio" class="isRequired readPage"
															title="<?= _htmlTranslate("Select the COVID-19 sample ID format"); ?>"
															id="covid19_auto_generate_yy" name="covid19_sample_code"
															value="YY" <?php echo ($arr['covid19_sample_code'] == 'YY') ? 'checked' : ''; ?>
															onclick="makeReadonly('covid19_prefixMMYY','covid19_prefixYY')">&nbsp;<input
															<?php echo $sPrefixYYDisplay; ?> type="text"
															class="covid19_boxWidth covid19_prefixYY readPage"
															id="covid19_prefixYY" name="covid19_sample_code_prefix"
															title="Enter Prefix" value="<?= _escapeRequestValue($sPrefixYY); ?>" />
														YY&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?= _htmlTranslate("Select the COVID-19 sample ID format"); ?>"
															id="covid19_auto_generate_mmyy" name="covid19_sample_code"
															value="MMYY" <?php echo ($arr['covid19_sample_code'] == 'MMYY') ? 'checked' : ''; ?>
															onclick="makeReadonly('covid19_prefixYY','covid19_prefixMMYY')">&nbsp;<input
															<?php echo $sPrefixMMYYDisplay; ?> type="text"
															class="covid19_boxWidth covid19_prefixMMYY readPage"
															id="covid19_prefixMMYY" data-stored-prefix="<?= _escapeRequestValue($storedPrefix); ?>" name="covid19_sample_code_prefix"
															title="Enter Prefix" value="<?= _escapeRequestValue($sPrefixMMYY); ?>" />
														MMYY&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?= _htmlTranslate("Select the COVID-19 sample ID format"); ?>"
															id="covid19_auto_generate" name="covid19_sample_code"
															value="auto" <?php echo ($arr['covid19_sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="covid19_auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?= _htmlTranslate("Select the COVID-19 sample ID format"); ?>"
															id="covid19_auto_generate2" name="covid19_sample_code"
															value="auto2" <?php echo ($arr['covid19_sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="covid19_auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															Auto 2 &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio" class="isRequired readPage"
															title="<?= _htmlTranslate("Select the COVID-19 sample ID format"); ?>"
															id="covid19_numeric" name="covid19_sample_code" value="numeric"
															<?php echo ($arr['covid19_sample_code'] == 'numeric') ? 'checked' : ''; ?>> Numeric&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?= _htmlTranslate("Select the COVID-19 sample ID format"); ?>"
															id="covid19_alpha_numeric" name="covid19_sample_code"
															value="alphanumeric" <?php echo ($arr['covid19_sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>> Alpha Numeric
													</div>
												</div>
											</div>
										</div>

										<div id="covid19_auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="covid19_auto-sample-code" class="covid19_autoSample"
													style="display:<?php echo ($arr['covid19_sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="covid19_auto-sample-code2" class="covid19_autoSample"
													style="display:<?php echo ($arr['covid19_sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+covid19+Increment Counter (R18NCDC190001)"); ?>
																															</code>
												<code id="covid19_auto-sample-code-MMYY" class="covid19_autoSample"
													style="display:<?php echo ($arr['covid19_sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (C190517999)"); ?>
																															</code>
												<code id="covid19_auto-sample-code-YY" class="covid19_autoSample"
													style="display:<?php echo ($arr['covid19_sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (C1917999)"); ?>
																															</code>
											</div>
										</div><br />

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="covid19_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="covid19_min_patient_id_length"
															name="covid19_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['covid19_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php
											if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['covid19_copy_request_save_and_next']) && $arr['covid19_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="covid19_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="covid19_copy_request_save_and_next"
																name="covid19_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['covid19_copy_request_save_and_next']) && $arr['covid19_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['covid19_copy_request_save_and_next']) && $arr['covid19_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>

										<?php $showQrCodeChoice('covid19_report_qr_code', _htmlTranslate("QR Code on COVID-19 Reports")); ?>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="covid19_auto_approve_api_results"
														class="col-lg-4 control-label"><?php echo _translate("COVID-19 Auto Approve API Results"); ?></label>
													<div class="col-lg-4">
														<select id="covid19_auto_approve_api_results"
															name="covid19_auto_approve_api_results" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select COVID-19 Auto Approve API Results'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['covid19_auto_approve_api_results']) && $arr['covid19_auto_approve_api_results'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['covid19_auto_approve_api_results']) && $arr['covid19_auto_approve_api_results'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
											<div class="col-md-6">
												<div class="form-group">
													<label for="eid_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate("Show Participant Name in COVID-19 Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="covid19_show_participant_name_in_manifest"
															name="covid19_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Show Participant Name in COVID-19 Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['covid19_show_participant_name_in_manifest']) && $arr['covid19_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['covid19_show_participant_name_in_manifest']) && $arr['covid19_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>
										<div class="row">
											<?php $showYesNo('covid19_tests_table_in_results_pdf', _translate("Show Tests Table in Result PDF")); ?>
										</div>

									</div>
								</div>
							<?php }
							if (SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("Hepatitis Settings"); ?></h3>
									</div>
									<div class="panel-body">
										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="hepatitis_sample_code"
														class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<?php
														$storedPrefix = $savedConfig['hepatitis_sample_code_prefix'] ?? 'HEP';
														$sPrefixMMYY = $sPrefixYY = '';
														$sPrefixMMYYDisplay = 'disabled="disabled"';
														$sPrefixYYDisplay = 'disabled="disabled"';
														if ($arr['hepatitis_sample_code'] == 'YY') {
															$sPrefixYY = $storedPrefix;
															$sPrefixYYDisplay = '';
														} else {
															$sPrefixMMYY = $storedPrefix;
															// Every format except Auto starts the Sample ID with the prefix.
															$sPrefixMMYYDisplay = $arr['hepatitis_sample_code'] == 'auto' ? $sPrefixMMYYDisplay : '';
														}
														?>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Hepatitis Sample ID Format'); ?>"
															id="hepatitis_auto_generate_yy" name="hepatitis_sample_code"
															value="YY" <?php echo ($arr['hepatitis_sample_code'] == 'YY') ? 'checked' : ''; ?>
															onclick="makeReadonly('hepatitis_prefixMMYY','hepatitis_prefixYY')">&nbsp;<input
															<?php echo $sPrefixYYDisplay; ?> type="text"
															class="hepatitis_boxWidth hepatitis_prefixYY"
															id="hepatitis_prefixYY" name="hepatitis_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixYY); ?>" />
														<?php echo _translate("YY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Hepatitis Sample ID Format'); ?>"
															id="hepatitis_auto_generate_mmyy" name="hepatitis_sample_code"
															value="MMYY" <?php echo ($arr['hepatitis_sample_code'] == 'MMYY') ? 'checked' : ''; ?>
															onclick="makeReadonly('hepatitis_prefixYY','hepatitis_prefixMMYY')">&nbsp;<input
															<?php echo $sPrefixMMYYDisplay; ?> type="text"
															class="hepatitis_boxWidth hepatitis_prefixMMYY"
															id="hepatitis_prefixMMYY" data-stored-prefix="<?= _escapeRequestValue($storedPrefix); ?>" name="hepatitis_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixMMYY); ?>" />
														<?php echo _translate("MMYY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Hepatitis Sample ID Format'); ?>"
															id="hepatitis_auto_generate" name="hepatitis_sample_code"
															value="auto" <?php echo ($arr['hepatitis_sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="hepatitis_auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Hepatitis Sample ID Format'); ?>"
															id="hepatitis_auto_generate2" name="hepatitis_sample_code"
															value="auto2" <?php echo ($arr['hepatitis_sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="hepatitis_auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															<?php echo _translate("Auto"); ?> 2
															&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Hepatitis Sample ID Format'); ?>"
															id="hepatitis_numeric" name="hepatitis_sample_code"
															value="numeric" <?php echo ($arr['hepatitis_sample_code'] == 'numeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Numeric"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Hepatitis Sample ID Format'); ?>"
															id="hepatitis_alpha_numeric" name="hepatitis_sample_code"
															value="alphanumeric" <?php echo ($arr['hepatitis_sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>> <?php echo _translate("Alpha Numeric"); ?>
													</div>
												</div>
											</div>
										</div>

										<div id="hepatitis_auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="hepatitis_auto-sample-code" class="hepatitis_autoSample"
													style="display:<?php echo ($arr['hepatitis_sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="hepatitis_auto-sample-code2" class="hepatitis_autoSample"
													style="display:<?php echo ($arr['hepatitis_sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+hepatitis+Increment Counter (R18NCDC190001)"); ?>
																															</code>
												<code id="hepatitis_auto-sample-code-MMYY" class="hepatitis_autoSample"
													style="display:<?php echo ($arr['hepatitis_sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (HEP0517999)"); ?>
																															</code>
												<code id="hepatitis_auto-sample-code-YY" class="hepatitis_autoSample"
													style="display:<?php echo ($arr['hepatitis_sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (HEP17999)"); ?>
																															</code>
											</div>
										</div><br />

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="hepatitis_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="hepatitis_min_patient_id_length"
															name="hepatitis_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['hepatitis_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['hepatitis_copy_request_save_and_next']) && $arr['hepatitis_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="hepatitis_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="hepatitis_copy_request_save_and_next"
																name="hepatitis_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['hepatitis_copy_request_save_and_next']) && $arr['hepatitis_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['hepatitis_copy_request_save_and_next']) && $arr['hepatitis_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>


										<?php if ($qrCodeOnReports) {
											$showQrCodeChoice('hepatitis_report_qr_code', _htmlTranslate("QR Code on Hepatitis Reports"));
										} ?>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="hepatitis_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate("Show Participant Name in Hepatitis Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="hepatitis_show_participant_name_in_manifest"
															name="hepatitis_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Participant Name in Hepatitis Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['hepatitis_show_participant_name_in_manifest']) && $arr['hepatitis_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['hepatitis_show_participant_name_in_manifest']) && $arr['hepatitis_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>
									</div>
								</div>
							<?php }
							if (SYSTEM_CONFIG['modules']['tb']) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("TB Settings"); ?></h3>
									</div>
									<div class="panel-body">
										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="tb_sample_code"
														class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<?php
														$storedPrefix = $savedConfig['tb_sample_code_prefix'] ?? 'TB';
														$sPrefixMMYY = $sPrefixYY = '';
														$sPrefixMMYYDisplay = 'disabled="disabled"';
														$sPrefixYYDisplay = 'disabled="disabled"';
														if ($arr['tb_sample_code'] == 'YY') {
															$sPrefixYY = $storedPrefix;
															$sPrefixYYDisplay = '';
														} else {
															$sPrefixMMYY = $storedPrefix;
															// Every format except Auto starts the Sample ID with the prefix.
															$sPrefixMMYYDisplay = $arr['tb_sample_code'] == 'auto' ? $sPrefixMMYYDisplay : '';
														}
														?>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the TB Sample ID Format'); ?>"
															id="tb_auto_generate_yy" name="tb_sample_code" value="YY" <?php echo ($arr['tb_sample_code'] == 'YY') ? 'checked' : ''; ?>
															onclick="makeReadonly('tb_prefixMMYY','tb_prefixYY')">&nbsp;<input
															<?php echo $sPrefixYYDisplay; ?> type="text"
															class="tb_boxWidth tb_prefixYY readPage" id="tb_prefixYY"
															name="tb_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixYY); ?>" />
														<?php echo _translate("YY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the TB Sample ID Format'); ?>"
															id="tb_auto_generate_mmyy" name="tb_sample_code" value="MMYY"
															<?php echo ($arr['tb_sample_code'] == 'MMYY') ? 'checked' : ''; ?>
															onclick="makeReadonly('tb_prefixYY','tb_prefixMMYY')">&nbsp;<input
															<?php echo $sPrefixMMYYDisplay; ?> type="text"
															class="tb_boxWidth tb_prefixMMYY readPage" id="tb_prefixMMYY" data-stored-prefix="<?= _escapeRequestValue($storedPrefix); ?>"
															name="tb_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixMMYY); ?>" />
														<?php echo _translate("MMYY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the TB Sample ID Format'); ?>"
															id="tb_auto_generate" name="tb_sample_code" value="auto" <?php echo ($arr['tb_sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="tb_auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the TB Sample ID Format'); ?>"
															id="tb_auto_generate2" name="tb_sample_code" value="auto2" <?php echo ($arr['tb_sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="tb_auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															<?php echo _translate("Auto"); ?> 2
															&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the TB Sample ID Format'); ?>"
															id="tb_numeric" name="tb_sample_code" value="numeric" <?php echo ($arr['tb_sample_code'] == 'numeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Numeric"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the TB Sample ID Format'); ?>"
															id="tb_alpha_numeric" name="tb_sample_code" value="alphanumeric"
															<?php echo ($arr['tb_sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>> <?php echo _translate("Alpha Numeric"); ?>
													</div>
												</div>
											</div>
										</div>

										<div id="tb_auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="tb_auto-sample-code" class="tb_autoSample"
													style="display:<?php echo ($arr['tb_sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="tb_auto-sample-code2" class="tb_autoSample"
													style="display:<?php echo ($arr['tb_sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+tb+Increment Counter (R18NCDC190001)"); ?>
																															</code>
												<code id="tb_auto-sample-code-MMYY" class="tb_autoSample"
													style="display:<?php echo ($arr['tb_sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (C190517999)"); ?>
																															</code>
												<code id="tb_auto-sample-code-YY" class="tb_autoSample"
													style="display:<?php echo ($arr['tb_sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (C1917999)"); ?>
																															</code>
											</div>
										</div><br />

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="tb_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="tb_min_patient_id_length" name="tb_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['tb_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['tb_copy_request_save_and_next']) && $arr['tb_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="tb_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="tb_copy_request_save_and_next"
																name="tb_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['tb_copy_request_save_and_next']) && $arr['tb_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['tb_copy_request_save_and_next']) && $arr['tb_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="tb_auto_approve_api_results"
														class="col-lg-4 control-label"><?php echo _translate("TB Auto Approve API Results"); ?></label>
													<div class="col-lg-4">
														<select id="tb_auto_approve_api_results"
															name="tb_auto_approve_api_results" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select TB Auto Approve API Results'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['tb_auto_approve_api_results']) && $arr['tb_auto_approve_api_results'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['tb_auto_approve_api_results']) && $arr['tb_auto_approve_api_results'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
											<div class="col-md-6">
												<div class="form-group">
													<label for="tb_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate("Show Participant Name in TB Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="tb_show_participant_name_in_manifest"
															name="tb_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Participant Name in TB Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['tb_show_participant_name_in_manifest']) && $arr['tb_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['tb_show_participant_name_in_manifest']) && $arr['tb_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="tb_interface_release_negative_pools"
														class="col-lg-4 control-label"><?php echo _translate("Record a negative GeneXpert pool on every sample in it"); ?></label>
													<div class="col-lg-4">
														<select id="tb_interface_release_negative_pools"
															name="tb_interface_release_negative_pools" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select whether a negative GeneXpert pool is recorded on every sample in it'); ?>">
															<option value="no" <?php echo (($arr['tb_interface_release_negative_pools'] ?? 'no') !== 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
															<option value="yes" <?php echo (($arr['tb_interface_release_negative_pools'] ?? '') === 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
														</select>
														<small class="help-block"><?php echo _translate("Only if your programme accepts pooled testing for release. A pool that is not negative is never recorded; test its samples one by one."); ?></small>
													</div>
												</div>
											</div>
										</div>

									</div>
								</div>
							<?php }
							if (SYSTEM_CONFIG['modules']['cd4']) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("CD4 Settings"); ?></h3>
									</div>
									<div class="panel-body">
										<?php // Its choice is in the VL settings, when they are on the page.
										if ($qrCodeOnReports && empty(SYSTEM_CONFIG['modules']['vl'])) {
											$showQrCodeChoice('vl_report_qr_code', _htmlTranslate("QR Code on VL and CD4 Reports"));
										} ?>

										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="cd4_sample_code"
														class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<?php
														$storedPrefix = $savedConfig['cd4_sample_code_prefix'] ?? 'CD4';
														$sPrefixMMYY = $sPrefixYY = '';
														$sPrefixMMYYDisplay = 'disabled="disabled"';
														$sPrefixYYDisplay = 'disabled="disabled"';
														if ($arr['cd4_sample_code'] == 'YY') {
															$sPrefixYY = $storedPrefix;
															$sPrefixYYDisplay = '';
														} else {
															$sPrefixMMYY = $storedPrefix;
															// Every format except Auto starts the Sample ID with the prefix.
															$sPrefixMMYYDisplay = $arr['cd4_sample_code'] == 'auto' ? $sPrefixMMYYDisplay : '';
														}
														?>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the CD4 Sample ID Format'); ?>"
															id="cd4_auto_generate_yy" name="cd4_sample_code" value="YY"
															<?php echo ($arr['cd4_sample_code'] == 'YY') ? 'checked' : ''; ?>
															onclick="makeReadonly('cd4_prefixMMYY','cd4_prefixYY')">&nbsp;<input
															<?php echo $sPrefixYYDisplay; ?> type="text"
															class="cd4_boxWidth cd4_prefixYY readPage" id="cd4_prefixYY"
															name="cd4_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixYY); ?>" />
														<?php echo _translate("YY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the CD4 Sample ID Format'); ?>"
															id="cd4_auto_generate_mmyy" name="cd4_sample_code" value="MMYY"
															<?php echo ($arr['cd4_sample_code'] == 'MMYY') ? 'checked' : ''; ?> onclick="makeReadonly('cd4_prefixYY','cd4_prefixMMYY')">&nbsp;<input
															<?php echo $sPrefixMMYYDisplay; ?> type="text"
															class="cd4_boxWidth cd4_prefixMMYY readPage" id="cd4_prefixMMYY" data-stored-prefix="<?= _escapeRequestValue($storedPrefix); ?>"
															name="cd4_sample_code_prefix"
															title="<?php echo _htmlTranslate('Enter Prefix'); ?>"
															value="<?= _escapeRequestValue($sPrefixMMYY); ?>" />
														<?php echo _translate("MMYY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the CD4 Sample ID Format'); ?>"
															id="cd4_auto_generate" name="cd4_sample_code" value="auto" <?php echo ($arr['cd4_sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="cd4_auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the CD4 Sample ID Format'); ?>"
															id="cd4_auto_generate2" name="cd4_sample_code" value="auto2"
															<?php echo ($arr['cd4_sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="cd4_auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															<?php echo _translate("Auto"); ?> 2
															&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the CD4 Sample ID Format'); ?>"
															id="cd4_numeric" name="cd4_sample_code" value="numeric" <?php echo ($arr['cd4_sample_code'] == 'numeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Numeric"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the CD4 Sample ID Format'); ?>"
															id="cd4_alpha_numeric" name="cd4_sample_code"
															value="alphanumeric" <?php echo ($arr['cd4_sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Alpha Numeric"); ?>
													</div>
												</div>
											</div>
										</div>

										<div id="cd4_auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="cd4_auto-sample-code" class="cd4_autoSample"
													style="display:<?php echo ($arr['cd4_sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="cd4_auto-sample-code2" class="cd4_autoSample"
													style="display:<?php echo ($arr['cd4_sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+cd4+Increment Counter (R18NCDC190001)"); ?>
																															</code>
												<code id="cd4_auto-sample-code-MMYY" class="cd4_autoSample"
													style="display:<?php echo ($arr['cd4_sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (C190517999)"); ?>
																															</code>
												<code id="cd4_auto-sample-code-YY" class="cd4_autoSample"
													style="display:<?php echo ($arr['cd4_sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (C1917999)"); ?>
																															</code>
											</div>
										</div><br />
										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="cd4_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="cd4_min_patient_id_length" name="cd4_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['cd4_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php
											if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['cd4_copy_request_save_and_next']) && $arr['cd4_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="cd4_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="cd4_copy_request_save_and_next"
																name="cd4_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['cd4_copy_request_save_and_next']) && $arr['cd4_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['cd4_copy_request_save_and_next']) && $arr['cd4_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>


										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="cd4_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate(text: "Show Participant Name in CD4 Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="cd4_show_participant_name_in_manifest"
															name="cd4_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Participant Name in CD4 Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['cd4_show_participant_name_in_manifest']) && $arr['cd4_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['cd4_show_participant_name_in_manifest']) && $arr['cd4_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>
									</div>
								</div>
							<?php }
							if (SYSTEM_CONFIG['modules']['generic-tests']) { ?>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?php echo _translate("Other Lab Tests Settings"); ?></h3>
									</div>
									<div class="panel-body">
										<div class="row">
											<div class="col-md-12">
												<div class="form-group">
													<label for="generic_sample_code"
														class="col-lg-2 control-label"><?php echo _translate("Sample ID"); ?><br><?php echo _translate("Format"); ?>
														<span class="mandatory">*</span> </label>
													<div class="col-lg-10">
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Generic Test Sample ID Format'); ?>"
															id="generic_auto_generate_yy" name="generic_sample_code"
															value="YY" <?php echo ($arr['generic_sample_code'] == 'YY') ? 'checked' : ''; ?>>
														<?php echo _translate("YY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Generic Test Sample ID Format'); ?>"
															id="generic_auto_generate_mmyy" name="generic_sample_code"
															value="MMYY" <?php echo ($arr['generic_sample_code'] == 'MMYY') ? 'checked' : ''; ?>>
														<?php echo _translate("MMYY"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Generic Test Sample ID Format'); ?>"
															id="generic_auto_generate" name="generic_sample_code"
															value="auto" <?php echo ($arr['generic_sample_code'] == 'auto') ? 'checked' : ''; ?>><span
															id="generic_auto1"><?php echo ($arr['vl_form'] == COUNTRY\PNG) ? ' Auto 1' : ' Auto'; ?>
														</span>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Generic Test Sample ID Format'); ?>"
															id="generic_auto_generate2" name="generic_sample_code"
															value="auto2" <?php echo ($arr['generic_sample_code'] == 'auto2' && $arr['vl_form'] == COUNTRY\PNG) ? 'checked' : ''; ?>
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>"><span
															id="generic_auto2"
															style="display:<?php echo ($arr['vl_form'] == COUNTRY\PNG) ? '' : 'none'; ?>">
															<?php echo _translate("Auto"); ?> 2
															&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;</span>
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Generic Test Sample ID Format'); ?>"
															id="generic_numeric" name="generic_sample_code" value="numeric"
															<?php echo ($arr['generic_sample_code'] == 'numeric') ? 'checked' : ''; ?>>
														<?php echo _translate("Numeric"); ?>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
														<input type="radio" class="isRequired readPage"
															title="<?php echo _htmlTranslate('Select the Generic Test Sample ID Format'); ?>"
															id="generic_alpha_numeric" name="generic_sample_code"
															value="alphanumeric" <?php echo ($arr['generic_sample_code'] == 'alphanumeric') ? 'checked' : ''; ?>> <?php echo _translate("Alpha Numeric"); ?>
													</div>
												</div>
											</div>
										</div>

										<div id="generic_auto-sample-eg" class="row"
											style="display:block;">
											<div class="col-md-12" style="text-align:center;">
												<code id="generic_auto-sample-code" class="generic_autoSample"
													style="display:<?php echo ($arr['generic_sample_code'] == 'auto') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Province Code+Year+Month+Date+Increment Counter"); ?>
																															</code>
												<code id="generic_auto-sample-code2" class="generic_autoSample"
													style="display:<?php echo ($arr['generic_sample_code'] == 'auto2') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. R+Year+Province Code+tb+Increment Counter (R18NCDLAB0001)"); ?>
																															</code>
												<code id="generic_auto-sample-code-MMYY" class="generic_autoSample"
													style="display:<?php echo ($arr['generic_sample_code'] == 'MMYY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Month+Year+Increment Counter (LAB0517999)"); ?>
																															</code>
												<code id="generic_auto-sample-code-YY" class="generic_autoSample"
													style="display:<?php echo ($arr['generic_sample_code'] == 'YY') ? 'block' : 'none'; ?>;">
																																<?php echo _translate("eg. Prefix+Year+Increment Counter (LAB17999)"); ?>
																															</code>
											</div>
										</div><br />

										<div class="row">
											<div class="col-md-6">
												<div class="form-group">
													<label for="generic_min_patient_id_length"
														class="col-lg-4 control-label"><?php echo _translate("Minimum Patient ID Length"); ?></label>
													<div class="col-lg-4">
														<input type="text" class="form-control forceNumeric isNumeric isRequired"
															id="generic_min_patient_id_length"
															name="generic_min_patient_id_length"
															placeholder="<?php echo _htmlTranslate('Min'); ?>"
															title="<?php echo _htmlTranslate('Enter minimum length for Patient ID'); ?>"
															value="<?= (int) ($arr['generic_min_patient_id_length'] ?? 0) ?>"
															style="max-width:60px;" />
													</div>
												</div>
											</div>
											<?php if ($arr['vl_form'] == COUNTRY\CAMEROON && isset($arr['generic_copy_request_save_and_next']) && $arr['generic_copy_request_save_and_next'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="generic_copy_request_save_and_next"
															class="col-lg-4 control-label"><?php echo _translate("Copy Request On Save and Next Form"); ?><span
																class="mandatory ">*</span></label>
														<div class="col-lg-4">
															<select id="generic_copy_request_save_and_next"
																name="generic_copy_request_save_and_next" type="text"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Select whether Save and Next copies the request into the next form'); ?>">
																<option value=""><?php echo _translate("--Select--"); ?>
																</option>
																<option value="yes" <?php echo (isset($arr['generic_copy_request_save_and_next']) && $arr['generic_copy_request_save_and_next'] == 'yes') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Enable"); ?>
																</option>
																<option value="no" <?php echo (isset($arr['generic_copy_request_save_and_next']) && $arr['generic_copy_request_save_and_next'] == 'no') ? "selected='selected'" : ''; ?>>
																	<?php echo _translate("Disable"); ?>
																</option>
															</select>
														</div>
													</div>
												</div>
											<?php } ?>
										</div>

										<div class="row">
											<?php
											if (isset($arr['generic_sample_expiry_after_days']) && $arr['generic_sample_expiry_after_days'] != '') { ?>
												<div class="col-md-6">
													<div class="form-group">
														<label for="generic_sample_expiry_after_days"
															class="col-lg-4 control-label"><?php echo _translate("Sample Expiry Days"); ?></label>
														<div class="col-lg-4">
															<input
																value="<?= _escapeRequestValue($arr['generic_sample_expiry_after_days']); ?>"
																type="text" id="generic_sample_expiry_after_days"
																name="generic_sample_expiry_after_days"
																placeholder="<?php echo _htmlTranslate('Enter the sample expiry days'); ?>"
																class="form-control readPage"
																title="<?php echo _htmlTranslate('Enter the sample expiry days'); ?>">
														</div>
													</div>
												</div>
											<?php } ?>

											<div class="col-md-6">
												<div class="form-group">
													<label for="generic_show_participant_name_in_manifest"
														class="col-lg-4 control-label"><?php echo _translate("Show Participant Name in Custom Lab Tests Manifest"); ?></label>
													<div class="col-lg-4">
														<select id="generic_show_participant_name_in_manifest"
															name="generic_show_participant_name_in_manifest" type="text"
															class="form-control readPage"
															title="<?php echo _htmlTranslate('Select Participant Name in Custom Lab Tests Manifest'); ?>">
															<option value=""><?php echo _translate("--Select--"); ?>
															</option>
															<option value="yes" <?php echo (isset($arr['generic_show_participant_name_in_manifest']) && $arr['generic_show_participant_name_in_manifest'] == 'yes') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("Yes"); ?>
															</option>
															<option value="no" <?php echo (isset($arr['generic_show_participant_name_in_manifest']) && $arr['generic_show_participant_name_in_manifest'] == 'no') ? "selected='selected'" : ''; ?>>
																<?php echo _translate("No"); ?>
															</option>
														</select>
													</div>
												</div>
											</div>
										</div>
										<div class="row">
											<?php $showYesNo('generic_tests_table_in_results_pdf', _translate("Show Tests Table in Result PDF")); ?>
										</div>

									</div>
								</div>
							<?php } ?>
							<div class="panel panel-default">
								<div class="panel-heading">
									<h3 class="panel-title"><?php echo _translate("Mobile App Settings"); ?></h3>
								</div>
								<div class="panel-body">
									<div class="row">
										<div class="col-md-12">
											<div class="form-group">
												<label for="app_menu_name"
													class="col-lg-2 control-label"><?php echo _translate("Mobile APP Menu Name"); ?></label>
												<div class="col-lg-4">
													<input type="text" class="form-control readPage" id="app_menu_name"
														name="app_menu_name"
														placeholder="<?php echo _htmlTranslate('Name'); ?>"
														title="<?php echo _htmlTranslate('Enter name'); ?>"
														value="<?= _escapeRequestValue($arr['app_menu_name']); ?>" />
												</div>
											</div>
										</div>
									</div>
								</div>
							</div>
							<?php if (!$general->isCloudLisNonAdmin()) { ?>
							<div class="panel panel-default">
								<div class="panel-heading">
									<h3 class="panel-title"><?= _translate("API and Remote Access"); ?></h3>
								</div>
								<div class="panel-body">
									<div class="row">
										<?php
										$showYesNo('interface_api_enabled', _translate("Allow Interface Tool Connections"));
										$showDays(
											'api_token_renewal_days',
											_translate("Renew API Tokens After (Days)"),
											_translate("0 = never")
										);
										?>
									</div>
									<div class="row">
										<?php
										$showYesNo('remote_commands_enabled', _translate("Labs Accept Commands from the STS"));
										$showYesNo('allow_remote_upgrade', _translate("Labs Accept Updates Started from the STS"));
										?>
									</div>
									<?php if ($isSts) { ?>
										<div class="row">
											<?php $showYesNo(
												'api_facility_scope_enforce',
												_translate("Limit API Users to Their Own Facilities")
											); ?>
										</div>
									<?php } ?>
									<div class="row">
										<?php
										$keyId = GlobalConfigFormService::keyId($arr['key'] ?? null);
										$showKey(
											_translate("Patient Encryption Key"),
											$keyId === null ? _translate("Not set") : sprintf(_translate('Set (ID %s)'), $keyId),
											match (true) {
												$keyId !== null => _translate("Servers with the same ID have the same key."),
												$isLis => _translate("The key comes from the STS with a sync."),
												default => '',
											}
										);
										$smartConnectKey = (string) ($arr['smart_connect_enrollment_key'] ?? '');
										$showKey(
											_translate("Smart Connect Key"),
											$smartConnectKey === ''
												? _translate("Not set")
												: '••••••••' . GlobalConfigFormService::keyEnd($smartConnectKey)
										);
										?>
									</div>
								</div>
							</div>
							<?php } ?>
							<div class="panel panel-default">
								<div class="panel-heading">
									<h3 class="panel-title"><?php echo _translate("Connect"); ?></h3>
								</div>
								<div class="panel-body">
									<div class="row">
										<div class="col-md-7" style="height:38px;">
											<div class="form-group" style="height:38px;">
												<label for="vldashboard_url"
													class="col-lg-4 control-label"><?php echo _translate("National Dashboard URL"); ?></label>
												<div class="col-lg-8">
													<input type="text" class="form-control readPage"
														id="vldashboard_url" name="vldashboard_url"
														placeholder="https://dashboard.example.org"
														title="<?php echo _htmlTranslate('Enter the National Dashboard URL'); ?>"
														value="<?= _escapeRequestValue($arr['vldashboard_url']); ?>" />
												</div>
											</div>
										</div>
									</div>
								</div>
							</div>



							<div class="panel panel-default">
								<div class="panel-heading">
									<h3 class="panel-title"><?php echo _translate("Viral Load Result PDF Settings"); ?>
									</h3>
								</div>
								<div class="panel-body">
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="show_smiley"
													class="col-lg-4 control-label"><?php echo _translate("Show Emoticon/Smiley"); ?>
												</label>
												<div class="col-lg-8">
													<input type="radio" class="readPage" id="show_smiley_yes"
														name="show_smiley" value="yes" <?php echo ($arr['show_smiley'] == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
													<input type="radio" class="readPage" id="show_smiley_no"
														name="show_smiley" value="no" <?php echo ($arr['show_smiley'] == 'no' || $arr['show_smiley'] == '') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>
												</div>
											</div>
										</div>

										<div class="col-md-6">
											<div class="form-group">
												<label for="vl_display_log_result"
													class="col-lg-4 control-label"><?php echo _translate("Display VL Log Result"); ?>
												</label>
												<div class="col-lg-8">
													<input type="radio" class="readPage" id="vl_display_log_result_yes"
														name="vl_display_log_result" value="yes" <?php echo ($arr['vl_display_log_result'] == 'yes') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("Yes"); ?>&nbsp;&nbsp;
													<input type="radio" class="readPage" id="vl_display_log_result_no"
														name="vl_display_log_result" value="no" <?php echo ($arr['vl_display_log_result'] == 'no' || $arr['vl_display_log_result'] == '') ? 'checked' : ''; ?>>&nbsp;&nbsp;<?php echo _translate("No"); ?>
												</div>
											</div>
										</div>
									</div>
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="h_vl_msg"
													class="col-lg-4 control-label"><?php echo _translate("High Viral Load Message"); ?>
												</label>
												<div class="col-lg-8">
													<textarea class="form-control readPage" id="h_vl_msg"
														name="h_vl_msg"
														placeholder="<?php echo _htmlTranslate('High Viral Load message that will appear for results >= the VL threshold limit'); ?>"
														title="<?php echo _htmlTranslate('Enter high viral load message'); ?>"
														style="width:100%;min-height:80px;max-height:100px;"><?php echo $arr['h_vl_msg']; ?></textarea>
												</div>
											</div>
										</div>

										<div class="col-md-6">
											<div class="form-group">
												<label for="l_vl_msg"
													class="col-lg-4 control-label"><?php echo _translate("Low Viral Load Message"); ?>
												</label>
												<div class="col-lg-8">
													<textarea class="form-control readPage" id="l_vl_msg"
														name="l_vl_msg"
														placeholder="<?php echo _htmlTranslate('Low Viral Load message that will appear for results lesser than the VL threshold limit'); ?>"
														title="<?php echo _htmlTranslate('Enter low viral load message'); ?>"
														style="width:100%;min-height:80px;max-height:100px;"><?php echo $arr['l_vl_msg']; ?></textarea>
												</div>
											</div>
										</div>
									</div>
									<div class="row">
										<div class="col-md-6">
											<div class="form-group">
												<label for="patient_name_pdf"
													class="col-lg-4 control-label"><?php echo _translate("Patient Name Format"); ?></label>
												<div class="col-lg-8">
													<select class="form-control readPage" id="patient_name_pdf"
														name="patient_name_pdf"
														title="<?php echo _htmlTranslate('Choose one option'); ?>"
														value="<?= _escapeRequestValue($arr['patient_name_pdf']); ?>">
														<option value="flname" <?php echo ('flname' == $arr['patient_name_pdf']) ? "selected='selected'" : "" ?>><?php echo _translate("First Name"); ?> +
															<?php echo _translate("Last Name"); ?>
														</option>
														<option value="fullname" <?php echo ('fullname' == $arr['patient_name_pdf']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("Full Name"); ?>
														</option>
														<option value="hidename" <?php echo ('hidename' == $arr['patient_name_pdf']) ? "selected='selected'" : "" ?>>
															<?php echo _translate("Hide Patient Name"); ?>
														</option>
													</select>
												</div>
											</div>
										</div>
									</div>

								</div>

							</div>
							<!-- /.box-body -->
							<input type="hidden" class="readPage" name="removedLogoImage" id="removedLogoImage" />
							<input type="hidden" name="confirmAllLabs" id="confirmAllLabs" value="" />
							<input type="hidden" name="confirmedChanges" id="confirmedChanges" value="" />
							<input type="hidden" class="" name="csrf_token" id="csrf_token"
								value="<?= _escapeRequestValue($_SESSION['csrf_token']); ?>" />
					</form>
					<!-- /.row -->
				</div>

			</div>
			<!-- /.box -->
		</div>
	</section>
	<!-- /.content -->
</div>
<dialog id="allLabsDialog" class="all-labs-dialog" aria-labelledby="allLabsTitle" aria-describedby="allLabsWarning">
	<form id="allLabsForm" method="dialog">
		<h3 id="allLabsTitle"><em class="fa-solid fa-triangle-exclamation" aria-hidden="true"></em>
			<?= _translate("This will change all labs"); ?></h3>
		<p id="allLabsWarning">
			<?= _translate("Each lab gets these new values with its next sync. They replace the values that the lab has now."); ?>
		</p>
		<div class="all-labs-changes">
			<table class="table table-bordered" aria-describedby="allLabsTitle">
				<thead>
					<tr>
						<th scope="col"><?= _translate("Setting"); ?></th>
						<th scope="col"><?= _translate("Now"); ?></th>
						<th scope="col"><?= _translate("New"); ?></th>
					</tr>
				</thead>
				<tbody id="allLabsChanges"></tbody>
			</table>
		</div>
		<label for="allLabsText"><?= sprintf(
			_translate('To continue, type %s'),
			'<strong>' . GlobalConfigFormService::CONFIRMATION . '</strong>'
		); ?></label>
		<input type="text" id="allLabsText" class="form-control" autocomplete="off" autocapitalize="characters"
			spellcheck="false" />
		<div class="all-labs-buttons">
			<button type="button" class="btn btn-default" id="allLabsCancel"><?= _translate("Cancel"); ?></button>
			<button type="submit" class="btn btn-danger" id="allLabsSave" disabled><?= _translate("Change All Labs"); ?></button>
		</div>
	</form>
</dialog>
<script type="text/javascript" src="<?= _asset('/assets/js/image-picker.js') ?>"></script>
<script type="text/javascript">
	let deleteTemplate = [];
	$(document).ready(function () {

		showBarcodeFormatMessage($("#bar_code_printing").val());

		$(".select2").mentat();

		var editSet = '<?php if (isset($_GET['e'])) {
			echo htmlspecialchars((string) $_GET['e']);
		} ?>'
		// alert(editSet)
		// On a cloud LIS a user of one lab can only look. The save refuses them too.
		if (editSet == 1 && <?= $general->isCloudLisNonAdmin() ? 'false' : 'true'; ?>) {

		} else {
			$(".readPage").prop('disabled', true);
			$(".readPage").addClass('disabled');
			$(".hideFooter").css('display', 'none');
		}
		// Add change event handler to existing selects
		$('.testTypeFileSelect').on('change', handleTestTypeChange);

		// Initial update
		// updateDropdownOptions();
		updateAddButtonVisibility();

		markSharedSettings();
		bindAllLabsDialog();
		initConfigSections();
		bindConfigSearch();
	});

	function initConfigSections() {
		const $sections = $('.config-modern .panel');
		if (!$sections.length) {
			return;
		}

		$sections.each(function () {
			const $section = $(this);
			$section.addClass('config-section');

			const $heading = $section.find('.panel-heading').first();
			if (!$heading.find('.config-section-toggle').length) {
				const $toggle = $('<button type="button" class="config-section-toggle"><span></span> <em class="fa-solid" aria-hidden="true"></em></button>');
				$heading.append($toggle);
			}

			const sectionTitle = String($heading.find('.panel-title').text() ?? '').trim();
			if (sectionTitle && !$section.attr('data-section-title')) {
				$section.attr('data-section-title', sectionTitle);
			}
		});

		// The whole heading folds the section. A click on its button arrives here too.
		$('.config-section .panel-heading').off('click').on('click', function () {
			toggleSection($(this).closest('.config-section'));
		});

		// Folded at first, as the Filters panel of the request pages is.
		$sections.each(function () {
			foldSection($(this), true);
		});

		$('#collapseAllConfigSections').off('click').on('click', function () {
			setSectionState(true);
		});

		$('#expandAllConfigSections').off('click').on('click', function () {
			setSectionState(false);
		});

		// The action bar gets a shadow while the page scrolls under it.
		const actions = document.getElementById('configActions');
		const markStuck = function () {
			const top = parseFloat(getComputedStyle(actions).top) || 0;
			actions.classList.toggle('is-stuck', window.scrollY > 0 && actions.getBoundingClientRect().top <= top + 1);
		};
		// On a phone the page header takes two rows.
		const placeActions = function () {
			actions.style.top = document.querySelector('.main-header .navbar').offsetHeight + 'px';
			markStuck();
		};
		window.addEventListener('scroll', markStuck, { passive: true });
		new ResizeObserver(placeActions).observe(document.querySelector('.main-header .navbar'));
		placeActions();

		buildConfigSectionJump();
	}

	// Marks a section as folded or open, and shows its fields to match.
	function foldSection($section, collapse, duration = 0) {
		const hint = collapse
			? "<?= _jsTranslate('Expand'); ?>"
			: "<?= _jsTranslate('Collapse'); ?>";
		const $toggle = $section.find('.config-section-toggle').first();
		$section.toggleClass('is-collapsed', collapse);
		$toggle.attr('aria-expanded', String(!collapse))
			.attr('aria-label', $section.attr('data-section-title') + ': ' + hint);
		$toggle.find('span').text(hint);
		$toggle.find('em').toggleClass('fa-chevron-down', collapse).toggleClass('fa-chevron-up', !collapse);

		const $body = $section.find('.panel-body').first().stop(true, true);
		if (duration === 0) {
			$body.toggle(!collapse);
		} else if (collapse) {
			$body.slideUp(duration);
		} else {
			$body.slideDown(duration);
		}
	}

	function toggleSection($section, forceCollapse = null) {
		if (!$section || !$section.length) {
			return;
		}
		const isCollapsed = $section.hasClass('is-collapsed');
		const collapse = forceCollapse ?? !isCollapsed;
		if (collapse !== isCollapsed) {
			foldSection($section, collapse, 150);
		}
	}

	function setSectionState(shouldCollapse) {
		$('.config-section').each(function () {
			toggleSection($(this), shouldCollapse);
		});
	}

	function buildConfigSectionJump() {
		const $select = $('#configSectionJump');
		if (!$select.length) {
			return;
		}

		const placeholder = $select.data('placeholder') || $select.find('option:first').text();
		$select.empty().append(`<option value="">${placeholder}</option>`);

		$('.config-section').each(function (index) {
			const $section = $(this);
			let sectionId = $section.attr('id');
			if (!sectionId) {
				sectionId = `configSection-${index + 1}`;
				$section.attr('id', sectionId);
			}
			const label = $section.attr('data-section-title') || String($section.find('.panel-title').text() ?? '').trim();
			if (label) {
				$select.append(`<option value="${sectionId}">${label}</option>`);
			}
		});

		$select.off('change').on('change', function () {
			const targetId = $(this).val();
			if (!targetId) {
				return;
			}
			const $target = $('#' + targetId);
			if ($target.length) {
				if ($target.is(':hidden')) {
					$('#clearConfigSearch').trigger('click');
				}
				foldSection($target, false);
				// Below the page header and the action bar, which cover the top.
				const actions = document.getElementById('configActions');
				const covered = (parseFloat(getComputedStyle(actions).top) || 0) + actions.offsetHeight + 12;
				$('html, body').animate({
					scrollTop: $target.offset().top - covered
				}, 250);
			}
		});
		// After the off() above, which would also remove the listener this adds.
		$select.mentat({ placeholder: placeholder, width: '100%' });
	}

	// Marks the searched words in the section titles and in the text of the settings.
	// An empty query only takes the old marks away.
	function markFoundText(query) {
		document.querySelectorAll('.config-found').forEach(function (mark) {
			const parent = mark.parentNode;
			mark.replaceWith(...mark.childNodes);
			parent.normalize();
		});
		if (!query) {
			return;
		}

		const words = new RegExp(query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');
		document.querySelectorAll('.config-section .panel-title, .config-section .form-group').forEach(function (area) {
			const walker = document.createTreeWalker(area, NodeFilter.SHOW_TEXT);
			const texts = [];
			while (walker.nextNode()) {
				// A list or a text box cannot show a mark.
				if (!walker.currentNode.parentElement.closest('select, textarea, script, style, .select2-container, .config-found')) {
					texts.push(walker.currentNode);
				}
			}
			texts.forEach(function (text) {
				const matches = [...text.data.matchAll(words)];
				// From the last match back, so the earlier positions stay right.
				matches.reverse().forEach(function (match) {
					const found = text.splitText(match.index);
					found.splitText(match[0].length);
					const mark = document.createElement('mark');
					mark.className = 'config-found';
					found.replaceWith(mark);
					mark.append(found);
				});
			});
		});
	}

	function bindConfigSearch() {
		const $searchInput = $('#configSearch');
		if (!$searchInput.length) {
			return;
		}

		const $clearBtn = $('#clearConfigSearch');
		const $feedback = $('#configSearchFeedback');
		const $noResults = $('#configSearchNoResults');
		const strings = {
			showing: "<?php echo _jsTranslate('Showing'); ?>",
			settings: "<?php echo _jsTranslate('matching settings'); ?>",
			noMatches: "<?php echo _jsTranslate('No settings match your search.'); ?>"
		};

		function debounce(func, wait) {
			let timeout;
			return function () {
				const context = this;
				const args = arguments;
				clearTimeout(timeout);
				timeout = setTimeout(function () {
					func.apply(context, args);
				}, wait);
			};
		}

		function runSearch() {
			const query = String($searchInput.val() ?? '').trim().toLowerCase();
			let matchCount = 0;
			markFoundText(query);

			if (!query) {
				$('.config-section').show();
				$('.config-section .form-group').removeClass('config-match');
				$feedback.hide().text('');
				$noResults.hide();
				$clearBtn.hide();
				return;
			}

			$('.config-section').each(function () {
				const $section = $(this);
				const title = ($section.data('section-title') || $section.find('.panel-title').text()).toLowerCase();
				let sectionMatches = false;
				let headingMatched = false;
				let sectionFieldMatches = 0;

				if (title.indexOf(query) !== -1) {
					sectionMatches = true;
					headingMatched = true;
				}

				$section.find('.form-group').each(function () {
					const $field = $(this);
					const labelText = $field.find('label').text();
					const helperText = $field.find('.help-block, small').text();
					const placeholderText = $field.find('input,select,textarea').map(function () {
						return $(this).attr('placeholder') || '';
					}).get().join(' ');
					const textBlob = (labelText + ' ' + helperText + ' ' + placeholderText + ' ' + $field.text()).toLowerCase();
					const fieldMatch = textBlob.indexOf(query) !== -1;
					$field.toggleClass('config-match', fieldMatch);
					if (fieldMatch) {
						sectionMatches = true;
						sectionFieldMatches++;
						matchCount++;
					}
				});

				if (headingMatched && sectionFieldMatches === 0) {
					matchCount++;
				}

				if (sectionMatches) {
					$section.show();
					toggleSection($section, false);
				} else {
					$section.hide();
				}
			});

			if (matchCount > 0) {
				$feedback.text(strings.showing + ' ' + matchCount + ' ' + strings.settings).show();
				$noResults.hide();
			} else {
				$feedback.hide();
				$noResults.text(strings.noMatches).show();
			}
			$clearBtn.show();
		}

		const runSearchDebounced = debounce(runSearch, 150);
		$searchInput.on('input', runSearchDebounced);
		$searchInput.on('search', runSearch); // handles native clear on some browsers

		$clearBtn.on('click', function () {
			$searchInput.val('');
			runSearch();
			$searchInput.focus();
		});
	}

	function validateNow() {
		if (deleteTemplate) {
			$('#deleteTemplate').val(deleteTemplate.join(','));
		}
		// The check skips fields that are out of sight, so a required field in a folded
		// section would be saved empty. Open every section for it, then fold the ones
		// without a mistake again.
		const $outOfSight = $('.config-section').filter('.is-collapsed, :hidden').show();
		const $folded = $outOfSight.filter('.is-collapsed');
		$folded.each(function () {
			foldSection($(this), false);
		});
		flag = deforayValidator.init({
			formId: 'editGlobalConfigForm'
		});
		$folded.each(function () {
			if (!$(this).find('.lt-invalid').length) {
				foldSection($(this), true);
			}
		});

		// submit() does not check the smallest and the largest number of days.
		const wrongNumber = document.querySelector('#editGlobalConfigForm input[type="number"]:invalid');
		if (flag && wrongNumber) {
			foldSection($(wrongNumber).closest('.config-section'), false);
			wrongNumber.reportValidity();
			return;
		}

		if (flag) {
			$.blockUI();
			<?= $isSts ? 'askAboutAllLabs();' : 'saveSettings();'; ?>

		}
	}

	function saveSettings() {
		document.getElementById('editGlobalConfigForm').submit();
	}

	// Writes under the label of each shared setting where its value goes, or comes from.
	function markSharedSettings() {
		const names = <?= _jsEscape($sharedNames); ?>;
		const note = <?= $isSts ? _jsEscape(_translate("Sent to all labs")) : _jsEscape(_translate("The STS can replace this value")); ?>;
		names.forEach(function (name) {
			$(settingLabel(name)).append($('<span class="config-shared"></span>').text(note));
		});
	}

	function settingLabel(name) {
		if (name === 'report_format') {
			return document.getElementById('testTypeTemplatesTitle');
		}
		const field = document.getElementsByName(name)[0];
		const group = field ? field.closest('.form-group') : null;
		return group ? group.querySelector('label') : null;
	}

	// The words of the page for a setting and its value, or what the server calls them.
	function settingName(change) {
		const label = settingLabel(change.name);
		if (!label) {
			return change.label;
		}
		const words = label.cloneNode(true);
		words.querySelectorAll('.config-shared, .mandatory').forEach(function (extra) {
			extra.remove();
		});
		words.querySelectorAll('br').forEach(function (line) {
			line.replaceWith(' ');
		});
		// Several tests have a setting with the same label, so the section goes first.
		const section = label.closest('.panel').querySelector('.panel-title');
		return [section, words].map(function (part) {
			return part ? part.textContent.replace(/\s+/g, ' ').trim() : '';
		}).filter(Boolean).join(' › ');
	}

	function settingValue(name, value) {
		const field = document.getElementsByName(name)[0];
		const option = field instanceof HTMLSelectElement
			? Array.from(field.options).find(function (item) { return item.value === value; })
			: null;
		if (value === '') {
			return <?= _jsEscape(_translate("(empty)")); ?>;
		}
		if (option) {
			return option.textContent.trim();
		}
		// The words of a radio button are the text after it.
		const radio = Array.from(document.getElementsByName(name)).find(function (item) {
			return item.type === 'radio' && item.value === value;
		});
		return radio && radio.nextSibling && radio.nextSibling.textContent.trim() || value;
	}

	// The server says which changes go to all labs. It checks the same again at the save.
	function askAboutAllLabs() {
		const data = new FormData(document.getElementById('editGlobalConfigForm'));
		data.set('previewSharedChanges', '1');
		$.ajax({
			url: 'global-config-helper.php',
			type: 'POST',
			data: data,
			processData: false,
			contentType: false,
			dataType: 'json'
		}).done(function (answer) {
			if (answer.refused) {
				$.unblockUI();
				alert(answer.refused);
			} else if (answer.changes.length === 0) {
				saveSettings();
			} else {
				$.unblockUI();
				$('#confirmedChanges').val(answer.changesId);
				showAllLabsDialog(answer.changes);
			}
		}).fail(function () {
			$.unblockUI();
			alert(<?= _jsEscape(_translate("Could not check the changes. Nothing was saved. Please try again.")); ?>);
		});
	}

	function showAllLabsDialog(changes) {
		const $rows = $('#allLabsChanges').empty();
		changes.forEach(function (change) {
			$('<tr></tr>').append(
				$('<td></td>').text(settingName(change)),
				$('<td></td>').text(settingValue(change.name, change.old)),
				$('<td></td>').text(settingValue(change.name, change.new))
			).appendTo($rows);
		});
		$('#allLabsText').val('');
		$('#allLabsSave').prop('disabled', true);
		document.getElementById('allLabsDialog').showModal();
		$('#allLabsText').trigger('focus');
	}

	function bindAllLabsDialog() {
		const dialog = document.getElementById('allLabsDialog');
		const isTyped = function () {
			return $('#allLabsText').val().trim() === <?= _jsEscape(GlobalConfigFormService::CONFIRMATION); ?>;
		};
		$('#allLabsText').on('input', function () {
			$('#allLabsSave').prop('disabled', !isTyped());
		});
		// Cancel and Escape only close the box. What the user entered stays on the page.
		$('#allLabsCancel').on('click', function () {
			dialog.close();
		});
		$('#allLabsForm').on('submit', function (event) {
			event.preventDefault();
			if (!isTyped()) {
				return;
			}
			$('#confirmAllLabs').val($('#allLabsText').val().trim());
			dialog.close();
			$.blockUI();
			saveSettings();
		});
	}

	function clearImage(img) {
		clearImagePicker(".logo");
		$("#clearImage").addClass("hide");
		$("#removedLogoImage").val(img);
	}

	function getNewImage(img) {
		$("#clearImage").addClass("hide");
		$("#removedLogoImage").val(img);
	}

	function showBarcodeFormatMessage(barcodeVal) {
		$contentMsg = "";
		if (barcodeVal == "zebra-printer") {
			$('.barcodeFormat').show();

			$.post("/global-config/get-js-file-content.php", {
				formatType: barcodeVal
			},
				function (data) {
					$('.contentDiv').html('<label for="contentFormat" class="col-lg-4 control-label"> <?= _translate("Zebra Label Format", true); ?> <span class="mandatory">*</span> </label><div class="col-lg-8"><textarea class="form-control isRequired" placeholder="<?= _jsTranslate("Content for the Zebra format"); ?>" id="contentFormat" name="contentFormat" style="width:100%;min-height:80px;max-height:100px;">' + data + '</textarea></div>');
				});
		} else if (barcodeVal == "dymo-labelwriter-450") {
			$('.barcodeFormat').show();

			$.post("/global-config/get-js-file-content.php", {
				formatType: barcodeVal
			},
				function (data) {
					$('.contentDiv').html('<label for="contentFormat" class="col-lg-4 control-label"> <?= _translate("DYMO Label Format", true); ?> <span class="mandatory">*</span> </label><div class="col-lg-8"><textarea class="form-control isRequired" placeholder="<?= _jsTranslate("Content for the Dymo format"); ?>" id="contentFormat" name="contentFormat" style="width:100%;min-height:80px;max-height:100px;">' + data + '</textarea></div>');
				});
		} else {
			$('.barcodeFormat').hide();
		}

	}


	$("input:radio[name=sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#auto-sample-eg').show();
			$('.autoSample').hide();
			if (this.value == 'MMYY') {
				$('#auto-sample-code-MMYY').show();
			} else {
				$('#auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.autoSample').hide();
			$('#auto-sample-eg').show();
			$('#auto-sample-code').show();
			$('.boxWidth').removeClass('isRequired').attr('disabled', true).val('');
		} else if (this.value == 'auto2') {
			$('.autoSample').hide();
			$('#auto-sample-eg').show();
			$('#auto-sample-code2').show();
			keepPrefixBox('');
		} else {
			$('#auto-sample-eg').hide();
			keepPrefixBox('');
		}
	});

	$("input:radio[name=eid_sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#eid_auto-sample-eg').show();
			$('.eid_autoSample').hide();
			if (this.value == 'MMYY') {
				$('#eid_auto-sample-code-MMYY').show();
			} else {
				$('#eid_auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.eid_autoSample').hide();
			$('#eid_auto-sample-eg').show();
			$('#eid_auto-sample-code').show();
			$('.eid_boxWidth').removeClass('isRequired').attr('disabled', true).val('');
		} else if (this.value == 'auto2') {
			$('.eid_autoSample').hide();
			$('#eid_auto-sample-eg').show();
			$('#eid_auto-sample-code2').show();
			keepPrefixBox('eid_');
		} else {
			$('#eid_auto-sample-eg').hide();
			keepPrefixBox('eid_');
		}
	});

	$("input:radio[name=covid19_sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#covid19_auto-sample-eg').show();
			$('.covid19_autoSample').hide();
			if (this.value == 'MMYY') {
				$('#covid19_auto-sample-code-MMYY').show();
			} else {
				$('#covid19_auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.covid19_autoSample').hide();
			$('#covid19_auto-sample-eg').show();
			$('#covid19_auto-sample-code').show();
			$('.covid19_boxWidth').removeClass('isRequired').attr('disabled', true).val('');
		} else if (this.value == 'auto2') {
			$('.covid19_autoSample').hide();
			$('#covid19_auto-sample-eg').show();
			$('#covid19_auto-sample-code2').show();
			keepPrefixBox('covid19_');
		} else {
			$('#covid19_auto-sample-eg').hide();
			keepPrefixBox('covid19_');
		}
	});

	$("input:radio[name=hepatitis_sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#hepatitis_auto-sample-eg').show();
			$('.hepatitis_autoSample').hide();
			if (this.value == 'MMYY') {
				$('#hepatitis_auto-sample-code-MMYY').show();
			} else {
				$('#hepatitis_auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.hepatitis_autoSample').hide();
			$('#hepatitis_auto-sample-eg').show();
			$('#hepatitis_auto-sample-code').show();
			$('.hepatitis_boxWidth').removeClass('isRequired').attr('disabled', true).val('');
		} else if (this.value == 'auto2') {
			$('.hepatitis_autoSample').hide();
			$('#hepatitis_auto-sample-eg').show();
			$('#hepatitis_auto-sample-code2').show();
			keepPrefixBox('hepatitis_');
		} else {
			$('#hepatitis_auto-sample-eg').hide();
			keepPrefixBox('hepatitis_');
		}
	});

	$("input:radio[name=tb_sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#tb_auto-sample-eg').show();
			$('.tb_autoSample').hide();
			if (this.value == 'MMYY') {
				$('#tb_auto-sample-code-MMYY').show();
			} else {
				$('#tb_auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.tb_autoSample').hide();
			$('#tb_auto-sample-eg').show();
			$('#tb_auto-sample-code').show();
			$('.tb_boxWidth').removeClass('isRequired').attr('disabled', true).val('');
		} else if (this.value == 'auto2') {
			$('.tb_autoSample').hide();
			$('#tb_auto-sample-eg').show();
			$('#tb_auto-sample-code2').show();
			keepPrefixBox('tb_');
		} else {
			$('#tb_auto-sample-eg').hide();
			keepPrefixBox('tb_');
		}
	});

	$("input:radio[name=cd4_sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#cd4_auto-sample-eg').show();
			$('.cd4_autoSample').hide();
			if (this.value == 'MMYY') {
				$('#cd4_auto-sample-code-MMYY').show();
			} else {
				$('#cd4_auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.cd4_autoSample').hide();
			$('#cd4_auto-sample-eg').show();
			$('#cd4_auto-sample-code').show();
			$('.cd4_boxWidth').removeClass('isRequired').attr('disabled', true).val('');
		} else if (this.value == 'auto2') {
			$('.cd4_autoSample').hide();
			$('#cd4_auto-sample-eg').show();
			$('#cd4_auto-sample-code2').show();
			keepPrefixBox('cd4_');
		} else {
			$('#cd4_auto-sample-eg').hide();
			keepPrefixBox('cd4_');
		}
	});

	$("input:radio[name=training_mode]").click(function () {
		if (this.value == 'yes') {
			$('#training_mode_text').show();
		} else {
			$('#training_mode_text').hide();
		}
	});
	$("input:radio[name=generic_sample_code]").click(function () {
		if (this.value == 'MMYY' || this.value == 'YY') {
			$('#generic_auto-sample-eg').show();
			$('.generic_autoSample').hide();
			if (this.value == 'MMYY') {
				$('#generic_auto-sample-code-MMYY').show();
			} else {
				$('#generic_auto-sample-code-YY').show();
			}
		} else if (this.value == 'auto') {
			$('.generic_autoSample').hide();
			$('#generic_auto-sample-eg').show();
			$('#generic_auto-sample-code').show();
		} else if (this.value == 'auto2') {
			$('.generic_autoSample').hide();
			$('#generic_auto-sample-eg').show();
			$('#generic_auto-sample-code2').show();
		} else {
			$('#generic_auto-sample-eg').hide();
		}
	});

	function makeReadonly(id1, id2) {
		$("#" + id1).val('');
		$("#" + id1).attr("disabled", 'disabled').removeClass('isRequired');
		$("#" + id2).attr("disabled", false).addClass('isRequired');
	}

	// Auto 2, Numeric and Alpha Numeric have no box of their own, but their Sample IDs
	// start with the prefix too. It stays in the MMYY box, where the admin can change it.
	function keepPrefixBox(test) {
		var yy = $("#" + test + "prefixYY");
		var mmyy = $("#" + test + "prefixMMYY");
		var open = yy.prop("disabled") ? mmyy : yy;
		var prefix = open.val();
		// Both boxes closed, or one that a click on YY or MMYY emptied and nobody filled
		// in: the admin did not choose this, so the stored prefix comes back.
		if (open.prop("disabled") || (prefix === '' && open.hasClass('isRequired'))) {
			prefix = mmyy.attr("data-stored-prefix");
		}
		yy.val('').attr("disabled", true).removeClass('isRequired');
		mmyy.val(prefix).attr("disabled", false).removeClass('isRequired');
	}

	function showExportFormat() {
		var formName = $("#vl_form").val();
		if (formName == 3) {

		} else {

		}
	}

	function validateLessThanDays(spanId, days, error) {
		var inputElement = event.target;
		var value = inputElement.value;
		var errorElement = document.getElementById(spanId);

		if (value < days) {
			errorElement.textContent = error;
			inputElement.value = ""; // Clear the input field
		} else {
			errorElement.textContent = "";
		}
	}

	let testTypeFileCounter = <?php echo ($facilityReportFormat !== []) ? count($facilityReportFormat) : 1; ?>;

	// Get all available test type options
	function getAvailableTestTypes() {
		availableOptions = [];
		<?php if (isset(SYSTEM_CONFIG['modules']['vl']) && SYSTEM_CONFIG['modules']['vl'] === true) { ?>
			availableOptions.push({
				value: 'vl',
				text: '<?php echo _translate("Viral Load", true); ?>'
			});
		<?php } ?>

		<?php if (isset(SYSTEM_CONFIG['modules']['eid']) && SYSTEM_CONFIG['modules']['eid'] === true) { ?>
			availableOptions.push({
				value: 'eid',
				text: '<?php echo _translate("Early Infant Diagnosis", true); ?>'
			});
		<?php } ?>

		<?php if (isset(SYSTEM_CONFIG['modules']['covid19']) && SYSTEM_CONFIG['modules']['covid19'] === true) { ?>
			availableOptions.push({
				value: 'covid19',
				text: '<?php echo _translate("Covid-19", true); ?>'
			});
		<?php } ?>

		<?php if (isset(SYSTEM_CONFIG['modules']['hepatitis']) && SYSTEM_CONFIG['modules']['hepatitis'] === true) { ?>
			availableOptions.push({
				value: 'hepatitis',
				text: '<?php echo _translate("Hepatitis", true); ?>'
			});
		<?php } ?>

		<?php if (isset(SYSTEM_CONFIG['modules']['tb']) && SYSTEM_CONFIG['modules']['tb'] === true) { ?>
			availableOptions.push({
				value: 'tb',
				text: '<?php echo _translate("TB", true); ?>'
			});
		<?php } ?>

		<?php if (isset(SYSTEM_CONFIG['modules']['cd4']) && SYSTEM_CONFIG['modules']['cd4'] === true) { ?>
			availableOptions.push({
				value: 'cd4',
				text: '<?php echo _translate("CD4", true); ?>'
			});
		<?php } ?>

		<?php if (isset(SYSTEM_CONFIG['modules']['generic-tests']) && SYSTEM_CONFIG['modules']['generic-tests'] === true) { ?>
			availableOptions.push({
				value: 'generic-tests',
				text: '<?php echo _translate("Other Lab Tests", true); ?>'
			});
		<?php } ?>

		return availableOptions;
	}

	// Get currently selected test types
	function getSelectedTestTypes() {
		const selectedTypes = [];
		$('.testTypeFileSelect').each(function () {
			const value = $(this).val();
			if (value && value !== '') {
				selectedTypes.push(value);
			}
		});
		return selectedTypes;
	}

	// Get available options for new row (excluding already selected ones)
	function getAvailableOptionsForNewRow() {
		const allOptions = getAvailableTestTypes();
		const selectedTypes = getSelectedTestTypes();
		return allOptions.filter(option => !selectedTypes.includes(option.value));
	}

	// Check if we can add more rows
	function canAddMoreRows() {
		const availableOptions = getAvailableOptionsForNewRow();
		return availableOptions.length > 0;
	}

	// Update add button visibility
	function updateAddButtonVisibility() {
		$('.btn-primary[onclick="addTestTypeFileRow();"]').each(function () {
			if (canAddMoreRows()) {
				$(this).show();
			} else {
				$(this).hide();
			}
		});
	}

	// Update dropdown options for all rows
	function updateDropdownOptions() {
		$('.testTypeFileSelect').each(function () {
			const currentSelect = $(this);
			const currentValue = currentSelect.val();
			const selectedTypes = getSelectedTestTypes();

			// Clear and rebuild options
			currentSelect.empty();
			currentSelect.append('<option value=""><?php echo _translate("Select Test Type", true); ?></option>');

			const allOptions = getAvailableTestTypes();
			allOptions.forEach(option => {
				// Show option if it's not selected elsewhere OR if it's the current value of this select
				if (!selectedTypes.includes(option.value) || option.value === currentValue) {
					const selected = option.value === currentValue ? 'selected="selected"' : '';
					currentSelect.append(`<option value="${option.value}" ${selected}>${option.text}</option>`);
				}
			});
		});
	}

	// Function to add new test type file row
	function addTestTypeFileRow() {
		if (!canAddMoreRows()) {
			alert("<?php echo _translate('All available test types have been selected', true); ?>");
			return;
		}

		testTypeFileCounter++;
		let rowString = `<tr>
		<td>
			<select class="form-control readPage testTypeFileSelect" name="reportFormat[test_type][]" id="testTypeFile${testTypeFileCounter}" onchange="handleTestTypeChange()">
				<option value=""><?php echo _translate("Select Test Type", true); ?></option>
			</select>
		</td>
		<td>
			<input type="file" class="readPage form-control" name="reportFormat[report_template][]" id="reportTemplate${testTypeFileCounter}" accept=".pdf" title="<?php echo _jsTranslate('Upload a PDF file', true); ?>">
		</td>
		<td>
			<input type="text" class="readPage form-control" name="reportFormat[header_margin][]" id="headerMargin${testTypeFileCounter}" placeholder="<?php echo _jsTranslate('Top margin'); ?>" title="<?php echo _jsTranslate('Enter the header margin', true); ?>">
		</td>
		<td style="vertical-align:middle;text-align: center;">
			<a class="btn btn-xs readPage btn-primary" href="javascript:void(0);" onclick="addTestTypeFileRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;
			<a class="btn btn-xs readPage btn-default" href="javascript:void(0);" onclick="removeTestTypeFileRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>
		</td>
	</tr>`;

		$("#testTypeFileDetails").append(rowString);
		updateDropdownOptions();
		updateAddButtonVisibility();
	}

	// Function to remove test type file row
	function removeTestTypeFileRow(el) {
		let rowCount = document.getElementById("testTypeFileDetails").rows.length;
		if (rowCount > 1) {
			$(el).fadeOut("slow", function () {
				$(el).remove();
				updateDropdownOptions();
				updateAddButtonVisibility();
			});
		} else {
			alert("<?php echo _translate('At least one row is required', true); ?>");
		}
	}

	// Handle test type selection change
	function handleTestTypeChange() {
		updateDropdownOptions();
		updateAddButtonVisibility();
	}

	function removeReport(row) {
		$('.newFile' + row).show();
		$('.oldFile' + row).hide();
	}

	function deleteReport(row) {
		if (confirm("Are you sure want to remove the template? once deleted can't be undone!")) {
			deleteTemplate.push($('#testTypeFile' + row).val());
		}
	}
</script>
<?php require_once APPLICATION_PATH . '/footer.php'; ?>