<?php


use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\DataTableUtility;
use App\Registries\AppRegistry;
use App\Services\STS\MetadataTokenGate;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$tableName = "global_config";



$aColumns = ['name', 'value'];



$sTable = $tableName;

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);


$sOrder = "";
$sOrder = DataTableUtility::buildOrder($_POST, $aColumns) ?? '';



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



// The secrets every lab shares are for no one to read, also not through the search box.
$secrets = "'" . implode("', '", MetadataTokenGate::SECRET_CONFIG) . "'";
$sQuery = "SELECT * FROM global_config";

if ($sWhere !== '' && $sWhere !== '0') {
    $sWhere = "WHERE status = 'active' AND name NOT IN ($secrets) AND $sWhere";
    $sQuery = "$sQuery $sWhere";
} else {
    $sQuery = "$sQuery WHERE status = 'active' AND name NOT IN ($secrets) ";
}

if (isset($_POST['category']) && $_POST['category']) {
    $sQuery = $sQuery . 'AND category like "' . $db->escape((string) $_POST['category']) . '"';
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
    // Labels come from global_config rows: translated when the catalogue has them.
    $row[] = _htmlTranslate((string) $aRow['display_name']);
    if ($aRow['display_name'] == 'Patient ART Number Date' && $aRow['value'] == 'no') {
        $aRow['value'] = _translate('Month and Year');
    } elseif ($aRow['display_name'] == 'Patient ART Number Date' && $aRow['value'] == 'yes') {
        $aRow['value'] = _translate('Full Date');
    }
    if ($aRow['name'] == 'vl_form' && trim((string) $aRow['value']) !== '') {
        $query = "SELECT * FROM s_available_country_forms WHERE vlsm_country_id= ?";
        $formResult = $db->rawQuery($query, [$aRow['value']]);
        $aRow['value'] = $formResult[0]['form_name'];
    }
    $row[] = $aRow['value'];
    $output['aaData'][] = $row;
}
echo json_encode($output);
