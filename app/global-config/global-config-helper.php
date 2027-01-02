<?php

use const COUNTRY\CAMEROON;
use Slim\Psr7\UploadedFile;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\GlobalConfigFormService;
use App\Services\ActivityLogService;
use App\Services\SystemService;
use App\Services\DatabaseService;
use App\Services\PatientKeyService;
use App\Services\SmartConnectService;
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
$sanitizedInstanceLogo = $sanitizedLogo = null;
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

/** @var GlobalConfigFormService $formRules */
$formRules = ContainerRegistry::get(GlobalConfigFormService::class);

// An update changes existing rows only. A setting without a row goes on this list, so its change is not lost silently.
$notSaved = [];
// MySQL compares the names without their case, so "Logo" is "logo" here too.
$existing = array_change_key_case($activityBefore);

// Writes one setting by name. A stamped write also records who changed it and when. A setting that
// did not change keeps its date, so an STS sends its labs only what the user changed.
$saveSetting = static function (
    string $name,
    mixed $value,
    bool $stamp = true,
    bool $evenIfSame = false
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
    if ($stamp && !$evenIfSame && GlobalConfigFormService::isSame(strtolower($name), $existing[strtolower($name)], $value)) {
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
    'csrf_token', 'configSearch', 'contentFormat', 'removedLogoImage', 'reportFormat',
    'previewSharedChanges', 'checkSmartConnectKey', 'checkDashboardUrl', 'confirmAllLabs', 'confirmedChanges',
    'covid19PositiveConfirmatoryTestsRequiredByCentralLab', 'newSmartConnectKey',
];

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

// The names that the page gives them, for the message about a value that is not allowed.
$settingLabels['data_sync_interval'] = _translate('Sync Requests of the Last (Days)');
$settingLabels['api_token_renewal_days'] = _translate('Renew API Tokens After (Days)');

// The settings of the form, as they will be saved. MySQL takes "KEY" for "key", so each name is here
// in small letters, and once: the checks below and the save see the same value.
$formSettings = [];
$notAllowed = [];
foreach ($_POST as $fieldName => $fieldValue) {
    if (in_array((string) $fieldName, $notSettings, true)) {
        continue;
    }
    $fieldName = strtolower((string) $fieldName);
    // No field of the page has this name. It is saved only from the checked templates below.
    if ($fieldName === 'report_format') {
        continue;
    }
    unset($formSettings[$fieldName]);
    if ($fieldName === 'r_mandatory_fields') {
        $fieldValue = implode(',', (array) $fieldValue);
    }
    if (GlobalConfigFormService::isAllowed($fieldName, $fieldValue)) {
        $formSettings[$fieldName] = $fieldValue;
    } else {
        $notAllowed[] = $settingLabels[$fieldName] ?? $fieldName;
    }
}

// The report templates before and after this save. A row without a test or a file is no template.
// A test is also a folder name, so only the known ones count: not "../../..", and not "*".
$postedTemplates = is_array($_POST['reportFormat'] ?? null) ? $_POST['reportFormat'] : [];
$deletedTemplates = array_intersect(
    GlobalConfigFormService::TEMPLATE_TESTS,
    array_map(trim(...), explode(',', (string) ($postedTemplates['deleteTemplate'] ?? '')))
);
$newTemplates = [];
$newFiles = [];
foreach ((array) ($postedTemplates['test_type'] ?? []) as $key => $test) {
    // The form can have a second row for a test. An uploaded PDF counts before a saved one.
    if (!in_array($test, GlobalConfigFormService::TEMPLATE_TESTS, true) || isset($newFiles[$test])) {
        continue;
    }
    // The form still sends the file name of a deleted template.
    $file = basename((string) ($postedTemplates['old_template'][$key] ?? ''));
    if (in_array($test, $deletedTemplates, true) || preg_match('/^[\w-][\w. -]*\.pdf$/iD', $file) !== 1) {
        $file = '';
    }
    $upload = $uploadedFiles['reportFormat']['report_template'][$key] ?? null;
    if ($upload instanceof UploadedFile && $upload->getError() === UPLOAD_ERR_OK) {
        $upload = _sanitizeFiles($upload, ['pdf']);
        if ($upload instanceof UploadedFile) {
            $file = GlobalConfigFormService::TEMPLATE_FILE;
            $newFiles[$test] = $upload;
        }
    }
    if ($file !== '') {
        $newTemplates[$test] = ['file' => $file, 'mtop' => $postedTemplates['header_margin'][$key] ?? ''];
    }
}
$savedTemplates = $db->rawQueryOne("SELECT value, updated_datetime FROM global_config WHERE name = 'report_format'");
$oldTemplates = GlobalConfigFormService::templates(json_decode((string) ($savedTemplates['value'] ?? ''), true));
$newTemplates = GlobalConfigFormService::templates($newTemplates);
$areTemplatesChanged = $postedTemplates !== []
    && ($newFiles !== [] || $deletedTemplates !== [] || $newTemplates !== $oldTemplates)
    // A missing setting that an update added has no date, and an STS sends its labs no row without
    // one. The first template gives it a date.
    && ($newTemplates !== [] || !empty($savedTemplates['updated_datetime']));

// What this save changes on all labs.
$sharedChanges = $formRules->sharedChanges($existing, $formSettings);
if ($general->isSTSInstance()) {
    if ($areTemplatesChanged) {
        $inWords = static function (array $templates, array $newFiles = []): string {
            $words = [];
            foreach ($templates as $test => ['mtop' => $margin]) {
                $about = array_filter([
                    $margin === '' ? '' : sprintf(_translate('header margin %s'), $margin),
                    isset($newFiles[$test]) ? _translate('new file') : '',
                ]);
                $words[] = $test . ($about === [] ? '' : ' (' . implode(', ', $about) . ')');
            }
            return implode('; ', $words);
        };
        $sharedChanges['report_format'] = [
            'old' => $inWords($oldTemplates),
            'new' => $inWords($newTemplates, $newFiles),
        ];
    }
    // Encrypt PII makes the key that the labs get too, or sends them one that they do not have.
    // See createIfMissing() below.
    $isKeySent = ($db->rawQueryOne(
        "SELECT remote_sync_needed FROM global_config WHERE name = 'key'"
    )['remote_sync_needed'] ?? 'no') === 'yes';
    $hasKey = trim((string) ($existing['key'] ?? '')) !== '';
    if (
        ($_POST['display_encrypt_pii_option'] ?? '') === 'yes'
        && !$general->isCloudLisNonAdmin()
        && (!$hasKey || (!$isKeySent && PatientKeyService::bytes($existing['key']) !== null))
    ) {
        $sharedChanges['key'] = [
            'old' => '',
            'new' => $hasKey ? _translate('The key of this server') : _translate('A new key'),
        ];
        $settingLabels['key'] = _translate('Patient Encryption Key');
    }
}
// A new Smart Connect key. As the user typed it, because the purifier changes some characters.
// A lab gets its key from the STS.
$newSmartConnectKey = $request->getParsedBody()['newSmartConnectKey'] ?? '';
$newSmartConnectKey = is_string($newSmartConnectKey) && !$general->isLISInstance() ? trim($newSmartConnectKey) : '';
$oldSmartConnectKey = trim((string) ($existing['smart_connect_enrollment_key'] ?? ''));
$isNewSmartConnectKey = $newSmartConnectKey !== '' && $newSmartConnectKey !== $oldSmartConnectKey;
$settingLabels['smart_connect_enrollment_key'] = _translate('National Dashboard Key');
// Other text is no key. The check below refuses it.
if (
    $isNewSmartConnectKey
    && SmartConnectService::isKeyText($newSmartConnectKey)
    && $formRules->isSmartConnectKeySent()
) {
    $sharedChanges['smart_connect_enrollment_key'] = [
        'old' => GlobalConfigFormService::maskedKey($oldSmartConnectKey),
        'new' => GlobalConfigFormService::maskedKey($newSmartConnectKey),
    ];
}
// The PDFs behind a template change: the saved ones, and the new ones.
$templateFiles = [];
foreach ($areTemplatesChanged ? [...array_keys($newFiles), ...$deletedTemplates] : [] as $test) {
    $templateFiles[] = implode(DIRECTORY_SEPARATOR, [
        UPLOAD_PATH, 'labs', 'report-template', $test, basename($oldTemplates[$test]['file'] ?? 'default.pdf'),
    ]);
}
foreach ($newFiles as $upload) {
    $templateFiles[] = (string) $upload->getStream()->getMetadata('uri');
}
$changesId = GlobalConfigFormService::changesId(
    $sharedChanges,
    $templateFiles,
    [
        ...($areTemplatesChanged ? [$oldTemplates, $newTemplates] : []),
        // The list shows only the end of each key, so both whole keys are part of what is confirmed.
        ...($isNewSmartConnectKey
            ? [hash('sha256', $oldSmartConnectKey), hash('sha256', $newSmartConnectKey)] : []),
    ]
);

// On a cloud LIS all labs use these settings, so a user of one lab cannot change any of them.
$mayNotChangeLabs = $general->isCloudLisNonAdmin()
    ? _translate('Only an administrator can change settings that affect all labs. Nothing was saved.')
    : null;

// Only a key that the dashboard accepts is saved. The check connects this server with the key, so
// the save after the preview uses that answer and does not connect again.
$enteredUrl = trim(_plainText((string) ($formSettings['vldashboard_url'] ?? $existing['vldashboard_url'] ?? '')));
$dashboardUrl = rtrim($enteredUrl, '/');
$checkSmartConnectKey = static function () use ($newSmartConnectKey, $dashboardUrl, $existing): ?string {
    if ($newSmartConnectKey === '') {
        return null;
    }
    $smartConnect = ContainerRegistry::get(SmartConnectService::class);
    $checked = hash('sha256', "$dashboardUrl\n$newSmartConnectKey");
    $last = $_SESSION['smartConnectKey'] ?? [];
    // Another user or a sync can connect after the check. The token of the check is no longer valid
    // then, so the key is checked again.
    if (($last['checked'] ?? '') === $checked && ($last['tokenId'] ?? '') === $smartConnect->tokenId()) {
        return null;
    }
    ['problem' => $problem, 'token' => $token] = $smartConnect->tryKey($dashboardUrl, $newSmartConnectKey);
    if ($problem !== null) {
        return $problem;
    }
    // The dashboard has replaced the token of this server already, also if the user cancels now.
    if (SmartConnectService::isSameDashboard($dashboardUrl, _plainText((string) ($existing['vldashboard_url'] ?? '')))) {
        $smartConnect->saveToken($token);
    }
    $_SESSION['smartConnectKey'] = [
        'checked' => $checked, 'token' => $token, 'tokenId' => $smartConnect->tokenId(),
    ];
    return null;
};

// Only a URL where Smart Connect answers is saved. An unchanged one is not checked, so the other
// settings can be saved while the dashboard does not answer. An empty one turns the connection off.
$checkDashboardUrl = static fn(): ?string => $enteredUrl === ''
    || ($dashboardUrl !== ''
        && SmartConnectService::isSameDashboard($dashboardUrl, _plainText((string) ($existing['vldashboard_url'] ?? ''))))
        ? null
        : ContainerRegistry::get(SmartConnectService::class)->urlProblem($dashboardUrl);

$withNothingSaved = static fn(?string $problem): ?string
    => $problem === null ? null : $problem . ' ' . _translate('Nothing was saved.');

// The page asks this when the user leaves the field of the URL.
if (($_POST['checkDashboardUrl'] ?? '') !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['problem' => $mayNotChangeLabs ?? $checkDashboardUrl()], JSON_THROW_ON_ERROR);
    return;
}

