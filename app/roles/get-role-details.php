<?php

use App\Services\CommonService;
use App\Utilities\AccessTypeUtility;
use App\Utilities\DataTableUtility;
use App\Registries\ContainerRegistry;

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Only an STS has two kinds of role, so only an STS shows the Access column.
// The column positions here must match the table headers in roles.php.
$showAccess = $general->isSTSInstance();
$orderColumns = $showAccess
    ? ['r.role_name', 'r.access_type', 'r.status', 'active_users', null]
    : ['r.role_name', 'r.status', 'active_users', null];

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);

// Inactive roles always sit below the active ones, whatever column is sorted.
$sOrder = "(r.status = 'inactive')";
$requestedOrder = DataTableUtility::buildOrder($_POST, $orderColumns);
$sOrder .= ', ' . ($requestedOrder ?? 'r.role_name ASC');

$sWhere = ["(r.role_code IS NULL OR r.role_code != 'API')"];
$params = [];

$accessType = $showAccess ? AccessTypeUtility::requested($_POST['accessType'] ?? null) : null;
if ($accessType !== null) {
    $sWhere[] = "r.access_type = ?";
    $params[] = $accessType;
}

if (!empty($_POST['status'])) {
    $sWhere[] = "r.status = ?";
    $params[] = (string) $_POST['status'];
}

if (!empty($_POST['permission'])) {
    $sWhere[] = "r.role_id IN (SELECT role_id FROM roles_privileges_map WHERE privilege_id = ?)";
    $params[] = (int) $_POST['permission'];
}

$search = DataTableUtility::buildSearchWhere($_POST, ['r.role_name', 'r.role_code']);
if ($search !== null) {
    [$searchSql, $searchParams] = $search;
    $sWhere[] = $searchSql;
    array_push($params, ...$searchParams);
}

// Count the users the users list would show for this role, so the number and
// the list it links to agree.
$userScope = $general->labAdminScopeWhere('testing_lab_id', 'ud');
$userScope = $userScope !== '' ? " AND $userScope" : '';

$sQuery = "SELECT r.*,
            (SELECT COUNT(*) FROM user_details ud
                WHERE ud.role_id = r.role_id AND ud.status = 'active' $userScope) AS active_users
            FROM roles r
            WHERE " . implode(' AND ', $sWhere) . "
            ORDER BY $sOrder";

if (isset($sLimit, $sOffset)) {
    $sQuery .= " LIMIT $sOffset, $sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery, $params);

$output = [
    "sEcho" => (int) $_POST['sEcho'],
    "iTotalRecords" => $resultCount,
    "iTotalDisplayRecords" => $resultCount,
    "aaData" => [],
];

$canEdit = _isAllowed("/roles/edit-role.php");
foreach ($rResult as $aRow) {
    $row = [];
    $row[] = _escapeRequestValue($aRow['role_name'])
        . (empty($aRow['role_code'])
            ? ''
            : '<span class="list-subtext">' . _escapeRequestValue($aRow['role_code']) . '</span>');
    if ($showAccess) {
        $row[] = AccessTypeUtility::label($aRow['access_type'] ?? null);
    }
    $row[] = AccessTypeUtility::statusLabel($aRow['status'] ?? null);

    $users = (int) $aRow['active_users'];
    $row[] = $users === 0
        ? '<span class="text-muted">' . _translate("No users") . '</span>'
        : '<a href="/users/users.php?role=' . (int) $aRow['role_id'] . '">'
        . ($users === 1 ? _translate("1 user") : sprintf(_translate("%s users"), $users)) . '</a>';

    if ($canEdit) {
        // The superadmin role (id 1) is shown but not editable -- it bypasses ACL
        // and its privileges must not be narrowed, so no edit button is offered.
        if ((int) $aRow['role_id'] === 1) {
            $row[] = '<span class="text-muted">' . _translate("Full access, cannot be edited") . '</span>';
        } else {
            $row[] = '<a href="edit-role.php?id=' . base64_encode((string) $aRow['role_id']) . '"'
                . ' class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . _translate("Edit") . '">'
                . '<em class="fa-solid fa-pen-to-square"></em> ' . _translate("Edit") . '</a>';
        }
    }
    $output['aaData'][] = $row;
}

echo json_encode($output);
