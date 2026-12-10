<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\AccessTypeUtility;
use App\Utilities\DataTableUtility;
use App\Utilities\JsonUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// Only an STS has Cloud LIS and STS users, so only an STS shows which system a
// user signs in to and their lab or facilities. The column positions here must
// match the table headers in users.php.
$showAccess = $general->isSTSInstance();
$orderColumns = $showAccess
    // Lab or facilities is not sortable: it holds a lab name or a facility count.
    ? ['ud.user_name', 'ud.email', 'r.access_type', 'r.role_name', null, 'ud.status', null]
    : ['ud.user_name', 'ud.email', 'r.role_name', 'ud.status', null];

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);

// Inactive users always sit below the active ones, whatever column is sorted.
$sOrder = "(ud.status = 'inactive')";
$requestedOrder = DataTableUtility::buildOrder($_POST, $orderColumns);
$sOrder .= ', ' . ($requestedOrder ?? 'ud.user_name ASC');

$sWhere = [];
$params = [];

$search = DataTableUtility::buildSearchWhere($_POST, ['ud.user_name', 'ud.login_id', 'ud.email', 'r.role_name']);
if ($search !== null) {
    [$searchSql, $searchParams] = $search;
    $sWhere[] = $searchSql;
    array_push($params, ...$searchParams);
}

$accessType = $showAccess ? AccessTypeUtility::requested($_POST['accessType'] ?? null) : null;
if ($accessType !== null) {
    $sWhere[] = "r.access_type = ?";
    $params[] = $accessType;
}

if (!empty($_POST['role'])) {
    $sWhere[] = "ud.role_id = ?";
    $params[] = (int) $_POST['role'];
}

if (!empty($_POST['status'])) {
    $sWhere[] = "ud.status = ?";
    $params[] = (string) $_POST['status'];
}

// Lab scope (users): LIS = own lab + unassigned; cloud-LIS = strictly own lab
// (fail closed); STS = all. AJAX endpoint -- bypasses ACL, so it self-guards.
if ($scope = $general->labAdminScopeWhere('testing_lab_id', 'ud')) {
    $sWhere[] = $scope;
}

$sQuery = "SELECT ud.user_id,
            ud.user_name,
            ud.login_id,
            ud.interface_user_name,
            ud.email,
            ud.status,
            r.role_name,
            r.access_type,
            lab.facility_name AS lab_name,
            (SELECT COUNT(*) FROM user_facility_map ufm WHERE ufm.user_id = ud.user_id) AS facility_count
            FROM user_details as ud
            LEFT JOIN roles as r ON ud.role_id=r.role_id
            LEFT JOIN facility_details as lab ON lab.facility_id = ud.testing_lab_id";

if ($sWhere !== []) {
    $sQuery .= ' WHERE ' . implode(' AND ', $sWhere);
}
$sQuery .= " ORDER BY $sOrder";

if (isset($sLimit, $sOffset)) {
    $sQuery .= " LIMIT $sOffset, $sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery, $params);

$output = [
    "sEcho" => (int) $_POST['sEcho'],
    "iTotalRecords" => $resultCount,
    "iTotalDisplayRecords" => $resultCount,
    "aaData" => []
];

$canEdit = _isAllowed("/users/edit-user.php");
foreach ($rResult as $aRow) {
    $user = _escapeRequestValue($aRow['user_name'])
        . '<span class="list-subtext">' . _escapeRequestValue($aRow['login_id']) . '</span>';
    $interfaceNames = json_decode((string) ($aRow['interface_user_name'] ?? ''), true);
    if (is_array($interfaceNames) && $interfaceNames !== []) {
        $user .= '<span class="list-subtext">' . _translate("Instrument name") . ': '
            . _escapeRequestValue(implode(", ", $interfaceNames)) . '</span>';
    }

    $row = [];
    $row[] = $user;
    $row[] = _escapeRequestValue($aRow['email'] ?? '');
    if ($showAccess) {
        $row[] = AccessTypeUtility::label($aRow['access_type'] ?? null);
    }
    $row[] = _escapeRequestValue($aRow['role_name'] ?? '');
    if ($showAccess) {
        // A Cloud LIS user works as one lab; an STS user sees the facilities mapped to them.
        if (($aRow['access_type'] ?? null) === AccessTypeUtility::TESTING_LAB) {
            $row[] = isset($aRow['lab_name'])
                ? _escapeRequestValue($aRow['lab_name'])
                : '<span class="text-muted">' . _translate("No lab yet") . '</span>';
        } else {
            $facilities = (int) $aRow['facility_count'];
            $row[] = $facilities === 0
                ? '<span class="text-muted">' . _translate("No facilities yet") . '</span>'
                : ($facilities === 1 ? _translate("1 facility") : sprintf(_translate("%s facilities"), $facilities));
        }
    }
    $row[] = AccessTypeUtility::statusLabel($aRow['status'] ?? null);
    if ($canEdit) {
        $row[] = '<a href="edit-user.php?id=' . base64_encode((string) $aRow['user_id']) . '"'
            . ' class="btn btn-primary btn-xs" style="margin-right: 2px;" title="' . _translate("Edit") . '">'
            . '<em class="fa-solid fa-pen-to-square"></em> ' . _translate("Edit") . '</a>';
    }
    $output['aaData'][] = $row;
}
header('Content-Type: application/json');
echo JsonUtility::encodeUtf8Json($output);
