<?php

use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use App\Services\UsersService;




$tableName = "system_admin";
$adminUsername = trim((string) $_POST['username']);
$adminPassword = trim((string) $_POST['password']);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// A system admin's attempts are kept apart from user logins: recorded with the
// user id 'system-admin', which no user has (user ids are UUIDs), and counted only
// with it. A user whose login id happens to match cannot reset or add to the count.
$historyLoginId = 'system-admin:' . $adminUsername;
$historyUserId = 'system-admin';


try {
    $adminCount = $db->getValue("system_admin", "count(*)");
    if ($adminCount != 0) {
        if ($usersService->isLoginLocked($historyLoginId, $historyUserId)) {
            // The password is not checked at all, so guessing gets no further.
            // Not recorded: counted, anyone could keep the login locked.
            throw new SystemException("Locked after too many failed attempts", 429);
        }
        if ($adminUsername !== '') {
            $params = [$adminUsername];
            $adminRow = $db->rawQueryOne("SELECT * FROM system_admin as ud WHERE ud.system_admin_login = ?", $params);

            // The admin's hash lives in system_admin, so no rehash into user_details
            $adminHash = (string) ($adminRow['system_admin_password'] ?? '');
            $verified = !empty($adminRow)
                && $usersService->passwordVerify($adminUsername, $adminPassword, $adminHash, null, false);
            $usersService->recordLoginAttempt($historyLoginId, $verified ? 'successful' : 'failed', $historyUserId);
            if ($verified) {
                $_SESSION['_systemAdmin'] = [
                    'userId' => $adminRow['system_admin_id'],
                    'userName' => $adminRow['system_admin_name'],
                ];
                header("Location:/system-admin/edit-config/index.php");
            } else {
                throw new SystemException("Invalid username or password");
            }
        } else {
            throw new SystemException("Invalid username or password");
        }
    }
} catch (SystemException $exc) {
    error_log($exc->getMessage());

    $_SESSION['_systemAdmin']['alertMsg'] = $exc->getCode() === 429
        ? _translate("Too many failed login attempts. Please try again after 15 minutes.")
        : _translate("Please check your login credentials");
    header("Location:/system-admin/login/login.php");
}
