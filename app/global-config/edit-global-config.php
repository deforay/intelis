<?php

use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\GlobalConfigFormService;
use App\Services\STS\LabConnectService;
use App\Services\TbService;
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

// One setting: its name with the explanation under it, and the field on the right.
$showSetting = static function (string $field, string $label, string $help, callable $control, bool $isRequired = false): void { ?>
	<div class="form-group config-row">
		<div class="config-about">
			<label <?= $field === '' ? '' : "for=\"$field\""; ?>><?= $label; ?><?php
				if ($isRequired) { ?> <span class="mandatory">*</span><?php } ?></label>
			<?php if ($help !== '') { ?>
				<p class="help-block" <?= $field === '' ? '' : "id=\"{$field}_help\""; ?>><?= $help; ?></p>
			<?php } ?>
		</div>
		<div class="config-control"><?php $control(); ?></div>
	</div>
<?php };
// A switch sends the saved value as it is until someone uses it. So a save does not change a
// setting that was never saved, and sends nothing to the labs that nobody chose.
$showYesNo = static function (string $setting, string $label, string $help = '', string $field = '', string $default = '') use ($arr, $showSetting): void {
	$field = $field === '' ? $setting : $field;
	$showSetting($field, $label, $help, static function () use ($setting, $field, $help, $default, $arr): void {
		$isOn = GlobalConfigFormService::isOn($setting, $arr[$setting] ?? $default); ?>
		<input type="hidden" name="<?= $field; ?>" value="<?= _escapeRequestValue(GlobalConfigFormService::switchValue($setting, $arr[$setting] ?? null)); ?>" />
		<input type="checkbox" role="switch" class="config-switch readPage" id="<?= $field; ?>"
			<?= $help === '' ? '' : "aria-describedby=\"{$field}_help\""; ?> <?= $isOn ? 'checked' : ''; ?> />
		<span class="config-switch-text" aria-hidden="true"><?= $isOn ? _translate("Yes") : _translate("No"); ?></span>
	<?php });
};
// A number, with its unit after it.
$showNumber = static function (string $setting, string $label, string $help, string $unit = '', string $class = '', string $attributes = '', string $default = '') use ($arr, $showSetting): void {
	$showSetting($setting, $label, $help, static function () use ($setting, $label, $unit, $class, $attributes, $default, $arr): void { ?>
		<input type="text" inputmode="numeric" id="<?= $setting; ?>" name="<?= $setting; ?>"
			class="form-control readPage config-short <?= $class; ?>" title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>"
			aria-describedby="<?= $setting; ?>_help" value="<?= _escapeRequestValue($arr[$setting] ?? $default); ?>" <?= $attributes; ?> />
		<?php if ($unit !== '') { ?><span class="config-unit"><?= $unit; ?></span><?php } ?>
		<span id="<?= $setting; ?>_error" class="text-danger"></span>
	<?php }, str_contains($class, 'isRequired'));
};
$showDays = static function (string $setting, string $label, string $help) use ($arr, $showSetting): void {
	$showSetting($setting, $label, $help, static function () use ($setting, $label, $arr): void { ?>
		<input type="number" id="<?= $setting; ?>" name="<?= $setting; ?>"
			class="form-control readPage config-short isRequired" title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>"
			min="<?= GlobalConfigFormService::DAYS[$setting]; ?>" max="<?= GlobalConfigFormService::MOST_DAYS; ?>" step="1"
			aria-describedby="<?= $setting; ?>_help" value="<?= _escapeRequestValue($arr[$setting] ?? ''); ?>" />
		<span class="config-unit"><?= _translate("days"); ?></span>
	<?php }, true);
};
$showText = static function (string $setting, string $label, string $help = '', string $placeholder = '', string $class = '') use ($arr, $showSetting): void {
	$showSetting($setting, $label, $help, static function () use ($setting, $label, $placeholder, $class, $arr): void { ?>
		<input type="text" id="<?= $setting; ?>" name="<?= $setting; ?>" class="form-control readPage <?= $class; ?>"
			placeholder="<?= htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8'); ?>" title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>"
			value="<?= _escapeRequestValue($arr[$setting] ?? ''); ?>" />
	<?php });
};
$showLongText = static function (string $setting, string $label, string $help) use ($arr, $showSetting): void {
	$showSetting($setting, $label, $help, static function () use ($setting, $label, $arr): void { ?>
		<textarea id="<?= $setting; ?>" name="<?= $setting; ?>" class="form-control readPage" rows="3"
			title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>"><?= _escapeRequestValue($arr[$setting] ?? ''); ?></textarea>
	<?php });
};
/** @param array<string, string> $options value => what the page calls it */
$showChoice = static function (string $setting, string $label, string $help, array $options, string $class = '', string $attributes = '') use ($arr, $showSetting): void {
	$showSetting($setting, $label, $help, static function () use ($setting, $label, $options, $class, $attributes, $arr): void { ?>
		<select id="<?= $setting; ?>" name="<?= $setting; ?>" class="form-control readPage <?= $class; ?>"
			title="<?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?>" <?= $attributes; ?>>
			<?php foreach ($options as $value => $text) { ?>
				<option value="<?= _escapeRequestValue($value); ?>" <?= (string) $value === (string) ($arr[$setting] ?? '') ? 'selected' : ''; ?>><?= $text; ?></option>
			<?php } ?>
		</select>
	<?php }, str_contains($class, 'isRequired'));
};
// A key is never sent to the browser, and no field saves it.
$showKey = static function (string $label, ?string $text, string $help = '') use ($showSetting): void {
	$showSetting('', $label, $help, static function () use ($text): void { ?>
		<p class="form-control-static config-key">
			<?php if ($text === null) {
				echo _translate("No key yet");
			} else { ?>
				<em class="fa-solid fa-circle-check" aria-hidden="true"></em>
				<?= _translate("Key saved"); ?> <span class="config-unit"><?= htmlspecialchars($text); ?></span>
			<?php } ?>
		</p>
	<?php });
};
// The Smart Connect key. Only its end is shown. A lab gets it from its STS, and any other server can
// add or replace it. The field is empty until then, and an empty field changes nothing.
$showSmartConnectKey = static function (?string $key) use ($general, $showSetting): void {
	$shown = GlobalConfigFormService::maskedKey($key);
	$isLab = $general->isLISInstance();
	$help = $isLab
		? _translate("The key comes from the STS with a sync.")
		: _translate("From the administrator of the dashboard (Smart Connect).");
	$showSetting('', _translate("National Dashboard Key"), $help, static function () use ($shown, $isLab): void { ?>
		<p class="form-control-static config-key">
			<?php if ($shown === '') {
				echo _translate("No key yet");
			} else { ?>
				<em class="fa-solid fa-circle-check" aria-hidden="true"></em>
				<?= _translate("Key saved"); ?> <span class="config-unit"><?= htmlspecialchars($shown); ?></span>
			<?php } ?>
			<?php if (!$isLab) { ?>
				<button type="button" class="btn btn-default btn-sm hideFooter" id="changeSmartConnectKey"
					aria-expanded="false" aria-controls="newSmartConnectKeyBox"><?= $shown === ''
						? _translate("Add Key") : _translate("Replace Key"); ?></button>
			<?php } ?>
		</p>
		<?php if (!$isLab) { ?>
			<div id="newSmartConnectKeyBox" hidden>
				<input type="text" id="newSmartConnectKey" name="newSmartConnectKey" class="form-control readPage"
					maxlength="255" autocomplete="off" autocapitalize="off" spellcheck="false"
					aria-label="<?= _htmlTranslate("New National Dashboard Key"); ?>" aria-describedby="smartConnectKeyResult"
					placeholder="<?= _htmlTranslate("Paste the new key"); ?>" />
				<p class="help-block" id="smartConnectKeyResult" aria-live="polite"></p>
			</div>
		<?php } ?>
	<?php });
};
// Whether this server sends data to the National Dashboard. The URL turns this on, so there is no
// switch.
$showDashboardConnection = static function () use ($db, $arr, $showSetting): void {
	$hasUrl = trim((string) ($arr['vldashboard_url'] ?? '')) !== '';
	$hasToken = !empty($db->getValue('s_vlsm_instance', 'sc_api_token'));
	$help = match (true) {
		!$hasUrl => _translate("Enter the URL to turn this on."),
		$hasToken => _translate("Remove the URL to turn this off."),
		default => _translate("InteLIS tries again at each sync."),
	};
	$showSetting('', _translate("National Dashboard Connection"), $help, static function () use ($hasUrl, $hasToken): void { ?>
		<p class="form-control-static config-key" id="dashboardConnection">
			<?php if ($hasUrl && $hasToken) { ?>
				<em class="fa-solid fa-circle-check" aria-hidden="true"></em>
				<?= _translate("Connected"); ?>
			<?php } else {
				echo $hasUrl ? _translate("Not connected yet") : _translate("Off");
			} ?>
		</p>
	<?php });
};
// Whether this lab can sync, and what to do when it cannot. No part of its token is shown.
$showStsConnection = static function () use ($general, $showSetting): void {
	$lab = ContainerRegistry::get(LabConnectService::class)->connectedLab();
	$help = $lab === null
		? _translate("Ask your STS admin for a setup key, then run: sudo intelis sts-setup")
		: '';
	$showSetting('', _translate("STS Connection"), $help, static function () use ($general, $lab): void {
		$lastSync = $general->getLastSTSSyncDateTime(); ?>
		<p class="form-control-static config-key" id="stsConnection">
			<?php if ($lab === null) { ?>
				<em class="fa-solid fa-triangle-exclamation config-problem" aria-hidden="true"></em>
				<?= _translate("Not connected"); ?>
			<?php } else { ?>
				<em class="fa-solid fa-circle-check" aria-hidden="true"></em>
				<?= _translate("Connected"); ?>
			<?php } ?>
			<span class="config-unit"><?= $lastSync === null
				? _translate("No sync yet")
				: sprintf(_translate("Last sync: %s"), htmlspecialchars((string) $lastSync)); ?></span>
		</p>
	<?php });
};
// How a test builds its Sample IDs. $code is the prefix of a test that has none saved, and
// $labCode is what this lab adds before the number.
$showSampleId = static function (string $prefix, ?string $code, string $labCode = '') use ($arr, $savedConfig, $showSetting): void {
	$setting = "{$prefix}sample_code";
	$showSetting($setting, _translate("Sample ID Format"), _translate("For new samples. Existing samples keep their Sample ID."), static function () use ($prefix, $code, $labCode, $setting, $arr, $savedConfig): void {
		$isPng = (int) ($arr['vl_form'] ?? 0) === COUNTRY\PNG;
		$format = (string) ($arr[$setting] ?? '');
		$formats = [
			'YY' => _translate("Year"),
			'MMYY' => _translate("Month and year"),
			'auto' => _translate("Province code and date"),
			'auto2' => _translate("Year and province code"),
			'numeric' => _translate("Numeric"),
			'alphanumeric' => _translate("Alpha Numeric"),
		];
		if (!$isPng && $format !== 'auto2') {
			unset($formats['auto2']);
		} ?>
		<div class="config-sample-id">
			<div>
				<select id="<?= $setting; ?>" name="<?= $setting; ?>" class="form-control readPage isRequired config-sample-format"
					data-lab-code="<?= _escapeRequestValue($labCode); ?>"
					title="<?= _htmlTranslate("Sample ID Format"); ?>">
					<?php if (!isset($formats[$format])) { ?>
						<option value=""><?= _translate("-- Select --"); ?></option>
					<?php }
					foreach ($formats as $value => $text) { ?>
						<option value="<?= _escapeRequestValue($value); ?>" <?= $value === $format ? 'selected' : ''; ?>><?= $text; ?></option>
					<?php } ?>
				</select>
			</div>
			<?php if ($code !== null) { ?>
				<div class="config-sample-prefix">
					<label for="<?= $prefix; ?>sample_code_prefix"><?= _translate("Prefix"); ?></label>
					<input type="text" id="<?= $prefix; ?>sample_code_prefix" name="<?= $prefix; ?>sample_code_prefix"
						class="form-control readPage" title="<?= _htmlTranslate('Enter Prefix'); ?>"
						value="<?= _escapeRequestValue($savedConfig["{$prefix}sample_code_prefix"] ?? $code); ?>" />
				</div>
			<?php } ?>
		</div>
		<?php if ($code !== null) { ?>
			<p class="config-example"><?= _translate("Example"); ?>: <code></code> <span></span></p>
		<?php }
	}, true);
};

