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

$id = base64_decode((string) $_POST['id']);
if (isset($_POST['frmSrc']) && trim((string) $_POST['frmSrc']) === 'pk2') {
    $id = $_POST['ids'];
}
if (trim((string) $id) !== '') {

    /** @var TestRequestsService $testRequestsService */
    $testRequestsService = ContainerRegistry::get(TestRequestsService::class);
    // A session acting as one lab prints only its own samples.
    $printScope = $testRequestsService->manifestPrintScope(referral: true);

    $sQuery = "SELECT vl.sample_id, rtt.test_standard_name as test_name, COALESCE(NULLIF(vl.remote_sample_code, ''), vl.sample_code) as remote_sample_code, " . CollectionArea::facilityName('vl', 'fd') . " as clinic_name, " . CollectionArea::district('vl', 'fd') . " as facility_district,
                vl.patient_first_name, vl.patient_last_name, vl.is_encrypted,
                patient_dob, patient_age_in_years, sample_collection_date, patient_gender, patient_id, 
                pd.manifest_code, l.facility_name as lab_name 
                FROM specimen_manifests as pd 
                JOIN form_generic as vl ON vl.referral_manifest_code = pd.manifest_code 
                LEFT JOIN r_test_types as rtt ON vl.test_type = rtt.test_type_id 
                LEFT JOIN facility_details as fd ON fd.facility_id = vl.facility_id 
                LEFT JOIN facility_details as l ON l.facility_id = COALESCE(vl.referred_to_lab_id, pd.lab_id, vl.lab_id)
                WHERE pd.manifest_code = ?" . $printScope . "
                ORDER BY remote_sample_code ASC";
    $result = $testRequestsService->decryptManifestRows(
        $db->rawQuery($sQuery, [$id]) ?: [],
        ['patient_id', 'patient_first_name', 'patient_last_name'],
        ['patient_first_name', 'patient_last_name']
    );
    $labname = $result[0]['lab_name'] ?? "";

    $bQuery = "SELECT * FROM specimen_manifests as pd WHERE manifest_code = ?";

    $bResult = $db->rawQuery($bQuery, [$id]);
    if (!$testRequestsService->mayPrintManifests($bResult ?: [], 'form_generic', referral: true)) {
        $bResult = [];
    }
    $showPatientName = $testRequestsService->showsPatientNamesOnManifest('generic-tests', $bResult[0] ?? null);
    if (!empty($bResult)) {

        $testRequestsService->recordManifestPrint($bResult);

        // Tests done on this sample so far. Custom (generic) tests allow multiple
        // tests per sample, so a sample can have several rows in generic_test_results.
        $sampleTests = [];
        foreach ($result as $sample) {
            $sampleTestQuery = "SELECT tt.test_name, tt.sub_test_name, tt.result, tt.result_unit,
                                tt.final_result_unit, tt.final_result_interpretation,
                                tt.sample_tested_datetime, l.facility_name as testing_lab
                            FROM generic_test_results as tt
                            LEFT JOIN facility_details as l ON l.facility_id = COALESCE(tt.lab_id, tt.facility_id)
                            WHERE tt.generic_id = ?
                            ORDER BY tt.sample_tested_datetime ASC, tt.test_id ASC";
            $rows = $db->rawQuery($sampleTestQuery, [$sample['sample_id']]);
            if (!empty($rows)) {
                $sampleTests[$sample['sample_id']] = $rows;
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
            foreach ($sampleTests[$sample['sample_id']] ?? [] as $test) {
                $name = (string) ($test['test_name'] ?? '');
                if (!empty($test['sub_test_name'])) {
                    $name = trim($name . ' (' . $test['sub_test_name'] . ')');
                }
                $testResult = (string) ($test['result'] ?? '');
                $unit = ($test['result_unit'] ?? '') ?: ($test['final_result_unit'] ?? '');
                if ($testResult !== '' && $unit !== '') {
                    $testResult .= ' ' . $unit;
                }
                if (!empty($test['final_result_interpretation'])) {
                    $testResult = trim($testResult . ' (' . $test['final_result_interpretation'] . ')');
                }
                $testsDone[$index][] = [
                    $name !== '' ? $name : _translate('Test'),
                    [
                        [_translate('Lab'), $test['testing_lab']],
                        [_translate('Result'), $testResult],
                        [_translate('Tested'), ManifestSheet::date($test['sample_tested_datetime'])],
                    ],
                ];
            }
        }

        echo ContainerRegistry::get(ManifestSheet::class)->save(
            title: sprintf(_translate('%s Sample Referral Manifest'), $result[0]['test_name'] ?? ''),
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
