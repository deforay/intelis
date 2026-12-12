<?php

// this file is included in /covid-19/interop/dhis2/covid-19-receive.php
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use App\Interop\Dhis2;
use JsonMachine\Items;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\Covid19Service;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;
use JsonMachine\JsonDecoder\ExtJsonDecoder;

$programStages = [
    'clinicalExaminationAndDiagnosis' => 'LpWNjNGvCO5',
    'labRequest' => 'iR8O4hSLHnu',
    'labReception' => 'QaAb8G10EKp',
    'labProcessingAndResults' => 'CTdzCeTbYay',
    'patientConditionAndManagement' => 'QHr9W5Gr1ao',
    'finalTestResult' => 'l4KoHCW02x7',
    'healthOutcome' => 'dZXkdh0kR3x',
    'specimenManagement' => 'FaXWNZei3np',
];


$attributesDataElementMapping = [
    'HAZ7VQ730yn' => 'external_sample_code',
    //dhis2 case id
    'yCWkkKtr6vd' => 'source_of_alert',
    'he05i8FUwu3' => 'patient_id',
    'sB1IHYu2xQT' => 'patient_name',
    'ENRjVGxVL6l' => 'patient_surname',
    'NI0QRzJvQ0k' => 'patient_dob',
    'Rv8WM2mTuS5' => 'patient_age',
    'oindugucx72' => 'patient_gender',
    'aMJNeET3i7B' => 'patient_occupation',
    'fctSQp5nAYl' => 'patient_phone_number',
    'qlYg7fundnJ' => 'patient_nationality'
];

$eventsDataElementMapping = [
    'Q98LhagGLFj' => 'sample_collection_date',
    'H3UJlHuglGv' => 'reason_for_covid19_test',
    'b4PEeF4OOwc' => 'covid19_test_platform',
    'P61FWjSAjjA' => 'sample_condition',
    'bujqZ6Dqn4m' => 'lab_id',
    'kL7PTi4lRSl' => 'specimen_type',
    'pxPdKaS9CqF' => 'sample_received_datetime',
    'Cl2I1H6Y3oj' => 'sample_tested_datetime',
    //'f5HxreMlOWP' => 'result',
    'ovY6E8BSdto' => 'result'
];


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var Covid19Service $covid19Service */
$covid19Service = ContainerRegistry::get(Covid19Service::class);

