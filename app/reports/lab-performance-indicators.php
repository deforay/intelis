<?php

use App\Services\TestsService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;

$title = _translate("Lab Performance Indicators");
require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

// recency shares form_vl with VL, so a selector entry of its own would only
// repeat the VL numbers.
$selectableTests = array_values(array_diff(TestsService::getActiveTests(), ['recency']));

// Custom tests appear individually so an operator can look at one test's
// indicators, not just the module as a whole.
$customTests = [];
if (TestsService::isTestActive('generic-tests')) {
    $customTests = $db->rawQuery(
        "SELECT test_type_id, test_standard_name
           FROM r_test_types
          WHERE test_status = 'active'
          ORDER BY test_standard_name ASC"
    ) ?: [];
}

$testingLabs = $facilitiesService->getTestingLabs();
?>
<style>
    #lpiReport .lpi-summary {
        display: flex;
        flex-wrap: wrap;
        gap: 12px;
        margin: 0 0 18px;
    }

    #lpiReport .lpi-card {
        flex: 1 1 160px;
        padding: 12px 15px;
        background-color: #f8fafb;
        border: 1px solid #e4e8ec;
        border-left: 3px solid #3c8dbc;
        border-radius: 3px;
    }

    #lpiReport .lpi-card.is-alert {
        border-left-color: #c0392b;
    }

    #lpiReport .lpi-card-label {
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #8a9299;
    }

    #lpiReport .lpi-card-value {
        font-size: 22px;
        font-weight: 700;
        color: #444;
        line-height: 1.3;
    }

    #lpiReport .lpi-card-basis {
        font-size: 11px;
        line-height: 1.4;
        color: #8a9299;
        margin-top: 3px;
    }

    #lpiReport .lpi-card-basis strong {
        color: #5a6570;
        font-weight: 600;
    }

    .lpi-pill {
        display: inline-block;
        padding: 3px 9px;
        font-size: 11px;
        font-weight: 600;
        line-height: 1.5;
        border-radius: 11px;
    }

    .lpi-pill-warn {
        color: #8a6d1a;
        background-color: #fdf6e3;
        border: 1px solid #f0e0b0;
    }

    .lpi-pill-muted {
        color: #5a6570;
        background-color: #eef1f4;
        border: 1px solid #e0e5ea;
    }

    #lpiReport .nav-tabs>li>a {
        font-weight: 600;
    }

    #lpiReport .tab-pane {
        padding-top: 15px;
    }

    #lpiReport .lpi-chart {
        min-height: 320px;
        margin-bottom: 18px;
    }

    #lpiReport .lpi-toolbar {
        margin: 0 0 10px;
        text-align: right;
    }

    #lpiReport .lpi-toolbar .btn-group {
        position: relative;
    }

    #lpiReport .lpi-toolbar .dropdown-menu {
        right: 0;
        left: auto;
    }

    #lpiReport .lpi-note {
        font-size: 12px;
        color: #8a9299;
        margin: 4px 0 12px;
    }

    #lpiReport .lpi-methodology {
        background-color: #f8fafb;
        border: 1px solid #e4e8ec;
        border-radius: 3px;
        padding: 12px 16px;
        margin: 0 0 15px;
        font-size: 12.5px;
        max-width: 980px;
    }

    #lpiReport .lpi-methodology dt {
        margin-top: 10px;
        color: #444;
    }

    #lpiReport .lpi-methodology dt:first-child {
        margin-top: 0;
    }

    #lpiReport .lpi-methodology dd {
        color: #5a6570;
        margin-left: 0;
    }

    #lpiReport .lpi-methodology ul {
        margin: 6px 0;
        padding-left: 18px;
    }

    #lpiReport table.lpi-table th {
        background-color: #f4f6f8;
    }

    #lpiReport table.lpi-table tfoot th {
        border-top: 2px solid #d5dce2;
    }

    /* The preset list carries a year of named months, so it needs to scroll
       rather than push the calendar off the bottom of the viewport. */
    .daterangepicker .ranges ul {
        max-height: 320px;
        overflow-y: auto;
    }

    /* One thin bar across the top of the window, running for as long as any
       request on this page is still out. The skeletons say which panel is
       waiting; this says the page as a whole is still working, which is what
       a filter change needs when it replaces several panels at once. */
    #lpiProgress {
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        height: 3px;
        z-index: 2000;
        overflow: hidden;
        display: none;
        /* Nothing on the page is blocked while it runs, not even the few
           pixels it sits on. */
        pointer-events: none;
        background-color: #dfe6ec;
    }

    #lpiProgress.is-active {
        display: block;
    }

    #lpiProgress span {
        display: block;
        width: 35%;
        height: 100%;
        background-color: #3c8dbc;
        animation: lpiProgressSlide 1.15s ease-in-out infinite;
    }

    @keyframes lpiProgressSlide {
        0% {
            margin-left: -35%;
        }

        100% {
            margin-left: 100%;
        }
    }

    /* Without motion a travelling stripe says nothing, so the bar simply
       sits there filled for as long as the work is running. */
    @media (prefers-reduced-motion: reduce) {
        #lpiProgress span {
            width: 100%;
            animation: none;
        }
    }

    /* A skeleton stands in for a card, chart or table while the query behind
       it is still running, so the panel shows where the numbers will land
       instead of reading as empty or broken. */
    #lpiReport .lpi-skel {
        display: block;
        border-radius: 3px;
        background-color: #e9edf1;
        background-image: linear-gradient(90deg, #e9edf1 0%, #f5f7f9 50%, #e9edf1 100%);
        background-size: 200% 100%;
        animation: lpiSkelShimmer 1.4s ease-in-out infinite;
    }

    @keyframes lpiSkelShimmer {
        0% {
            background-position: 200% 0;
        }

        100% {
            background-position: -200% 0;
        }
    }

    @media (prefers-reduced-motion: reduce) {
        #lpiReport .lpi-skel {
            animation: none;
        }
    }

    #lpiReport .lpi-skel-value {
        height: 21px;
        margin: 4px 0 3px;
        width: 70%;
        max-width: 110px;
    }

    #lpiReport .lpi-skel-chart {
        height: 300px;
    }

    #lpiReport #chartRejectionReasons .lpi-skel-chart {
        height: 240px;
    }

    #lpiReport .lpi-skel-cell {
        height: 12px;
    }

    th {
        display: revert !important;
    }
