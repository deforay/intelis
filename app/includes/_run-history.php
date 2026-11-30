<?php

/**
 * Run history box for an Enter Result page: every run of the sample when it has
 * been run more than once, so staff see that a failed or invalid sample was
 * repeated and what each run gave.
 *
 * Set before including:
 *   $runHistoryTestType  key from TestsService::getTestTypes()
 *   $runHistorySample    the sample's form row as the page loaded it
 *
 * The country forms each print their own page, so the box is printed after the
 * form and moved to the top of its content area.
 */

use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Services\TestAttemptService;
use App\Registries\ContainerRegistry;

$runHistory = [];
try {
    /** @var TestAttemptService $runHistoryAttempts */
    $runHistoryAttempts = ContainerRegistry::get(TestAttemptService::class);
    $runHistory = $runHistoryAttempts->getRunHistory(
        (string) ($runHistoryTestType ?? ''),
        is_array($runHistorySample ?? null) ? $runHistorySample : []
    );
} catch (Throwable $e) {
    // The history is a convenience. It must never stop a result being entered.
    LoggerUtility::logError('Run history unavailable: ' . $e->getMessage());
}

if (count($runHistory) < 2) {
    return;
}
?>
<div class="box box-default" id="runHistoryBox" hidden>
    <div class="box-header with-border">
        <h3 class="box-title"><?= _htmlTranslate('Run history'); ?></h3>
        <p class="text-muted" style="margin:4px 0 0;">
            <?= _htmlTranslate('This sample was run more than once. The last run is its current result.'); ?>
        </p>
    </div>
    <div class="box-body table-responsive">
        <table class="table table-condensed" aria-label="<?= _htmlTranslate('Run history'); ?>" style="margin:0;">
            <thead>
                <tr>
                    <th><?= _htmlTranslate('Run'); ?></th>
                    <th><?= _htmlTranslate('Tested On'); ?></th>
                    <th><?= _htmlTranslate('Result'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($runHistory as $index => $run) { ?>
                    <tr>
                        <td><?= $index + 1; ?></td>
                        <td>
                            <?= $run['testedAt'] !== null
                                ? htmlspecialchars((string) DateUtility::humanReadableDateFormat($run['testedAt'], true), ENT_QUOTES)
                                : '-'; ?>
                        </td>
                        <td>
                            <?php if ($run['result'] === '' && !$run['failed']) { ?>
                                <em><?= _htmlTranslate('Awaiting Result'); ?></em>
                            <?php } else { ?>
                                <?= htmlspecialchars($run['result'] !== '' ? $run['result'] : '-', ENT_QUOTES); ?>
                                <?php if ($run['failed']) { ?>
                                    <span class="label label-danger"><?= _htmlTranslate('Failed'); ?></span>
                                <?php } ?>
                            <?php } ?>
                            <?php if ($run['current']) { ?>
                                <span class="label label-default"><?= _htmlTranslate('Current'); ?></span>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
</div>
<script type="text/javascript">
    $(function () {
        var box = $('#runHistoryBox');
        var content = $('.content-wrapper section.content').first();
        if (content.length) {
            box.prependTo(content);
        }
        box.prop('hidden', false);
    });
</script>
