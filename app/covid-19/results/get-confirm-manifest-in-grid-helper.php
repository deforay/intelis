<?php


use App\Utilities\DataTableUtility;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestRequestsService;
use App\Registries\ContainerRegistry;

$sCode = 'sample_code';
/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);
$aColumns = ['p.manifest_code', 'p.module', "DATE_FORMAT(p.request_created_datetime,'%d-%b-%Y %H:%i:%s')"];
$orderColumns = ['p.manifest_id', 'p.module', 'p.manifest_code', 'p.manifest_id', 'p.request_created_datetime'];

[$sOffset, $sLimit] = DataTableUtility::paging($_POST);

$sOrder = "";
$sOrder = DataTableUtility::buildOrder($_POST, $orderColumns) ?? '';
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

$tableName = "form_covid19";
$primaryKey = "covid19_id";
$sQuery = "select p.request_created_datetime, p.manifest_code, p.manifest_status, p.module, p.manifest_id,count(vl." . $sCode . ") as sample_code from form_covid19 vl right join covid19_positive_confirmation_manifest p on vl.positive_test_manifest_id = p.manifest_id";


// A user who sees some samples only finds the manifests that hold one of them.
$scope = ContainerRegistry::get(TestRequestsService::class)->confirmationManifestScope();
$sWhere = ' WHERE ' . ($sWhere === '' ? '1=1' : $sWhere)
    . ($scope === '' ? '' : " AND vl.covid19_id IS NOT NULL $scope");
$sQuery = $sQuery . ' ' . $sWhere;
$sQuery .= ' GROUP BY p.manifest_id';
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', $sOrder);
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}
if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}

[$rResult, $resultCount] = $db->getDataAndCount($sQuery);

$output = ["sEcho" => (int) $_POST['sEcho'], "iTotalRecords" => $resultCount, "iTotalDisplayRecords" => $resultCount, "aaData" => []];
$package = false;
$edit = false;

$package = _isAllowed("/covid-19/results/generate-confirmation-manifest.php");
$edit = _isAllowed("/covid-19/results/covid-19-edit-confirmation-manifest.php");

foreach ($rResult as $aRow) {

    $printBarcode = '<a href="generate-confirmation-manifest.php?id=' . base64_encode((string) $aRow['manifest_id']) . '" class="btn btn-info btn-xs" style="margin-right: 2px;" title="Print Barcode" target="_blank"><em class="fa-solid fa-barcode"></em> Print Barcode</a>';
    $disable = '';
    $pointerEvent = '';
    if ($aRow['manifest_status'] == 'dispatch') {
        $pointerEvent = "pointer-events:none;";
        $disable = "disabled";
    }
    $row = [];
    $row[] = $aRow['manifest_code'];
    $row[] = strtoupper((string) $aRow['module']);
    $row[] = $aRow['sample_code'];
    $row[] = DateUtility::humanReadableDateFormat($aRow['request_created_datetime'] ?? '');
    if ($package || $edit) {
        if ($edit) {
            $editBtn = '<a href="covid-19-edit-confirmation-manifest.php?id=' . base64_encode((string) $aRow['manifest_id']) . '" class="btn btn-primary btn-xs" ' . $disable . ' style="margin-right: 2px;' . $pointerEvent . '" title="Edit"><em class="fa-solid fa-pen-to-square"></em> Edit</em></a>';
        } else {
            $editBtn = '';
        }
        $row[] = $editBtn . '&nbsp;&nbsp;' . $printBarcode;
    }
    $output['aaData'][] = $row;
}
echo json_encode($output);
