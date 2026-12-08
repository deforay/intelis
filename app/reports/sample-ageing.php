<?php

use App\Services\TestsService;
use App\Services\CommonService;
use App\Services\FacilitiesService;
use App\Registries\ContainerRegistry;

$title = _translate("Sample Ageing Report");
require_once APPLICATION_PATH . '/header.php';

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);

// The same gate the dashboard tabs use: a test is offered when the instance runs
// the module and the signed-in user's role covers it. Listing every module the
// build supports would offer tests this country does not do and this user cannot
// see.
$userModules = (array) ($_SESSION['modules'] ?? []);
$selectableTests = array_values(array_filter(
    TestsService::getActiveTests(),
    static fn(string $testKey): bool => in_array($testKey, $userModules, true)
));

// Recency is not a config module, so it never appears in getActiveTests(); the
// dashboard adds its tab off this setting and this does the same. It reads
// form_vl, so it is offered only to someone who already has VL.
if (!empty(SYSTEM_CONFIG['recency']['vlsync']) && in_array('vl', $userModules, true)) {
    $selectableTests[] = 'recency';
}

// The page's own privilege sits under the Reports resource, so a role can hold
// it while covering no test module at all. Say so rather than rendering an empty
// selector that reports an invalid test type on every search.
if ($selectableTests === []) {
    echo '<div class="content-wrapper"><section class="content"><div class="box"><div class="box-body">'
        . _htmlTranslate('No test modules are enabled for your account, so there is nothing to report on here.')
        . '</div></div></section></div>';
    require_once APPLICATION_PATH . '/footer.php';
    return;
}

// The module menus link here with the module preselected.
$preselectedTest = (string) ($_GET['t'] ?? '');
if (!in_array($preselectedTest, $selectableTests, true)) {
    $preselectedTest = $selectableTests[0] ?? '';
}

$testingLabs = $facilitiesService->getTestingLabs();

/** @var CommonService $commonService */
$commonService = ContainerRegistry::get(CommonService::class);
$partners = $commonService->getImplementationPartners() ?: [];

// The breakdown answers one of three questions. A sample at the facility has
// not reached a lab, so the facility holding it is the first question there,
// and each facility row names the labs it is sending to. Partner is worth its
// own view rather than a column on the lab table, because a lab draws from
// many collection sites and so from many partners: sixteen on one DRC lab.
$groupLabels = [
    'facility' => _translate('Collection Facility'),
    'lab' => _translate('Testing Lab'),
    'partner' => _translate('Implementing Partner'),
];

