<?php

use Psr\Http\Message\ServerRequestInterface;
use App\Utilities\CollectionArea;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Helpers\ManifestSheet;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

$id = base64_decode((string) $_POST['id']);
if (isset($_POST['frmSrc']) && trim((string) $_POST['frmSrc']) === 'pk2') {
    $id = $_POST['ids'];
}

if (trim((string) $id) !== '') {

    /** @var TestRequestsService $testRequestsService */
    $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
    // A session acting as one lab prints only its own samples.
    $printScope = $testRequestsService->manifestPrintScope();

    $sQuery = "SELECT remote_sample_code," . CollectionArea::facilityName('vl', 'fd') . " as clinic_name, " . CollectionArea::district('vl', 'fd') . " as facility_district,vl.patient_first_name,vl.patient_last_name,vl.is_encrypted,patient_dob,patient_age_in_years,sample_collection_date,patient_gender,patient_id,pd.manifest_code, l.facility_name as lab_name from specimen_manifests as pd Join form_generic as vl ON vl.sample_package_id=pd.manifest_id LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id LEFT JOIN facility_details as l ON l.facility_id = COALESCE(vl.lab_id, pd.lab_id) where pd.manifest_id IN(" . $db->inIntList($id) . ")" . $printScope . " ORDER BY remote_sample_code ASC";
    $result = $testRequestsService->decryptManifestRows(
        $db->query($sQuery) ?: [],
        ['patient_id', 'patient_first_name', 'patient_last_name'],
        ['patient_first_name', 'patient_last_name']
    );


    $labname = $result[0]['lab_name'] ?? "";

    $bQuery = "SELECT * from specimen_manifests as pd where manifest_id IN(" . $db->inIntList($id) . ")";

    $bResult = $db->query($bQuery);
    if (!$testRequestsService->mayPrintManifests($bResult ?: [], 'form_generic')) {
        $bResult = [];
    }
    $showPatientName = $testRequestsService->showsPatientNamesOnManifest('generic-tests', $bResult[0] ?? null);
    if (!empty($bResult)) {


        $testRequestsService->recordManifestPrint($bResult);

        echo ContainerRegistry::get(ManifestSheet::class)->save(
            title: _translate('Lab Tests Sample Referral Manifest'),
            config: $general->getGlobalConfig(),
            manifestCode: (string) $bResult[0]['manifest_code'],
            labName: $labname,
            columns: ManifestSheet::patientColumns($showPatientName),
            samples: ManifestSheet::patientSamples($result, $showPatientName),
            history: $bResult[0]['manifest_change_history'] ?? null,
        );
    }
}
