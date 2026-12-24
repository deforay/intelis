<?php

/**
 * The samples whose results go into one email.
 *
 * Included by the email-results.php page of each test, inside the form. The options come from the
 * get-request-sample-code-details.php of the test. The form sends the chosen samples as one JSON
 * field, selectedSamples.
 */

?>
<div class="row">
    <div class="col-md-12">
        <label for="emailSamples"><?= _translate("Choose Sample(s)"); ?> <span class="mandatory">*</span></label>
        <p><?= _translate("Please select maximum 100 samples"); ?></p>
        <select id="emailSamples" name="selectedSamples" data-submit-as="json" size="12" multiple="multiple"></select>
    </div>
</div>
<script>
    // Works with the button #requestSubmit and the note in #errorMsg.
    const emailSamples = {
        limit: 100,
        request: null,

        chosen() {
            return $('#emailSamples').val() ?? [];
        },

        // Gets the samples of these filters. The latest request wins.
        load(url, filters) {
            this.request?.abort();
            $.blockUI();
            const request = $.post(url, filters, (options) => $('#emailSamples').html(options));
            this.request = request;
            request.always(() => {
                if (this.request === request) {
                    $.unblockUI();
                }
            });
        },

        showLimit() {
            const count = this.chosen().length;
            const tooMany = count > this.limit;
            const email = String($('#toEmail').val() ?? '').trim();
            const noEmail = $('#facility').val() !== '' && (email === '' || email === 'NULL');
            $('#errorMsg').html(tooMany ? "<strong><?= _jsTranslate('You have selected'); ?> " + count +
                " <?= _jsTranslate('Samples out of the maximum allowed'); ?> " + this.limit +
                " <?= _jsTranslate('samples'); ?></strong>" : '');
            $('#requestSubmit').attr('disabled', tooMany || noEmail)
                .css('pointer-events', tooMany || noEmail ? 'none' : 'auto');
        },
    };

    $(function () {
        $('#emailSamples').on('dualbox:updateCounts', () => emailSamples.showLimit()).dualbox({
            texts: {
                available: "<?= _jsTranslate('Available samples'); ?>",
                selected: "<?= _jsTranslate('Selected samples'); ?>",
            },
        });
    });
</script>
