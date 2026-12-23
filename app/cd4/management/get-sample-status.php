<?php

use App\Services\SampleStatusDetailsService;
use App\Utilities\Cd4ResultBandUtility;
use App\Utilities\SampleRejectionUtility;
use App\Utilities\MiscUtility;
use App\Utilities\SampleStatusUtility;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\CD4Service;
use App\Registries\ContainerRegistry;
use App\Utilities\TurnaroundTimeUtility;

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$_POST = _sanitizeInput($request->getParsedBody());

// This only reads the session. Letting it go keeps the user's other pages from waiting.
session_write_close();

/*
 * One filter set for the whole page. Each chart used to build its own subset
 * of these conditions, so changing a filter moved some charts and left others
 * describing a different population of samples.
 */
/*
 * The drilldown behind each status slice reads the same conditions, so the
 * samples it lists are the ones the slice counted.
 */
/** @var SampleStatusDetailsService $statusDetails */
$statusDetails = ContainerRegistry::get(SampleStatusDetailsService::class);
[$filters, $params] = $statusDetails->conditions('cd4', $_POST);

$whereCondition = implode(" AND ", $filters);
$joins = "JOIN r_sample_status AS status ON status.status_id = sample.result_status
        LEFT JOIN batch_details AS batch ON batch.batch_id = sample.sample_batch_id";

$tsQuery = "SELECT * FROM `r_sample_status` ORDER BY `status_id`";
$tsResult = $db->rawQuery($tsQuery);

$tQuery = "SELECT COUNT(sample.cd4_id) as total, status.status_id, status.status_name
        FROM form_cd4 AS sample
        $joins
        WHERE $whereCondition
        GROUP BY sample.result_status
        ORDER BY status.status_id";

$tResult = $db->rawQuery($tQuery, $params);

// CD4 counts in their clinical bands. A CD4 result is a count, not positive or
// negative. Rejected samples are left out: the status chart above counts them.
// COALESCE: with no rejection flag, the predicate is NULL, and NOT NULL would
// drop a sample that was never rejected.
$bandExpression = Cd4ResultBandUtility::sqlBand('sample');
$bandQuery = "SELECT $bandExpression AS band, COUNT(*) AS total
        FROM form_cd4 AS sample
        $joins
        WHERE $whereCondition
            AND NOT COALESCE(" . SampleRejectionUtility::sqlPredicate('sample') . ", FALSE)
        GROUP BY band";

$bandCounts = array_fill_keys(Cd4ResultBandUtility::BANDS, 0);
foreach ($db->rawQuery($bandQuery, $params) as $bandRow) {
    if ($bandRow['band'] !== null) {
        $bandCounts[$bandRow['band']] = (int) $bandRow['total'];
    }
}

// Laboratory turnaround time, monthly, on the same filters as the charts above.
/** @var CD4Service $cd4Service */
$cd4Service = ContainerRegistry::get(CD4Service::class);
$tat = $cd4Service->getTurnaroundTimeSeries(
    conditions: $filters,
    params: $params,
    joins: $joins
);

// Reason for testing distribution
$testReasonQuery = "SELECT COUNT(sample.sample_code) AS total, reason.test_reason_name
        FROM form_cd4 AS sample
        INNER JOIN r_cd4_test_reasons AS reason ON sample.reason_for_cd4_testing = reason.test_reason_id
        LEFT JOIN batch_details AS batch ON batch.batch_id = sample.sample_batch_id
        WHERE $whereCondition
            AND sample.reason_for_cd4_testing IS NOT NULL
        GROUP BY reason.test_reason_name";

$testReasonResult = $db->rawQuery($testReasonQuery, $params);

?>
<div class="col-xs-12">
    <div class="box">
        <div class="box-body">
            <div id="cd4SampleStatusOverviewContainer" style="float:left;width:100%; margin: 0 auto;"></div>
        </div>
    </div>
    <div class="box">
        <div class="box-body">
            <div id="cd4TestReasonContainer" style="float:left;width:100%; margin: 0 auto;"></div>
        </div>
    </div>
    <div class="box">
        <div class="box-body">
            <div id="cd4SamplesOverview" style="float:right;width:100%;margin: 0 auto;"></div>
        </div>
    </div>
