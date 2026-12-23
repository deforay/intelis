<?php

use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\LabCapabilityService;
use App\Registries\ContainerRegistry;
use App\Services\GeoLocationsService;
use App\Services\STS\MetadataTokenGate;
use App\Services\STS\TokensService;

$title = _translate("Lab Sync Status");
require_once APPLICATION_PATH . '/header.php';

/** @var DatabaseService $db */
$db = ContainerRegistry::get(DatabaseService::class);

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

$isSTS = $general->isSTSInstance();
$canQueue = $isSTS && _isAllowed('/admin/monitoring/queue-lis-command.php');
$canCancel = $isSTS && _isAllowed('/admin/monitoring/cancel-lis-command.php');
$showActions = $isSTS && ($canQueue || $canCancel);
// Same count as get-sync-status.php: five columns, the backup column on an STS,
// and the command plane and actions where they are shown.
$syncColspan = 5 + ($isSTS ? 1 : 0) + ($showActions ? 2 : 0);
$canViewHistory = $isSTS && _isAllowed('/admin/monitoring/lis-command-history.php');
// Labs whose release sends no STS token: while any is active, the shared
// settings still go without one. See MetadataTokenGate.
$labsWithoutToken = $isSTS ? ContainerRegistry::get(MetadataTokenGate::class)->activeLabsWithoutToken() : 0;
// Labs the STS refused a token since their last sync: each needs a setup key.
$labsNeedingSetupKey = $isSTS ? ContainerRegistry::get(TokensService::class)->labsNeedingSetupKey() : [];

/** @var FacilitiesService $facilitiesService */
$facilitiesService = ContainerRegistry::get(FacilitiesService::class);
$labNameList = $facilitiesService->getTestingLabs();

/** @var GeoLocationsService $geolocationService */
$geolocationService = ContainerRegistry::get(GeoLocationsService::class);
$stateNameList = $geolocationService->getProvinces("yes");

?>
<style>
    .select2-selection__choice {
        color: black !important;
    }

    th {
        display: revert !important;
    }

    .red {
        background: linear-gradient(135deg, #f8d7da 0%, #f5c6cb 100%) !important;
        border-left: 4px solid #dc3545 !important;
    }

    .green {
        background: linear-gradient(135deg, #d4edda 0%, #c3e6cb 100%) !important;
        border-left: 4px solid #28a745 !important;
    }

    .yellow {
        background: linear-gradient(135deg, #fff3cd 0%, #ffeaa7 100%) !important;
        border-left: 4px solid #ffc107 !important;
    }

    /* Never synced. Left plain so the rows that need attention stand out
       against it: on this fleet these are the majority, and tinting the
       majority is the same as tinting nothing. */
    .never {
        background: #fff !important;
        border-left: 4px solid #9aa0a6 !important;
    }

    .center {
        text-align: center;
    }

    #syncStatusTable tr:hover {
        cursor: pointer;
        background: #eee !important;
    }

    /* Enhanced sync status indicators */
    .sync-indicator {
        display: inline-block;
        width: 8px;
        height: 8px;
        border-radius: 50%;
        margin-right: 5px;
    }

    .green-indicator {
        background-color: #28a745;
        box-shadow: 0 0 0 2px rgba(40, 167, 69, 0.3);
    }

    .yellow-indicator {
        background-color: #ffc107;
        box-shadow: 0 0 0 2px rgba(255, 193, 7, 0.3);
    }

    .red-indicator {
        background-color: #dc3545;
        box-shadow: 0 0 0 2px rgba(220, 53, 69, 0.3);
    }

    /* Never synced: grey, and deliberately not red. It is a lab that was
       registered and never brought up, not one that broke — and when most of
       the fleet is in this state, colouring it as an emergency hides the few
       labs that genuinely did break. */
    .never-indicator {
        background-color: #9aa0a6;
        box-shadow: 0 0 0 2px rgba(154, 160, 166, 0.3);
    }

    /* Command-plane chips.
       Muted background with a coloured dot, rather than a saturated fill: two
       filled labels stacked read as one alarming block, and at fleet scale the
       column became a wall of red that carried less information than a single
       dot would. The dot holds the state, the text stays legible, and the chip
       is sized to its content instead of filling the cell. */
    .plane-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
        justify-content: center;
        margin-top: 3px;
    }

    .plane-chip {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        white-space: nowrap;
        font-size: 11px;
        line-height: 1;
        padding: 4px 8px;
        border-radius: 10px;
        border: 1px solid transparent;
        color: #3c4043;
        background: #f1f3f4;
    }

    .plane-chip b {
        font-weight: 600;
    }

    .plane-dot {
        width: 6px;
        height: 6px;
        border-radius: 50%;
        background: currentColor;
        flex: 0 0 6px;
    }

    /* Fresh — both loops reporting inside the expected window. */
    .plane-ok {
        background: #e6f4ea;
        border-color: #ceead6;
        color: #137333;
    }

    /* Late — a few minutes behind. Normal enough not to alarm, visible enough
       to notice, and previously indistinguishable from nine weeks dead. */
    .plane-late {
        background: #fef7e0;
        border-color: #feefc3;
        color: #b06000;
    }

    /* Stopped — reported once and then stopped. This is the actionable one. */
    .plane-stale {
        background: #fce8e6;
        border-color: #fad2cf;
        color: #c5221f;
    }

    /* Never reported. Grey, because nothing has regressed. */
    .plane-never {
        background: #f1f3f4;
        border-color: #e0e3e6;
        color: #5f6368;
    }

    /* Status summary cards */
    .status-summary {
        margin-bottom: 20px;
    }

    .status-card {
        background: white;
        border-radius: 8px;
        padding: 15px;
        box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        text-align: center;
        border-top: 4px solid;
        transition: transform 0.2s ease;
    }

    .status-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 8px rgba(0, 0, 0, 0.15);
    }

    .status-card.active {
        border-top-color: #28a745;
    }

    .status-card.warning {
        border-top-color: #ffc107;
    }

    .status-card.critical {
        border-top-color: #dc3545;
    }

    .status-card.never {
        border-top-color: #9aa0a6;
    }

    .status-card h3 {
        margin: 0;
        font-size: 2em;
        font-weight: bold;
    }

    .status-card p {
        margin: 5px 0 0;
        color: #666;
        font-size: 0.9em;
    }

    /* Loading states */
    .loading-overlay {
        position: relative;
    }

    .loading-overlay::after {
        content: '';
        position: absolute;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background: rgba(255, 255, 255, 0.8);
        display: flex;
        align-items: center;
        justify-content: center;
        z-index: 1000;
    }

    .loading-spinner {
        border: 3px solid #f3f3f3;
        border-top: 3px solid #3498db;
        border-radius: 50%;
        width: 30px;
        height: 30px;
        animation: spin 1s linear infinite;
    }

    @keyframes spin {
        0% {
            transform: rotate(0deg);
        }

        100% {
            transform: rotate(360deg);
        }
    }

    /* Filter section improvements */
    .filter-section {
        background: #f9f9f9;
        padding: 15px;
        border-radius: 8px;
        margin-bottom: 20px;
    }

    .filter-row {
        display: flex;
        gap: 15px;
        align-items: end;
        flex-wrap: wrap;
    }

    .filter-group {
        flex: 1;
        min-width: 200px;
    }

    .filter-group label {
        display: block;
        margin-bottom: 5px;
        font-weight: bold;
        color: #333;
    }

    .filter-actions {
        display: flex;
        gap: 10px;
        align-items: center;
        margin-top: 15px;
    }

    /* Table improvements */
    .table-container {
        background: white;
        border-radius: 8px;
        overflow: hidden;
        box-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
    }

    #syncStatusDataTable {
        margin-bottom: 0;
    }

    #syncStatusDataTable thead th {
        background: #f8f9fa;
        border-bottom: 2px solid #dee2e6;
        font-weight: bold;
        color: #495057;
    }

    /* Responsive improvements */
    @media (max-width: 768px) {
        .filter-row {
            flex-direction: column;
        }

        .filter-group {
            width: 100%;
            min-width: auto;
        }

        .status-summary .col-md-4 {
            margin-bottom: 15px;
        }

        .table-responsive {
            font-size: 0.9em;
        }

        .filter-actions {
            justify-content: center;
        }
    }

    /* Last sync time styling */
    .sync-time {
        font-size: 0.9em;
        color: #666;
    }

    .sync-status-text {
        font-size: 0.8em;
        font-weight: bold;
        text-transform: uppercase;
    }

    /* Auto-refresh indicator */
    .refresh-indicator {
        position: fixed;
        top: 20px;
        right: 20px;
        background: rgba(0, 0, 0, 0.7);
        color: white;
        padding: 10px 15px;
        border-radius: 20px;
        font-size: 0.9em;
        z-index: 1000;
        display: none;
    }

    .refresh-indicator.show {
        display: block;
        animation: fadeInOut 2s ease-in-out;
    }

    @keyframes fadeInOut {

        0%,
        100% {
            opacity: 0;
        }

        50% {
            opacity: 1;
        }
    }
