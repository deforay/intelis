<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\ConfigService;
use App\Services\SystemService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Utilities\FileCacheUtility;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$_POST['loginId'] = strtolower(trim((string) $_POST['loginId']));
$_POST['loginId'] = str_replace(' ', '', $_POST['loginId']);


$userName = $_POST['userName'];
$emailId = $_POST['email'];
$loginId = $_POST['loginId'];
// Credentials come from the raw body, never the sanitized copy - see _rawInput().
$password = _rawInput('password');
$vlForm = $_POST['vl_form'];
$timeZone = $_POST['default_time_zone'];
$locale = $_POST['app_locale'];
$remoteURL = $_POST['remoteURL'];
$modulesToEnable = $_POST['enabledModules'];

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

/** @var ConfigService $configService */
$configService = ContainerRegistry::get(ConfigService::class);

// Two setup submissions at once must not both find no admin and a free login
// ID: hold the login ID lock from these checks until the admin is saved. The
// end of the request releases it with the connection.
if (!$usersService->lockLoginIds()) {
    $_SESSION['alertMsg'] = _translate("Another user is being saved. Try again in a moment.");
    MiscUtility::redirect('/setup/index.php');
}

// Refuse to (re)run setup once an admin account already exists. This guard
// mirrors the one on the setup landing page (app/setup/index.php) and prevents
// the unauthenticated processor from being replayed to create a new admin.
$db->whereEq('role_id', 1);
if ((int) $db->getValue("user_details", "count(*)") !== 0) {
    header("Location:/login/login.php");
    exit;
}

// Sign-in finds a user by login ID alone. A user made before setup, such as
// an API user, may already hold this one. Refuse before anything is written.
if (strlen((string) $loginId) > UsersService::LOGIN_ID_MAX_LENGTH) {
    $_SESSION['alertMsg'] = _translate("Login ID can be at most 255 characters long.");
    MiscUtility::redirect('/setup/index.php');
}
if ($usersService->isLoginIdTaken((string) $loginId)) {
    $_SESSION['alertMsg'] = _translate("This login ID is already in use. Enter a different login ID.");
    MiscUtility::redirect('/setup/index.php');
}

$activeModulesArr = SystemService::getActiveModules();

$stsURL = $general->getRemoteURL();

function changeModuleWithQuotes($moduleArr): string
{
    return "'$moduleArr'";
}