/** @var GlobalConfigFormService $formRules */
$formRules = ContainerRegistry::get(GlobalConfigFormService::class);
$isSts = $general->isSTSInstance();
$isLis = $general->isLISInstance();
$sharedNames = $isSts || $isLis ? array_keys($formRules->sharedSettings()) : [];
if ($formRules->isSmartConnectKeySent()) {
	$sharedNames[] = 'smart_connect_enrollment_key';
}

// Only this form prints a code on these reports.
$qrCodeOnReports = (int) ($arr['vl_form'] ?? 0) === COUNTRY\RWANDA;

?>
<style>
	.select2-selection__choice {
		color: #000000 !important;
	}


	/* The layout hides what overflows this wrapper, which also stops the action bar
	   below from staying in view. "clip" hides the same without that effect. */
	.wrapper {
		overflow: clip;
	}

	.config-shared {
		display: inline-block;
		padding: 1px 8px;
		border-radius: 10px;
		background: #fdf3e3;
		color: #8a4b00;
		font-size: 12px;
		font-weight: 600;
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

	.config-search {
		position: relative;
		flex: 0 1 380px;
	}

	.config-search-icon {
		position: absolute;
		top: 50%;
		left: 14px;
		transform: translateY(-50%);
		color: #72777c;
		pointer-events: none;
	}

	.config-modern .config-search input {
		width: 100%;
		height: 36px;
	}

	.config-modern .config-search input {
		padding-left: 40px;
		padding-right: 40px;
	}

	/* The page has its own button to clear the search. */
	.config-search input::-webkit-search-cancel-button {
		display: none;
	}

	.config-clear-search {
		position: absolute;
		top: 3px;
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

	.config-search-result {
		font-size: 13px;
		color: #72777c;
	}

	.config-shared-filter {
		margin: 0;
		font-weight: 400;
		cursor: pointer;
	}

	.config-shared-filter input {
		margin: 0 4px 0 0;
		vertical-align: -2px;
	}

	/* Under the page header, which stays in place. The script below measures it. */
	.config-sticky-actions {
		position: sticky;
		top: 50px;
		z-index: 15;
		display: flex;
		align-items: center;
		flex-wrap: wrap;
		gap: 10px 16px;
		margin: -15px -20px 20px;
		padding: 12px 20px;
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

	/* The list of sections stays in view beside the settings. */
	.config-layout {
		display: grid;
		grid-template-columns: 210px minmax(0, 1fr);
		gap: 24px;
		align-items: start;
	}

	/* Bootstrap adds these two, and each would take a place in the grid. */
	.config-layout::before,
	.config-layout::after {
		display: none;
	}

	.config-nav {
		position: sticky;
		top: calc(var(--config-top, 110px) + 12px);
		max-height: calc(100vh - var(--config-top, 110px) - 24px);
		overflow-y: auto;
		scrollbar-width: thin;
	}

	/* A click in the list moves the focus here, which the scroll already shows. */
	.config-section:focus {
		outline: none;
	}

	.config-nav h2 {
		margin: 8px 0 4px;
		padding: 0 12px;
		font-size: 12px;
		font-weight: 600;
		color: #72777c;
	}

	.config-nav ul {
		margin: 0 0 18px;
		padding: 0;
		list-style: none;
	}

	.config-nav a {
		display: block;
		padding: 7px 12px;
		border-left: 3px solid #e4e9ee;
		color: #444;
	}

	.config-nav a:hover,
	.config-nav a:focus-visible {
		background: #f4f7f9;
		color: #23527c;
	}

	.config-nav a[aria-current] {
		border-left-color: #3c8dbc;
		background: #eaf1f6;
		color: #23527c;
		font-weight: 600;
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
	}

	.config-modern .panel-title {
		font-size: 15px;
		font-weight: 600;
		color: #333;
	}

	.config-modern .panel-body {
		padding: 0;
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

	.config-part-title {
		margin: 25px 0 12px;
		font-size: 18px;
		font-weight: 600;
		color: #333;
	}

	.config-part:first-child .config-part-title {
		margin-top: 5px;
	}

	.config-group h4 {
		margin: 0;
		padding: 9px 20px;
		background: #f9fafb;
		border-top: 1px solid #edf1f4;
		font-size: 13px;
		font-weight: 600;
		color: #66727e;
	}

	.config-group:first-child h4 {
		border-top: 0;
	}

	.config-wide h4 {
		margin: 0 0 12px;
		font-size: 14px;
		font-weight: 600;
		color: #2f3b47;
	}

	/* One setting in each row: what it is on the left, its field on the right. */
	.config-modern .config-row {
		display: grid;
		grid-template-columns: minmax(0, 1fr) minmax(0, 400px);
		gap: 6px 40px;
		align-items: center;
		margin: 0;
		padding: 14px 20px;
		border-top: 1px solid #edf1f4;
	}

	.config-row::before,
	.config-row::after {
		content: none !important;
	}

	.config-modern .panel-body>.config-row:first-child {
		border-top: 0;
	}

	.config-about label {
		margin: 0;
		font-weight: 600;
		color: #2f3b47;
	}

	.config-modern .config-about .help-block {
		max-width: 560px;
		margin: 2px 0 0;
		font-size: 13px;
		color: #66727e;
	}

	.config-modern .config-short {
		display: inline-block;
		width: 100px;
	}

	.config-unit {
		margin-left: 6px;
		color: #66727e;
	}

	.config-control .text-danger {
		display: block;
	}

	.config-sample-id {
		display: grid;
		grid-template-columns: minmax(0, 1fr) auto;
		gap: 12px;
	}

	.config-sample-prefix {
		display: flex;
		align-items: center;
		gap: 8px;
	}

	.config-sample-prefix label {
		margin: 0;
		font-weight: 400;
		color: #66727e;
	}

	.config-sample-prefix input {
		width: 90px;
	}

	.config-example {
		margin: 8px 0 0;
		font-size: 13px;
		color: #66727e;
	}

	.config-example code {
		padding: 2px 7px;
		background: #f1f4f7;
		color: #2f3b47;
	}

	.config-switch {
		appearance: none;
		position: relative;
		width: 40px;
		height: 22px;
		margin: 0 8px 0 0 !important;
		border-radius: 11px;
		background: #8b97a2;
		vertical-align: middle;
		cursor: pointer;
		transition: background 0.15s;
	}

	.config-switch::after {
		content: "";
		position: absolute;
		top: 3px;
		left: 3px;
		width: 16px;
		height: 16px;
		border-radius: 50%;
		background: #fff;
		transition: left 0.15s;
	}

	.config-switch:checked {
		background: #367fa9;
	}

	.config-switch:checked::after {
		left: 21px;
	}

	.config-switch:focus-visible {
		outline: 2px solid #23527c;
		outline-offset: 2px;
	}

	.config-switch:disabled {
		opacity: 0.6;
		cursor: not-allowed;
	}

	.config-key em {
		color: #00804a;
	}

	.config-key .config-problem {
		color: #c4320a;
	}

	#changeSmartConnectKey {
		margin-left: 10px;
	}

	#newSmartConnectKeyBox {
		margin-top: 8px;
	}

	.config-modern #smartConnectKeyResult.is-accepted,
	.config-modern #dashboardUrlResult.is-accepted {
		color: #00804a;
	}

	.config-modern #smartConnectKeyResult.is-refused,
	.config-modern #dashboardUrlResult.is-refused {
		color: #c4320a;
	}

	.config-off {
		display: none !important;
	}

	.config-wide {
		padding: 18px 20px 4px;
		border-top: 1px solid #edf1f4;
	}

	@media (max-width: 767px) {
		.config-modern .config-row {
			grid-template-columns: minmax(0, 1fr);
			padding: 14px 15px;
		}
	}

	.config-only-shared .config-not-shared {
		display: none !important;
	}

	.config-modern .panel-body .row+.row {
		margin-top: 10px;
	}

	.config-modern .help-block,
	.config-modern small {
		color: #7486a6;
	}

	@media (max-width: 1023px) {
		.config-layout {
			grid-template-columns: minmax(0, 1fr);
		}

		/* Above the settings, and it scrolls away with them. */
		.config-nav {
			position: static;
			max-height: none;
		}

		.config-nav ul {
			display: flex;
			flex-wrap: wrap;
			gap: 6px;
			margin-bottom: 10px;
			padding: 0 12px;
		}

		.config-nav a {
			padding: 5px 10px;
			border: 1px solid #d5dbe1;
			border-radius: 4px;
		}

		/* This list marks no section, because it is out of sight by then. */
		.config-nav a[aria-current] {
			border-color: #d5dbe1;
			background: none;
			color: #444;
			font-weight: 400;
		}
	}

	@media (max-width: 767px) {
		.config-modern {
			padding: 15px;
		}

		.config-sticky-actions {
			margin: -15px -15px 15px;
			padding: 10px 15px;
		}

		.config-search {
			flex: 1 1 100%;
		}

		.config-sticky-actions .btn {
			min-width: 0;
		}
	}
