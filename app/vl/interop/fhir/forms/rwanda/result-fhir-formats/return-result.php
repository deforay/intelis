<?php

// Included from ../send-rwanda.php inside its row loop. Returns the FHIR bundle
// as an array; the caller json_encode()s it, so values need no JSON escaping.
// Interpolated values are cast to string so a null still goes out as "".

return [
    'resourceType' => 'Bundle',
    'id' => 'LabResultBundle',
    'type' => 'transaction',
    'entry' => [
        [
            'fullUrl' => 'Task/LabOrderTaskUpdatedExample',
            'resource' => [
                'resourceType' => 'Task',
                'id' => 'LabOrderTaskUpdatedExample',
                'status' => 'completed',
                'intent' => 'order',
                'identifier' => [
                    [
                        'system' => 'OHRI_ENCOUNTER_UUID',
                        'value' => (string) $formAttributes['fhir']['OHRI_ENCOUNTER_UUID'],
                    ],
                    [
                        'system' => 'http://openhie.org/fhir/lab-integration/test-order-number', // NOSONAR: FHIR identifier, never fetched; https would break matching
                        'value' => (string) $row['external_sample_code'],
                    ],
                ],
                'requester' => [
                    'reference' => 'Organization/' . $fhirFacilityId,
                ],
                'owner' => [
                    'reference' => 'Organization/' . $fhirLabId,
                ],
                'lastModified' => (string) $lastModifiedDateTime,
                'basedOn' => [
                    [
                        'reference' => 'ServiceRequest/' . $formAttributes['fhir']['serviceRequest'],
                    ],
                ],
                'output' => [
                    [
                        'type' => [
                            'coding' => [
                                [
                                    'code' => 'result',
                                    'system' => 'http://openhie.org/fhir/lab-integration/task-output', // NOSONAR: FHIR identifier, never fetched; https would break matching
                                ],
                            ],
                        ],
                        'valueReference' => [
                            'reference' => 'DiagnosticReport/DiagnosticReportExample',
                        ],
                    ],
                ],
            ],
            'request' => [
                'method' => 'PUT',
                'url' => 'Task/' . $formAttributes['fhir']['task'],
            ],
        ],
        [
            'fullUrl' => 'DiagnosticReport/DiagnosticReportExample',
            'resource' => [
                'resourceType' => 'DiagnosticReport',
                'id' => 'DiagnosticReportExample',
                'status' => 'final',
                'code' => [
                    'coding' => [
                        [
                            'code' => '10351-5',
                            'system' => 'http://loinc.org', // NOSONAR: FHIR identifier, never fetched; https would break matching
                        ],
                    ],
                ],
                'performer' => [
                    [
                        'reference' => 'Practitioner/LabPractitionerExample',
                    ],
                ],
                'conclusion' => (string) $row['vl_result_category'],
                'result' => [
                    [
                        'reference' => 'Observation/ViralLoadSuppressionMostRecentTestResultExample',
                    ],
                ],
            ],
            'request' => [
                'method' => 'POST',
                'url' => 'Task/DiagnosticReportExample',
            ],
        ],
        [
            'fullUrl' => 'Practitioner/LabPractitionerExample',
            'resource' => [
                'resourceType' => 'Practitioner',
                'id' => 'LabPractitionerExample',
                'name' => [
                    [
                        'given' => [
                            (string) $testerFirstName,
                        ],
                        'family' => (string) $testerLastName,
                    ],
                ],
                'telecom' => [
                    [
                        'system' => 'phone',
                        'value' => (string) $testerPhoneNumber,
                    ],
                ],
            ],
            'request' => [
                'method' => 'POST',
                'url' => 'Task/LabPractitionerExample',
            ],
        ],
        [
            'fullUrl' => 'Specimen/LabSpecimenUpdatedExample',
            'resource' => [
                'resourceType' => 'Specimen',
                'id' => 'LabSpecimenUpdatedExample',
                'type' => [
                    'coding' => [
                        [
                            'code' => (string) $specimenCode,
                            'system' => 'http://openhie.org/fhir/lab-integration/specimen-type-code', // NOSONAR: FHIR identifier, never fetched; https would break matching
                        ],
                    ],
                ],
                'collection' => [
                    'collectedDateTime' => (string) $sampleCollectionDate,
                ],
                'processing' => [
                    [
                        'timeDateTime' => '2022-07-22',
                    ],
                ],
                'receivedTime' => '2022-07-22',
            ],
            'request' => [
                'method' => 'PUT',
                'url' => 'Specimen/' . $formAttributes['fhir']['specimen'],
            ],
        ],
        [
            'fullUrl' => 'Observation/ViralLoadSuppressionMostRecentTestResultExample',
            'resource' => [
                'resourceType' => 'Observation',
                'id' => 'ViralLoadSuppressionMostRecentTestResultExample',
                'meta' => [
                    'profile' => [
                        'http://example.org/StructureDefinition/hiv-viral-load-suppression-most-recent-test-result',
                    ],
                ],
                'code' => [
                    'coding' => [
                        [
                            'code' => 'VL-MOST-RECENT-TEST-RESULT',
                            'system' => 'http://example.org/CodeSystem/cs-hiv-obs-codes',
                            'display' => 'VL most recent test result',
                        ],
                    ],
                ],
                'status' => 'final',
                'subject' => [
                    'reference' => 'Patient/' . $formAttributes['fhir']['patient'],
                ],
                'effectiveDateTime' => date('Y-m-d'),
                'valueString' => (string) $row['result'],
                'interpretation' => [
                    [
                        'coding' => [
                            [
                                'code' => (string) $row['vl_result_category'],
                                'system' => 'http://example.org/CodeSystem/cs-vl-interpretation',
                            ],
                        ],
                    ],
                ],
            ],
            'request' => [
                'method' => 'POST',
                'url' => 'Observation/ViralLoadSuppressionMostRecentTestResultExample',
            ],
        ],
    ],
];
