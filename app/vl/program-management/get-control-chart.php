<?php

use App\Utilities\DateUtility;
use App\Utilities\InputSanitizer;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\ControlChartService;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;


// Sanitized values from $request object
/** @var Psr\Http\Message\ServerRequestInterface $request */
$request = AppRegistry::get('request');
$body = $request->getParsedBody();
$_POST = _sanitizeInput($body);
// Names from an instrument are compared as they are stored, so `A & B` stays `A & B`
$filter = static fn(string $name): string =>
    is_string($body[$name] ?? null) ? InputSanitizer::withoutTags($body[$name]) : '';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

// AJAX requests bypass the access control layer, so the page's own
// privilege is checked here.
_requirePrivilege('/vl/program-management/vl-control-report.php');

$chart = ['days' => [], 'mean' => 0.0, 'sd' => 0.0];
try {
    [$startDate, $endDate] = DateUtility::dayRange($_POST['sampleTestDate'] ?? '');
    $chart = ContainerRegistry::get(ControlChartService::class)->vlChart(
        $filter('cType'),
        (string) $startDate,
        (string) $endDate,
        $filter('instrument'),
        $filter('testType')
    );
} catch (Throwable $e) {
    LoggerUtility::logError($e->getFile() . ":" . $e->getLine() . ":" . $e->getMessage(), [
        'last_db_query' => $db->getLastQuery(),
        'last_db_error' => $db->getLastError(),
        'exception' => $e,
        'file' => $e->getFile(),
        'line' => $e->getLine(),
        'stacktrace' => $e->getTraceAsString()
    ]);
}
['mean' => $mean, 'sd' => $sd] = $chart;
?>
<div id="container" style="height: 400px"></div>
<script>
    $(function () {
        Highcharts.chart('container', {
            title: {
                text: "<?php echo _translate("Control Result", true); ?>"
            },
            subtitle: {
                text: "<?php echo _translate("Mean", true); ?>:<?= _jsStringEscape(round($mean, 2)); ?>   <?= _translate("SD", true); ?>:<?php echo _jsStringEscape(round($sd, 2)); ?>"
            },
            xAxis: {
                categories: [<?php
                foreach (array_keys($chart['days']) as $day) {
                    echo "'" . date('d-F-Y', strtotime($day)) . "',";
                }
                ?>]
            },

            yAxis: {
                min: <?= round($mean - ($sd * 3), 2); ?>,
                max: <?= round($mean + ($sd * 3), 2); ?>,
                title: {
                    text: "<?= _translate("Control Result", true); ?>"
                },

                plotLines: [{
                    value: <?= round($mean + ($sd * 3), 2); ?>,
                    color: 'green',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?= round($mean + ($sd * 3), 2); ?>
                    }
                },
                {
                    value: <?= round($mean + ($sd * 2), 2); ?>,
                    color: 'orange',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?= round($mean + ($sd * 2), 2); ?>
                    }
                },
                {
                    value: <?= round($mean + ($sd), 2); ?>,
                    color: 'red',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?php echo round($mean + ($sd), 2); ?>
                    }
                }, {
                    value: '<?= _jsStringEscape(round($mean)); ?>',
                    color: 'yellow',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?= round($mean); ?>
                    }
                }, {
                    value: '<?= _jsStringEscape(round($mean - ($sd), 2)); ?>',
                    color: 'red',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?= round($mean - ($sd), 2); ?>
                    }
                }, {
                    value: '<?= _jsStringEscape(round($mean - ($sd * 2), 2)); ?>',
                    color: 'orange',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?= round($mean - ($sd * 2), 2); ?>
                    }
                }, {
                    value: '<?= _jsStringEscape(round($mean - ($sd * 3), 2)); ?>',
                    color: 'green',
                    dashStyle: 'shortdash',
                    width: 2,
                    label: {
                        text: <?= round($mean - ($sd * 3), 2); ?>
                    }
                }
                ]
            },


            series: [{
                data: [<?php
                foreach ($chart['days'] as $average) {
                    echo round($average, 2) . ",";
                }
                ?>]
            }]
        });
    });
</script>