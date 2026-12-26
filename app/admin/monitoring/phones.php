<?php

use App\Services\AppPhoneService;
use App\Utilities\DateUtility;
use App\Registries\ContainerRegistry;

$title = _translate("Phones") . " - " . _translate("Admin");
require_once APPLICATION_PATH . '/header.php';

$phones = ContainerRegistry::get(AppPhoneService::class)->phones();
$versions = array_count_values(array_map(
    static fn(array $phone): string => (string) ($phone['app_version'] ?? '') ?: _translate('Unknown'),
    $phones
));
uksort($versions, static fn($a, $b): int => version_compare((string) $b, (string) $a));
$text = static fn(mixed $value): string => htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8', false);
?>
<div class="content-wrapper">
    <section class="content-header">
        <h1><em class="fa-solid fa-mobile-screen"></em> <?= _htmlTranslate("Phones"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li class="active"><?= _htmlTranslate("Phones"); ?></li>
        </ol>
    </section>
    <section class="content">
        <div class="box box-primary">
            <div class="box-body">
                <p class="text-muted"><?= _htmlTranslate("Phones that use InteLIS Mobile with this server. A phone appears here after its first connection."); ?></p>
                <?php if ($versions !== []) { ?>
                    <p id="phoneVersions">
                        <strong><?= _htmlTranslate("Phones by app version"); ?>:</strong>
                        <?php foreach ($versions as $version => $total) { ?>
                            <span class="label label-default"><?= $text($version); ?> &times; <?= (int) $total; ?></span>
                        <?php } ?>
                    </p>
                <?php } ?>
                <div class="table-responsive">
                    <table id="phonesTable" class="table table-bordered table-striped">
                        <thead>
                            <tr>
                                <th><?= _htmlTranslate("Number in Sample Codes"); ?></th>
                                <th><?= _htmlTranslate("Phone Model"); ?></th>
                                <th><?= _htmlTranslate("App Version"); ?></th>
                                <th><?= _htmlTranslate("Android Version"); ?></th>
                                <th><?= _htmlTranslate("Last User"); ?></th>
                                <th><?= _htmlTranslate("Testing Lab"); ?></th>
                                <th><?= _htmlTranslate("Last Connection"); ?></th>
                                <th><?= _htmlTranslate("First Connection"); ?></th>
                                <th><?= _htmlTranslate("Device ID"); ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($phones as $phone) { ?>
                                <tr>
                                    <td><?= $phone['phone_id'] === null ? '' : sprintf('%03d', $phone['phone_id']); ?></td>
                                    <td><?= $text($phone['model']); ?></td>
                                    <td><?= $text($phone['app_version']); ?></td>
                                    <td><?= $text($phone['os_version']); ?></td>
                                    <td>
                                        <?= $text($phone['user_name']); ?>
                                        <small class="text-muted"><?= $text($phone['role_name']); ?></small>
                                    </td>
                                    <td><?= $text($phone['lab_name']); ?></td>
                                    <?php foreach (['last_seen_datetime', 'first_seen_datetime'] as $time) { ?>
                                        <td data-order="<?= $text($phone[$time]); ?>"><?= $text(DateUtility::humanReadableDateFormat($phone[$time], true)); ?></td>
                                    <?php } ?>
                                    <td><?= $text($phone['device_id']); ?></td>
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
        $('#phonesTable').dataTable({
            order: [[6, 'desc']],
            pageLength: 25,
            language: {
                emptyTable: '<?= _jsTranslate("No phone has connected yet."); ?>'
            }
        });
    });
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
