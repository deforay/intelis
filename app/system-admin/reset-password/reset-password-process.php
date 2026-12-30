<?php

use App\Services\UsersService;
use App\Registries\ContainerRegistry;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// Only what the form offers: any other status would be saved without the
// credentials being cleared.
if (!in_array($_POST['status'] ?? null, ['active', 'inactive'], true)) {
    $_SESSION['_systemAdmin']['alertMsg'] = _translate("Select the status");
    MiscUtility::redirect('/system-admin/reset-password/reset-password.php');
}

try {
    $userId = base64_decode((string) $_POST['userId']);
    if (isset($_POST['password']) && trim((string) $_POST['password']) !== "") {
        $data['password'] = $usersService->passwordHash($_POST['password']);
        $data['status'] = $_POST['status'];
        $data['updated_datetime'] = DateUtility::getCurrentDateTime();

        // An inactive user keeps no password and no token. One made active again
        // does not get back a token kept from before.
        $inactive = $data['status'] === 'inactive';
        $before = $db->rawQueryOne('SELECT status FROM user_details WHERE user_id = ?', [$userId]);
        if ($inactive) {
            $data['password'] = null;
            $data['force_password_reset'] = 0;
        }
        if ($inactive || strtolower((string) ($before['status'] ?? '')) !== 'active') {
            $data = array_merge($data, $usersService->newTokenColumns(null));
        }
        $db->whereEq('user_id', $userId);
        $db->update('user_details', $data);
        $_SESSION['_systemAdmin']['alertMsg'] = $inactive
            ? _translate("User updated successfully")
            : _translate("Password updated successfully");
    }
    header("Location:/system-admin/reset-password/reset-password.php");
} catch (Exception $exc) {
    error_log($exc->getMessage());
    throw $exc;
}
