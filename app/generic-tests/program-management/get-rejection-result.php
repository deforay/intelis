<?php

use App\Registries\AppRegistry;
use App\Services\DatabaseService;
use App\Utilities\DateUtility;
use App\Services\CommonService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

$tResult = [];
//$rjResult = [];
if (!empty($_POST['sampleCollectionDate'])) {
    $sWhere = [];
    [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
    //get value by rejection reason id
    $vlQuery = "SELECT count(*) as `total`,
                vl.reason_for_sample_rejection,
                sr.rejection_reason_name,
                sr.rejection_type,
                sr.rejection_reason_code,
                fd.facility_name,
                lab.facility_name as `labname`
                FROM form_generic as vl
                LEFT JOIN r_generic_sample_rejection_reasons as sr ON sr.rejection_reason_id=vl.reason_for_sample_rejection
                LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                LEFT JOIN facility_details as lab ON lab.facility_id=vl.lab_id";

    // Compared as a datetime rather than through DATE(): a function around the
    // column puts the index on it out of reach, so the filter read the whole
    // table to answer what the index already knew.
    $sWhere[] = SampleRejectionUtility::sqlPredicate('vl') . ' AND vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';

    if (isset($_POST['sampleType']) && trim((string) $_POST['sampleType']) !== '') {
        $sWhere[] = ' vl.specimen_type = ' . (int) $_POST['sampleType'];
    }
    if (isset($_POST['labName']) && trim((string) $_POST['labName']) !== '') {
        $sWhere[] = ' vl.lab_id = ' . (int) $_POST['labName'];
    }
    if (isset($_POST['clinicName']) && is_array($_POST['clinicName']) && $_POST['clinicName'] !== []) {
        $sWhere[] = " vl.facility_id IN (" . $db->inIntList($_POST['clinicName']) . ")";
    }
    if (!empty($_SESSION['facilityMap'])) {
        $sWhere[] = " vl.facility_id IN (" . $_SESSION['facilityMap'] . ")";
    }

    if ($labScope = $general->labScopeWhere('vl')) {
        $sWhere[] = $labScope;
    }

    // A cancelled sample was called off before testing, so it is not work
    // this report should count. Same rule the VL rejection report applies.
    $sWhere[] = SampleCountUtility::countableWhere('vl');
    if ($sWhere !== []) {
        $sWhere = implode(' AND ', $sWhere);
    }
    $vlQuery = $vlQuery . ' where ' . $sWhere . " group by vl.reason_for_sample_rejection,vl.lab_id,vl.facility_id";
    $_SESSION['genericTestsRejectedSamples'] = $vlQuery;

    // The session is saved. Letting it go keeps the user's other pages from waiting.
    session_write_close();
    $tableResult = $db->rawQuery($vlQuery);
    // A reason id is local to the install that minted it, so a lab's own reason
    // arrives here with no row behind it. Name it rather than leave the cell blank
    // -- the LEFT JOIN above is what stops the row being dropped altogether.
    foreach ($tableResult as $rejectionRowKey => $rejectionRow) {
        $tableResult[$rejectionRowKey]['rejection_reason_name'] =
            SampleRejectionUtility::reasonLabel($rejectionRow['rejection_reason_name'] ?? null);
    }

    foreach ($tableResult as $tableRow) {
        $tResult[$tableRow['rejection_reason_name']]['total'] += $tableRow['total'];
        $tResult[$tableRow['rejection_reason_name']]['category'] = $tableRow['rejection_type'];
    }
}

if (isset($tResult) && $tResult !== []) {
    ?>
    <div id="container" style="width: 100%; height: 500px; margin: 20px auto;"></div>
<?php }
if (isset($tableResult) && count($tableResult) > 0) { ?>
    <div class="pull-right">
        <button class="btn btn-success" type="button" onclick="exportInexcel()"><em
                class="fa-solid fa-cloud-arrow-down"></em>
            <?php echo _translate("Export to Excel"); ?>
        </button>
    </div>
<?php } ?>
<table aria-describedby="table" id="vlRequestDataTable" class="table table-bordered table-striped table-hover">
    <thead>
        <tr>
            <th>
                <?php echo _translate("Lab Name"); ?>
            </th>
            <th>
                <?php echo _translate("Facility Name"); ?>
            </th>
            <th>
                <?php echo _translate("Rejection Reason"); ?>
            </th>
            <th>
                <?php echo _translate("Reason Category"); ?>
            </th>
            <th>
                <?php echo _translate("No. of Samples"); ?>
            </th>
        </tr>
    </thead>
    <tbody>
        <?php if (isset($tableResult) && count($tableResult) > 0) {
            foreach ($tableResult as $tableRow) { ?>
                <tr data-lab="<?php echo base64_encode((string) $_POST['labName']); ?>"
                    data-facility="<?php echo base64_encode(implode(',', $_POST['clinicName'] ?? [])); ?>"
                    data-daterange="<?= htmlspecialchars((string) $_POST['sampleCollectionDate']); ?>" data-type="rejection">
                    <td>
                        <?php echo _escapeRequestValue($tableRow['labname']); ?>
                    </td>
                    <td>
                        <?php echo _escapeRequestValue($tableRow['facility_name']); ?>
                    </td>
                    <td>
                        <?php echo _escapeRequestValue($tableRow['rejection_reason_name']); ?>
                    </td>
                    <td>
                        <?php echo strtoupper((string) $tableRow['rejection_type']); ?>
                    </td>
                    <td>
                        <?php echo $tableRow['total']; ?>
                    </td>
                </tr>
            <?php }
        } ?>
    </tbody>
</table>
<script>
    $(function () {
        $("#vlRequestDataTable").DataTable();
    });
    $(document).ready(function () {
        $('#vlRequestDataTable tbody').on('click', 'tr', function () {
            let facilityId = $(this).attr('data-facility');
            let lab = $(this).attr('data-lab');
            let daterange = $(this).attr('data-daterange');
            let type = $(this).attr('data-type');
            let link = "/generic-tests/requests/view-requests.php?labId=" + lab + "&facilityId=" + facilityId + "&daterange=" + daterange + "&type=" + type;
            window.open(link);
        });
    });

    <?php
    if (isset($tResult) && $tResult !== []) { ?>
        $('#container').highcharts({
            chart: {
                plotBackgroundColor: null,
                plotBorderWidth: null,
                plotShadow: false,
                type: 'pie'
            },
            title: {
                text: "<?php echo _jsTranslate("Sample Rejection Reasons"); ?>"
            },
            credits: {
                enabled: false
            },
            tooltip: {
                pointFormat: '{point.number}: <strong>{point.y}</strong>'
            },
            plotOptions: {
                pie: {
                    allowPointSelect: true,
                    cursor: 'pointer',
                    dataLabels: {
                        enabled: true,
                        format: '<strong>{point.name}</strong>: {point.y}',
                        style: {
                            color: (Highcharts.theme && Highcharts.theme.contrastTextColor) || 'black'
                        }
                    }
                }
            },
            series: [{
                colorByPoint: true,
                point: {
                    events: {
                        click: function (e) {
                            e.preventDefault();
                        }
                    }
                },
                data: [
                    <?php
                    foreach ($tResult as $reasonName => $values) {
                        ?> {
                            name: '<?php echo _jsStringEscape($reasonName); ?>',
                            y: <?php echo ($values['total']); ?>,
                            number: '<?php echo _jsStringEscape(($values['category'])); ?>'
                        },
                        <?php
                    }
                    ?>
                ]
            }]
        });
    <?php }

    if (isset($rjResult) && count($rjResult) > 0) { ?>
        $('#rejectedType').highcharts({
            chart: {
                plotBackgroundColor: null,
                plotBorderWidth: null,
                plotShadow: false,
                type: 'pie'
            },
            title: {
                text: "<?php echo _jsTranslate("Sample Rejection by Categories"); ?>"
            },
            credits: {
                enabled: false
            },
            tooltip: {
                pointFormat: '{point.name}: <strong>{point.y}</strong>'
            },
            plotOptions: {
                pie: {
                    allowPointSelect: true,
                    cursor: 'pointer',
                    dataLabels: {
                        enabled: true,
                        format: '<strong>{point.name}</strong>: {point.y}',
                        style: {
                            color: (Highcharts.theme && Highcharts.theme.contrastTextColor) || 'black'
                        }
                    }
                }
            },
            series: [{
                colorByPoint: true,
                point: {
                    events: {
                        click: function (e) {
                            e.preventDefault();
                        }
                    }
                },
                data: [
                    <?php
                    foreach ($rjResult as $key => $total) {
                        ?> {
                            name: '<?php echo _jsStringEscape(($key)); ?>',
                            y: <?php echo ($total); ?>
                        },
                        <?php
                    }
                    ?>
                ]
            }]
        });
    <?php } ?>
</script>