// The page asks this when the user leaves the field of the key.
if (($_POST['checkSmartConnectKey'] ?? '') !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['problem' => $mayNotChangeLabs ?? $checkSmartConnectKey()], JSON_THROW_ON_ERROR);
    return;
}

// The page asks this before it saves. No setting is saved here.
if (($_POST['previewSharedChanges'] ?? '') !== '') {
    $listed = [];
    foreach ($sharedChanges as $name => $change) {
        // The purifier saves "&" as "&amp;". The box shows plain text.
        $listed[] = ['name' => $name, 'label' => $settingLabels[$name] ?? $name] + array_map(_plainText(...), $change);
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'refused' => $mayNotChangeLabs
            ?? $withNothingSaved($checkDashboardUrl() ?? $checkSmartConnectKey()),
        'changes' => $listed,
        'changesId' => $changesId,
    ], JSON_THROW_ON_ERROR);
    return;
}

$isConfirmed = trim((string) ($_POST['confirmAllLabs'] ?? '')) === GlobalConfigFormService::CONFIRMATION;
$isSameList = hash_equals($changesId, (string) ($_POST['confirmedChanges'] ?? ''));
if ($mayNotChangeLabs !== null || ($sharedChanges !== [] && !($isConfirmed && $isSameList))) {
    $_SESSION['alertMsg'] = $mayNotChangeLabs ?? ($isConfirmed
        ? _translate('The settings changed after you opened this page. Please check them again. Nothing was saved.')
        : _translate('This change affects all labs and was not confirmed. Nothing was saved.'));
    header("Location:/global-config/edit-global-config.php?e=1");
    return;
}

