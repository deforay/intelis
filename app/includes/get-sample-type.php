<?php

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\TestsService;

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

if ($_POST === []) {
    exit(0);
}

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

$db->whereEq('facility_id', (string) ($_POST['facilityId'] ?? ''));
$facilityDetails = $db->getOne('facility_details', ['facility_attributes']);
$facilityAttributes = json_decode((string) $facilityDetails['facility_attributes'], true);
// The test type names the table, so only a known test type may: the pages send
// vl, eid, covid19 or tb. Anything else lists no sample types.
$knownTestType = !empty($_POST['testType']) && is_string($_POST['testType'])
    && array_key_exists($_POST['testType'], TestsService::getTestTypes());
$sampleTypes = [];
if ($knownTestType) {
    $testType = $_POST['testType'];
    $table = 'r_' . $testType . '_sample_type';
    // The facility form saves the chosen sample types as a comma-separated
    // list. Only whole numbers are sample ids. A list with none of them lists
    // nothing, so a damaged list never widens to every sample type.
    $facilityList = (string) ($facilityAttributes['sampleType'][$testType] ?? '');
    $sampleIds = [];
    foreach (explode(',', $facilityList) as $sampleId) {
        $sampleId = trim($sampleId);
        if (ctype_digit($sampleId)) {
            $sampleIds[] = (int) $sampleId;
        }
    }
    if (trim($facilityList) === '' || $sampleIds !== []) {
        if ($sampleIds !== []) {
            $db->whereIn('sample_id', $sampleIds);
        }
        $db->whereEq('status', 'active');
        $sampleTypes = $db->get($table);
    }
}
?>
<?php if (!empty($sampleTypes)) { ?>
    <option value="">
        <?php echo _translate("-- Select --"); ?>
    </option>
    <?php foreach ($sampleTypes as $sample) { ?>
        <option value="<?= _escapeRequestValue($sample['sample_id']); ?>" <?php echo (!empty($_POST['sampleId']) && $_POST['sampleId'] == $sample['sample_id']) ? "selected='selected'" : ""; ?>><?php echo $sample['sample_name']; ?>
        </option>
    <?php } ?>
<?php } else { ?>
    <option value="">
        <?php echo _translate("-- Select --"); ?>
    </option>
    <?php
}
?>