<?php

/**
 * The two lists of a batch: the samples that can be added, and the samples of the batch.
 *
 * Included by add-batch.php and edit-batch.php, inside the form. The options come from
 * get-samples-batch.php. The form sends the chosen samples as one JSON field, batchedSamples.
 *
 * @var string $batchSampleOptions the samples already in the batch, as selected options
 */

?>
<div class="col-md-12">
    <select id="batchSamples" name="batchedSamples" data-submit-as="json" size="12" multiple="multiple"
        aria-label="<?= _htmlTranslate('Selected samples'); ?>"><?= $batchSampleOptions ?? ''; ?></select>
</div>
<script>
    // Works with the platform in #machine and the note in #alertText.
    const samplePicker = {
        request: null,

        // The most samples a batch of the chosen platform holds, or undefined.
        limit() {
            return $('#machine').find('option:selected').data('no-of-samples');
        },

        chosen() {
            return $('#batchSamples').val();
        },

        // Gets the samples of these filters. The latest request wins. With keepBatch, the
        // samples now in the batch stay, and so do the ones taken out, to put them back.
        load(filters, keepBatch) {
            this.request?.abort();
            $.blockUI();
            const request = $.post('/batch/get-samples-batch.php', filters, (options) => {
                const list = document.getElementById('batchSamples');
                const found = document.createElement('select');
                found.multiple = true;
                found.innerHTML = options;
                if (keepBatch) {
                    const kept = Array.from(list.options).filter((option) => option.selected || 'inBatch' in option.dataset);
                    const values = new Set(kept.map((option) => option.value));
                    Array.from(found.options).forEach((option) => values.has(option.value) && option.remove());
                    kept.reverse().forEach((option) => found.prepend(option));
                }
                const all = document.createDocumentFragment();
                Array.from(found.options).forEach((option) => all.append(option));
                list.replaceChildren(all);
            });
            this.request = request;
            return request.always(() => {
                if (this.request === request) {
                    $.unblockUI();
                }
            });
        },

        // Fills an empty batch with the first samples of the list, up to the limit.
        fill() {
            const $box = $('#batchSamples').closest('.dualbox');
            $box.find('.dualbox-left .dualbox-list option').each((index, option) => {
                option.selected = !option.hidden;
            }).filter((index, option) => option.selected).slice(Number(this.limit()) || 0).prop('selected', false);
            $box.find('.dualbox-rightSelected').trigger('click');
        },

        showLimit() {
            const limit = this.limit();
            const count = this.chosen().length;
            $('.selectSamples').toggle(count === 0);
            if (!limit) {
                $('#alertText').text('');
                return;
            }
            $('#alertText').text(count > 0 ?
                "<?= _jsTranslate('Number of samples selected out of maximum number of samples allowed for the selected platform'); ?> : " + count + '/' + limit :
                "<?= _jsTranslate('Maximum number of samples allowed for the selected platform'); ?> : " + limit);
        },
    };

    $(function () {
        $('#batchSamples').on('dualbox:updateCounts', () => samplePicker.showLimit()).dualbox({
            texts: {
                available: "<?= _jsTranslate('Available samples'); ?>",
                selected: "<?= _jsTranslate('Selected samples'); ?>",
            },
        });
        $('#machine').on('change', () => samplePicker.showLimit());
    });
</script>
