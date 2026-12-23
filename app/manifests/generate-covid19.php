<?php

use Psr\Http\Message\ServerRequestInterface;
use const COUNTRY\SIERRA_LEONE;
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

    $sQuery = "SELECT remote_sample_code,
                    pd.number_of_samples,
                    fd.facility_name as clinic_name,
                    fd.facility_district,
                    vl.patient_name, vl.patient_surname, vl.is_encrypted,
                    vl.patient_dob,
                    vl.patient_age,
                    sample_collection_date,
                    patient_gender,
                    patient_id,
                    pd.manifest_code,
                    l.facility_name as lab_name,
                    u_d.user_name as releaser_name,
                    u_d.phone_number as phone,
                    u_d.email as email,
                    DATE_FORMAT(pd.request_created_datetime,'%d-%b-%Y') as created_date
                FROM specimen_manifests as pd
                JOIN form_covid19 as vl ON vl.sample_package_id=pd.manifest_id
                LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                LEFT JOIN facility_details as l ON l.facility_id = COALESCE(vl.lab_id, pd.lab_id)
                LEFT JOIN user_details as u_d ON u_d.user_id=pd.added_by
                WHERE pd.manifest_id IN(" . $db->inIntList($id) . ")" . $printScope . "
                ORDER BY remote_sample_code ASC";
    $result = $testRequestsService->decryptManifestRows(
        $db->rawQuery($sQuery) ?: [],
        ['patient_id', 'patient_name', 'patient_surname'],
        ['patient_name', 'patient_surname']
    );


    $labname = $result[0]['lab_name'] ?? "";

    $arr = $general->getGlobalConfig();
    $bQuery = "SELECT * FROM specimen_manifests as pd WHERE manifest_id IN(" . $db->inIntList($id) . ")";
    $bResult = $db->rawQuery($bQuery);
    if (!$testRequestsService->mayPrintManifests($bResult ?: [], 'form_covid19')) {
        $bResult = [];
    }
    $showPatientName = $testRequestsService->showsPatientNamesOnManifest('covid19', $bResult[0] ?? null);
    if (!empty($bResult)) {

        $testRequestsService->recordManifestPrint($bResult);

        echo ContainerRegistry::get(ManifestSheet::class)->save(
            title: _translate('Covid-19 Sample Referral Manifest'),
            config: $arr,
            manifestCode: (string) $bResult[0]['manifest_code'],
            labName: $labname,
            columns: ManifestSheet::patientColumns($showPatientName),
            samples: ManifestSheet::patientSamples($result, $showPatientName),
            history: $bResult[0]['manifest_change_history'] ?? null,
            releaser: $arr['vl_form'] == SIERRA_LEONE ? ($result[0] ?? null) : null,
        );
    }
}
