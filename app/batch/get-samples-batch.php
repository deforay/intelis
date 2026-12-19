<?php


use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());


/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

if (empty($_POST['type'])) {
    echo "";
    exit;
}

$sortBy = $_POST['sortBy'] ?? 'sampleCode';


$sortType = match ($_POST['sortType']) {
    'd', 'desc' => 'desc',
    default => 'asc',
};

$orderBy = match ($sortBy) {
    'lastModified' => 'last_modified_datetime',
    'requestCreated' => 'request_created_datetime',
    'labAssignedCode' => 'lab_assigned_code',
    default => 'sample_code',
};

$orderBy = "$orderBy $sortType";

$table = TestsService::getTestTableName($_POST['type']);
$primaryKeyColumn = TestsService::getPrimaryColumn($_POST['type']);
$sampleTypeColumn = TestsService::getSpecimenTypeColumn($_POST['type']);
$patientIdColumn = TestsService::getPatientIdColumn($_POST['type']);
$resultColumn = 'result';
$testType = $_POST['type'];


if ($_POST['type'] == 'cd4') {
    $resultColumn = 'cd4_result';
}

// A TB sample whose pool was not negative is back in the list to be tested on its own.
$poolColumn = $testType === 'tb' ? ' vl.pool_result,' : '';
$retestLabel = ' - ' . _translate('Pool not negative: test individually');

$query = "(SELECT vl.sample_code,
                    vl.$primaryKeyColumn,
                    vl.$patientIdColumn,
                    vl.facility_id,
                    vl.result_status,
                    vl.sample_batch_id,
                    vl.lab_assigned_code,$poolColumn
                    f.facility_name,
                    f.facility_code
                    FROM $table as vl
                    INNER JOIN facility_details as f ON vl.facility_id=f.facility_id ";

$where[] = "((COALESCE(vl.is_sample_rejected, '') = '' OR vl.is_sample_rejected = 'no')
                AND (COALESCE(vl.reason_for_sample_rejection, '') = '' OR vl.reason_for_sample_rejection = 0)
                AND COALESCE(vl.$resultColumn, '') = ''
                AND (vl.sample_code IS NOT NULL AND vl.sample_code != '')
                AND vl.result_status IN (" . SAMPLE_STATUS\REORDERED_FOR_TESTING . ", " . SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB . "))";


if (isset($_POST['batchId'])) {
    $where[] = " (sample_batch_id = " . (int) $_POST['batchId'] . " OR sample_batch_id IS NULL OR sample_batch_id = 0)";
} else {
    $where[] = " (sample_batch_id IS NULL OR sample_batch_id = 0)";
}

if (!empty($_POST['facilityId']) && is_array($_POST['facilityId'])) {
    $where[] = $swhere[] = " vl.facility_id IN (" . $db->inIntList($_POST['facilityId']) . ")";
}

// Facility isolation: a mapped STS user only sees their own facilities' samples
// in the batch picker (both the main list and the UNION'd already-batched set).
// No-op on LIS and for unmapped (all-access) users.
if ($general->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
    $where[] = $swhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
}

// Lab axis: a single-lab user (LIS / cloud-LIS) only batches their own lab's
// samples (plus not-yet-assigned ones). Additive to the facilityMap filter and
// applied to both the main list and the UNION'd already-batched set; a no-op for
// collection-site STS users and sessions without a resolved lab id.
if ($labScope = $general->labScopeWhere('vl')) {
    $where[] = $swhere[] = $labScope;
}

if (!empty($_POST['sName'])) {
    $swhere[] = $where[] = " vl.$sampleTypeColumn='" . $db->escape((string) $_POST['sName']) . "'";
}

if (!empty($_POST['testType'])) {
    $swhere[] = $where[] = " vl.test_type = '" . $db->escape((string) $_POST['testType']) . "'";
}

if (!empty($_POST['sampleCollectionDate'])) {
    [$startDate, $endDate] = DateUtility::convertDateRange($_POST['sampleCollectionDate'] ?? '', includeTime: true);
    $swhere[] = $where[] = " sample_collection_date BETWEEN '$startDate' AND '$endDate' ";
}

