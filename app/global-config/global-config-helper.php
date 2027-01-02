<?php

use const COUNTRY\CAMEROON;
use Slim\Psr7\UploadedFile;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\ActivityLogService;
use App\Services\SystemService;
use App\Services\DatabaseService;
use App\Services\PatientKeyService;
use App\Services\STS\MetadataTokenGate;
use App\Utilities\FileCacheUtility;
use App\Registries\ContainerRegistry;
use App\Utilities\ImageResizeUtility;
use Psr\Http\Message\ServerRequestInterface;

// Every signed-in user can reach this file without the page privilege, so
// it checks the privilege of the page that posts to it.
_requirePrivilege('/global-config/edit-global-config.php');

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// Get the uploaded files from the request object
$uploadedFiles = $request->getUploadedFiles();
$sanitizedInstanceLogo = $sanitizedLogo = $sanitizedReportTemplate = null;
if (isset($_FILES['reportFormat']['name']) && isset($uploadedFiles['reportFormat']['report_template'])) {
    $sanitizedReportTemplate = _sanitizeFiles($uploadedFiles['reportFormat']['report_template'], ['pdf']);
}
if (isset($_FILES['instanceLogo']) && isset($uploadedFiles['instanceLogo'])) {
    $sanitizedInstanceLogo = _sanitizeFiles($uploadedFiles['instanceLogo'], ['png', 'jpg', 'jpeg', 'gif']);
}
if (isset($_FILES['logo']) && isset($uploadedFiles['logo']) && !empty($uploadedFiles['logo'])) {
    $sanitizedLogo = _sanitizeFiles($uploadedFiles['logo'], ['png', 'jpg', 'jpeg', 'gif']);
}

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$instanceTableName = "s_vlsm_instance";


/** @var SystemService $systemService */
$systemService = ContainerRegistry::get(SystemService::class);

$currentDateTime = DateUtility::getCurrentDateTime();

// Settings read before and after the save, so the activity log lists what changed.
$readSettings = static fn(): array => array_column($db->rawQuery("SELECT `name`, `value` FROM global_config") ?: [], 'value', 'name');
$activityBefore = $readSettings();

// An update changes existing rows only. A setting without a row goes on this list, so its change is not lost silently.
$notSaved = [];
// MySQL compares the names without their case, so "Logo" is "logo" here too.
$existing = array_change_key_case($activityBefore);

// Writes one setting by name. A stamped write also records who changed it and when.
$saveSetting = static function (
    string $name,
    mixed $value,
    bool $stamp = true
) use (
    $db,
    $currentDateTime,
    $existing,
    &$notSaved
): void {
    if (!array_key_exists(strtolower($name), $existing)) {
        $notSaved[] = $name;
        return;
    }
    $data = ['value' => $value];
    if ($stamp) {
        $data['updated_datetime'] = $currentDateTime;
        $data['updated_by'] = $_SESSION['userId'] ?? null;
    }
    $db->reset();
    $db->whereEq('name', $name);
    // Not a setting of this page. MySQL compares the names, so "KEY" is "key" here too.
    $db->whereNotIn('name', MetadataTokenGate::SECRET_CONFIG);
    $db->update('global_config', $data);
};

// The form also sends these. They are not settings with this name.
$notSettings = [
    'csrf_token', 'configSearch', 'contentFormat', 'removedLogoImage',
    'covid19PositiveConfirmatoryTestsRequiredByCentralLab',
];

// unset global config cache so that it can be reloaded with new values
// this is set in CommonService::getGlobalConfig()
(ContainerRegistry::get(FileCacheUtility::class))->delete('app_global_config');




