<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Services\TestsService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\ListTotal;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use App\Services\ManifestMoveService;
use App\Utilities\DataTableUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);


/** @var TestRequestsService $testRequestsService */
$testRequestsService = ContainerRegistry::get(TestRequestsService::class);

/** @var UsersService $usersService */
$usersService = ContainerRegistry::get(UsersService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody(), nullifyEmptyStrings: true);

if ($general->isSTSInstance()) {
    $sCode = 'remote_sample_code';
} elseif ($general->isLISInstance() || $general->isStandaloneInstance()) {
    $sCode = 'sample_code';
}

if (empty($_POST['module'])) {
    echo json_encode([]);
    exit;
}

$testType = (string) $_POST['module'];
// getTestTableName() throws on an unknown type, so past this point
// $testType is a whitelisted test-type slug and safe to reuse.
$tableName = TestsService::getTestTableName($testType);
$primaryKey = TestsService::getPrimaryColumn($testType);

$sql = "UPDATE specimen_manifests
                SET lab_id = (SELECT lab_id FROM $tableName WHERE $tableName.sample_package_id = specimen_manifests.manifest_id and lab_id > 0 limit 1)
                WHERE specimen_manifests.lab_id is null OR specimen_manifests.lab_id = 0";

// The request for the rows has done this before the one for the total.
if (!ListTotal::only()) {
    $db->rawQuery($sql);
}

// $sql = "UPDATE $tableName
//         SET lab_id = (SELECT lab_id
//                         FROM specimen_manifests
//                         WHERE lab_id > 0
//                         AND specimen_manifests.manifest_code = $tableName.sample_package_code
//                         LIMIT 1)
//         WHERE lab_id IS NULL OR lab_id = 0";

// $db->rawQuery($sql);


$vlForm = (int) $general->getGlobalConfig('vl_form');

$aColumns = ['p.manifest_code', 'p.module', 'facility_name', "DATE_FORMAT(p.request_created_datetime,'%d-%b-%Y %H:%i:%s')"];
$orderColumns = ['p.manifest_code', 'p.module', 'facility_name', 'p.number_of_samples', 'p.request_created_datetime'];

$sOffset = $sLimit = null;
if (isset($_POST['iDisplayStart']) && $_POST['iDisplayLength'] != '-1') {
    $sOffset = (int) $_POST['iDisplayStart'];
    $sLimit = (int) $_POST['iDisplayLength'];
}

$sOrder = DataTableUtility::buildOrder($_POST, $orderColumns);

$sWhere = [];
$sWhere[] = "p.module = '$testType'";
$columnSearch = $general->multipleColumnSearch($_POST['sSearch'] ?? null, $aColumns);
if (!empty($columnSearch)) {
    $sWhere[] = $columnSearch;
}


$sQuery = "SELECT p.request_created_datetime,
            p.manifest_code, p.manifest_status,
            p.module, p.manifest_id, p.number_of_samples, p.manifest_type,
            lab.facility_name as labName
            FROM specimen_manifests p
            LEFT JOIN facility_details lab on lab.facility_id = p.lab_id";

// Facility isolation via the manifest's samples. Cloud-LIS receiving: a referred
// manifest's samples keep the sending site's facility_id, so the EXISTS check
// alone would hide it -- when the session carries a lab id (cloud-LIS only; null
// for every existing LIS/STS user, so a no-op for them) also admit manifests this
// lab processes via an additive OR (specimen_manifests.lab_id is backfilled to the
// processing lab by the UPDATE above).
// A lab user is scoped by lab, and has no facility map: only their lab's
// manifests. Cloud LIS mode never reaches this STS page (UsersService::STS_ONLY_PAGES),
// so this holds only if that ever changes.
if ($general->hasNoAssignedLab()) {
    $sWhere[] = ' 1=0 ';
} elseif ($general->isCloudLisNonAdmin()) {
    $sWhere[] = ' p.lab_id = ' . (int) $_SESSION['labId'] . ' ';
}

if (!empty($_SESSION['facilityMap'])) {
    $manifestExists = " EXISTS (SELECT 1 FROM $tableName t WHERE t.sample_package_code = p.manifest_code AND t.facility_id IN(" . $_SESSION['facilityMap'] . ")) ";
    if (!empty($_SESSION['labId'])) {
        $sWhere[] = " ( $manifestExists OR p.lab_id = " . (int) $_SESSION['labId'] . " ) ";
    } else {
        $sWhere[] = $manifestExists;
    }
}