</style>

<!-- Content Wrapper. Contains page content -->
<div class="content-wrapper">
    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1><em class="fa-solid fa-traffic-light"></em>
            <?= _translate("Lab Sync Status"); ?>
        </h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em>
                    <?= _translate("Home"); ?>
                </a></li>
            <li class="active">
                <?= _translate("Lab Sync Status"); ?>
            </li>
        </ol>
    </section>

    <!-- Main content -->
    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                <?php if ($labsWithoutToken > 0) { ?>
                    <div class="alert alert-info" id="labsWithoutToken">
                        <?= sprintf(
                            _translate(
                                '%d active labs do not send their STS token yet. Until each one is updated, '
                                . 'the STS sends the shared patient data key and Smart Connect key '
                                . 'to requests without a token.'
                            ),
                            $labsWithoutToken
                        ); ?>
                    </div>
                <?php } ?>
                <?php if ($labsNeedingSetupKey !== []) { ?>
                    <div class="alert alert-warning" id="labsNeedingSetupKey">
                        <?= _translate(
                            'These labs could not get an STS token, so they cannot sync. '
                            . 'Create a setup key on the lab\'s edit page, and give it to the lab.'
                        ); ?>
                        <ul>
                            <?php foreach ($labsNeedingSetupKey as $lab) { ?>
                                <li>
                                    <a href="/facilities/edit-facility.php?id=<?= base64_encode((string) $lab['facility_id']); ?>">
                                        <?= htmlspecialchars($lab['facility_name'], ENT_QUOTES, 'UTF-8'); ?></a>
                                    (<?= _translate('refused on'); ?> <?= htmlspecialchars($lab['refused_at'], ENT_QUOTES, 'UTF-8'); ?>)
                                </li>
                            <?php } ?>
                        </ul>
                    </div>
                <?php } ?>
                <!-- Status Summary Cards -->
                <div class="status-summary">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="status-card active">
                                <h3 id="activeCount">0</h3>
                                <p><?= _translate("Active"); ?></p>
                                <small><?= _translate("Synced within 2 weeks"); ?></small>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="status-card warning">
                                <h3 id="warningCount">0</h3>
                                <p><?= _translate("Falling behind"); ?></p>
                                <small><?= _translate("Synced 2-4 weeks ago"); ?></small>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="status-card critical">
                                <h3 id="criticalCount">0</h3>
                                <p><?= _translate("Stopped"); ?></p>
                                <small><?= _translate("Synced before, but not for 4+ weeks"); ?></small>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="status-card never">
                                <h3 id="neverCount">0</h3>
                                <p><?= _translate("Never synced"); ?></p>
                                <small><?= _translate("Registered, never brought up"); ?></small>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="box">
                    <!-- Filter Section -->
                    <div class="filter-section">
                        <div class="filter-row">
                            <div class="filter-group">
                                <label for="province"><?php echo _translate("Province/State"); ?></label>
                                <select name="province" id="province" onchange="getDistrictByProvince(this.value)"
                                    class="form-control"
                                    title="<?= _htmlTranslate('Select Province/State/Region'); ?>">
                                    <?= $general->generateSelectOptions($stateNameList, null, _translate("-- Select --")); ?>
                                </select>
                            </div>

                            <div class="filter-group">
                                <label for="district"><?= _translate("District/County"); ?></label>
                                <select class="form-control" id="district" name="district"
                                    title="<?= _htmlTranslate('Select Province/State'); ?>">
                                    <option value=""><?= _translate("-- Select Province First --"); ?></option>
                                </select>
                            </div>

                            <div class="filter-group">
                                <label for="labName"><?= _translate("Lab Name"); ?></label>
                                <select class="form-control select2" id="labName" name="labName"
                                    title="<?= _htmlTranslate('Select the Lab name'); ?>">
                                    <?= $general->generateSelectOptions($labNameList, null, _translate('-- Select --')); ?>
                                </select>
                            </div>
                        </div>

                        <div class="filter-actions">
                            <button type="button" onclick="loadData();" class="btn btn-primary">
                                <i class="fa fa-search"></i> <?= _translate('Search'); ?>
                            </button>
                            <button type="button" class="btn btn-default" onclick="resetFilters();">
                                <i class="fa fa-refresh"></i> <?= _translate('Reset'); ?>
                            </button>
                            <button type="button" class="btn btn-success" onclick="exportSyncStatus();">
                                <i class="fa-solid fa-file-excel"></i> <?= _translate("Export to Excel"); ?>
                            </button>
                            <?php if ($canViewHistory) { ?>
                                <a href="/admin/monitoring/lis-command-history.php" target="_blank"
                                    class="btn btn-default">
                                    <i class="fa-solid fa-clock-rotate-left"></i> <?= _translate("Lab Command History"); ?>
                                </a>
                            <?php } ?>
                            <div class="auto-refresh-toggle" style="margin-left: auto;">
                                <label>
                                    <input type="checkbox" id="autoRefresh" checked>
                                    <?= _translate("Auto-refresh (5 min)"); ?>
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- /.box-header -->
                    <div class="box-body">
                        <div class="table-container">
                            <div class="table-responsive">
                                <table aria-describedby="table" id="syncStatusDataTable"
                                    class="table table-bordered table-striped table-hover" aria-hidden="true">
                                    <thead>
                                        <tr>
                                            <th class="center">
                                                <?= _translate("Lab Name"); ?>
                                            </th>
                                            <!-- Three timestamps sit side by side and nothing said which
                                                 mattered when. The hints name what each one measures and
                                                 which direction the data moved, so a reader can tell a lab
                                                 that has stopped sending from one that has stopped asking. -->
                                            <th class="center" title="<?= _htmlTranslate('The most recent activity of any kind for this lab. Drives the colour of the row.'); ?>">
                                                <?= _translate("Last Synced on"); ?>
                                                <em class="fa-regular fa-circle-question text-muted"></em>
                                            </th>
                                            <th class="center" title="<?= _htmlTranslate('When this lab last sent test results up to the STS. A gap here means results are sitting on the lab machine.'); ?>">
                                                <?= _translate("Last Results Sync from Lab"); ?>
                                                <em class="fa-regular fa-circle-question text-muted"></em>
                                            </th>
                                            <th class="center" title="<?= _htmlTranslate('When this lab last pulled test requests down from the STS. A gap here means the lab is not seeing new requests.'); ?>">
                                                <?= _translate("Last Requests Sync from STS"); ?>
                                                <em class="fa-regular fa-circle-question text-muted"></em>
                                            </th>
                                            <th class="center" title="<?= _htmlTranslate('The InteLIS release the lab reported, and the exact build it came from.'); ?>">
                                                <?= _translate("Version"); ?>
                                                <em class="fa-regular fa-circle-question text-muted"></em>
                                            </th>
                                            <?php if ($isSTS) { ?>
                                                <th class="center" title="<?= _htmlTranslate("Whether the lab's off-machine backup is set up, and how long ago the last good one was. Reported by the lab with its metadata sync."); ?>">
                                                    <?= _htmlTranslate("Backup"); ?>
                                                    <em class="fa-regular fa-circle-question text-muted"></em>
                                                </th>
                                            <?php } ?>
                                            <?php if ($showActions) { ?>
                                                <th class="center" title="<?= _htmlTranslate('The two background loops that carry remote commands: the courier talks to the STS, the runner executes what needs root. Both must be recent for a queued command to run.'); ?>">
                                                    <?= _translate("Command plane"); ?>
                                                    <em class="fa-regular fa-circle-question text-muted"></em>
                                                </th>
                                            <?php } ?>
                                            <?php if ($showActions) { ?>
                                                <th class="center">
                                                    <?= _translate("Actions"); ?>
                                                </th>
                                            <?php } ?>
                                        </tr>
                                    </thead>
                                    <tbody id="syncStatusTable">
                                        <tr>
                                            <td colspan="<?= $syncColspan; ?>" class="dataTables_empty center">
                                                <i class="fa fa-spinner fa-spin"></i>
                                                <?= _translate("Loading data..."); ?>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                <!-- /.box -->
            </div>
            <!-- /.col -->
        </div>
        <!-- /.row -->
    </section>
    <!-- /.content -->
