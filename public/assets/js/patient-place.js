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

    /** The commune and health zone of the picked patient, for the change it triggers. */
    var picked = null;

    /** Names are compared without outer spaces: a saved name has lost them. */
    function text(value) {
        return String(value === null || value === undefined ? '' : value).trim();
    }

    /** Selects a place by its name. Some lists hold "id##code" and keep the name aside. */
    function choose(selector, name) {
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
        root.$(selector).val(option ? option.value : '').trigger('change');
    }

    /** Refills a list when the one above it changes, then runs next. Only the last change counts. */
    function refill(above, below, field, next) {
        var last = null;
        root.$(above).on('change', function () {
            var place = picked;
            picked = null;
            var fill = function () {
                if (place) {
                    next(place);
                }
            };
            var value = text(root.$(this).val());
            var request = last = {};
            if (value === '') {
                fill();
                return;
            }
            var data = {};
            data[field] = value;
            root.$.post(LISTS, data, function (options) {
                if (request === last && options !== '') {
                    root.$(below).html(options);
                }
            }).always(function () {
                if (request === last) {
                    fill();
                }
            });
        });
    }

    root.PatientPlace = {
        chooseProvince: function (name) {
            choose('#patientProvince', name);
        },

        /** The DRC forms: the communes follow the province, the health zones the commune. */
        watch: function () {
            refill('#patientProvince', '#patientZone', 'pName', function (place) {
                picked = place;
                choose('#patientZone', place.zone);
            });
            refill('#patientZone', '#patientDistrict', 'zName', function (place) {
                choose('#patientDistrict', place.district);
            });
        },

        /** The DRC forms: the province, then the commune and health zone once their lists have loaded. */
        pick: function (province, zone, district) {
            picked = { zone: zone, district: district };
            choose('#patientProvince', province);
        },
    };
})(window);