if (!empty($_POST['sampleReceivedAtLab']) && trim((string) $_POST['sampleReceivedAtLab']) !== '') {
    [$sampleReceivedStartDate, $sampleReceivedEndDate] = DateUtility::convertDateRange($_POST['sampleReceivedAtLab'] ?? '', includeTime: true);
    $swhere[] = $where[] = " sample_received_at_lab_datetime BETWEEN '$sampleReceivedStartDate' AND '$sampleReceivedEndDate' ";
}

if (!empty($_POST['lastModifiedDateTime']) && trim((string) $_POST['lastModifiedDateTime']) !== '') {
    [$lastModifiedStartDate, $lastModifiedEndDate] = DateUtility::convertDateRange($_POST['lastModifiedDateTime'] ?? '', includeTime: true);
    $swhere[] = $where[] = " last_modified_datetime BETWEEN '$lastModifiedStartDate' AND '$lastModifiedEndDate' ";
}

if (!empty($_POST['fundingSource']) && trim((string) $_POST['fundingSource']) !== '') {
    $swhere[] = $where[] = ' funding_source = "' . $db->escape((string) $_POST['fundingSource']) . '"';
}

if (!empty($_POST['userId']) && trim((string) $_POST['userId']) !== '') {
    $swhere[] = $where[] = ' (vl.request_created_by = "' . $db->escape((string) $_POST['userId']) . '" OR vl.last_modified_by = "' . $db->escape((string) $_POST['userId']) . '") ';
}

if (!empty($where)) {
    $query = $query . ' WHERE ' . implode(" AND ", $where) . " ORDER BY vl." . $orderBy;
}
$query .= ")";

if (isset($_POST['batchId'])) {
    $squery = " UNION
        (SELECT
        vl.sample_code,
        vl.$primaryKeyColumn,
        vl.$patientIdColumn,
        vl.facility_id,
        vl.result_status,
        vl.sample_batch_id,
        vl.lab_assigned_code,$poolColumn
        f.facility_name,
        f.facility_code
        FROM $table as vl
        INNER JOIN facility_details as f ON vl.facility_id=f.facility_id ";

    $swhere[] = "((vl.sample_batch_id IS NULL OR vl.sample_batch_id = 0)
            AND (COALESCE(vl.is_sample_rejected, '') = '' OR vl.is_sample_rejected = 'no')
            AND (COALESCE(vl.reason_for_sample_rejection, '') = '' OR vl.reason_for_sample_rejection = 0)
            AND COALESCE(vl.$resultColumn, '') = ''
            AND (vl.sample_code IS NOT NULL AND vl.sample_code != '')
            AND vl.result_status IN (" . SAMPLE_STATUS\REORDERED_FOR_TESTING . ", " . SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB . "))";

    if (!empty($swhere)) {
        $squery = $squery . ' WHERE ' . implode(" AND ", array_map(fn($condition) => "($condition)", $swhere));
    }
    $query .= "$squery ORDER BY vl.$orderBy)";
}