try {
    if (!empty($userName) && !empty($password)) {

        // UPDATING s_vlsm_instance TABLE

        $data = [
            'vlsm_instance_id' => MiscUtility::generateULID(),
            'instance_mac_address' => MiscUtility::getMacAddress(),
            'instance_added_on' => DateUtility::getCurrentDateTime(),
            'instance_update_on' => DateUtility::getCurrentDateTime()
        ];

        // A setup key connected this LIS to its STS earlier in setup. Keep the
        // token that saved, or the lab is refused its next one.
        $connectedToken = (string) ($db->getValue('s_vlsm_instance', 'sts_token') ?? '');
        if ($connectedToken !== '') {
            $data['sts_token'] = $connectedToken;
        }

        // deleting just in case there is a row already inserted
        $db->delete('s_vlsm_instance');
        $db->insert('s_vlsm_instance', $data);


        // UPDATING SYSTEM CONFIG TABLE
        $instanceType = $_POST['instanceType'];
        $db->whereEq('name', 'sc_user_type');
        $db->update("system_config", ['value' => $instanceType]);

        // A setup key named the lab, and its token is for that lab alone.
        if ($connectedToken === '' && isset($_POST['testingLab']) && $_POST['testingLab'] != "") {
            $db->whereEq('name', 'sc_testing_lab_id');
            $db->update("system_config", ['value' => $_POST['testingLab']]);
        }


        // UPDATING CONFIG FILE

        $updatedConfig = [
            // A token is for the STS that issued it, saved when the key connected.
            'remoteURL' => $connectedToken !== '' ? $stsURL : $remoteURL,
            'modules.vl' => in_array('vl', $modulesToEnable),
            'modules.eid' => in_array('eid', $modulesToEnable),
            'modules.covid19' => in_array('covid19', $modulesToEnable),
            'modules.hepatitis' => in_array('hepatitis', $modulesToEnable),
            'modules.tb' => in_array('tb', $modulesToEnable),
            'modules.cd4' => in_array('cd4', $modulesToEnable),
            'modules.generic-tests' => in_array('generic-tests', $modulesToEnable),
            // Database credentials are written verbatim into config.production.php,
            // so they must be the raw submitted values. Sanitizing them turned a
            // password like mko)(*&^ into mko)(*&amp;^ and broke every connection
            // the installed instance ever made.
            'database.host' => (empty(_rawInput('dbHostName'))) ? '127.0.0.1' : _rawInput('dbHostName'),
            'database.username' => (empty(_rawInput('dbUserName'))) ? 'root' : _rawInput('dbUserName'),
            'database.password' => (empty(_rawInput('dbPassword'))) ? 'zaq12345' : _rawInput('dbPassword'),
            'database.db' => (empty(_rawInput('dbName'))) ? 'vlsm' : _rawInput('dbName'),
            'database.port' => (empty(_rawInput('dbPort'))) ? 3306 : _rawInput('dbPort'),
        ];

        if (isset($instanceType) && trim((string) $instanceType) === 'stsmode') {
            $updatedConfig['sts.api_key'] = $configService->generateAPIKeyForSTS();
        }


        $configService->updateConfig($updatedConfig);

        // If 'instance' is set in session, unset it
        if (isset($_SESSION['instance'])) {
            unset($_SESSION['instance']);
        }
        // Clear the file cache
        (ContainerRegistry::get(FileCacheUtility::class))->clear();


        $userPassword = $usersService->passwordHash($password);
        $userId = MiscUtility::generateUUID();

        $insertData = [
            'user_id' => $userId,
            'user_name' => $userName,
            'email' => $emailId,
            'login_id' => $loginId,
            'password' => $userPassword,
            'user_locale' => $locale,
            'role_id' => 1,
            'status' => 'active'
        ];
        $db->insert('user_details', $insertData);
        $usersService->unlockLoginIds();

        $configFields = [
            'vl_form',
            'default_time_zone',
            'app_locale'
        ];

        foreach ($configFields as $field) {
            if (isset($_POST[$field]) && !in_array(trim((string) $_POST[$field]), ['', '0'], true)) {
                $data = ['value' => trim((string) $_POST[$field])];
                $db->whereEq('name', $field);
                $id = $db->update('global_config', $data);
            }
        }

        $modules = array_map("changeModuleWithQuotes", $activeModulesArr);

        $activeModules = implode(",", $modules);

        $privilegesSql = "SELECT p.privilege_id
                            FROM privileges AS p
                            INNER JOIN resources AS r ON r.resource_id=p.resource_id
                            WHERE r.module IN ($activeModules)";
        $privileges = $db->query($privilegesSql);
        foreach ($privileges as $privilege) {
            $privilegeId = (int) $privilege['privilege_id'];
            $db->rawQuery("INSERT IGNORE INTO roles_privileges_map(role_id,privilege_id) VALUES (?, ?)", [1, $privilegeId]);
        }

        if (!empty($stsURL) && $general->isLISInstance()) {
            // Mirror the first admin to the STS as an inactive profile. At setup the
            // LIS has no STS token yet, so the service falls back to the legacy
            // endpoint; once a token exists every later push goes through v2.
            ContainerRegistry::get(\App\Services\UserProfileSyncService::class)->push([
                'userId' => $userId,
                'userName' => $insertData['user_name'],
                'email' => $emailId,
                'phoneNo' => $insertData['phone_number'] ?? null,
            ], null, $stsURL);
        }

        $_SESSION['alertMsg'] = "New admin user added successfully";

        // Store credentials to flash on login page one time
        $_SESSION['setup_credentials'] = [
            'loginId' => $loginId,
            'password' => $password
        ];
    }
    header("Location:/login/login.php");
} catch (Throwable $exc) {
    LoggerUtility::logError($exc->getFile() . ':' . $exc->getLine() . ':' . $exc->getMessage(), [
        'exception' => $exc->getMessage(),
        'line' => $exc->getLine(),
        'file' => $exc->getFile()
    ]);
    throw $exc;
}