try {

    $db->beginTransaction();
    $vlsmSystemConfig = $general->getSystemConfig();

    $dhis2 = new Dhis2(DHIS2_URL, DHIS2_USER, DHIS2_PASSWORD);

    $receivedCounter = 0;
    $processedCounter = 0;


    // https://southsudanhis.org/covid19southsudan/api/trackedEntityInstances.json?programStartDate=2020-04-01&programEndDate=2021-04-02&ou=OV9zi20DDXP&ouMode=DESCENDANTS&program=uYjxkTbwRNf&fields=attributes[attribute,code,value],enrollments[*],orgUnit,trackedEntityInstance&paging=false

    $counter = 0;
    $data = [];
    $data[] = "lastUpdatedDuration=1d";
    $data[] = "ou=OV9zi20DDXP"; // South Sudan
    $data[] = "ouMode=DESCENDANTS";
    $data[] = "program=uYjxkTbwRNf";
    $data[] = "fields=attributes[attribute,code,value],enrollments[*],orgUnit,trackedEntityInstance";
    $data[] = "paging=false";
    $data[] = "skipPaging=true";

    $url = "/api/trackedEntityInstances.json";

    $jsonResponse = $dhis2->get($url, $data);
    $jsonResponse = (string) $jsonResponse->getBody();

    if ($jsonResponse === '' || $jsonResponse === '[]' || ($jsonResponse === '' || $jsonResponse === '0')) {
        die('No Response from API');
    }

    $options = [
        'pointer' => '/trackedEntityInstances',
        'decoder' => new ExtJsonDecoder(true)
    ];
    $trackedEntityInstances = Items::fromString($jsonResponse, $options);

    foreach ($trackedEntityInstances as $tracker) {

        $receivedCounter++;

        $formData = [];
        $screeningEventIds = [];
        $enrollmentDate = null;


        foreach ($tracker['enrollments'] as $enrollments) {

            $allProgramStages = array_column($enrollments['events'], 'programStage', 'event');

            $screeningEventIds = array_keys($allProgramStages, $programStages['labRequest']); // screening programStage

            if (count($screeningEventIds) == 0) {
                continue 2;
                // if no screening stage, skip this tracker entirely
            }

            $enrollmentDate = strstr((string) $enrollments['enrollmentDate'], 'T', true);

            $eventsData = [];
            foreach ($enrollments['events'] as $event) {

                if ($event['programStage'] != $programStages['labRequest']) {
                    continue;
                }

                foreach ($event['dataValues'] as $dV) {
                    if (empty($eventsDataElementMapping[$dV['dataElement']])) {
                        continue;
                    }
                    $eventsData["dhis2::" . $tracker['trackedEntityInstance'] . "::" . $event['event']][$eventsDataElementMapping[$dV['dataElement']]] = $dV['value'];
                }
            }
        }

        $attributesData = [];
        foreach ($tracker['attributes'] as $trackerAttr) {
            if (empty($attributesDataElementMapping[$trackerAttr['attribute']])) {
                continue;
            }
            $attributesData[$attributesDataElementMapping[$trackerAttr['attribute']]] = $trackerAttr['value'];
        }

        foreach ($eventsData as $uniqueID => $singleEventData) {


            $db->whereEq('unique_id', (string) $uniqueID);
            $c19Result = $db->getOne("form_covid19");

            if (!empty($c19Result)) {
                continue;
            }

            $formData = array_merge($singleEventData, $attributesData);
            $formData['source_of_request'] = 'dhis2';
            $formData['source_data_dump'] = json_encode($tracker);


            $facility = $tracker['orgUnit'];


            $formData['sample_collection_date'] = (empty($formData['sample_collection_date']) ? $enrollmentDate : $formData['sample_collection_date']);

            // Reason for Testing
            if (!empty($formData['reason_for_covid19_test'])) {
                $db->whereEq("test_reason_name", (string) $formData['reason_for_covid19_test']);
                $reason = $db->getOne("r_covid19_test_reasons");
                if (!empty($reason) && $reason) {
                    $formData['reason_for_covid19_test'] = $reason['test_reason_id'];
                } else {
                    $reasonData = ['test_reason_name' => $formData['reason_for_covid19_test'], 'test_reason_status' => 'active', 'updated_datetime' => DateUtility::getCurrentDateTime()];
                    $formData['reason_for_covid19_test'] = $db->insert("r_covid19_test_reasons", $reasonData);
                }
            }



            // No nationality in the event means no country, as before.
            $country = null;
            if (!empty($formData['patient_nationality'])) {
                $db->whereEq("iso3", (string) $formData['patient_nationality']);
                $country = $db->getOne("r_countries");
            }
            $formData['patient_nationality'] = $country['id'] ?? null;

            // Platform
            if (!empty($formData['covid19_test_platform'])) {
                $db->whereEq("machine_name", (string) $formData['covid19_test_platform']);
                $testPlatform = $db->getOne("instruments");
                $formData['covid19_test_platform'] = $testPlatform['instrument_id'] ?? null;
            } else {
                $formData['covid19_test_platform'] = null;
            }

            // Lab ID
            if (!empty($formData['lab_id'])) {
                $db->whereRaw('facility_name = ? OR other_id = ?', [$formData['lab_id'], $formData['lab_id']]);
                $lab = $db->getOne("facility_details");
                $formData['lab_id'] = $lab['facility_id'] ?? null;
            } else {
                $formData['lab_id'] = null;
            }


            // Facility ID
            $fac = null;
            if (!empty($facility)) {
                $db->whereEq("other_id", (string) $facility);
                $fac = $db->getOne("facility_details");
            }
            $formData['facility_id'] = $fac['facility_id'] ?? null;

            $prov = null;
            if (!empty($fac['facility_state'])) {
                $db->whereEq("geo_name", (string) $fac['facility_state']);
                $prov = $db->getOne("geographical_divisions");
            }

            $formData['province_id'] = empty($prov['geo_id']) ? 1 : $prov['geo_id'];


            //Specimen Type
            if (!empty($formData['specimen_type'])) {
                $db->whereEq("sample_name", (string) $formData['specimen_type']);
                $sampleType = $db->getOne("r_covid19_sample_type");

                if (!empty($sampleType) && $sampleType) {
                    $formData['specimen_type'] = $sampleType['sample_id'];
                } else {
                    $sampleTypeData = ['sample_name' => $formData['specimen_type'], 'status' => 'active', 'updated_datetime' => DateUtility::getCurrentDateTime()];
                    $formData['specimen_type'] = $db->insert("r_covid19_sample_type", $sampleTypeData);
                }
            }


            $status = RECEIVED_AT_TESTING_LAB;
            if ($general->isSTSInstance()) {
                $status = RECEIVED_AT_CLINIC;
            }

            $formData['result_status'] = $status;
            $formData['last_modified_datetime'] = DateUtility::getCurrentDateTime();


            $formData['patient_gender'] = (empty($formData['patient_gender']) ? null : strtolower((string) $formData['patient_gender']));
            if (!empty($formData['specimen_quality'])) {
                $formData['specimen_quality'] = strtolower((string) $formData['specimen_quality']);
            }


            // all the columns at this point will be in update columns list
            // the columns below this are only for inserting
            //$updateColumns = array_keys($formData);


            $sampleCodeParams = [];
            $sampleCodeParams['sampleCollectionDate'] = DateUtility::humanReadableDateFormat($formData['sample_collection_date'] ?? '');
            $sampleCodeParams['provinceId'] = $formData['province_id'];
            $sampleCodeParams['insertOperation'] = true;
            $sampleJson = $covid19Service->getSampleCode($sampleCodeParams);

            $sampleData = json_decode((string) $sampleJson, true);

            $formData['unique_id'] = $uniqueID;

            if ($general->isSTSInstance()) {
                $sampleCode = 'remote_sample_code';
                $sampleCodeKey = 'remote_sample_code_key';
                $sampleCodeFormat = 'remote_sample_code_format';
                $formData['remote_sample'] = 'yes';
            } else {
                $sampleCode = 'sample_code';
                $sampleCodeKey = 'sample_code_key';
                $sampleCodeFormat = 'sample_code_format';
                $formData['remote_sample'] = 'no';
            }

            $formData[$sampleCode] = $sampleData['sampleCode'];
            $formData[$sampleCodeFormat] = $sampleData['sampleCodeFormat'];
            $formData[$sampleCodeKey] = $sampleData['sampleCodeKey'];

            $formData['request_created_by'] = 1;
            $formData['request_created_datetime'] = DateUtility::getCurrentDateTime();

            $instanceResult = $db->rawQueryOne("SELECT vlsm_instance_id, instance_facility_name FROM s_vlsm_instance");

            $formData['vlsm_instance_id'] = $instanceResult['vlsm_instance_id'];
            $formData['vlsm_country_id'] = 1; // South Sudan

            $id = $db->insert("form_covid19", $formData);
            if ($id) {
                $processedCounter++;
            }
        }
    }

    $response = ['received' => $receivedCounter, 'processed' => $processedCounter];

    echo (json_encode($response));
    $db->commitTransaction();
} catch (Throwable $exception) {
    $db->rollbackTransaction();
    error_log("Error while generating receiving DHIS2 data : " . $exception->getMessage());
    throw $exception;
}
