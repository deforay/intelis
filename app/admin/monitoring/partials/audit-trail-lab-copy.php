<?php

declare(strict_types=1);

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\LabCapabilityService;
use App\Services\SampleSnapshotService;

/**
 * On the STS Audit Trail page: what the testing lab itself holds for the opened sample,
 * asked for with the sample-history command. The lab picks the request up at its next
 * sync, so the answer is read on a later look at the page.
 *
 * @var array<string, mixed> $sample The opened sample.
 * @var string $testType
 * @var string $uniqueId
 * @var Closure(mixed): string $when
 */

$labId = (int) ($sample['lab_id'] ?? 0);
if ($labId <= 0 || !ContainerRegistry::get(CommonService::class)->isSTSInstance()) {
    return;
}

$sampleCodes = [(string) $sample['sample_code'], (string) $sample['remote_sample_code']];
['asked' => $asked, 'answer' => $answer] = ContainerRegistry::get(SampleSnapshotService::class)
    ->lastAnswer($testType, $sampleCodes[0], $sampleCodes[1], $labId);
$mayAsk = _isAllowed('/admin/monitoring/queue-lis-command.php');
if (!$mayAsk && $answer === null) {
    return;
}

$labCapabilities = ContainerRegistry::get(LabCapabilityService::class);
$waiting = in_array($asked['status'] ?? '', ['pending', 'picked', 'running'], true);
$cannotAsk = match (true) {
    !$labCapabilities->supportsCommandPlane($labId) =>
        _htmlTranslate('The lab has not checked in during the last 24 hours, so it cannot be asked now.'),
    !$labCapabilities->supportsCommand($labId, SampleSnapshotService::COMMAND) =>
        _htmlTranslate('This lab must be updated before it can be asked.'),
    default => '',
};
?>
<div class="box" id="labCopy">
    <div class="box-body">
        <h4><?= _htmlTranslate("The lab's copy"); ?></h4>
        <p class="text-muted">
            <?= _htmlTranslate('The history above is what the STS recorded. The lab can also send what it holds itself, with each earlier result it kept.'); ?>
        </p>
        <?php if ($waiting) { ?>
            <p id="labCopyWaiting">
                <?= _htmlTranslate('Waiting for the lab. Most labs answer within 10 minutes. Asked on:'); ?>
                <?= htmlspecialchars($when($asked['requested_at'])); ?>
                <button type="button" class="btn btn-default btn-sm" id="labCopyCheck"><?= _htmlTranslate('Check for the answer'); ?></button>
            </p>
        <?php } elseif (in_array($asked['status'] ?? '', ['failed', 'expired'], true)) { ?>
            <p class="text-danger" id="labCopyFailed"><?= _htmlTranslate('The lab did not answer the last request.'); ?></p>
        <?php }
        if ($mayAsk && !$waiting) {
            if ($cannotAsk !== '') { ?>
                <p class="text-muted" id="labCopyCannotAsk"><?= $cannotAsk; ?></p>
            <?php } else { ?>
                <p>
                    <button type="button" class="btn btn-primary btn-sm" id="labCopyAsk">
                        <?= $answer === null ? _htmlTranslate('Ask the lab') : _htmlTranslate('Ask again'); ?>
                    </button>
                </p>
            <?php }
        }
        if ($answer !== null) { ?>
            <p><strong><?= _htmlTranslate('Answered on:'); ?></strong> <?= htmlspecialchars($when($answer['completedAt'])); ?></p>
            <?php
            // In a scope of its own: this page has a $title and a $text too.
            (static function (array $labSamples): void {
                require __DIR__ . '/lab-sample-history.php';
            })($answer['samples']);
        } ?>
    </div>
</div>
<script>
    window.addEventListener('load', function () {
        // Opens this same sample again.
        function reopen() {
            $('#uniqueId').val(<?= _jsEscape($uniqueId); ?>);
            $.blockUI();
            document.getElementById('searchForm').submit();
        }
        $('#labCopyCheck').on('click', reopen);
        $('#labCopyAsk').on('click', function () {
            const button = $(this).prop('disabled', true);
            $.ajax({
                url: '/admin/monitoring/queue-lis-command.php',
                type: 'POST',
                dataType: 'json',
                data: {
                    labId: <?= $labId; ?>,
                    command: <?= _jsEscape(SampleSnapshotService::COMMAND); ?>,
                    testType: <?= _jsEscape($testType); ?>,
                    sampleCodes: [<?= _jsEscape($sampleCodes[1] !== '' ? $sampleCodes[1] : $sampleCodes[0]); ?>]
                },
                success: reopen,
                error: function (xhr) {
                    button.prop('disabled', false);
                    alert((xhr.responseJSON && xhr.responseJSON.error) || <?= _jsEscape(_translate('Failed to queue command')); ?>);
                }
            });
        });
    });
</script>