</style>
<script>
	// The page has a list of its own, so the main menu starts folded, as on the API dashboard.
	document.body.classList.add('sidebar-collapse');
</script>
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
				<div class="config-sticky-actions" id="configActions">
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
					<?php if ($sharedNames !== []) { ?>
						<label class="config-shared-filter">
							<input type="checkbox" id="onlySharedSettings" />
							<?= $isSts
								? _translate("Only settings sent to all labs")
								: _translate("Only settings that the STS can replace"); ?>
						</label>
					<?php } ?>
					<div class="config-search-result" aria-live="polite">
						<span id="configSearchFeedback" style="display:none;"></span>
						<span id="configSearchNoResults" class="text-danger"
							style="display:none;"><?php echo _translate("No settings match your search."); ?></span>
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
				<div class="box-body config-layout">
					<nav class="config-nav" id="configNav"
						aria-label="<?= _htmlTranslate("Jump to a section"); ?>"></nav>
					<!-- form start -->
					<form class="form-horizontal" method='post' name='editGlobalConfigForm' id='editGlobalConfigForm'
						enctype="multipart/form-data" autocomplete="off" action="global-config-helper.php">
						<div class="box-body">
							<div class="config-part">
								<h2 class="config-part-title"><?= _translate("General"); ?></h2>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?= _translate("Country and Language"); ?></h3>
									</div>
									<div class="panel-body">
										<?php
										$showChoice('vl_form', _translate("Country of Installation"), _translate("Decides which request forms everyone sees."), array_column($formResult, 'form_name', 'vlsm_country_id'), 'isRequired select2', 'onchange="showExportFormat();"');
										$showChoice('default_time_zone', _translate("Default Time Zone"), '', ['' => _translate("-- Select --")]
											+ array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()), 'isRequired select2', '');
										$showChoice('app_locale', _translate("System Locale"), _translate("The language of InteLIS for users who did not choose one."), $localeLists, 'isRequired', '');
										$showChoice('gui_date_format', _translate("Date Format"), '', [
											'd-M-Y' => date('d-M-Y') . ' - DD-MMM-YYYY',
											'd-m-Y' => date('d-m-Y') . ' - DD-MM-YYYY',
										], 'isRequired', '');
										$showText('support_email', _translate("Support Email"), _translate("You can enter multiple emails by separating them with commas"), 'manager1@example.com, manager2@example.com', '');
										$showText('default_phone_prefix', _translate("Default Phone Prefix"), '', _translate('e.g. +232, +91'), 'config-short');
										$showNumber('max_phone_length', _translate("Maximum Length of Phone Number"), _translate("Without the phone prefix."), '', 'forceNumeric isNumeric isRequired', '');
										?>
									</div>
								</div>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?= _translate("Users and Privacy"); ?></h3>
									</div>
									<div class="panel-body">
										<?php
										$showYesNo('display_encrypt_pii_option', _translate("Offer to Encrypt Patient Details"), _translate("Forms ask whether to encrypt the patient's name and ID. The question appears only if this server has a Patient Encryption Key."));
										if (!$general->isCloudLisNonAdmin()) {
											$keyId = GlobalConfigFormService::keyId($arr['key'] ?? null);
											$showKey(
												_translate("Patient Encryption Key"),
												$keyId === null ? null : sprintf(_translate('ID %s'), $keyId),
												match (true) {
													$keyId !== null => _translate("Servers with the same ID have the same key."),
													$isLis => _translate("The key comes from the STS with a sync."),
													default => '',
												}
											);
										}
										$showYesNo('edit_profile', _translate("Allow users to Edit Profile"), '');
										$showYesNo('track_page_usage', _translate("Track Page Usage"), _translate("InteLIS records which pages each user opens."), '', 'yes');
										$showYesNo('training_mode', _translate("Training Mode"), _translate("Shows a banner. Use it only on a practice server, without real patients."));
										$showText('training_mode_text', _translate("Training Mode Text"), _translate("The text of the banner."), _translate('Enter the training mode text'), '');
										?>
									</div>
								</div>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?= _translate("Samples and Results"); ?></h3>
									</div>
									<div class="panel-body">
										<?php
										$showYesNo('user_review_approve', _translate("Allow the Same User to Review and Approve"), _translate("One person may review and approve the same result."));
										$showYesNo('auto_approve_interface_results', _translate("Approve Interface Tool Results Automatically"), _translate("Results from the Interface Tool are approved without a person checking them."));
										$showNumber('sample_expiry_after_days', _translate("Sample Expiry Days"), _translate("If a sample has no result after this many days from collection, it expires. Enter 90 or more."), _translate("days"), 'forceNumeric isRequired', 'onblur="validateLessThanDays(\'sample_expiry_after_days_error\',90,\'' . _jsTranslate('Expiry days cannot be less than 90 days') . '\')"');
										$showNumber('sample_lock_after_days', _translate("Sample Lock Days"), _translate("After this many days without a change, an accepted or rejected sample cannot be edited. Enter 7 or more."), _translate("days"), 'forceNumeric isRequired', 'onblur="validateLessThanDays(\'sample_lock_after_days_error\',7,\'' . _jsTranslate('Lock days cannot be less than 7 days') . '\')"');
										$showYesNo('import_non_matching_sample', _translate("Import Results with Unknown Sample IDs"), _translate("The import also accepts results whose Sample ID is not in InteLIS."));
										?>
									</div>
								</div>
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?= _translate("Printing and Export"); ?></h3>
									</div>
									<div class="panel-body">
										<?php
										$showLongText('header', _translate("Header"), _translate("The heading printed on reports."));
										$showSetting('logo', _translate("Logo Image"), _translate("Use an image of 80 x 80 pixels."), static function () use ($arr): void { ?>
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
										<?php });
										$showChoice('patient_name_pdf', _translate("Patient Name Format"), _translate("On result PDFs."), [
											'flname' => _translate("First Name") . ' + ' . _translate("Last Name"),
											'fullname' => _translate("Full Name"),
											'hidename' => _translate("Hide Patient Name"),
										], '', '');
										$showYesNo('show_smiley', _translate("Show Emoticon/Smiley"), _translate("On result PDFs that support it."));
										$showChoice('batch_pdf_layout', _translate("Batch PDF Layout"), '', [
											'standard' => _translate("Standard"),
											'compact' => _translate("Compact"),
										], '', '');
										$showChoice('barcode_format', _translate("Barcode Format"), '', [
											'C39' => _translate("C39"),
											'C39+' => _translate("C39+"),
											'C128' => _translate("C128"),
											'QRCODE' => _translate("QRCODE"),
										], 'isRequired', '');
										$showChoice('bar_code_printing', _translate("Sample ID Barcode Label Printing"), _translate("The label printer. Choose Off if you do not print labels."), [
											'off' => _translate("Off"),
											'zebra-printer' => _translate("Zebra Printer"),
											'dymo-labelwriter-450' => _translate("Dymo LabelWriter 450"),
										], 'isRequired', 'onchange="showBarcodeFormatMessage(this.value);"');
										?>
										<div class="barcodeFormat">
											<div class="form-group config-row contentDiv"></div>
										</div>
										<?php
										$showText('default_csv_delimiter', _translate("CSV Delimiter"), _translate("Separates the values in exported CSV files."), '', 'config-short');
										$showText('default_csv_enclosure', _translate("CSV Enclosure"), _translate("The character before and after each value in exported CSV files."), '', 'config-short');
										?>
										<div class="config-wide">
											<div class="row testTypeFileSection">
												<div class="col-md-12">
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
								<div class="panel panel-default">
									<div class="panel-heading">
										<h3 class="panel-title"><?= _translate("Connections"); ?></h3>
									</div>
									<div class="panel-body">
										<div class="config-group">
											<h4><?= $isSts ? _translate("Sync with Labs") : _translate("Sync with the STS"); ?></h4>
											<?php
											if ($general->isLISInstance()) {
												$showStsConnection();
											}
											$showDays('data_sync_interval', _translate("Sync Requests of the Last (Days)"), _translate("Each sync looks for requests that changed in these days."));
											if (!$general->isCloudLisNonAdmin()) {
												$showYesNo('remote_commands_enabled', _translate("Labs Accept Commands from the STS"), '');
												$showYesNo('allow_remote_upgrade', _translate("Labs Accept Updates Started from the STS"), '');
											}
											?>
										</div>
										<?php if (!$general->isCloudLisNonAdmin()) { ?>
											<div class="config-group">
												<h4><?= _translate("API"); ?></h4>
												<?php
												if ($isSts) {
													$showYesNo('api_facility_scope_enforce', _translate("Limit API Users to Their Own Facilities"), _translate("The API refuses samples of facilities that are not mapped to the user."));
												}
												$showDays('api_token_renewal_days', _translate("Renew API Tokens After (Days)"), _translate("Enter 0 to never renew them."));
												$showYesNo('interface_api_enabled', _translate("Allow Interface Tool Connections"), '');
												?>
											</div>
										<?php } ?>
										<div class="config-group">
											<h4><?= _translate("Tablets"); ?></h4>
											<?php
											$showChoice('show_tablets_page', _translate("Show Tablets Page"), _translate("The page under Monitoring that lists the tablets."), [
												'auto' => _translate("Automatic: once a tablet has connected"),
												'yes' => _translate("Yes"),
												'no' => _translate("No"),
											], '', '');
											?>
										</div>
										<div class="config-group">
											<h4><?= _translate("Dashboard"); ?></h4>
											<?php
											$showDashboardConnection();
											$showText('vldashboard_url', _translate("National Dashboard URL"), '', 'https://dashboard.example.org', '');
											if (!$general->isCloudLisNonAdmin()) {
												$showSmartConnectKey($arr['smart_connect_enrollment_key'] ?? null);
											}
											?>
										</div>
									</div>
								</div>
							</div>
							<div class="config-part">
								<h2 class="config-part-title"><?= _translate("Tests"); ?></h2>
								<?php if (SYSTEM_CONFIG['modules']['vl']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("Viral Load Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('', 'VL');
											$showNumber('vl_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											if ($arr['vl_form'] == COUNTRY\CAMEROON && ($arr['vl_copy_request_save_and_next'] ?? '') != '') {
												$showYesNo('vl_copy_request_save_and_next', _translate("Copy Request On Save and Next Form"), _translate("The next form starts with the values of the request that was saved."));
											}
											$showNumber('viral_load_threshold_limit', _translate("Viral Load Threshold Limit"), _translate("A result at or above this value counts as high."), _translate("cp/mL"), 'forceNumeric isNumeric isRequired', '');
											$showYesNo('vl_auto_approve_api_results', _translate("VL Auto Approve API Results"), _translate("Results from the API are approved without a person checking them."));
											$showYesNo('vl_interpret_and_convert_results', _translate("Interpret and Convert VL Results"), _translate("InteLIS converts and interprets imported viral load values."));
											if (($arr['vl_suppression_target'] ?? '') != '') {
												$showYesNo('vl_suppression_target', _translate("VL Suppression Target"), '');
											}
											if (($arr['vl_monthly_target'] ?? '') != '') {
												$showYesNo('vl_monthly_target', _translate("VL Monthly Target"), _translate("The dashboard compares each testing lab with its target."));
											}
											$showYesNo('vl_show_participant_name_in_manifest', _translate("Show Participant Name in VL Manifest"), '');
											$showYesNo('vl_display_log_result', _translate("Display VL Log Result"), _translate("On result PDFs that support it."));
											$showLongText('h_vl_msg', _translate("High Viral Load Message"), _translate("Printed on a result at or above the threshold limit."));
											$showLongText('l_vl_msg', _translate("Low Viral Load Message"), _translate("Printed on a result below the threshold limit."));
											if ($qrCodeOnReports) {
												$showYesNo('vl_report_qr_code', _translate("QR Code on VL and CD4 Reports"), '');
											}
											if ($arr['vl_form'] == COUNTRY\CAMEROON) {
												$showChoice('vl_excel_export_format', _translate("Viral Load Export Format"), '', [
													'' => _translate("--Select--"),
													'default' => _translate("Default Format"),
													'cresar' => _translate("CRESAR Format"),
												], '', '');
											}
											?>
										</div>
									</div>
								<?php } ?>
								<?php if (SYSTEM_CONFIG['modules']['eid']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("EID Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('eid_', 'EID');
											$showNumber('eid_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											if ($arr['vl_form'] == COUNTRY\CAMEROON && ($arr['eid_copy_request_save_and_next'] ?? '') != '') {
												$showYesNo('eid_copy_request_save_and_next', _translate("Copy Request On Save and Next Form"), _translate("The next form starts with the values of the request that was saved."));
											}
											$showYesNo('eid_auto_approve_api_results', _translate("EID Auto Approve API Results"), _translate("Results from the API are approved without a person checking them."));
											$showYesNo('eid_show_participant_name_in_manifest', _translate("Show Participant Name in EID Manifest"), '');
											if ($qrCodeOnReports) {
												$showYesNo('eid_report_qr_code', _translate("QR Code on EID Reports"), '');
											}
											?>
										</div>
									</div>
								<?php } ?>
								<?php if (SYSTEM_CONFIG['modules']['cd4']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("CD4 Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('cd4_', 'CD4');
											$showNumber('cd4_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											$showYesNo('cd4_show_participant_name_in_manifest', _translate("Show Participant Name in CD4 Manifest"), '');
											// Its choice is in the VL settings, when they are on the page.
											if ($qrCodeOnReports && empty(SYSTEM_CONFIG['modules']['vl'])) {
												$showYesNo('vl_report_qr_code', _translate("QR Code on VL and CD4 Reports"), '');
											}
											?>
										</div>
									</div>
								<?php } ?>
								<?php if (SYSTEM_CONFIG['modules']['tb']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("TB Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('tb_', 'TB', ContainerRegistry::get(TbService::class)->labPostfix());
											$showNumber('tb_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											$showYesNo('tb_auto_approve_api_results', _translate("TB Auto Approve API Results"), _translate("Results from the API are approved without a person checking them."));
											$showYesNo('tb_interface_release_negative_pools', _translate("Record a negative GeneXpert pool on every sample in it"), _translate("Turn this on only if your programme accepts pooled testing for release. If a pool is not negative, InteLIS does not record it. Test each of its samples separately."));
											$showYesNo('tb_show_participant_name_in_manifest', _translate("Show Participant Name in TB Manifest"), '');
											?>
										</div>
									</div>
								<?php } ?>
								<?php if (SYSTEM_CONFIG['modules']['hepatitis']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("Hepatitis Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('hepatitis_', 'HEP');
											$showNumber('hepatitis_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											$showYesNo('hepatitis_show_participant_name_in_manifest', _translate("Show Participant Name in Hepatitis Manifest"), '');
											if ($qrCodeOnReports) {
												$showYesNo('hepatitis_report_qr_code', _translate("QR Code on Hepatitis Reports"), '');
											}
											?>
										</div>
									</div>
								<?php } ?>
								<?php if (SYSTEM_CONFIG['modules']['covid19']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("Covid-19 Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('covid19_', 'C19');
											$showNumber('covid19_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											if ($arr['vl_form'] == COUNTRY\CAMEROON && ($arr['covid19_copy_request_save_and_next'] ?? '') != '') {
												$showYesNo('covid19_copy_request_save_and_next', _translate("Copy Request On Save and Next Form"), _translate("The next form starts with the values of the request that was saved."));
											}
											if (($arr['covid19_positive_confirmatory_tests_required_by_central_lab'] ?? '') != '') {
												$showYesNo(
													'covid19_positive_confirmatory_tests_required_by_central_lab',
													_translate("Covid-19 Positive Confirmatory Tests Required"),
													_translate("A positive result needs a confirmatory test."),
													'covid19PositiveConfirmatoryTestsRequiredByCentralLab'
												);
											}
											$showYesNo('covid19_auto_approve_api_results', _translate("COVID-19 Auto Approve API Results"), _translate("Results from the API are approved without a person checking them."));
											$showYesNo('covid19_show_participant_name_in_manifest', _translate("Show Participant Name in COVID-19 Manifest"), '');
											$showYesNo('covid19_tests_table_in_results_pdf', _translate("Show Tests Table in Result PDF"), '');
											$showYesNo('covid19_report_qr_code', _translate("QR Code on COVID-19 Reports"), '');
											?>
										</div>
									</div>
								<?php } ?>
								<?php if (SYSTEM_CONFIG['modules']['generic-tests']) { ?>
									<div class="panel panel-default">
										<div class="panel-heading">
											<h3 class="panel-title"><?= _translate("Custom Tests Settings"); ?></h3>
										</div>
										<div class="panel-body">
											<?php
											$showSampleId('generic_', null);
											$showNumber('generic_min_patient_id_length', _translate("Minimum Patient ID Length"), _translate("Request forms do not accept a shorter Patient ID. 0 = no minimum."), '', 'forceNumeric isNumeric isRequired', '', '0');
											if (($arr['generic_sample_expiry_after_days'] ?? '') != '') {
												$showNumber('generic_sample_expiry_after_days', _translate("Sample Expiry Days"), _translate("If a sample has no result after this many days from collection, it expires."), _translate("days"), '', '');
											}
											$showYesNo('generic_show_participant_name_in_manifest', _translate("Show Participant Name in Custom Lab Tests Manifest"), '');
											$showYesNo('generic_tests_table_in_results_pdf', _translate("Show Tests Table in Result PDF"), '');
											?>
										</div>
									</div>
								<?php } ?>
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

		bindSettings();
		bindDashboardUrl();
		bindSmartConnectKey();
		markSharedSettings();
		bindAllLabsDialog();
		markSettingsOfThisServer();
		initConfigSections();
		bindConfigSearch();
	});

	function initConfigSections() {
		const sections = [...document.querySelectorAll('.config-part > .panel')];
		sections.forEach(function (section, index) {
			section.classList.add('config-section');
			section.id = `configSection-${index + 1}`;
			section.dataset.sectionTitle = section.querySelector('.panel-title').textContent.trim();
		});

		// On a tablet the page header takes two rows, and the bar can too.
		const actions = document.getElementById('configActions');
		const header = document.querySelector('.main-header .navbar');
		const markStuck = function () {
			const top = parseFloat(getComputedStyle(actions).top) || 0;
			actions.classList.toggle('is-stuck', window.scrollY > 0 && actions.getBoundingClientRect().top <= top + 1);
		};
		const placeActions = function () {
			const covered = header.offsetHeight + actions.offsetHeight;
			actions.style.top = header.offsetHeight + 'px';
			document.documentElement.style.setProperty('--config-top', covered + 'px');
			// The browser keeps what it scrolls to below the header and the bar.
			document.documentElement.style.scrollPaddingTop = (covered + 12) + 'px';
			markStuck();
		};
		window.addEventListener('scroll', markStuck, { passive: true });
		const sizes = new ResizeObserver(placeActions);
		sizes.observe(header);
		sizes.observe(actions);
		placeActions();

		buildSectionList();
		followSections(sections);
	}

	function buildSectionList() {
		const nav = document.getElementById('configNav');
		document.querySelectorAll('.config-part').forEach(function (part) {
			const group = document.createElement('div');
			const title = document.createElement('h2');
			const list = document.createElement('ul');
			title.textContent = part.querySelector('.config-part-title').textContent.trim();
			part.querySelectorAll('.config-section').forEach(function (section) {
				const item = document.createElement('li');
				const link = document.createElement('a');
				link.href = '#' + section.id;
				link.textContent = section.dataset.sectionTitle;
				item.append(link);
				list.append(item);
			});
			group.append(title, list);
			nav.append(group);
		});
	}

	// Which section the reader is at: the last one that starts above the line. The last
	// sections can be too short to reach the line, so the end of the page means the last one.
	function sectionAt(tops, line, isAtEnd) {
		if (isAtEnd) {
			return tops.length - 1;
		}
		return Math.max(0, tops.findLastIndex(function (top) { return top <= line; }));
	}

	function followSections(sections) {
		const nav = document.getElementById('configNav');
		// Set while the page scrolls to the section of a click, so the mark does not run through
		// the sections between, and stays on a short section near the end.
		let arriving = null;

		const mark = function (id) {
			nav.querySelectorAll('a').forEach(function (link) {
				if (link.hash === '#' + id) {
					link.setAttribute('aria-current', 'true');
				} else {
					link.removeAttribute('aria-current');
				}
			});
		};
		const waitForArrival = function () {
			clearTimeout(arriving);
			arriving = setTimeout(function () { arriving = null; }, 200);
		};
		const follow = function () {
			if (arriving !== null) {
				waitForArrival();
				return;
			}
			const shown = sections.filter(function (section) { return section.getClientRects().length > 0; });
			if (!shown.length) {
				return;
			}
			const page = document.documentElement;
			const tops = shown.map(function (section) { return section.getBoundingClientRect().top; });
			const isAtEnd = window.scrollY > 0 && window.scrollY + window.innerHeight >= page.scrollHeight - 2;
			mark(shown[sectionAt(tops, parseFloat(page.style.scrollPaddingTop) + 20, isAtEnd)].id);
		};

		nav.addEventListener('click', function (event) {
			const link = event.target.closest('a');
			if (!link || event.ctrlKey || event.metaKey || event.shiftKey) {
				return;
			}
			event.preventDefault();
			waitForArrival();
			mark(link.hash.slice(1));
			const isCalm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
			const section = document.getElementById(link.hash.slice(1));
			section.scrollIntoView({ behavior: isCalm ? 'auto' : 'smooth' });
			// The next Tab goes to the first setting of the section.
			section.tabIndex = -1;
			section.focus({ preventScroll: true });
		});
		window.addEventListener('scroll', follow, { passive: true });
		window.addEventListener('resize', follow);
		document.addEventListener('settings-shown', follow);
		follow();
	}

	// The list has only the sections that the search and the filter show.
	function matchSectionList() {
		document.querySelectorAll('#configNav li').forEach(function (item) {
			const section = document.getElementById(item.firstElementChild.hash.slice(1));
			item.hidden = section.getClientRects().length === 0;
		});
		document.querySelectorAll('#configNav > div').forEach(function (group) {
			group.hidden = !group.querySelector('li:not([hidden])');
		});
		// Results start at the top, also for a reader who was far down the page.
		const bar = document.getElementById('configActions');
		if (bar.classList.contains('is-stuck')) {
			document.querySelector('.config-layout').scrollIntoView();
		}
		document.dispatchEvent(new Event('settings-shown'));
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

			const onlyShared = $('#onlySharedSettings').is(':checked');
			$('#editGlobalConfigForm').toggleClass('config-only-shared', onlyShared);
			$('.config-part').show();

			if (!query) {
				$('.config-section').show();
				$('.config-section .form-group').removeClass('config-match');
				$feedback.hide().text('');
				$noResults.hide();
				$clearBtn.hide();
				matchSectionList();
				return;
			}

			$('.config-section').each(function () {
				const $section = $(this);
				if (onlyShared && $section.hasClass('config-not-shared')) {
					return;
				}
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
					const isFilteredOut = onlyShared && $field.closest('.config-not-shared').length > 0;
					const fieldMatch = !isFilteredOut && textBlob.indexOf(query) !== -1;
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

				$section.toggle(sectionMatches);
			});

			// No title above an empty part.
			$('.config-part').each(function () {
				$(this).toggle($(this).children('.config-section').is(function () {
					return this.style.display !== 'none' && !(onlyShared && this.classList.contains('config-not-shared'));
				}));
			});

			if (matchCount > 0) {
				$feedback.text(strings.showing + ' ' + matchCount + ' ' + strings.settings).show();
				$noResults.hide();
			} else {
				$feedback.hide();
				$noResults.text(strings.noMatches).show();
			}
			$clearBtn.show();
			matchSectionList();
		}

		const runSearchDebounced = debounce(runSearch, 150);
		$searchInput.on('input', runSearchDebounced);
		$searchInput.on('search', runSearch); // handles native clear on some browsers
		$('#onlySharedSettings').on('change', function () {
			runSearch();
		});

		$clearBtn.on('click', function () {
			$searchInput.val('');
			runSearch();
			$searchInput.focus();
		});
	}

	// After a mistake: the search box is empty by then, so its result and its marks go too. The
	// page does not move, because the check has just brought the mistake into view.
	function showAllSettings() {
		markFoundText('');
		$('.config-match').removeClass('config-match');
		$('#configSearchFeedback, #configSearchNoResults, #clearConfigSearch').hide();
		document.querySelectorAll('#configNav [hidden]').forEach(function (item) { item.hidden = false; });
	}

	function validateNow() {
		if (deleteTemplate) {
			$('#deleteTemplate').val(deleteTemplate.join(','));
		}
		// The check skips fields that are out of sight, so a required field that the search or the
		// filter hides would be saved empty. Show every section for the check.
		const $form = $('#editGlobalConfigForm');
		$form.removeClass('config-only-shared');
		$('.config-part, .config-section').show();
		flag = deforayValidator.init({
			formId: 'editGlobalConfigForm'
		});
		// submit() does not check the smallest and the largest number of days.
		const wrongNumber = document.querySelector('#editGlobalConfigForm input[type="number"]:invalid');

		// The search and the filter could hide a mistake, so they stay only when there is none.
		if (!flag || wrongNumber) {
			$('#onlySharedSettings').prop('checked', false);
			$('#configSearch').val('');
		} else {
			$('#configSearch').trigger('search');
		}
		if (flag && wrongNumber) {
			showAllSettings();
			wrongNumber.reportValidity();
			return;
		}
		if (!flag) {
			showAllSettings();
		}

		if (flag) {
			$.blockUI();
			// The server also checks a new key here, so a wrong one does not lose the other changes.
			if (<?= $isSts ? 'true' : 'false'; ?> || $('#newSmartConnectKey').val() || isDashboardUrlNew()) {
				askAboutAllLabs();
			} else {
				saveSettings();
			}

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
			$(settingLabel(name)).append('\u00a0 ', $('<span class="config-shared"></span>').text(note));
		});
	}

	// What the filter for shared settings hides: each part of the page without such a setting.
	function markSettingsOfThisServer() {
		document.querySelectorAll('.config-part, .config-part .panel, .config-group, .config-row, .config-wide').forEach(function (area) {
			area.classList.toggle('config-not-shared', !area.querySelector('.config-shared'));
		});
	}

	function settingLabel(name) {
		if (name === 'report_format') {
			return document.getElementById('testTypeTemplatesTitle');
		}
		const field = document.getElementsByName(name === 'smart_connect_enrollment_key' ? 'newSmartConnectKey' : name)[0];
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
		// The element with the name of a switch only carries its value.
		const button = field ? field.parentElement.querySelector('.config-switch') : null;
		if (button) {
			return switchWord(['yes', '1', 'true', 'on'].includes(value.toLowerCase()));
		}
		return value;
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
					$('.contentDiv').html('<div class="config-about"><label for="contentFormat"><?= _jsTranslate("Zebra Label Format"); ?> <span class="mandatory">*</span></label></div><div class="config-control"><textarea class="form-control isRequired readPage" rows="4" placeholder="<?= _jsTranslate("Content for the Zebra format"); ?>" id="contentFormat" name="contentFormat"></textarea></div>').find('textarea').val(data);
				});
		} else if (barcodeVal == "dymo-labelwriter-450") {
			$('.barcodeFormat').show();

			$.post("/global-config/get-js-file-content.php", {
				formatType: barcodeVal
			},
				function (data) {
					$('.contentDiv').html('<div class="config-about"><label for="contentFormat"><?= _jsTranslate("DYMO Label Format"); ?> <span class="mandatory">*</span></label></div><div class="config-control"><textarea class="form-control isRequired readPage" rows="4" placeholder="<?= _jsTranslate("Content for the Dymo format"); ?>" id="contentFormat" name="contentFormat"></textarea></div>').find('textarea').val(data);
				});
		} else {
			$('.barcodeFormat').hide();
		}

	}










	// A Sample ID as InteLIS builds it today, for the chosen format and prefix.
	function sampleIdExample(format, prefix, date, start, labCode) {
		const two = function (number) {
			return String(number % 100).padStart(2, '0');
		};
		const year = two(date.getFullYear());
		const month = two(date.getMonth() + 1);
		const middle = {
			YY: prefix + year,
			MMYY: prefix + month + year,
			auto: '01' + year + month + two(date.getDate()),
			auto2: year + '01' + prefix,
			numeric: prefix,
			alphanumeric: prefix
		}[format];
		return middle === undefined ? '' : start + middle + (labCode ? labCode + '-' : '') + '0001';
	}

	// "Province code and date" has no prefix. Its box is closed, so the saved prefix stays.
	function showSampleIdExample(format) {
		const row = format.closest('.config-row');
		const prefix = row.querySelector('.config-sample-prefix input');
		const example = row.querySelector('.config-example');
		if (!prefix) {
			return;
		}
		prefix.disabled = format.disabled || format.value === 'auto';
		example.querySelector('code').textContent = sampleIdExample(
			format.value, prefix.value.trim(), new Date(), <?= _jsEscape(($isSts ? 'R' : '') . ((int) ($arr['vl_form'] ?? 0) === COUNTRY\PNG ? 'R' : '')); ?>,
			format.dataset.labCode
		);
		example.querySelector('span').textContent = format.value.startsWith('auto')
			? <?= _jsEscape(_translate("(01 = province code)")); ?> : '';
		example.hidden = format.value === '';
	}

	function bindSettings() {
		document.querySelectorAll('.config-sample-format').forEach(function (format) {
			const show = function () {
				showSampleIdExample(format);
			};
			format.addEventListener('change', show);
			format.closest('.config-row').addEventListener('input', show);
			show();
		});
		document.querySelectorAll('.config-switch').forEach(function (button) {
			button.addEventListener('change', function () {
				button.parentElement.querySelector('input[type="hidden"]').value = button.checked ? 'yes' : 'no';
				button.parentElement.querySelector('.config-switch-text').textContent = switchWord(button.checked);
				showTrainingText();
			});
		});
		showTrainingText();
	}

	function isDashboardUrlNew() {
		const field = document.getElementById('vldashboard_url');
		return field.value.trim() !== field.defaultValue.trim();
	}

	// Shows the answer of the server to a question about the dashboard under a field. Only the
	// answer to the last question shows. Without a question, it takes the old answer away.
	function dashboardAnswer(result) {
		let last = 0;
		const say = function (text, type = '') {
			result.textContent = text;
			result.className = 'help-block ' + type;
		};
		return function (question, accepted) {
			const number = ++last;
			say('');
			if (!question) {
				return;
			}
			say(<?= _jsEscape(_translate("Checking...")); ?>);
			$.ajax({
				url: 'global-config-helper.php',
				type: 'POST',
				dataType: 'json',
				data: Object.assign({
					vldashboard_url: document.getElementById('vldashboard_url').value,
					csrf_token: document.getElementById('csrf_token').value
				}, question)
			}).done(function (answer) {
				if (number === last) {
					say(answer.problem || accepted, answer.problem ? 'is-refused' : 'is-accepted');
				}
			}).fail(function () {
				if (number === last) {
					say(<?= _jsEscape(_translate("The dashboard could not be reached. Please try again.")); ?>, 'is-refused');
				}
			});
		};
	}

	// Checks a new URL as soon as the user leaves its field. The save checks it too.
	function bindDashboardUrl() {
		const field = document.getElementById('vldashboard_url');
		const result = document.createElement('p');
		result.id = 'dashboardUrlResult';
		result.setAttribute('aria-live', 'polite');
		field.after(result);
		const ask = dashboardAnswer(result);
		field.addEventListener('change', function () {
			ask(isDashboardUrlNew() && field.value.trim() ? { checkDashboardUrl: 1 } : null,
				<?= _jsEscape(_translate("Dashboard found.")); ?>);
		});
	}

	// Checks a new key as soon as the user leaves its field. A key that the dashboard accepts
	// connects this server at once. The save checks the key too.
	function bindSmartConnectKey() {
		const button = document.getElementById('changeSmartConnectKey');
		if (!button) {
			return;
		}
		const box = document.getElementById('newSmartConnectKeyBox');
		const field = document.getElementById('newSmartConnectKey');
		const firstWords = button.textContent;
		const ask = dashboardAnswer(document.getElementById('smartConnectKeyResult'));
		const check = function () {
			ask(field.value.trim() ? { checkSmartConnectKey: 1, newSmartConnectKey: field.value } : null,
				<?= _jsEscape(_translate("Key accepted. Select Save to keep it.")); ?>);
		};

		button.addEventListener('click', function () {
			box.hidden = !box.hidden;
			button.setAttribute('aria-expanded', String(!box.hidden));
			button.textContent = box.hidden ? firstWords : <?= _jsEscape(_translate("Cancel")); ?>;
			field.value = '';
			check();
			if (!box.hidden) {
				field.focus();
			}
		});
		field.addEventListener('change', check);
		document.getElementById('vldashboard_url').addEventListener('change', check);
	}

	function switchWord(isOn) {
		return isOn ? <?= _jsEscape(_translate("Yes")); ?> : <?= _jsEscape(_translate("No")); ?>;
	}

	function showTrainingText() {
		const text = document.getElementById('training_mode_text').closest('.config-row');
		text.classList.toggle('config-off', !document.getElementById('training_mode').checked);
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