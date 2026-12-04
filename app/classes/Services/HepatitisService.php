<?php

namespace App\Services;

use Override;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use App\Utilities\MiscUtility;
use COUNTRY;
use Throwable;
use SAMPLE_STATUS;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Exceptions\SystemException;
use App\Abstracts\AbstractTestService;

final class HepatitisService extends AbstractTestService
{
    public array $suppressedArray = [
        'hiv-1 not detected',
        'target not detected',
        'tnd',
        'not detected',
        'below detection limit',
        'below detection level',
        'bdl',
        'suppressed',
        '< 20',
        '<20',
        '< 40',
        '<40',
        '< 839',
        '<839',
        '-1.00',
        '< titer min',
        'negative',
        'negat'
    ];

    public string $testType = 'hepatitis';

    /**
     * Reads a stored HBV/HCV VL count as a number and reports it as 'Detected'
     * (above 20) or 'Not Detected'. Compared as text, "< 15" read as Detected
     * and "1,500" as Not Detected.
     *
     * Labs store the count with units and words around it, e.g. "582IU/mL",
     * "&lt;10 IU/ML", "HBV DETECTED 670 IU/mL (log 2.83)", "HCV NOT DETECTED".
     * Returns '' when the value cannot be read (or contradicts itself), so an
     * unreadable value is never reported as a result: a wrong Not Detected is
     * worse than a blank.
     */
    public function interpretVlCount(mixed $count): string
    {
        if (is_int($count) || is_float($count)) {
            return $count > 20 ? 'Detected' : 'Not Detected';
        }
        $value = html_entity_decode((string) $count, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = strtolower(trim($value));
        if (in_array($value, $this->suppressedArray, true)) {
            return 'Not Detected';
        }

        // Drop what surrounds the count: a log value, the unit, the virus name.
        // The log word is "log" or "log10"; "log10" counts as the word only
        // when a space or ( follows it, so "log10 3.5" is log 3.5, not 10.
        $log = null;
        $value = preg_replace_callback(
            '/\(?\s*log(?:10(?=[\s(])[\s(]*|(?!10(?![\d.]))\s*)(-?\d+(?:\.\d+)?)\s*\)?/',
            static function (array $m) use (&$log): string {
                $log = (float) $m[1];
                return ' ';
            },
            $value
        );
        $value = preg_replace('/(?:iu|ui)\s*\/\s*ml/', ' ', $value);
        $value = preg_replace('/\b(?:hbv|hcv)\b/', ' ', $value);
        $value = trim(preg_replace('/\s+/', ' ', $value));

        // The words "detected" / "not detected", before or after the count.
        $words = '';
        if (preg_match('/^(not detected|detected)\b\s*(.*)$/', $value, $match) === 1) {
            [, $words, $value] = $match;
        } elseif (preg_match('/^(.*?)\s*\b(not detected|detected)$/', $value, $match) === 1) {
            [, $value, $words] = $match;
        }

        if ($value === '') {
            return match (true) {
                $words === 'not detected' => 'Not Detected',
                $words === 'detected' => 'Detected',
                // Only a log value, e.g. "log10 3.5": the count is 10^3.5.
                $log !== null => 10 ** $log > 20 ? 'Detected' : 'Not Detected',
                default => '',
            };
        }

        // Optional < or >, then a number: thousands commas, decimal, exponent.
        $number = '(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?(?:[eE][+-]?\d+)?';
        if (preg_match('/^([<>])?\s*(' . $number . ')$/', $value, $match) !== 1) {
            return '';
        }
        $result = ($match[1] === '<' || (float) str_replace(',', '', $match[2]) <= 20)
            ? 'Not Detected'
            : 'Detected';

        // "Not detected" next to a count above 20, or "detected" next to a
        // count of 20 or less, contradicts itself.
        if (
            ($words === 'not detected' && $result === 'Detected')
            || ($words === 'detected' && $result === 'Not Detected')
        ) {
            return '';
        }
        return $result;
    }


    #[Override]
    public function getSampleCode($params)
    {
        if (empty($params['sampleCollectionDate'])) {
            throw new SystemException("Sample Collection Date is required to generate Sample ID", 400);
        } else {
            $globalConfig = $this->commonService->getGlobalConfig();
            $params['sampleCodeFormat'] = $globalConfig['hepatitis_sample_code'] ?? 'MMYY';
            $params['prefix'] ??= $globalConfig['hepatitis_sample_code_prefix'] ?? $this->shortCode;
            $params['postfix'] ??= $this->labPostfix($params);

            try {
                return $this->generateSampleCode($this->table, $params);
            } catch (Throwable $e) {
                LoggerUtility::logError('Unable to generate Sample ID : ' . $e->getMessage(), [
                    'exception' => $e,
                    'file' => $e->getFile(), // File where the error occurred
                    'line' => $e->getLine(), // Line number of the error
                    'stacktrace' => $e->getTraceAsString()
                ]);
                return json_encode([]);
            }
        }
    }

    public function getComorbidityByHepatitisId($formId, $allData = false)
    {

        if (empty($formId)) {
            return null;
        }

        $response = [];
        // Using this in sync requests/results
        if (is_array($formId)) {

            $results = $this->db->rawQuery("SELECT * FROM hepatitis_patient_comorbidities
                                                WHERE `hepatitis_id` IN (" . $this->db->inIntList($formId) . ")");
            if ($allData) {
                $response = $results;
            } else {
                foreach ($results as $row) {
                    $response[$row['hepatitis_id']][$row['comorbidity_id']] = $row['comorbidity_detected'];
                }
            }
        } else {

            $results = $this->db->rawQuery("SELECT * FROM hepatitis_patient_comorbidities
                                                WHERE `hepatitis_id` = " . (int) $formId);
            if ($allData) {
                $response = $results;
            } else {
                foreach ($results as $row) {
                    $response[$row['comorbidity_id']] = $row['comorbidity_detected'];
                }
            }
        }
        return $response;
    }

    public function getRiskFactorsByHepatitisId($formId, $allData = false)
    {

        if (empty($formId)) {
            return null;
        }

        $response = [];
        // Using this in sync requests/results
        if (is_array($formId)) {
            $results = $this->db->rawQuery("SELECT * FROM hepatitis_risk_factors
                                                WHERE `hepatitis_id` IN (" . $this->db->inIntList($formId) . ")");
            if ($allData) {
                $response = $results;
            } else {
                foreach ($results as $row) {
                    $response[$row['hepatitis_id']][$row['riskfactors_id']] = $row['riskfactors_detected'];
                }
            }
        } else {
            $results = $this->db->rawQuery("SELECT * FROM hepatitis_risk_factors
                                                WHERE `hepatitis_id` = " . (int) $formId);
            if ($allData) {
                $response = $results;
            } else {
                foreach ($results as $row) {
                    $response[$row['riskfactors_id']] = $row['riskfactors_detected'];
                }
            }
        }
        return $response;
    }

    public function getHepatitisResults(): array
    {
        $results = $this->db->rawQuery("SELECT result_id,result
                                            FROM r_hepatitis_results
                                            WHERE `status`='active' ORDER BY result_id DESC");
        $response = [];
        foreach ($results as $row) {
            $response[$row['result_id']] = $row['result'];
        }
        return $response;
    }

    public function getHepatitisSampleTypes(): array
    {
        $results = $this->db->rawQuery("SELECT * FROM r_hepatitis_sample_type
                                            WHERE status='active'");
        $response = [];
        foreach ($results as $row) {
            $response[$row['sample_id']] = $row['sample_name'];
        }
        return $response;
    }

    public function getHepatitisReasonsForTesting(): array
    {
        $results = $this->db->rawQuery("SELECT test_reason_id,test_reason_name
                                            FROM r_hepatitis_test_reasons
                                            WHERE `test_reason_status` LIKE 'active'");
        $response = [];
        foreach ($results as $row) {
            $response[$row['test_reason_id']] = $row['test_reason_name'];
        }
        return $response;
    }

    public function getHepatitisComorbidities(): array
    {
        $comorbidityData = [];
        $comorbidityQuery = "SELECT DISTINCT comorbidity_id, comorbidity_name
                                    FROM r_hepatitis_comorbidities
                                    WHERE comorbidity_status ='active'";
        $comorbidityResult = $this->db->rawQuery($comorbidityQuery);
        foreach ($comorbidityResult as $comorbidity) {
            $comorbidityData[$comorbidity['comorbidity_id']] = ($comorbidity['comorbidity_name']);
        }

        return $comorbidityData;
    }

    public function getHepatitisRiskFactors(): array
    {
        $riskFactorsData = [];
        $riskFactorsQuery = "SELECT DISTINCT riskfactor_id, riskfactor_name
                                FROM r_hepatitis_risk_factors
                                WHERE riskfactor_status ='active'";
        $riskFactorsResult = $this->db->rawQuery($riskFactorsQuery);
        foreach ($riskFactorsResult as $riskFactors) {
            $riskFactorsData[$riskFactors['riskfactor_id']] = ($riskFactors['riskfactor_name']);
        }

        return $riskFactorsData;
    }

    #[Override]
    public function insertSample($params, $returnSampleData = false)
    {
        $formId = (int) $this->commonService->getGlobalConfig('vl_form');

        try {

            // Start a new transaction (this starts a new transaction if not already started)
            // see the beginTransaction() function implementation to understand how this works
            $this->db->beginTransaction();

            $prefix = $params['prefix'] ?? null;
            $provinceId = $params['provinceId'] ?? null;
            $sampleCollectionDate = $params['sampleCollectionDate'] ?? null;

            // PNG FORM (formId = 5) CANNOT HAVE PROVINCE EMPTY
            // Sample Collection Date Cannot be Empty
            if (empty($sampleCollectionDate) || DateUtility::isDateValid($sampleCollectionDate) === false || ($formId == PNG && empty($provinceId))) {
                return 0;
            }

            $uniqueId = $params['uniqueId'] ?? MiscUtility::generateULID();
            // Session first: an interactive user's own role is authoritative. The API/sync
            // path (save-request.php) is token-authenticated with no session, so it falls
            // through to the per-sample accessType passed in $params.
            $accessType = $_SESSION['accessType'] ?? $params['accessType'] ?? null;

            // Insert into the Code Generation Queue
            $this->testRequestsService->addToSampleCodeQueue(
                $uniqueId,
                $this->testType,
                DateUtility::isoDateFormat($sampleCollectionDate, true),
                $params['provinceCode'] ?? null,
                $params['sampleCodeFormat'] ?? null,
                $params['prefix'] ?? $this->shortCode,
                $accessType,
                (int) ($params['labId'] ?? 0) ?: null
            );

            $id = 0;
            $tesRequestData = [
                'vlsm_country_id' => $formId,
                'sample_reordered' => $params['sampleReordered'] ?? 'no',
                'sample_collection_date' => DateUtility::isoDateFormat($sampleCollectionDate, true),
                'unique_id' => $uniqueId,
                'facility_id' => $params['facilityId'] ?? null,
                'lab_id' => $params['labId'] ?? null,
                'app_sample_code' => $params['appSampleCode'] ?? null,
                'vlsm_instance_id' => $_SESSION['instanceId'] ?? $this->commonService->getInstanceId() ?? null,
                'province_id' => _castVariable($provinceId, 'int'),
                'hepatitis_test_type' => $prefix,
                'request_created_by' => $_SESSION['userId'] ?? $params['userId'] ?? null,
                'form_attributes' => $params['formAttributes'] ?? "{}",
                'request_created_datetime' => DateUtility::getCurrentDateTime(),
                'last_modified_by' => $_SESSION['userId'] ?? $params['userId'] ?? null,
                'last_modified_datetime' => DateUtility::getCurrentDateTime()
            ];

            if ($this->commonService->isSTSInstance()) {
                $tesRequestData['remote_sample'] = 'yes';
                // Only collection-site samples stay at the clinic; every other role
                // (testing-lab, or an unset/legacy access_type) works the lab side.
                $tesRequestData['result_status'] = ($accessType === 'collection-site')
                    ? RECEIVED_AT_CLINIC
                    : RECEIVED_AT_TESTING_LAB;
            } else {
                $tesRequestData['remote_sample'] = 'no';
                $tesRequestData['result_status'] = RECEIVED_AT_TESTING_LAB;
            }

            $formAttributes = [
                'applicationVersion' => $this->commonService->getAppVersion(),
                'ip_address' => $this->commonService->getClientIpAddress()
            ];
            $tesRequestData['form_attributes'] = json_encode($formAttributes);
            $this->db->insert($this->table, $tesRequestData);
            $id = $this->db->getInsertId();
            if ($this->db->getLastErrno() > 0) {
                throw new SystemException($this->db->getLastErrno() . " | " .  $this->db->getLastError());
            }
            // Commit the transaction after the successful insert
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            // Rollback the current transaction to release locks and undo changes
            $this->db->rollbackTransaction();

            LoggerUtility::logError('Insert Hepatitis Sample : ' . $e->getMessage(), [
                'exception' => $e,
                'file' => $e->getFile(), // File where the error occurred
                'line' => $e->getLine(), // Line number of the error
                'stacktrace' => $e->getTraceAsString()
            ]);
            $id = 0;
        }
        if ($returnSampleData === true) {
            return [
                'id' => max($id, 0),
                'uniqueId' => $uniqueId
            ];
        } else {
            return max($id, 0);
        }
    }
}
