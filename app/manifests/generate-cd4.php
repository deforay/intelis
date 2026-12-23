<?php

use Psr\Http\Message\ServerRequestInterface;
use const COUNTRY\RWANDA;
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

if (!empty($id)) {

    /** @var TestRequestsService $testRequestsService */
    $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
    // A session acting as one lab prints only its own samples.
    $printScope = $testRequestsService->manifestPrintScope();

    $sQuery = "SELECT remote_sample_code,
                        pd.number_of_samples,
                        fd.facility_name as clinic_name,
                        fd.facility_district,
                        patient_first_name,
                        patient_middle_name,
                        patient_last_name,
                        vl.patient_dob,
                        vl.patient_age_in_years,
                        sample_name,
                        sample_collection_date,
                        patient_gender,
                        patient_art_no,vl.is_encrypted,pd.manifest_code,
                        l.facility_name as lab_name,
                        u_d.user_name as releaser_name,
                        u_d.phone_number as phone,
                        u_d.email as email,
                        DATE_FORMAT(pd.request_created_datetime,'%d-%b-%Y') as created_date
                FROM specimen_manifests as pd
                JOIN form_cd4 as vl ON vl.sample_package_id=pd.manifest_id
                LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                LEFT JOIN facility_details as l ON l.facility_id = COALESCE(vl.lab_id, pd.lab_id)
                LEFT JOIN r_cd4_sample_types as st ON st.sample_id=vl.specimen_type
                LEFT JOIN user_details as u_d ON u_d.user_id=pd.added_by
                WHERE pd.manifest_id IN(" . $db->inIntList($id) . ")" . $printScope . "
                ORDER BY remote_sample_code ASC";

    $result = $testRequestsService->decryptManifestRows(
        $db->query($sQuery) ?: [],
        ['patient_art_no', 'patient_first_name', 'patient_middle_name', 'patient_last_name']
    );

    $labname = $result[0]['lab_name'] ?? "";

    $globalConfig = $general->getGlobalConfig();

    // Every manifest in the print is checked, not only the first: $id may list several.
    $manifestRows = $db->rawQuery(
        "SELECT * FROM specimen_manifests WHERE manifest_id IN(" . $db->inIntList($id) . ")"
    ) ?: [];
    $bResult = $manifestRows[0] ?? [];
    if (!empty($bResult) && !$testRequestsService->mayPrintManifests($manifestRows, 'form_cd4')) {
        $bResult = [];
        $manifestRows = [];
    }
    $showPatientName = $testRequestsService->showsPatientNamesOnManifest('cd4', $bResult ?: null);

    if (!empty($bResult)) {

        $testRequestsService->recordManifestPrint($manifestRows);

        $samples = [];
        foreach ($result as $sample) {
            $patientName = $showPatientName ? trim(implode(' ', array_filter([
                $sample['patient_first_name'], $sample['patient_middle_name'], $sample['patient_last_name'],
            ]))) : '';
            $samples[] = [
                (string) $sample['remote_sample_code'],
                [(string) $sample['clinic_name'], (string) $sample['facility_district']],
                [$patientName, (string) $sample['patient_art_no']],
                (string) $sample['patient_age_in_years'],
                ManifestSheet::date($sample['patient_dob']),
                ManifestSheet::sex($sample['patient_gender']),
                ucwords((string) $sample['sample_name']),
                ManifestSheet::date($sample['sample_collection_date']),
            ];
        }

        echo ContainerRegistry::get(ManifestSheet::class)->save(
            title: _translate('CLUSTERS OF DIFFERENTIATION 4 Sample Referral Manifest'),
            config: $globalConfig,
            manifestCode: (string) $bResult['manifest_code'],
            labName: $labname,
            columns: [
                [_translate('S. No.'), 4],
                [_translate('SAMPLE ID'), 12],
                [_translate('HEALTH FACILITY, DISTRICT'), 15],
                [_translate('PATIENT'), 13],
                [_translate('AGE'), 4],
                [_translate('DATE OF BIRTH'), 8],
                [_translate('SEX'), 7],
                [_translate('SPECIMEN TYPE'), 8],
                [_translate('COLLECTION DATE'), 9],
                [_translate('SAMPLE BARCODE'), 20],
            ],
            samples: $samples,
            history: $bResult['manifest_change_history'] ?? null,
            releaser: $globalConfig['vl_form'] == RWANDA ? ($result[0] ?? null) : null,
        );
    }
}
