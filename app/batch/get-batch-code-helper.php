<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Services\TestsService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

if (empty($_POST['type'])) {
    echo "";
    exit;
}

$testType = (string) $_POST['type'];
$where = ['b.test_type = ?'];
$params = [$testType];
if (isset($_POST['search']) && $_POST['search'] != "") {
    $where[] = 'b.batch_code LIKE ?';
    $params[] = '%' . addcslashes((string) $_POST['search'], '\\%_') . '%';
}

// Only batches with samples of the user's facilities and lab, as in get-batches.php.
// Before the limit: other labs' batches must not push out the user's own.
$scope = [];
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $scope[] = 'vl.facility_id IN (' . $_SESSION['facilityMap'] . ')';
}
if ($labScope = $general->labScopeWhere('vl')) {
    $scope[] = $labScope;
}
if ($scope !== []) {
    $formTable = TestsService::getTestTableName($testType);
    $where[] = "EXISTS (SELECT 1 FROM $formTable vl WHERE vl.sample_batch_id = b.batch_id AND "
        . implode(' AND ', $scope) . ')';
}

$query = 'SELECT b.batch_code FROM batch_details b WHERE ' . implode(' AND ', $where)
    . ' ORDER BY b.batch_id DESC LIMIT 50';

$result = $db->rawQuery($query, $params);

$options = [];
foreach ($result as $batch) {
    $options[] = $batch['batch_code'];
}

echo json_encode($options);
