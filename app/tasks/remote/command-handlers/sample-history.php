<?php

// Command handler: sample-history
//
// Reads what this lab holds for the samples the STS names: the record now and each
// earlier result that was replaced. Changes nothing. See SampleSnapshotService.
//
// Expected params:
//   - testType (required) one of: vl, eid, covid19, hepatitis, tb, cd4, generic-tests
//   - codes    (required) sample codes, the lab's or the STS's
//
// Returns an array that becomes the `result` field on the status row back at STS.

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SampleSnapshotService;

/** @var array $params */

$testType = (string) ($params['testType'] ?? '');
$codes = array_values(array_filter(
    is_array($params['codes'] ?? null) ? $params['codes'] : [],
    static fn(mixed $code): bool => is_string($code) && $code !== ''
));

if (!in_array($testType, ['vl', 'eid', 'covid19', 'hepatitis', 'tb', 'cd4', 'generic-tests'], true)) {
    return ['status' => 'failed', 'error' => 'Invalid testType: ' . $testType];
}
// Each sample may be named by both of its codes.
if ($codes === [] || count($codes) > SampleSnapshotService::MAX_SAMPLES * 2) {
    return ['status' => 'failed', 'error' => 'codes is required, for at most ' . SampleSnapshotService::MAX_SAMPLES . ' samples'];
}

$labId = (int) ContainerRegistry::get(CommonService::class)->getSystemConfig('sc_testing_lab_id');

return [
    'status' => 'completed',
    'samples' => ContainerRegistry::get(SampleSnapshotService::class)->snapshots($testType, $codes, $labId),
];
