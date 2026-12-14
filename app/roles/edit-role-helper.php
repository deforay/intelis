<?php

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Utilities\SingleLineText;
use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Utilities\PrivilegeTree;
use App\Utilities\RoleNameRule;
use App\Services\CommonService;

$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Only a user who can edit roles may reach this helper.
_requirePrivilege('/roles/edit-role.php');

// Only an STS offers a choice of Access Type. Every other install is a lab,
// so its roles are always Testing Lab roles, whatever the POST says.
/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
if (!$general->isSTSInstance()) {
        $_POST['accessType'] = 'testing-lab';
}

$tableName1 = "roles";
$roleId = base64_decode((string) ($_POST['roleId'] ?? ''));

// The edit page refuses these two roles, but a POST can come here directly.
// The superadmin role bypasses ACL, and the API role's privileges are fixed.
$roleCode = $db->rawQueryOne("SELECT role_code FROM roles WHERE role_id = ?", [$roleId])['role_code'] ?? null;
if ((int) $roleId === 1 || $roleCode === 'API') {
        $_SESSION['alertMsg'] = _translate("This role cannot be edited");
        header("Location:roles.php");
        return;
}

// Pasted names can carry line breaks and characters nobody sees; see SingleLineText.
foreach (['roleName', 'roleCode'] as $field) {
        if (isset($_POST[$field])) {
                $_POST[$field] = SingleLineText::clean((string) $_POST[$field]);
        }
}

// The form caps the name too, but a request can skip the form. A role saved
// before the cap must be shortened when it is next edited.
if (RoleNameRule::isTooLong($_POST['roleName'] ?? '')) {
        $_SESSION['alertMsg'] = RoleNameRule::tooLongMessage();
        header("Location:edit-role.php?id=" . base64_encode((string) $roleId));
        return;
}

$db->beginTransaction();
try {


        $db->whereEq('role_id', $roleId);
        $db->delete("roles_privileges_map");

        if (isset($_POST['roleName']) && trim((string) $_POST['roleName']) !== "") {
                $data = ['role_name' => $_POST['roleName'], 'role_code' => $_POST['roleCode'], 'status' => $_POST['status'], 'access_type' => $_POST['accessType'], 'landing_page' => $_POST['landingPage']];
                $db->whereEq('role_id', $roleId);
                $db->update($tableName1, $data);
        }
        $roleQuery = "SELECT * from roles_privileges_map where role_id=?";
        $roleInfo = $db->rawQuery($roleQuery, [$roleId]);

        if (!empty($roleId) && $roleId > 0) {
                // A privilege comes with the privileges it needs (Edit needs the list page).
                $_POST['resource'] = PrivilegeTree::grantParents((array) $_POST['resource'], PrivilegeTree::storedParents($db));
                // Server-side enforcement of the Access Type -> show_mode boundary
                // (the JS filter in _privilege-matrix.php is UX only; never trust it).
                // The superadmin role (id 1) is exempt -- it keeps every privilege.
                $accessType = $_POST['accessType'] ?? '';
                $enforceMode = ((int) $roleId !== 1);
                $allowedModes = $accessType === 'collection-site'
                        ? ['sts', 'always', '']
                        : ($accessType === 'testing-lab' ? ['lis', 'always', ''] : ['always', '']);
                $privModeMap = [];
                if ($enforceMode) {
                        foreach ($db->rawQuery("SELECT privilege_id, show_mode FROM privileges") as $pm) {
                                $privModeMap[(int) $pm['privilege_id']] = (string) ($pm['show_mode'] ?? 'always');
                        }
                }
                foreach ($_POST['resource'] as $key => $priviId) {
                        if ($priviId == 'allow') {
                                if ($enforceMode) {
                                        $mode = $privModeMap[(int) $key] ?? 'always';
                                        if (!in_array($mode, $allowedModes, true)) {
                                                continue; // privilege not valid for this role's access type
                                        }
                                }
                                $value = ['role_id' => $roleId, 'privilege_id' => $key];
                                $db->insert("roles_privileges_map", $value);
                        }
                }
                $_SESSION['alertMsg'] = _translate("Role updated successfully");
        }
        $db->commitTransaction();

        header("Location:roles.php");
} catch (Exception $exc) {
        error_log($exc->getMessage());

        $db->rollbackTransaction();
        throw $exc;
}
