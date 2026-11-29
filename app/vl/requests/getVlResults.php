<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\VlService;

/** @var VlService $vlService */
$vlService = ContainerRegistry::get(VlService::class);


// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$configId = null;
if (isset($_POST['instrumentId'])) {
  $configId = $_POST['instrumentId'];
}

$vlResults = $vlService->getVlResults($configId);
$option = "";
foreach ($vlResults as $res) {
  $result = _escapeRequestValue($res['result']);
  $option .= "<option value='$result'>$result</option>";
}
echo $option;
