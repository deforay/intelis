<?php

use App\Services\TestsService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;

$title = _translate("Repeated Tests");
require_once APPLICATION_PATH . '/header.php';

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

// recency shares form_vl with VL, so an entry of its own would only list the VL samples again.
$selectableTests = array_values(array_diff(TestsService::getActiveTests(), ['recency']));
$testingLabs = $facilitiesService->getTestingLabs();
?>
<style>
    #repeatedTestsReport td.num,
    #repeatedTestsReport th.num {
        text-align: right;
    }

    #repeatedTestsReport tr.rt-filters th {
        padding: 4px;
        font-weight: normal;
    }

    #repeatedTestsReport .rt-summary {
        margin: 10px 0 0;
        font-weight: 600;
    }

    #repeatedTestsReport .rt-note {
        margin: 6px 0 0;
        color: #6b7580;
        font-size: 12px;
    }

    th {
        display: revert !important;
    }
</style>
<div class="content-wrapper" id="repeatedTestsReport">
    <section class="content-header">
        <h1><em class="fa-solid fa-arrows-rotate"></em> <?= _htmlTranslate("Repeated Tests"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li class="active"><?= _htmlTranslate("Repeated Tests"); ?></li>
        </ol>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                <div class="box">
                    <div class="box-body">
                        <p class="text-muted" id="repeated-tests-description">
                            <?= _htmlTranslate('Samples whose test failed and was run again, by the date of the first failed run.'); ?>
                        </p>
                        <table aria-describedby="repeated-tests-description" class="table pageFilters"
                            aria-hidden="true" cellspacing="3" style="width:100%;">
                            <tr>
                                <td><strong><?= _htmlTranslate('Test'); ?>&nbsp;:</strong></td>
                                <td>
                                    <select id="rtTestType" class="form-control" style="width:100%;max-width:200px;">
                                        <?php foreach ($selectableTests as $testKey) { ?>
                                            <option value="<?= htmlspecialchars($testKey, ENT_QUOTES); ?>">
                                                <?= htmlspecialchars((string) TestsService::getTestName($testKey), ENT_QUOTES); ?>
                                            </option>
                                        <?php } ?>
                                    </select>
                                </td>
                                <td><strong><?= _htmlTranslate('First Failed On'); ?>&nbsp;:</strong></td>
                                <td>
                                    <input type="text" id="rtDateRange" class="form-control daterangefield"
                                        style="width:100%;max-width:260px;" />
                                </td>
                                <td><strong><?= _htmlTranslate('Sample ID'); ?>&nbsp;:</strong></td>
                                <td>
                                    <input type="text" id="rtSampleCode" class="form-control"
                                        style="width:100%;max-width:200px;"
                                        placeholder="<?= _htmlTranslate('All samples'); ?>" />
                                </td>
                                <?php if (!empty($testingLabs)) { ?>
                                    <td><strong><?= _htmlTranslate('Lab'); ?>&nbsp;:</strong></td>
                                    <td>
                                        <select id="rtLabId" class="form-control" style="width:100%;max-width:240px;">
                                            <option value=""><?= _htmlTranslate('-- All Labs --'); ?></option>
                                            <?php foreach ($testingLabs as $labId => $labName) { ?>
                                                <option value="<?= (int) $labId; ?>">
                                                    <?= htmlspecialchars((string) $labName, ENT_QUOTES); ?>
                                                </option>
                                            <?php } ?>
                                        </select>
                                    </td>
                                <?php } ?>
                                <td>
                                    <button onclick="rtLoad();" class="btn btn-primary btn-sm">
                                        <span><?= _htmlTranslate("Search"); ?></span>
                                    </button>
                                    <button onclick="rtExport();" class="btn btn-success btn-sm">
                                        <em class="fa-solid fa-file-excel"></em> <?= _htmlTranslate("Export to Excel"); ?>
                                    </button>
                                </td>
                            </tr>
                        </table>

                        <div class="table-responsive">
                            <table class="table table-bordered table-striped" id="rtTable"
                                aria-describedby="repeated-tests-description">
                                <thead>
                                    <tr>
                                        <th><?= _htmlTranslate('Sample ID'); ?></th>
                                        <th><?= _htmlTranslate('Testing Lab'); ?></th>
                                        <th><?= _htmlTranslate('Facility Name'); ?></th>
                                        <th><?= _htmlTranslate('First Failed On'); ?></th>
                                        <th><?= _htmlTranslate('First Failed Result'); ?></th>
                                        <th class="num"><?= _htmlTranslate('Runs'); ?></th>
                                        <th><?= _htmlTranslate('Latest Result'); ?></th>
                                        <th><?= _htmlTranslate('Latest Tested On'); ?></th>
                                        <th><?= _htmlTranslate('Outcome'); ?></th>
                                    </tr>
                                    <tr class="rt-filters">
                                        <th></th>
                                        <th>
                                            <select class="form-control input-sm rt-col-filter" data-column="1"
                                                data-name="lab">
                                                <option value=""><?= _htmlTranslate('-- All --'); ?></option>
                                            </select>
                                        </th>
                                        <th colspan="6"></th>
                                        <th>
                                            <select class="form-control input-sm rt-col-filter" data-column="8"
                                                data-name="outcome">
                                                <option value=""><?= _htmlTranslate('-- All --'); ?></option>
                                            </select>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                        <p class="rt-summary" id="rtSummary"></p>
                        <p class="rt-note" id="rtLimited" hidden>
                            <?= _htmlTranslate('Showing the 10,000 most recent samples. The export has them all.'); ?>
                        </p>
                        <p class="rt-note">
                            <?= _htmlTranslate('Runs counts every run of the sample, the failed ones included. Cancelled samples are not listed.'); ?>
                            <?= _htmlTranslate('A Sample ID is looked up at any date.'); ?>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
<script src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript">
    var RT_OUTCOMES = {
        valid_after_retest: "<?= _jsTranslate('Valid After Re-test'); ?>",
        still_failed: "<?= _jsTranslate('Still Failed'); ?>",
        rejected: "<?= _jsTranslate('Rejected'); ?>",
        awaiting_result: "<?= _jsTranslate('Awaiting Result'); ?>"
    };
    var rtTable = null;
    // The filters the list on screen was loaded with: the export follows them, not
    // filters changed since without a new Search. Each search is numbered so only
    // the latest one's reply is kept.
    var rtShown = null;
    var rtRequest = 0;

    $(document).ready(function () {
        $('#rtDateRange').daterangepicker({
            locale: {
                cancelLabel: "<?= _jsTranslate("Clear"); ?>",
                format: 'DD-MMM-YYYY',
                separator: ' to ',
            },
            showDropdowns: true,
            startDate: moment().subtract(2, 'months').startOf('month'),
            endDate: moment(),
            maxDate: moment(),
            ranges: {
                "<?= _jsTranslate('This Month'); ?>": [moment().startOf('month'), moment()],
                "<?= _jsTranslate('Last Month'); ?>": [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')],
                "<?= _jsTranslate('Last 3 Months'); ?>": [moment().subtract(2, 'months').startOf('month'), moment()],
                "<?= _jsTranslate('This Quarter'); ?>": [moment().startOf('quarter'), moment()],
                "<?= _jsTranslate('Last Quarter'); ?>": [moment().subtract(1, 'quarter').startOf('quarter'), moment().subtract(1, 'quarter').endOf('quarter')],
                "<?= _jsTranslate('This Year'); ?>": [moment().startOf('year'), moment()],
                "<?= _jsTranslate('Last Year'); ?>": [moment().subtract(1, 'year').startOf('year'), moment().subtract(1, 'year').endOf('year')]
            }
        });
        if ($('#rtLabId').length) {
            $('#rtLabId').select2({ allowClear: true, placeholder: "<?= _jsTranslate('-- All Labs --'); ?>" });
        }
        $('#rtTestType').on('change', rtLoad);
        $('#rtSampleCode').on('keydown', function (e) {
            if (e.key === 'Enter') {
                rtLoad();
            }
        });
        rtLoad();
    });

    function rtFilters() {
        return {
            testType: $('#rtTestType').val(),
            dateRange: $('#rtDateRange').val(),
            sampleCode: $.trim($('#rtSampleCode').val()),
            labId: $('#rtLabId').length ? ($('#rtLabId').val() || '') : ''
        };
    }

    function rtEscape(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    function rtLoad() {
        var request = ++rtRequest;
        var filters = rtFilters();
        rtRender([], "<?= _jsTranslate('Loading data from server'); ?>");
        $('#rtLimited').prop('hidden', true);
        $.post('/reports/get-repeated-tests.php', filters, null, 'json')
            .done(function (data) {
                if (request !== rtRequest) {
                    return;
                }
                rtShown = filters;
                if (!data || data.error) {
                    rtRender([], (data && data.error) || "<?= _jsTranslate('Unable to load the samples'); ?>");
                    return;
                }
                rtRender((data.samples || []).map(function (s) {
                    return [
                        s.sampleCode, s.lab, s.facility,
                        { display: s.firstFailedOnDisplay, sort: s.firstFailedOn },
                        s.firstFailedResult, s.runs, s.latestResult,
                        { display: s.latestTestedOnDisplay, sort: s.latestTestedOn },
                        RT_OUTCOMES[s.outcome] || s.outcome
                    ];
                }), "<?= _jsTranslate('No repeated tests in this period'); ?>");
                $('#rtLimited').prop('hidden', !data.limited);
            })
            .fail(function () {
                if (request === rtRequest) {
                    rtShown = filters;
                    rtRender([], "<?= _jsTranslate('Unable to load the samples'); ?>");
                }
            });
    }

    function rtRender(rows, emptyMessage) {
        if (rtTable === null) {
            var text = function (d, type) { return type === 'display' ? rtEscape(d) : d; };
            var date = function (d, type) { return type === 'display' ? rtEscape(d.display) : d.sort; };
            rtTable = $('#rtTable').DataTable({
                data: [],
                dom: 'rtip',
                pageLength: 50,
                orderCellsTop: true,
                order: [[3, 'desc']],
                columns: [
                    { render: text }, { render: text }, { render: text },
                    { render: date }, { render: text },
                    { className: 'num' },
                    { render: text }, { render: date }, { render: text }
                ],
                drawCallback: rtSummarize
            });
            $('#rtTable .rt-col-filter').on('change', function () {
                var value = $(this).val();
                var search = value ? '^' + $.fn.dataTable.util.escapeRegex(value) + '$' : '';
                rtTable.column($(this).data('column')).search(search, true, false);
                rtCascadeFilters();
                rtTable.draw();
            });
        }
        rtTable.clear().rows.add(rows);
        // A new load starts every filter at All.
        $('#rtTable .rt-col-filter').each(function () {
            $(this).val('');
            rtTable.column($(this).data('column')).search('');
        });
        rtCascadeFilters();
        rtTable.draw();
        $('#rtTable .dataTables_empty').text(emptyMessage);
    }

    // One line over the rows the filters leave: how many, and where they ended.
    function rtSummarize() {
        if (rtTable === null) {
            return;
        }
        var rows = rtTable.rows({ search: 'applied' }).data().toArray();
        if (rows.length === 0) {
            $('#rtSummary').text('');
            return;
        }
        var counts = {};
        rows.forEach(function (row) {
            counts[row[8]] = (counts[row[8]] || 0) + 1;
        });
        var parts = Object.keys(RT_OUTCOMES).filter(function (key) {
            return counts[RT_OUTCOMES[key]];
        }).map(function (key) {
            return RT_OUTCOMES[key] + ': ' + counts[RT_OUTCOMES[key]].toLocaleString();
        });
        $('#rtSummary').text(
            "<?= _jsTranslate('Samples'); ?>: " + rows.length.toLocaleString() + ' (' + parts.join(', ') + ')'
        );
    }

    // Cascading: each filter offers only the values found in the rows the OTHER
    // filter leaves, so picking a lab narrows Outcome to that lab's.
    function rtCascadeFilters() {
        var selects = $('#rtTable .rt-col-filter');
        var chosen = selects.map(function () { return $(this).val(); }).get();
        var rows = rtTable.rows().data().toArray();

        selects.each(function (index) {
            var select = $(this);
            var column = select.data('column');
            var values = {};
            rows.forEach(function (row) {
                var matchesOthers = selects.toArray().every(function (other, j) {
                    return j === index || chosen[j] === '' || row[$(other).data('column')] === chosen[j];
                });
                if (matchesOthers && row[column] !== '') {
                    values[row[column]] = true;
                }
            });
            // The current choice stays offered, so it never vanishes from under the user.
            if (chosen[index] !== '') {
                values[chosen[index]] = true;
            }
            select.find('option:not(:first)').remove();
            Object.keys(values).sort().forEach(function (value) {
                select.append($('<option>').val(value).text(value));
            });
            select.val(chosen[index]);
        });
    }

    function rtExport() {
        var data = $.extend({}, rtShown || rtFilters());
        // The column filters too, so the file holds the rows on screen. The outcome
        // is sent as its key: the export labels it in the user's language itself.
        var outcomeLabel = $('#rtTable .rt-col-filter[data-name="outcome"]').val();
        var outcomeKey = '';
        Object.keys(RT_OUTCOMES).forEach(function (key) {
            if (RT_OUTCOMES[key] === outcomeLabel) {
                outcomeKey = key;
            }
        });
        data.columnFilters = {
            lab: $('#rtTable .rt-col-filter[data-name="lab"]').val(),
            outcome: outcomeKey
        };
        // Runs in the background; progress shows in the navbar Exports menu and the
        // file downloads when ready, even if the user has moved to another page.
        IntelisExport.start('/reports/export-repeated-tests.php', data, "<?= _jsTranslate('Repeated Tests'); ?>");
    }
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
