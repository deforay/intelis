<?php

/**
 * Import a Custom Test (test type) that was exported from another instance.
 *
 * Flow:
 *   1. GET  -> show a small upload form.
 *   2. POST (multipart with the exported .json) -> resolve every referenced
 *      entity (category, sample types, methods, reasons, units, symptoms) to a
 *      LOCAL id, creating any that don't exist yet, then render the same
 *      pre-filled form used by "Clone". The user reviews/edits and clicks
 *      Submit, which runs add-test-type-helper.php and creates a brand-new test
 *      type (fresh auto-increment id -> no id clash).
 *
 * Name / generic name / short code that already exist locally are auto-suffixed
 * so the form loads clean; the user can rename before saving. A duplicate LOINC
 * code is cleared (suffixing a standardised code would corrupt it).
 */

use App\Services\CommonService;
use App\Utilities\MiscUtility;
use App\Services\DatabaseService;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Every lab shares the Custom Tests, so a lab's own operator on the STS does not change them.
if ($general->isCloudLisNonAdmin()) {
    $_SESSION['alertMsg'] = _translate("Changing Custom Tests is not allowed for this account.");
    header("Location: test-type.php");
    exit;
}

require_once APPLICATION_PATH . '/header.php';

// Importing creates configuration, so it is not available on a pure LIS instance
// (mirrors the "Add Test Type" gating on the listing page).
if ($general->isLISInstance()) {
    echo "<script>window.location.href='test-type.php';</script>";
    require_once APPLICATION_PATH . '/footer.php';
    return;
}

$importError = null;
$test = null;
$importMode = null;     // null = fresh upload (not yet decided); 'new' | 'update' = user's choice
$rawPayloadJson = '';   // raw JSON, carried through the update/new decision screen

// Validate a decoded payload and return its 'test' array, or null on failure.
$readPayload = static function (string $raw) use (&$importError): ?array {
    $payload = json_decode($raw, true);
    if (
        !is_array($payload)
        || ($payload['format'] ?? '') !== 'intelis.custom-test'
        || empty($payload['test'])
        || !is_array($payload['test'])
    ) {
        $importError = _translate("This file is not a valid Custom Test export.");
        return null;
    }
    return $payload['test'];
};

