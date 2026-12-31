/**
 * Where a patient lives, on the COVID-19 request forms: the province, and on the DRC
 * forms the commune and the health zone that depend on it.
 *
 * The add forms offer only the provinces of the user's own facilities, and a patient can
 * live in another one. A picked patient's place that is not in its list is added to it,
 * so that saving the form does not lose it.
 */
(function (root) {
    'use strict';

    var LISTS = '/covid-19/requests/get-province-district-list.php';

    /** The district of the picked patient, for the province change it triggers. */
    var pickedDistrict = null;

    /** The last district list asked for. An answer to an earlier request is dropped. */
    var lastDistricts = null;

    /** The province whose districts are in the list. */
    var listedProvince = null;

    /** Names are compared without outer spaces: a saved name has lost them. */
    function text(value) {
        return String(value === null || value === undefined ? '' : value).trim();
    }

    /**
     * Selects a place by its name, without a change event. Some lists hold "id##code" and
     * keep the name aside.
     */
    function keep(selector, name) {
        var list = root.document.querySelector(selector);
        name = text(name);
        var option = Array.from(list.options).find(function (each) {
            var own = each.getAttribute('data-name');
            return text(own === null ? each.value : own) === name;
        });
        if (!option && name !== '') {
            option = new root.Option(name, name);
            list.add(option);
        }
        root.$(selector).val(option ? option.value : '');
    }

    /** Selects a place by its name, and lets the list below it follow. */
    function choose(selector, name) {
        keep(selector, name);
        root.$(selector).trigger('change');
    }

    /**
     * Selects a district by its id. Records from the API or an import can hold its name
     * instead: with keep set, that selects the same district, or is added when the list
     * lacks it. An id is added only when the list did not load: it may well be right.
     */
    function chooseDistrict(district, keep, notLoaded) {
        var list = root.document.querySelector('#patientDistrict');
        district = text(district);
        var options = Array.from(list.options);
        var option = options.find(function (each) {
            return text(each.value) === district;
        }) || options.find(function (each) {
            return keep && text(each.text).toLowerCase() === district.toLowerCase();
        });
        if (!option && keep && district !== '' && (notLoaded || !/^\d+$/.test(district))) {
            option = new root.Option(district, district);
            list.add(option);
        }
        root.$('#patientDistrict').val(option ? option.value : '').trigger('change');
    }

    /**
     * Empties a list when the one above it changes, and loads its new options. What is chosen
     * while they load stays, whether by the user or for a picked patient. Only the last
     * change counts.
     */
    function refill(above, below, field) {
        var last = null;
        root.$(above).on('change', function () {
            var request = last = {};
            // The place chosen before is not in the new one above it
            choose(below, '');
            var value = text(root.$(this).val());
            if (value === '') {
                return;
            }
            var data = {};
            data[field] = value;
            root.$.post(LISTS, data, function (options) {
                if (request === last && options !== '') {
                    var chosen = root.$(below).val();
                    root.$(below).html(options);
                    keep(below, chosen);
                }
            });
        });
    }

    root.PatientPlace = {
        /** The district is for the forms that call fillDistricts when the province changes. */
        chooseProvince: function (name, district) {
            pickedDistrict = { district: district };
            choose('#patientProvince', name);
            pickedDistrict = null;
        },

        /**
         * Loads the districts of a province, then selects the picked patient's district, or
         * the given one when the province was not changed by a pick. The page stays blocked
         * until then, so that the form is not saved without the district.
         *
         * The first call shows the saved record, so its district is kept like a picked one.
         * After that the user is choosing another province, and it must not follow.
         */
        fillDistricts: function (province, district, emptyOption) {
            var chosen = pickedDistrict ? pickedDistrict.district : district;
            var keep = pickedDistrict !== null || lastDistricts === null;
            var request = lastDistricts = {};
            province = text(province);
            if (province === '') {
                root.$('#patientDistrict').html(emptyOption);
                listedProvince = null;
                // No list to check the id against, so the saved one is kept
                chooseDistrict(chosen, keep, true);
                root.$.unblockUI();
                return;
            }
            var loaded = false;
            root.$.blockUI();
            root.$.post('/internal/site-options', {
                pName: province, dName: text(chosen), requestType: 'patient', testType: 'covid19',
            }, function (data) {
                var options = String(data).split('###')[1];
                if (request === lastDistricts && options) {
                    root.$('#patientDistrict').html(options);
                    listedProvince = province;
                    loaded = true;
                }
            }).always(function () {
                if (request !== lastDistricts) {
                    return;
                }
                // Not the districts of the province before
                if (!loaded && listedProvince !== province) {
                    root.$('#patientDistrict').html(emptyOption);
                    listedProvince = null;
                }
                chooseDistrict(chosen, keep, !loaded);
                root.$.unblockUI();
            });
        },

        /** The DRC forms: the communes follow the province, the health zones the commune. */
        watch: function () {
            refill('#patientProvince', '#patientZone', 'pName');
            refill('#patientZone', '#patientDistrict', 'zName');
        },

        /**
         * The DRC forms: the whole place at once, not when the lists have loaded. A save or a
         * choice of the user can come before that.
         */
        pick: function (province, zone, district) {
            choose('#patientProvince', province);
            choose('#patientZone', zone);
            choose('#patientDistrict', district);
        },
    };
})(window);
