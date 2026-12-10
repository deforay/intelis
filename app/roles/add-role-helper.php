<?php

use App\Utilities\LoggerUtility;
use App\Utilities\SingleLineText;
use App\Services\DatabaseService;
use App\Services\CommonService;
use App\Utilities\RoleCodeRule;
use App\Utilities\PrivilegeTree;
use App\Utilities\RoleNameRule;
use App\Registries\ContainerRegistry;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Only a user who can add roles may reach this helper.
_requirePrivilege('/roles/add-role.php');

// Only an STS offers a choice of Access Type. Every other install is a lab,
// so its roles are always Testing Lab roles, whatever the POST says.
/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
if (!$general->isSTSInstance()) {
        $_POST['accessType'] = 'testing-lab';
}

// Pasted names can carry line breaks and characters nobody sees; see SingleLineText.
foreach (['roleName', 'roleCode'] as $field) {
        if (isset($_POST[$field])) {
                $_POST[$field] = SingleLineText::clean((string) $_POST[$field]);
        }
}

// The form caps the name too, but a request can skip the form.
if (RoleNameRule::isTooLong($_POST['roleName'] ?? '')) {
        $_SESSION['alertMsg'] = RoleNameRule::tooLongMessage();
        header("Location:add-role.php");
        return;
}

$tableName1 = "roles";
$tableName2 = "roles_privileges_map";
try {
        if (isset($_POST['roleName']) && trim((string) $_POST['roleName']) !== "") {
                // The code is made from the name when the one typed has no letter
                // (people typed "123"), and made unique among the saved codes.
                $takenCodes = array_column(
                        $db->rawQuery("SELECT role_code FROM roles WHERE role_code IS NOT NULL"),
                        'role_code'
                );
                $roleCode = RoleCodeRule::forNewRole($_POST['roleCode'] ?? '', $_POST['roleName'], $takenCodes);
                $data = ['role_name' => $_POST['roleName'], 'role_code' => $roleCode, 'status' => $_POST['status'], 'access_type' => $_POST['accessType'], 'landing_page' => $_POST['landingPage']];
                $db->insert($tableName1, $data);
                $lastId = $db->getInsertId();
                if ($lastId != 0 && $lastId != '') {
                        if (isset($_POST['resource']) && $_POST['resource'] != '') {
                                // A privilege comes with the privileges it needs (Edit needs the list page).
                                $_POST['resource'] = PrivilegeTree::grantParents((array) $_POST['resource'], PrivilegeTree::storedParents($db));
                                // Server-side enforcement of the Access Type -> show_mode boundary
                                // (the JS filter in _privilege-matrix.php is UX only; never trust it).
                                $accessType = $_POST['accessType'] ?? '';
                                $allowedModes = $accessType === 'collection-site'
                                        ? ['sts', 'always', '']
                                        : ($accessType === 'testing-lab' ? ['lis', 'always', ''] : ['always', '']);
                                $privModeMap = [];
                                foreach ($db->rawQuery("SELECT privilege_id, show_mode FROM privileges") as $pm) {
                                        $privModeMap[(int) $pm['privilege_id']] = (string) ($pm['show_mode'] ?? 'always');
                                }
                                foreach ($_POST['resource'] as $key => $priviId) {
                                        if ($priviId == 'allow') {
                                                $mode = $privModeMap[(int) $key] ?? 'always';
                                                if (!in_array($mode, $allowedModes, true)) {
                                                        continue; // privilege not valid for this role's access type
                                                }
                                                $value = ['role_id' => $lastId, 'privilege_id' => $key];
                                                $db->insert($tableName2, $value);
                                        }
                                }
                        }
                        $_SESSION['alertMsg'] = _translate("Roles Added successfully");
                }
        }
        header("Location:roles.php");
} catch (Exception $exc) {
        LoggerUtility::logError($exc->getMessage());
        throw $exc;
}
