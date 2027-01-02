<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\DatabaseService;
use App\Services\PatientsService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$artNo = $_POST['artPatientNo'];

$count = 0;
$searchTerm = '%' . $artNo . '%';
$sWhere = [];
$sWhere[] = " (vl.patient_id like ?
            OR vl.patient_name like ?
            OR vl.patient_surname like ?
            OR vl.patient_phone_number like ?) ";

if ($limit = $patientsService->searchLimit()) {
    $sWhere[] = $limit;
}

$pQuery = "SELECT COUNT(*) AS count
            FROM form_covid19 as vl
            WHERE " . implode(" AND ", $sWhere);

$pResult = $db->rawQueryOne($pQuery, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
echo $pResult['count'];
