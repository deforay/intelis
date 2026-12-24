/**
 * The calendar of date and date-time fields, with lists for the hour and the minute.
 *
 *   $('#a').datepicker({ minDate: '-48m', maxDate: 'Today', yearRange: '1926:2026' })
 *   $('#b').datetimepicker({ onSelect: function (text) {} })
 *   $('#c').timepicker()
 *   $('#a').datepicker('getDate' | 'setDate' | 'option' | 'show' | 'hide' | 'destroy', ...)
 *
 * A limit is a Date, a date as the field shows it, days from today (0), or an offset
 * from today ('+7d', '-48m'). 'Today' is today. Limits are whole days. A second call for
 * the same field is ignored: change its settings with 'option'.
 *
 * The field's text is the only record of the date. The calendar reads it when it
 * opens and while the user types (date-entry.js), and writes it when a day or a time
 * is picked. Months and days have the page's language here, and English names in the
 * field, because the server reads those.
 */
(function (root, $) {
    'use strict';

    const labels = { now: 'Now', done: 'Done', time: 'Time', previous: 'Previous month', next: 'Next month' };
    const fields = new WeakMap();  // each field's settings
    let displayFormat = 'DD-MMM-YYYY';
    let open = null;    // the field whose calendar is open
    let shown = null;   // the first day of the month on the screen
    let quiet = false;  // the focus goes back to the field, and must not open it again
    let box = null;

    const pad = n => String(n).padStart(2, '0');
    const dayOf = date => new Date(date.getFullYear(), date.getMonth(), date.getDate());
    const monthOf = date => new Date(date.getFullYear(), date.getMonth(), 1);
    const today = () => dayOf(new Date());
    const isDate = value => Object.prototype.toString.call(value) === '[object Date]' && !isNaN(value);

    function fromText(text) {
        const read = root.IntelisDateEntry.parse(text);
        return read.ok ? new Date(read.year, read.month - 1, read.day, read.hour || 0, read.minute || 0) : null;
    }

    // What the field holds, or null.
    function valueOf(el) {
        if (!fields.get(el).timeOnly) {
            return fromText(el.value);
        }
        const time = /^(\d{1,2}):(\d{2})/.exec(el.value);
        const date = today();
        return time ? new Date(date.setHours(time[1], time[2])) : null;
    }

    function limitOf(limit) {
        if (limit === null || limit === undefined || limit === '') {
            return null;
        }
        if (typeof limit === 'object') {
            return isDate(limit) ? dayOf(limit) : null;
        }
        const date = today();
        if (typeof limit === 'number') {
            date.setDate(date.getDate() + limit);
            return date;
        }
        const written = fromText(limit);
        if (written) {
            return dayOf(written);
        }
        for (const [, count, unit] of limit.matchAll(/([+-]?\d+)\s*([dwmy])/gi)) {
            const step = unit.toLowerCase();
            if (step === 'm' || step === 'y') {
                const day = date.getDate();
                date.setMonth(date.getMonth() + count * (step === 'y' ? 12 : 1), 1);
                date.setDate(Math.min(day, new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate()));
            } else {
                date.setDate(date.getDate() + count * (step === 'w' ? 7 : 1));
            }
        }
        return date;
    }

    // The first and the last day the field offers.
    function limitsOf(el) {
        const settings = fields.get(el) || {};
        return { min: limitOf(settings.minDate), max: limitOf(settings.maxDate) };
    }

    // The date itself, or the nearest day the field offers at the same time.
    function held(el, date) {
        const { min, max } = limitsOf(el);
        const day = dayOf(date);
        const nearest = min && day < min ? min : max && day > max ? max : day;
        return new Date(nearest.getFullYear(), nearest.getMonth(), nearest.getDate(), date.getHours(), date.getMinutes());
    }

    function write(el, date) {
        const { time, timeOnly } = fields.get(el);
        const clock = `${pad(date.getHours())}:${pad(date.getMinutes())}`;
        el.value = timeOnly ? clock : root.dayjs(date).format(displayFormat) + (time ? ` ${clock}` : '');
    }

    function pick(el, date) {
        const settings = fields.get(el);
        write(el, settings.timeOnly ? date : held(el, date));
        if (settings.time) {
            shown = monthOf(valueOf(el));
            draw();
        } else {
            close(true);
        }
        if (settings.onSelect) {
            settings.onSelect.call(el, el.value, {});
        }
        if (settings.time || !settings.onSelect) {
            $(el).trigger('change');
        }
    }

    // ---- Drawing ----

    function make(parent, tag, className, text) {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text === undefined ? '' : text;
        if (tag === 'button') {
            element.type = 'button';
        }
        parent.append(element);
        return element;
    }

    function list(parent, name, label, values, chosen, textOf, onChange) {
        const select = make(parent, 'select', `date-picker-${name}`);
        select.setAttribute('aria-label', label);
        for (const value of values) {
            select.add(new Option(textOf(value), value, false, value === chosen));
        }
        select.addEventListener('change', () => {
            onChange(Number(select.value));
            const again = box.querySelector(`.date-picker-${name}`);
            if (open && again) {
                again.focus();
            }
        });
    }

    const numbers = (from, to) => Array.from({ length: Math.max(0, to - from + 1) }, (_, i) => from + i);
    const nameOf = (date, options) => {
        try {
            return new Intl.DateTimeFormat(document.documentElement.lang.replace('_', '-') || 'en', options).format(date);
        } catch (e) {
            return new Intl.DateTimeFormat('en', options).format(date);
        }
    };

    function yearsOf(el, min, max) {
        const now = new Date().getFullYear();
        const year = text => (/^[+-]/.test(text) ? now + Number(text) : Number(text));
        const [from, to] = String(fields.get(el).yearRange || '-10:+10').split(':').map(year);
        const years = numbers(min ? Math.max(from, min.getFullYear()) : from, max ? Math.min(to, max.getFullYear()) : to);
        return years.includes(shown.getFullYear())
            ? years : [...years, shown.getFullYear()].sort((a, b) => a - b);
    }

    function drawMonth(value, min, max) {
        const year = shown.getFullYear();
        const month = shown.getMonth();
        const show = (y, m) => {
            shown = new Date(y, m, 1);
            draw();
        };
        const header = make(box, 'div', 'date-picker-header');
        const back = make(header, 'button', 'date-picker-previous', '\u2039');
        back.setAttribute('aria-label', labels.previous);
        back.disabled = Boolean(min) && shown <= min;
        back.addEventListener('click', () => show(year, month - 1));
        const first = min && min.getFullYear() === year ? min.getMonth() : 0;
        const last = max && max.getFullYear() === year ? max.getMonth() : 11;
        list(header, 'month', nameOf(shown, { month: 'long' }), numbers(first, last), month,
            m => nameOf(new Date(2026, m, 1), { month: 'short' }), m => show(year, m));
        list(header, 'year', String(year), yearsOf(open, min, max), year, String, y => {
            const start = held(open, new Date(y, month, 1));
            show(start.getFullYear(), start.getMonth());
        });
        const on = make(header, 'button', 'date-picker-next', '\u203a');
        on.setAttribute('aria-label', labels.next);
        on.disabled = Boolean(max) && new Date(year, month + 1, 1) > max;
        on.addEventListener('click', () => show(year, month + 1));

        const grid = make(box, 'div', 'date-picker-days');
        numbers(0, 6).forEach(d => {
            make(grid, 'span', 'date-picker-weekday', nameOf(new Date(2026, 1, 1 + d), { weekday: 'short' }).slice(0, 2));
        });
        const chosen = value ? dayOf(value).getTime() : 0;
        const count = new Date(year, month + 1, 0).getDate();
        numbers(1, count).forEach(d => {
            const date = new Date(year, month, d);
            const day = make(grid, 'button', 'date-picker-day', d);
            day.tabIndex = -1;
            day.style.gridColumnStart = d === 1 ? date.getDay() + 1 : '';
            day.disabled = Boolean((min && date < min) || (max && date > max));
            day.classList.toggle('today', date.getTime() === today().getTime());
            if (date.getTime() === chosen) {
                day.classList.add('chosen');
                day.setAttribute('aria-current', 'date');
            }
            day.setAttribute('aria-label', nameOf(date, { dateStyle: 'full' }));
            day.addEventListener('click', () => {
                const now = valueOf(open) || value;
                pick(open, new Date(year, month, d, now ? now.getHours() : 0, now ? now.getMinutes() : 0));
            });
        });
    }

    function drawTime(value) {
        const at = value || held(open, today());
        // From the field as it is now: the user may have typed since the lists were drawn.
        // Half a time cannot be read: the day on the screen counts then.
        const change = (hour, minute) => {
            const date = valueOf(open) || new Date(at);
            date.setHours(hour === null ? date.getHours() : hour, minute === null ? date.getMinutes() : minute);
            pick(open, date);
        };
        const row = make(box, 'div', 'date-picker-time');
        make(row, 'span', 'date-picker-label', labels.time);
        list(row, 'hour', labels.time, numbers(0, 23), at.getHours(), pad, h => change(h, null));
        make(row, 'span', '', ':');
        list(row, 'minute', labels.time, numbers(0, 59), at.getMinutes(), pad, m => change(null, m));

        const buttons = make(box, 'div', 'date-picker-buttons');
        make(buttons, 'button', 'btn btn-default btn-xs', labels.now).addEventListener('click', () => pick(open, new Date()));
        make(buttons, 'button', 'btn btn-default btn-xs', labels.done).addEventListener('click', () => close(true));
    }

    function draw() {
        const { time, timeOnly } = fields.get(open);
        const { min, max } = limitsOf(open);
        const value = valueOf(open);
        box.replaceChildren();
        if (!timeOnly) {
            drawMonth(value, min, max);
        }
        if (time) {
            drawTime(value);
        }
        place();
    }

    // Under the field, or above it when there is no room below.
    function place() {
        const field = open.getBoundingClientRect();
        const { offsetWidth: width, offsetHeight: height } = box;
        const below = field.bottom + height <= window.innerHeight || field.top < height;
        box.style.top = `${below ? field.bottom : field.top - height}px`;
        box.style.left = `${Math.max(0, Math.min(field.left, document.documentElement.clientWidth - width))}px`;
    }

    function show(el) {
        if (open === el || el.disabled || $(el).data('daterangepicker')) {
            return;
        }
        open = el;
        shown = monthOf(held(el, valueOf(el) || new Date()));
        if (!box) {
            box = make(document.body, 'div', 'date-picker');
            box.setAttribute('role', 'dialog');
            // The field keeps the focus while the user clicks in the calendar. The lists need it.
            box.addEventListener('mousedown', event => {
                if (!event.target.closest('select')) {
                    event.preventDefault();
                }
            });
        }
        box.hidden = false;
        draw();
    }

    function close(toField) {
        const el = open;
        if (!el) {
            return;
        }
        open = null;
        box.hidden = true;
        if (toField && el.isConnected && document.activeElement !== el) {
            quiet = true;
            el.focus({ preventScroll: true });
            quiet = false;
        }
    }

    // ---- Keyboard, focus and clicks ----

    const STEPS = { ArrowLeft: -1, ArrowRight: 1, ArrowUp: -7, ArrowDown: 7 };

    function focusDay(date) {
        date = dayOf(held(open, date));
        if (monthOf(date).getTime() !== shown.getTime()) {
            shown = monthOf(date);
            draw();
        }
        box.querySelectorAll('.date-picker-day')[date.getDate() - 1].focus();
    }

    function onKey(event) {
        const el = event.target;
        const inBox = open && box.contains(el);
        if (event.key === 'Escape' && open && (inBox || el === open)) {
            event.preventDefault();
            event.stopPropagation();  // a pop-up around the field stays open
            close(true);
        } else if (event.key === 'ArrowDown' && fields.has(el) && !fields.get(el).timeOnly) {
            event.preventDefault();
            show(el);
            if (open === el) {
                focusDay(valueOf(el) || new Date());
            }
        } else if (inBox && el.matches('.date-picker-day')) {
            const date = new Date(shown.getFullYear(), shown.getMonth(), Number(el.textContent));
            if (STEPS[event.key]) {
                date.setDate(date.getDate() + STEPS[event.key]);
            } else if (event.key === 'PageUp' || event.key === 'PageDown') {
                const month = shown.getMonth() + (event.key === 'PageUp' ? -1 : 1);
                const last = new Date(shown.getFullYear(), month + 1, 0);
                date.setTime(Math.min(new Date(shown.getFullYear(), month, date.getDate()), last));
            } else {
                return;
            }
            event.preventDefault();
            focusDay(date);
        }
    }

    function outside(target) {
        return open && target !== open && !box.contains(target);
    }

    if (typeof document !== 'undefined') {
        document.addEventListener('focusin', event => {
            if (outside(event.target)) {
                close();
            }
            if (!quiet && fields.has(event.target)) {
                show(event.target);
            }
        });
        document.addEventListener('click', event => {
            if (fields.has(event.target) && document.activeElement === event.target) {
                show(event.target);
            }
        });
        document.addEventListener('mousedown', event => {
            if (outside(event.target)) {
                close();
            }
        }, true);
        document.addEventListener('keydown', onKey, true);
        window.addEventListener('resize', () => open && place());
        window.addEventListener('scroll', () => open && place(), true);
    }

    // ---- The calls that pages make ----

    const commands = {
        setDate(el, date) {
            // new Date(null), from a page that read an empty field, is the year 1970.
            const given = isDate(date) && date.getTime() !== 0 ? date : null;
            if (given) {
                write(el, held(el, given));
            } else {
                el.value = '';
            }
            if (fields.get(el).time) {
                $(el).trigger('change');
            }
        },
        option(el, name, value) {
            Object.assign(fields.get(el), typeof name === 'object' ? name : { [name]: value });
            if (open === el) {
                draw();
            }
        },
        show,
        hide: () => close(),
        destroy(el) {
            if (open === el) {
                close();
            }
            fields.delete(el);
            el.classList.remove('hasDatepicker');
        }
    };

    function plugin(kind) {
        return function (command, ...values) {
            if (command === 'getDate') {  // the first field answers
                return this[0] && fields.has(this[0]) ? valueOf(this[0]) : null;
            }
            return this.each(function () {
                if (typeof command === 'string') {
                    if (fields.has(this)) {
                        commands[command](this, ...values);
                    }
                } else if (!fields.has(this)) {
                    fields.set(this, { ...command, ...kind });
                    this.classList.add('hasDatepicker');
                    this.autocomplete = 'off';
                }
            });
        };
    }

    $.fn.datepicker = plugin({});
    $.fn.datetimepicker = plugin({ time: true });
    $.fn.timepicker = plugin({ time: true, timeOnly: true });

    root.IntelisDatePicker = {
        configure(options) {
            displayFormat = options.displayFormat || displayFormat;
            Object.assign(labels, options.labels);
        },
        limits: limitsOf,
        // The user typed another date.
        refresh(el) {
            const value = open === el ? valueOf(el) : null;
            if (value) {
                shown = monthOf(held(el, value));
                draw();
            }
        },
        hide: () => close()
    };
}(window, jQuery));
