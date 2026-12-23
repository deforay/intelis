<?php

use Psr\Http\Message\ServerRequestInterface;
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

$id = base64_decode((string) $_POST['id']);
if (isset($_POST['frmSrc']) && trim((string) $_POST['frmSrc']) === 'pk2') {
    $id = $_POST['ids'];
}
if (trim((string) $id) !== '') {

    /** @var TestRequestsService $testRequestsService */
    $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
    // A session acting as one lab prints only its own samples.
    $printScope = $testRequestsService->manifestPrintScope(referral: true);

    $sQuery = "SELECT vl.tb_id, COALESCE(NULLIF(vl.remote_sample_code, ''), vl.sample_code) as remote_sample_code, fd.facility_name as clinic_name, fd.facility_district,
                vl.patient_name, vl.patient_surname, vl.is_encrypted,
                patient_dob, patient_age, sample_collection_date, patient_gender, patient_id, 
                pd.manifest_code, l.facility_name as lab_name 
                FROM specimen_manifests as pd 
                JOIN form_tb as vl ON vl.referral_manifest_code = pd.manifest_code 
                LEFT JOIN facility_details as fd ON fd.facility_id = vl.facility_id 
                LEFT JOIN facility_details as l ON l.facility_id = COALESCE(vl.referred_to_lab_id, pd.lab_id, vl.lab_id)
                WHERE pd.manifest_code = ?" . $printScope . "
                ORDER BY remote_sample_code ASC";
    $result = $testRequestsService->decryptManifestRows(
        $db->rawQuery($sQuery, [$id]) ?: [],
        ['patient_id', 'patient_name', 'patient_surname'],
        ['patient_name', 'patient_surname']
    );

    $labname = $result[0]['lab_name'] ?? "";

    $bQuery = "SELECT * FROM specimen_manifests as pd WHERE manifest_code = ?";

    $bResult = $db->rawQuery($bQuery, [$id]);
    if (!$testRequestsService->mayPrintManifests($bResult ?: [], 'form_tb', referral: true)) {
        $bResult = [];
    }
    $showPatientName = $testRequestsService->showsPatientNamesOnManifest('tb', $bResult[0] ?? null);
    if (!empty($bResult)) {

        $testRequestsService->recordManifestPrint($bResult);

        // Tests done on this sample so far. TB allows multiple tests per sample,
        // so a sample can have several rows in tb_tests.
        $sampleTests = [];
        foreach ($result as $sample) {
            $sampleTestQuery = "SELECT ss.sample_name, l.facility_name as testing_lab,
                                tt.test_type, tt.test_result, tt.sample_tested_datetime, tt.comments
                            FROM tb_tests as tt
                            LEFT JOIN facility_details as l ON l.facility_id = tt.lab_id
                            LEFT JOIN r_tb_sample_type as ss ON ss.sample_id = tt.specimen_type
                            WHERE tt.tb_id = ?
                            ORDER BY tt.sample_tested_datetime ASC, tt.tb_test_id ASC";
            $rows = $db->rawQuery($sampleTestQuery, [$sample['tb_id']]);
            if (!empty($rows)) {
                $sampleTests[$sample['tb_id']] = $rows;
            }
        }
        $samples = [];
        $testsDone = [];
        foreach ($result as $index => $sample) {
            $samples[] = [
                (string) $sample['remote_sample_code'],
                [ucwords((string) $sample['clinic_name']), (string) $sample['facility_district']],
                [$showPatientName ? (string) $sample['patient_fullname'] : '', (string) $sample['patient_id']],
                [ManifestSheet::date($sample['patient_dob']), ManifestSheet::sex($sample['patient_gender'])],
                ManifestSheet::date($sample['sample_collection_date'], true),
            ];
            foreach ($sampleTests[$sample['tb_id']] ?? [] as $test) {
                $testsDone[$index][] = [
                    (string) (($test['test_type'] ?? '') ?: _translate('Test')),
                    [
                        [_translate('Sample Type'), $test['sample_name']],
                        [_translate('Lab'), $test['testing_lab']],
                        [_translate('Result'), $test['test_result']],
                        [_translate('Tested'), ManifestSheet::date($test['sample_tested_datetime'])],
                        ...(empty($test['comments']) ? [] : [[_translate('Comments'), $test['comments']]]),
                    ],
                ];
            }
        }

        echo ContainerRegistry::get(ManifestSheet::class)->save(
            title: _translate('TB Sample Referral Manifest'),
            config: $general->getGlobalConfig(),
            manifestCode: (string) $bResult[0]['manifest_code'],
            labName: (string) $labname,
            columns: [
                [_translate('S. No.'), 4],
                [_translate('Sample ID'), 14],
                [_translate('Health facility, District'), 19],
                [$showPatientName ? _translate('Patient Name, ID') : _translate('Patient ID'), 17],
                [_translate('DOB, Sex'), 12],
                [_translate('Sample Collection Date'), 14],
                [_translate('Sample Barcode'), 20],
            ],
            samples: $samples,
            testsDone: $testsDone,
            history: $bResult[0]['manifest_change_history'] ?? null,
        );
    }
}
