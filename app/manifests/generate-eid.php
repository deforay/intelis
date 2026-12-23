<?php

use Psr\Http\Message\ServerRequestInterface;
use const COUNTRY\SIERRA_LEONE;
use const COUNTRY\DRC;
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

$arr = $general->getGlobalConfig();

// Sanitized values from $request object
/** @var ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());
$_GET = _sanitizeInput($request->getQueryParams());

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

    $sQuery = "SELECT remote_sample_code,pd.number_of_samples,fd.facility_name as clinic_name,fd.facility_district,vl.child_name,vl.child_surname,vl.is_encrypted,vl.child_dob,vl.child_age,vl.mother_name,sample_collection_date,child_gender,child_id,pd.manifest_code, l.facility_name as lab_name, u_d.user_name as releaser_name,
                u_d.phone_number as phone,u_d.email as email,DATE_FORMAT(pd.request_created_datetime,'%d-%b-%Y') as created_date
                from specimen_manifests as pd Join form_eid as vl ON vl.sample_package_id=pd.manifest_id
                LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                LEFT JOIN facility_details as l ON l.facility_id = COALESCE(vl.lab_id, pd.lab_id)
                LEFT JOIN user_details as u_d ON u_d.user_id=pd.added_by
                where pd.manifest_id IN(" . $db->inIntList($id) . ")" . $printScope . "
                ORDER BY remote_sample_code ASC";
    $result = $testRequestsService->decryptManifestRows(
        $db->rawQuery($sQuery) ?: [],
        ['child_id', 'child_name', 'child_surname', 'mother_name'],
        ['child_name', 'child_surname']
    );

    $labname = $result[0]['lab_name'] ?? "";
    $bQuery = "SELECT * from specimen_manifests as pd where manifest_id IN(" . $db->inIntList($id) . ")";
    $bResult = $db->query($bQuery);
    if (!$testRequestsService->mayPrintManifests($bResult ?: [], 'form_eid')) {
        $bResult = [];
    }
    $showPatientName = $testRequestsService->showsPatientNamesOnManifest('eid', $bResult[0] ?? null);

    if (!empty($bResult)) {

        $testRequestsService->recordManifestPrint($bResult);

        // The DRC sheet has no name columns
        $isDrc = $arr['vl_form'] == DRC;
        $showChildName = $showPatientName && !$isDrc;
        $samples = [];
        foreach ($result as $sample) {
            $samples[] = [
                (string) $sample['remote_sample_code'],
                [(string) $sample['clinic_name'], (string) $sample['facility_district']],
                ...($showChildName ? [(string) $sample['patient_fullname']] : []),
                (string) $sample['child_id'],
                ManifestSheet::date($sample['child_dob']),
                ManifestSheet::sex($sample['child_gender']),
                ...($isDrc ? [] : [(string) $sample['mother_name']]),
                ManifestSheet::date($sample['sample_collection_date'], true),
            ];
        }

        echo ContainerRegistry::get(ManifestSheet::class)->save(
            title: _translate('EID Sample Referral Manifest'),
            config: $arr,
            manifestCode: (string) $bResult[0]['manifest_code'],
            labName: $labname,
            columns: [
                [_translate('S. No.'), 4],
                [_translate('SAMPLE ID'), 12],
                [_translate('Health facility, District'), 13],
                ...($showChildName ? [[_translate('Child Name'), 10]] : []),
                [_translate('Child ID'), 10],
                [_translate('Date of Birth'), 8],
                [_translate('Child Sex'), 6],
                ...($isDrc ? [] : [[_translate('Mother Name'), 9]]),
                [_translate('Sample Collection Date'), 8],
                [_translate('Sample Barcode'), 20],
            ],
            samples: $samples,
            history: $bResult[0]['manifest_change_history'] ?? null,
            releaser: $arr['vl_form'] == SIERRA_LEONE ? ($result[0] ?? null) : null,
        );
    }
}
