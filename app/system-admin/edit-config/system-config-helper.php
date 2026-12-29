<?php
// system-admin/edit-config/system-config-helper.php
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\ConfigService;
use App\Services\SetupDatabaseService;
use App\Utilities\MiscUtility;
use App\Utilities\FileCacheUtility;
use App\Registries\ContainerRegistry;
use Psr\Http\Message\ServerRequestInterface;

/** @var ConfigService $configService */
$configService = ContainerRegistry::get(ConfigService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$rawPost = $request->getParsedBody();
$_POST = _sanitizeInput($rawPost);

// Wrong database details, once saved, stop every page, this one included.
$database = ContainerRegistry::get(SetupDatabaseService::class)
    ->check((array) $rawPost, SYSTEM_CONFIG['database'] ?? []);
if ($database['result'] !== SetupDatabaseService::OK) {
    $_SESSION['_systemAdmin']['alertMsg'] = SetupDatabaseService::message($database['result']);
    MiscUtility::redirect('/system-admin/edit-config/index.php');
}

// Checked before the database settings are saved, or only half would change.
if (!$configService->canSave()) {
    $_SESSION['_systemAdmin']['alertMsg'] = ConfigService::cannotSaveMessage();
    MiscUtility::redirect('/system-admin/edit-config/index.php');
}

$modulesToEnable = $_POST['enabledModules'];
$systemConfigFields = [
    'sc_testing_lab_id',
    'sc_user_type',
];

// app_locale is edited under General Configuration, not on this form.
$globalConfigFields = [
    'vl_form',
    'default_time_zone'
];


$tableName = "system_config";
try {
    $currentDateTime = DateUtility::getCurrentDateTime();
    foreach ($systemConfigFields as $fieldName) {
        $data = ['value' => $_POST[$fieldName] ?? null];
        $db->whereEq('name', $fieldName);
        $db->update('system_config', $data);
    }

    foreach ($globalConfigFields as $fieldName) {
        // A setting this form did not send must keep its value, not become NULL.
        if (!array_key_exists($fieldName, $_POST)) {
            continue;
        }
        $data = [
            'value' => $_POST[$fieldName] ?? null,
            'updated_datetime' => $currentDateTime
        ];
        $db->whereEq('name', $fieldName);
        $db->update('global_config', $data);
    }

    $updatedConfig = [
        'remoteURL' => $_POST['remoteURL'] ?? $general->getRemoteUrl(),
        'modules.vl' => in_array('vl', $modulesToEnable),
        'modules.eid' => in_array('eid', $modulesToEnable),
        'modules.covid19' => in_array('covid19', $modulesToEnable),
        'modules.hepatitis' => in_array('hepatitis', $modulesToEnable),
        'modules.tb' => in_array('tb', $modulesToEnable),
        'modules.cd4' => in_array('cd4', $modulesToEnable),
        'modules.generic-tests' => in_array('generic-tests', $modulesToEnable),
        'database.host' => $database['settings']['host'],
        'database.username' => $database['settings']['username'],
        'database.password' => $database['settings']['password'],
        'database.db' => $database['settings']['db'],
        'database.port' => $database['settings']['port'],
    ];
    $stsKey = SYSTEM_CONFIG['sts']['api_key'];
    if ($stsKey == '' || empty($stsKey) && trim((string) $_POST['sc_user_type']) === 'stsmode') {
        $updatedConfig['sts.api_key'] = $configService->generateAPIKeyForSTS();
    }


    $configService->updateConfig($updatedConfig);

    // Clear file cache
    (ContainerRegistry::get(FileCacheUtility::class))->clear();
    unset($_SESSION['instance']);

    $_SESSION['_systemAdmin']['alertMsg'] = _translate("System Configuration updated successfully.");
    header("Location:index.php");
} catch (Exception $exc) {
    error_log($exc->getMessage());
    throw $exc;
}
