/*
 * Filter chips above the roles and users lists (AccessTypeUtility::filterChipsMarkup).
 *
 * Each group is one choice: All / Cloud LIS / STS, and All / Active / Inactive.
 *
 *   var chips = ListChips('#listChips', function () { oTable.fnDraw(); });
 *   chips.access();  // '', 'testing-lab' or 'collection-site'
 *   chips.status();  // '', 'active' or 'inactive'
 */
function ListChips(selector, onChange) {
    var $root = $(selector);

    function pressed(group) {
        return $root.find('.list-chip[data-group="' + group + '"][aria-pressed="true"]');
    }

    $root.on('click', '.list-chip', function () {
        var $chip = $(this);
        if ($chip.attr('aria-pressed') === 'true') {
            return;
        }
        $root.find('.list-chip[data-group="' + $chip.data('group') + '"]').attr('aria-pressed', 'false');
        $chip.attr('aria-pressed', 'true');
        onChange();
    });

    return {
        access: function () {
            return String(pressed('access').data('value') || '');
        },
        status: function () {
            return String(pressed('status').data('value') || '');
        }
    };
}
