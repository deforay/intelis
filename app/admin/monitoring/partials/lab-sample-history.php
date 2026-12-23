<?php

declare(strict_types=1);

use App\Services\AuditTrailViewService;
use App\Services\SampleSnapshotService;
use App\Services\TestAttemptService;

/**
 * A lab's answer to the sample-history command: for each sample, its fields down the side
 * and one column for each result it has held, the oldest first. A value that differs from
 * the column before it is marked.
 *
 * The answer came over the network, so nothing about its shape is taken for granted.
 *
 * @var array $labSamples
 */

$text = static fn(mixed $value): string => htmlspecialchars(is_scalar($value) ? (string) _plainText((string) $value) : '');
$title = static fn(string $field): string => str_ends_with($field, 'test_platform')
    ? _translate('Testing Platform')
    : AuditTrailViewService::columnTitle($field);
$replacedBy = static fn(mixed $how): string => match ($how) {
    TestAttemptService::BY_INTERFACE => _translate('Replaced by an analyzer result'),
    TestAttemptService::BY_RETEST => _translate('Replaced by a re-test'),
    TestAttemptService::BY_RESULT_EDIT => _translate('Replaced by an edit'),
    TestAttemptService::BY_IMPORT => _translate('Replaced by a results file'),
    TestAttemptService::BY_BULK_STATUS => _translate('Status changed for several samples at once'),
    default => _translate('Replaced'),
};
?>
<h5><?= _translate('What the lab holds'); ?></h5>
<p class="text-muted"><?= _translate('Oldest first. A marked value differs from the one before it. Results replaced before the lab began to keep them are not listed.'); ?></p>
<?php if ($labSamples === []) { ?>
    <p class="text-danger"><?= _translate('The lab has none of these samples.'); ?></p>
<?php }
foreach ($labSamples as $sample) {
    $versions = array_values(array_filter(
        is_array($sample['versions'] ?? null) ? $sample['versions'] : [],
        static fn(mixed $version): bool => is_array($version) && is_array($version['fields'] ?? null)
    ));
    if ($versions === []) {
        continue;
    }
    $shownFields = array_filter(
        SampleSnapshotService::FIELDS,
        static fn(string $field): bool => array_filter(
            $versions,
            static fn(array $version): bool => ($version['fields'][$field] ?? '') !== ''
        ) !== []
    );
    $codes = array_unique(array_filter([$text($sample['sampleCode'] ?? ''), $text($sample['remoteSampleCode'] ?? '')]));
    ?>
    <h5><strong><?= implode(' / ', $codes); ?></strong></h5>
    <?php if ((int) ($sample['omitted'] ?? 0) > 0) { ?>
        <p class="text-warning"><?= sprintf(_translate('%d older results are left out.'), (int) $sample['omitted']); ?></p>
    <?php } ?>
    <?php if (count($versions) === 1) { ?>
        <p class="text-muted"><?= _translate('The lab has kept no earlier result for this sample.'); ?></p>
    <?php } ?>
    <div class="table-responsive">
        <table class="table table-bordered table-condensed lab-sample-history">
            <thead>
                <tr>
                    <th scope="col"></th>
                    <?php foreach ($versions as $version) { ?>
                        <th scope="col">
                            <?php if (empty($version['replacedOn'])) { ?>
                                <?= _translate('Now'); ?>
                            <?php } else { ?>
                                <?= $replacedBy($version['replacedBy'] ?? null); ?>
                                <br><small><?= $text($version['replacedOn']); ?></small>
                            <?php } ?>
                        </th>
                    <?php } ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($shownFields as $field) { ?>
                    <tr>
                        <th scope="row"><?= htmlspecialchars($title($field)); ?></th>
                        <?php foreach ($versions as $i => $version) {
                            $value = $text($version['fields'][$field] ?? '');
                            $differs = $i > 0 && $value !== $text($versions[$i - 1]['fields'][$field] ?? '');
                            ?>
                            <td<?= $differs ? ' class="warning"' : ''; ?>><?= $value === '' ? '—' : $value; ?></td>
                        <?php } ?>
                    </tr>
                <?php } ?>
            </tbody>
        </table>
    </div>
<?php } ?>