// basename() prevents the user-supplied name from escaping the logo directory
// via traversal sequences; the realpath prefix check is a second guard before delete.
$logoDir = realpath(UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo");
$removedImage = ($logoDir !== false && isset($_POST['removedLogoImage']) && trim((string) $_POST['removedLogoImage']) !== "")
    ? realpath($logoDir . DIRECTORY_SEPARATOR . basename((string) $_POST['removedLogoImage']))
    : false;
if ($removedImage !== false && str_starts_with($removedImage, $logoDir . DIRECTORY_SEPARATOR) && file_exists($removedImage)) {
    MiscUtility::deleteFile($removedImage);
    $saveSetting('logo', null);
}


if ($sanitizedLogo instanceof UploadedFile && $sanitizedLogo->getError() === UPLOAD_ERR_OK) {
    $logoImagePath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "logo";
    MiscUtility::makeDirectory($logoImagePath);
    $extension = MiscUtility::getFileExtension($sanitizedLogo->getClientFilename());
    $string = MiscUtility::generateRandomString(12) . ".";
    $imageName = "logo-" . $string . $extension;
    $imagePath = realpath($logoImagePath) . DIRECTORY_SEPARATOR . $imageName;

    // Move the uploaded file to the desired location
    $sanitizedLogo->moveTo($imagePath);

    // Resize the image
    $resizeObj = new ImageResizeUtility($imagePath);
    if ($_POST['vl_form'] == CAMEROON) {
        [$width, $height] = getimagesize($imagePath);
        if ($width > 240) {
            $resizeObj->resizeToBestFit(240, 80);
        }
    } else {
        $resizeObj->resizeToWidth(100);
    }
    $resizeObj->save($imagePath);


    $saveSetting('logo', $imageName);
}
if (
    (isset($_POST['reportFormat']['test_type']) && !empty($_POST['reportFormat']['test_type'])) ||
    (isset($_POST['reportFormat']['old_template']) && !empty($_POST['reportFormat']['old_template']))
    || isset($_FILES['reportFormat']['name'])
) {
    $fileResponse = [];
    $directories = [UPLOAD_PATH, 'labs', 'report-template'];
    $currentPath = '';
    foreach ($directories as $directory) {
        $currentPath = $currentPath === '' ? $directory : $currentPath . DIRECTORY_SEPARATOR . $directory;
        MiscUtility::makeDirectory($currentPath, 0777); // will just skip if exists
    }
    if (isset($_POST['reportFormat']['deleteTemplate']) && !empty($_POST['reportFormat']['deleteTemplate'])) {
        foreach (explode(',', (string) $_POST['reportFormat']['deleteTemplate']) as $testToRemove) {
            // basename() confines deletion to a single template folder, blocking
            // traversal (e.g. "../../..") out of the report-template directory.
            $testToRemove = basename(trim($testToRemove));
            if ($testToRemove === '' || $testToRemove === '.' || $testToRemove === '..') {
                continue;
            }
            MiscUtility::removeDirectory(UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $testToRemove);
        }
    }
    foreach ($_POST['reportFormat']['test_type'] as $key => $test) {
        $template = $uploadedFiles['reportFormat']['report_template'][$key] ?? null;
        $sanitizedReportTemplate = $template === null ? null : _sanitizeFiles($template, ['pdf']);

        if ($sanitizedReportTemplate instanceof UploadedFile && $sanitizedReportTemplate->getError() === UPLOAD_ERR_OK) {
            $directoryPath = UPLOAD_PATH . DIRECTORY_SEPARATOR . "labs" . DIRECTORY_SEPARATOR . "report-template" . DIRECTORY_SEPARATOR . $test;
            MiscUtility::makeDirectory($directoryPath, 0777, true);
            $extension = MiscUtility::getFileExtension($sanitizedReportTemplate->getClientFilename());
            $fileName = "default." . $extension;
            $filePath = $directoryPath . DIRECTORY_SEPARATOR . $fileName;
            $fileResponse[$test]['file'] = $fileName;
            $fileResponse[$test]['mtop'] = $_POST['reportFormat']['header_margin'][$key];

            // Move the uploaded file to the desired location
            $sanitizedReportTemplate->moveTo($filePath);
        } else {
            $fileResponse[$test]['file'] = $_POST['reportFormat']['old_template'][$key];
            $fileResponse[$test]['mtop'] = $_POST['reportFormat']['header_margin'][$key];
        }
    }
    // A missing setting that an update added has no date, and an STS sends its labs no row without
    // one. So the first template gives it a date. A row without a test or a file is no template.
    $savedOn = $db->rawQueryOne("SELECT updated_datetime FROM global_config WHERE name = 'report_format'");
    $templates = array_filter(
        $fileResponse,
        static fn(array $template, int|string $test): bool => $test !== '' && !empty($template['file']),
        ARRAY_FILTER_USE_BOTH
    );
    $isFirstTemplate = empty($savedOn['updated_datetime']) && $templates !== [];
    $saveSetting('report_format', json_encode($fileResponse), $isFirstTemplate);
}

unset($_POST['reportFormat']);
// A setting can show or hide a page in the menu, which the session keeps.
unset($_SESSION['menuItems']);
foreach ($_POST as $fieldName => $fieldValue) {
    if (!in_array($fieldName, $notSettings, true)) {
        if ($fieldName == 'r_mandatory_fields') {
            $fieldValue = implode(',', $fieldValue);
        }
        $saveSetting((string) $fieldName, $fieldValue);
    }
    $barcode = $_POST['bar_code_printing'] ?? null;
    $message = $_POST['contentFormat'] ?? null;
    if ($barcode == "zebra-printer") {
        $content = "let zebraFormat = `$message`;";
        $fileName = "zebra-format.js";
    } elseif ($barcode == "dymo-labelwriter-450") {
        $content = "let dymoFormat = `$message`;";
        $fileName = "dymo-format.js";
    }

    $path = 'public/uploads' . DIRECTORY_SEPARATOR . 'barcode-formats';

    if (!file_exists($path)) {
        mkdir($path, 0777, true);
    }
    if (isset($fileName) && !empty($fileName)) {
        file_put_contents($path . DIRECTORY_SEPARATOR . $fileName, $content);
    }
}

// Encrypt PII needs a key. A lab gets its key from the STS.
if (($_POST['display_encrypt_pii_option'] ?? '') === 'yes' && !$general->isCloudLisNonAdmin()) {
    ContainerRegistry::get(PatientKeyService::class)->createIfMissing();
}

$dateFormat = $_POST['gui_date_format'] ?? 'd-M-Y';
$systemService->setGlobalDateFormat($dateFormat);


if (isset($_POST['covid19PositiveConfirmatoryTestsRequiredByCentralLab']) && trim((string) $_POST['covid19PositiveConfirmatoryTestsRequiredByCentralLab']) !== "") {
    $saveSetting(
        'covid19_positive_confirmatory_tests_required_by_central_lab',
        trim((string) $_POST['covid19PositiveConfirmatoryTestsRequiredByCentralLab'])
    );
}

$_SESSION['alertMsg'] = _translate("Configuration updated successfully");
if ($notSaved !== []) {
    $_SESSION['alertMsg'] = sprintf(
        _translate("Configuration updated, except these settings. They are missing from the database: %s"),
        implode(', ', $notSaved)
    );
}

// Several modules share a display name ("Minimum Patient ID Length"), so a
// module's own setting is labelled with the module.
$modules = ['vl' => 'VL', 'eid' => 'EID', 'cd4' => 'CD4', 'tb' => 'TB', 'covid19' => 'COVID-19', 'hepatitis' => 'Hepatitis', 'generic' => 'Custom Tests'];
$settingLabels = [];
foreach ($db->rawQuery("SELECT `name`, `display_name` FROM global_config") ?: [] as $setting) {
    $label = trim((string) ($setting['display_name'] ?? '')) ?: $setting['name'];
    $module = strtok((string) $setting['name'], '_');
    if (isset($modules[$module]) && stripos($label, $modules[$module]) === false) {
        $label = $modules[$module] . ' › ' . $label;
    }
    $settingLabels[$setting['name']] = $label;
}

$general->activityLog('general-config-update', 'Updated general settings', 'general-config', null, [
    'entity' => ['type' => 'global-config', 'id' => 'general', 'label' => 'General settings'],
    'changes' => ActivityLogService::changes($activityBefore, $readSettings(), $settingLabels),
    // Settings that change how results are read, approved or locked, or how
    // sample codes are made.
    'importantFields' => [
        'viral_load_threshold_limit', 'vl_interpret_and_convert_results', 'low_vl_text_results',
        'auto_approval', 'auto_approve_interface_results', 'user_review_approve',
        'lock_approved_vl_samples', 'lock_approved_eid_samples', 'lock_approved_covid19_samples',
        'lock_approved_tb_samples', 'sample_lock_after_days', 'import_non_matching_sample',
        'sample_code', 'sample_code_prefix', 'eid_sample_code', 'eid_sample_code_prefix',
        'cd4_sample_code', 'cd4_sample_code_prefix', 'tb_sample_code', 'tb_sample_code_prefix',
        'covid19_sample_code', 'covid19_sample_code_prefix', 'hepatitis_sample_code',
        'hepatitis_sample_code_prefix', 'generic_sample_code', 'instance_type', 'vl_form',
    ],
    'reason' => 'Changes how results or sample codes are handled',
]);
// The next page reads the language again. The message above still needs it.
unset($_SESSION['APP_LOCALE']);
header("Location:/global-config/edit-global-config.php");
