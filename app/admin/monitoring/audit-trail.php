<?php
// app/admin/monitoring/audit-trail.php

use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Registries\AppRegistry;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\AuditArchiveService;
use App\Services\AuditTriggerService;
use App\Services\AuditTrailViewService;


$title = _translate("Audit Trail");
require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var AuditArchiveService $auditArchiveService */
$auditArchiveService = ContainerRegistry::get(AuditArchiveService::class);

/** @var AuditTrailViewService $auditTrailView */
$auditTrailView = ContainerRegistry::get(AuditTrailViewService::class);

try {
    // Sanitized values from request object
    /** @var Psr\Http\Message\ServerRequestInterface $request */
    $request = AppRegistry::get('request');
    $_POST = _sanitizeInput($request->getParsedBody());

    $activeTests = TestsService::getActiveTests();

    // The test to search in; empty searches them all.
    $searchedTest = (string) ($_POST['testType'] ?? '');
    if (!in_array($searchedTest, $activeTests, true)) {
        $searchedTest = '';
    }
    $sampleCode = trim((string) ($_POST['sampleCode'] ?? ''));
    $searched = $sampleCode !== '';

    // Several labs can use the same Sample ID, each for its own sample, so the
    // ID typed may find more than one. The user then chooses which to open.
    $samples = $searched ? $auditTrailView->findSamples($searchedTest === '' ? $activeTests : [$searchedTest], $sampleCode) : [];
    $sample = AuditTrailViewService::chosenSample($samples, (string) ($_POST['uniqueId'] ?? ''));

    $refreshFailed = false;
    $rows = $testRows = $currentData = $columns = $changedColumns = $labels = [];
    $readable = $testRowsReadable = true;
    if ($sample !== null) {
        $testType = (string) $sample['test_type'];
        $uniqueId = (string) $sample['unique_id'];
        try {
            $auditArchiveService->archiveSample(
                $testType,
                (int) $sample['record_id'],
                (string) ($sample['sample_code'] ?: $sample['remote_sample_code'])
            );
        } catch (Throwable $e) {
            $refreshFailed = true;
            LoggerUtility::logError('ArchiveSample failed: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        }

        ['rows' => $rows, 'readable' => $readable] = $auditTrailView->history($testType, $uniqueId);
        ['rows' => $testRows, 'readable' => $testRowsReadable] = $auditTrailView->testRowsHistory($testType, $uniqueId);
        $currentData = $auditTrailView->currentData($testType, (int) $sample['record_id']);
        $labels = $auditTrailView->labels($testType, [...$rows, ...$testRows, $currentData]);

        // The table's own columns in their order, then any the history still
        // holds from before they were removed from the table.
        $columns = array_values(array_unique([
            ...array_column($auditArchiveService->getColumns($db, TestsService::getTestTableName($testType)), 'COLUMN_NAME'),
            ...array_diff(array_keys($rows[0] ?? []), AuditTrailViewService::REVISION_COLUMNS),
        ]));
        $changedColumns = AuditTrailViewService::changedColumns($rows);
    }

    $actionNames = [
        'insert' => _translate("Created"),
        'update' => _translate("Updated"),
        'delete' => _translate("Deleted"),
    ];
    $actionName = static fn(mixed $action): string => $actionNames[(string) $action] ?? ucfirst((string) $action);
    $when = static fn(mixed $date): string
        => (string) (DateUtility::humanReadableDateFormat((string) $date, true, null, true) ?? $date);
    // A stored value as people read it: "Accepted (7)" instead of 7.
    $show = static function (string $column, mixed $value) use ($labels, $when): string {
        $value = (string) $value;
        if (isset($labels[$column][$value])) {
            return $labels[$column][$value];
        }
        return match (1) {
            // Audit rows keep the fraction of a second, which is always zero.
            preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(\.0+)?$/', $value) => $when($value),
            preg_match('/^\d{4}-\d\d-\d\d$/', $value) => (string) (DateUtility::humanReadableDateFormat($value) ?? $value),
            default => $value,
        };
    };
    // Saved text holds < as &lt;, so it is decoded before it is escaped for the page.
    $text = static fn(mixed $value): string => htmlspecialchars(_plainText((string) $value));
    $diff = static function (string $from, string $to) use ($text): string {
        // Saved two ways, such as < and &lt;, but the same to a reader.
        if ($text($from) === $text($to)) {
            return $text($to) . ' <em class="text-muted">' . _htmlTranslate("(same text, saved differently)") . '</em>';
        }
        $html = '';
        if ($from !== '') {
            $html .= '<span class="audit-old">' . $text($from) . '</span> ';
        }
        return $html . ($to !== ''
            ? '<span class="audit-new">' . $text($to) . '</span>'
            : '<span class="audit-emptied">' . _htmlTranslate("(emptied)") . '</span>');
    };
    // What the browser needs to show stored values the same way in Compare Versions.
    $shownValues = [];
    foreach ($rows as $row) {
        foreach ($row as $column => $value) {
            $shown = _plainText($show((string) $column, $value));
            if ($shown !== (string) $value) {
                $shownValues[$column][(string) $value] = $shown;
            }
        }
    }
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
?>
    <style>
        .audit-old {
            text-decoration: line-through;
            color: #b71c1c;
            margin-right: 4px;
        }

        .audit-new {
            font-weight: bold;
            color: #2e7d32;
        }

        .audit-emptied {
            color: #757575;
            font-style: italic;
        }

        .audit-summary {
            display: flex;
            flex-wrap: wrap;
            gap: 10px 32px;
            margin: 0;
        }

        .audit-summary dt {
            font-weight: normal;
            color: #666;
            font-size: 12px;
        }

        .audit-summary dd {
            font-size: 15px;
            font-weight: bold;
            margin: 0;
        }

        .audit-columns {
            display: flex;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 8px;
            margin: 15px 0 8px;
        }

        .audit-option {
            font-weight: normal !important;
            margin-bottom: 15px;
        }

        .audit-columns .select2-container {
            flex: 1 1 400px;
        }

        .audit-revision {
            border-left: 3px solid #90a4ae;
            padding: 2px 0 2px 16px;
            margin: 0 0 22px 6px;
        }

        .audit-revision.insert {
            border-color: #2e7d32;
        }

        .audit-revision.update {
            border-color: #ef6c00;
        }

        .audit-revision.delete {
            border-color: #b71c1c;
        }

        .audit-revision h4 {
            margin: 0 0 8px;
            font-size: 15px;
        }

        .audit-revision h4 small {
            margin-left: 8px;
        }

        .audit-change {
            padding: 3px 0;
            overflow-wrap: anywhere;
        }

        .audit-field {
            font-weight: bold;
            margin-right: 6px;
        }

        #auditTable td,
        #testRowsAuditTable td {
            max-width: 360px;
            overflow-wrap: break-word;
        }

        .audit-cell-changed,
        .audit-row-changed {
            background-color: #fff3e0 !important;
        }

        #currentDataTable td,
        #comparisonResult td {
            overflow-wrap: anywhere;
        }

        .audit-scroll {
            overflow-x: auto;
        }
    </style>

    <div class="content-wrapper">
        <section class="content-header">
            <h1><em class="fa-solid fa-clock-rotate-left"></em> <?= _htmlTranslate("Audit Trail"); ?></h1>
            <ol class="breadcrumb">
                <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
                <li class="active"><?= _htmlTranslate("Audit Trail"); ?></li>
            </ol>
        </section>

        <section class="content">
            <div class="box">
                <form name="form1" action="audit-trail.php" method="post" id="searchForm" autocomplete="off">
                    <div class="box-body pageFilters">
                        <div class="row">
                            <div class="col-md-4 form-group">
                                <label for="sampleCode"><?= _htmlTranslate("Sample ID or Remote Sample ID"); ?> <span class="mandatory">*</span></label>
                                <input type="text" value="<?= _escapeRequestValue($sampleCode); ?>" name="sampleCode" id="sampleCode" class="form-control isRequired" title="<?= _htmlTranslate("Enter the Sample ID or Remote Sample ID"); ?>" placeholder="<?= _htmlTranslate("Sample ID or Remote Sample ID"); ?>" <?= $searched ? '' : 'autofocus'; ?>>
                            </div>
                            <div class="col-md-4 form-group">
                                <label for="testType"><?= _htmlTranslate("Test Type"); ?></label>
                                <select id="testType" name="testType" class="form-control" title="<?= _htmlTranslate("Test Type"); ?>">
                                    <option value=""><?= _htmlTranslate("All Tests"); ?></option>
                                    <?php foreach ($activeTests as $module) { ?>
                                        <option value="<?= _escapeRequestValue($module); ?>" <?= $searchedTest === $module ? 'selected' : ''; ?>>
                                            <?= htmlspecialchars(TestsService::getTestName($module)); ?>
                                        </option>
                                    <?php } ?>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label class="hidden-xs hidden-sm" style="display:block;">&nbsp;</label>
                                <input type="submit" value="<?= _htmlTranslate("Submit"); ?>" class="btn btn-success btn-sm" onclick="searchAgain();return false;">
                                <button type="button" class="btn btn-danger btn-sm" onclick="document.location.href = document.location"><?= _htmlTranslate('Reset'); ?></button>
                            </div>
                        </div>
                        <input type="hidden" name="uniqueId" id="uniqueId" value="">
                        <input type="hidden" name="shownColumns" id="shownColumns" value="<?= _escapeRequestValue((string) ($_POST['shownColumns'] ?? '')); ?>">
                    </div>
                </form>
            </div>

            <?php if (!$searched) { ?>
                <p class="text-center lead"><?= _htmlTranslate("Enter a Sample ID or Remote Sample ID to see its history."); ?></p>
            <?php } elseif ($samples === []) { ?>
                <div class="alert alert-warning" id="noSample"><?= _htmlTranslate("No sample with this ID was found."); ?></div>
            <?php } ?>

            <?php if (count($samples) > 1) { ?>
                <div class="box" id="sampleChooser">
                    <div class="box-body">
                        <h4><?= sprintf(_htmlTranslate("%d samples have this ID. Choose the one to open:"), count($samples)); ?></h4>
                        <div class="audit-scroll">
                            <table class="table table-bordered table-hover" aria-label="<?= _htmlTranslate("Samples with this ID"); ?>">
                                <thead>
                                    <tr>
                                        <th><?= _htmlTranslate("Test Type"); ?></th>
                                        <th><?= _htmlTranslate("Testing Lab"); ?></th>
                                        <th><?= _htmlTranslate("Facility"); ?></th>
                                        <th><?= _htmlTranslate("Sample ID"); ?></th>
                                        <th><?= _htmlTranslate("Remote Sample ID"); ?></th>
                                        <th><?= _htmlTranslate("Sample Collection Date"); ?></th>
                                        <th><?= _htmlTranslate("Result"); ?></th>
                                        <th><?= _htmlTranslate("Status"); ?></th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($samples as $match) {
                                        $isOpen = $sample !== null && $match['unique_id'] === $sample['unique_id']; ?>
                                        <tr class="<?= $isOpen ? 'info' : ''; ?>">
                                            <td><?= htmlspecialchars(TestsService::getTestName($match['test_type'])); ?></td>
                                            <td><strong><?= $text($match['lab_name']); ?></strong></td>
                                            <td><?= $text($match['facility_name']); ?></td>
                                            <td><?= $text($match['sample_code']); ?></td>
                                            <td><?= $text($match['remote_sample_code']); ?></td>
                                            <td><?= htmlspecialchars((string) DateUtility::humanReadableDateFormat($match['sample_collection_date'] ?? '')); ?></td>
                                            <td><?= $text($match['result']); ?></td>
                                            <td><?= $text($match['status_name']); ?></td>
                                            <td>
                                                <?php if ($isOpen) { ?>
                                                    <?= _htmlTranslate("Shown below"); ?>
                                                <?php } else { ?>
                                                    <button type="button" class="btn btn-primary btn-xs choose-sample" data-unique-id="<?= htmlspecialchars((string) $match['unique_id']); ?>"><?= _htmlTranslate("Open"); ?></button>
                                                <?php } ?>
                                            </td>
                                        </tr>
                                    <?php } ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            <?php } ?>

            <?php if ($sample !== null) { ?>
                <div class="box">
                    <div class="box-body">
                        <dl class="audit-summary" id="sampleSummary">
                            <?php foreach (
                                [
                                    _htmlTranslate("Test Type") => TestsService::getTestName($testType),
                                    _htmlTranslate("Sample ID") => $sample['sample_code'],
                                    _htmlTranslate("Remote Sample ID") => $sample['remote_sample_code'],
                                    _htmlTranslate("Testing Lab") => $sample['lab_name'],
                                    _htmlTranslate("Facility") => $sample['facility_name'],
                                    _htmlTranslate("Sample Collection Date") => DateUtility::humanReadableDateFormat($sample['sample_collection_date'] ?? ''),
                                    _htmlTranslate("Result") => $sample['result'],
                                    _htmlTranslate("Status") => $sample['status_name'],
                                ] as $label => $value
                            ) { ?>
                                <div>
                                    <dt><?= $label; ?></dt>
                                    <dd><?= (string) $value === '' ? '&ndash;' : $text($value); ?></dd>
                                </div>
                            <?php } ?>
                        </dl>
                    </div>
                </div>

                <?php if ($refreshFailed) { ?>
                    <div class="alert alert-warning"><?= _htmlTranslate("The latest changes could not be added to the history, so they may be missing below."); ?></div>
                <?php } ?>
                <?php if (!$readable || !$testRowsReadable) { ?>
                    <div class="alert alert-danger" id="historyUnreadable">
                        <?= _htmlTranslate("The history of this sample could not be read. Ask your system administrator to run this command on the server:"); ?>
                        <code>sudo intelis provision</code>
                    </div>
                <?php } ?>

                <div class="box">
                    <div class="box-body">
                        <?php if ($rows === []) { ?>
                            <?php if ($readable) { ?>
                                <p class="text-center lead" id="noHistory"><?= _htmlTranslate("No changes have been recorded for this sample."); ?></p>
                            <?php } ?>
                        <?php } else { ?>
                            <ul class="nav nav-tabs" role="tablist">
                                <li role="presentation" class="active">
                                    <a href="#tabTimeline" aria-controls="tabTimeline" role="tab" data-toggle="tab"><em class="fa-solid fa-clock"></em> <?= _htmlTranslate("Timeline View"); ?></a>
                                </li>
                                <li role="presentation">
                                    <a href="#tabTable" aria-controls="tabTable" role="tab" data-toggle="tab"><em class="fa-solid fa-table"></em> <?= _htmlTranslate("Table View"); ?></a>
                                </li>
                                <li role="presentation">
                                    <a href="#tabCompare" aria-controls="tabCompare" role="tab" data-toggle="tab"><em class="fa-solid fa-code-compare"></em> <?= _htmlTranslate("Compare Versions"); ?></a>
                                </li>
                            </ul>

                            <div class="audit-columns" id="columnPicker">
                                <select id="auditColumn" multiple="multiple" aria-label="<?= _htmlTranslate("Show only these columns"); ?>">
                                    <?php foreach ($columns as $column) { ?>
                                        <option value="<?= _escapeRequestValue($column); ?>"><?= htmlspecialchars(AuditTrailViewService::columnTitle($column)); ?></option>
                                    <?php } ?>
                                </select>
                                <button type="button" class="btn btn-default" id="showChangedColumns"><?= _htmlTranslate("Columns that changed"); ?></button>
                                <button type="button" class="btn btn-default" id="showAllColumns"><?= _htmlTranslate("All columns"); ?></button>
                            </div>

                            <label class="audit-option"><input type="checkbox" id="showTechnical"> <?= _htmlTranslate("Show technical changes, such as sync flags"); ?></label>

                            <div class="tab-content">
                                <div role="tabpanel" class="tab-pane active" id="tabTimeline">
                                    <p class="text-muted"><?= _htmlTranslate("Oldest first. Each revision lists only what changed in it: the new value in green, the value it replaced crossed out."); ?></p>
                                    <p class="text-muted" id="timelineHidden" style="display:none;"><span></span> <strong></strong></p>
                                    <?php foreach ($rows as $i => $row) {
                                        $previousRow = $rows[$i - 1] ?? null;
                                        $changes = AuditTrailViewService::mostImportantFirst($testType, AuditTrailViewService::changes($previousRow, $row));
                                        // Named only when this step saved the row: a sync keeps the last person's name.
                                        $savedBy = ($row['last_modified_datetime'] ?? '') !== ($previousRow['last_modified_datetime'] ?? '')
                                            ? ($labels['last_modified_by'][(string) ($row['last_modified_by'] ?? '')] ?? '') : '';
                                        $revision = (string) ($row['revision'] ?? ''); ?>
                                        <div class="audit-revision <?= htmlspecialchars((string) ($row['action'] ?? '')); ?>" data-revision="<?= htmlspecialchars($revision); ?>">
                                            <h4>
                                                <?= _htmlTranslate("Revision"); ?> <?= htmlspecialchars($revision); ?>: <?= htmlspecialchars($actionName($row['action'] ?? '')); ?>
                                                <small><?= $text($when($row['dt_datetime'] ?? '') . ($savedBy === '' ? '' : ', ' . $savedBy)); ?></small>
                                                <button type="button" class="btn btn-xs btn-default snapshot-btn" data-revision="<?= htmlspecialchars($revision); ?>">
                                                    <em class="fa-solid fa-download"></em> <?= _htmlTranslate("Export Snapshot at Revision"); ?> <?= htmlspecialchars($revision); ?>
                                                </button>
                                            </h4>
                                            <?php foreach ($changes as $change) {
                                                $technical = AuditTrailViewService::isTechnical($change['column'], $change['key'])
                                                    || $text($show($change['column'], $change['from'])) === $text($show($change['column'], $change['to'])); ?>
                                                <div class="audit-change <?= $technical ? 'is-technical' : ''; ?>" data-column="<?= htmlspecialchars($change['column']); ?>">
                                                    <span class="audit-field" title="<?= htmlspecialchars($change['column'] . ($change['key'] === '' ? '' : ' › ' . $change['key'])); ?>"><?= htmlspecialchars(AuditTrailViewService::changeTitle($change['column'], $change['key'])); ?>:</span>
                                                    <?= $change['key'] === ''
                                                        ? $diff($show($change['column'], $change['from']), $show($change['column'], $change['to']))
                                                        : $diff($change['from'], $change['to']); ?>
                                                    <?php if ($i > 0 && $change['from'] === '') { ?>
                                                        <em class="text-muted audit-was-empty" style="display:none;"><?= _htmlTranslate("(empty before)"); ?></em>
                                                    <?php } ?>
                                                </div>
                                            <?php } ?>
                                            <?php if (($row['action'] ?? '') === 'delete') { ?>
                                                <div class="audit-change"><strong><?= _htmlTranslate("The sample was deleted."); ?></strong></div>
                                            <?php } elseif ($changes === []) { ?>
                                                <div class="audit-change is-technical text-muted"><?= _htmlTranslate("No fields were changed in this revision."); ?></div>
                                            <?php } ?>
                                        </div>
                                    <?php } ?>
                                    <p class="text-muted" id="timelineEmpty" style="display:none;"><?= _htmlTranslate("Nothing to show with these choices."); ?></p>
                                </div>

                                <div role="tabpanel" class="tab-pane" id="tabTable">
                                    <p><button type="button" class="btn btn-default btn-sm" id="exportTable"><?= _htmlTranslate("Export To CSV"); ?></button></p>
                                    <table id="auditTable" class="table table-bordered table-striped table-hover" style="width:100%;" aria-label="<?= _htmlTranslate("Audit Trail"); ?>">
                                        <thead>
                                            <tr>
                                                <th><?= _htmlTranslate("Revision"); ?></th>
                                                <th><?= _htmlTranslate("Date"); ?></th>
                                                <th><?= _htmlTranslate("Action"); ?></th>
                                                <?php foreach ($columns as $column) { ?>
                                                    <th title="<?= htmlspecialchars($column); ?>"><?= htmlspecialchars(AuditTrailViewService::columnTitle($column)); ?></th>
                                                <?php } ?>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($rows as $i => $row) { ?>
                                                <tr>
                                                    <td><?= htmlspecialchars((string) ($row['revision'] ?? '')); ?></td>
                                                    <td style="white-space:nowrap;"><?= htmlspecialchars($when($row['dt_datetime'] ?? '')); ?></td>
                                                    <td><?= htmlspecialchars($actionName($row['action'] ?? '')); ?></td>
                                                    <?php foreach ($columns as $column) {
                                                        $value = (string) ($row[$column] ?? '');
                                                        $previous = $i > 0 ? (string) ($rows[$i - 1][$column] ?? '') : $value;
                                                        echo $value === $previous
                                                            ? '<td>' . $text($show($column, $value)) . '</td>'
                                                            : '<td class="audit-cell-changed">' . $diff($show($column, $previous), $show($column, $value)) . '</td>';
                                                    } ?>
                                                </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                </div>

                                <div role="tabpanel" class="tab-pane" id="tabCompare">
                                    <div class="row" style="margin-top:15px;">
                                        <?php foreach (['versionFrom' => _htmlTranslate("From Version"), 'versionTo' => _htmlTranslate("To Version")] as $id => $label) { ?>
                                            <div class="col-md-4 form-group">
                                                <label for="<?= $id; ?>"><?= $label; ?></label>
                                                <select id="<?= $id; ?>" class="form-control">
                                                    <?php
                                                    // Opens on the latest change: the revision before the last, and the last.
                                                    $selectedIndex = $id === 'versionTo' ? count($rows) - 1 : max(0, count($rows) - 2);
                                                    foreach ($rows as $i => $row) { ?>
                                                        <option value="<?= _escapeRequestValue($i); ?>" <?= $i === $selectedIndex ? 'selected' : ''; ?>>
                                                            <?= _htmlTranslate("Revision"); ?> <?= htmlspecialchars((string) ($row['revision'] ?? '')); ?>
                                                            (<?= htmlspecialchars($actionName($row['action'] ?? '') . ', ' . $when($row['dt_datetime'] ?? '')); ?>)
                                                        </option>
                                                    <?php } ?>
                                                </select>
                                            </div>
                                        <?php } ?>
                                        <div class="col-md-4 form-group">
                                            <label style="display:block;">&nbsp;</label>
                                            <label class="audit-option"><input type="checkbox" id="compareAll"> <?= _htmlTranslate("Also show fields that are the same"); ?></label>
                                        </div>
                                    </div>
                                    <div id="comparisonResult"></div>
                                </div>
                            </div>
                        <?php } ?>
                    </div>
                </div>

                <?php
                // The sample's per-test rows (TB, COVID-19 and Custom Tests) have their own
                // history, filed next to the sample's. Each test row is compared with its own
                // previous revision.
                if ($testRows !== []) {
                    $childTable = TestsService::getChildResultTable($testType)['table'];
                    $testRowKey = AuditTriggerService::EXTRA_AUDITED_TABLES[$childTable];
                    $testRowsColumns = array_values(array_unique([
                        ...array_column($auditArchiveService->getColumns($db, $childTable), 'COLUMN_NAME'),
                        ...array_diff(array_merge(...array_map(array_keys(...), $testRows)), AuditTrailViewService::REVISION_COLUMNS),
                    ]));
                    $previousByTest = [];
                ?>
                    <div class="box">
                        <div class="box-body">
                            <h4><?= _htmlTranslate("Tests History for Sample"); ?></h4>
                            <div class="audit-scroll">
                                <table id="testRowsAuditTable" class="table table-bordered table-striped table-hover" aria-label="<?= _htmlTranslate("Tests History for Sample"); ?>">
                                    <thead>
                                        <tr>
                                            <th><?= _htmlTranslate("Revision"); ?></th>
                                            <th><?= _htmlTranslate("Date"); ?></th>
                                            <th><?= _htmlTranslate("Action"); ?></th>
                                            <?php foreach ($testRowsColumns as $column) { ?>
                                                <th title="<?= htmlspecialchars((string) $column); ?>"><?= htmlspecialchars(AuditTrailViewService::columnTitle((string) $column)); ?></th>
                                            <?php } ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($testRows as $entry) {
                                            $testRowId = (string) ($entry[$testRowKey] ?? '');
                                            $previousEntry = $previousByTest[$testRowId] ?? $entry; ?>
                                            <tr>
                                                <td><?= htmlspecialchars((string) ($entry['revision'] ?? '')); ?></td>
                                                <td style="white-space:nowrap;"><?= htmlspecialchars($when($entry['dt_datetime'] ?? '')); ?></td>
                                                <td><?= htmlspecialchars($actionName($entry['action'] ?? '')); ?></td>
                                                <?php foreach ($testRowsColumns as $column) {
                                                    $value = (string) ($entry[$column] ?? '');
                                                    $previous = (string) ($previousEntry[$column] ?? '');
                                                    echo $value === $previous
                                                        ? '<td>' . $text($show($column, $value)) . '</td>'
                                                        : '<td class="audit-cell-changed">' . $diff($show($column, $previous), $show($column, $value)) . '</td>';
                                                } ?>
                                            </tr>
                                        <?php
                                            $previousByTest[$testRowId] = $entry;
                                        } ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php } ?>

                <?php require __DIR__ . '/partials/audit-trail-lab-copy.php'; ?>

                <div class="box">
                    <div class="box-body">
                        <h4><?= _htmlTranslate("Current Data for Sample"); ?></h4>
                        <div class="row" style="margin-bottom:10px;">
                            <div class="col-md-4">
                                <input type="search" id="currentDataFilter" class="form-control" placeholder="<?= _htmlTranslate("Find a column or value"); ?>" aria-label="<?= _htmlTranslate("Find a column or value"); ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="audit-option" style="padding-top:7px;"><input type="checkbox" id="currentDataEmpty"> <?= _htmlTranslate("Also show empty columns"); ?></label>
                            </div>
                        </div>
                        <table id="currentDataTable" class="table table-bordered table-striped table-condensed" aria-label="<?= _htmlTranslate("Current Data for Sample"); ?>">
                            <tbody>
                                <?php foreach ($currentData as $column => $value) {
                                    $isEmpty = (string) $value === ''; ?>
                                    <tr class="<?= $isEmpty ? 'is-empty' : ''; ?>" <?= $isEmpty ? 'style="display:none;"' : ''; ?>>
                                        <th scope="row" style="width:30%;" title="<?= htmlspecialchars((string) $column); ?>"><?= htmlspecialchars(AuditTrailViewService::columnTitle((string) $column)); ?></th>
                                        <td><?= $text($show((string) $column, $value)); ?></td>
                                    </tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php } ?>
        </section>
    </div>

    <script type="text/javascript">
        const auditRows = <?= json_encode($rows, $jsonFlags); ?>;
        const auditColumns = <?= json_encode($columns, $jsonFlags); ?>;
        const columnTitles = <?= json_encode((object) array_combine($columns, array_map(AuditTrailViewService::columnTitle(...), $columns)), $jsonFlags); ?>;
        const changedColumns = <?= json_encode($changedColumns, $jsonFlags); ?>;
        const technicalColumns = <?= json_encode(array_values(array_filter($columns, static fn(string $column): bool => AuditTrailViewService::isTechnical($column))), $jsonFlags); ?>;
        const auditLabels = <?= json_encode((object) $shownValues, $jsonFlags); ?>;
        const revisionColumns = <?= json_encode(AuditTrailViewService::REVISION_COLUMNS, $jsonFlags); ?>;
        // Revision, date and action stay visible whatever columns are chosen.
        const fixedColumns = 3;

        function auditValue(column, value) {
            value = value === null || value === undefined ? '' : String(value);
            return (auditLabels[column] && auditLabels[column][value]) || value;
        }

        // Saved text holds < > & as entities, as _plainText() on the server knows.
        function plainText(value) {
            const signs = {'&lt;': '<', '&gt;': '>', '&amp;': '&'};
            return typeof value === 'string' ? value.replace(/&(lt|gt|amp);/g, entity => signs[entity]) : value;
        }

        $(document).ready(function() {
            $('.choose-sample').on('click', function() {
                $('#uniqueId').val($(this).attr('data-unique-id'));
                $.blockUI();
                document.getElementById('searchForm').submit();
            });

            function filterCurrentData() {
                const wanted = $('#currentDataFilter').val().trim().toLowerCase();
                const withEmpty = $('#currentDataEmpty').is(':checked');
                $('#currentDataTable tr').each(function() {
                    const found = wanted === '' || $(this).text().toLowerCase().includes(wanted);
                    $(this).toggle(found && (withEmpty || !$(this).hasClass('is-empty')));
                });
            }
            $('#currentDataFilter').on('input', filterCurrentData);
            $('#currentDataEmpty').on('change', filterCurrentData);

            if (auditRows.length === 0) {
                return;
            }

            const table = $('#auditTable').DataTable({
                dom: 't',
                scrollX: true,
                paging: false,
                ordering: false
            });

            function saveCsv(filename, lines) {
                if (typeof window.csvDownload !== 'function') {
                    alert(<?= json_encode(_translate('CSV export is not available on this page. Reload the page and try again.'), $jsonFlags); ?>);
                    return;
                }
                window.csvDownload(filename, lines);
            }

            // The columns on show, each with its value in that revision and not the value before it.
            $('#exportTable').on('click', function() {
                const columns = table.columns(':visible').indexes().toArray();
                const cellText = function(cell) {
                    const copy = $(cell).clone();
                    copy.find('.audit-old, .audit-emptied, .text-muted').remove();
                    return copy.text().trim();
                };
                saveCsv(<?= _jsEscape('AuditTrailSample-' . $sampleCode . '.csv'); ?>, [
                    columns.map(index => $(table.column(index).header()).text().trim()),
                    ...table.rows().indexes().toArray().map(row => columns.map(index => cellText(table.cell(row, index).node())))
                ]);
            });

            function showTableColumns(shown) {
                table.columns().every(function(index) {
                    this.visible(index < fixedColumns || shown.includes(auditColumns[index - fixedColumns]), false);
                });
                table.columns.adjust();
            }

            // A column the user picked is shown even when it is a technical one.
            function filterTimeline() {
                const chosen = picker.val();
                const technical = $('#showTechnical').is(':checked');
                let any = false;
                const hidden = [];
                $('#tabTimeline .audit-revision').each(function() {
                    let here = false;
                    $(this).find('.audit-change').each(function() {
                        const match = chosen.length ?
                            chosen.includes($(this).attr('data-column')) :
                            technical || !$(this).hasClass('is-technical');
                        $(this).toggle(match);
                        here = here || match;
                    });
                    $(this).toggle(here);
                    any = any || here;
                    if (!here) {
                        hidden.push($(this).attr('data-revision'));
                    }
                });
                // Asked about one column, a value with nothing crossed out needs its reason.
                $('#tabTimeline .audit-was-empty').toggle(chosen.length > 0);
                // Says why the revision numbers skip.
                $('#timelineHidden').toggle(any && hidden.length > 0);
                $('#timelineHidden span').text(chosen.length ?
                    <?= _jsEscape(_translate("Revisions not shown, where the chosen columns did not change:")); ?> :
                    <?= _jsEscape(_translate("Revisions not shown, with only technical changes or none:")); ?>);
                $('#timelineHidden strong').text(hidden.join(', '));
                $('#timelineEmpty').toggle(!any);
            }

            // While no column is picked, technical ones show only when asked for.
            function withoutTechnical(columns) {
                return $('#showTechnical').is(':checked') ?
                    columns :
                    columns.filter(column => !technicalColumns.includes(column));
            }

            // all: show every column, not only those that changed, while none are picked.
            function applyColumns(all) {
                const chosen = picker.val();
                $('#shownColumns').val(chosen.join(','));
                showTableColumns(chosen.length ? chosen : (all ? auditColumns : withoutTechnical(changedColumns)));
                filterTimeline();
                compareVersions();
            }

            let typedName = '';
            const picker = $('#auditColumn').mentat({
                placeholder: <?= json_encode(_translate("Show only these columns: type a name, such as result"), $jsonFlags); ?>,
                allowClear: true,
                // Found by its words or by its name in the database. A chosen column is not offered again.
                matcher: function(params, option) {
                    typedName = (params.term || '').trim().toLowerCase();
                    const name = (option.text + ' ' + option.id).toLowerCase();
                    const fits = typedName.split(/\s+/).every(word => name.includes(word));
                    return fits && !option.element.selected ? option : null;
                },
                // A quick Enter takes the first row: the exact name, then the names that start with the text.
                sorter: function(options) {
                    const place = option => Math.min(...[option.text, option.id].map(function(name) {
                        name = String(name).toLowerCase();
                        return name === typedName ? 0 : (name.startsWith(typedName) ? 1 : 2);
                    }));
                    return options.sort((a, b) => place(a) - place(b));
                }
            }).on('change', function() {
                applyColumns(false);
            });

            // Sets the picker alone: the caller draws the page.
            function setPicked(columns) {
                picker.val(columns).trigger('change.select2');
            }
            $('#showChangedColumns').on('click', function() {
                setPicked([]);
                applyColumns(false);
            });
            $('#showAllColumns').on('click', function() {
                setPicked([]);
                applyColumns(true);
            });
            $('#showTechnical').on('change', function() {
                applyColumns(false);
            });

            // DataTables cannot measure its columns while the tab is hidden.
            $('a[href="#tabTable"]').on('shown.bs.tab', function() {
                table.columns.adjust();
            });
            // The two buttons are about the table alone.
            $('.nav-tabs a').on('shown.bs.tab', function() {
                $('#showChangedColumns, #showAllColumns').toggle($(this).attr('href') === '#tabTable');
            });
            $('#showChangedColumns, #showAllColumns').hide();

            function compareVersions() {
                const from = auditRows[$('#versionFrom').val()];
                const to = auditRows[$('#versionTo').val()];
                const chosen = picker.val();
                const same = $('#compareAll').is(':checked');
                const result = $('#comparisonResult').empty();
                const body = $('<tbody>');

                (chosen.length ? chosen : withoutTechnical(auditColumns)).forEach(function(column) {
                    const was = String(from[column] ?? '');
                    const is = String(to[column] ?? '');
                    // Saved two ways, such as < and &lt;, but the same to a reader.
                    const equal = auditValue(column, was) === auditValue(column, is);
                    if (equal && !same) {
                        return;
                    }
                    // Stored values are text, never markup.
                    $('<tr>').toggleClass('audit-row-changed', !equal).append(
                        $('<th scope="row">').attr('title', column).text(columnTitles[column]),
                        $('<td>').text(auditValue(column, was)),
                        $('<td>').text(auditValue(column, is))
                    ).appendTo(body);
                });

                if (!body.children().length) {
                    result.append($('<div class="alert alert-info">').text(<?= json_encode(_translate("No differences found between these revisions."), $jsonFlags); ?>));
                    return;
                }
                const revision = <?= json_encode(_translate("Revision"), $jsonFlags); ?>;
                result.append($('<table class="table table-bordered">').append(
                    $('<thead>').append($('<tr>').append(
                        $('<th style="width:24%;">').text(<?= json_encode(_translate("Field"), $jsonFlags); ?>),
                        $('<th style="width:38%;">').text(revision + ' ' + from.revision),
                        $('<th style="width:38%;">').text(revision + ' ' + to.revision)
                    )),
                    body
                ));
            }
            $('#versionFrom, #versionTo, #compareAll').on('change', compareVersions);

            // The columns picked before the last search are kept, when this test has them.
            const kept = $('#shownColumns').val().split(',').filter(column => auditColumns.includes(column));
            setPicked(kept);
            applyColumns(false);

            $(document).on('click', '.snapshot-btn', function() {
                const revision = $(this).attr('data-revision');
                const snapshot = auditRows.find(row => String(row.revision) === revision);

                const columns = revisionColumns.concat(auditColumns);
                saveCsv(
                    'Snapshot_Rev' + revision + '_' + <?= _jsEscape($sampleCode); ?> + '.csv',
                    [columns, columns.map(column => plainText(snapshot[column]))]
                );
            });
        });

        // A new search starts without the sample chosen in the last one.
        function searchAgain() {
            $('#uniqueId').val('');
            if (deforayValidator.init({
                    formId: 'searchForm'
                })) {
                $.blockUI();
                document.getElementById('searchForm').submit();
            }
        }
    </script>
<?php
} catch (Throwable $e) {
    LoggerUtility::logError(
        $e->getMessage(),
        [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'last_db_query' => $db->getLastQuery(),
            'last_db_error' => $db->getLastError(),
            'trace' => $e
        ]
    );
}

$pageLibraries = ['csv-download'];
require_once APPLICATION_PATH . '/footer.php';
