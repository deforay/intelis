<?php

/**
 * Shared Custom Test (Test Type) form body -- the single source for
 * add-test-type.php, edit-test-type.php, clone-test-type.php and
 * import-test-type.php. Built on the per-sub-test ("nested") result schema that
 * get-test-type-form.php and the request/result forms consume, so every flow saves
 * a faithful test_results_config.
 *
 * The including page loads the lookup lists / selected ids and sets the few
 * mode-specific bits below; everything else is shared. Data-derived values pass
 * through $esc() because import-test-type.php sources them from an uploaded file.
 */
$testMethodInfo = $testMethodInfo ?? $general->getDataByTableAndFields("r_generic_test_methods", ["test_method_id", "test_method_name"], true, "test_method_status='active'");
$gtAllMethodsJson = json_encode(
    array_map(
        fn($__mid, $__mname) => ['id' => (string) $__mid, 'name' => (string) $__mname],
        array_keys($testMethodInfo ?? []),
        array_values($testMethodInfo ?? [])
    ),
    JSON_UNESCAPED_UNICODE
) ?: '[]';

/**
 * Render a Result Group's Test Methods picker: a compact dropdown that summarises
 * "X of Y selected" and opens a searchable checkbox list. The checkboxes post as
 * resultConfig[methods][<groupKey>][] directly -- no select2, so nothing desyncs.
 */
$gtRenderMethodPicker = function ($groupKey, $selected) use ($testMethodInfo) {
    $sel = array_map('strval', is_array($selected) ? $selected : []);
    $name = 'resultConfig[methods][' . $groupKey . '][]';
    ob_start(); ?>
    <div class="gtMethodPicker">
        <button type="button" class="form-control input-sm gtmp-toggle" aria-haspopup="listbox" aria-expanded="false">
            <span class="gtmp-summary"></span><span class="gtmp-caret">&#9662;</span>
        </button>
        <div class="gtmp-panel" hidden>
            <input type="text" class="form-control input-sm gtmp-search" placeholder="<?php echo _htmlTranslate('Search methods...'); ?>" autocomplete="off">
            <div class="gtmp-actions">
                <a href="javascript:void(0);" class="gtmp-all"><?php echo _htmlTranslate('Select all'); ?></a>
                <span class="gtmp-sep">|</span>
                <a href="javascript:void(0);" class="gtmp-clear"><?php echo _htmlTranslate('Clear all'); ?></a>
            </div>
            <div class="gtmp-list">
                <?php foreach (($testMethodInfo ?? []) as $__mid => $__mname) { ?>
                    <label class="gtmp-option">
                        <input type="checkbox" name="<?php echo htmlspecialchars($name); ?>" value="<?php echo htmlspecialchars((string) $__mid); ?>" <?php echo in_array((string) $__mid, $sel, true) ? 'checked' : ''; ?>>
                        <span><?php echo htmlspecialchars((string) $__mname); ?></span>
                    </label>
                <?php } ?>
            </div>
        </div>
    </div>
<?php return ob_get_clean();
};

/**
 * Yes/No select that marks one qualitative answer of a Result Group as a critical
 * result. The result PDF flags a sample whose result is a critical answer. Posts
 * as resultConfig[qualitative][critical][<groupKey>][<optionKey>]; the JS twin
 * gtCriticalSelect() builds the same markup for rows added in the browser.
 */
$gtCriticalSelect = static function ($groupKey, $optionKey, $selected): string {
    $isYes = ((string) $selected) === 'yes';
    return '<select name="resultConfig[qualitative][critical][' . (int) $groupKey . '][' . (int) $optionKey . ']"'
        . ' class="form-control input-sm"'
        . ' title="' . _htmlTranslate('Mark this answer as a critical result. The result PDF flags it.') . '">'
        . '<option value="no"' . ($isYes ? '' : ' selected="selected"') . '>' . _translate('No') . '</option>'
        . '<option value="yes"' . ($isYes ? ' selected="selected"' : '') . '>' . _translate('Yes') . '</option>'
        . '</select>';
};
$formMode            = $formMode ?? 'edit';
$formHeading         = $formHeading ?? _translate("Edit Test Type");
$formAction          = $formAction ?? 'edit-test-type-helper.php';

$testTypeInfo = array_merge(
    ['test_type_id' => 0, 'test_type_uuid' => '', 'test_category' => '', 'test_status' => 'active', 'allow_outreach' => 'no',
     'test_standard_name' => '', 'test_generic_name' => '', 'test_short_code' => '', 'test_loinc_code' => ''],
    is_array($testTypeInfo ?? null) ? $testTypeInfo : []
);
$testAttr            = is_array($testAttr ?? null) ? $testAttr : [];
$testResultAttribute = is_array($testResultAttribute ?? null) ? $testResultAttribute : [];

$prefillStandardName = $prefillStandardName ?? ($testTypeInfo['test_standard_name'] ?? '');
$prefillGenericName  = $prefillGenericName ?? ($testTypeInfo['test_generic_name'] ?? '');
$prefillShortCode    = $prefillShortCode ?? ($testTypeInfo['test_short_code'] ?? '');
$prefillLoincCode    = $prefillLoincCode ?? ($testTypeInfo['test_loinc_code'] ?? '');
$uniqueExclusion     = $uniqueExclusion ?? (string) ($testTypeInfo['test_type_id'] ?? '');

// Lookup lists / selected ids. edit/clone/import preload these; add leaves the
// AJAX-driven ones empty. Default everything so the body never warns.
$testMethodInfo            = $testMethodInfo ?? [];
$testMethodId              = $testMethodId ?? [];
$categoryInfo              = $categoryInfo ?? [];
$sampleTypeInfo            = $sampleTypeInfo ?? [];
$testSampleId              = $testSampleId ?? [];
$testReasonInfo            = $testReasonInfo ?? [];
$testReasonId              = $testReasonId ?? [];
$testResultUnitInfo        = $testResultUnitInfo ?? [];
$testResultUnitId          = $testResultUnitId ?? [];
$testFailureReasonInfo     = $testFailureReasonInfo ?? [];
$testFailureReasonId       = $testFailureReasonId ?? [];
$sampleRejectionReasonInfo = $sampleRejectionReasonInfo ?? [];
$rejectionReasonId         = $rejectionReasonId ?? [];
$symptomInfo               = $symptomInfo ?? [];
$testSymptomsId            = $testSymptomsId ?? [];

