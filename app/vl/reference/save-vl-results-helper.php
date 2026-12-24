<?php

use App\Utilities\MiscUtility;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Repositories\Reference\ReferenceDataRepository;

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());
// Stored values are read raw: _sanitizeInput() is an HTML sanitizer and would
// persist "< 20 copies/mL" or "Detected & Confirmed" with entities. Escaping
// belongs to rendering.
$resultName = trim((string) _rawInput("resultName", ""));
$interpretation = (string) _rawInput("interpretation", "");

/** @var ReferenceDataRepository $referenceData */
$referenceData = ContainerRegistry::get(ReferenceDataRepository::class);


if ($resultName !== "") {
	// NULL means the result is available on every instrument.
	// A page that was open before an update still posts the IDs with commas between them.
	$posted = (string) ($_POST['selectedInstruments'] ?? '');
	$instruments = $posted === '' || strpbrk($posted, '"[]{}') !== false
		? MiscUtility::postedTexts($posted)
		: explode(',', $posted);
	$jsonInstruments = $instruments === [] ? null : json_encode($instruments);
	$resultId = (isset($_POST['resultId']) && $_POST['resultId'] != "")
		? (int) base64_decode((string) $_POST['resultId'], true)
		: null;
	$lastId = $referenceData->save(
		'vl-result',
		'vl',
		$resultName,
		(string) ($_POST['resultStatus'] ?? ''),
		[
			'interpretation' => $interpretation,
			'available_for_instruments' => $jsonInstruments,
		],
		$resultId
	);
	if ($lastId > 0) {
		$_SESSION['alertMsg'] = _translate("VL Results details saved successfully");
	}
}
MiscUtility::redirect("/vl/reference/vl-results.php");
