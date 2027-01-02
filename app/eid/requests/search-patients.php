<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\PatientsService;

/** @var PatientsService $patientsService */
$patientsService = ContainerRegistry::get(PatientsService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$childText = trim((string) ($_POST['childIdNo'] ?? $_POST['artPatientNo'] ?? ''));
$mother = $childText === '';
$text = $mother ? (string) ($_POST['motherNo'] ?? '') : $childText;

// 1 when the search finds anybody, for the page to open the list
echo (int) ($patientsService->searchRequestIds('form_eid', $text, $mother, limit: 1) !== []);
