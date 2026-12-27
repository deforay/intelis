<?php

use App\Services\AppTabletService;
use App\Utilities\DateUtility;
use App\Registries\ContainerRegistry;

$title = _translate("Tablets") . " - " . _translate("Admin");
require_once APPLICATION_PATH . '/header.php';

$tablets = ContainerRegistry::get(AppTabletService::class)->tablets();
$versions = array_count_values(array_map(
    static fn(array $tablet): string => (string) ($tablet['app_version'] ?? '') ?: _translate('Unknown'),
    $tablets
));
uksort($versions, static fn($a, $b): int => version_compare((string) $b, (string) $a));
$text = static fn(mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8', false);
$mayBlock = _isAllowed('/admin/monitoring/block-tablet.php');
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1><em class="fa-solid fa-tablet-screen-button"></em> <?= _htmlTranslate("Tablets"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li class="active"><?= _htmlTranslate("Tablets"); ?></li>
        </ol>
    </section>
    <section class="content">
        <div class="box box-primary">
            <div class="box-body">
                <p class="text-muted"><?= _htmlTranslate("Tablets that use InteLIS Mobile with this server. A tablet appears here after its first connection."); ?></p>
                <?php if ($versions !== []) { ?>
                    <p id="tabletVersions">
                        <strong><?= _htmlTranslate("Tablets by app version"); ?>:</strong>
                        <?php foreach ($versions as $version => $total) { ?>
                            <span class="label label-primary"><?= $text($version); ?> &times; <?= (int) $total; ?></span>
                        <?php } ?>
                    </p>
                <?php } ?>
                <div class="table-responsive">
                    <table id="tabletsTable" class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th><?= _htmlTranslate("Number in Sample Codes"); ?></th>
                                <th><?= _htmlTranslate("Tablet Model"); ?></th>
                                <th><?= _htmlTranslate("App Version"); ?></th>
                                <th><?= _htmlTranslate("Android Version"); ?></th>
                                <th><?= _htmlTranslate("Last User"); ?></th>
                                <th><?= _htmlTranslate("Testing Lab"); ?></th>
                                <th><?= _htmlTranslate("Last Connection"); ?></th>
                                <th><?= _htmlTranslate("First Connection"); ?></th>
                                <th><?= _htmlTranslate("Device ID"); ?></th>
                                <th><?= _htmlTranslate("Access"); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tablets as $tablet) { ?>
                                <tr>
                                    <td><?= $tablet['phone_id'] === null ? '' : sprintf('%03d', $tablet['phone_id']); ?></td>
                                    <td><?= $text($tablet['model']); ?></td>
                                    <td><?= $text($tablet['app_version']); ?></td>
                                    <td><?= $text($tablet['os_version']); ?></td>
                                    <td>
                                        <?= $text($tablet['user_name']); ?>
                                        <small class="text-muted"><?= $text($tablet['role_name']); ?></small>
                                    </td>
                                    <td><?= $text($tablet['lab_name']); ?></td>
                                    <?php foreach (['last_seen_datetime', 'first_seen_datetime'] as $time) { ?>
                                        <td data-order="<?= $text($tablet[$time]); ?>"><?= $text(DateUtility::humanReadableDateFormat($tablet[$time], true)); ?></td>
                                    <?php } ?>
                                    <td><?= $text($tablet['device_id']); ?></td>
                                    <td>
                                        <?php if (isset($tablet['blocked_datetime'])) { ?>
                                            <span class="label label-danger"><?= _htmlTranslate("Blocked"); ?></span>
                                            <small class="text-muted"><?= $tablet['last_seen_datetime'] > $tablet['blocked_datetime']
                                                ? _htmlTranslate("The tablet has connected since the block.")
                                                : _htmlTranslate("The tablet has not connected since the block."); ?></small>
                                        <?php }
                                        if ($mayBlock) { ?>
                                            <button type="button" class="btn btn-xs btn-default js-block-tablet" data-device="<?= $text($tablet['device_id']); ?>"
                                                data-block="<?= !isset($tablet['blocked_datetime']) ? 'yes' : 'no'; ?>"
                                                data-obeys="<?= version_compare((string) ($tablet['app_version'] ?? '0'), '3.0.0', '>=') ? 'yes' : 'no'; ?>">
                                                <?= !isset($tablet['blocked_datetime']) ? _htmlTranslate("Block") : _htmlTranslate("Unblock"); ?></button>
                                        <?php } ?>
                                    </td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>
</div>
<script type="text/javascript">
    $(document).ready(function () {
        $('#tabletsTable').DataTable({
            order: [[6, 'desc']],
            pageLength: 25,
            language: {
                emptyTable: '<?= _jsTranslate("No tablet has connected yet."); ?>'
            }
        });
        const texts = {
            block: '<?= _jsTranslate("Block this tablet? At its next connection, the app sends the samples that wait on it, removes the patients and signs out. Nobody can sign in on it until you unblock it."); ?>',
            blockOld: '<?= _jsTranslate("Block this tablet? It gets no more data from this server. This app version is older than 3.0.0, so the patients already on the tablet stay there."); ?>',
            unblock: '<?= _jsTranslate("Unblock this tablet? Users can sign in on it again."); ?>',
            failed: '<?= _jsTranslate("Could not save the change. Try again."); ?>'
        };
        $('#tabletsTable').on('click', '.js-block-tablet', function () {
            const { device, block, obeys } = this.dataset;
            if (!confirm(block === 'no' ? texts.unblock : (obeys === 'yes' ? texts.block : texts.blockOld))) {
                return;
            }
            this.disabled = true;
            $.post('/admin/monitoring/block-tablet.php', { deviceId: device, block: block }, null, 'json')
                .done(() => location.reload())
                .fail(xhr => {
                    this.disabled = false;
                    alert(xhr.responseJSON?.error || texts.failed);
                });
        });
    });
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