$decisionPresent = !empty($_POST['payloadJson']);
$uploadPresent = isset($_FILES['importFile']) && is_array($_FILES['importFile'])
    && (($_FILES['importFile']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE);

if ($decisionPresent) {
    // Returning from the "update existing vs import new" choice; the payload
    // rides along in a hidden field so we stay stateless across the round-trip.
    $importMode = (($_POST['importMode'] ?? '') === 'update') ? 'update' : 'new';
    $rawPayloadJson = (string) base64_decode((string) $_POST['payloadJson'], true);
    $test = $readPayload($rawPayloadJson);
    if ($test === null) {
        $rawPayloadJson = '';
    }
} elseif ($uploadPresent) {
    if (($_FILES['importFile']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        $importError = _translate("The file could not be uploaded. Please try again.");
    } elseif (($_FILES['importFile']['size'] ?? 0) > 5 * 1024 * 1024) {
        $importError = _translate("The file is too large to be a valid Custom Test export.");
    } else {
        $rawPayloadJson = (string) file_get_contents($_FILES['importFile']['tmp_name']);
        $test = $readPayload($rawPayloadJson);
        if ($test === null) {
            $rawPayloadJson = '';
        }
    }
}

if ($test === null) {
    // ---------------------------------------------------------------
    // Step 1: upload form
    // ---------------------------------------------------------------
    ?>
    <div class="content-wrapper">
        <section class="content-header">
            <h1><em class="fa-solid fa-file-import"></em> <?php echo _translate("Import Test Type"); ?></h1>
            <ol class="breadcrumb">
                <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
                <li><a href="test-type.php"><?php echo _translate("Test Type Configuration"); ?></a></li>
                <li class="active"><?php echo _translate("Import Test Type"); ?></li>
            </ol>
        </section>
        <section class="content">
            <div class="row">
                <div class="col-md-8 col-md-offset-2">
                    <?php if ($importError !== null) { ?>
                        <div class="alert alert-danger">
                            <em class="fa-solid fa-triangle-exclamation"></em> <?php echo htmlspecialchars($importError); ?>
                        </div>
                    <?php } ?>
                    <style>
                        .import-dropzone {
                            position: relative;
                            display: block;
                            border: 2px dashed #c3cdd6;
                            border-radius: 6px;
                            background: #f7f9fb;
                            padding: 40px 20px;
                            text-align: center;
                            cursor: pointer;
                            transition: border-color .15s ease, background-color .15s ease;
                        }
                        .import-dropzone:hover,
                        .import-dropzone:focus-within {
                            border-color: #3c8dbc;
                            background: #f0f6fb;
                        }
                        .import-dropzone.is-dragover {
                            border-color: #3c8dbc;
                            border-style: solid;
                            background: #e8f3fb;
                        }
                        .import-dropzone__icon {
                            font-size: 42px;
                            color: #9aa7b3;
                            margin-bottom: 12px;
                            transition: color .15s ease;
                        }
                        .import-dropzone:hover .import-dropzone__icon,
                        .import-dropzone.is-dragover .import-dropzone__icon {
                            color: #3c8dbc;
                        }
                        .import-dropzone__primary {
                            font-size: 16px;
                            color: #333;
                            margin-bottom: 4px;
                        }
                        .import-dropzone__primary a {
                            color: #3c8dbc;
                            text-decoration: underline;
                        }
                        .import-dropzone__hint {
                            font-size: 12px;
                            color: #8a97a3;
                            margin: 0;
                        }
                        .import-dropzone__file {
                            display: none;
                            align-items: center;
                            justify-content: center;
                            gap: 8px;
                            margin-top: 16px;
                            font-size: 14px;
                            color: #2e6da4;
                        }
                        .import-dropzone__file .fa-file-code {
                            font-size: 18px;
                        }
                        .import-dropzone__clear {
                            color: #a94442;
                            cursor: pointer;
                            font-size: 13px;
                        }
                        .import-dropzone.has-file {
                            border-style: solid;
                            border-color: #00a65a;
                            background: #f4fbf6;
                        }
                        .import-dropzone.has-file .import-dropzone__prompt {
                            display: none;
                        }
                        .import-dropzone.has-file .import-dropzone__file {
                            display: flex;
                        }
                    </style>
                    <div class="box box-primary">
                        <div class="box-header with-border">
                            <h3 class="box-title"><?php echo _translate("Upload an exported test"); ?></h3>
                        </div>
                        <form method="post" action="import-test-type.php" enctype="multipart/form-data" id="importForm">
                            <input type="hidden" name="csrf_token" value="<?= _escapeRequestValue($_SESSION['csrf_token'] ?? ''); ?>" />
                            <div class="box-body">
                                <p class="text-muted">
                                    <?php echo _translate("Select a Custom Test file (.json) exported from another InteLIS instance. You will be taken to an editable form where you can review and adjust the test before saving it here."); ?>
                                </p>
                                <label for="importFile" class="import-dropzone" id="importDropzone">
                                    <input type="file" name="importFile" id="importFile" accept=".json,application/json"
                                        class="sr-only" required style="position:absolute;width:1px;height:1px;opacity:0;" />
                                    <div class="import-dropzone__prompt">
                                        <div class="import-dropzone__icon">
                                            <em class="fa-solid fa-cloud-arrow-up"></em>
                                        </div>
                                        <div class="import-dropzone__primary">
                                            <?php echo sprintf(
                                                _translate("Drag &amp; drop your export file here, or %s"),
                                                '<a href="javascript:void(0)">' . _translate("browse to choose a file") . '</a>'
                                            ); ?>
                                        </div>
                                        <p class="import-dropzone__hint">
                                            <?php echo _translate("Accepts a single .json file (up to 5 MB)"); ?>
                                        </p>
                                    </div>
                                    <div class="import-dropzone__file">
                                        <em class="fa-solid fa-file-code"></em>
                                        <span id="importFileName"></span>
                                        <span class="import-dropzone__clear" id="importFileClear" role="button" tabindex="0">
                                            <em class="fa-solid fa-xmark"></em> <?php echo _translate("remove"); ?>
                                        </span>
                                    </div>
                                </label>
                            </div>
                            <div class="box-footer">
                                <button type="submit" class="btn btn-primary">
                                    <em class="fa-solid fa-upload"></em> <?php echo _translate("Upload &amp; Continue"); ?>
                                </button>
                                <a href="test-type.php" class="btn btn-default"><?php echo _translate("Cancel"); ?></a>
                            </div>
                        </form>
                    </div>
                    <script>
                        (function () {
                            var dropzone = document.getElementById('importDropzone');
                            var input = document.getElementById('importFile');
                            var nameEl = document.getElementById('importFileName');
                            var clearEl = document.getElementById('importFileClear');
                            if (!dropzone || !input) {
                                return;
                            }

                            function showFile(file) {
                                if (file) {
                                    nameEl.textContent = file.name;
                                    dropzone.classList.add('has-file');
                                } else {
                                    nameEl.textContent = '';
                                    dropzone.classList.remove('has-file');
                                }
                            }

                            input.addEventListener('change', function () {
                                showFile(input.files && input.files[0] ? input.files[0] : null);
                            });

                            clearEl.addEventListener('click', function (e) {
                                e.preventDefault();
                                e.stopPropagation();
                                input.value = '';
                                showFile(null);
                            });
                            clearEl.addEventListener('keydown', function (e) {
                                if (e.key === 'Enter' || e.key === ' ') {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    input.value = '';
                                    showFile(null);
                                }
                            });

                            ['dragenter', 'dragover'].forEach(function (evt) {
                                dropzone.addEventListener(evt, function (e) {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    dropzone.classList.add('is-dragover');
                                });
                            });
                            ['dragleave', 'dragend', 'drop'].forEach(function (evt) {
                                dropzone.addEventListener(evt, function (e) {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    dropzone.classList.remove('is-dragover');
                                });
                            });
                            dropzone.addEventListener('drop', function (e) {
                                var files = e.dataTransfer && e.dataTransfer.files;
                                if (files && files.length) {
                                    input.files = files;
                                    showFile(files[0]);
                                }
                            });
                        })();
                    </script>
                </div>
            </div>
        </section>
    </div>
    <?php
    require_once APPLICATION_PATH . '/footer.php';
    return;
}

// ---------------------------------------------------------------
// Does this export correspond to an existing local test?
//
// The portable test_type_uuid is the authoritative key: a match means the SAME
// test, on any instance, and an in-place update is offered. Exports made before
// the UUID existed fall back to matching the same row by test_type_id + short
// code (same-instance only). No match at all -> import as a brand-new test.
// ---------------------------------------------------------------
$normShort = static fn($v): string => (string) preg_replace('/[^A-Z0-9-]/', '', strtoupper(trim((string) $v)));
$selectCols = "test_type_id, test_type_uuid, test_short_code, test_standard_name, allow_outreach";

$existingTest = null;
$matchBy = null;                 // 'uuid' | 'legacy' | 'short_code'
$exportUuid = trim((string) ($test['test_type_uuid'] ?? ''));
$exportShortCode = $normShort($test['test_short_code'] ?? '');
if ($exportUuid !== '') {
    $row = $db->rawQueryOne("SELECT $selectCols FROM r_test_types WHERE test_type_uuid = ? LIMIT 1", [$exportUuid]);
    if (!empty($row)) {
        $existingTest = $row;
        $matchBy = 'uuid';
    }
} else {
    // Pre-UUID export: match the same row by id + short code on this instance.
    $sourceTypeId = (int) ($test['test_type_id'] ?? 0);
    if ($sourceTypeId > 0 && $exportShortCode !== '') {
        $row = $db->rawQueryOne("SELECT $selectCols FROM r_test_types WHERE test_type_id = ? LIMIT 1", [$sourceTypeId]);
        if (!empty($row) && $normShort($row['test_short_code']) === $exportShortCode) {
            $existingTest = $row;
            $matchBy = 'legacy';
        }
    }
}

// Fallback: a uuid-bearing export whose uuid is unknown here can still be the SAME
// test if it was created independently on this instance -- e.g. an earlier import
// of a pre-UUID file minted its own uuid, so the uuids never line up. Match by
// short code so the user can still choose to update it (this is what makes pushing
// one config out to many sites work). It is only ever a suggestion -- the user
// picks Update vs Import-new, so nothing is overwritten silently.
if ($existingTest === null && $exportShortCode !== '') {
    $row = $db->rawQueryOne("SELECT $selectCols FROM r_test_types WHERE test_short_code = ? LIMIT 1", [$exportShortCode]);
    if (!empty($row)) {
        $existingTest = $row;
        $matchBy = 'short_code';
    }
}

// First arrival from the upload step (no decision yet) and the export matches
// an existing test -> ask whether to update it in place or import a new copy.
if ($importMode === null && $existingTest !== null) {
    $payloadB64 = base64_encode($rawPayloadJson);
    ?>
    <div class="content-wrapper">
        <section class="content-header">
            <h1><em class="fa-solid fa-file-import"></em> <?php echo _translate("Import Test Type"); ?></h1>
            <ol class="breadcrumb">
                <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _translate("Home"); ?></a></li>
                <li><a href="test-type.php"><?php echo _translate("Test Type Configuration"); ?></a></li>
                <li class="active"><?php echo _translate("Import Test Type"); ?></li>
            </ol>
        </section>
        <section class="content">
            <div class="row">
                <div class="col-md-8 col-md-offset-2">
                    <div class="box box-warning">
                        <div class="box-header with-border">
                            <h3 class="box-title"><?php echo _translate("This test already exists here"); ?></h3>
                        </div>
                        <form method="post" action="import-test-type.php">
                            <input type="hidden" name="csrf_token" value="<?= _escapeRequestValue($_SESSION['csrf_token'] ?? ''); ?>" />
                            <input type="hidden" name="payloadJson" value="<?php echo htmlspecialchars($payloadB64, ENT_QUOTES, 'UTF-8'); ?>" />
                            <div class="box-body">
                                <p>
                                    <?php echo sprintf(
                                        _translate("The uploaded file matches an existing test on this instance: %1\$s (short code %2\$s)."),
                                        '<strong>' . htmlspecialchars((string) $existingTest['test_standard_name']) . '</strong>',
                                        '<strong>' . htmlspecialchars((string) $existingTest['test_short_code']) . '</strong>'
                                    ); ?>
                                </p>
                                <?php if ($matchBy === 'short_code') { ?>
                                    <p class="text-warning">
                                        <em class="fa-solid fa-circle-info"></em>
                                        <?php echo _htmlTranslate("This was matched by short code, not an exact identity match (the file and this test have different identifiers). Confirm it is really the same test before choosing Update."); ?>
                                    </p>
                                <?php } ?>
                                <p class="text-muted">
                                    <?php echo _translate("Choose Update to overwrite that test's configuration with the imported one, or Import as new to create a separate copy. You can review and edit the form before saving either way."); ?>
                                </p>
                            </div>
                            <div class="box-footer">
                                <button type="submit" name="importMode" value="update" class="btn btn-primary">
                                    <em class="fa-solid fa-rotate"></em> <?php echo _translate("Update the existing test"); ?>
                                </button>
                                <button type="submit" name="importMode" value="new" class="btn btn-default">
                                    <em class="fa-solid fa-plus"></em> <?php echo _translate("Import as a new test"); ?>
                                </button>
                                <a href="test-type.php" class="btn btn-link"><?php echo _translate("Cancel"); ?></a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    </div>
    <?php
    require_once APPLICATION_PATH . '/footer.php';
    return;
}

// No existing test matched (neither by identity nor short code). Confirm before
// creating a brand-new test, so an import is never a silent "new test" surprise.
if ($importMode === null && $existingTest === null) {
    $payloadB64 = base64_encode($rawPayloadJson);
    // Even with no identity/short-code match, a test with the same NAME (or code)
    // may exist here -- flag it so the user can stop and check before duplicating.
    $clashStdName = trim((string) ($test['test_standard_name'] ?? ''));
    $clashGenName = trim((string) ($test['test_generic_name'] ?? ''));
    $clashRow = $db->rawQueryOne(
        "SELECT test_standard_name FROM r_test_types WHERE test_standard_name = ? OR test_generic_name = ? OR test_short_code = ? LIMIT 1",
        [$clashStdName, $clashGenName, $exportShortCode]
    );
    $hasNameClash = !empty($clashRow);
    ?>
    <div class="content-wrapper">
        <section class="content-header">
            <h1><em class="fa-solid fa-file-import"></em> <?php echo _htmlTranslate("Import Test Type"); ?></h1>
            <ol class="breadcrumb">
                <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?php echo _htmlTranslate("Home"); ?></a></li>
                <li><a href="test-type.php"><?php echo _htmlTranslate("Test Type Configuration"); ?></a></li>
                <li class="active"><?php echo _htmlTranslate("Import Test Type"); ?></li>
            </ol>
        </section>
        <section class="content">
            <div class="row">
                <div class="col-md-8 col-md-offset-2">
                    <div class="box box-info">
                        <div class="box-header with-border">
                            <h3 class="box-title"><?php echo _htmlTranslate("This will be imported as a new test"); ?></h3>
                        </div>
                        <form method="post" action="import-test-type.php">
                            <input type="hidden" name="csrf_token" value="<?= _escapeRequestValue($_SESSION['csrf_token'] ?? ''); ?>" />
                            <input type="hidden" name="payloadJson" value="<?php echo htmlspecialchars($payloadB64, ENT_QUOTES, 'UTF-8'); ?>" />
                            <div class="box-body">
                                <?php if ($hasNameClash) { ?>
                                    <div class="alert alert-warning">
                                        <em class="fa-solid fa-triangle-exclamation"></em>
                                        <?php echo _htmlTranslate("A test with the same name or short code already exists here, but it is a different test. If you meant to import the same test, select Cancel and check the existing test. If you continue, the import changes the name and short code so that no existing test is overwritten."); ?>
                                    </div>
                                <?php } ?>
                                <p>
                                    <?php echo sprintf(
                                        _translate("No existing test here matches %1\$s (short code %2\$s) -- not by identity, and not by short code. Continuing will create it as a brand-new test."),
                                        '<strong>' . htmlspecialchars((string) ($test['test_standard_name'] ?? '')) . '</strong>',
                                        '<strong>' . htmlspecialchars((string) ($test['test_short_code'] ?? '')) . '</strong>'
                                    ); ?>
                                </p>
                                <p class="text-muted">
                                    <?php echo _htmlTranslate("You will be taken to an editable form to review the test before it is saved. If the name or short code is already in use, it will be adjusted so nothing existing is overwritten."); ?>
                                </p>
                            </div>
                            <div class="box-footer">
                                <button type="submit" name="importMode" value="new" class="btn btn-primary">
                                    <em class="fa-solid fa-plus"></em> <?php echo _htmlTranslate("Continue and Create a New Test"); ?>
                                </button>
                                <a href="test-type.php" class="btn btn-default"><?php echo _htmlTranslate("Cancel"); ?></a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </section>
    </div>
    <?php
    require_once APPLICATION_PATH . '/footer.php';
    return;
}

// The user explicitly chose to update, and the same test still matches.
$isUpdate = ($importMode === 'update' && $existingTest !== null);

// ---------------------------------------------------------------
// Step 2: resolve names -> local ids (creating any that are missing)
// ---------------------------------------------------------------

/**
 * Find a lookup row by name, returning its id; create it (active) if missing.
 * $idCol / $nameCol are code constants, never user input.
 */
$resolveOrCreate = function (string $table, string $idCol, string $nameCol, string $name, array $extra) use ($db): ?int {
    $name = trim($name);
    if ($name === '') {
        return null;
    }
    $row = $db->rawQueryOne("SELECT $idCol AS id FROM $table WHERE $nameCol = ? LIMIT 1", [$name]);
    if (!empty($row['id'])) {
        return (int) $row['id'];
    }
    $db->insert($table, array_merge([$nameCol => $name], $extra));
    return (int) $db->getInsertId();
};

$resolveMany = function (array $names, string $table, string $idCol, string $nameCol, callable $extraFn) use ($resolveOrCreate): array {
    $ids = [];
    foreach ($names as $name) {
        $id = $resolveOrCreate($table, $idCol, $nameCol, (string) $name, $extraFn());
        if ($id !== null) {
            $ids[$id] = $id;
        }
    }
    return array_values($ids);
};

$categoryId = '';
if (!empty($test['category'])) {
    $categoryId = $resolveOrCreate('r_generic_test_categories', 'test_category_id', 'test_category_name', (string) $test['category'], ['test_category_status' => 'active']) ?? '';
}

$testMethodId = $resolveMany($test['test_methods'] ?? [], 'r_generic_test_methods', 'test_method_id', 'test_method_name', static fn() => ['test_method_status' => 'active']);
$testSampleId = $resolveMany($test['sample_types'] ?? [], 'r_generic_sample_types', 'sample_type_id', 'sample_type_name', static fn() => ['sample_type_code' => MiscUtility::generateRandomString(5), 'sample_type_status' => 'active']);
$testReasonId = $resolveMany($test['testing_reasons'] ?? [], 'r_generic_test_reasons', 'test_reason_id', 'test_reason', static fn() => ['test_reason_code' => MiscUtility::generateRandomString(5), 'test_reason_status' => 'active']);
$testFailureReasonId = $resolveMany($test['test_failure_reasons'] ?? [], 'r_generic_test_failure_reasons', 'test_failure_reason_id', 'test_failure_reason', static fn() => ['test_failure_reason_code' => MiscUtility::generateRandomString(5), 'test_failure_reason_status' => 'active']);
$rejectionReasonId = $resolveMany($test['sample_rejection_reasons'] ?? [], 'r_generic_sample_rejection_reasons', 'rejection_reason_id', 'rejection_reason_name', static fn() => ['rejection_reason_code' => MiscUtility::generateRandomString(5), 'rejection_reason_status' => 'active']);
$testSymptomsId = $resolveMany($test['symptoms'] ?? [], 'r_generic_symptoms', 'symptom_id', 'symptom_name', static fn() => ['symptom_code' => MiscUtility::generateRandomString(5), 'symptom_status' => 'active']);

// Result units: the quantitative config carries the selected unit names; fall
// back to the top-level list. Map them to local ids for the select + config.
$resultsConfig = (!empty($test['test_results_config']) && is_array($test['test_results_config'])) ? $test['test_results_config'] : [];
// Version 2+ files carry the clean `sub_tests` shape; convert it back to the DB
// parallel-arrays shape the form + save helpers expect. Detect by structure (a
// `sub_tests` array is the v2 marker) so it holds regardless of the version field;
// version 1 files carry the DB shape and pass through untouched.
if (isset($resultsConfig['sub_tests']) && is_array($resultsConfig['sub_tests'])) {
    require_once __DIR__ . '/_portable-results-config.php';
    $resultsConfig = portableResultsConfigFromV2($resultsConfig);
}
// advancedFormConfig is hoisted to its own top-level key in the file; fold it back
// into the results config, where the DB + runtime expect it. (Older v1 files keep
// it inline inside test_results_config, so this is a no-op for them.)
if (!empty($test['advanced_form_config']) && is_array($test['advanced_form_config'])) {
    $resultsConfig['advancedFormConfig'] = $test['advanced_form_config'];
}
$resultUnitNames = (!empty($resultsConfig['test_result_unit']) && is_array($resultsConfig['test_result_unit']))
    ? $resultsConfig['test_result_unit']
    : ($test['result_units'] ?? []);
$testResultUnitId = $resolveMany($resultUnitNames, 'r_generic_test_result_units', 'unit_id', 'unit_name', static fn() => ['unit_status' => 'active']);
$resultsConfig['test_result_unit'] = $testResultUnitId;

// Each Result Group's methods were exported by name; resolve them back to local
// ids (creating any that are missing) so the group -> methods mapping and the
// method pickers render against this instance. editTestTypeHelper/addTestTypeHelper
// then rebuild generic_test_methods_map from the union of these.
if (!empty($resultsConfig['methods']) && is_array($resultsConfig['methods'])) {
    foreach ($resultsConfig['methods'] as $groupKey => $methodNames) {
        $resultsConfig['methods'][$groupKey] = $resolveMany(
            (array) $methodNames,
            'r_generic_test_methods',
            'test_method_id',
            'test_method_name',
            static fn() => ['test_method_status' => 'active']
        );
    }
}

// ---------------------------------------------------------------
// Active lookup lists for the form (now include anything just created)
// ---------------------------------------------------------------
$testMethodInfo = $general->getDataByTableAndFields("r_generic_test_methods", ["test_method_id", "test_method_name"], true, "test_method_status='active'");
$categoryInfo = $general->getDataByTableAndFields("r_generic_test_categories", ["test_category_id", "test_category_name"], true, "test_category_status='active'");
$sampleTypeInfo = $general->getDataByTableAndFields("r_generic_sample_types", ["sample_type_id", "sample_type_name"], true, "sample_type_status='active'");
$testReasonInfo = $general->getDataByTableAndFields("r_generic_test_reasons", ["test_reason_id", "test_reason"], true, "test_reason_status='active'");
$testResultUnitInfo = $general->getDataByTableAndFields("r_generic_test_result_units", ["unit_id", "unit_name"], true, "unit_status='active'");
$testFailureReasonInfo = $general->getDataByTableAndFields("r_generic_test_failure_reasons", ["test_failure_reason_id", "test_failure_reason"], true, "test_failure_reason_status='active'");
$sampleRejectionReasonInfo = $general->getDataByTableAndFields("r_generic_sample_rejection_reasons", ["rejection_reason_id", "rejection_reason_name"], true, "rejection_reason_status='active'");
$symptomInfo = $general->getDataByTableAndFields("r_generic_symptoms", ["symptom_id", "symptom_name"], true, "symptom_status='active'");

// ---------------------------------------------------------------
// Auto-suffix any name that collides with an existing test type
// ---------------------------------------------------------------
$nameExists = function (string $field, ?string $val) use ($db): bool {
    if ($val === null || trim($val) === '') {
        return false;
    }
    $row = $db->rawQueryOne("SELECT 1 AS x FROM r_test_types WHERE $field = ? LIMIT 1", [trim($val)]);
    return !empty($row);
};

$uniqueText = function (string $field, string $base) use ($nameExists): string {
    $base = trim($base);
    if ($base === '' || !$nameExists($field, $base)) {
        return $base;
    }
    $i = 1;
    do {
        $candidate = $base . ' (Imported' . ($i > 1 ? ' ' . $i : '') . ')';
        $i++;
    } while ($nameExists($field, $candidate) && $i < 1000);
    return $candidate;
};

$importNotices = [];

if ($isUpdate) {
    // Updating the same test in place: keep its identity exactly as exported —
    // no suffixing, no LOINC clearing. The row it overwrites is its own.
    $prefillStandardName = (string) ($test['test_standard_name'] ?? '');
    $prefillGenericName = (string) ($test['test_generic_name'] ?? '');
    $prefillShortCode = $normShort($test['test_short_code'] ?? '');
    $prefillLoincCode = (string) ($test['test_loinc_code'] ?? '');
    $importNotices[] = sprintf(
        _translate("Saving will overwrite the existing test \"%s\" with this imported configuration."),
        (string) $existingTest['test_standard_name']
    );
} else {
    $prefillStandardName = $uniqueText('test_standard_name', (string) ($test['test_standard_name'] ?? ''));
    $prefillGenericName = $uniqueText('test_generic_name', (string) ($test['test_generic_name'] ?? ''));

    $shortBase = preg_replace('/[^A-Z0-9-]/', '', strtoupper((string) ($test['test_short_code'] ?? '')));
    if ($shortBase === '' || !$nameExists('test_short_code', $shortBase)) {
        $prefillShortCode = $shortBase;
    } else {
        $i = 1;
        do {
            $candidate = $shortBase . '-IMP' . ($i > 1 ? $i : '');
            $i++;
        } while ($nameExists('test_short_code', $candidate) && $i < 1000);
        $prefillShortCode = $candidate;
    }

    if (
        $prefillStandardName !== (string) ($test['test_standard_name'] ?? '')
        || $prefillGenericName !== (string) ($test['test_generic_name'] ?? '')
        || $prefillShortCode !== $shortBase
    ) {
        $importNotices[] = _translate("A test with the same name or short code already exists, so the import changed the name and short code. Review them before you save.");
    }

    $prefillLoincCode = (string) ($test['test_loinc_code'] ?? '');
    if ($prefillLoincCode !== '' && $nameExists('test_loinc_code', $prefillLoincCode)) {
        $prefillLoincCode = '';
        $importNotices[] = _translate("The LOINC code was already in use and has been cleared.");
    }
}

// ---------------------------------------------------------------
// Variables consumed by the shared form partial
// ---------------------------------------------------------------
$status = (($test['test_status'] ?? 'active') === 'inactive') ? 'inactive' : 'active';
$testTypeInfo = [
    // On update the form carries the existing id so edit-test-type-helper.php
    // overwrites that exact row; on a fresh import it stays 0 (new INSERT).
    'test_type_id' => $isUpdate ? (int) $existingTest['test_type_id'] : 0,
    // Identity travels with the test: update keeps the matched row's UUID; a new
    // import keeps the incoming UUID (so a later re-import recognises it), unless
    // it is already taken here, in which case add-test-type-helper.php mints a fresh one.
    'test_type_uuid' => $isUpdate ? (string) $existingTest['test_type_uuid'] : $exportUuid,
    'test_category' => $categoryId,
    'test_status' => $status,
    'allow_outreach' => $test['allow_outreach'] ?? ($isUpdate ? $existingTest['allow_outreach'] : 'no'),
];

$testAttr = (!empty($test['test_form_config']) && is_array($test['test_form_config'])) ? $test['test_form_config'] : [];

$testResultAttribute = $resultsConfig;
$testResultAttribute['result'] = $testResultAttribute['result'] ?? [];
$testResultAttribute['quantitative_result'] = $testResultAttribute['quantitative_result'] ?? [];

if ($isUpdate) {
    $formHeading = _translate("Update Test Type");
    $formAction = 'edit-test-type-helper.php';
    // Exclude the row being updated from the name-uniqueness check.
    $uniqueExclusion = (string) (int) $existingTest['test_type_id'];
} else {
    $formHeading = _translate("Import Test Type");
    $formAction = 'add-test-type-helper.php';
    // No local source row to exclude from the uniqueness check on import.
    $uniqueExclusion = '';
}

if (!empty($importNotices)) {
    $noticeJs = json_encode(implode("\n", $importNotices), JSON_UNESCAPED_UNICODE);
    echo "<script>document.addEventListener('DOMContentLoaded',function(){try{toast.success($noticeJs);}catch(e){alert($noticeJs);}});</script>";
}

require __DIR__ . '/_test-type-form.php';
