<?php

use Psr\Http\Message\ServerRequestInterface;
use const CORE\SYSADMIN_SECRET_KEY_FILE;
use App\Services\UsersService;
use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// One submission at a time, from the count to the insert: two with the key must not
// both find no administrator and both add one. Named per database, as one MySQL
// server can hold several instances, and hashed, as a lock name is 64 characters at most.
$setupLock = "CONCAT('intelis-system-admin-setup:', MD5(DATABASE()))";
if ((int) ($db->rawQueryOne("SELECT GET_LOCK($setupLock, 5) AS locked")['locked'] ?? 0) !== 1) {
    $_SESSION['_systemAdmin']['alertMsg'] = _translate("Failed to add System Admin. Please try again.");
    header("Location:/system-admin/setup/index.php");
    return;
}

try {
    // The first administrator only: once there is one, more are added after signing in.
    if ((int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM system_admin')['n'] > 0) {
        MiscUtility::deleteFile(SYSADMIN_SECRET_KEY_FILE);
        header("Location:/system-admin/login/login.php");
        return;
    }

    $secretKey = is_file(SYSADMIN_SECRET_KEY_FILE) ? trim((string) file_get_contents(SYSADMIN_SECRET_KEY_FILE)) : '';

    // Secret key and password are read raw: the sanitized copy has been through
    // HTML Purifier, which would break the key comparison and hash a password
    // that the login form (which reads $_POST directly) can never match.
    // See _rawInput().
    $submittedKey = (string) _rawInput('secretKey');
    $submittedPassword = _rawInput('password');

    // No key file, or no key sent, is no match: an unread file is '', as is an empty field.
    if ($secretKey !== '' && $submittedKey !== '' && hash_equals($secretKey, $submittedKey)) {
        if (!empty($submittedPassword)) {
            $insertData = [
                'system_admin_email' => $_POST['email'] ?? null,
                'system_admin_login' => $_POST['loginid'],
                'system_admin_password' => $usersService->passwordHash($submittedPassword)
            ];
            $db->insert("system_admin", $insertData);
            MiscUtility::deleteFile(SYSADMIN_SECRET_KEY_FILE);
            $_SESSION['_systemAdmin']['alertMsg'] = _translate("System Admin added successfully");
            header("Location:/system-admin/login/login.php");
        }
    } else {
        $_SESSION['_systemAdmin']['alertMsg'] = _translate("Invalid Secret Key, Please enter valid key");
        header("Location:/system-admin/setup/index.php");
    }
} catch (Exception $exc) {
    $_SESSION['_systemAdmin']['alertMsg'] = _translate("Failed to add System Admin. Please try again.");
    header("Location:/system-admin/setup/index.php");
    LoggerUtility::logError($exc->getMessage(), [
        'trace' => $exc->getTraceAsString(),
        'file' => $exc->getFile(),
        'line' => $exc->getLine()
    ]);
} finally {
    $db->rawQuery("SELECT RELEASE_LOCK($setupLock)");
}
