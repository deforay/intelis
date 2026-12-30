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

//get value by rejection reason id
$vlQuery = "select count(*) as `total`, vl.reason_for_sample_rejection,sr.rejection_reason_name,sr.rejection_type,sr.rejection_reason_code,fd.facility_name, lab.facility_name as `labname`, r_c_a.recommended_corrective_action_name
                FROM form_tb as vl
                LEFT JOIN r_tb_sample_rejection_reasons as sr ON sr.rejection_reason_id=vl.reason_for_sample_rejection
                LEFT JOIN r_tb_sample_type as s ON s.sample_id=vl.specimen_type
                LEFT JOIN r_recommended_corrective_actions as r_c_a ON r_c_a.recommended_corrective_action_id=vl.recommended_corrective_action
                LEFT JOIN facility_details as fd ON fd.facility_id=vl.facility_id
                LEFT JOIN facility_details as lab ON lab.facility_id=vl.lab_id";
$sWhere[] = SampleRejectionUtility::sqlPredicate('vl');
if (!empty($_POST['sampleCollectionDate'])) {
    // NOT $sWhere = [] -- that reset used to drop the rejected-samples filter set
    // above it, so supplying a date range (the normal way this report is run) made
    // it count every TB sample in the range instead of the rejected ones.
    [$start_date, $end_date] = DateUtility::dayRange($_POST['sampleCollectionDate'] ?? '');
    // Compared as a datetime rather than through DATE(): a function around the
    // column puts the index on it out of reach, so the filter read the whole
    // table to answer what the index already knew.
    $sWhere[] = ' vl.sample_collection_date BETWEEN "' . $start_date . '" AND "' . $end_date . '"';
}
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
$sWhere = empty($sWhere) ? "" : " where " . implode(' AND ', $sWhere);

$vlQuery = $vlQuery . $sWhere . " group by vl.reason_for_sample_rejection,vl.lab_id,vl.facility_id";
//vl.vlsm_country_id = "' . $formId . '" AND
$_SESSION['tbRejectedSamples'] = $vlQuery;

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
    if (!isset($tResult[$tableRow['rejection_reason_name']])) {
        $tResult[$tableRow['rejection_reason_name']] = ['total' => null, 'category' => null];
    }
    $tResult[$tableRow['rejection_reason_name']]['total'] += $tableRow['total'];
    $tResult[$tableRow['rejection_reason_name']]['category'] = $tableRow['rejection_type'];

    //$rjResult[$tableRow['rejection_type']]  += $tableRow['total'];
}


if ($tResult !== []) {
    ?>
    <div id="container" style="width: 100%; height: 500px; margin: 20px auto;"></div>
    <!-- <div id="rejectedType" style="width: 100%; height: 400px; margin: 20px auto;margin-top:50px;"></div> -->
<?php }
if (!empty($tableResult)) { ?>
    <div class="pull-right">
        <button class="btn btn-success" type="button" onclick="exportInexcel()"><em
                class="fa-solid fa-cloud-arrow-down"></em> <?php echo _translate("Export to Excel"); ?></button>
    </div>
<?php } ?>
<table aria-describedby="table" id="tbRequestDataTable" class="table table-bordered table-striped table-hover">
    <thead>
        <tr>
            <th><?php echo _translate("Lab Name"); ?></th>
            <th><?php echo _translate("Facility Name"); ?></th>
            <th><?php echo _translate("Rejection Reason"); ?></th>
            <th><?php echo _translate("Reason Category"); ?></th>
            <th><?php echo _translate("Recommended Corrective Action"); ?></th>
            <th><?php echo _translate("No. of Samples"); ?></th>
        </tr>
    </thead>
    <tbody>
        <?php
        if (!empty($tableResult)) {
            foreach ($tableResult as $tableRow) {
                ?>
                <tr>
                    <td><?php echo _escapeRequestValue($tableRow['labname']); ?></td>
                    <td><?php echo _escapeRequestValue($tableRow['facility_name']); ?></td>
                    <td><?php echo _escapeRequestValue($tableRow['rejection_reason_name']); ?></td>
                    <td><?php echo strtoupper((string) $tableRow['rejection_type']); ?></td>
                    <td><?php echo _escapeRequestValue($tableRow['recommended_corrective_action_name']); ?></td>
                    <td><?php echo $tableRow['total']; ?></td>
                </tr>
                <?php
            }
        }
        ?>
    </tbody>
</table>
<script>
    $(function () {
        $("#tbRequestDataTable").DataTable();
    });
    <?php
    if ($tResult !== []) { ?>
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

    if (!empty($rjResult)) { ?>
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