</div>

<!-- Auto-refresh indicator -->
<div class="refresh-indicator" id="refreshIndicator">
    <i class="fa fa-refresh fa-spin"></i> <?= _translate("Auto-refreshing data..."); ?>
</div>

<?php if ($canQueue) { ?>
    <!-- Queue Lab Command modal -->
    <div class="modal fade" id="queueCommandModal" tabindex="-1" role="dialog" aria-labelledby="queueCommandModalLabel">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span
                            aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="queueCommandModalLabel"><?= _translate('Queue command for lab'); ?></h4>
                </div>
                <div class="modal-body">
                    <p class="text-muted" id="queueCommandLabName" style="margin-bottom: 15px;"></p>
                    <!-- Shown only when more than one installation has reported for
                         this lab. Placed above the command picker deliberately: it
                         changes what queueing means, so it has to be read before the
                         choice rather than after it. -->
                    <div class="alert" id="queueInstanceWarning" style="display:none; margin-bottom: 15px;"></div>
                    <div class="alert alert-warning" id="queueRollbackWarning" style="display:none; margin-bottom: 15px;">
                        <?= _translate('This restores the code from the snapshot taken before the last upgrade. The database is not rolled back — migrations only run forward, so the previous release will be running against the newer schema. Use it to get out of a bad upgrade, then decide what to do about the data.'); ?>
                    </div>
                    <div class="form-group">
                        <label for="queueCommandType"><?= _translate('Command'); ?></label>
                        <select class="form-control" id="queueCommandType">
                            <optgroup label="<?= _translate('Diagnostics'); ?>">
                                <option value="ping"><?= _translate('Ping (self-test, no side effects)'); ?></option>
                                <option value="sample-history"><?= _translate("Get the lab's sample history (read only)"); ?></option>
                            </optgroup>
                            <optgroup label="<?= _translate('Data sync'); ?>">
                                <option value="resend-results"><?= _translate('Resend results'); ?></option>
                                <option value="resend-requests"><?= _translate('Resend requests'); ?></option>
                                <option value="metadata-resync"><?= _translate('Metadata resync (force)'); ?></option>
                            </optgroup>
                            <optgroup label="<?= _translate('Lab maintenance'); ?>">
                                <option value="refresh-cache"><?= _translate('Refresh cache'); ?></option>
                                <option value="rotate-token"><?= _translate('Rotate STS token'); ?></option>
                                <option value="refresh-perms"><?= _translate('Refresh permissions'); ?></option>
                                <option value="restart-apache"><?= _translate('Restart Apache'); ?></option>
                            </optgroup>
                            <optgroup label="<?= _translate('Upgrade'); ?>">
                                <option value="upgrade"><?= _translate('Upgrade (prepare + auto-apply)'); ?></option>
                                <option value="upgrade-prepare"><?= _translate('Prepare upgrade only'); ?></option>
                                <option value="upgrade-apply"><?= _translate('Apply a prepared upgrade'); ?></option>
                                <option value="rollback"><?= _translate('Roll back to the pre-upgrade snapshot (code only)'); ?></option>
                            </optgroup>
                        </select>
                    </div>
                    <div class="form-group command-params resend-results-params resend-requests-params">
                        <label for="queueCommandModule"><?= _translate('Module (optional)'); ?></label>
                        <select class="form-control" id="queueCommandModule">
                            <option value=""><?= _translate('All enabled modules'); ?></option>
                            <option value="vl">VL</option>
                            <option value="eid">EID</option>
                            <option value="covid19">COVID-19</option>
                            <option value="hepatitis"><?= _translate('Hepatitis'); ?></option>
                            <option value="tb">TB</option>
                            <option value="cd4">CD4</option>
                            <option value="generic-tests"><?= _translate('Generic tests'); ?></option>
                        </select>
                    </div>
                    <div class="form-group command-params resend-results-params resend-requests-params">
                        <label for="queueCommandDays"><?= _translate('Resend data from last N days'); ?></label>
                        <input type="number" class="form-control" id="queueCommandDays" min="1" max="3650"
                            placeholder="<?= _htmlTranslate('e.g. 45'); ?>">
                        <small class="text-muted"><?= _translate('Leave blank to send only unsynced records.'); ?></small>
                    </div>
                    <div class="form-group command-params sample-history-params" style="display:none;">
                        <label for="queueCommandTestType"><?= _translate('Test Type'); ?></label>
                        <select class="form-control" id="queueCommandTestType">
                            <option value="vl">VL</option>
                            <option value="eid">EID</option>
                            <option value="covid19">COVID-19</option>
                            <option value="hepatitis"><?= _translate('Hepatitis'); ?></option>
                            <option value="tb">TB</option>
                            <option value="cd4">CD4</option>
                            <option value="generic-tests"><?= _translate('Custom Tests'); ?></option>
                        </select>
                    </div>
                    <div class="form-group command-params sample-history-params" style="display:none;">
                        <label for="queueCommandSampleCodes"><?= _translate('Sample IDs'); ?></label>
                        <textarea class="form-control" id="queueCommandSampleCodes" rows="4"></textarea>
                        <small class="text-muted"><?= _translate('Up to 200, separated by commas, spaces or new lines. The lab sends back each sample as it is now and every earlier result it kept. Nothing at the lab changes.'); ?></small>
                    </div>
                    <div class="form-group command-params resend-results-params">
                        <label><?= _translate('Only these sample statuses (optional)'); ?></label>
                        <div id="queueCommandStatuses">
                            <?php
                            $resendStatusLabels = [
                                'rejected' => _translate('Rejected'),
                                'accepted' => _translate('Accepted'),
                                'failed' => _translate('Failed'),
                                'pending-approval' => _translate('Awaiting Approval'),
                                'received' => _translate('Received at Testing Lab'),
                                'no-result' => _translate('No Result'),
                                'on-hold' => _translate('On Hold'),
                                'lost' => _translate('Lost'),
                                'reordered' => _translate('Reordered for Testing'),
                                'expired' => _translate('Expired'),
                                'cancelled' => _translate('Cancelled'),
                                'referred' => _translate('Referred'),
                            ];
                            foreach ($resendStatusLabels as $statusName => $statusLabel) { ?>
                                <label class="checkbox-inline" style="margin:0 12px 4px 0;">
                                    <input type="checkbox" class="queue-command-status"
                                        value="<?= htmlspecialchars($statusName); ?>">
                                    <?= htmlspecialchars($statusLabel); ?>
                                </label>
                            <?php } ?>
                        </div>
                        <small class="text-muted" id="queueCommandStatusesHint">
                            <?= _translate('Leave all unticked to send every status.'); ?>
                        </small>
                        <small class="text-muted" id="queueCommandStatusesUnsupported" style="display:none;">
                            <?= _translate('This lab must be updated before a resend can be limited to some statuses.'); ?>
                        </small>
                    </div>
                    <div class="form-group command-params upgrade-apply-params" style="display:none;">
                        <label for="queueCommandDependsOn"><?= _translate('Prepared staging to apply'); ?></label>
                        <select class="form-control" id="queueCommandDependsOn">
                            <option value=""><?= _translate('-- No prepared upgrades available for this lab --'); ?>
                            </option>
                        </select>
                        <small
                            class="text-muted"><?= _translate('Queue "Prepare upgrade only" first, then come back here.'); ?></small>
                    </div>
                    <div class="form-group command-params upgrade-params upgrade-prepare-params upgrade-apply-params"
                        style="display:none;">
                        <label for="queueCommandNotBefore"><?= _translate('Not before (optional)'); ?></label>
                        <input type="datetime-local" class="form-control" id="queueCommandNotBefore">
                        <small
                            class="text-muted"><?= _translate('Earliest time the runner may start this command. Leave blank to run on the next sync tick.'); ?></small>
                    </div>
                    <div class="form-group command-params upgrade-params upgrade-apply-params"
                        style="display:none;">
                        <div class="checkbox">
                            <label>
                                <input type="checkbox" id="queueCommandMaintenance">
                                <?= _translate('Show maintenance page to users during apply'); ?>
                            </label>
                        </div>
                        <small
                            class="text-muted"><?= _translate('Unchecked (default) = silent upgrade; users see no interruption. Check this when the upgrade runs DB migrations or changes composer dependencies — requests mid-apply would fail otherwise.'); ?></small>
                    </div>
                    <p class="help-block" style="margin-top: 15px;">
                        <i class="fa fa-info-circle"></i>
                        <?= _translate('The lab picks up queued commands on its next sync tick (typically every 5 minutes). Use "Not before" to schedule an upgrade for a specific time.'); ?>
                    </p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal"><?= _translate('Cancel'); ?></button>
                    <button type="button" class="btn btn-primary" id="queueCommandSubmit">
                        <i class="fa fa-paper-plane"></i> <?= _translate('Queue command'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
<?php } ?>

<script src="<?= _asset('/assets/js/moment.min.js') ?>"></script>
<script type="text/javascript" src="<?= _asset('/assets/plugins/daterangepicker/daterangepicker.js') ?>"></script>
<script type="text/javascript">
    // Global variables
    let oTable = null;
    let loadDataTimeout;
    let currentRequest;
    let autoRefreshInterval;
    // First load shows the server-rendered inline "Loading data..." row, so
    // skip the overlay spinner to avoid two spinners competing on screen.
    let isFirstLoad = true;

    $(document).ready(function () {
        // Initialize select2 with better performance
        $('#labName').select2({
            width: '100%',
            placeholder: "<?php echo _jsTranslate('Select Testing Lab'); ?>",
            allowClear: true,
            minimumInputLength: 0
        });

        $('#province').select2({
            width: '100%',
            placeholder: "<?php echo _jsTranslate('Select Province'); ?>",
            allowClear: true
        });

        $('#district').select2({
            width: '100%',
            placeholder: "<?php echo _jsTranslate('Select District'); ?>",
            allowClear: true
        });

        // Row click handler for drill-down. Ignore clicks originating from
        // action buttons / modals so those don't also open the details page.
        $('#syncStatusDataTable tbody').on('click', 'tr', function (e) {
            if ($(e.target).closest('.row-action, .no-row-click').length) {
                return;
            }
            let facilityId = $(this).attr('data-facilityId');
            if (facilityId && !$(this).hasClass('dataTables_empty')) {
                let link = "/admin/monitoring/lab-sync-details.php?labId=" + facilityId;
                window.open(link, '_blank');
            }
        });

        <?php if ($canQueue) { ?>
            // Queue-command modal: open, toggle params by command type, submit.
            $('#syncStatusDataTable tbody').on('click', '.queue-command-btn', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if ($(this).is(':disabled')) return;
                const labId = $(this).data('labId');
                const labName = $(this).data('labName') || '';
                const prepared = $(this).data('prepared') || [];
                const supports = $(this).data('supports') || [];
                const instanceState = $(this).data('instance-state') || 'single';
                const instanceWarning = $(this).data('instance-warning') || '';

                // Say it here, where the command is actually committed. The row
                // badge is easy to miss, and this is the moment the choice is
                // made: with two installations answering for one lab, the plane
                // cannot say which will take it.
                // Rolling back restores code and leaves the database migrated.
                // That asymmetry is the whole risk, and the moment to say so is
                // before the command is sent.
                $('#queueCommandType').off('change.rollbackWarning').on('change.rollbackWarning', function () {
                    if ($(this).val() === 'rollback') {
                        $('#queueRollbackWarning').show();
                    } else {
                        $('#queueRollbackWarning').hide();
                    }
                });

                if (instanceState === 'contested' || instanceState === 'changed') {
                    $('#queueInstanceWarning')
                        .removeClass('alert-warning alert-danger')
                        .addClass(instanceState === 'contested' ? 'alert-danger' : 'alert-warning')
                        .text(instanceWarning)
                        .show();
                } else {
                    $('#queueInstanceWarning').hide().text('');
                }
                $('#queueCommandModal').data('labId', labId);
                $('#queueCommandModal').data('prepared', prepared);
                $('#queueCommandLabName').text(labName ? ('<?= _jsTranslate('Lab'); ?>: ' + labName) : '');

                // Filter the command-type <select> to only verbs the lab's
                // courier reported it can handle. Disable + grey out anything
                // unsupported (rather than removing) so the operator can see
                // what isn't available and why. The "upgrade" macro requires
                // BOTH upgrade-prepare and upgrade-apply on the courier side.
                let firstSupported = null;
                $('#queueCommandType option').each(function () {
                    const v = $(this).val();
                    let ok = Array.isArray(supports) && supports.indexOf(v) !== -1;
                    if (v === 'upgrade') {
                        ok = Array.isArray(supports)
                            && supports.indexOf('upgrade-prepare') !== -1
                            && supports.indexOf('upgrade-apply') !== -1;
                    }
                    $(this).prop('disabled', !ok);
                    if (ok && firstSupported === null) firstSupported = v;
                });
                const initial = (Array.isArray(supports) && supports.indexOf('resend-results') !== -1)
                    ? 'resend-results'
                    : firstSupported;
                if (initial) {
                    $('#queueCommandType').val(initial).trigger('change');
                    $('#queueCommandSubmit').prop('disabled', false);
                } else {
                    $('#queueCommandSubmit').prop('disabled', true);
                }
                $('#queueCommandModule').val('');
                $('#queueCommandDays').val('');
                $('#queueCommandSampleCodes').val('');
                const byStatus = Array.isArray(supports)
                    && supports.indexOf('<?= _jsStringEscape(LabCapabilityService::RESEND_RESULTS_BY_STATUS); ?>') !== -1;
                $('.queue-command-status').prop('checked', false).prop('disabled', !byStatus);
                $('#queueCommandStatusesHint').toggle(byStatus);
                $('#queueCommandStatusesUnsupported').toggle(!byStatus);
                $('#queueCommandNotBefore').val('');
                $('#queueCommandMaintenance').prop('checked', false);

                // Populate the "Prepared staging to apply" dropdown from the row's data.
                const $dep = $('#queueCommandDependsOn');
                $dep.empty();
                if (Array.isArray(prepared) && prepared.length > 0) {
                    $dep.append('<option value=""><?= _jsTranslate('-- Select a prepared staging --'); ?></option>');
                    prepared.forEach(function (p) {
                        const label = p.stagedVersion + '  (' + (p.requestedAt || '') + ')';
                        $dep.append($('<option>').val(p.commandId).text(label));
                    });
                } else {
                    $dep.append('<option value=""><?= _jsTranslate('-- No prepared upgrades available for this lab --'); ?></option>');
                }

                $('#queueCommandModal').modal('show');
            });

            $('#queueCommandType').on('change', function () {
                const cmd = $(this).val();
                $('.command-params').hide();
                $('.' + cmd + '-params').show();
            }).trigger('change');

            $('#queueCommandSubmit').on('click', function () {
                const $btn = $(this);
                const originalHtml = $btn.html();
                const labId = $('#queueCommandModal').data('labId');
                const command = $('#queueCommandType').val();

                const payload = { labId: labId, command: command };
                if (command === 'resend-results' || command === 'resend-requests') {
                    const module = $('#queueCommandModule').val();
                    const days = $('#queueCommandDays').val();
                    if (module) payload.module = module;
                    if (days) payload.days = days;
                }
                if (command === 'resend-results') {
                    const statuses = $('.queue-command-status:checked:enabled').map(function () {
                        return $(this).val();
                    }).get();
                    if (statuses.length) payload.statuses = statuses.join(',');
                }
                if (command === 'sample-history') {
                    payload.testType = $('#queueCommandTestType').val();
                    payload.sampleCodes = $('#queueCommandSampleCodes').val();
                    if (!payload.sampleCodes.trim()) {
                        showNotification('<?= _jsTranslate('Enter at least one Sample ID.'); ?>', 'error');
                        return;
                    }
                }
                if (command === 'upgrade-apply') {
                    const dep = $('#queueCommandDependsOn').val();
                    if (!dep) {
                        showNotification('<?= _jsTranslate('Select a prepared staging to apply.'); ?>', 'error');
                        return;
                    }
                    payload.dependsOn = dep;
                }
                if (command === 'upgrade' || command === 'upgrade-prepare' || command === 'upgrade-apply') {
                    const nb = $('#queueCommandNotBefore').val();
                    if (nb) payload.notBefore = nb;
                }
                if (command === 'upgrade' || command === 'upgrade-apply') {
                    if ($('#queueCommandMaintenance').is(':checked')) {
                        payload.maintenance = 1;
                    }
                }

                $btn.html('<i class="fa fa-spinner fa-spin"></i> <?= _jsTranslate('Queueing...'); ?>').prop('disabled', true);
                $.ajax({
                    url: '/admin/monitoring/queue-lis-command.php',
                    type: 'POST',
                    dataType: 'json',
                    data: payload,
                    timeout: 15000,
                    success: function (res) {
                        if (res && res.status === 'success') {
                            $('#queueCommandModal').modal('hide');
                            showNotification('<?= _jsTranslate('Command queued.'); ?> ' + (res.commandId || ''), 'success');
                            loadData(true);
                        } else {
                            showNotification((res && res.error) ? res.error : '<?= _jsTranslate('Failed to queue command'); ?>', 'error');
                        }
                    },
                    error: function (xhr) {
                        let msg = '<?= _jsTranslate('Failed to queue command'); ?>';
                        try {
                            const body = JSON.parse(xhr.responseText);
                            if (body && body.error) msg = body.error;
                        } catch (_) { }
                        showNotification(msg, 'error');
                    },
                    complete: function () {
                        $btn.html(originalHtml).prop('disabled', false);
                    }
                });
            });
        <?php } ?>

        <?php if ($canCancel) { ?>
            // Cancel a pending command directly from the badge's "x" link.
            $('#syncStatusDataTable tbody').on('click', '.cancel-command-link', function (e) {
                e.preventDefault();
                e.stopPropagation();

                const $link = $(this);
                const commandId = $link.data('commandId');
                const commandName = $link.data('command') || 'command';
                if (!commandId) return;

                const confirmMsg = "<?= _jsTranslate('Cancel this pending "%s" command? The lab has not yet picked it up.'); ?>".replace('%s', commandName);
                if (!window.confirm(confirmMsg)) {
                    return;
                }

                $link.css('pointer-events', 'none').text('...');

                $.ajax({
                    url: '/admin/monitoring/cancel-lis-command.php',
                    type: 'POST',
                    dataType: 'json',
                    data: { commandId: commandId },
                    timeout: 15000,
                    success: function (res) {
                        if (res && res.status === 'success') {
                            showNotification('<?= _jsTranslate('Command cancelled.'); ?>', 'success');
                            loadData(true);
                        } else {
                            showNotification((res && res.error) ? res.error : '<?= _jsTranslate('Failed to cancel command'); ?>', 'error');
                            $link.text('×').css('pointer-events', 'auto');
                        }
                    },
                    error: function (xhr) {
                        let msg = '<?= _jsTranslate('Failed to cancel command'); ?>';
                        try {
                            const body = JSON.parse(xhr.responseText);
                            if (body && body.error) msg = body.error;
                        } catch (_) { }
                        showNotification(msg, 'error');
                        $link.text('×').css('pointer-events', 'auto');
                    }
                });
            });
        <?php } ?>

        // Debounced search on filter changes
        $('#province, #district, #labName').on('change', function () {
            clearTimeout(loadDataTimeout);
            loadDataTimeout = setTimeout(loadData, 500);
        });

        // Auto-refresh toggle
        $('#autoRefresh').on('change', function () {
            if ($(this).is(':checked')) {
                setupAutoRefresh();
            } else {
                clearInterval(autoRefreshInterval);
            }
        });


        // Initial load
        loadData();
        // Auto-refresh setup
        setupAutoRefresh();
    });

    function setupAutoRefresh() {
        // Clear existing interval
        if (autoRefreshInterval) {
            clearInterval(autoRefreshInterval);
        }

        // Set up new interval (5 minutes)
        autoRefreshInterval = setInterval(function () {
            if ($('#autoRefresh').is(':checked')) {
                showRefreshIndicator();
                loadData(true); // Silent refresh
            }
        }, 300000); // 5 minutes
    }

    function showRefreshIndicator() {
        $('#refreshIndicator').addClass('show');
        setTimeout(function () {
            $('#refreshIndicator').removeClass('show');
        }, 2000);
    }

    function loadData(silent = false) {
        // Cancel previous request if still pending
        if (currentRequest) {
            currentRequest.abort();
        }

        if (!silent && !isFirstLoad) {
            showLoading();
        }

        const postData = {
            province: $('#province').val(),
            district: $('#district').val(),
            labName: $('#labName').val()
        };

        currentRequest = $.ajax({
            url: "/admin/monitoring/get-sync-status.php",
            type: "POST",
            data: postData,
            timeout: 30000,
            success: function (data) {
                $("#syncStatusTable").html(data);
                updateStatusSummary();
                hideLoading();
                isFirstLoad = false;

                // Show success message for manual refreshes
                if (!silent) {
                    showNotification('<?php echo _jsTranslate("Data loaded successfully"); ?>', 'success');
                }
            },
            error: function (xhr, status, error) {
                if (status !== 'abort') {
                    console.error('Failed to load sync status:', error);
                    $("#syncStatusTable").html(
                        '<tr><td colspan="<?= _jsStringEscape($syncColspan); ?>" class="text-center text-danger">' +
                        '<i class="fa fa-exclamation-triangle"></i> ' +
                        '<?php echo _jsTranslate("Failed to load data. Please try again."); ?>' +
                        '</td></tr>'
                    );
                    hideLoading();
                    showNotification('<?php echo _jsTranslate("Failed to load data"); ?>', 'error');
                }
            },
            complete: function () {
                currentRequest = null;
                // Clear first-load flag even on error/abort so a retry shows
                // the overlay spinner instead of an empty table with nothing.
                isFirstLoad = false;
            }
        });
    }

    function showLoading() {
        $('#syncStatusDataTable').addClass('loading-overlay').append(
            '<div class="loading-spinner"></div>'
        );
    }

    function hideLoading() {
        $('#syncStatusDataTable').removeClass('loading-overlay');
        $('.loading-spinner').remove();
    }

    function updateStatusSummary() {
        const activeCount = $('#syncStatusTable .green').length;
        const warningCount = $('#syncStatusTable .yellow').length;
        // 'Stopped' now means "worked once and stopped". Labs that have never
        // synced at all are counted separately: they were drowning this number
        // and made every other lab's problem harder to see.
        const criticalCount = $('#syncStatusTable .red').length;
        const neverCount = $('#syncStatusTable .never').length;

        // Animate counter updates
        animateCounter('#activeCount', activeCount);
        animateCounter('#warningCount', warningCount);
        animateCounter('#criticalCount', criticalCount);
        animateCounter('#neverCount', neverCount);
    }

    function animateCounter(selector, targetValue) {
        const element = $(selector);
        const currentValue = parseInt(element.text()) || 0;

        $({
            count: currentValue
        }).animate({
            count: targetValue
        }, {
            duration: 1000,
            step: function () {
                element.text(Math.floor(this.count));
            },
            complete: function () {
                element.text(targetValue);
            }
        });
    }

    function resetFilters() {
        $('#province').val('').trigger('change');
        $('#district').html('<option value=""><?= _jsTranslate("-- Select Province First --"); ?></option>').val('').trigger('change');
        $('#labName').val('').trigger('change');
        loadData();
    }

    function getDistrictByProvince(provinceId) {
        if (!provinceId) {
            $("#district").html('<option value=""><?= _jsTranslate("-- Select Province First --"); ?></option>').prop('disabled', false);
            return;
        }

        $("#district").html('<option value=""><?= _jsTranslate("Loading..."); ?></option>').prop('disabled', true);

        $.ajax({
            url: "/common/get-by-province-id.php",
            type: "POST",
            data: {
                provinceId: provinceId,
                districts: true,
            },
            success: function (data) {
                try {
                    const obj = $.parseJSON(data);
                    $("#district").html(obj['districts']).prop('disabled', false);
                    $('#district').select2('val', ''); // Clear selection
                } catch (e) {
                    console.error('Failed to parse district data:', e);
                    $("#district").html('<option value=""><?= _jsTranslate("Error loading districts"); ?></option>');
                    showNotification('<?= _jsTranslate("Error loading districts"); ?>', 'error');
                }
            },
            error: function () {
                $("#district").html('<option value=""><?= _jsTranslate("Error loading districts"); ?></option>').prop('disabled', false);
                showNotification('<?= _jsTranslate("Error loading districts"); ?>', 'error');
            }
        });
    }

    function exportSyncStatus() {
        const exportButton = $('[onclick="exportSyncStatus();"]');
        const originalButtonHtml = exportButton.html();

        exportButton.html('<i class="fa fa-spinner fa-spin"></i> <?= _jsTranslate("Generating..."); ?>').prop('disabled', true);

        // Runs in the background; progress shows in the navbar Exports menu and the
        // file downloads when ready, even if the user has moved to another page.
        IntelisExport.start("/admin/monitoring/generate-lab-sync-status-report.php", {
            province: $('#province').val(),
            district: $('#district').val(),
            labName: $('#labName').val()
        }, <?= json_encode(_translate("Lab Sync Status Export")) ?>).always(function () {
            exportButton.html(originalButtonHtml).prop('disabled', false);
        });
    }

    // The shared toast shows the message as text, so a server's error message
    // (res.error) is never read as markup.
    function showNotification(message, type = 'info') {
        const kind = type === 'success' ? 'success' : type === 'error' ? 'error' : 'info';
        toast[kind](message);
    }

    // Keyboard shortcuts
    $(document).keydown(function (e) {
        // Ctrl+R or F5 for refresh
        if ((e.ctrlKey && e.keyCode === 82) || e.keyCode === 116) {
            e.preventDefault();
            loadData();
        }
        // Ctrl+E for export
        if (e.ctrlKey && e.keyCode === 69) {
            e.preventDefault();
            exportSyncStatus();
        }
    });

    // Cleanup on page unload
    $(window).on('beforeunload', function () {
        if (currentRequest) {
            currentRequest.abort();
        }
        if (autoRefreshInterval) {
            clearInterval(autoRefreshInterval);
        }
    });
</script>

<?php
require_once APPLICATION_PATH . '/footer.php';
