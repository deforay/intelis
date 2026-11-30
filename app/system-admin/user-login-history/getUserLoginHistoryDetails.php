<?php

use App\Registries\ContainerRegistry;
use App\Utilities\DataTableUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;



/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$tableName = "user_login_history";
$primaryKey = "history_id";


$aColumns = ['login_id', 'login_attempted_datetime', 'ip_address', 'browser', 'operating_system', 'login_status'];

/* Indexed column (used for fast and accurate table cardinality) */
$sIndexColumn = $primaryKey;

$sTable = $tableName;

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);



$sOrder = "";
if (isset($_POST['iSortCol_0'])) {
    $sOrder = "";
    for ($i = 0; $i < (int) $_POST['iSortingCols']; $i++) {
        if ($_POST['bSortable_' . (int) $_POST['iSortCol_' . $i]] == "true") {
            $sOrder .= $aColumns[(int) $_POST['iSortCol_' . $i]] . "
                             " . (strtolower(trim((string) ($_POST['sSortDir_' . $i] ?? ''))) === 'desc' ? 'DESC' : 'ASC') . ", ";
        }
    }
    $sOrder = substr_replace($sOrder, "", -2);
}


$sWhere = "";
if (isset($_POST['sSearch']) && $_POST['sSearch'] != "") {
    $searchArray = explode(" ", (string) $_POST['sSearch']);
    $sWhereSub = "";
    foreach ($searchArray as $search) {
        if ($sWhereSub === "") {
            $sWhereSub .= "(";
        } else {
            $sWhereSub .= " AND (";
        }
        $colSize = count($aColumns);

        for ($i = 0; $i < $colSize; $i++) {
            if ($i < $colSize - 1) {
                $sWhereSub .= $aColumns[$i] . " LIKE '%" . $db->escape($search) . "%' OR ";
            } else {
                $sWhereSub .= $aColumns[$i] . " LIKE '%" . $db->escape($search) . "%' ";
            }
        }
        $sWhereSub .= ")";
    }
    $sWhere .= $sWhereSub;
}


$sQuery = "SELECT ul.history_id,
                    ul.login_id,
                    ul.login_attempted_datetime,
                    ul.login_status,
                    ul.ip_address,
                    ul.browser,
                    ul.operating_system
                FROM user_login_history AS ul";

$start_date = '';
$end_date = '';
$cWhere = [];

if (isset($_POST['userDate']) && trim((string) $_POST['userDate']) !== '') {
    [$start_date, $end_date] = DateUtility::dayRange($_POST['userDate'] ?? '');
}

if (isset($_POST['userDate']) && trim((string) $_POST['userDate']) !== '') {
    $cWhere[] = " ul.login_attempted_datetime BETWEEN '$start_date' AND '$end_date'";
}
// print_r($cWhere);die;

if (isset($_POST['loginId']) && trim((string) $_POST['loginId']) !== '') {
    $cWhere[] = ' ul.login_id = "' . $db->escape((string) $_POST['loginId']) . '"';
}

// The search and the filters are joined with AND. They were run together with
// nothing between them, so searching while a filter was set broke the query.
$whereParts = $cWhere;
if ($sWhere !== '') {
    array_unshift($whereParts, $sWhere);
}
if ($whereParts !== []) {
    $sQuery .= ' WHERE ' . implode(' AND ', $whereParts);
}


if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', $sOrder);
    $sQuery = "$sQuery ORDER BY $sOrder";
}

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = "$sQuery LIMIT $sOffset,$sLimit";
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);


$output = [
    "sEcho" => (int) $_POST['sEcho'],
    "iTotalRecords" => $resultCount,
    "iTotalDisplayRecords" => $resultCount,
    "aaData" => []
];

foreach ($rResult as $aRow) {
    $row = [];
    // Escaped: the login id is what was typed, even through the app API, and the
    // browser and system come from the request's User-Agent header.
    $row[] = htmlspecialchars((string) $aRow['login_id'], ENT_QUOTES);
    $row[] = htmlspecialchars((string) $aRow['login_attempted_datetime'], ENT_QUOTES);
    $row[] = htmlspecialchars((string) $aRow['ip_address'], ENT_QUOTES);
    $row[] = htmlspecialchars((string) $aRow['browser'], ENT_QUOTES);
    $row[] = htmlspecialchars((string) $aRow['operating_system'], ENT_QUOTES);
    $row[] = htmlspecialchars((string) $aRow['login_status'], ENT_QUOTES);
    $output['aaData'][] = $row;
}

echo json_encode($output);