$sWhere = $sWhere === [] ? [] : ' WHERE ' . implode(' AND ', $sWhere);

$sQuery = $sQuery . ' ' . $sWhere;
if (!empty($sOrder) && $sOrder !== '') {
    $sOrder = preg_replace('/\s+/', ' ', $sOrder);
    $sQuery = $sQuery . ' ORDER BY ' . $sOrder;
}

if (isset($sLimit) && isset($sOffset)) {
    $sQuery = $sQuery . ' LIMIT ' . $sOffset . ',' . $sLimit;
}
// An array, not a generator: the rows are read twice, for the Move buttons first.
[$rResult, $resultCount] = $db->getDataAndCount($sQuery, returnGenerator: false);


$output = [
    "sEcho" => (int) $_POST['sEcho'],
    "iTotalRecords" => $resultCount,
    "iTotalDisplayRecords" => $resultCount,
    "aaData" => []
];

$editUrl = '/manifests/edit.php?t=' . $testType;

$editAllowed = false;
if (_isAllowed($editUrl)) {
    $editAllowed = true;
}

// Moving is for administrators on the STS, and for collection manifests only.
$moveUrl = '/manifests/move.php?t=' . $testType;
$moveAllowed = $general->isSTSInstance() && !$general->isCloudLISMode() && _isAllowed($moveUrl);
// A manifest with a tested sample cannot move: no button for it.
$testedManifests = [];
if ($moveAllowed && $rResult !== []) {
    /** @var ManifestMoveService $manifestMoveService */
    $manifestMoveService = ContainerRegistry::get(ManifestMoveService::class);
    $testedManifests = $manifestMoveService->testedManifestIds($testType, array_column($rResult, 'manifest_id'));
}

foreach ($rResult as $aRow) {

    $packageId = base64_encode((string) $aRow['manifest_id']);
    //$packageCode = ($aRow['manifest_code']);
    $printManifestPdfText = _translate("Print Manifest PDF");

    $printBarcode = <<<BARCODEBUTTON
    <a href="javascript:void(0);" onclick="generateManifestPDF('{$packageId}');" class="btn btn-info btn-xs print-manifest" data-package-id="{$packageId}" title="{$printManifestPdfText}">
        <em class="fa-solid fa-barcode"></em> {$printManifestPdfText}
    </a>
    BARCODEBUTTON;

    $disable = '';
    $pointerEvent = '';
    if ($aRow['manifest_status'] === TestRequestsService::MANIFEST_RECEIVED) {
        $pointerEvent = "pointer-events:none;";
        $disable = "disabled";
    }

    $editBtn = '';
    if ($editAllowed) {
        $editBtn = '<a href="' . $editUrl . '&id=' . base64_encode((string) $aRow['manifest_id']) . '" class="btn btn-primary btn-xs" ' . $disable . ' style="margin-right: 2px;' . $pointerEvent . '" title="' . _htmlTranslate("Edit") . '"><em class="fa-solid fa-pen-to-square"></em> ' . _translate("Edit") . '</a>';
    }
    $moveBtn = '';
    if (
        $moveAllowed
        && ($aRow['manifest_type'] ?? 'collection') !== 'referral'
        && !in_array((int) $aRow['manifest_id'], $testedManifests, true)
    ) {
        $moveBtn = '<a href="' . $moveUrl . '&code=' . urlencode((string) $aRow['manifest_code'])
            . '" class="btn btn-default btn-xs" style="margin-right: 2px;"'
            . ' title="' . _htmlTranslate("Move this manifest to another testing lab")
            . '"><em class="fa-solid fa-angles-right"></em> ' . _translate("Move") . '</a>';
    }
    if ($testType == 'generic-tests') {
        $aRow['module'] = "OTHER LAB TESTS ";
    }
    $row = [];
    $row[] = $aRow['manifest_code'];
    $row[] = strtoupper((string) $aRow['module']);
    $row[] = $aRow['labName'];
    $row[] = $aRow['number_of_samples'];
    $row[] = DateUtility::humanReadableDateFormat($aRow['request_created_datetime'] ?? '', true);
    $row[] = $editBtn . $moveBtn . '&nbsp;&nbsp;' . $printBarcode;

    $output['aaData'][] = $row;
}
echo json_encode($output);