</style>
<div class="content-wrapper" id="lpiReport">
    <div id="lpiProgress" aria-hidden="true"><span></span></div>
    <section class="content-header">
        <h1><em class="fa-solid fa-gauge-high"></em>
            <?php echo _htmlTranslate("Lab Performance Indicators"); ?>
        </h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em>
                    <?php echo _htmlTranslate("Home"); ?>
                </a></li>
            <li class="active">
                <?php echo _htmlTranslate("Lab Performance Indicators"); ?>
            </li>
        </ol>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                <div class="box">
                    <div class="box-body">
                        <p class="text-muted" id="lpi-description">
                            <?= _htmlTranslate('Turnaround time, testing volume by entry mode, failure and rejection rates, and repeat patient results for the selected test and period.'); ?>
                            <a href="javascript:void(0);" onclick="$('#lpiMethodology').slideToggle(150);">
                                <em class="fa-solid fa-circle-info"></em>
                                <?= _htmlTranslate('How are these numbers calculated?'); ?>
                            </a>
                        </p>

                        <div id="lpiMethodology" class="lpi-methodology" style="display:none;">
                            <dl>
                                <dt><?= _htmlTranslate('Reporting period'); ?></dt>
                                <dd>
                                    <?= _htmlTranslate('Every figure is measured on the date belonging to the event it counts, and the selected date range is applied to that date.'); ?>
                                    <ul>
                                        <li><strong><?= _htmlTranslate('Samples registered'); ?></strong>:
                                            <?= _htmlTranslate('samples whose collection date falls in the period. When the collection date is missing, the date the request was created is used instead.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Samples tested'); ?></strong>:
                                            <?= _htmlTranslate('tests whose test date falls in the period, whatever the outcome, so a test that failed or is still awaiting approval is still counted as work done.'); ?></li>
                                    </ul>
                                    <?= _htmlTranslate('The two are independent counts of two different events, so a period can show more tests than registrations when samples from an earlier period were worked through, or fewer when testing was held up. That difference is real and the report is meant to show it.'); ?>
                                </dd>

                                <dt><?= _htmlTranslate('Results available and awaiting a result'); ?></dt>
                                <dd><?= _htmlTranslate('Both are taken from the tests performed in the period, so the two always add up to samples tested. Results available carries a result; awaiting a result does not have one yet. Awaiting a result is the backlog the period created.'); ?></dd>

                                <dt><?= _htmlTranslate('Turnaround Time (TAT)'); ?></dt>
                                <dd>
                                    <?= _htmlTranslate('Each stage is the average number of calendar days between two recorded timestamps, measured over the tests performed in the period that produced a result.'); ?>
                                    <ul>
                                        <li><strong><?= _htmlTranslate('Collection to Lab Receipt'); ?></strong>:
                                            <?= _htmlTranslate('from the sample collection date to the date the lab received the sample.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Lab Receipt to Tested'); ?></strong>:
                                            <?= _htmlTranslate('from lab receipt to the date the test was performed.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Tested to Result Printed'); ?></strong>:
                                            <?= _htmlTranslate('from the test date to the date the result was printed.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Tested to Result Released'); ?></strong>:
                                            <?= _htmlTranslate('from the test date to the result dispatch date, or the result print date when no dispatch date is recorded. A lab that dispatches results without printing them shows a figure here but not against Tested to Result Printed.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Collection to Result Released'); ?></strong>:
                                            <?= _htmlTranslate('the full journey from sample collection to result release.'); ?></li>
                                    </ul>
                                    <?= _htmlTranslate('A sample is counted in a stage only when both timestamps exist and are in the correct order. The n value next to each average is the number of samples counted for that stage. Tests dated in the future, or dated before their sample was collected, are excluded entirely, because a single analyzer with a mis-set clock would otherwise distort a whole period.'); ?>
                                    <?= _htmlTranslate('These rules are shared with the Sample Status page in every test module, so Collection to Lab Receipt, Lab Receipt to Tested and Tested to Result Printed reconcile against it for the same test, lab and period.'); ?>
                                </dd>

                                <dt><?= _htmlTranslate('Testing Volume'); ?></dt>
                                <dd><?= _htmlTranslate('The same registered, tested and resulted counts broken down per lab and period, each still measured on its own date. Every result is also classified by how it reached the system: Manual Entry means it was typed in, Analyzer Interface means it was received directly from the instrument, and File Import means it was uploaded from a result file. Results saved before this tracking existed are shown as Unclassified.'); ?></dd>

                                <dt><?= _htmlTranslate('Failure Rate'); ?></dt>
                                <dd><?= _htmlTranslate('Of the tests performed in the period, failed tests divided by those with an outcome, meaning a result or a recorded test failure. Tests still awaiting approval have not resolved either way and are not part of this rate. A sample that failed and was then re-tested counts as two tests, each on the date it was run, so a failure still counts even after a later run replaced it. Correcting a stored result is not a second test and does not add to these counts.'); ?></dd>

                                <dt><?= _htmlTranslate('Re-test Rate'); ?></dt>
                                <dd><?= _htmlTranslate('How many of the tests performed in the period were earlier attempts on a sample that had to be run again, divided by all tests with an outcome. It answers how often a sample takes more than one run, which a failure rate on its own does not show.'); ?></dd>

                                <dt><?= _htmlTranslate('Rejection Rate'); ?></dt>
                                <dd><?= _htmlTranslate('Rejection happens at registration, before any test, so both sides of this rate count samples registered in the period: those rejected divided by all of them. Registered means the sample collection date, or the date the request was created when no collection date was recorded. Screens that filter on the collection date alone leave those samples out entirely, so they can show a slightly lower count for the same period.'); ?></dd>

                                <dt><?= _htmlTranslate('Repeat Patients'); ?></dt>
                                <dd><?= _htmlTranslate('Tests performed in the period are linked into one patient using the patient identifier on the request. A result change is flagged when the linked tests do not all carry the same result. Samples without an identifier cannot be linked, so the identifier coverage is shown next to these numbers.'); ?></dd>
                            </dl>
                        </div>

                        <table aria-describedby="lpi-description" class="table pageFilters"
                            cellspacing="3" style="margin-left:1%;margin-top:5px;width:98%;">
                            <tr>
                                <td><strong><?= _htmlTranslate('Test'); ?>&nbsp;:</strong></td>
                                <td>
                                    <select id="testType" class="form-control" style="width:100%;max-width:280px;">
                                        <option value="all"><?= _htmlTranslate('All Tests (Overview)'); ?></option>
                                        <?php foreach ($selectableTests as $testKey) { ?>
                                            <option value="<?= htmlspecialchars($testKey, ENT_QUOTES); ?>">
                                                <?= htmlspecialchars(TestsService::getTestName($testKey), ENT_QUOTES); ?>
                                            </option>
                                        <?php } ?>
                                        <?php if (!empty($customTests)) { ?>
                                            <optgroup label="<?= _htmlTranslate('Custom Tests'); ?>">
                                                <?php foreach ($customTests as $customTest) { ?>
                                                    <option value="generic-tests:<?= (int) $customTest['test_type_id']; ?>">
                                                        <?= htmlspecialchars((string) $customTest['test_standard_name'], ENT_QUOTES); ?>
                                                    </option>
                                                <?php } ?>
                                            </optgroup>
                                        <?php } ?>
                                    </select>
                                </td>
                                <td><strong><?= _htmlTranslate('Date Range'); ?>&nbsp;:</strong></td>
                                <td>
                                    <input type="text" id="dateRange" class="form-control daterangefield"
                                        style="width:100%;max-width:240px;" />
                                </td>
                                <td><strong><?= _htmlTranslate('View By'); ?>&nbsp;:</strong></td>
                                <td>
                                    <select id="grouping" class="form-control" style="width:100%;max-width:150px;">
                                        <option value="monthly"><?= _htmlTranslate('Monthly'); ?></option>
                                        <option value="quarterly"><?= _htmlTranslate('Quarterly'); ?></option>
                                        <option value="yearly"><?= _htmlTranslate('Yearly'); ?></option>
                                    </select>
                                </td>
                                <?php if (!empty($testingLabs)) { ?>
                                    <td><strong><?= _htmlTranslate('Lab'); ?>&nbsp;:</strong></td>
                                    <td>
                                        <select id="labId" class="form-control" style="width:100%;max-width:240px;">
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
                                    <button onclick="lpiApplyFilters();" class="btn btn-primary btn-sm">
                                        <span><?= _htmlTranslate("Apply"); ?></span>
                                    </button>
                                </td>
                            </tr>
                        </table>

                        <p class="lpi-note" id="lpiBasisNote"></p>

                        <div class="lpi-summary">
                            <div class="lpi-card" id="cardRegisteredWrap">
                                <div class="lpi-card-label"><?= _htmlTranslate('Samples registered'); ?></div>
                                <div class="lpi-card-value" id="cardRegistered">--</div>
                                <div class="lpi-card-basis" id="basisRegistered"></div>
                            </div>
                            <div class="lpi-card">
                                <div class="lpi-card-label"><?= _htmlTranslate('Samples tested'); ?></div>
                                <div class="lpi-card-value" id="cardTested">--</div>
                                <div class="lpi-card-basis" id="basisTested"></div>
                            </div>
                            <div class="lpi-card">
                                <div class="lpi-card-label"><?= _htmlTranslate('Results available'); ?></div>
                                <div class="lpi-card-value" id="cardResulted">--</div>
                                <div class="lpi-card-basis" id="basisResulted"></div>
                            </div>
                            <div class="lpi-card">
                                <div class="lpi-card-label"><?= _htmlTranslate('Awaiting a result'); ?></div>
                                <div class="lpi-card-value" id="cardAwaitingResult">--</div>
                                <div class="lpi-card-basis" id="basisAwaiting"></div>
                            </div>
                            <div class="lpi-card" id="cardFailureWrap">
                                <div class="lpi-card-label"><?= _htmlTranslate('Failure rate'); ?></div>
                                <div class="lpi-card-value" id="cardFailure">--</div>
                                <div class="lpi-card-basis" id="basisFailure"></div>
                            </div>
                            <div class="lpi-card" id="cardRejectionWrap">
                                <div class="lpi-card-label"><?= _htmlTranslate('Rejection rate'); ?></div>
                                <div class="lpi-card-value" id="cardRejection">--</div>
                                <div class="lpi-card-basis" id="basisRejection"></div>
                            </div>
                        </div>

                        <div class="lpi-toolbar">
                            <div class="btn-group">
                                <button type="button" class="btn btn-default btn-sm dropdown-toggle"
                                    data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                    <em class="fa-solid fa-download"></em>
                                    <?= _htmlTranslate('Export'); ?> <span class="caret"></span>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-right">
                                    <li><a href="javascript:void(0);" onclick="lpiExport('csv');">
                                            <?= _htmlTranslate('Current view as CSV'); ?></a></li>
                                    <li><a href="javascript:void(0);" onclick="lpiExport('xlsx');">
                                            <?= _htmlTranslate('Current view as Excel'); ?></a></li>
                                    <li><a href="javascript:void(0);" onclick="lpiExport('json');">
                                            <?= _htmlTranslate('Current view as JSON'); ?></a></li>
                                    <li role="separator" class="divider"></li>
                                    <li><a href="javascript:void(0);" onclick="lpiExportAll();">
                                            <?= _htmlTranslate('All indicators as JSON'); ?></a></li>
                                </ul>
                            </div>
                        </div>

                        <ul class="nav nav-tabs" id="lpiTabs" role="tablist">
                            <li role="presentation" class="lpi-tab-all"><a href="#tab-overview" data-section="overview"
                                    role="tab" data-toggle="tab"><?= _htmlTranslate('Overview'); ?></a></li>
                            <li role="presentation" class="lpi-tab-single"><a href="#tab-tat" data-section="tat"
                                    role="tab" data-toggle="tab"><?= _htmlTranslate('Turnaround Time'); ?></a></li>
                            <li role="presentation" class="lpi-tab-single"><a href="#tab-volume" data-section="volume"
                                    role="tab" data-toggle="tab"><?= _htmlTranslate('Testing Volume'); ?></a></li>
                            <li role="presentation" class="lpi-tab-single"><a href="#tab-failure" data-section="failure"
                                    role="tab" data-toggle="tab"><?= _htmlTranslate('Failures'); ?></a></li>
                            <li role="presentation" class="lpi-tab-single"><a href="#tab-rejection"
                                    data-section="rejection" role="tab" data-toggle="tab"><?= _htmlTranslate('Rejections'); ?></a>
                            </li>
                            <li role="presentation" class="lpi-tab-single"><a href="#tab-patients"
                                    data-section="patients" role="tab" data-toggle="tab"><?= _htmlTranslate('Repeat Patients'); ?></a>
                            </li>
                        </ul>

                        <div class="tab-content">
                            <div role="tabpanel" class="tab-pane" id="tab-overview">
                                <div class="lpi-chart" id="chartOverview"></div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped lpi-table" id="tableOverview"
                                        aria-describedby="lpi-description"></table>
                                </div>
                            </div>

                            <div role="tabpanel" class="tab-pane" id="tab-tat">
                                <p class="lpi-note">
                                    <?= _htmlTranslate('Average number of calendar days between milestones, over the tests performed in the period that produced a result. Samples missing a milestone, or with dates recorded out of order, are left out of that stage. Collection to Lab Receipt, Lab Receipt to Tested and Tested to Result Printed are measured the same way as on the Sample Status page and should match it.'); ?>
                                </p>
                                <div class="lpi-chart" id="chartTat"></div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped lpi-table" id="tableTat"
                                        aria-describedby="lpi-description"></table>
                                </div>
                            </div>

                            <div role="tabpanel" class="tab-pane" id="tab-volume">
                                <p class="lpi-note">
                                    <?= _htmlTranslate('How each result reached the system. Results recorded before entry tracking existed appear as Unclassified.'); ?>
                                </p>
                                <div class="lpi-chart" id="chartVolume"></div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped lpi-table" id="tableVolume"
                                        aria-describedby="lpi-description"></table>
                                </div>
                            </div>

                            <div role="tabpanel" class="tab-pane" id="tab-failure">
                                <div class="lpi-chart" id="chartFailure"></div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped lpi-table" id="tableFailure"
                                        aria-describedby="lpi-description"></table>
                                </div>
                                <div id="failureReasonsWrap" style="display:none;">
                                    <h4><?= _htmlTranslate('Failure Reasons'); ?></h4>
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-striped lpi-table"
                                            id="tableFailureReasons" aria-describedby="lpi-description"></table>
                                    </div>
                                </div>
                            </div>

                            <div role="tabpanel" class="tab-pane" id="tab-rejection">
                                <div class="lpi-chart" id="chartRejection"></div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped lpi-table" id="tableRejection"
                                        aria-describedby="lpi-description"></table>
                                </div>
                                <div id="rejectionReasonsWrap" style="display:none;">
                                    <h4><?= _htmlTranslate('Rejection Reasons'); ?></h4>
                                    <div class="lpi-chart" id="chartRejectionReasons" style="min-height:260px;"></div>
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-striped lpi-table"
                                            id="tableRejectionReasons" aria-describedby="lpi-description"></table>
                                    </div>
                                </div>
                            </div>

                            <div role="tabpanel" class="tab-pane" id="tab-patients">
                                <p class="lpi-note" id="patientsCoverageNote"></p>
                                <div class="lpi-summary">
                                    <div class="lpi-card">
                                        <div class="lpi-card-label"><?= _htmlTranslate('Patients with repeat tests'); ?></div>
                                        <div class="lpi-card-value" id="cardRepeatPatients">--</div>
                                    </div>
                                    <div class="lpi-card">
                                        <div class="lpi-card-label"><?= _htmlTranslate('Patients with a result change'); ?></div>
                                        <div class="lpi-card-value" id="cardChangedPatients">--</div>
                                    </div>
                                    <div class="lpi-card">
                                        <div class="lpi-card-label"><?= _htmlTranslate('Samples with a patient identifier'); ?></div>
                                        <div class="lpi-card-value" id="cardIdentifierCoverage">--</div>
                                    </div>
                                </div>
                                <table class="table table-bordered table-striped" id="patientsTable"
                                    aria-describedby="lpi-description">
                                    <thead>
                                        <tr>
                                            <th><?= _htmlTranslate('Patient'); ?></th>
                                            <th><?= _htmlTranslate('Tests'); ?></th>
                                            <th><?= _htmlTranslate('First Result'); ?></th>
                                            <th><?= _htmlTranslate('Latest Result'); ?></th>
                                            <th><?= _htmlTranslate('Result Change'); ?></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php for ($skelRow = 0; $skelRow < 5; $skelRow++) { ?>
                                            <tr>
                                                <?php for ($skelCell = 0; $skelCell < 5; $skelCell++) { ?>
                                                    <td><span class="lpi-skel lpi-skel-cell"></span></td>
                                                <?php } ?>
                                            </tr>
                                        <?php } ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>
<script type="text/javascript">
    var lpiCache = {};
    var lpiInFlight = {};
    var patientsTable = null;

    var LPI_LABELS = {
        manual: "<?= _jsTranslate('Manual Entry'); ?>",
        interface: "<?= _jsTranslate('Analyzer Interface'); ?>",
        fileImport: "<?= _jsTranslate('File Import'); ?>",
        unclassified: "<?= _jsTranslate('Unclassified'); ?>",
        registered: "<?= _jsTranslate('Registered'); ?>",
        resulted: "<?= _jsTranslate('Resulted'); ?>",
        period: "<?= _jsTranslate('Period'); ?>",
        lab: "<?= _jsTranslate('Lab'); ?>",
        test: "<?= _jsTranslate('Test'); ?>",
        sampleTested: "<?= _jsTranslate('Samples Tested'); ?>",
        outcomes: "<?= _jsTranslate('Tests with an Outcome'); ?>",
        tested: "<?= _jsTranslate('Tested'); ?>",
        failed: "<?= _jsTranslate('Failed'); ?>",
        failureRate: "<?= _jsTranslate('Failure Rate (%)'); ?>",
        retested: "<?= _jsTranslate('Re-tested'); ?>",
        retestRate: "<?= _jsTranslate('Re-test Rate (%)'); ?>",
        received: "<?= _jsTranslate('Samples'); ?>",
        rejected: "<?= _jsTranslate('Rejected'); ?>",
        rejectionRate: "<?= _jsTranslate('Rejection Rate (%)'); ?>",
        reason: "<?= _jsTranslate('Reason'); ?>",
        total: "<?= _jsTranslate('Total'); ?>",
        samples: "<?= _jsTranslate('Samples'); ?>",
        days: "<?= _jsTranslate('days'); ?>",
        collectionToReceipt: "<?= _jsTranslate('Collection to Lab Receipt'); ?>",
        receiptToTested: "<?= _jsTranslate('Lab Receipt to Tested'); ?>",
        testedToPrinted: "<?= _jsTranslate('Tested to Result Printed'); ?>",
        testedToReleased: "<?= _jsTranslate('Tested to Result Released'); ?>",
        collectionToReleased: "<?= _jsTranslate('Collection to Result Released'); ?>",
        noData: "<?= _jsTranslate('No data for the selected filters'); ?>",
        loading: "<?= _jsTranslate('Loading...'); ?>",
        awaiting: "<?= _jsTranslate('Awaiting a Result'); ?>",
        pageNote: "<?= _jsTranslate('Registrations and tests are counted separately, each on its own date. A period can show more tests than registrations when samples from an earlier period were worked through, or fewer when testing was held up.'); ?>",
        // Every card states the date it is measured on, so a figure copied off
        // this page carries its own definition with it.
        basisRegistered: "<?= _jsTranslate('Collection date in range, or request date when not collected'); ?>",
        basisTested: "<?= _jsTranslate('Test date in range'); ?>",
        basisResulted: "<?= _jsTranslate('Test date in range, result recorded'); ?>",
        basisAwaiting: "<?= _jsTranslate('Test date in range, no result yet'); ?>",
        basisFailure: "<?= _jsTranslate('Of tests with an outcome, test date in range'); ?>",
        basisRejection: "<?= _jsTranslate('Of samples registered, collection date in range, or request date when not collected'); ?>",
        allDates: "<?= _jsTranslate('all dates'); ?>"
    };

    // Which chart, table and reasons block each tab owns, so a skeleton can
    // be put up and taken down without every loader repeating the list.
    var LPI_SECTIONS = {
        overview: { chart: 'chartOverview', table: 'tableOverview', columns: 15 },
        tat: { chart: 'chartTat', table: 'tableTat', columns: 7 },
        volume: { chart: 'chartVolume', table: 'tableVolume', columns: 10 },
        failure: { chart: 'chartFailure', table: 'tableFailure', columns: 7, reasons: 'failureReasonsWrap' },
        rejection: { chart: 'chartRejection', table: 'tableRejection', columns: 5, reasons: 'rejectionReasonsWrap' }
    };

    var LPI_SUMMARY_CARDS = ['cardRegistered', 'cardTested', 'cardResulted',
        'cardAwaitingResult', 'cardFailure', 'cardRejection'];

    var LPI_PATIENT_CARDS = ['cardRepeatPatients', 'cardChangedPatients', 'cardIdentifierCoverage'];

    // Requests overlap: a filter change asks for the summary and a section at
    // once, so the bar is counted up and down rather than switched, and only
    // goes away once the last one is back.
    var lpiPending = 0;

    function lpiProgress(delta) {
        lpiPending = Math.max(0, lpiPending + delta);
        $('#lpiProgress').toggleClass('is-active', lpiPending > 0);
    }

    function lpiSkelBar(variant) {
        return '<span class="lpi-skel ' + variant + '"></span>';
    }

    function lpiSkelRows(columns, rows) {
        var html = '';
        for (var r = 0; r < rows; r++) {
            html += '<tr>';
            for (var c = 0; c < columns; c++) {
                html += '<td>' + lpiSkelBar('lpi-skel-cell') + '</td>';
            }
            html += '</tr>';
        }
        return html;
    }

    function lpiSetCards(ids, html) {
        ids.forEach(function (id) { $('#' + id).html(html); });
    }

    function lpiShowSectionSkeleton(section) {
        var s = LPI_SECTIONS[section];
        if (!s) { return; }
        $('#' + s.chart).html(lpiSkelBar('lpi-skel-chart'));
        $('#' + s.table).html('<tbody>' + lpiSkelRows(s.columns, 6) + '</tbody>');
        // Reasons belong to the filters being replaced, so they go away until
        // the new answer says whether there are any.
        if (s.reasons) { $('#' + s.reasons).hide(); }
    }

    // A request that fails or errors must not leave the shimmer running
    // forever, so the skeleton falls back to the same empty state a query
    // with no rows would produce.
    function lpiClearSectionSkeleton(section) {
        var s = LPI_SECTIONS[section];
        if (!s) { return; }
        $('#' + s.chart).empty();
        $('#' + s.table).html('<tbody><tr><td class="text-center text-muted">'
            + esc(LPI_LABELS.noData) + '</td></tr></tbody>');
    }

    // Every panel on the page is about to be replaced, so every panel goes to
    // a skeleton before the tabs are reshuffled.
    function lpiShowAllSkeletons() {
        lpiSetCards(LPI_SUMMARY_CARDS, lpiSkelBar('lpi-skel-value'));
        lpiSetCards(LPI_PATIENT_CARDS, lpiSkelBar('lpi-skel-value'));
        Object.keys(LPI_SECTIONS).forEach(function (section) {
            lpiShowSectionSkeleton(section);
        });
        $('#patientsTable tbody').html(lpiSkelRows(5, 5));
    }

    function lpiChartDefaults() {
        Highcharts.setOptions({
            colors: ['#3c8dbc', '#00a65a', '#f39c12', '#8a9299', '#c0392b', '#605ca8'],
            chart: { style: { fontFamily: 'inherit' } },
            title: { style: { fontSize: '14px', fontWeight: '600' } },
            credits: { enabled: false }
        });
    }

    function lpiFilters() {
        var testValue = $('#testType').val() || 'all';
        var testType = testValue;
        var genericTestTypeId = 0;
        if (testValue.indexOf('generic-tests:') === 0) {
            testType = 'generic-tests';
            genericTestTypeId = parseInt(testValue.split(':')[1], 10) || 0;
        }
        return {
            testType: testType,
            genericTestTypeId: genericTestTypeId,
            dateRange: $('#dateRange').val(),
            grouping: $('#grouping').val(),
            labId: $('#labId').length ? ($('#labId').val() || '') : ''
        };
    }

    function lpiCacheKey(section) {
        return section + '|' + JSON.stringify(lpiFilters());
    }

    function lpiActiveSection() {
        return $('#lpiTabs li.active a').data('section');
    }

    function lpiApplyFilters() {
        lpiCache = {};
        lpiInFlight = {};
        lpiShowAllSkeletons();
        lpiToggleTabs();
        lpiRenderBasisNote();
        lpiLoadSummary();
        lpiLoadSection(lpiActiveSection());
    }

    // Each card states the date it is measured on next to the range that date
    // had to fall in. Registrations and tests are separate events on separate
    // dates, so a card that did not say which one it used would be ambiguous
    // the moment the number left the screen.
    function lpiRenderBasisNote() {
        var range = String(($('#dateRange').val() || '') ?? '').trim() || LPI_LABELS.allDates;
        $('#lpiBasisNote').text(LPI_LABELS.pageNote);

        function caption(what) {
            return '<strong>' + esc(what) + '</strong><br>' + esc(range);
        }

        $('#basisRegistered').html(caption(LPI_LABELS.basisRegistered));
        $('#basisTested').html(caption(LPI_LABELS.basisTested));
        $('#basisResulted').html(caption(LPI_LABELS.basisResulted));
        $('#basisAwaiting').html(caption(LPI_LABELS.basisAwaiting));
        $('#basisFailure').html(caption(LPI_LABELS.basisFailure));
        $('#basisRejection').html(caption(LPI_LABELS.basisRejection));
    }

    // All Tests shows only the overview; a single test shows everything else.
    function lpiToggleTabs() {
        var isAll = ($('#testType').val() === 'all');
        $('#lpiTabs .lpi-tab-all').toggle(isAll);
        $('#lpiTabs .lpi-tab-single').toggle(!isAll);
        var active = $('#lpiTabs li.active:visible');
        if (active.length === 0) {
            $('#lpiTabs li:visible').first().find('a').tab('show');
        }
    }

    function lpiPost(section, extra, done) {
        var data = $.extend({ section: section }, lpiFilters(), extra || {});
        lpiProgress(1);
        return $.ajax({
            url: '/reports/get-lab-performance-indicators.php',
            type: 'POST',
            dataType: 'json',
            data: data,
            success: done
        }).always(function () {
            lpiProgress(-1);
        });
    }

    function lpiLoadSection(section) {
        if (!section) { return; }
        if (section === 'patients') {
            lpiLoadPatients();
            return;
        }
        var key = lpiCacheKey(section);
        if (lpiCache[key]) {
            lpiRenderSection(section, lpiCache[key]);
            return;
        }
        if (lpiInFlight[key]) { return; }
        lpiInFlight[key] = true;
        lpiShowSectionSkeleton(section);
        latestOnly('section ' + section, lpiPost(section, null, function (json) {
            if (!json || json.error) {
                lpiClearSectionSkeleton(section);
                return;
            }
            lpiCache[key] = json;
            lpiRenderSection(section, json);
        })).fail(function (xhr, status) {
            if (status === 'abort') { return; }
            lpiClearSectionSkeleton(section);
        }).always(function () {
            delete lpiInFlight[key];
        });
    }

    function lpiRenderSection(section, json) {
        if (section === 'overview') { renderOverview(json.rows || []); }
        if (section === 'tat') { renderTat(json.rows || []); }
        if (section === 'volume') { renderVolume(json.rows || []); }
        if (section === 'failure') { renderFailure(json.rows || [], json.reasons || []); }
        if (section === 'rejection') { renderRejection(json.rows || [], json.reasons || []); }
    }

    // The headline cards always come from the same aggregates the overview
    // uses, so the numbers match across tabs.
    function lpiLoadSummary() {
        var f = lpiFilters();
        var section = 'overview';
        lpiSetCards(LPI_SUMMARY_CARDS, lpiSkelBar('lpi-skel-value'));
        latestOnly('summary', lpiPost(section, null, function (json) {
            // The endpoint catches its own exceptions and answers 200 with an
            // error payload, so a failure arrives here rather than in .fail().
            // Left unchecked it reads as rows: none, which the cards render as
            // a row of zeros indistinguishable from a period with no data.
            if (!json || json.error) {
                lpiSetCards(LPI_SUMMARY_CARDS, '--');
                return;
            }
            var rows = json.rows || [];
            if (f.testType !== 'all') {
                rows = rows.filter(function (r) { return r.testKey === f.testType; });
                if (f.testType === 'generic-tests' && f.genericTestTypeId > 0) {
                    rows = rows.filter(function (r) { return r.genericTestTypeId === f.genericTestTypeId; });
                }
            }
            var registered = 0, sampleTested = 0, resulted = 0, pending = 0;
            var failed = 0, outcomes = 0, rejected = 0;
            rows.forEach(function (r) {
                registered += r.registered; sampleTested += r.sampleTested;
                resulted += r.resulted; pending += r.testedPending;
                failed += r.failed; outcomes += r.outcomes; rejected += r.rejected;
            });

            $('#cardRegistered').text(registered.toLocaleString());
            $('#cardTested').text(sampleTested.toLocaleString());
            $('#cardResulted').text(resulted.toLocaleString());
            $('#cardAwaitingResult').text(pending.toLocaleString());

            var failureRate = outcomes > 0 ? (failed * 100 / outcomes) : null;
            var rejectionRate = registered > 0 ? (rejected * 100 / registered) : null;
            $('#cardFailure').text(failureRate === null ? '--' : failureRate.toFixed(2) + '%');
            $('#cardRejection').text(rejectionRate === null ? '--' : rejectionRate.toFixed(2) + '%');
            $('#cardFailureWrap').toggleClass('is-alert', failureRate !== null && failureRate > 5);
            $('#cardRejectionWrap').toggleClass('is-alert', rejectionRate !== null && rejectionRate > 5);
        })).fail(function (xhr, status) {
            if (status === 'abort') { return; }
            lpiSetCards(LPI_SUMMARY_CARDS, '--');
        });
    }

    function esc(value) {
        return $('<span>').text(value === null || value === undefined ? '' : String(value)).html();
    }

    // A rate is never the average of the rates above it: a month with three
    // samples would weigh as much as a month with three thousand. Every total
    // rate here is recomputed from the totalled numerator and denominator.
    function lpiRate(numerator, denominator) {
        return denominator > 0 ? (Math.round(numerator * 10000 / denominator) / 100) + '%' : null;
    }

    function lpiSum(rows, field) {
        return rows.reduce(function (carry, r) { return carry + (r[field] || 0); }, 0);
    }

    function buildTable(tableId, headers, rows, totals) {
        var html = '<thead><tr>';
        headers.forEach(function (h) { html += '<th>' + esc(h) + '</th>'; });
        html += '</tr></thead><tbody>';
        if (rows.length === 0) {
            html += '<tr><td colspan="' + headers.length + '" class="text-center text-muted">'
                + esc(LPI_LABELS.noData) + '</td></tr>';
        }
        rows.forEach(function (row) {
            html += '<tr>';
            row.forEach(function (cell) {
                html += '<td>' + (cell === null || cell === undefined || cell === '' ? '-' : esc(cell)) + '</td>';
            });
            html += '</tr>';
        });
        html += '</tbody>';
        // Under a single row the total is just that row again, so it is only
        // worth the space once there is something to add up.
        if (totals && rows.length > 1) {
            html += '<tfoot><tr>';
            totals.forEach(function (cell) {
                html += '<th>' + (cell === null || cell === undefined || cell === '' ? '' : esc(cell)) + '</th>';
            });
            html += '</tr></tfoot>';
        }
        $('#' + tableId).html(html);
    }

    function sumByPeriod(rows, fields) {
        var periods = [];
        var byPeriod = {};
        rows.forEach(function (r) {
            if (!byPeriod[r.period]) {
                byPeriod[r.period] = {};
                fields.forEach(function (f) { byPeriod[r.period][f] = 0; });
                periods.push(r.period);
            }
            fields.forEach(function (f) { byPeriod[r.period][f] += (r[f] || 0); });
        });
        return { periods: periods, byPeriod: byPeriod };
    }

    function renderOverview(rows) {
        buildTable('tableOverview',
            [LPI_LABELS.test, LPI_LABELS.registered, LPI_LABELS.sampleTested, LPI_LABELS.resulted,
            LPI_LABELS.awaiting, LPI_LABELS.manual, LPI_LABELS.interface, LPI_LABELS.fileImport,
            LPI_LABELS.unclassified, LPI_LABELS.failed, LPI_LABELS.failureRate,
            LPI_LABELS.retested, LPI_LABELS.retestRate,
            LPI_LABELS.rejected, LPI_LABELS.rejectionRate],
            rows.map(function (r) {
                return [r.testName, r.registered.toLocaleString(), r.sampleTested.toLocaleString(),
                r.resulted.toLocaleString(), r.testedPending.toLocaleString(),
                r.manual.toLocaleString(), r.interface.toLocaleString(), r.fileImport.toLocaleString(),
                r.unclassified.toLocaleString(), r.failed.toLocaleString(),
                r.failureRate === null ? null : r.failureRate + '%',
                r.retested.toLocaleString(),
                r.retestRate === null ? null : r.retestRate + '%',
                r.rejected.toLocaleString(),
                r.rejectionRate === null ? null : r.rejectionRate + '%'];
            }),
            [LPI_LABELS.total,
            lpiSum(rows, 'registered').toLocaleString(), lpiSum(rows, 'sampleTested').toLocaleString(),
            lpiSum(rows, 'resulted').toLocaleString(), lpiSum(rows, 'testedPending').toLocaleString(),
            lpiSum(rows, 'manual').toLocaleString(), lpiSum(rows, 'interface').toLocaleString(),
            lpiSum(rows, 'fileImport').toLocaleString(), lpiSum(rows, 'unclassified').toLocaleString(),
            lpiSum(rows, 'failed').toLocaleString(),
            lpiRate(lpiSum(rows, 'failed'), lpiSum(rows, 'outcomes')),
            lpiSum(rows, 'retested').toLocaleString(),
            lpiRate(lpiSum(rows, 'retested'), lpiSum(rows, 'outcomes')),
            lpiSum(rows, 'rejected').toLocaleString(),
            lpiRate(lpiSum(rows, 'rejected'), lpiSum(rows, 'registered'))]);

        Highcharts.chart('chartOverview', {
            chart: { type: 'column' },
            title: { text: "<?= _jsTranslate('Results by entry mode, per test'); ?>" },
            xAxis: { categories: rows.map(function (r) { return r.testName; }) },
            yAxis: { min: 0, title: { text: LPI_LABELS.resulted }, stackLabels: { enabled: true } },
            plotOptions: { column: { stacking: 'normal' } },
            series: [
                { name: LPI_LABELS.manual, data: rows.map(function (r) { return r.manual; }) },
                { name: LPI_LABELS.interface, data: rows.map(function (r) { return r.interface; }) },
                { name: LPI_LABELS.fileImport, data: rows.map(function (r) { return r.fileImport; }) },
                { name: LPI_LABELS.unclassified, data: rows.map(function (r) { return r.unclassified; }) }
            ]
        });
    }

    function renderTat(rows) {
        var stages = ['collectionToReceipt', 'receiptToTested', 'testedToPrinted',
            'testedToReleased', 'collectionToReleased'];
        buildTable('tableTat',
            [LPI_LABELS.period, LPI_LABELS.samples,
            LPI_LABELS.collectionToReceipt, LPI_LABELS.receiptToTested,
            LPI_LABELS.testedToPrinted, LPI_LABELS.testedToReleased,
            LPI_LABELS.collectionToReleased],
            rows.map(function (r) {
                return [r.period, r.samples.toLocaleString()].concat(stages.map(function (s) {
                    return r[s] === null ? null : r[s] + ' ' + LPI_LABELS.days + ' (n=' + r[s + 'N'].toLocaleString() + ')';
                }));
            }),
            // Each stage is averaged over the samples that actually reached
            // it, so the overall figure is weighted by those counts rather
            // than by how many periods happen to be on screen.
            [LPI_LABELS.total, lpiSum(rows, 'samples').toLocaleString()].concat(stages.map(function (s) {
                var days = 0, n = 0;
                rows.forEach(function (r) {
                    if (r[s] !== null && r[s + 'N'] > 0) {
                        days += r[s] * r[s + 'N'];
                        n += r[s + 'N'];
                    }
                });
                return n > 0
                    ? (Math.round(days * 100 / n) / 100) + ' ' + LPI_LABELS.days + ' (n=' + n.toLocaleString() + ')'
                    : null;
            })));

        Highcharts.chart('chartTat', {
            chart: { type: 'line' },
            title: { text: "<?= _jsTranslate('Average turnaround time in days'); ?>" },
            xAxis: { categories: rows.map(function (r) { return String(r.period); }) },
            yAxis: { min: 0, title: { text: LPI_LABELS.days } },
            series: stages.map(function (s) {
                return { name: LPI_LABELS[s], data: rows.map(function (r) { return r[s]; }) };
            })
        });
    }

    function renderVolume(rows) {
        buildTable('tableVolume',
            [LPI_LABELS.period, LPI_LABELS.lab, LPI_LABELS.registered, LPI_LABELS.sampleTested,
            LPI_LABELS.resulted, LPI_LABELS.awaiting, LPI_LABELS.manual, LPI_LABELS.interface,
            LPI_LABELS.fileImport, LPI_LABELS.unclassified],
            rows.map(function (r) {
                return [r.period, r.lab, r.registered.toLocaleString(), r.sampleTested.toLocaleString(),
                r.resulted.toLocaleString(), r.testedPending.toLocaleString(),
                r.manual.toLocaleString(), r.interface.toLocaleString(),
                r.fileImport.toLocaleString(), r.unclassified.toLocaleString()];
            }),
            [LPI_LABELS.total, '',
            lpiSum(rows, 'registered').toLocaleString(), lpiSum(rows, 'sampleTested').toLocaleString(),
            lpiSum(rows, 'resulted').toLocaleString(), lpiSum(rows, 'testedPending').toLocaleString(),
            lpiSum(rows, 'manual').toLocaleString(), lpiSum(rows, 'interface').toLocaleString(),
            lpiSum(rows, 'fileImport').toLocaleString(), lpiSum(rows, 'unclassified').toLocaleString()]);

        var agg = sumByPeriod(rows,
            ['registered', 'sampleTested', 'manual', 'interface', 'fileImport', 'unclassified']);

        // The stack is the results produced. The two lines are the separate
        // events that bracket them: samples registered and tests performed.
        // The gap between the lines is the spillover or the shortfall.
        var series = ['manual', 'interface', 'fileImport', 'unclassified'].map(function (f) {
            return {
                type: 'column',
                name: LPI_LABELS[f],
                data: agg.periods.map(function (p) { return agg.byPeriod[p][f]; })
            };
        });
        series.push({
            type: 'line',
            name: LPI_LABELS.registered,
            color: '#8a9299',
            dashStyle: 'ShortDash',
            data: agg.periods.map(function (p) { return agg.byPeriod[p].registered; })
        });
        series.push({
            type: 'line',
            name: LPI_LABELS.sampleTested,
            color: '#c0392b',
            data: agg.periods.map(function (p) { return agg.byPeriod[p].sampleTested; })
        });

        Highcharts.chart('chartVolume', {
            title: { text: "<?= _jsTranslate('Samples registered, tests performed, and results by entry mode'); ?>" },
            xAxis: { categories: agg.periods },
            yAxis: { min: 0, title: { text: LPI_LABELS.samples }, stackLabels: { enabled: true } },
            plotOptions: { column: { stacking: 'normal' } },
            series: series
        });
    }

    function renderFailure(rows, reasons) {
        buildTable('tableFailure',
            [LPI_LABELS.period, LPI_LABELS.lab, LPI_LABELS.outcomes, LPI_LABELS.failed, LPI_LABELS.failureRate,
            LPI_LABELS.retested, LPI_LABELS.retestRate],
            rows.map(function (r) {
                return [r.period, r.lab, r.tested.toLocaleString(), r.failed.toLocaleString(),
                r.failureRate === null ? null : r.failureRate + '%',
                r.retested.toLocaleString(),
                r.retestRate === null ? null : r.retestRate + '%'];
            }),
            [LPI_LABELS.total, '',
            lpiSum(rows, 'tested').toLocaleString(), lpiSum(rows, 'failed').toLocaleString(),
            lpiRate(lpiSum(rows, 'failed'), lpiSum(rows, 'tested')),
            lpiSum(rows, 'retested').toLocaleString(),
            lpiRate(lpiSum(rows, 'retested'), lpiSum(rows, 'tested'))]);

        var agg = sumByPeriod(rows, ['tested', 'failed']);
        Highcharts.chart('chartFailure', {
            title: { text: "<?= _jsTranslate('Failed tests and failure rate'); ?>" },
            xAxis: { categories: agg.periods },
            yAxis: [
                { min: 0, title: { text: LPI_LABELS.failed } },
                { min: 0, title: { text: LPI_LABELS.failureRate }, opposite: true }
            ],
            series: [
                {
                    type: 'column', name: LPI_LABELS.failed,
                    data: agg.periods.map(function (p) { return agg.byPeriod[p].failed; })
                },
                {
                    type: 'line', name: LPI_LABELS.failureRate, yAxis: 1,
                    data: agg.periods.map(function (p) {
                        var d = agg.byPeriod[p];
                        return d.tested > 0 ? Math.round(d.failed * 10000 / d.tested) / 100 : null;
                    })
                }
            ]
        });

        $('#failureReasonsWrap').toggle(reasons.length > 0);
        if (reasons.length > 0) {
            buildTable('tableFailureReasons', [LPI_LABELS.reason, LPI_LABELS.total],
                reasons.map(function (r) { return [r.reason, r.total.toLocaleString()]; }),
                [LPI_LABELS.total, lpiSum(reasons, 'total').toLocaleString()]);
        }
    }

    function renderRejection(rows, reasons) {
        buildTable('tableRejection',
            [LPI_LABELS.period, LPI_LABELS.lab, LPI_LABELS.received, LPI_LABELS.rejected, LPI_LABELS.rejectionRate],
            rows.map(function (r) {
                return [r.period, r.lab, r.received.toLocaleString(), r.rejected.toLocaleString(),
                r.rejectionRate === null ? null : r.rejectionRate + '%'];
            }),
            [LPI_LABELS.total, '',
            lpiSum(rows, 'received').toLocaleString(), lpiSum(rows, 'rejected').toLocaleString(),
            lpiRate(lpiSum(rows, 'rejected'), lpiSum(rows, 'received'))]);

        var agg = sumByPeriod(rows, ['received', 'rejected']);
        Highcharts.chart('chartRejection', {
            title: { text: "<?= _jsTranslate('Rejected samples and rejection rate'); ?>" },
            xAxis: { categories: agg.periods },
            yAxis: [
                { min: 0, title: { text: LPI_LABELS.rejected } },
                { min: 0, title: { text: LPI_LABELS.rejectionRate }, opposite: true }
            ],
            series: [
                {
                    type: 'column', name: LPI_LABELS.rejected,
                    data: agg.periods.map(function (p) { return agg.byPeriod[p].rejected; })
                },
                {
                    type: 'line', name: LPI_LABELS.rejectionRate, yAxis: 1,
                    data: agg.periods.map(function (p) {
                        var d = agg.byPeriod[p];
                        return d.received > 0 ? Math.round(d.rejected * 10000 / d.received) / 100 : null;
                    })
                }
            ]
        });

        $('#rejectionReasonsWrap').toggle(reasons.length > 0);
        if (reasons.length > 0) {
            buildTable('tableRejectionReasons', [LPI_LABELS.reason, LPI_LABELS.total],
                reasons.map(function (r) { return [r.reason, r.total.toLocaleString()]; }),
                [LPI_LABELS.total, lpiSum(reasons, 'total').toLocaleString()]);
            Highcharts.chart('chartRejectionReasons', {
                chart: { type: 'bar' },
                title: { text: "<?= _jsTranslate('Top rejection reasons'); ?>" },
                xAxis: { categories: reasons.slice(0, 10).map(function (r) { return r.reason; }) },
                yAxis: { min: 0, title: { text: LPI_LABELS.total } },
                legend: { enabled: false },
                series: [{ name: LPI_LABELS.total, data: reasons.slice(0, 10).map(function (r) { return r.total; }) }]
            });
        }
    }

    function lpiLoadPatients() {
        if (patientsTable !== null) {
            $('#patientsTable tbody').html(lpiSkelRows(5, 5));
            patientsTable.draw();
            return;
        }
        patientsTable = $('#patientsTable').DataTable({
            "autoWidth": false,
            "retrieve": true,
            "columns": [
                { "className": "center", "orderable": false },
                { "className": "center", "orderable": false },
                { "className": "center", "orderable": false },
                { "className": "center", "orderable": false },
                { "className": "center", "orderable": false }
            ],
            "order": [],
            "processing": true,
            "serverSide": true,
            "ajax": function (request, show) {
                var fields = listFields(request);
                lpiSetCards(LPI_PATIENT_CARDS, lpiSkelBar('lpi-skel-value'));
                fields.push({ "name": "section", "value": "patients" });
                var f = lpiFilters();
                Object.keys(f).forEach(function (k) {
                    fields.push({ "name": k, "value": f[k] });
                });
                lpiProgress(1);
                latestOnly('patients', $.ajax({
                    "dataType": 'json',
                    "type": "POST",
                    "url": "/reports/get-lab-performance-indicators.php",
                    "data": fields,
                    "complete": function () {
                        lpiProgress(-1);
                    },
                    "success": function (json) {
                        if (json && json.summary) {
                            var s = json.summary;
                            $('#cardRepeatPatients').text((s.repeatPatients || 0).toLocaleString());
                            $('#cardChangedPatients').text((s.changedPatients || 0).toLocaleString());
                            $('#cardIdentifierCoverage').text(
                                s.identifierCoverage === null ? '--' : s.identifierCoverage + '%');
                            $('#patientsCoverageNote').text(
                                "<?= _jsTranslate('Repeat visits can only be linked for samples that carry a patient identifier. Coverage below shows how much of the data that is.'); ?>");
                        } else {
                            lpiSetCards(LPI_PATIENT_CARDS, '--');
                        }
                        show(json);
                    },
                    "error": function (xhr, status) {
                        if (status === 'abort') { return; }
                        lpiSetCards(LPI_PATIENT_CARDS, '--');
                    }
                }));
            }
        });
    }

    function lpiExport(format) {
        var section = lpiActiveSection();
        lpiRunExport(section, format);
    }

    function lpiExportAll() {
        lpiRunExport('all', 'json');
    }

    function lpiRunExport(section, format) {
        var data = $.extend({ section: section, format: format }, lpiFilters());
        lpiProgress(1);
        // Runs in the background; progress shows in the navbar Exports menu and the
        // file downloads when ready, even if the user has moved to another page.
        IntelisExport.start('/reports/export-lab-performance-indicators.php', data, <?= json_encode(_translate("Lab Performance Indicators")) ?>).always(function () {
            lpiProgress(-1);
        });
    }

    // Named calendar months and quarters, so picking "November 2025" is one
    // click instead of paging a calendar back to it. The custom picker is
    // still there for anything these do not cover.
    function lpiDateRanges() {
        var ranges = {};
        var i, m;

        ranges["<?= _jsTranslate('This Month'); ?>"] = [moment().startOf('month'), moment()];
        for (i = 1; i <= 12; i++) {
            m = moment().subtract(i, 'month');
            ranges[m.format('MMMM YYYY')] = [m.clone().startOf('month'), m.clone().endOf('month')];
        }
        for (i = 1; i <= 4; i++) {
            m = moment().subtract(i, 'quarter');
            ranges['Q' + m.quarter() + ' ' + m.year()] = [m.clone().startOf('quarter'), m.clone().endOf('quarter')];
        }
        ranges["<?= _jsTranslate('Last 30 Days'); ?>"] = [moment().subtract(29, 'days'), moment()];
        ranges["<?= _jsTranslate('Last 12 Months'); ?>"] = [moment().subtract(12, 'month'), moment()];
        ranges["<?= _jsTranslate('This Year'); ?>"] = [moment().startOf('year'), moment()];

        m = moment().subtract(1, 'year');
        ranges[m.year()] = [m.clone().startOf('year'), m.clone().endOf('year')];
        m = moment().subtract(2, 'year');
        ranges[m.year()] = [m.clone().startOf('year'), m.clone().endOf('year')];

        return ranges;
    }

    $(document).ready(function () {
        lpiChartDefaults();

        $('#dateRange').daterangepicker({
            locale: {
                cancelLabel: "<?= _jsTranslate("Clear"); ?>",
                format: 'DD-MMM-YYYY',
                separator: ' to ',
            },
            showDropdowns: true,
            startDate: moment().startOf('year'),
            endDate: moment(),
            maxDate: moment(),
            ranges: lpiDateRanges()
        });

        $('#testType').mentat();
        if ($('#labId').length) {
            $('#labId').mentat({ allowClear: true, placeholder: "<?= _jsTranslate('-- All Labs --'); ?>" });
        }

        $('#lpiTabs a[data-toggle="tab"]').on('shown.bs.tab', function (e) {
            lpiLoadSection($(e.target).data('section'));
        });

        $('#testType').on('change', function () {
            lpiApplyFilters();
        });

        lpiToggleTabs();
        lpiRenderBasisNote();
        lpiLoadSummary();
        lpiLoadSection(lpiActiveSection());
    });
</script>
<?php
$pageLibraries = ['charts'];
require_once APPLICATION_PATH . '/footer.php';