$result = $db->rawQuery($query);
if (isset($_POST['batchId'])) {

    foreach ($result as $sample) {
        $labCode = "";
        if ($sample['lab_assigned_code'] != "") {
            $labCode = ' - ' . _sanitizeOutput($sample['lab_assigned_code']);
        }
        if (($sample['pool_result'] ?? '') === 'retest') {
            $labCode .= $retestLabel;
        }
        if (!isset($_POST['batchId']) || $_POST['batchId'] != $sample['sample_batch_id']) { ?>
            <option value="<?php echo _sanitizeOutput($sample[$primaryKeyColumn]); ?>">
                <?= $sample['sample_code'] . " - " . $sample[$patientIdColumn] . " - " . $sample['facility_name'] . $labCode; ?>
            </option>
        <?php }
    }
} else { ?>
    <div class="col-md-5" id="sampleDetails">
        <select name="unbatchedSamples[]" id="search" class="form-control" size="8" multiple="multiple">
            <?php foreach ($result as $sample) {
                $labCode = "";
                if ($sample['lab_assigned_code'] != "") {
                    $labCode = ' - ' . _sanitizeOutput($sample['lab_assigned_code']);
                }
                if (($sample['pool_result'] ?? '') === 'retest') {
                    $labCode .= $retestLabel;
                }
                if (!isset($_POST['batchId']) || $_POST['batchId'] != $sample['sample_batch_id']) { ?>
                    <option value="<?php echo _sanitizeOutput($sample[$primaryKeyColumn]); ?>" <?php echo (isset($_POST['batchId']) && $_POST['batchId'] == $sample['sample_batch_id']) ? "selected='selected'" : ""; ?>>
                        <?php echo $sample['sample_code'] . " - " . $sample[$patientIdColumn] . " - " . ($sample['facility_name']) . $labCode; ?>
                    </option>
                <?php }
            } ?>
        </select>
        <div class="sampleCounterDiv"><?= _translate("Number of unselected samples"); ?> : <span
                id="unselectedCount"></span></div>
    </div>

    <div class="col-md-2">
        <button type="button" id="search_undo" class="btn btn-block"><em class="fa-solid fa-rotate-left"></em>
            <?= _translate("Undo"); ?></button>
        <button type="button" id="search_rightAll" class="btn btn-block"><em class="fa-solid fa-forward"></em></button>
        <button type="button" id="search_rightSelected" class="btn btn-block"><em
                class="fa-sharp fa-solid fa-chevron-right"></em></button>
        <button type="button" id="search_leftSelected" class="btn btn-block"><em
                class="fa-sharp fa-solid fa-chevron-left"></em></button>
        <button type="button" id="search_leftAll" class="btn btn-block"><em class="fa-solid fa-backward"></em></button>
        <button type="button" id="search_redo" class="btn btn-block"><em class="fa-solid fa-rotate-right"></em>
            <?= _translate("Redo"); ?></button>
    </div>

    <div class="col-md-5">
        <select name="to[]" id="search_to" class="form-control" size="8" multiple="multiple">
            <?php foreach ($result as $sample) {
                $labCode = "";
                if ($sample['lab_assigned_code'] != "") {
                    $labCode = ' - ' . _sanitizeOutput($sample['lab_assigned_code']);
                }
                if (($sample['pool_result'] ?? '') === 'retest') {
                    $labCode .= $retestLabel;
                }
                if (isset($_POST['batchId']) && $_POST['batchId'] == $sample['sample_batch_id']) { ?>
                    <option value="<?php echo _sanitizeOutput($sample[$primaryKeyColumn]); ?>">
                        <?= $sample['sample_code'] . " - " . $sample[$patientIdColumn] . " - " . $sample['facility_name'] . '-----' . $labCode; ?>
                    </option>
                <?php }
            } ?>
        </select>
        <div class="sampleCounterDiv"><?= _translate("Number of selected samples"); ?> : <span id="selectedCount"></span>
        </div>
    </div>
<?php } ?>

<script>
    $(document).ready(function () {

        $('#search').deforayDualBox({
            search: {
                left: '<input type="text" name="q" class="form-control" placeholder="<?php echo _jsTranslate("Search"); ?>..." />',
                right: '<input type="text" name="q" class="form-control" placeholder="<?php echo _jsTranslate("Search"); ?>..." />'
            },
            fireSearch: function (value) {
                return value.length > 2;
            },
            autoSelectNext: true,
            keepRenderingSort: true
        });

        $('#search').on('dualbox:updateCounts', function (e, $left, $right) {
            updateCounts($left, $right);
        });
    });

    function updateCounts($left, $right) {
        let selectedCount = $right.find('option').length;
        $("#unselectedCount").html($left.find('option').length);
        $("#selectedCount").html(selectedCount);

        if (selectedCount > 0) {
            $('.selectSamples').hide();
        } else {
            $('.selectSamples').show();
        }

        let alertText = selectedCount > 0 ?
            "<?php echo _jsTranslate('Number of samples selected out of maximum number of samples allowed for the selected platform'); ?> : " +
            selectedCount + '/' + noOfSamples :
            "<?php echo _jsTranslate('Maximum number of samples allowed for the selected platform'); ?> : " + noOfSamples;

        $('#alertText').html(alertText);
    }
</script>