</div>
<div class="col-xs-12 labAverageTatDiv">
    <div class="box">
        <div class="box-body">
            <div id="cd4LabAverageTat" style="padding:15px 0px 5px 0px;float:left;width:100%;"></div>
        </div>
    </div>
</div>
<script>
    <?php
    if (!empty($tResult)) {
        ?>
        $('#cd4SampleStatusOverviewContainer').highcharts({
            chart: {
                plotBackgroundColor: null,
                plotBorderWidth: null,
                plotShadow: false,
                type: 'pie'
            },
            title: {
                text: "<?= _jsTranslate("CD4 Samples Status Overview"); ?>"
            },
            credits: {
                enabled: false
            },
            tooltip: {
                pointFormat: "<?= _jsTranslate("CD4 Samples"); ?>: <strong>{point.y}</strong>"
            },
            plotOptions: {
                pie: {
                    size: '100%',
                    allowPointSelect: true,
                    cursor: 'pointer',
                    dataLabels: {
                        enabled: true,
                        useHTML: true,
                        format: '<div style="padding-bottom:10px;"><strong>{point.name}</strong>: {point.y}</div>',
                        style: {

                            //crop:false,
                            //overflow:'none',
                            color: (Highcharts.theme && Highcharts.theme.contrastTextColor) || 'black'
                        },
                        distance: 10
                    },
                    showInLegend: true
                }
            },
            series: [{
                colorByPoint: false,
                point: {
                    events: {
                        click: function (e) {
                            //console.log(e.point.url);
                            window.open(e.point.url, '_blank');
                            e.preventDefault();
                        }
                    }
                },
                data: [
                    <?php
                    foreach ($tResult as $tRow) {
                        ?> {
                            name: <?= json_encode(_translate((string) $tRow['status_name']), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                            y: <?= (int) $tRow['total']; ?>,
                            color: '<?= _jsStringEscape(SampleStatusUtility::chartColor((int) $tRow['status_id'])); ?>',
                            url: <?= json_encode(SampleStatusDetailsService::pageUrl('cd4', (int) $tRow['status_id'], $_POST), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
                        },
                        <?php
                    }
                    ?>
                ]
            }]
        });

        <?php

    }

    if (array_sum($bandCounts) > 0) {
        $bandSlices = [
            Cd4ResultBandUtility::BELOW_200 => [_translate('Below 200'), '#d9534f'],
            Cd4ResultBandUtility::FROM_200_TO_499 => [_translate('200 to 499'), '#f0ad4e'],
            Cd4ResultBandUtility::FROM_500 => [_translate('500 and above'), '#5cb85c'],
            Cd4ResultBandUtility::OTHER => [_translate('No valid result'), '#ada99c'],
        ];
        $bandData = [];
        foreach ($bandSlices as $band => [$label, $color]) {
            // "No valid result" is shown only when some result could not be banded.
            if ($band === Cd4ResultBandUtility::OTHER && $bandCounts[$band] === 0) {
                continue;
            }
            $bandData[] = ['name' => $label, 'y' => $bandCounts[$band], 'color' => $color];
        }
        ?>
        $('#cd4SamplesOverview').highcharts({
            chart: {
                plotBackgroundColor: null,
                plotBorderWidth: null,
                plotShadow: false,
                type: 'pie'
            },
            title: {
                text: "<?= _jsTranslate("CD4 Results (cells/mm3)"); ?>"
            },
            credits: {
                enabled: false
            },
            tooltip: {
                pointFormat: "<?= _jsTranslate("Samples"); ?>: <strong>{point.y}</strong> ({point.percentage:.1f}%)"
            },
            plotOptions: {
                pie: {
                    size: '100%',
                    allowPointSelect: true,
                    cursor: 'pointer',
                    dataLabels: {
                        enabled: true,
                        format: '<strong>{point.name}</strong>: {point.y} ({point.percentage:.1f}%)',
                        style: {
                            color: (Highcharts.theme && Highcharts.theme.contrastTextColor) || 'black'
                        },
                        distance: 10
                    },
                    showInLegend: true
                }
            },
            series: [{
                name: "<?= _jsTranslate("CD4 count"); ?>",
                data: <?= json_encode($bandData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
            }]
        });
        <?php
    }
    if (!empty($tat['months'])) {
        ?>
        $('#cd4LabAverageTat').highcharts({
            chart: {
                type: 'line'
            },
            title: {
                text: "<?= _jsTranslate("CD4 Laboratory Turnaround Time"); ?>"
            },
            exporting: {
                chartOptions: {
                    subtitle: {
                        text: "<?= _jsTranslate("CD4 Laboratory Turnaround Time"); ?>",
                    }
                }
            },
            credits: {
                enabled: false
            },
            xAxis: {
                //categories: ["21 Mar", "22 Mar", "23 Mar", "24 Mar", "25 Mar", "26 Mar", "27 Mar"]
                categories: <?php echo json_encode($tat['months']); ?>
            },
            yAxis: [{
                title: {
                    text: "<?= _jsTranslate("Average TAT in Days"); ?>"
                },
                labels: {
                    formatter: function () {
                        return this.value;
                    }
                }
            }, { // Secondary yAxis
                gridLineWidth: 0,
                title: {
                    text: "<?= _jsTranslate("No. of Tests"); ?>"
                },
                labels: {
                    format: '{value}'
                },
                opposite: true
            }],
            plotOptions: {
                line: {
                    dataLabels: {
                        enabled: true
                    },
                    cursor: 'pointer',
                    point: {
                        events: {
                            click: function (e) {
                                //doLabTATRedirect(e.point.category);
                            }
                        }
                    }
                },
                series: {
                    dataLabels: {
                        enabled: true
                    }
                }
            },

			series: [{
				type: 'column',
				name: "<?= _jsTranslate("No. of Samples Tested"); ?>",
				data: [<?php echo implode(",", $tat['samplesTested']); ?>],
				color: '#7CB5ED',
				yAxis: 1
			},
				<?php foreach (TurnaroundTimeUtility::chartSeries($tat) as $tatSeries) { ?> {
				connectNulls: false,
				showInLegend: true,
				name: "<?php echo _jsStringEscape($tatSeries['name']); ?>",
				data: [<?php echo $tatSeries['data']; ?>],
				color: '<?php echo _jsStringEscape($tatSeries['color']); ?>',
			},
				<?php } ?>
			],
        });
    <?php }
    if (!empty($testReasonResult)) { ?>
        $('#cd4TestReasonContainer').highcharts({
            chart: {
                plotBackgroundColor: null,
                plotBorderWidth: null,
                plotShadow: false,
                type: 'pie'
            },
            title: {
                text: "<?= _jsTranslate("CD4 Test Reasons"); ?>"
            },
            credits: {
                enabled: false
            },
            tooltip: {
                pointFormat: "<?= _jsTranslate("Test Reasons"); ?>: <strong>{point.y}</strong>"
            },
            plotOptions: {
                pie: {
                    size: '100%',
                    allowPointSelect: true,
                    cursor: 'pointer',
                    dataLabels: {
                        enabled: true,
                        useHTML: true,
                        format: '<div style="padding-bottom:10px;"><strong>{point.name}</strong>: {point.y}</div>',
                        style: {

                            //crop:false,
                            //overflow:'none',
                            color: (Highcharts.theme && Highcharts.theme.contrastTextColor) || 'black'
                        },
                        distance: 10
                    },
                    showInLegend: true
                }
            },
            series: [{
                colorByPoint: false,
                point: {
                    /* events: {
                        click: function(e) {
                            //console.log(e.point.url);
                            window.open(e.point.url, '_blank');
                            e.preventDefault();
                        }
                    } */
                },
                data: [
                    <?php
                    foreach ($testReasonResult as $tRow) {
                        ?> {
                            name: <?= json_encode((string) $tRow['test_reason_name'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>,
                            y: <?= ($tRow['total']); ?>,
                            color: '#<?php echo _jsStringEscape(MiscUtility::randomHexColor()); ?>',
                        },
                        <?php
                    }
                    ?>
                ]
            }]
        });
    <?php } ?>
</script>