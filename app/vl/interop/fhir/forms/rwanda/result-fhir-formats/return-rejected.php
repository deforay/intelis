<?php

// Included from ../send-rwanda.php inside its row loop. Returns the FHIR bundle
// as an array; the caller json_encode()s it, so values need no JSON escaping.
// Interpolated values are cast to string so a null still goes out as "".

return [
    'resourceType' => 'Bundle',
    'id' => 'LabResultRejectedBundle',
    'type' => 'transaction',
    'entry' => [
        [
            'fullUrl' => 'Task/LabOrderTaskRejectedExample',
            'resource' => [
                'resourceType' => 'Task',
                'id' => 'LabOrderTaskRejectedExample',
                'status' => 'rejected',
                'statusReason' => [
                    'coding' => [
                        [
                            'code' => (string) $rejectionReasonCode,
                            'system' => 'http://openhie.org/fhir/lab-integration/status-reason', // NOSONAR: FHIR identifier, never fetched; https would break matching
                            'display' => trim((string) $rejectionReason),
                        ],
                    ],
                ],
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
            ],
            'request' => [
                'method' => 'PUT',
                'url' => 'Task/' . $formAttributes['fhir']['task'],
            ],
        ],
    ],
];
