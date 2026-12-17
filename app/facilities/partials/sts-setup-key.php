<?php

declare(strict_types=1);

/** @var int $id */
/** @var ?string $setupKeyExpiry when the lab's waiting setup key expires */
$setupKeyConfig = [
    'endpoint' => '/facilities/sts-setup-key-action.php',
    'facilityId' => (int) $id,
    'csrfToken' => $_SESSION['csrf_token'] ?? '',
    'messages' => [
        'waiting' => _translate('A setup key is waiting to be used. It expires on'),
        'confirmCreate' => _translate('Create a new setup key? The key made before stops working.'),
        'copied' => _translate('Copied to clipboard.'),
        'requestFailed' => _translate('Unable to complete the request. Please try again.'),
    ],
];
?>
<div class="box box-primary" id="stsSetupKey">
    <div class="box-header with-border">
        <h3 class="box-title">
            <em class="fa-solid fa-key"></em>
            <?= _translate('Setup Key'); ?>
        </h3>
    </div>
    <div class="box-body">
        <p class="text-muted">
            <?= _translate(
                'A lab enters this key when it sets up a new or reinstalled LIS. '
                . 'The key works once, for 7 days, and is shown only once.'
            ); ?>
        </p>
        <p id="setupKeyWaiting" class="text-info"<?= $setupKeyExpiry === null ? ' style="display:none;"' : ''; ?>>
            <span id="setupKeyWaitingText">
                <?= _translate('A setup key is waiting to be used. It expires on'); ?>
                <?= htmlspecialchars((string) $setupKeyExpiry, ENT_QUOTES, 'UTF-8'); ?>
            </span>
            <button type="button" class="btn btn-xs btn-default" id="cancelSetupKey">
                <?= _translate('Cancel Key'); ?>
            </button>
        </p>
        <div class="input-group" id="setupKeyShown" style="display:none; max-width:420px; margin-bottom:10px;">
            <input type="text" class="form-control" id="setupKeyValue" readonly
                style="font-family:'Courier New',Consolas,monospace; font-size:22px; font-weight:700; height:44px; text-align:center;"
                aria-label="<?= _htmlTranslate('Setup Key'); ?>">
            <span class="input-group-btn">
                <button type="button" class="btn btn-default" id="copySetupKey" style="height:44px;">
                    <em class="fa-regular fa-copy"></em> <?= _translate('Copy'); ?>
                </button>
            </span>
        </div>
        <button type="button" class="btn btn-primary" id="createSetupKey">
            <em class="fa-solid fa-key"></em> <?= _translate('Create Setup Key'); ?>
        </button>
    </div>
</div>
<script>
    (function () {
        var config = <?= json_encode(
            $setupKeyConfig,
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        ); ?>;

        function post(action, onSuccess) {
            $.ajax({
                url: config.endpoint,
                method: 'POST',
                dataType: 'json',
                data: {action: action, facilityId: config.facilityId, csrf_token: config.csrfToken},
                headers: {'X-CSRF-Token': config.csrfToken}
            }).done(onSuccess).fail(function (xhr) {
                alert(xhr.responseJSON && xhr.responseJSON.error
                    ? xhr.responseJSON.error.message
                    : config.messages.requestFailed);
            });
        }

        $('#createSetupKey').on('click', function () {
            if ($('#setupKeyWaiting').is(':visible') && !confirm(config.messages.confirmCreate)) {
                return;
            }
            post('create', function (data) {
                $('#setupKeyValue').val(data.setupKey);
                $('#setupKeyShown').show();
                $('#setupKeyWaitingText').text(config.messages.waiting + ' ' + data.expiresAt);
                $('#setupKeyWaiting').show();
            });
        });

        $('#cancelSetupKey').on('click', function () {
            post('cancel', function () {
                $('#setupKeyWaiting, #setupKeyShown').hide();
                $('#setupKeyValue').val('');
            });
        });

        $('#copySetupKey').on('click', function () {
            navigator.clipboard.writeText($('#setupKeyValue').val()).then(function () {
                alert(config.messages.copied);
            });
        });
    })();
</script>
