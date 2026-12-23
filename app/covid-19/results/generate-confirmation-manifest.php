<?php

// Shows the manifest of positive COVID-19 samples sent for confirmation.
use App\Helpers\ManifestSheet;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TestRequestsService;
use App\Utilities\MiscUtility;
use Psr\Http\Message\ServerRequestInterface;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var TestRequestsService $testRequestsService */
$testRequestsService = ContainerRegistry::get(TestRequestsService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_GET = _sanitizeInput($request->getQueryParams());

$manifest = $db->rawQueryOne(
    'SELECT manifest_id, manifest_code FROM covid19_positive_confirmation_manifest WHERE manifest_code = ?',
    [trim((string) base64_decode((string) ($_GET['id'] ?? '')))]
);
// A session acting as one lab prints only its own samples.
$printScope = $testRequestsService->manifestPrintScope();
$samples = empty($manifest) ? [] : $db->rawQuery(
    "SELECT vl.sample_code as remote_sample_code,
            vl.patient_id, vl.patient_name, vl.patient_surname, vl.is_encrypted,
            vl.patient_dob, vl.patient_gender, vl.sample_collection_date,
            fd.facility_name as clinic_name,
            fd.facility_district,
            l.facility_name as lab_name
        FROM form_covid19 as vl
        LEFT JOIN facility_details as fd ON fd.facility_id = vl.facility_id
        LEFT JOIN facility_details as l ON l.facility_id = vl.lab_id
        WHERE vl.positive_test_manifest_id = ? $printScope
        ORDER BY vl.sample_code ASC",
    [$manifest['manifest_id']]
);
if (empty($manifest) || ($samples === [] && $printScope !== '')) {
    echo _translate('Unable to generate manifest PDF', true);
    return;
}

$name = ContainerRegistry::get(ManifestSheet::class)->save(
    title: _translate('Covid-19 Positive Confirmation Manifest'),
    config: $general->getGlobalConfig(),
    manifestCode: (string) $manifest['manifest_code'],
    labName: (string) ($samples[0]['lab_name'] ?? ''),
    columns: ManifestSheet::patientColumns(true),
    samples: ManifestSheet::patientSamples($testRequestsService->decryptManifestRows(
        $samples,
        ['patient_id', 'patient_name', 'patient_surname'],
        ['patient_name', 'patient_surname']
    ), true),
);
$file = MiscUtility::buildSafePath(VAR_TEMP_PATH, ['sample-manifests']) . DIRECTORY_SEPARATOR . $name;
$pdf = (string) file_get_contents($file);
MiscUtility::deleteFile($file);
if (!headers_sent()) {
    header('Content-Type: application/pdf');
    header('Content-Disposition: inline; filename="' . $name . '"');
    // Patient data: no shared cache keeps a copy
    header('Cache-Control: private, no-store');
}
echo $pdf;