$stageLabels = [
    'atFacility' => _translate('At facility'),
    'atLab' => _translate('At lab, awaiting test'),
    'awaitingApproval' => _translate('Tested, awaiting approval'),
    'awaitingRelease' => _translate('Approved, awaiting release'),
    'released' => _translate('Released'),
];
// Shown under each stage name in the table, not just on hover: "awaiting
// release" in particular does not tell a reader what is actually missing.
$stageHints = [
    'atFacility' => _translate('Registered at the collection point. No lab has recorded receiving it'),
    'atLab' => _translate('A lab has the sample but has not tested it yet. Includes failed, on hold and reordered'),
    'awaitingApproval' => _translate('Tested. The result is waiting for someone to approve it'),
    'awaitingRelease' => _translate('Result is ready, but it has not been printed, sent or downloaded, so the facility may not have it'),
    'released' => _translate('Result was printed, sent to the facility, or downloaded by the facility system'),
];
$exitLabels = [
    'rejected' => _translate('Rejected'),
    'expired' => _translate('Expired'),
    'lost' => _translate('Lost or missing'),
    'cancelled' => _translate('Cancelled'),
];
?>
<style>
    /* Two panes: a plain list of stages on the left, and the stage picked
       from it on the right. A bordered table on each side read as two
       unrelated grids, and first-time readers did not see that one drives
       the other. */
    #sampleFlow .sf-panel-title {
        font-size: 15px;
        font-weight: 600;
        color: #444;
        margin: 0 0 4px;
    }

    #sampleFlow .sf-breakdown-hint {
        font-size: 13px;
        color: #5f6b75;
        margin: 0 0 10px;
    }

    #sampleFlow .sf-breakdown-hint>em {
        margin-right: 5px;
        color: #3c8dbc;
    }

    /* The stage list. A row is a button: name on the left, count on the
       right, a chevron pointing at the pane it opens. What a stage means is
       shown once, in the right pane, not under every name. */
    #sampleFlow .sf-stage-list {
        list-style: none;
        margin: 0;
        padding: 0;
        border-top: 1px solid #e4e8ec;
    }

    #sampleFlow .sf-stage-list>li {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 10px 12px;
        border-bottom: 1px solid #e4e8ec;
    }

    /* Each stage is a real button, so the keyboard and screen readers treat it
       as one. It takes the row's layout; its list item keeps only the border. */
    #sampleFlow .sf-stage-list>li.sf-item {
        padding: 0;
    }

    #sampleFlow .sf-row {
        display: flex;
        align-items: center;
        gap: 10px;
        width: 100%;
        padding: 10px 12px;
        border: 0;
        background: none;
        color: inherit;
        font: inherit;
        text-align: left;
        cursor: pointer;
    }

    #sampleFlow .sf-row:hover {
        background-color: #f0f6fb;
    }

    #sampleFlow .sf-row:focus-visible {
        outline: 2px solid #3c8dbc;
        outline-offset: -2px;
    }

    #sampleFlow .sf-row-label {
        flex: 1;
        min-width: 0;
    }

    #sampleFlow .sf-count {
        color: #3c8dbc;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
    }

    #sampleFlow .sf-go {
        width: 12px;
        font-size: 12px;
        color: #c3cad0;
    }

    #sampleFlow .sf-row:hover .sf-go {
        color: #3c8dbc;
    }

    /* Samples past 30 days, in amber under the name, only when there are any. */
    #sampleFlow .sf-old {
        display: block;
        font-size: 12px;
        color: #b26a00;
    }

    #sampleFlow .sf-old:empty {
        display: none;
    }

    #sampleFlow .sf-row.is-empty {
        cursor: default;
        color: #a6adb4;
    }

    #sampleFlow .sf-row.is-empty:hover {
        background-color: transparent;
    }

    #sampleFlow .sf-row.is-empty .sf-count {
        color: #a6adb4;
        font-weight: 400;
    }

    #sampleFlow .sf-row.is-empty .sf-go {
        visibility: hidden;
    }

    #sampleFlow .sf-row.is-active,
    #sampleFlow .sf-row.is-active:hover {
        background-color: #3c8dbc;
        color: #fff;
    }

    #sampleFlow .sf-row.is-active .sf-count,
    #sampleFlow .sf-row.is-active .sf-go,
    #sampleFlow .sf-row.is-active .sf-old {
        color: #fff;
    }

    #sampleFlow .sf-stage-list>li.sf-section {
        padding: 14px 12px 4px;
        font-size: 11px;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        color: #8a9299;
    }

    #sampleFlow .sf-stage-list>li.sf-total {
        font-weight: 600;
        border-bottom: 0;
        border-top: 2px solid #d5dce2;
        margin-top: -1px;
    }

    #sampleFlow .sf-stage-list>li.sf-total>span:last-child {
        padding-right: 22px;
        font-variant-numeric: tabular-nums;
    }

    /* The right pane, tied to the picked stage by the same blue. */
    #sampleFlow #sfBreakdown {
        border-left: 4px solid #3c8dbc;
        padding-left: 16px;
    }

    #sampleFlow .sf-breakdown-title {
        font-size: 18px;
        font-weight: 600;
        color: #1f5f8b;
    }

    #sampleFlow .sf-breakdown-title small {
        margin-left: 6px;
        font-size: 14px;
        font-weight: 400;
        color: #5f6b75;
    }

    #sampleFlow .sf-stage-desc {
        margin: 2px 0 12px;
        font-size: 13px;
        color: #5f6b75;
    }

    #sampleFlow .sf-statuses {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 4px 6px;
        margin: -4px 0 14px;
    }

    #sampleFlow .sf-statuses:empty {
        display: none;
    }

    #sampleFlow .sf-status-chip {
        cursor: pointer;
        font: inherit;
        font-size: 12px;
    }

    #sampleFlow .sf-status-chip:hover,
    #sampleFlow .sf-status-chip:focus-visible {
        border-color: #3c8dbc;
        color: #1f5f8b;
    }

    #sampleFlow .sf-status-chip.is-active {
        background-color: #3c8dbc;
        border-color: #3c8dbc;
        color: #fff;
    }

    #sampleFlow .sf-chip.is-mismatch {
        color: #8a5300;
        background-color: #fff4e0;
        border-color: #f0d29a;
    }

    #sampleFlow .sf-chip.is-mismatch.is-active {
        background-color: #b26a00;
        border-color: #b26a00;
        color: #fff;
    }

    #sampleFlow .sf-statuses-label {
        font-size: 12px;
        color: #8a9299;
        margin-right: 2px;
    }

    #sampleFlow .sf-groups {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 13px;
        color: #5f6b75;
    }

    #sampleFlow .sf-groups .btn.is-active {
        background-color: #3c8dbc;
        border-color: #367fa9;
        color: #fff;
        box-shadow: none;
    }

    #sampleFlow .sf-stage-note {
        display: block;
        margin-top: 2px;
        font-size: 12px;
        font-weight: 400;
        color: #8a9299;
    }

    #sampleFlow table.sf-table th {
        background-color: #f4f6f8;
        white-space: nowrap;
    }

    /* Counts sit next to what they count, not at the far edge of the page.
       Bootstrap's .table is width:100%, which stretches the label column and
       strands the numbers against the right margin, so these tables size to
       their content instead and stop at a readable width. */
    #sampleFlow table.sf-table {
        width: 100%;
        max-width: 640px;
    }

    #sampleFlow table.sf-table th.sf-num {
        width: 130px;
        text-align: right;
    }

    #sampleFlow table.sf-table td.num {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }

    #sampleFlow table.sf-table tfoot th {
        border-top: 2px solid #d5dce2;
        text-align: right;
    }

    /* The breakdown sits under a header that spans its column, so the table
       spans it too and the two edges line up. */
    #sampleFlow table#sfTable {
        max-width: none;
    }

    #sampleFlow .sf-stage-note em {
        margin-right: 4px;
        color: #b0b7bd;
    }

    /* A lab's instruments, one chip each. */
    #sampleFlow .sf-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
        margin-top: 5px;
    }

    #sampleFlow .sf-chip {
        display: inline-block;
        padding: 1px 8px;
        font-size: 11px;
        line-height: 16px;
        color: #4a5560;
        background-color: #eef2f5;
        border: 1px solid #dde3e8;
        border-radius: 10px;
        white-space: nowrap;
    }

    #sampleFlow .sf-chip.is-more {
        background-color: transparent;
        border-style: dashed;
        color: #8a9299;
        cursor: help;
    }

    /* Filters: labels above their fields, one wrapping row. */
    #sampleFlow .sf-filters {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        gap: 12px 16px;
        margin: 6px 0 22px;
        padding: 14px 16px;
        background-color: #f8fafb;
        border: 1px solid #e4e8ec;
        border-radius: 3px;
    }

    #sampleFlow .sf-filter {
        flex: 1 1 210px;
        max-width: 300px;
        min-width: 0;
    }

    #sampleFlow .sf-filter label {
        display: block;
        margin-bottom: 4px;
        font-size: 12px;
        font-weight: 600;
        color: #5a6570;
    }

    #sampleFlow .sf-filter .select2-container {
        width: 100% !important;
    }

    #sampleFlow .sf-filter-actions {
        flex: 0 0 auto;
    }

    /* Every breakdown row opens the samples behind it, and has to look like
       it does: a bare number gave no hint, and readers missed the listing
       entirely. The count reads as a link and the row lights up under the
       pointer. */
    #sampleFlow #sfTable tbody tr.sf-drill-row {
        cursor: pointer;
    }

    #sampleFlow #sfTable tbody tr.sf-drill-row:hover>td {
        background-color: #f4f8fb;
    }

    #sampleFlow #sfTable td.sf-drill {
        color: #3c8dbc;
        font-weight: 600;
        white-space: nowrap;
    }

    #sampleFlow #sfTable .sf-drill-icon {
        margin-left: 6px;
        font-size: 11px;
        opacity: 0.45;
    }

    #sampleFlow #sfTable tr.sf-drill-row:hover td.sf-drill {
        text-decoration: underline;
    }

    #sampleFlow #sfTable tr.sf-drill-row:hover .sf-drill-icon {
        opacity: 1;
    }

    #sampleFlow #sfTable tr.sf-drill-row.is-active>td {
        background-color: #d6e8f5;
        color: #1f5f8b;
        font-weight: 600;
    }

    #sampleFlow #sfTable tr.sf-drill-row.is-active>td:first-child {
        box-shadow: inset 4px 0 0 #3c8dbc;
    }

    /* A breakdown can run to hundreds of collection sites. It scrolls inside
       its own box with the heading and the total pinned, so the total and the
       column names never scroll out of sight. */
    #sampleFlow .sf-scroll {
        max-height: 560px;
        overflow-y: auto;
        border-bottom: 1px solid #e4e8ec;
    }

    #sampleFlow .sf-scroll table {
        margin-bottom: 0;
    }

    #sampleFlow .sf-scroll thead th {
        position: sticky;
        top: 0;
        z-index: 2;
        box-shadow: inset 0 -1px 0 #dde3e8;
    }

    #sampleFlow .sf-scroll tfoot th {
        position: sticky;
        bottom: 0;
        z-index: 2;
        background-color: #fff;
        box-shadow: inset 0 2px 0 #d5dce2;
    }

    #sampleFlow .sf-breakdown-tools {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 6px 8px;
    }

    #sampleFlow .sf-find {
        position: relative;
    }

    #sampleFlow .sf-find input {
        width: 240px;
        max-width: 100%;
        height: 24px;
        padding: 2px 8px 2px 24px;
        font-size: 12px;
    }

    #sampleFlow .sf-find em {
        position: absolute;
        left: 8px;
        top: 50%;
        transform: translateY(-50%);
        font-size: 11px;
        color: #a6adb4;
        pointer-events: none;
    }

    #sampleFlow .sf-find-count {
        margin-left: 6px;
        font-size: 11px;
        font-weight: 400;
        color: #8a9299;
    }

    #sampleFlow .sf-breakdown-actions {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 6px 12px;
    }

    #sampleFlow .sf-samples {
        margin-top: 22px;
        padding-top: 14px;
        border-top: 1px solid #e4e8ec;
    }

    #sampleFlow .sf-samples-head {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 8px;
    }

    #sampleFlow .sf-samples-title {
        font-size: 15px;
        font-weight: 600;
        color: #444;
    }

    #sampleFlow .sf-samples-title small {
        display: block;
        font-size: 12px;
        font-weight: 400;
        color: #8a9299;
        margin-top: 2px;
    }

    #sampleFlow #sfSamplesTable td.num {
        text-align: right;
        font-variant-numeric: tabular-nums;
    }

    #sampleFlow .sf-methodology {
        background-color: #f8fafb;
        border: 1px solid #e4e8ec;
        border-radius: 3px;
        padding: 12px 16px;
        margin: 0 0 15px;
        font-size: 12.5px;
        max-width: 980px;
    }

    #sampleFlow .sf-methodology dt {
        margin-top: 10px;
        color: #444;
    }

    #sampleFlow .sf-methodology dt:first-child {
        margin-top: 0;
    }

    #sampleFlow .sf-methodology dd {
        color: #5a6570;
        margin-left: 0;
    }

    #sampleFlow .sf-methodology ul {
        margin: 6px 0;
        padding-left: 18px;
    }

    /* One thin bar across the top of the window while a request is out. */
    #sfProgress {
        position: fixed;
        top: 0;
        left: 0;
        right: 0;
        height: 3px;
        z-index: 2000;
        overflow: hidden;
        display: none;
        pointer-events: none;
        background-color: #dfe6ec;
    }

    #sfProgress.is-active {
        display: block;
    }

    #sfProgress span {
        display: block;
        width: 35%;
        height: 100%;
        background-color: #3c8dbc;
        animation: sfProgressSlide 1.15s ease-in-out infinite;
    }

    @keyframes sfProgressSlide {
        0% { margin-left: -35%; }
        100% { margin-left: 100%; }
    }

    @media (prefers-reduced-motion: reduce) {
        #sfProgress span {
            width: 100%;
            animation: none;
        }
    }

    .daterangepicker .ranges ul {
        max-height: 320px;
        overflow-y: auto;
    }

    th {
        display: revert !important;
    }
