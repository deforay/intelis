/**
 * The pages cover themselves with $.blockUI() and uncover with $.unblockUI(). BlockBlock does the work.
 *
 * The message of $.blockUI({ message }) is HTML, so a page escapes any text it puts in.
 */
(function ($) {
    'use strict';

    $.blockUI = function (options) {
        BlockBlock.show(options?.message ? $('<div>').append(options.message)[0] : null);
    };

    $.unblockUI = BlockBlock.hide;
})(jQuery);