$esc = static fn($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');

/**
 * What analyzers call a Result Group's test, and the values they send for one of
 * its answers. CustomTestAnalyzerSetup reads both when results are imported. The JS
 * twins gtAnalyzerNamesRow() and gtAnalyzerValuesInput() build them for new rows.
 */
$gtAnalyzerNamesRow = static fn($groupKey, $value): string => '<tr><td style="width:20%;"><label for="analyzerNames' . (int) $groupKey . '" class="form-label-control" style="font-weight:normal;">'
    . _translate('Analyzer Test Names') . '</label></td><td colspan="3" style="width:80%;">'
    . '<input type="text" name="resultConfig[analyzer_names][' . (int) $groupKey . ']" id="analyzerNames' . (int) $groupKey . '"'
    . ' class="form-control input-sm gtAnalyzerNames" value="' . _escapeRequestValue($value) . '" placeholder="' . _htmlTranslate('Example: HPV16, HPV 16') . '" />'
    . '<small class="help-block" style="margin-bottom:0;">'
    . _translate('What the analyzer calls this test, so InteLIS can record its results. Separate several names with commas. Leave empty if results are typed in.')
    . '</small></td></tr>';
$gtAnalyzerValuesInput = static fn($groupKey, $optionKey, $value): string => '<input type="text"'
    . ' name="resultConfig[qualitative][analyzerValues][' . (int) $groupKey . '][' . (int) $optionKey . ']" class="form-control input-sm"'
    . ' value="' . _escapeRequestValue($value) . '" placeholder="' . _htmlTranslate('Example: POS, DETECTED') . '"'
    . ' title="' . _htmlTranslate('What the analyzer sends for this answer. Separate several values with commas.') . '" />';

// Row counter for the field table; overwritten by the field loop when fields exist.
$i = 1;
?>
<style>
	.tooltip-inner {
		background-color: #fff;
		color: #000;
		border: 1px solid #000;
	}

	.tag-input {
		width: 100%;
		padding: 6px 8px;
		box-sizing: border-box;
		background-color: #f9f9f9;
		border: 1px solid #ccc;
		border-radius: 4px;
	}

	.tag-input .tag-input-field {
		border: none;
		background-color: transparent;
		width: 100%;
		font-size: 12px;
	}

	/* Options as compact wrapping pills; the box scrolls instead of ballooning the row. */
	.tag-container {
		display: flex;
		flex-wrap: wrap;
		gap: 4px;
		max-height: 84px;
		overflow-y: auto;
		margin-top: 6px;
	}

	.tag {
		display: inline-flex;
		align-items: center;
		padding: 2px 8px;
		background-color: #eef2f7;
		color: #2c3e50;
		border: 1px solid #d6dee6;
		border-radius: 10px;
		font-size: 11px;
		line-height: 1.5;
		margin: 0;
	}

	.remove-tag {
		margin-left: 5px;
		cursor: pointer;
		color: #8a97a3;
		font-weight: bold;
	}

	.remove-tag:hover {
		color: #e74c3c;
	}

	.fieldCode[readonly] {
		background-color: #f2f2f2;
		cursor: pointer;
	}

	/* Test Results Configuration -- present each result group as a numbered card */
	#vlSampleTable {
		border: none;
		border-collapse: separate;
		border-spacing: 0 16px;
		counter-reset: resultGroup;
	}
	#vlSampleTable > tbody > tr.result-type > td {
		border: none;
		vertical-align: top;
	}
	#vlSampleTable > tbody > tr.result-type > td:first-child {
		border: 1px solid #cfe0f1;
		border-radius: 6px;
		background: #f7fbff;
		padding: 0 14px 14px;
		box-shadow: 0 1px 3px rgba(0, 0, 0, .05);
	}
	#vlSampleTable > tbody > tr.result-type > td:first-child::before {
		counter-increment: resultGroup;
		content: "Result group " counter(resultGroup);
		display: block;
		margin: 0 -14px 14px;
		padding: 9px 14px;
		background: #e9f2fb;
		border-bottom: 1px solid #cfe0f1;
		border-radius: 6px 6px 0 0;
		font-weight: 600;
		font-size: 13px;
		letter-spacing: .3px;
		color: #34495e;
	}
	#vlSampleTable > tbody > tr.result-type > td:last-child {
		width: 140px;
		text-align: center;
		vertical-align: middle;
		padding-left: 14px;
	}
	#vlSampleTable > tbody > tr.result-type > td:last-child::before {
		content: "Add / remove this whole result group";
		display: block;
		font-size: 11px;
		line-height: 1.3;
		color: #8a9bad;
		margin-bottom: 6px;
	}
	.gtMethodPicker { position: relative; }
	.gtmp-toggle { display: flex; align-items: center; justify-content: space-between; width: 100%; text-align: left; cursor: pointer; background: #fff; }
	.gtmp-caret { margin-left: 8px; color: #6b7280; font-size: 10px; flex: none; }
	.gtmp-summary { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
	.gtmp-summary-empty { color: #8a97a3; }
	.gtmp-panel { position: absolute; z-index: 1000; top: calc(100% + 2px); left: 0; right: 0; background: #fff; border: 1px solid #cbd5e0; border-radius: 4px; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12); padding: 8px; }
	.gtmp-search { margin-bottom: 6px; }
	.gtmp-actions { font-size: 12px; padding: 2px 2px 8px; border-bottom: 1px solid #edf2f7; margin-bottom: 6px; }
	.gtmp-actions a { color: #4a6fa5; cursor: pointer; }
	.gtmp-actions a:hover { text-decoration: underline; }
	.gtmp-sep { color: #cbd5e0; margin: 0 4px; }
	.gtmp-list { max-height: 220px; overflow-y: auto; }
	.gtmp-option { display: flex; align-items: flex-start; gap: 8px; font-weight: normal; margin: 0; padding: 6px 4px; border-radius: 4px; cursor: pointer; }
	.gtmp-option:hover { background-color: #f0f7ff; }
	.gtmp-option input { margin-top: 3px; }

	/* Basic-info fields: stack the label on top of its field (the 2-col grid stays via
	   .col-md-6), giving a roomier, less-crowded layout. Scoped to .form-group so the
	   Test Result Unit label (not inside a form-group) keeps its inline layout. */
	#testTypeForm .form-group > .control-label,
	#testTypeForm .form-group > div[class*="col-lg-"] {
		float: none;
		width: 100%;
	}
	#testTypeForm .form-group > .control-label {
		text-align: left;
		padding-top: 0;
		margin-bottom: 5px;
		font-weight: 600;
	}
	#testTypeForm .form-group {
		margin-bottom: 18px;
	}
</style>
<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
	<!-- Content Header (Page header) -->
	<section class="content-header">
		<h1><em class="fa-sharp fa-solid fa-gears"></em> <?php echo htmlspecialchars((string) $formHeading); ?><?= $historyLink ?? ''; ?></h1>
		<ol class="breadcrumb">
			<li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
			<li class="active"><?php echo htmlspecialchars((string) $formHeading); ?></li>
		</ol>
	</section>
	<!-- Main content -->
	<section class="content">
		<div class="box box-default">
			<div class="box-header with-border">
				<div class="pull-right" style="font-size:15px;"><span class="mandatory">*</span>
					<?php echo _translate("indicates required fields"); ?> &nbsp;</div>
			</div>
			<!-- /.box-header -->
			<div class="box-body">
				<!-- form start -->
				<form class="form-horizontal" method='post' name='testTypeForm' id='testTypeForm'
					autocomplete="off" action="<?php echo htmlspecialchars((string) $formAction); ?>">
					<div class="box-body">
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="testStandardName"
										class="col-lg-4 control-label"><?php echo _translate("Test Standard Name"); ?>
										<span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<input type="text" class="form-control isRequired" id="testStandardName"
											name="testStandardName"
											placeholder='<?php echo _htmlTranslate("Test Standard Name"); ?>'
											title='<?php echo _htmlTranslate("Enter standard name"); ?>'
											value="<?php echo $esc($prefillStandardName); ?>"
											onblur="warnIfValueInUse('test-types.test-standard-name', this, '<?= _jsStringEscape($uniqueExclusion); ?>','<?= _jsTranslate("This test standard name already exists. Enter a different name."); ?>',null)" />
										<input type="hidden" name="testTypeId" id="testTypeId"
											value="<?php echo base64_encode((string) $testTypeInfo['test_type_id']); ?>" />
											<input type="hidden" name="testTypeUuid" id="testTypeUuid" value="<?php echo $esc($testTypeInfo['test_type_uuid'] ?? ''); ?>" />
									</div>
								</div>
							</div>

							<div class="col-md-6">
								<div class="form-group">
									<label for="testGenericName"
										class="col-lg-4 control-label"><?php echo _translate("Test Generic Name"); ?>
										<span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<input type="text" class="form-control isRequired" id="testGenericName"
											name="testGenericName"
											placeholder='<?php echo _htmlTranslate("Test Generic Name"); ?>'
											title='<?php echo _htmlTranslate("Enter the test generic name"); ?>'
											value="<?php echo $esc($prefillGenericName); ?>"
											onblur="warnIfValueInUse('test-types.test-generic-name', this, '<?= _jsStringEscape($uniqueExclusion); ?>','<?= _jsTranslate("This generic name already exists. Enter a different name."); ?>',null)" />
									</div>
								</div>
							</div>
						</div>

						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="testShortCode"
										class="col-lg-4 control-label"><?php echo _translate("Test Short Code"); ?>
										<span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<input type="text" class="form-control isRequired" id="testShortCode"
											name="testShortCode"
											placeholder='<?php echo _htmlTranslate("Test Short Code"); ?>'
											title='<?php echo _htmlTranslate("Enter short code"); ?>'
											onblur="warnIfValueInUse('test-types.test-short-code', this, '<?= _jsStringEscape($uniqueExclusion); ?>','<?= _jsTranslate("This short code already exists. Enter a different code."); ?>',null)"
											value="<?php echo $esc($prefillShortCode); ?>"
											onchange="alphanumericValidation(this.value);" />
									</div>
								</div>
							</div>

							<div class="col-md-6">
								<div class="form-group">
									<label for="testLoincCode"
										class="col-lg-4 control-label"><?php echo _translate("LOINC Codes"); ?></label>
									<div class="col-lg-7">
										<input type="text" class="form-control" id="testLoincCode" name="testLoincCode"
											placeholder='<?php echo _htmlTranslate("Test LOINC Code"); ?>'
											title='<?php echo _htmlTranslate("Enter test loinc code"); ?>'
											value="<?php echo $esc($prefillLoincCode); ?>"
											onblur="warnIfValueInUse('test-types.test-loinc-code', this, '<?= _jsStringEscape($uniqueExclusion); ?>','<?= _jsTranslate("This LOINC code already exists. Enter a different code."); ?>',null)"
											value="<?php echo $esc($prefillLoincCode); ?>" />
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="testCategory"
										class="col-lg-4 control-label"><?php echo _translate("Test Category"); ?> <span
											class="mandatory">*</span> <em class="fas fa-edit"></em></label>
									<div class="col-lg-7">
										<select class="form-control isRequired editableSelect" name='testCategory'
											id='testCategory'
											title="<?php echo _htmlTranslate('Select the test categories'); ?>">
											<?= $general->generateSelectOptions($categoryInfo, $testTypeInfo['test_category'], '-- Select --') ?>
										</select>
									</div>
								</div>
							</div>
						</div>

						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="sampleType"
										class="col-lg-4 control-label"><?php echo _translate("Sample/Specimen Types"); ?>
										<span class="mandatory">*</span></label>
									<div class="col-lg-7">
										<select class="form-control isRequired" name='sampleType[]' id='sampleType'
											title="<?php echo _htmlTranslate('Select the sample type'); ?>" multiple>
											<?= $general->generateSelectOptions($sampleTypeInfo, $testSampleId, '-- Select --') ?>
										</select>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="testingReason"
										class="col-lg-4 control-label"><?php echo _translate("Reasons for Testing"); ?>
										<span class="mandatory">*</span> <em class="fas fa-edit"></em></label>
									<div class="col-lg-7">
										<select class="form-control isRequired editableSelect" name='testingReason[]'
											id='testingReason'
											title="<?php echo _htmlTranslate('Select the testing reason'); ?>"
											multiple>
											<?= $general->generateSelectOptions($testReasonInfo, $testReasonId, '-- Select --') ?>
										</select>
									</div>
								</div>
							</div>
						</div>
						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="testFailureReason"
										class="col-lg-4 control-label"><?php echo _translate("Test Failure Reasons"); ?>
										<span class="mandatory">*</span> <em class="fas fa-edit"></em></label>
									<div class="col-lg-7">
										<select class="form-control isRequired editableSelect"
											name='testFailureReason[]' id='testFailureReason'
											title="<?php echo _htmlTranslate('Select the test failure reason'); ?>"
											multiple>
											<?= $general->generateSelectOptions($testFailureReasonInfo, $testFailureReasonId, '-- Select --') ?>
										</select>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="rejectionReason"
										class="col-lg-4 control-label"><?php echo _translate("Sample Rejection Reasons"); ?>
										<span class="mandatory">*</span> <em class="fas fa-edit"></em></label>
									<div class="col-lg-7">
										<select class="form-control isRequired editableSelect" name='rejectionReason[]'
											id='rejectionReason'
											title="<?php echo _htmlTranslate('Select the sample rejection reason'); ?>"
											multiple>
											<?= $general->generateSelectOptions($sampleRejectionReasonInfo, $rejectionReasonId, '-- Select --') ?>
										</select>
									</div>
								</div>
							</div>
						</div>

						<div class="row">
							<div class="col-md-6">
								<div class="form-group">
									<label for="symptoms"
										class="col-lg-4 control-label"><?php echo _translate("Symptoms"); ?></label>
									<div class="col-lg-7">
										<select name='symptoms[]' id='symptoms'
											title="<?php echo _htmlTranslate('Select the symptoms'); ?>" multiple>
											<?= $general->generateSelectOptions($symptomInfo, $testSymptomsId, '-- Select --') ?>
										</select>
									</div>
								</div>
							</div>
							<div class="col-md-6">
								<div class="form-group">
									<label for="status"
										class="col-lg-4 control-label"><?php echo _translate("Status"); ?> <span
											class="mandatory">*</span></label>
									<div class="col-lg-7">
										<select class="form-control isRequired" name='status' id='status'
											title="<?php echo _htmlTranslate('Select the status'); ?>">
											<option value="active" <?php echo ($testTypeInfo['test_status'] == 'active') ? "selected='selected'" : "" ?>><?php echo _translate("Active"); ?>
											</option>
											<option value="inactive" <?php echo ($testTypeInfo['test_status'] == 'inactive') ? "selected='selected'" : "" ?>><?php echo _translate("Inactive"); ?></option>
										</select>
									</div>
								</div>
							</div>
						</div>

						<?php if (!$general->isLISInstance()) { ?>
							<div class="row">
								<div class="col-md-6">
									<div class="form-group">
										<label for="allowOutreach"
											class="col-lg-4 control-label"><?php echo _translate("Allow Outreach samples (no clinic)"); ?></label>
										<div class="col-lg-7">
											<select class="form-control" name="allowOutreach" id="allowOutreach"
												title="<?php echo _htmlTranslate('Select whether samples for this test can be collected outside any clinic'); ?>">
												<option value="no"><?php echo _translate("No"); ?></option>
												<option value="yes" <?php echo ($testTypeInfo['allow_outreach'] ?? '') === 'yes' ? "selected='selected'" : ''; ?>><?php echo _translate("Yes"); ?></option>
											</select>
										</div>
									</div>
								</div>
							</div>
						<?php } ?>

						<div class="box-header">
							<h3 class="box-title "><?php echo _translate("Form Configuration"); ?></h3>
						</div>

						<div class="box-body">
							<table aria-describedby="table" border="0"
								class="table table-striped table-bordered table-condensed" aria-hidden="true"
								style="width:100%;">
								<thead>
									<tr>
										<th style="text-align:center;width:26%;"><?php echo _translate("Field"); ?> <span class="mandatory">*</span></th>
										<th style="text-align:center;width:20%;"><?php echo _translate("Field Type"); ?> <span class="mandatory">*</span></th>
										<th style="text-align:center;width:8%;"><?php echo _translate("Mandatory?"); ?> <span class="mandatory">*</span></th>
										<th style="text-align:center;width:9%;"><?php echo _translate("Show on Result PDF"); ?></th>
										<th style="text-align:center;width:18%;"><?php echo _translate("Section"); ?> <span class="mandatory">*</span></th>
										<th style="text-align:center;width:7%;"><?php echo _translate("Order"); ?></th>
										<th style="text-align:center;width:7%;"><?php echo _translate("Action"); ?></th>
									</tr>
								</thead>
								<tbody id="attributeTable">
									<?php

		// Single source for a field-config row (used by the existing-field loop below and the
		// empty add row). insRow() mirrors this markup for client-side rows. Columns:
		// Field (name + code), Type (+ options), Mandatory, Show on Result PDF, Section, Order, Action.
		$renderFieldRow = function (int $i, string $fieldId, array $def) use ($esc): string {
			$name = $def['field_name'] ?? '';
			$code = $def['field_code'] ?? '';
			$type = $def['field_type'] ?? '';
			$mand = $def['mandatory_field'] ?? 'no';
			$sec = $def['section'] ?? '';
			$secName = $def['section_name'] ?? '';
			$order = $def['field_order'] ?? '';
			$opts = (string) ($def['dropdown_options'] ?? '');
			$showPdf = $def['show_on_report'] ?? 'no';
			$readonly = ($fieldId !== '') ? 'readonly' : '';
			$isDrop = ($type === 'dropdown' || $type === 'multiple');
			$selType = static fn($v): string => $type === $v ? "selected='selected'" : '';
			$selSec = static fn($v): string => $sec === $v ? "selected='selected'" : '';
			ob_start(); ?>
<tr>
	<td align="center" style="vertical-align:middle;text-align:left;">
		<input type="text" name="fieldName[]" id="fieldName<?php echo $i; ?>" data-attributenumber="<?php echo $i; ?>"
			class="form-control fieldName isRequired" placeholder="<?php echo _htmlTranslate('Field Name'); ?>"
			title="<?php echo _htmlTranslate('Enter field name'); ?>" onblur="checkDuplication(this, 'fieldName');"
			value="<?php echo $esc($name); ?>" />
		<input type="text" name="fieldCode[]" id="fieldCode<?php echo $i; ?>" data-attributenumber="<?php echo $i; ?>"
			class="form-control input-sm fieldCode isRequired dataClass" placeholder="<?php echo _htmlTranslate('Field Code'); ?>"
			title="<?php echo $readonly !== '' ? _translate('Double-click to edit the field code') : _translate('Auto-filled from the field name'); ?>"
			onblur="checkDuplication(this, 'fieldCode');" onchange="this.value=Utilities.toSnakeCase(this.value)"
			value="<?php echo $esc($code); ?>" <?php echo $readonly; ?>
			style="margin-top:6px;font-size:11px;color:#5a636b;" />
		<input type="hidden" name="fieldId[]" id="fieldId<?php echo $i; ?>" value="<?php echo $esc($fieldId); ?>" />
	</td>
	<td align="center" style="vertical-align:middle;">
		<select class="form-control isRequired" name="fieldType[]" id="fieldType<?php echo $i; ?>"
			data-attributenumber="<?php echo $i; ?>" title="<?php echo _htmlTranslate('Select the field type'); ?>"
			onchange="changeField(this, <?= (int) $i; ?>)">
			<option value=""> <?php echo _translate('-- Select --'); ?> </option>
			<option value="number" <?php echo $selType('number'); ?>><?php echo _translate('Number'); ?></option>
			<option value="text" <?php echo $selType('text'); ?>><?php echo _translate('Text'); ?></option>
			<option value="date" <?php echo $selType('date'); ?>><?php echo _translate('Date'); ?></option>
			<option value="dropdown" <?php echo $selType('dropdown'); ?>><?php echo _translate('Dropdown'); ?></option>
			<option value="multiple" <?php echo $selType('multiple'); ?>><?php echo _translate('Multiselect Dropdown'); ?></option>
		</select>
		<div class="tag-input dropDown<?php echo $i; ?>" style="<?php echo $isDrop ? '' : 'display:none;'; ?>">
			<input type="text" name="dropDown[]" id="dropDown<?php echo $i; ?>" onkeyup="showTags(event,this,'<?= _jsStringEscape($i); ?>')"
				class="tag-input-field form-control" placeholder="<?php echo _htmlTranslate('Enter options...'); ?>"
				title="<?php echo _htmlTranslate('Enter the options'); ?>" />
			<input type="hidden" value="<?php echo $opts === '' ? '' : $esc($opts) . ','; ?>" id="fdropDown<?php echo $i; ?>"
				name="fdropDown[]" class="fdropDown" />
			<div class="tag-container container<?php echo $i; ?>">
				<?php
				if ($opts !== '') {
					foreach (explode(',', $opts) as $v) {
						if (trim($v) === '') {
							continue;
						}
						echo '<div class="tag">' . $esc($v) . '<span class="remove-tag">x</span></div>';
					}
				}
				?>
			</div>
		</div>
	</td>
	<td align="center" style="vertical-align:middle;">
		<select class="form-control isRequired" name="mandatoryField[]" id="mandatoryField<?php echo $i; ?>"
			title="<?php echo _htmlTranslate('Select whether it is mandatory'); ?>">
			<option value="yes" <?php echo $mand === 'yes' ? "selected='selected'" : ''; ?>><?php echo _translate('Yes'); ?></option>
			<option value="no" <?php echo $mand !== 'yes' ? "selected='selected'" : ''; ?>><?php echo _translate('No'); ?></option>
		</select>
	</td>
	<td align="center" style="vertical-align:middle;">
		<select class="form-control" name="showOnReport[]" id="showOnReport<?php echo $i; ?>"
			title="<?php echo _htmlTranslate('Show this field on the result PDF'); ?>">
			<option value="no" <?php echo $showPdf !== 'yes' ? "selected='selected'" : ''; ?>><?php echo _translate('No'); ?></option>
			<option value="yes" <?php echo $showPdf === 'yes' ? "selected='selected'" : ''; ?>><?php echo _translate('Yes'); ?></option>
		</select>
	</td>
	<td align="center" style="vertical-align:middle;">
		<select class="form-control isRequired" name="section[]" id="section<?php echo $i; ?>"
			title="<?php echo _htmlTranslate('Select the section'); ?>" onchange="checkSection('<?= _jsStringEscape($i); ?>')">
			<option value=""> <?php echo _translate('-- Select --'); ?> </option>
			<option value="facilitySection" <?php echo $selSec('facilitySection'); ?>><?php echo _translate('Facility'); ?></option>
			<option value="patientSection" <?php echo $selSec('patientSection'); ?>><?php echo _translate('Patient'); ?></option>
			<option value="specimenSection" <?php echo $selSec('specimenSection'); ?>><?php echo _translate('Specimen'); ?></option>
			<option value="caseInformation" <?php echo $selSec('caseInformation'); ?>><?php echo _translate('Case Information'); ?></option>
			<option value="labSection" <?php echo $selSec('labSection'); ?>><?php echo _translate('Lab'); ?></option>
			<option value="otherSection" <?php echo $selSec('otherSection'); ?>><?php echo _translate('Other'); ?></option>
		</select>
		<input type="text" name="sectionOther[]" id="sectionOther<?php echo $i; ?>" onchange="addNewSection(this.value)"
			class="form-control auto-complete-tbx" placeholder="<?php echo _htmlTranslate('Section Other'); ?>"
			title="<?php echo _htmlTranslate('Enter section other'); ?>"
			style="<?php echo $sec === 'otherSection' ? '' : 'display:none;'; ?>"
			value="<?php echo $sec === 'otherSection' ? $esc($secName) : ''; ?>" />
	</td>
	<td align="center" style="vertical-align:middle;">
		<input type="text" name="fieldOrder[]" id="fieldOrder<?php echo $i; ?>" class="form-control forceNumeric"
			placeholder="<?php echo _htmlTranslate('Order'); ?>" title="<?php echo _htmlTranslate('Enter field order'); ?>"
			value="<?php echo $esc($order); ?>" />
	</td>
	<td align="center" style="vertical-align:middle;">
		<a class="btn btn-xs btn-primary" href="javascript:void(0);" onclick="insRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;&nbsp;<a class="btn btn-xs btn-default" href="javascript:void(0);" onclick="removeAttributeRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>
	</td>
</tr>
<?php return ob_get_clean();
		};

									$arraySection = ['facilitySection', 'patientSection', 'caseInformation', 'specimenSection', 'labSection'];
									$eCount = count($testAttr);
									if ($eCount > 0) {
										$i = 1;
										foreach ($testAttr as $testAttrkey => $testAttributeDetails) {
											if (in_array($testAttrkey, $arraySection)) {
												foreach ($testAttributeDetails as $testAttributeId => $testAttribute) { ?>
									<?php echo $renderFieldRow($i, (string) $testAttributeId, $testAttribute); ?>

													<?php
													$i++;
												}
											} else {
												foreach ($testAttributeDetails as $key => $otherAttributeDetails) {
													foreach ($otherAttributeDetails as $otherAttributeId => $testAttribute) {
														?>
											<?php echo $renderFieldRow($i, (string) $otherAttributeId, $testAttribute); ?>
														<?php
														$i++;
													}
												}
											}
										}
									} else { ?>
							<?php echo $renderFieldRow(1, "", []); ?>
									<?php } ?>
								</tbody>
							</table>
						</div>
						<?php include __DIR__ . '/_advanced-config-box.php'; ?>
						<div class="box-header row">
							<div class="col-md-4">
								<h3 class="box-title "><?php echo _translate("Test Results Configuration"); ?></h3>
							</div>
							<div class="col-md-8" id="testResultUnitWrapper">
								<label for="resultUnit"
									class="col-lg-4 control-label"><?php echo _translate("Test Result Unit"); ?> <small class="text-muted">(<?php echo _translate("for quantitative results"); ?>)</small>
								</label>
								<div class="col-lg-7">
									<!--<select class="quantitativeResult" id="testResultUnit" name="resultConfig[test_result_unit][]" placeholder='< ?php echo _translate("Enter test result unit"); ?>' title='< ?php echo _translate("Enter test result unit"); ?>' multiple>-->
									<select id="testResultUnit" name="resultConfig[test_result_unit][]"
										placeholder='<?php echo _htmlTranslate("Enter test result unit"); ?>'
										title='<?php echo _htmlTranslate("Enter test result unit"); ?>' multiple>
										<?= $general->generateSelectOptions($testResultUnitInfo, $testResultUnitId, true) ?>
									</select>
								</div>
							</div>
						</div>

						<div class="box-body">
							<p class="text-muted" style="margin:0 0 12px;"><?php echo _translate("Define each result this test reports. Most tests report a single result ". "(e.g. Positive / Negative, Present / Absent) -- that is one result group. A test that reports ". "several assays -- e.g. Ebola by RT-PCR and Antigen -- has one result group per assay: name each ". "group and use the + on the far right to add another. For each group choose Qualitative (a fixed ". "list of answers, each with a short Result Code) or Quantitative (a number with High / Threshold / ". "Low ranges; the Test Result Unit above applies here)."); ?></p>
							<table style="width: 100%;margin: 0 auto;" border="1"
								class="table table-bordered table-striped clearfix" id="vlSampleTable">
								<tbody>
									<?php if (isset($testResultAttribute['sub_test_name']) && !empty($testResultAttribute['sub_test_name'])) {
										$label = [];
										$n = count($testResultAttribute['sub_test_name']);
										foreach ($testResultAttribute['sub_test_name'] as $key => $resultName) { ?>
											<tr class="result-type">
												<td>
													<table style="width: 100%;margin: 0 auto;" border="1"
														class="table table-bordered table-striped clearfix">
														<tr>
								<td style="width:20%;"><lable class="form-label-control"><?php echo _htmlTranslate("Test Methods"); ?> <span class="mandatory">*</span></lable></td>
								<td colspan="3" style="width:80%;"><?= $gtRenderMethodPicker($key, $testResultAttribute['methods'][$key] ?? []) ?></td>
							</tr>
							<?= $gtAnalyzerNamesRow($key, $testResultAttribute['analyzer_names'][$key] ?? '') ?>
							<tr>
															<td class="<?php echo (isset($resultName) && !empty($resultName)) ? '' : 'hide'; ?> firstSubTest"
																style="width:20%;">
																<lable for="resultSubGroup<?php echo $key; ?>"
																	class="form-label-control"><?php echo _translate("Result name"); ?></lable>
															</td>
															<td class="<?php echo (isset($resultName) && !empty($resultName)) ? '' : 'hide'; ?> firstSubTest"
																style="width:30%;">
																<input type="text"
																	name="resultConfig[sub_test_name][<?php echo $key; ?>]"
																	id="resultSubGroup<?php echo $key; ?>"
																	value="<?php echo (isset($resultName) && !empty($resultName)) ? $esc($resultName) : 'Test Level 1'; ?>"
																	class="form-control input-sm firstSubTest-input"
																	placeholder="<?php echo _htmlTranslate("Result / assay name, e.g. RT-PCR"); ?>"
																	title="<?= _htmlTranslate("Enter the sub-test name for row"); ?> <?php echo $key; ?>" />
															</td>
															<td style="width:20%;">
																<lable for="testType<?php echo $key; ?>"
																	class="form-label-control">Select Result Type</lable>
															</td>
															<td style="width:30%;">
																<select type="text"
																	name="resultConfig[result_type][<?php echo $key; ?>]"
																	id="testType<?php echo $key; ?>"
																	class="form-control input-sm"
																	title="<?= _htmlTranslate("Select the result type"); ?>"
																	onchange="setResultType(this.value, <?= (int) $key; ?>)">
																	<option value=""> <?= _translate("-- Select --"); ?>
																	</option>
																	<option value="qualitative" <?php echo (isset($testResultAttribute['result_type'][$key]) && !empty($testResultAttribute['result_type'][$key]) && $testResultAttribute['result_type'][$key] == 'qualitative') ? 'selected="selected"' : ''; ?>>
																		<?= _translate("Qualitative"); ?>
																	</option>
																	<option value="quantitative" <?php echo (isset($testResultAttribute['result_type'][$key]) && !empty($testResultAttribute['result_type'][$key]) && $testResultAttribute['result_type'][$key] == 'quantitative') ? 'selected="selected"' : ''; ?>>
																		<?= _translate("Quantitative"); ?>
																	</option>
																</select>
															</td>
														</tr>
														<tr class="qualitative-div <?php echo (isset($testResultAttribute['result_type'][$key]) && !empty($testResultAttribute['result_type'][$key]) && $testResultAttribute['result_type'][$key] == 'qualitative') ? '' : 'hide'; ?>"
															id="qualitativeRow<?php echo $key; ?>">
															<td colspan="4">
																<table style="width:100%;"
																	class="table table-bordered table-striped clearfix">
																	<tr>
																		<th>Expected Result</th>
																		<th>Result Code</th>
																		<th><?php echo _translate("Analyzer Values"); ?></th>
																		<th>Sort Order</th>
																		<th><?php echo _translate("Critical"); ?></th>
																		<th>Action</th>
																	</tr>
																	<?php
																	$resultsInnerList = $testResultAttribute[$testResultAttribute['result_type'][$key]];
																	if (isset($resultsInnerList) && !empty($resultsInnerList)) {
																		$n = count($resultsInnerList);
																		foreach ($resultsInnerList['expectedResult'][$key] as $ikey => $value) { ?>
																			<tr>
																				<td><input type="text"
																						value="<?php echo $esc($value); ?>"
																						name="resultConfig[qualitative][expectedResult][<?php echo $key; ?>][<?php echo $ikey; ?>]"
																						class="form-control qualitative-input-<?php echo $key; ?><?php echo $ikey; ?> input-sm"
																						placeholder="<?= _htmlTranslate("Enter the expected result"); ?>"
																						title="<?= _htmlTranslate("Enter the expected result"); ?>" /></td>
																				<td><input type="text"
																						value="<?php echo $esc($resultsInnerList['resultCode'][$key][$ikey] ?? null); ?>"
																						name="resultConfig[qualitative][resultCode][<?php echo $key; ?>][<?php echo $ikey; ?>]"
																						class="form-control qualitative-input-<?php echo $key; ?><?php echo $ikey; ?> input-sm"
																						placeholder="<?= _htmlTranslate("Enter the result code"); ?>"
																						title="<?= _htmlTranslate("Enter the result code"); ?>" /></td>
																				<td><?= $gtAnalyzerValuesInput($key, $ikey, $resultsInnerList['analyzerValues'][$key][$ikey] ?? '') ?></td>
																				<td><input type="text"
																						value="<?php echo $esc($resultsInnerList['sortOrder'][$key][$ikey] ?? null); ?>"
																						name="resultConfig[qualitative][sortOrder][<?php echo $key; ?>][<?php echo $ikey; ?>]"
																						class="form-control qualitative-input-<?php echo $key; ?><?php echo $ikey; ?> input-sm"
																						placeholder="<?= _htmlTranslate("Enter the sort order"); ?>"
																						title="<?= _htmlTranslate("Enter the sort order"); ?>" /></td>
																				<td><?= $gtCriticalSelect($key, $ikey, $resultsInnerList['critical'][$key][$ikey] ?? 'no') ?></td>
																				<td style="text-align:center;"><a
																						href="javascript:void(0);"
																						onclick="addQualitativeRow(this, <?= (int) $key; ?>,<?= (int) ($ikey + 1); ?>);"
																						class="btn btn-xs btn-info qualitative-insrow-<?php echo $key; ?><?php echo $ikey; ?>"><i
																							class="fa-solid fa-plus"></i></a>&nbsp;&nbsp;<a
																						href="javascript:void(0);"
																						onclick="removeQualitativeRow(this, <?= (int) $key; ?>, <?= (int) ($ikey + 1); ?>)"
																						class="btn btn-xs btn-danger"
																						title="Remove this row completely"
																						alt="Remove this row completely"><i
																							class="fa-solid fa-minus"></i></a></td>
																	</td>
																</tr>
															<?php }
																	} ?>
													</table>
												</td>
											</tr>
											<tr class="quantitative-div <?php echo (isset($testResultAttribute['result_type'][$key]) && !empty($testResultAttribute['result_type'][$key]) && $testResultAttribute['result_type'][$key] == 'quantitative') ? '' : 'hide'; ?>"
												id="quantitativeRow<?php echo $key; ?>">
												<td colspan="4">
													<table style="width:100%;"
														class="table table-bordered table-striped clearfix">
														<tr>
															<th>High Range</th>
															<th>Threshold Range</th>
															<th>Low Range</th>
														</tr>
														<tr>
															<td>
																<input type="text"
																	value="<?php echo $esc($resultsInnerList['high_range'][$key] ?? null); ?>"
																	name="resultConfig[quantitative][high_range][<?php echo $key; ?>]"
																	class="form-control quantitative-input-<?php echo $key; ?>1 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the high value"); ?>"
																	title="<?= _htmlTranslate("Enter the high value"); ?>" />
															</td>
															<td>
																<input type="text"
																	value="<?php echo $esc($resultsInnerList['threshold_range'][$key] ?? null); ?>"
																	name="resultConfig[quantitative][threshold_range][<?php echo $key; ?>]"
																	class="form-control quantitative-input-<?php echo $key; ?>1 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the threshold value"); ?>"
																	title="<?= _htmlTranslate("Enter the threshold value"); ?>" />
															</td>
															<td>
																<input type="text"
																	value="<?php echo $esc($resultsInnerList['low_range'][$key] ?? null); ?>"
																	name="resultConfig[quantitative][low_range][<?php echo $key; ?>]"
																	class="form-control quantitative-input-<?php echo $key; ?>1 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the low value"); ?>"
																	title="<?= _htmlTranslate("Enter the low value"); ?>" />
															</td>
														</tr>
													</table>
												</td>
											</tr>
									</table>
									</td>
									<td style=" text-align:center;vertical-align: middle;">
										<a href="javascript:void(0);" onclick="addTbRow(this);" class="btn btn-xs btn-info"><i
												class="fa-solid fa-plus"></i></a>&nbsp;&nbsp;<a href="javascript:void(0);"
											onclick="removeRow(this)" class="btn btn-xs btn-danger"
											title="Remove this row completely" alt="Remove this row completely"><i
												class="fa-solid fa-minus"></i></a>
									</td>
									</tr>

								<?php } ?>

							<?php } else { ?>
								<tr class="result-type">
									<td>
										<table style="width: 100%;margin: 0 auto;" border="1"
											class="table table-bordered table-striped clearfix">
											<tr>
								<td style="width:20%;"><lable class="form-label-control"><?php echo _htmlTranslate("Test Methods"); ?> <span class="mandatory">*</span></lable></td>
								<td colspan="3" style="width:80%;"><?= $gtRenderMethodPicker(1, $testResultAttribute['methods'][1] ?? []) ?></td>
							</tr>
							<?= $gtAnalyzerNamesRow(1, '') ?>
							<tr>
												<td class="hide firstSubTest" style="width:20%;">
													<lable for="resultSubGroup1" class="form-label-control">Enter the test
														name</lable>
												</td>
												<td class="hide firstSubTest" style="width:30%;">
													<input type="text" name="resultConfig[sub_test_name][1]"
														id="resultSubGroup1"
														class="form-control input-sm firstSubTest-input"
														placeholder="<?php echo _htmlTranslate("Result / assay name, e.g. RT-PCR"); ?>"
														title="<?= _htmlTranslate("Enter the sub-test name for row 1"); ?>" />
												</td>
												<td style="width:20%;">
													<lable for="testType1" class="form-label-control">Select Result Type
													</lable>
												</td>
												<td style="width:30%;">
													<select type="text" name="resultConfig[result_type][1]" id="testType1"
														class="form-control input-sm"
														title="<?= _htmlTranslate("Select the result type"); ?>"
														onchange="setResultType(this.value, 1)">
														<option value=""> <?= _translate("-- Select --"); ?> </option>
														<option value="qualitative"><?= _translate("Qualitative"); ?>
														</option>
														<option value="quantitative"><?= _translate("Quantitative"); ?>
														</option>
													</select>
												</td>
											</tr>
											<tr class="qualitative-div hide" id="qualitativeRow1">
												<td colspan="4">
													<table style="width:100%;"
														class="table table-bordered table-striped clearfix">
														<tr>
															<th>Expected Result</th>
															<th>Result Code</th>
															<th><?php echo _translate("Analyzer Values"); ?></th>
															<th>Sort Order</th>
															<th><?php echo _translate("Critical"); ?></th>
															<th>Action</th>
														</tr>
														<tr>
															<td>
																<input type="text"
																	name="resultConfig[qualitative][expectedResult][1][1]"
																	class="form-control qualitative-input-11 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the expected result"); ?>"
																	title="<?= _htmlTranslate("Enter the expected result"); ?>" />
															</td>
															<td>
																<input type="text"
																	name="resultConfig[qualitative][resultCode][1][1]"
																	class="form-control qualitative-input-11 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the result code"); ?>"
																	title="<?= _htmlTranslate("Enter the result code"); ?>" />
															</td>
															<td><?= $gtAnalyzerValuesInput(1, 1, '') ?></td>
															<td>
																<input type="text"
																	name="resultConfig[qualitative][sortOrder][1][1]"
																	class="form-control qualitative-input-11 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the sort order"); ?>"
																	title="<?= _htmlTranslate("Enter the sort order"); ?>" />
															</td>
															<td><?= $gtCriticalSelect(1, 1, 'no') ?></td>
															<td style="text-align:center;">
																<a href="javascript:void(0);"
																	onclick="addQualitativeRow(this, 1,2);"
																	class="btn btn-xs btn-info qualitative-insrow-11"><i
																		class="fa-solid fa-plus"></i></a>
															</td>
														</tr>
													</table>
												</td>
											</tr>
											<tr class="quantitative-div hide" id="quantitativeRow1">
												<td colspan="4">
													<table style="width:100%;"
														class="table table-bordered table-striped clearfix">
														<tr>
															<th>High Range</th>
															<th>Threshold Range</th>
															<th>Low Range</th>
														</tr>
														<tr>
															<td>
																<input type="text"
																	name="resultConfig[quantitative][high_range][1]"
																	class="form-control quantitative-input-11 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the high value"); ?>"
																	title="<?= _htmlTranslate("Enter the high value"); ?>" />
															</td>
															<td>
																<input type="text"
																	name="resultConfig[quantitative][threshold_range][1]"
																	class="form-control quantitative-input-11 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the threshold value"); ?>"
																	title="<?= _htmlTranslate("Enter the threshold value"); ?>" />
															</td>
															<td>
																<input type="text"
																	name="resultConfig[quantitative][low_range][1]"
																	class="form-control quantitative-input-11 input-sm"
																	placeholder="<?= _htmlTranslate("Enter the low value"); ?>"
																	title="<?= _htmlTranslate("Enter the low value"); ?>" />
															</td>
														</tr>
													</table>
												</td>
											</tr>
										</table>
									</td>
									<td style=" text-align:center;vertical-align: middle;">
										<a href="javascript:void(0);" onclick="addTbRow(this);"
											class="btn btn-xs btn-info"><i class="fa-solid fa-plus"></i></a>
									</td>
								</tr>
							<?php } ?>
							</tbody>
							</table>
						</div>
					</div>

					<!-- /.box-body -->
					<div class="box-footer">
						<a class="btn btn-primary" href="javascript:void(0);"
							onclick="validateNow();return false;"><?php echo _translate("Submit"); ?></a>
						<a href="test-type.php" class="btn btn-default"> <?php echo _translate("Cancel"); ?></a>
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
	tableRowId = <?php echo $i + 1; ?>;
	var sampleCounter = 1;
	var otherSectionNames = [];

	function addNewSection(section, rowId) {
		if (section != "" && ($.inArray(section, otherSectionNames) == -1))
			otherSectionNames.push(section);
	}

	function suggestSections() {
		Suggestions.attach('.auto-complete-tbx', function (text) {
			return otherSectionNames.filter(function (name) {
				return name.toLowerCase().includes(text.toLowerCase());
			});
		});
	}

	$(document).ready(function () {
		addOtherSection();
		<?php if ($eCount > 0) { ?>
			generateRandomFieldId('1');
		<?php } ?>
		suggestSections();
		$(".fieldCode").each(function () {
			if ($(this).val() == "") {
				let attributenumber = $(this).data('attributenumber');
				if ($("#fieldName" + attributenumber).val() != "") {
					$(this).val(Utilities.toSnakeCase($("#fieldName" + attributenumber).val()));
				}
			}

		});


		$('input').tooltip();
		toggleResultUnit();
		$(document).on('change', 'select[name^="resultConfig[result_type]"]', toggleResultUnit);

		// Auto-generate the field code from the field name as it is typed, until the
		// code is edited directly (or it already has a value).
		$('.fieldCode').each(function () {
			if ($(this).val() !== '') {
				$(this).data('codeTouched', true);
			}
		});
		$(document).on('focusout', '.fieldName', function () {
			var $code = $(this).closest('tr').find('.fieldCode').first();
			if ($code.length && !$code.data('codeTouched')) {
				$code.val(Utilities.toSnakeCase(this.value));
			}
		});
		$(document).on('input', '.fieldCode', function () {
			$(this).data('codeTouched', true);
		});
		// Existing field codes are locked -- they are the shared identifier that
		// links a field to prior samples and to the same field on other test types.
		// Double-click to deliberately change one (e.g. fix a typo, or align codes).
		$(document).on('dblclick', '.fieldCode[readonly]', function () {
			if (confirm('This field code is already in use as a shared identifier across samples and test types. Changing it can break data reuse. Change it anyway?')) {
				$(this).prop('readonly', false).data('codeTouched', true).focus();
			}
		});
		checkResultType();
		$("#sampleType").select2({
			width: '100%',
			placeholder: "<?php echo _jsTranslate("Select Sample Type"); ?>"
		});
		$("#testingReason").select2({
			placeholder: "<?php echo _jsTranslate("Select Testing Reason"); ?>"
		});
		$("#testFailureReason").select2({
			placeholder: "<?php echo _jsTranslate("Select Test Failure Reason"); ?>"
		});
		$("#rejectionReason").select2({
			placeholder: "<?php echo _jsTranslate("Select Rejection Reason"); ?>"
		});
		$("#symptoms").selectize({
			placeholder: "<?php echo _jsTranslate("Select Symptoms"); ?>"
		});
		$("#testResultUnit").selectize({
			plugins: ["restore_on_backspace", "remove_button", "clear_button"],
		});

		$(document).on('click', '.remove-tag', function () {
			htmlVal = ($(this).parent().html());
			htmlVal = htmlVal.replace('<span class="remove-tag">x</span>', '');
			prevVal = $(this).parent().parent().prev(".fdropDown").val();
			curVal = prevVal.replace(htmlVal + ',', "");
			$(this).parent().parent().prev(".fdropDown").val(curVal);
			$(this).parent().remove();
		});

		$('.gtMethodPicker').each(function () { gtInitMethodPicker(this); });

		let ajaxSelect = ["testMethod", "testCategory", "testingReason", "testFailureReason", "rejectionReason"];
		let _p = ["test methods", "test categories", "testing reason", "test failure reason", "rejection reason"];
		let _fi = ["test_method_id", "test_category_id", "test_reason_id", "test_failure_reason_id", "rejection_reason_id"];
		let _f = ["test_method_name", "test_category_name", "test_reason", "test_failure_reason", "rejection_reason_name"];
		let _t = ["r_generic_test_methods", "r_generic_test_categories", "r_generic_test_reasons", "r_generic_test_failure_reasons", "r_generic_sample_rejection_reasons"];
		let _as = ["test_method_status", "test_category_status", "test_reason_status", "test_failure_reason_status", "rejection_reason_status"];

		$(ajaxSelect).each(function (index, item) {
			$("#" + item).select2({
				placeholder: "Select " + _p[index],
				minimumInputLength: 0,
				width: '100%',
				allowClear: true,
				id: function (bond) {
					return bond._id;
				},
				ajax: {
					placeholder: "Type one or more character to search",
					url: "/includes/get-data-list-for-generic.php",
					dataType: 'json',
					delay: 250,
					data: function (params) {
						return {
							status: _as[index],
							fieldId: _fi[index],
							fieldName: _f[index],
							tableName: _t[index],
							q: params.term, // search term
							page: params.page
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
		});
	});

	function addOtherSection() {
		$(".auto-complete-tbx").each(function () {
			if ($(this).val() != "" && ($.inArray($(this).val(), otherSectionNames) == -1))
				otherSectionNames.push($(this).val());
		});
	}

	function showTags(e, obj, cls) {
		let options = new Array();
		if (e.key === ',' || e.key === 'Enter') {
			var val = obj.value;
			if (val.length > 0) {
				var tag = val.split(',')[0].trim();
				$('.container' + cls).append('<div class="tag">' + tag + '<span class="remove-tag">x</span></div>');
				options.push(tag);
				obj.value = "";
				//obj.removeClass('isRequired');
			}

		}
		//console.log(options);
		for (let i = 0; i < options.length; i++) {
			$('#fdropDown' + cls).val($('#fdropDown' + cls).val() + options[i] + ',');

		}
	}

	function validateNow() {
		flag = deforayValidator.init({
			formId: 'testTypeForm'
		});

		if (flag && !gtAllGroupsHaveMethod()) { flag = false; }
		if (flag && !gtAnalyzerNamesAreClear()) { flag = false; }

		if (flag) {
			$.blockUI();
			document.getElementById('testTypeForm').submit();
		}
	}

	function insRow() {
		rl = document.getElementById("attributeTable").rows.length;
		var a = document.getElementById("attributeTable").insertRow(rl);
		a.setAttribute("style", "display:none");
		var b = a.insertCell(0);
		var c = a.insertCell(1);
		var d = a.insertCell(2);
		var e = a.insertCell(3);
		var f = a.insertCell(4);
		var g = a.insertCell(5);
		var h = a.insertCell(6);

		h.setAttribute("align", "center");
		h.setAttribute("style", "vertical-align:middle");

		b.innerHTML = '<input type="text" name="fieldName[]" id="fieldName' + tableRowId + '" data-attributenumber="' + tableRowId + '" class="isRequired fieldName form-control" placeholder="<?php echo _jsTranslate('Field Name'); ?>" title="<?php echo _jsTranslate('Enter field name'); ?>" onblur="checkDuplication(this, \'fieldName\');" /><input type="text" name="fieldCode[]" id="fieldCode' + tableRowId + '" data-attributenumber="' + tableRowId + '" class="form-control input-sm fieldCode isRequired dataClass" placeholder="<?php echo _jsTranslate("Field Code"); ?>" title="<?php echo _jsTranslate("Auto-filled from the field name"); ?>" onblur="checkDuplication(this, \'fieldCode\');" onchange="this.value=Utilities.toSnakeCase(this.value)" style="margin-top:6px;font-size:11px;color:#5a636b;" /><input type="hidden" name="fieldId[]" id="fieldId' + tableRowId + '" />';
		c.innerHTML = '<select class="form-control isRequired" name="fieldType[]" id="fieldType' + tableRowId + '" title="<?php echo _jsTranslate('Select the field type'); ?>" onchange="changeField(this, ' + tableRowId + ')"><option value=""> <?php echo _jsTranslate("-- Select --"); ?> </option><option value="number"><?php echo _jsTranslate("Number"); ?></option><option value="text"><?php echo _jsTranslate("Text"); ?></option><option value="date"><?php echo _jsTranslate("Date"); ?></option><option value="dropdown"><?php echo _jsTranslate("Dropdown"); ?></option><option value="multiple"><?php echo _jsTranslate("Multiselect Dropdown"); ?></option></select><div class="tag-input dropDown' + tableRowId + '" style="display:none;"><input type="text" name="dropDown[]" id="dropDown' + tableRowId + '" onkeyup="showTags(event,this,' + tableRowId + ')" class="tag-input-field form-control" placeholder="<?php echo _jsTranslate('Enter options...'); ?>" title="<?php echo _jsTranslate('Enter the options'); ?>" /><input type="hidden" class="fdropDown" id="fdropDown' + tableRowId + '" name="fdropDown[]" /><div class="tag-container container' + tableRowId + '"></div></div>';
		d.innerHTML = '<select class="form-control isRequired" name="mandatoryField[]" id="mandatoryField' + tableRowId + '" title="<?php echo _jsTranslate('Select whether it is mandatory'); ?>"><option value="yes"><?php echo _jsTranslate("Yes"); ?></option><option value="no" selected><?php echo _jsTranslate("No"); ?></option></select>';
		e.innerHTML = '<select class="form-control" name="showOnReport[]" id="showOnReport' + tableRowId + '" title="<?php echo _jsTranslate('Show on result PDF'); ?>"><option value="no" selected><?php echo _jsTranslate("No"); ?></option><option value="yes"><?php echo _jsTranslate("Yes"); ?></option></select>';
		f.innerHTML = '<select class="form-control isRequired" name="section[]" id="section' + tableRowId + '" title="<?php echo _jsTranslate('Select the section'); ?>" onchange="checkSection(' + tableRowId + ')"><option value=""> <?php echo _jsTranslate("-- Select --"); ?> </option><option value="facilitySection"><?php echo _jsTranslate("Facility"); ?></option><option value="patientSection"><?php echo _jsTranslate("Patient"); ?></option><option value="specimenSection"><?php echo _jsTranslate("Specimen"); ?></option><option value="caseInformation"><?php echo _jsTranslate("Case Information"); ?></option><option value="labSection"><?php echo _jsTranslate("Lab"); ?></option><option value="otherSection"><?php echo _jsTranslate("Other"); ?></option></select><input type="text" name="sectionOther[]" id="sectionOther' + tableRowId + '" class="form-control auto-complete-tbx" onchange="addNewSection(this.value)" placeholder="<?php echo _jsTranslate("Section Other"); ?>" title="<?php echo _jsTranslate("Enter section other"); ?>" style="display:none;"/>';
		g.innerHTML = '<input type="text" name="fieldOrder[]" id="fieldOrder' + tableRowId + '" class="form-control forceNumeric" placeholder="<?php echo _jsTranslate("Order"); ?>" title="<?php echo _jsTranslate("Enter field order"); ?>" />';
		h.innerHTML = '<a class="btn btn-xs btn-primary" href="javascript:void(0);" onclick="insRow();"><em class="fa-solid fa-plus"></em></a>&nbsp;&nbsp;<a class="btn btn-xs btn-default" href="javascript:void(0);" onclick="removeAttributeRow(this.parentNode.parentNode);"><em class="fa-solid fa-minus"></em></a>';
		$(a).fadeIn(800);

		suggestSections();

		generateRandomFieldId(tableRowId);
		tableRowId++;
	}

	function removeAttributeRow(el) {
		$(el).fadeOut("slow", function () {
			el.parentNode.removeChild(el);
			rl = document.getElementById("attributeTable").rows.length;
			if (rl == 0) {
				insRow();
			}
		});
	}

	function checkDuplication(obj, name) {
		dublicateObj = document.getElementsByName(name + "[]");
		for (m = 0; m < dublicateObj.length; m++) {
			if (obj.value != '' && obj.id != dublicateObj[m].id && obj.value == dublicateObj[m].value) {
				alert('Duplicate value not allowed');
				$('#' + obj.id).val('');
			}
		}
	}

	function checkResultType() {
		resultType = $("#resultType").val();
		if (resultType == 'qualitative') {
			$("#qualitativeDiv").show();
			$(".quantitativeDiv").hide();
			$(".qualitativeResult").addClass("isRequired");
			$(".quantitativeResult").removeClass("isRequired");
			$('.quantitativeResult').each(function () {
				$(this).val('');
			});
		} else if (resultType == 'quantitative') {
			$("#qualitativeDiv").hide();
			$(".quantitativeDiv").show();
			$(".qualitativeResult").removeClass("isRequired");
			$(".quantitativeResult").addClass("isRequired");
			$("#qualitativeResult").val('');
		} else {
			$("#qualitativeDiv, .quantitativeDiv").hide();
			$(".qualitativeResult, .quantitativeResult").removeClass("isRequired");
			$("#qualitativeResult, .quantitativeResult").val('');
			$('.quantitativeResult').each(function () {
				$(this).val('');
			});
		}
	}

	function checkSection(rowId) {
		sectionVal = $("#section" + rowId).val();
		if (sectionVal == "otherSection") {
			$("#sectionOther" + rowId).addClass("isRequired");
			$("#sectionOther" + rowId).show();
		} else {
			$("#sectionOther" + rowId).hide();
			$("#sectionOther" + rowId).removeClass("isRequired");
			$("#sectionOther" + rowId).val('');
			addOtherSection();
		}
	}

	function generateRandomFieldId(rowId) {
		$("#fieldId" + rowId).val("_" + Utilities.generateRandomString(16));
	}

	function changeField(obj, i) {
		(obj.value == 'dropdown' || obj.value == 'multiple') ? ($('.dropDown' + i).show()) : ($('.dropDown' + i).hide(), $('#dropDown' + i).removeClass('isRequired'));
	}

	function alphanumericValidation(shortCode) {
		/*var regEx = /^[0-9a-zA-Z]+$/;
		if (shortCode.match(regEx)) {
			return true;
		} else {
			alert("Please enter letters and numbers only in short code.");
			return false;
		}*/
		// Convert to uppercase
		shortCode = shortCode.toUpperCase();

		// Remove all special characters and spaces, except hyphens
		shortCode = shortCode.replace(/[^A-Z0-9-]/g, '');

		$('#testShortCode').val(shortCode);
	}

	// Yes/No select that marks a qualitative answer as a critical result (flagged on the result PDF).
	function gtCriticalSelect(group, option) {
		return '<select name="resultConfig[qualitative][critical][' + group + '][' + option + ']" class="form-control input-sm" title="<?= _jsTranslate("Mark this answer as a critical result. The result PDF flags it."); ?>">' +
			'<option value="no" selected="selected"><?= _jsTranslate("No"); ?></option>' +
			'<option value="yes"><?= _jsTranslate("Yes"); ?></option></select>';
	}

	function gtAnalyzerNamesRow(group) {
		return '<tr><td style="width:20%;"><label for="analyzerNames' + group + '" class="form-label-control" style="font-weight:normal;"><?= _jsTranslate("Analyzer Test Names"); ?></label></td><td colspan="3" style="width:80%;">' +
			'<input type="text" name="resultConfig[analyzer_names][' + group + ']" id="analyzerNames' + group + '" class="form-control input-sm gtAnalyzerNames" placeholder="<?= _jsTranslate("Example: HPV16, HPV 16"); ?>" />' +
			'<small class="help-block" style="margin-bottom:0;"><?= _jsTranslate("What the analyzer calls this test, so InteLIS can record its results. Separate several names with commas. Leave empty if results are typed in."); ?></small></td></tr>';
	}

	function gtAnalyzerValuesInput(group, option) {
		return '<input type="text" name="resultConfig[qualitative][analyzerValues][' + group + '][' + option + ']" class="form-control input-sm" placeholder="<?= _jsTranslate("Example: POS, DETECTED"); ?>" title="<?= _jsTranslate("What the analyzer sends for this answer. Separate several values with commas."); ?>" />';
	}

	// Why analyzer results could not be recorded with these groups, and in which one:
	// a group with analyzer names records its results under its one method, which no
	// other group has, and a name belongs to one group. Null when nothing is wrong.
	function gtAnalyzerProblem(groups) {
		var seen = {};
		for (var i = 0; i < groups.length; i++) {
			var names = groups[i].names.split(/[,;]/).map(function (name) {
				return name.replace(/\s+/g, ' ').trim().toLowerCase();
			}).filter(Boolean);
			if (names.length > 0 && groups[i].methods.length !== 1) {
				return { problem: 'method', group: i };
			}
			for (var g = 0; names.length > 0 && g < groups.length; g++) {
				if (g !== i && groups[g].methods.indexOf(groups[i].methods[0]) !== -1) {
					return { problem: 'shared', group: i };
				}
			}
			for (var j = 0; j < names.length; j++) {
				var key = 'name:' + names[j];
				if (seen[key] !== undefined && seen[key] !== i) {
					return { problem: 'name', group: i };
				}
				seen[key] = i;
			}
		}
		return null;
	}

	function gtAnalyzerNamesAreClear() {
		var inputs = $('.gtAnalyzerNames').get();
		var found = gtAnalyzerProblem(inputs.map(function (input) {
			return {
				names: input.value,
				methods: $(input).closest('.result-type').find('.gtmp-list input[type="checkbox"]:checked').map(function () { return this.value; }).get()
			};
		}));
		$(inputs).css('border-color', '');
		if (found === null) {
			return true;
		}
		var msg = {
			method: "<?= _jsTranslate("A result group with Analyzer Test Names can have only one Test Method. Put each method in its own result group."); ?>",
			shared: "<?= _jsTranslate("Another result group has the same Test Method. A result group with Analyzer Test Names needs a Test Method of its own."); ?>",
			name: "<?= _jsTranslate("Two result groups have the same Analyzer Test Name. Each name can be in only one group."); ?>"
		}[found.problem];
		if (typeof toastr !== 'undefined') { toastr.error(msg); } else { alert(msg); }
		$(inputs[found.group]).css('border-color', '#dd4b39');
		inputs[found.group].scrollIntoView({ behavior: 'smooth', block: 'center' });
		return false;
	}

	// The next unused result group key, from the field names on the page. It was
	// counted from the request fields, so a new group could take a saved group's key
	// and replace its settings on saving.
	function nextResultGroup(names) {
		var prefix = 'resultConfig[result_type][';
		return names.reduce(function (next, name) {
			var group = name.indexOf(prefix) === 0 ? parseInt(name.slice(prefix.length), 10) : NaN;
			return !isNaN(group) && group >= next ? group + 1 : next;
		}, 1);
	}

	// The next unused answer key in a result group, from the field names on the
	// page. The key came from the clicked row plus one, so adding an answer below
	// any but the last gave the new row the next answer's names, and on saving
	// only one of the two answers was kept.
	function nextQualitativeOption(names, group) {
		var prefix = 'resultConfig[qualitative][expectedResult][' + group + '][';
		var next = 1;
		names.forEach(function (name) {
			if (name.indexOf(prefix) !== 0) {
				return;
			}
			var option = parseInt(name.slice(prefix.length), 10);
			if (!isNaN(option) && option >= next) {
				next = option + 1;
			}
		});
		return next;
	}

	function addQualitativeRow(obj, row1, row2) {
		$(obj).attr('disabled', true);
		row2 = nextQualitativeOption($('input[name^="resultConfig[qualitative][expectedResult][' + row1 + ']["]').map(function () {
			return this.name;
		}).get(), row1);
		var html = '<tr align="center"> \
			<td>\
				<input type="text" name="resultConfig[qualitative][expectedResult][' + row1 + '][' + row2 + ']" class="form-control qualitative-input-' + row1 + row2 + ' input-sm" placeholder="<?= _jsTranslate("Enter the expected result"); ?>" title="<?= _jsTranslate("Enter the expected result"); ?>" />\
			</td>\
			<td>\
				<input type="text" name="resultConfig[qualitative][resultCode][' + row1 + '][' + row2 + ']" class="form-control qualitative-input-' + row1 + row2 + ' input-sm" placeholder="<?= _jsTranslate("Enter the result code"); ?>" title="<?= _jsTranslate("Enter the result code"); ?>" />\
			</td>\
			<td>' + gtAnalyzerValuesInput(row1, row2) + '</td>\
			<td>\
				<input type="text" name="resultConfig[qualitative][sortOrder][' + row1 + '][' + row2 + ']" class="form-control qualitative-input-' + row1 + row2 + ' input-sm" placeholder="<?= _jsTranslate("Enter the sort order"); ?>" title="<?= _jsTranslate("Enter the sort order"); ?>" />\
			</td>\
			<td>' + gtCriticalSelect(row1, row2) + '</td>\
			<td><a href="javascript:void(0);" onclick="addQualitativeRow(this, ' + row1 + ',' + (row2 + 1) + ');" class="btn btn-xs btn-info qualitative-insrow-' + row1 + row2 + '"><i class="fa-solid fa-plus"></i></a>&nbsp;&nbsp;<a  href="javascript:void(0);" onclick="removeQualitativeRow(this, ' + row1 + ', ' + (row2 - 1) + ')" class="btn btn-xs btn-danger"  title="Remove this row completely" alt="Remove this row completely"><i class="fa-solid fa-minus"></i></a></td> \
		</tr>'
		$(obj.parentNode.parentNode).after(html);
	}

	function addTbRow(obj) {
		$('.firstSubTest').removeClass('hide');
		$('#resultSubGroup1').addClass('isRequired');
		$('.firstSubTest-input').val('');
		sampleCounter = nextResultGroup($('[name^="resultConfig[result_type]["]').map(function () { return this.name; }).get());
		var html = '<tr class="result-type">\
				<td>\
					<table style="width: 100%;margin: 0 auto;" border="1" class="table table-bordered table-striped clearfix">\
						<tr>\
								<td style="width:20%;"><lable class="form-label-control"><?php echo _jsTranslate("Test Methods"); ?></lable></td>\
								<td colspan="3" style="width:80%;"><div class="gtMethodPicker" data-group="' + sampleCounter + '"></div></td>\
							</tr>' + gtAnalyzerNamesRow(sampleCounter) + '\
							<tr>\
							<td style="width:20%;"><lable for="resultSubGroup' + sampleCounter + '" class="form-label-control"><?php echo _jsTranslate("Result name"); ?></lable></td>\
							<td style="width:30%;">\
								<input type="text" name="resultConfig[sub_test_name][' + sampleCounter + ']"id="resultSubGroup' + sampleCounter + '" class="form-control isRequired input-sm" placeholder="<?php echo _jsTranslate("Result / assay name, e.g. RT-PCR"); ?>" title="Enter the sub-test name for row ' + sampleCounter + '"/>\
							</td>\
							<td style="width:20%;"><lable for="testType' + sampleCounter + '" class="form-label-control">Select result type</lable></td>\
							<td style="width:30%;">\
								<select type="text" name="resultConfig[result_type][' + sampleCounter + ']"id="testType' + sampleCounter + '" class="form-control isRequired input-sm" title="<?= _jsTranslate("Select the result type"); ?>" onchange="setResultType(this.value, ' + sampleCounter + ')">\
									<option value=""> <?= _jsTranslate("-- Select --"); ?> </option>\
									<option value="qualitative"><?= _jsTranslate("Qualitative"); ?></option>\
									<option value="quantitative"><?= _jsTranslate("Quantitative"); ?></option>\
								</select>\
							</td>\
						</tr>\
						<tr class="qualitative-div hide" id="qualitativeRow' + sampleCounter + '">\
							<td colspan="4">\
								<table style="width:100%;" class="table table-bordered table-striped clearfix">\
									<tr>\
										<th>Expected Result</th>\
										<th>Result Code</th>\
										<th><?= _jsTranslate("Analyzer Values"); ?></th>\
										<th>Sort Order</th>\
										<th><?= _jsTranslate("Critical"); ?></th>\
										<th>Action</th>\
									</tr>\
									<tr>\
										<td>\
											<input type="text" name="resultConfig[qualitative][expectedResult][' + sampleCounter + '][1]" class="form-control qualitative-input-' + sampleCounter + '1 input-sm" placeholder="<?= _jsTranslate("Enter the expected result"); ?>" title="<?= _jsTranslate("Enter the expected result"); ?>" />\
										</td>\
										<td>\
											<input type="text" name="resultConfig[qualitative][resultCode][' + sampleCounter + '][1]" class="form-control qualitative-input-' + sampleCounter + '1 input-sm" placeholder="<?= _jsTranslate("Enter the result code"); ?>" title="<?= _jsTranslate("Enter the result code"); ?>" />\
										</td>\
										<td>' + gtAnalyzerValuesInput(sampleCounter, 1) + '</td>\
										<td>\
											<input type="text" name="resultConfig[qualitative][sortOrder][' + sampleCounter + '][1]" class="form-control qualitative-input-' + sampleCounter + '1 input-sm" placeholder="<?= _jsTranslate("Enter the sort order"); ?>" title="<?= _jsTranslate("Enter the sort order"); ?>" />\
										</td>\
										<td>' + gtCriticalSelect(sampleCounter, 1) + '</td>\
										<td style="text-align:center;">\
											<a href="javascript:void(0);" onclick="addQualitativeRow(this, ' + sampleCounter + ', 2);" class="btn btn-xs btn-info qualitative-insrow-' + sampleCounter + '1"><i class="fa-solid fa-plus"></i></a>\
										</td>\
									</tr>\
								</table>\
							</td>\
						</tr>\
						<tr class="quantitative-div hide" id="quantitativeRow' + sampleCounter + '" class="table table-bordered table-striped clearfix">\
							<td colspan="4">\
								<table style="width:100%;" class="table table-bordered table-striped clearfix">\
									<tr>\
										<th>High Range</th>\
										<th>Threshold Range</th>\
										<th>Low Range</th>\
									</tr>\
									<tr>\
										<td>\
											<input type="text" name="resultConfig[quantitative][high_range][' + sampleCounter + ']" class="form-control quantitative-input-' + sampleCounter + '1 input-sm" placeholder="<?= _jsTranslate("Enter the high value"); ?>" title="<?= _jsTranslate("Enter the high value"); ?>" />\
										</td>\
										<td>\
											<input type="text" name="resultConfig[quantitative][threshold_range][' + sampleCounter + ']" class="form-control quantitative-input-' + sampleCounter + '1 input-sm" placeholder="<?= _jsTranslate("Enter the threshold value"); ?>" title="<?= _jsTranslate("Enter the threshold value"); ?>" />\
										</td>\
										<td>\
											<input type="text" name="resultConfig[quantitative][low_range][' + sampleCounter + ']" class="form-control quantitative-input-' + sampleCounter + '1 input-sm" placeholder="<?= _jsTranslate("Enter the low value"); ?>" title="<?= _jsTranslate("Enter the low value"); ?>" />\
										</td>\
									</tr>\
								</table>\
							</td>\
						</tr>\
					</table>\
				</td>\
				<td style=" text-align:center;vertical-align: middle;">\
					<a href="javascript:void(0);" onclick="addTbRow(this);" class="btn btn-xs btn-info"><i class="fa-solid fa-plus"></i></a>&nbsp;&nbsp;<a  href="javascript:void(0);" onclick="removeRow(this)" class="btn btn-xs btn-danger"  title="Remove this row completely" alt="Remove this row completely"><i class="fa-solid fa-minus"></i></a>\
				</td>\
			</tr>';
		$(obj.parentNode.parentNode).after(html);
		(function () { var c = document.querySelector('.gtMethodPicker[data-group="' + sampleCounter + '"]'); if (c) { gtBuildMethodPicker(c, sampleCounter); gtInitMethodPicker(c); } })();
	}

	function removeQualitativeRow(obj, row1, row2) {
		if (row2 <= 2) {
			$('.qualitative-insrow-' + row1 + row2).attr('disabled', false);
		}
		$(obj.parentNode.parentNode).fadeOut("normal", function () {
			$(this).remove();
		});
	}

	function removeRow(obj) {
		$(obj.parentNode.parentNode).fadeOut("normal", function () {
			$(this).remove();
			toggleResultUnit();
		});
	}

	function toggleResultUnit() {
		var hasQuant = $('select[name^="resultConfig[result_type]"]').filter(function () {
			return this.value === 'quantitative';
		}).length > 0;
		// Units only apply to quantitative results.
		$('#testResultUnitWrapper').toggle(hasQuant);
	}

	// ---- Result Group Test Methods picker (checkbox dropdown; posts methods[k][]) ----
	var gtAllMethods = <?php echo $gtAllMethodsJson; ?>;
	var gtmpSummaryTpl = "<?php echo _jsTranslate('%selected of %total selected'); ?>";
	var gtmpEmptyTpl = "<?php echo _jsTranslate('Select methods'); ?>";
	var gtmpPreviewLimit = 3;

	function gtMethodPickerSummary(container) {
		var boxes = Array.prototype.slice.call(container.querySelectorAll('.gtmp-list input[type="checkbox"]'));
		var checked = boxes.filter(function (c) { return c.checked; });
		var s = container.querySelector('.gtmp-summary');
		if (!s) { return; }
		if (checked.length === 0) {
			s.textContent = gtmpEmptyTpl;
			s.classList.add('gtmp-summary-empty');
			return;
		}
		s.classList.remove('gtmp-summary-empty');
		if (checked.length <= gtmpPreviewLimit) {
			// Few selected -> preview the actual method names.
			s.textContent = checked.map(function (c) {
				var sp = c.parentNode.querySelector('span');
				return sp ? sp.textContent : c.value;
			}).join(', ');
		} else {
			// Too many to read -> fall back to a count.
			s.textContent = gtmpSummaryTpl.replace('%selected', checked.length).replace('%total', boxes.length);
		}
	}

	// Fill a freshly added (empty) picker with all methods, unchecked.
	function gtBuildMethodPicker(container, groupKey) {
		var name = 'resultConfig[methods][' + groupKey + '][]';
		container.innerHTML =
			'<button type="button" class="form-control input-sm gtmp-toggle" aria-haspopup="listbox" aria-expanded="false">'
			+ '<span class="gtmp-summary"></span><span class="gtmp-caret">&#9662;</span></button>'
			+ '<div class="gtmp-panel" hidden>'
			+ '<input type="text" class="form-control input-sm gtmp-search" placeholder="<?php echo _jsTranslate('Search methods...'); ?>" autocomplete="off">'
			+ '<div class="gtmp-actions"><a href="javascript:void(0);" class="gtmp-all"><?php echo _jsTranslate('Select all'); ?></a>'
			+ '<span class="gtmp-sep">|</span><a href="javascript:void(0);" class="gtmp-clear"><?php echo _jsTranslate('Clear all'); ?></a></div>'
			+ '<div class="gtmp-list"></div></div>';
		var list = container.querySelector('.gtmp-list');
		gtAllMethods.forEach(function (m) {
			var label = document.createElement('label');
			label.className = 'gtmp-option';
			var cb = document.createElement('input');
			cb.type = 'checkbox'; cb.name = name; cb.value = m.id;
			var span = document.createElement('span'); span.textContent = m.name;
			label.appendChild(cb); label.appendChild(span);
			list.appendChild(label);
		});
	}

	// Wire one picker's toggle / search / bulk / summary. Idempotent per container.
	function gtInitMethodPicker(container) {
		if (!container || container.getAttribute('data-gtmp-ready') === '1') { return; }
		container.setAttribute('data-gtmp-ready', '1');
		var toggle = container.querySelector('.gtmp-toggle');
		var panel = container.querySelector('.gtmp-panel');
		var search = container.querySelector('.gtmp-search');
		var list = container.querySelector('.gtmp-list');
		if (!toggle || !panel || !list) { return; }
		function boxes() { return Array.prototype.slice.call(list.querySelectorAll('input[type="checkbox"]')); }
		function visible() { return boxes().filter(function (c) { return c.closest('.gtmp-option').style.display !== 'none'; }); }
		function setOpen(open) { panel.hidden = !open; toggle.setAttribute('aria-expanded', open ? 'true' : 'false'); if (open && search) { search.focus(); } }
		toggle.addEventListener('click', function (e) { e.stopPropagation(); setOpen(panel.hidden); });
		document.addEventListener('click', function (e) { if (!container.contains(e.target)) { setOpen(false); } });
		document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { setOpen(false); } });
		if (search) {
			search.addEventListener('input', function () {
				var q = this.value.toLowerCase();
				boxes().forEach(function (c) { var o = c.closest('.gtmp-option'); o.style.display = o.textContent.toLowerCase().indexOf(q) > -1 ? '' : 'none'; });
			});
		}
		var all = container.querySelector('.gtmp-all'), clr = container.querySelector('.gtmp-clear');
		if (all) { all.addEventListener('click', function () { visible().forEach(function (c) { c.checked = true; }); gtMethodPickerSummary(container); }); }
		if (clr) { clr.addEventListener('click', function () { visible().forEach(function (c) { c.checked = false; }); gtMethodPickerSummary(container); }); }
		list.addEventListener('change', function () { gtMethodPickerSummary(container); });
		gtMethodPickerSummary(container);
	}

	// Every Result Group must have at least one Test Method selected. The method
	// checkboxes replaced a required <select>, so enforce it here at submit time.
	function gtAllGroupsHaveMethod() {
		var ok = true, firstBad = null;
		document.querySelectorAll('.gtMethodPicker').forEach(function (c) {
			var any = c.querySelector('.gtmp-list input[type="checkbox"]:checked');
			var toggle = c.querySelector('.gtmp-toggle');
			if (!any) {
				ok = false;
				if (!firstBad) { firstBad = c; }
				if (toggle) { toggle.style.borderColor = '#dd4b39'; }
			} else if (toggle) {
				toggle.style.borderColor = '';
			}
		});
		if (!ok) {
			var msg = "<?php echo _jsTranslate('Please select at least one Test Method for every Result Group'); ?>";
			if (typeof toastr !== 'undefined') { toastr.error(msg); } else { alert(msg); }
			if (firstBad) { firstBad.scrollIntoView({ behavior: 'smooth', block: 'center' }); }
		}
		return ok;
	}

	function setResultType(id, row) {
		if (id == 'qualitative') {
			$('.quantitative-input' + row).removeClass('isRequired');
			$('#qualitativeRow' + row).removeClass('hide');
			$('.qualitative-input' + row).addClass('isRequired');
			$('#quantitativeRow' + row).addClass('hide');
		} else if (id == 'quantitative') {
			$('.qualitative-input' + row).removeClass('isRequired');
			$('#quantitativeRow' + row).removeClass('hide');
			$('.quantitative-input' + row).addClass('isRequired');
			$('#qualitativeRow' + row).addClass('hide');
		}
	}
</script>

<?php
$pageLibraries = ['selectize'];
require_once APPLICATION_PATH . '/footer.php';
