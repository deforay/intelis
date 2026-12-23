/**
 * The Outreach (no clinic) tick box of a request form.
 *
 * The box shows only for a test that allows Outreach samples (data-outreach on the
 * chosen test). A saved Outreach sample keeps it while its test stays the same.
 *
 * Ticked: the clinic is hidden and not needed, and the place can be typed. The
 * province and district stay as chosen, unless the district is no longer in use.
 * Every province the page opened with is offered again: a chosen clinic can leave
 * only the provinces of the user's clinics. Unticked: the clinics of the chosen
 * district are loaded again.
 */
/* global provinceName:writable, getFacilities */
var Outreach = (function () {
    'use strict';

    var provinces = null;
    // A saved Outreach sample may keep its district after the district was merged.
    var savedDistrict = null;

    function offerProvinces() {
        var province = $('#province');
        var chosen = province.val();
        province.html(provinces);
        province.val(chosen);
    }

    function dropRetiredDistricts() {
        $('#district option[data-retired]').filter(function () {
            return this.value !== savedDistrict;
        }).remove();
    }

    function show(ticked) {
        $('.outreachClinic').toggle(!ticked);
        $('.outreachPlace').toggle(ticked);
        $('#facilityId').prop('disabled', ticked).toggleClass('isRequired', !ticked);
        if (ticked) {
            $('.facilityDetails').hide();
        }
    }

    function change(ticked) {
        show(ticked);
        if (ticked) {
            $('#facilityId').val('').trigger('change.select2');
            $('#facilityCode').val('');
            // The page stops loading districts once a clinic was chosen first.
            if (typeof provinceName !== 'undefined') {
                provinceName = true;
            }
            offerProvinces();
            dropRetiredDistricts();
        } else {
            $('#outreachPlace').val('');
            if ($('#district').val()) {
                getFacilities();
            }
        }
    }

    function init() {
        var box = $('#outreach');
        if (!box.length) {
            return;
        }
        provinces = $('#province').html();
        savedDistrict = box.is(':checked') ? $('#district').val() : null;
        var test = $('#testType');
        var savedTest = box.is(':checked') ? test.val() : null;
        function offer() {
            var offered = test.find(':selected').data('outreach') === 'yes'
                || (savedTest !== null && test.val() === savedTest);
            $('.outreachChoice').toggle(offered);
            if (!offered && box.is(':checked')) {
                box.prop('checked', false);
                change(false);
            }
        }
        show(box.is(':checked'));
        offer();
        test.on('change', offer);
        box.on('change', function () {
            change(box.is(':checked'));
        });
        // The page loads the districts of a chosen province.
        $(document).ajaxComplete(function () {
            if (box.is(':checked')) {
                dropRetiredDistricts();
            }
        });
    }

    return { init: init };
})();

$(document).ready(Outreach.init);
