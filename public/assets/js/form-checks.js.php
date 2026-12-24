<?php

// Form checks: Litmus (https://github.com/deforay/litmusjs) with the InteLIS settings.
// Pages call deforayValidator.init({ formId: '...' }) and mark fields with class names
// such as isRequired. To upgrade, copy dist/litmus.legacy.min.js from a Litmus release.
?>
<script type="text/javascript" src="<?= _asset('/assets/js/litmus.legacy.min.js') ?>"></script>
<script type="text/javascript">
    const isAnEmail = Litmus.rules.get('email').validate;
    Litmus.use({
        name: 'intelis',
        messages: {
            required: "<?= _jsTranslate('This field is required'); ?>",
            email: "<?= _jsTranslate('Please enter a valid email id'); ?>",
            numeric: "<?= _jsTranslate('Please enter a valid number.'); ?>",
            match: "<?= _jsTranslate('Please make sure password and confirm password are the same'); ?>"
        },
        rules: {
            // Litmus takes a dot at either end of the name, two dots together, and outer spaces.
            email: function (value) {
                return isAnEmail(value) && !/^[\s.]|\.\.|\.@|\s$/.test(value);
            }
        },
        // Phone numbers saved long ago hold other text too, so this class checks nothing.
        classes: { isMobile: '' },
        checks: [
            // A typed date that cannot be read (date-entry.js). The server saves it as empty.
            function (field) {
                return window.IntelisDateEntry ? IntelisDateEntry.problem(field) : '';
            }
        ]
    });
</script>