$dashboardProblem = $withNothingSaved($checkDashboardUrl() ?? $checkSmartConnectKey());
if ($dashboardProblem !== null) {
    $_SESSION['alertMsg'] = $dashboardProblem;
    header("Location:/global-config/edit-global-config.php?e=1");
    return;
}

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
// Only under the condition that the checks above saw, so no template changes without them.
if ($areTemplatesChanged) {
    $templatesFolder = implode(DIRECTORY_SEPARATOR, [UPLOAD_PATH, 'labs', 'report-template']);
    foreach ($deletedTemplates as $test) {
        // Only the files of this page. The folders in here have the templates of single facilities.
        foreach (glob($templatesFolder . DIRECTORY_SEPARATOR . $test . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (is_file($file)) {
                MiscUtility::deleteFile($file);
            }
        }
    }
    foreach ($newFiles as $test => $upload) {
        $folder = $templatesFolder . DIRECTORY_SEPARATOR . $test;
        MiscUtility::makeDirectory($folder, 0777, true);
        $upload->moveTo($folder . DIRECTORY_SEPARATOR . GlobalConfigFormService::TEMPLATE_FILE);
    }
    $saveSetting('report_format', json_encode($newTemplates), evenIfSame: $newFiles !== []);
}

unset($_POST['reportFormat']);
// A setting can show or hide a page in the menu, which the session keeps.
unset($_SESSION['menuItems']);
foreach ($formSettings as $fieldName => $fieldValue) {
    $saveSetting((string) $fieldName, $fieldValue);
}

if ($newSmartConnectKey !== '') {
    if ($isNewSmartConnectKey) {
        $formRules->saveSmartConnectKey($newSmartConnectKey, $currentDateTime, $_SESSION['userId'] ?? null);
    }
    ContainerRegistry::get(SmartConnectService::class)->saveToken($_SESSION['smartConnectKey']['token']);
} elseif (!SmartConnectService::isSameDashboard($dashboardUrl, _plainText((string) ($existing['vldashboard_url'] ?? '')))) {
    // The token is for the dashboard that was here before. The next sync connects to the new one.
    ContainerRegistry::get(SmartConnectService::class)->forgetToken();
}
unset($_SESSION['smartConnectKey']);

// The label format of the chosen barcode printer. It goes into a JavaScript file between backticks,
// where get-js-file-content.php finds it again. So no backtick or ${ may end or run the text.
$message = str_replace(['`', '${'], ['', '$\\{'], (string) ($_POST['contentFormat'] ?? ''));
$barcodeFormat = match ($_POST['bar_code_printing'] ?? null) {
    'zebra-printer' => ['zebra-format.js', "let zebraFormat = `$message`;"],
    'dymo-labelwriter-450' => ['dymo-format.js', "let dymoFormat = `$message`;"],
    default => null,
};
if ($barcodeFormat !== null) {
    $path = 'public/uploads' . DIRECTORY_SEPARATOR . 'barcode-formats';
    if (!file_exists($path)) {
        mkdir($path, 0777, true);
    }
    file_put_contents($path . DIRECTORY_SEPARATOR . $barcodeFormat[0], $barcodeFormat[1]);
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

$warnings = [];
if ($notSaved !== []) {
    $warnings[] = sprintf(
        _translate("Configuration updated, except these settings. They are missing from the database: %s"),
        implode(', ', $notSaved)
    );
}
if ($notAllowed !== []) {
    $warnings[] = sprintf(
        _translate("Configuration updated, except these settings. Their values are not allowed: %s"),
        implode(', ', $notAllowed)
    );
}
$_SESSION['alertMsg'] = $warnings === []
    ? _translate("Configuration updated successfully")
    : implode("\n\n", $warnings);

$general->activityLog('general-config-update', 'Updated general settings', 'general-config', null, [
    'entity' => ['type' => 'global-config', 'id' => 'general', 'label' => 'General settings'],
    'changes' => ActivityLogService::changes($activityBefore, $readSettings(), $settingLabels),
    // Settings that change how results are read, approved or locked, how
    // sample codes are made, or what the API and the STS can do.
    'importantFields' => [
        'viral_load_threshold_limit', 'vl_interpret_and_convert_results',
        'auto_approve_interface_results', 'user_review_approve',
        'sample_lock_after_days', 'import_non_matching_sample',
        'sample_code', 'sample_code_prefix', 'eid_sample_code', 'eid_sample_code_prefix',
        'cd4_sample_code', 'cd4_sample_code_prefix', 'tb_sample_code', 'tb_sample_code_prefix',
        'covid19_sample_code', 'covid19_sample_code_prefix', 'hepatitis_sample_code',
        'hepatitis_sample_code_prefix', 'generic_sample_code', 'vl_form',
        'api_facility_scope_enforce', 'api_token_renewal_days', 'interface_api_enabled',
        'remote_commands_enabled', 'allow_remote_upgrade',
    ],
    'reason' => 'Changes how results or sample codes are handled, or who can use the server',
]);
// The next page reads the language again. The message above still needs it.
unset($_SESSION['APP_LOCALE']);
header("Location:/global-config/edit-global-config.php");