</style>
<div class="content-wrapper" id="sampleFlow">
    <div id="sfProgress" aria-hidden="true"><span></span></div>
    <section class="content-header">
        <h1><em class="fa-solid fa-diagram-project"></em>
            <?= _htmlTranslate("Sample Ageing Report"); ?>
        </h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em>
                    <?= _htmlTranslate("Home"); ?>
                </a></li>
            <li class="active">
                <?= _htmlTranslate("Sample Ageing Report"); ?>
            </li>
        </ol>
    </section>

    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                <div class="box">
                    <div class="box-body">
                        <p class="text-muted" id="sf-description">
                            <?= _htmlTranslate('Where every sample registered in the period is right now, and how long it has been there.'); ?>
                            <a href="javascript:void(0);" onclick="$('#sfMethodology').slideToggle(150);">
                                <em class="fa-solid fa-circle-info"></em>
                                <?= _htmlTranslate('How is a sample placed in a stage?'); ?>
                            </a>
                        </p>

                        <div id="sfMethodology" class="sf-methodology" style="display:none;">
                            <dl>
                                <dt><?= _htmlTranslate('Which samples'); ?></dt>
                                <dd><?= _htmlTranslate('Every sample whose collection date falls in the selected range, or the date the request was created when no collection date was recorded. The stages and the exits together add up to all of them, so nothing registered goes uncounted.'); ?></dd>

                                <dt><?= _htmlTranslate('Stages'); ?></dt>
                                <dd>
                                    <?= _htmlTranslate('A sample is placed at the furthest point its recorded timestamps prove it reached, read from the workflow dates rather than the status alone. Status is only used for the exits, and for failed, on hold and reordered samples, which are back in the lab queue.'); ?>
                                    <ul>
                                        <li><strong><?= _htmlTranslate('At facility'); ?></strong>: <?= _htmlTranslate('registered, with no lab receipt recorded. Dispatch from the facility is not tracked, so a sample stays here until a lab records receiving it.'); ?></li>
                                        <li><strong><?= _htmlTranslate('At lab, awaiting test'); ?></strong>: <?= _htmlTranslate('received at a lab, not yet tested; also failed, on hold and reordered samples.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Tested, awaiting approval'); ?></strong>: <?= _htmlTranslate('a test date or a result is recorded, but the result is not yet approved.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Approved, awaiting release'); ?></strong>: <?= _htmlTranslate('the result is approved and ready, and nobody has printed it, sent it (by dispatch, e-mail or SMS), or had the facility system download it. Syncing to the central system does not count here, because a result arriving centrally is not the same as the facility receiving it. The result may still have been passed on by phone or on paper, which cannot be seen from here. A large number usually means results are reaching facilities in a way nobody is recording, rather than a delay in testing.'); ?></li>
                                        <li><strong><?= _htmlTranslate('Released'); ?></strong>: <?= _htmlTranslate('the result was printed (here or on the connected system), dispatched, e-mailed, sent by SMS, sent back to the system that requested it, or downloaded over the API. Any one of these counts, because a lab that e-mails results never prints or dispatches them.'); ?></li>
                                    </ul>
                                </dd>

                                <dt><?= _htmlTranslate('Age'); ?></dt>
                                <dd><?= _htmlTranslate('Days since the most recent milestone the sample reached: since lab receipt for a sample awaiting a test, since the test date for one awaiting approval, and so on. A sample that has sat 30 days at a lab shows as 30 days, whatever its collection date. Milestones dated in the future count as zero days.'); ?></dd>

                                <dt><?= _htmlTranslate('Breakdowns'); ?></dt>
                                <dd><?= _htmlTranslate('A stage can be broken down by collection facility, testing lab or implementing partner. At facility opens on the collection facility, with the labs its samples are assigned to listed under each one. The other stages open on the testing lab, with the instruments the lab used for this test in the selected period listed under each one, read from the results it recorded.'); ?></dd>

                                <dt><?= _htmlTranslate('Exits'); ?></dt>
                                <dd><?= _htmlTranslate('Rejected, expired, lost and cancelled samples are closed without a result. They are listed so the total adds up, and can be broken down like any stage.'); ?></dd>
                            </dl>
                        </div>

                        <div class="sf-filters pageFilters" role="search" aria-describedby="sf-description">
                            <div class="sf-filter">
                                <label for="testType"><?= _htmlTranslate('Test'); ?></label>
                                <select id="testType" class="form-control" style="width:100%;">
                                    <?php foreach ($selectableTests as $testKey) { ?>
                                        <option value="<?= htmlspecialchars($testKey, ENT_QUOTES); ?>" <?= $testKey === $preselectedTest ? 'selected="selected"' : ''; ?>>
                                            <?= htmlspecialchars(TestsService::getTestName($testKey), ENT_QUOTES); ?>
                                        </option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="sf-filter">
                                <label for="dateRange"><?= _htmlTranslate('Registered'); ?></label>
                                <input type="text" id="dateRange" class="form-control daterangefield" style="width:100%;" />
                            </div>
                            <?php if (!empty($testingLabs)) { ?>
                                <div class="sf-filter">
                                    <label for="labId"><?= _htmlTranslate('Testing Lab'); ?></label>
                                    <select id="labId" class="form-control" style="width:100%;">
                                        <option value=""><?= _htmlTranslate('-- All Labs --'); ?></option>
                                        <?php foreach ($testingLabs as $labId => $labName) { ?>
                                            <option value="<?= (int) $labId; ?>"><?= htmlspecialchars((string) $labName, ENT_QUOTES); ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            <?php } ?>
                            <?php if (!empty($partners)) { ?>
                                <div class="sf-filter">
                                    <label for="partnerId"><?= _htmlTranslate('Implementing Partner'); ?></label>
                                    <select id="partnerId" class="form-control" style="width:100%;">
                                        <option value=""><?= _htmlTranslate('-- All Implementing Partners --'); ?></option>
                                        <?php foreach ($partners as $partner) { ?>
                                            <option value="<?= (int) $partner['i_partner_id']; ?>"><?= htmlspecialchars((string) $partner['i_partner_name'], ENT_QUOTES); ?></option>
                                        <?php } ?>
                                    </select>
                                </div>
                            <?php } ?>
                            <div class="sf-filter-actions">
                                <button type="button" class="btn btn-success" onclick="sfApplyFilters();">
                                    <em class="fa-solid fa-magnifying-glass"></em>
                                    <?= _htmlTranslate('Search'); ?>
                                </button>
                            </div>
                        </div>


                        <div class="row">
                            <div class="col-md-4">
                                <div class="sf-panel-title"><?= _htmlTranslate('Stages'); ?></div>
                                <div class="sf-breakdown-hint">
                                    <em class="fa-solid fa-hand-pointer" aria-hidden="true"></em><?= _htmlTranslate('Pick a stage to see where its samples are.'); ?>
                                </div>
                                <ul class="sf-stage-list" id="sfStages" aria-describedby="sf-description">
                                    <?php foreach ($stageLabels as $stageKey => $label) { ?>
                                        <li class="sf-item"><button type="button" class="sf-row" data-stage="<?= $stageKey; ?>"
                                            onclick="sfSelectStage('<?= _jsStringEscape($stageKey); ?>');">
                                            <span class="sf-row-label">
                                                <?= htmlspecialchars($label, ENT_QUOTES); ?>
                                                <small class="sf-old" id="old-<?= $stageKey; ?>"></small>
                                            </span>
                                            <span class="sf-count" id="count-<?= $stageKey; ?>">&ndash;</span>
                                            <em class="fa-solid fa-chevron-right sf-go" aria-hidden="true"></em>
                                        </button></li>
                                    <?php } ?>
                                    <li class="sf-section"><?= _htmlTranslate('Closed without a result'); ?></li>
                                    <?php foreach ($exitLabels as $exitKey => $label) { ?>
                                        <li class="sf-item"><button type="button" class="sf-row" data-stage="<?= $exitKey; ?>"
                                            onclick="sfSelectStage('<?= _jsStringEscape($exitKey); ?>');">
                                            <span class="sf-row-label"><?= htmlspecialchars($label, ENT_QUOTES); ?></span>
                                            <span class="sf-count" id="count-<?= $exitKey; ?>">&ndash;</span>
                                            <em class="fa-solid fa-chevron-right sf-go" aria-hidden="true"></em>
                                        </button></li>
                                    <?php } ?>
                                    <li class="sf-total">
                                        <span class="sf-row-label"><?= _htmlTranslate('Registered in this period'); ?></span>
                                        <span id="foot-registered"></span>
                                    </li>
                                </ul>
                            </div>
                            <div class="col-md-8">
                                <div id="sfBreakdown" style="display:none;">
                                    <div class="sf-breakdown-title">
                                        <span id="sfBreakdownTitle"></span><small id="sfBreakdownTotal"></small>
                                    </div>
                                    <div class="sf-stage-desc" id="sfStageDesc"></div>
                                    <div class="sf-statuses" id="sfStageStatuses"></div>
                                    <div class="sf-breakdown-actions">
                                        <div class="sf-groups" id="sfGroups">
                                            <span><?= _htmlTranslate('Group by'); ?></span>
                                            <div class="btn-group btn-group-sm" role="group">
                                                <?php foreach ($groupLabels as $gKey => $gLabel) { ?>
                                                    <button type="button" class="btn btn-default" data-group="<?= $gKey; ?>"
                                                        onclick="sfSelectGroup('<?= _jsStringEscape($gKey); ?>');"><?= htmlspecialchars($gLabel, ENT_QUOTES); ?></button>
                                                <?php } ?>
                                            </div>
                                        </div>
                                        <div class="sf-breakdown-tools">
                                            <div class="sf-find" id="sfBreakdownFind" style="display:none;">
                                                <em class="fa-solid fa-magnifying-glass" aria-hidden="true"></em>
                                                <input type="search" id="sfBreakdownSearch" class="form-control" autocomplete="off" aria-controls="sfTable" />
                                            </div>
                                            <button type="button" class="btn btn-default btn-sm" onclick="sfDrill('', '');">
                                                <em class="fa-solid fa-list"></em>
                                                <?= _htmlTranslate('List every sample in this stage'); ?>
                                            </button>
                                        </div>
                                    </div>
                                    <div class="sf-breakdown-hint" style="margin-top:12px;">
                                        <em class="fa-solid fa-hand-pointer" aria-hidden="true"></em><?= _htmlTranslate('Click a row to list its samples.'); ?>
                                    </div>
                                    <div class="table-responsive sf-scroll" id="sfBreakdownScroll">
                                        <table class="table sf-table" id="sfTable" aria-describedby="sfBreakdownTitle">
                                            <thead>
                                                <tr>
                                                    <th id="sfGroupHeading"></th>
                                                    <th class="sf-num"><?= _htmlTranslate('Samples'); ?></th>
                                                </tr>
                                            </thead>
                                            <tbody></tbody>
                                            <tfoot>
                                                <tr>
                                                    <th style="text-align:left;"><?= _htmlTranslate('Total'); ?><small class="sf-find-count" id="sfBreakdownCount"></small></th>
                                                    <th id="foot-total"></th>
                                                </tr>
                                            </tfoot>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="sf-samples" id="sfSamples" style="display:none;">
                                <div class="sf-samples-head">
                                    <div class="sf-samples-title">
                                        <span id="sfSamplesTitle"></span>
                                        <small id="sfSamplesSubtitle"></small>
                                    </div>
                                    <div>
                                        <button type="button" class="btn btn-success btn-sm" onclick="sfExportSamples();">
                                            <em class="fa-solid fa-cloud-arrow-down"></em>
                                            <?= _htmlTranslate('Export to Excel'); ?>
                                        </button>
                                    </div>
                                </div>
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped" id="sfSamplesTable" aria-describedby="sfSamplesTitle">
                                        <thead>
                                            <tr>
                                                <?php foreach (\App\Services\SampleFlowService::sampleColumns() as $heading) { ?>
                                                    <th><?= htmlspecialchars($heading, ENT_QUOTES); ?></th>
                                                <?php } ?>
                                            </tr>
                                        </thead>
                                        <tbody></tbody>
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
    var SF_STAGES = <?= json_encode(array_keys($stageLabels)); ?>;
    var SF_EXITS = <?= json_encode(array_keys($exitLabels)); ?>;
    var SF_STAGE_LABELS = <?= json_encode(array_merge($stageLabels, $exitLabels), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var SF_EXPECTED_STATUSES = <?= json_encode(\App\Services\SampleFlowService::EXPECTED_STATUSES); ?>;
    var SF_STAGE_HINTS = <?= json_encode($stageHints, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var SF_GROUP_LABELS = <?= json_encode($groupLabels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var SF_SAMPLE_COLUMNS = <?= count(\App\Services\SampleFlowService::sampleColumns()); ?>;
    var SF_LABELS = {
        noData: "<?= _jsTranslate('No samples in this stage for the selected filters'); ?>",
        samplesIn: "<?= _jsTranslate('Samples: %s'); ?>",
        wholeStage: "<?= _jsTranslate('every %s'); ?>",
        instruments: "<?= _jsTranslate('Instruments: %s'); ?>",
        andMore: "<?= _jsTranslate('and %s more'); ?>",
        overDays: "<?= _jsTranslate('%s over 30 days'); ?>",
        samplesCount: "<?= _jsTranslate('%s samples'); ?>",
        testingLab: "<?= _jsTranslate('Testing lab: %s'); ?>",
        onSite: "<?= _jsTranslate('tests on site'); ?>",
        statusInApp: "<?= _jsTranslate('Status in the app'); ?>",
        listStatus: "<?= _jsTranslate('Click to list the samples with this status'); ?>",
        withStatus: "<?= _jsTranslate('Status: %s'); ?>",
        statusMismatch: "<?= _jsTranslate('This status does not match the stage. The dates or result of the sample place it here, so the status was probably not updated.'); ?>",
        showingOf: "<?= _jsTranslate('Showing %s of %s'); ?>",
        noMatch: "<?= _jsTranslate('No rows match the search'); ?>",
        search: {
            facility: "<?= _jsTranslate('Search facilities or labs'); ?>",
            lab: "<?= _jsTranslate('Search labs or instruments'); ?>",
            partner: "<?= _jsTranslate('Search partners'); ?>"
        },
        exportFailed: "<?= _jsTranslate('Unable to generate the export file'); ?>"
    };
    // How many instrument names fit under a lab name before the rest go on hover.
    var SF_LAB_INSTRUMENTS_SHOWN = 3;
    // A breakdown longer than this gets a search box.
    var SF_SEARCH_FROM = 10;

    var sfFlow = null;
    var sfStage = null;
    var sfGroup = 'lab';
    // Once the reader picks a grouping it holds across stages; until then each
    // stage opens on the one that answers it best.
    var sfGroupChosen = false;
    var sfRows = [];
    var sfPending = 0;
    // The cell currently listed: group key and age bucket within sfStage.
    var sfDrillSel = null;
    var sfSamplesTable = null;

    function sfProgress(delta) {
        sfPending = Math.max(0, sfPending + delta);
        $('#sfProgress').toggleClass('is-active', sfPending > 0);
    }

    // Safe in HTML text and in a quoted attribute alike: .html() leaves quotes
    // as they are, which would end an attribute value early.
    function esc(value) {
        return $('<div>').text(value === null || value === undefined ? '' : String(value)).html()
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function sfFilters() {
        return {
            testType: $('#testType').val(),
            dateRange: $('#dateRange').val(),
            labId: $('#labId').length ? ($('#labId').val() || '') : '',
            partnerId: $('#partnerId').length ? ($('#partnerId').val() || '') : ''
        };
    }

    function sfPost(section, extra, done) {
        var data = $.extend({ section: section }, sfFilters(), extra || {});
        sfProgress(1);
        return $.ajax({
            url: '/reports/get-sample-ageing.php',
            type: 'POST',
            dataType: 'json',
            data: data,
            success: done
        }).always(function () {
            sfProgress(-1);
        });
    }

    function sfApplyFilters() {
        sfFlow = null;
        sfCloseSamples();
        $('#sfBreakdown').hide();
        $('#sfStages .sf-row').removeClass('is-active');
        sfLoadFlow(function () {
            // Keep the reader on the stage they were looking at across a
            // filter change; otherwise open on the backlog.
            if (sfStage && (sfFlow[sfStage] || {}).total > 0) {
                sfSelectStage(sfStage);
            } else {
                sfSelectStage(sfDefaultStage());
            }
        });
    }

    // Samples received by a lab and not yet tested are the backlog somebody can
    // actually act on, so the page opens there rather than on whichever stage
    // happens to hold the most rows. Falls back to the busiest open stage when
    // nothing is waiting at a lab, so the page never opens on an empty table.
    function sfDefaultStage() {
        return ((sfFlow.atLab || {}).total || 0) > 0 ? 'atLab' : sfBusiestStage();
    }

    function sfBusiestStage() {
        var best = null;
        var bestCount = -1;
        SF_STAGES.forEach(function (stage) {
            if (stage === 'released') { return; }
            var count = (sfFlow[stage] || {}).total || 0;
            if (count > bestCount) {
                best = stage;
                bestCount = count;
            }
        });
        return best || 'atFacility';
    }

    function sfLoadFlow(done) {
        sfPost('flow', null, function (json) {
            if (!json || json.error || !json.flow) {
                return;
            }
            sfFlow = json.flow;
            sfRenderFlow();
            if (done) { done(); }
        });
    }

    function sfRenderFlow() {
        var registered = 0;

        SF_STAGES.forEach(function (stage) {
            var counts = sfFlow[stage] || { total: 0 };
            registered += counts.total;
            $('#count-' + stage).text(counts.total.toLocaleString());
            sfMarkRow(stage, counts.total);

            // The one age signal kept. Thirty days is the threshold that means
            // something programmatically, and on a wide window nearly every
            // open sample breaches it, so the count alone reads as a copy of
            // the one beside it. The share is what separates one stage from
            // another. The full age breakdown is deliberately not shown.
            var oldHere = (counts.b3 || 0) + (counts.b4 || 0);
            $('#old-' + stage).text(
                (stage !== 'released' && oldHere > 0) ? SF_LABELS.overDays.replace('%s', oldHere.toLocaleString()) : ''
            );
        });

        SF_EXITS.forEach(function (exit) {
            var total = (sfFlow[exit] || {}).total || 0;
            registered += total;
            $('#count-' + exit).text(total.toLocaleString());
            sfMarkRow(exit, total);
        });

        // Every stage and every exit together account for all of it.
        $('#foot-registered').text(registered.toLocaleString());
    }

    // A stage holding nothing is dimmed and stops responding to a click, so it
    // cannot open an empty breakdown.
    function sfMarkRow(stage, total) {
        $('#sfStages .sf-row[data-stage="' + stage + '"]').toggleClass('is-empty', total === 0);
    }

    function sfSelectStage(stage) {
        if (sfFlow && ((sfFlow[stage] || {}).total || 0) === 0) { return; }
        sfStage = stage;
        // A sample at the facility has not reached a lab, so the facility
        // holding it is the first question; everywhere else it is the lab.
        if (!sfGroupChosen) {
            sfGroup = stage === 'atFacility' ? 'facility' : 'lab';
        }
        sfCloseSamples();
        $('#sfStages .sf-row').removeClass('is-active');
        $('#sfStages .sf-row[data-stage="' + stage + '"]').addClass('is-active');
        sfLoadBreakdown();
    }

    // The statuses the rest of the app shows for the samples in this stage. A
    // stage is read off dates, so it can hold more than one.
    function sfRenderStatuses() {
        var statuses = (((sfFlow || {})[sfStage] || {}).statuses) || [];
        var expected = SF_EXPECTED_STATUSES[sfStage] || [];
        var chips = statuses.map(function (status) {
            var mismatch = expected.indexOf(status.id) === -1;
            var title = SF_LABELS.listStatus + (mismatch ? '\n' + SF_LABELS.statusMismatch : '');
            return '<button type="button" class="sf-chip sf-status-chip' + (mismatch ? ' is-mismatch' : '') + '"'
                + ' data-status="' + (status.id > 0 ? status.id : -1) + '" data-name="' + esc(status.name) + '"'
                + ' title="' + esc(title) + '">'
                + (mismatch ? '<em class="fa-solid fa-triangle-exclamation" aria-hidden="true"></em> ' : '')
                + esc(status.name) + ' <strong>' + status.total.toLocaleString() + '</strong></button>';
        }).join('');
        $('#sfStageStatuses').html(statuses.length === 0 ? ''
            : '<span class="sf-statuses-label">' + esc(SF_LABELS.statusInApp) + ':</span>' + chips);
    }

    function sfSelectGroup(group) {
        if (group === sfGroup || !SF_GROUP_LABELS[group]) { return; }
        sfGroup = group;
        sfGroupChosen = true;
        sfCloseSamples();
        sfLoadBreakdown();
    }

    function sfLoadBreakdown() {
        if (!sfStage) { return; }
        $('#sfBreakdownTitle').text(SF_STAGE_LABELS[sfStage] || sfStage);
        $('#sfBreakdownTotal').text(SF_LABELS.samplesCount.replace('%s', (((sfFlow || {})[sfStage] || {}).total || 0).toLocaleString()));
        $('#sfStageDesc').text(SF_STAGE_HINTS[sfStage] || '').toggle(!!SF_STAGE_HINTS[sfStage]);
        sfRenderStatuses();
        $('#sfGroupHeading').text(SF_GROUP_LABELS[sfGroup] || sfGroup);
        $('#sfGroups .btn').removeClass('is-active').attr('aria-pressed', 'false');
        $('#sfGroups .btn[data-group="' + sfGroup + '"]').addClass('is-active').attr('aria-pressed', 'true');
        $('#sfBreakdown').show();
        // A new list starts unsearched and scrolled to its worst row.
        $('#sfBreakdownSearch').val('').attr('placeholder', SF_LABELS.search[sfGroup] || '');
        $('#sfBreakdownScroll').scrollTop(0);
        $('#sfTable tbody').html('<tr><td colspan="2" class="text-center text-muted">&hellip;</td></tr>');
        sfPost('breakdown', { stage: sfStage, groupBy: sfGroup }, function (json) {
            sfRows = (json && json.rows) ? json.rows : [];
            sfRenderBreakdown();
        }).fail(function () {
            sfRows = [];
            sfRenderBreakdown();
        });
    }

    function sfRenderBreakdown() {
        var rows = sfRows.slice().sort(function (a, b) {
            return (b.total - a.total) || String(a.label).localeCompare(String(b.label));
        });
        var total = rows.reduce(function (sum, row) { return sum + row.total; }, 0);

        // The search narrows what is listed, never the total: the footer
        // always counts the whole stage, and says how much of it is showing.
        var query = sfNormalise($('#sfBreakdownSearch').val());
        var shown = query === '' ? rows : rows.filter(function (row) {
            return sfNormalise([row.label, row.labs || '', row.instruments || ''].join(' ')).indexOf(query) !== -1;
        });

        var html = '';
        shown.forEach(function (row) {
            var key = String(row.key === undefined || row.key === null ? '' : row.key);
            html += '<tr class="sf-drill-row" data-key="' + esc(key) + '" data-label="' + esc(row.label) + '">'
                + '<td>' + esc(row.label) + sfSubLine(row) + '</td>'
                + '<td class="num sf-drill">' + row.total.toLocaleString()
                + '<em class="fa-solid fa-chevron-right sf-drill-icon" aria-hidden="true"></em></td></tr>';
        });
        if (rows.length === 0) {
            html = '<tr><td colspan="2" class="text-center text-muted">' + esc(SF_LABELS.noData) + '</td></tr>';
        } else if (shown.length === 0) {
            html = '<tr><td colspan="2" class="text-center text-muted">' + esc(SF_LABELS.noMatch) + '</td></tr>';
        }
        $('#sfTable tbody').html(html);
        $('#foot-total').text(total.toLocaleString());
        $('#sfBreakdownFind').toggle(rows.length > SF_SEARCH_FROM);
        $('#sfBreakdownCount').text(query === '' ? '' : SF_LABELS.showingOf
            .replace('%s', shown.length.toLocaleString())
            .replace('%s', rows.length.toLocaleString()));
        sfMarkDrillCell();
    }

    // Case and accents ignored, so "sante" finds "CENTRE DE SANTE" and "Santé".
    function sfNormalise(value) {
        return String(value === null || value === undefined ? '' : value)
            .normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
    }

    // The line under a breakdown label: the labs a facility is sending to, or
    // the instruments a lab tested on in the period. Only the first few
    // instruments are shown, with the rest on hover, so a lab with a long list
    // does not push every row taller. A lab that tested nothing shows no line.
    function sfSubLine(row) {
        // A facility that is its own testing lab would otherwise list its own
        // name under itself, which read as a duplicate row.
        if (sfGroup === 'facility' && row.labs) {
            var labs = String(row.labs).split(', ').map(function (name) {
                return name === String(row.label) ? SF_LABELS.onSite : name;
            }).join(', ');
            return '<small class="sf-stage-note"><em class="fa-solid fa-flask"></em> '
                + esc(SF_LABELS.testingLab.replace('%s', labs)) + '</small>';
        }
        if (sfGroup === 'lab' && row.instruments) {
            var names = String(row.instruments).split(', ');
            var chips = names.slice(0, SF_LAB_INSTRUMENTS_SHOWN).map(function (name) {
                return '<span class="sf-chip">' + esc(name) + '</span>';
            }).join('');
            if (names.length > SF_LAB_INSTRUMENTS_SHOWN) {
                chips += '<span class="sf-chip is-more" title="' + esc(names.slice(SF_LAB_INSTRUMENTS_SHOWN).join(', ')) + '">'
                    + esc(SF_LABELS.andMore.replace('%s', names.length - SF_LAB_INSTRUMENTS_SHOWN)) + '</span>';
            }
            return '<div class="sf-chips">' + chips + '</div>';
        }
        return '';
    }

    // The instruments of the lab behind a breakdown key, for the listing title.
    function sfInstrumentsFor(groupKey) {
        if (sfGroup !== 'lab') { return ''; }
        var match = sfRows.filter(function (row) { return String(row.key) === String(groupKey); })[0];
        return match && match.instruments ? String(match.instruments) : '';
    }

    // The samples behind one count: an empty key lists the whole stage, a key
    // narrows to one breakdown row.
    function sfDrill(groupKey, label, statusId, statusName) {
        if (!sfStage) { return; }
        sfDrillSel = {
            stage: sfStage,
            groupBy: groupKey === '' && label === '' ? '' : sfGroup,
            groupKey: groupKey,
            bucket: '',
            label: label,
            statusId: statusId || 0
        };
        $('#sfStageStatuses .sf-status-chip').removeClass('is-active');
        if (statusId) {
            $('#sfStageStatuses .sf-status-chip[data-status="' + statusId + '"]').addClass('is-active');
        }
        sfMarkDrillCell();

        var stageLabel = SF_STAGE_LABELS[sfStage] || sfStage;
        $('#sfSamplesTitle').text(SF_LABELS.samplesIn.replace('%s', stageLabel));
        var subtitle = label !== ''
            ? (SF_GROUP_LABELS[sfDrillSel.groupBy] || '') + ': ' + label
            : SF_LABELS.wholeStage.replace('%s', stageLabel.toLowerCase());
        if (statusId) {
            subtitle += ' · ' + SF_LABELS.withStatus.replace('%s', statusName);
        }
        var instruments = label !== '' ? sfInstrumentsFor(groupKey) : '';
        if (instruments !== '') {
            subtitle += ' · ' + SF_LABELS.instruments.replace('%s', instruments);
        }
        $('#sfSamplesSubtitle').text(subtitle);
        $('#sfSamples').show();
        sfLoadSamples();
        document.getElementById('sfSamples').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    // Compared as attribute strings: jQuery's data() turns "16" into 16, so a
    // strict comparison against the string key never matched and the listed
    // row was never marked.
    function sfMarkDrillCell() {
        $('#sfTable tr.sf-drill-row').removeClass('is-active');
        if (!sfDrillSel || sfDrillSel.groupBy === '') { return; }
        $('#sfTable tr.sf-drill-row').filter(function () {
            return $(this).attr('data-key') === String(sfDrillSel.groupKey);
        }).addClass('is-active');
    }

    function sfCloseSamples() {
        sfDrillSel = null;
        $('#sfSamples').hide();
        $('#sfTable tr.sf-drill-row').removeClass('is-active');
        $('#sfStageStatuses .sf-status-chip').removeClass('is-active');
    }

    function sfDrillParams() {
        return $.extend({}, sfFilters(), {
            stage: sfDrillSel.stage,
            groupBy: sfDrillSel.groupBy,
            groupKey: sfDrillSel.groupKey,
            bucket: sfDrillSel.bucket,
            statusId: sfDrillSel.statusId || 0
        });
    }

    function sfLoadSamples() {
        if (sfSamplesTable !== null) {
            sfSamplesTable.fnDraw();
            return;
        }
        var columns = [];
        for (var i = 0; i < SF_SAMPLE_COLUMNS; i++) {
            columns.push({ "bSortable": false, "sClass": i === SF_SAMPLE_COLUMNS - 1 ? 'num' : '' });
        }
        sfSamplesTable = $('#sfSamplesTable').dataTable({
            "bJQueryUI": false,
            "bAutoWidth": false,
            "bInfo": true,
            "bRetrieve": true,
            "aoColumns": columns,
            "aaSorting": [],
            "bProcessing": true,
            "bServerSide": true,
            "sAjaxSource": "/reports/get-sample-ageing.php",
            "fnServerData": function (sSource, aoData, fnCallback) {
                if (!sfDrillSel) { return; }
                aoData.push({ "name": "section", "value": "samples" });
                var p = sfDrillParams();
                Object.keys(p).forEach(function (k) {
                    aoData.push({ "name": k, "value": p[k] });
                });
                sfProgress(1);
                $.ajax({
                    "dataType": 'json',
                    "type": "POST",
                    "url": sSource,
                    "data": aoData,
                    "complete": function () { sfProgress(-1); },
                    "success": fnCallback
                });
            }
        });
    }

    function sfExportSamples() {
        if (!sfDrillSel) { return; }
        // Runs in the background; progress shows in the navbar Exports menu and the
        // file downloads when ready, even if the user has moved to another page.
        IntelisExport.start('/reports/get-sample-ageing.php', $.extend({ section: 'export' }, sfDrillParams()), <?= json_encode(_translate("Sample Ageing Export")) ?>);
    }

    // The same presets the clinic reports offer, so a reader moving between the
    // two picks the same period the same way. The labels are translated here;
    // the clinic pages still carry theirs in English.
    function sfDateRanges() {
        var ranges = {};
        ranges["<?= _jsTranslate('Today'); ?>"] = [moment(), moment()];
        ranges["<?= _jsTranslate('Yesterday'); ?>"] = [moment().subtract(1, 'days'), moment().subtract(1, 'days')];
        ranges["<?= _jsTranslate('Last 7 Days'); ?>"] = [moment().subtract(6, 'days'), moment()];
        ranges["<?= _jsTranslate('This Month'); ?>"] = [moment().startOf('month'), moment().endOf('month')];
        ranges["<?= _jsTranslate('Last Month'); ?>"] = [moment().subtract(1, 'month').startOf('month'), moment().subtract(1, 'month').endOf('month')];
        ranges["<?= _jsTranslate('Last 30 Days'); ?>"] = [moment().subtract(29, 'days'), moment()];
        ranges["<?= _jsTranslate('Last 90 Days'); ?>"] = [moment().subtract(89, 'days'), moment()];
        ranges["<?= _jsTranslate('Last 120 Days'); ?>"] = [moment().subtract(119, 'days'), moment()];
        ranges["<?= _jsTranslate('Last 180 Days'); ?>"] = [moment().subtract(179, 'days'), moment()];
        ranges["<?= _jsTranslate('Last 12 Months'); ?>"] = [moment().subtract(12, 'month').startOf('month'), moment().endOf('month')];
        ranges["<?= _jsTranslate('Last 18 Months'); ?>"] = [moment().subtract(18, 'month').startOf('month'), moment().endOf('month')];
        ranges["<?= _jsTranslate('Last 24 Months'); ?>"] = [moment().subtract(24, 'month').startOf('month'), moment().endOf('month')];
        ranges["<?= _jsTranslate('Last 30 Months'); ?>"] = [moment().subtract(30, 'month').startOf('month'), moment().endOf('month')];
        ranges["<?= _jsTranslate('Previous Year'); ?>"] = [moment().subtract(1, 'year').startOf('year'), moment().subtract(1, 'year').endOf('year')];
        ranges["<?= _jsTranslate('Current Year To Date'); ?>"] = [moment().startOf('year'), moment()];
        return ranges;
    }

    $(document).ready(function () {
        // A stuck sample is old by definition, so the window opens wide.
        $('#dateRange').daterangepicker({
            locale: {
                cancelLabel: "<?= _jsTranslate("Clear"); ?>",
                format: 'DD-MMM-YYYY',
                separator: ' to ',
            },
            showDropdowns: true,
            alwaysShowCalendars: true,
            // A stuck sample is old by definition, so this one opens wider than
            // the clinic reports do rather than on their 28 days.
            startDate: moment().subtract(12, 'month'),
            endDate: moment(),
            minDate: moment('2013-01-01'),
            maxDate: moment(),
            ranges: sfDateRanges()
        });
        $('#dateRange').on('cancel.daterangepicker', function () {
            $(this).val('');
        });

        $('#testType').select2();
        if ($('#labId').length) {
            $('#labId').select2({ allowClear: true, placeholder: "<?= _jsTranslate('-- All Labs --'); ?>" });
        }
        if ($('#partnerId').length) {
            $('#partnerId').select2({ allowClear: true, placeholder: "<?= _jsTranslate('-- All Implementing Partners --'); ?>" });
        }
        $('#testType').on('change', function () {
            sfApplyFilters();
        });

        // A status chip lists the samples of the stage that carry that status.
        $('#sfStageStatuses').on('click', '.sf-status-chip', function () {
            sfDrill('', '', parseInt($(this).attr('data-status'), 10), $(this).attr('data-name'));
        });

        $('#sfTable').on('click', 'tr.sf-drill-row', function () {
            sfDrill(String($(this).attr('data-key')), String($(this).attr('data-label')));
        });

        $('#sfBreakdownSearch').on('input', function () {
            sfRenderBreakdown();
            $('#sfBreakdownScroll').scrollTop(0);
        });

        sfApplyFilters();
    });
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
