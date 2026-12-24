/**
 * A list of suggestions under a text field.
 *
 *   Suggestions.batchCodes('#batchCode', 'vl');
 *   Suggestions.attach('#town', function (text) { return ['Practice Town']; });
 *
 * The source gets the typed text and returns the suggestions, or a promise of
 * them. The user may also type a value that is not in the list.
 */
window.Suggestions = (function () {
    'use strict';

    const WAIT = 300;
    const settings = new WeakMap();
    let list = null;
    let field = null;
    let active = -1;
    let timer = 0;
    let asked = 0;

    function hide() {
        clearTimeout(timer);
        asked++;
        active = -1;
        if (list) {
            list.hidden = true;
        }
        if (field) {
            field.setAttribute('aria-expanded', 'false');
            field.removeAttribute('aria-activedescendant');
        }
        field = null;
    }

    function isOpen(el) {
        return field === el && list !== null && !list.hidden;
    }

    function place() {
        const at = field.getBoundingClientRect();
        list.style.minWidth = at.width + 'px';
        const width = list.offsetWidth;
        const height = list.offsetHeight;
        const below = window.innerHeight - at.bottom;
        const above = below < height && at.top > below;
        list.style.left = Math.max(0, Math.min(at.left, document.documentElement.clientWidth - width)) + 'px';
        list.style.top = Math.max(0, above ? at.top - height : at.bottom) + 'px';
    }

    function mark(index) {
        const items = list.children;
        if (items[active]) {
            items[active].removeAttribute('aria-selected');
        }
        active = index;
        if (items[active]) {
            items[active].setAttribute('aria-selected', 'true');
            items[active].scrollIntoView({ block: 'nearest' });
            field.setAttribute('aria-activedescendant', items[active].id);
        } else {
            field.removeAttribute('aria-activedescendant');
        }
    }

    function pick(index) {
        const el = field;
        const value = list.children[index].textContent;
        hide();
        el.value = value;
        el.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function show(el, values) {
        if (!list) {
            list = document.createElement('ul');
            list.className = 'suggestions';
            list.id = 'suggestions';
            list.setAttribute('role', 'listbox');
            // The field keeps the focus while the user clicks or scrolls the list.
            list.addEventListener('mousedown', event => event.preventDefault());
            list.addEventListener('click', event => {
                const item = event.target.closest('li');
                if (item) {
                    pick(Array.from(list.children).indexOf(item));
                }
            });
            document.body.appendChild(list);
        }
        field = el;
        active = -1;
        list.replaceChildren(...values.map((value, index) => {
            const item = document.createElement('li');
            item.id = 'suggestion-' + index;
            item.setAttribute('role', 'option');
            item.textContent = value;
            return item;
        }));
        list.hidden = false;
        list.scrollTop = 0;
        el.setAttribute('aria-expanded', 'true');
        place();
    }

    function ask(el) {
        const { source, minLength } = settings.get(el);
        const text = el.value;
        clearTimeout(timer);
        if (text.length < minLength) {
            hide();
            return;
        }
        const mine = ++asked;
        Promise.resolve(source(text)).then(values => {
            // An answer that comes after the next key, or after the user left, is old.
            if (mine !== asked || document.activeElement !== el) {
                return;
            }
            if (Array.isArray(values) && values.length > 0) {
                show(el, values);
            } else {
                hide();
            }
        }, () => {
            if (mine === asked) {
                hide();
            }
        });
    }

    function onInput(event) {
        const el = event.currentTarget;
        // What is on the screen belongs to the text from before this key.
        hide();
        timer = setTimeout(() => ask(el), WAIT);
    }

    function onKey(event) {
        const el = event.currentTarget;
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (!isOpen(el)) {
                ask(el);
                return;
            }
            const count = list.children.length;
            // One step past either end is the typed text itself.
            const next = active + (event.key === 'ArrowDown' ? 1 : -1);
            mark(next < -1 ? count - 1 : (next >= count ? -1 : next));
        } else if (isOpen(el) && active >= 0 && (event.key === 'Enter' || event.key === 'Tab')) {
            if (event.key === 'Enter') {
                event.preventDefault();
            }
            pick(active);
        } else if (event.key === 'Escape' && isOpen(el)) {
            event.preventDefault();
            event.stopPropagation();
            hide();
        }
    }

    function attach(fields, source, options) {
        const found = typeof fields === 'string' ? document.querySelectorAll(fields) : [fields];
        for (const el of found) {
            const isNew = !settings.has(el);
            settings.set(el, { source: source, minLength: (options && options.minLength) ?? 1 });
            if (!isNew) {
                continue;
            }
            el.autocomplete = 'off';
            el.setAttribute('role', 'combobox');
            el.setAttribute('aria-autocomplete', 'list');
            el.setAttribute('aria-expanded', 'false');
            el.setAttribute('aria-controls', 'suggestions');
            el.addEventListener('input', onInput);
            el.addEventListener('keydown', onKey);
            el.addEventListener('blur', hide);
        }
    }

    function post(url, data) {
        return $.ajax({ url: url, type: 'post', dataType: 'json', data: data });
    }

    function batchCodes(fields, testType) {
        attach(fields, text => post('/batch/get-batch-code-helper.php', { search: text, type: testType }));
    }

    function manifestCodes(fields, module, manifestType) {
        attach(fields, text => post('/manifests/get-manifest-code.php', {
            search: text, module: module, manifestType: manifestType
        }), { minLength: 0 });
    }

    // The list stays under its field, also when a phone opens its keyboard.
    function follow(event) {
        if (field && event.target !== list) {
            place();
        }
    }
    window.addEventListener('resize', follow);
    window.addEventListener('scroll', follow, true);

    return { attach: attach, batchCodes: batchCodes, manifestCodes: manifestCodes };
})();
