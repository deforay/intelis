<?php

declare(strict_types=1);

use App\Utilities\DateUtility;

/** @var int $id */
/** @var ?string $stsTokenSince */
$sinceText = (string) DateUtility::humanReadableDateFormat((string) $stsTokenSince, true);
$replacedText = _translate(
    'If the lab\'s machine was replaced or reinstalled, it no longer has its token, '
    . 'and the STS gives it a new one only after a reset. The lab then gets one on its next sync.'
);
?>
<div class="box box-default" id="stsTokenReset">
    <div class="box-header with-border">
        <h3 class="box-title"><?= _translate('STS token'); ?></h3>
    </div>
    <div class="box-body">
        <?php if ($stsTokenSince !== null) { ?>
            <p>
                <?= _translate('This lab has sent its STS token since'); ?>
                <?= htmlspecialchars($sinceText, ENT_QUOTES, 'UTF-8'); ?>.
                <?= _translate('The STS gives it a new token only for its current one.'); ?>
            </p>
        <?php } else { ?>
            <p><?= _translate('This lab does not send its STS token yet. The STS answers it as before.'); ?></p>
        <?php } ?>
        <p class="text-muted">
            <?= $replacedText; ?>
        </p>
        <button type="button" class="btn btn-warning" id="resetStsTokenButton">
            <em class="fa-solid fa-rotate"></em> <?= _translate('Reset STS token'); ?>
        </button>
    </div>
</div>
<script type="text/javascript">
    $(function () {
        $('#resetStsTokenButton').on('click', function () {
            if (!confirm('<?= _jsTranslate(
                'Reset this lab\'s STS token? The lab gets a new one on its next sync, the way a new lab does.'
            ); ?>')) {
                return;
            }
            var button = $(this).prop('disabled', true);
            $.post('/facilities/reset-sts-token.php', {facilityId: <?= (int) $id; ?>})
                .done(function (response) {
                    alert(response && response.message ? response.message : '');
                    window.location.reload();
                })
                .fail(function (xhr) {
                    var response = xhr.responseJSON || {};
                    alert(response.message
                        || '<?= _jsTranslate('Unable to complete the request. Please try again.'); ?>');
                    button.prop('disabled', false);
                });
        });
    });
</script>
