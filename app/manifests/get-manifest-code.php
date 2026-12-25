<?php

// Autocomplete helper for manifest codes from the `specimen_manifests` table.
// Takes `module` (test type, e.g. vl/eid/covid19) and `manifestType`
// (collection/referral). See _manifestFilter().

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestsService;
use App\Registries\ContainerRegistry;

/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$search = trim((string) ($_POST['search'] ?? ''));
$module = trim((string) ($_POST['module'] ?? ''));
$manifestType = trim((string) ($_POST['manifestType'] ?? ''));

$where = ['m.manifest_code LIKE ?'];
$params = ['%' . addcslashes($search, '\\%_') . '%'];
if ($module !== '') {
    $where[] = 'm.module = ?';
    $params[] = $module;
}
if ($manifestType !== '') {
    $where[] = 'm.manifest_type = ?';
    $params[] = $manifestType;
}

// Only manifests with samples of the user's facilities and lab, as in get-batch-code-helper.php.
// Before the limit: other labs' manifests must not push out the user's own.
$scope = [];
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $scope[] = 'vl.facility_id IN (' . $db->inIntList($_SESSION['facilityMap']) . ')';
}
$isReferral = $manifestType === 'referral' && isset(TestsService::getTestTypes()[$module])
    && TestsService::isReferrable($module);
if ($labScope = $general->labScopeWhere('vl')) {
    // A referral keeps the sending lab in lab_id. The lab that gets it may find it too.
    $ownLabId = (int) $general->getOwnLabId();
    $scope[] = $isReferral && $ownLabId > 0 ? "($labScope OR vl.referred_to_lab_id = $ownLabId)" : $labScope;
}
if ($scope !== []) {
    // The test type names the table that holds the samples.
    if (!isset(TestsService::getTestTypes()[$module])) {
        echo json_encode([]);
        return;
    }
    $formTable = TestsService::getTestTableName($module);
    $codeColumn = $isReferral ? 'referral_manifest_code' : 'sample_package_code';
    // NO_SEMIJOIN: look up each manifest's samples and stop at the limit. MySQL otherwise
    // reads every sample first.
    $where[] = "EXISTS (SELECT /*+ NO_SEMIJOIN() */ 1 FROM $formTable vl WHERE vl.$codeColumn = m.manifest_code AND "
        . implode(' AND ', $scope) . ')';
}

$results = $db->rawQuery(
    'SELECT m.manifest_code FROM specimen_manifests m WHERE ' . implode(' AND ', $where)
        . ' ORDER BY m.manifest_id DESC LIMIT 25',
    $params
);

$options = array_values(array_filter(array_map(
    static fn($row) => $row['manifest_code'] ?? null,
    $results ?? []
)));

echo json_encode($options);
