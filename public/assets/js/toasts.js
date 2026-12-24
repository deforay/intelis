// Short messages in the top right corner that go away by themselves:
//   toast.success(message, title, milliseconds)    also error, warning and info
// The title and the message are shown as text. For markup, pass a DOM node or a jQuery
// object as the message.
window.toast = (function () {
    'use strict';

    const ICONS = {
        success: 'fa-circle-check',
        error: 'fa-circle-xmark',
        warning: 'fa-triangle-exclamation',
        info: 'fa-circle-info'
    };
    const FADE_MS = 300;
    let holder = null;

    function add(parent, tag, className, text) {
        const element = document.createElement(tag);
        element.className = className;
        element.textContent = text || '';
        parent.append(element);
        return element;
    }

    function close(box) {
        box.classList.remove('in');
        setTimeout(() => box.remove(), FADE_MS);
    }

    function show(type, message, title, time) {
        if (!holder) {
            holder = add(document.body, 'div', 'toasts');
            holder.setAttribute('aria-live', 'polite');
        }
        const box = add(holder, 'div', `toast ${type}`);
        const header = add(box, 'div', 'toast-header');
        add(header, 'span', `fa-solid ${ICONS[type]}`).setAttribute('aria-hidden', 'true');
        add(header, 'span', 'toast-title', String(title || toast.defaultTitles[type]));
        const button = add(header, 'button', 'toast-close', '\u00d7');
        button.type = 'button';
        button.setAttribute('aria-label', toast.closeLabel);
        button.addEventListener('click', () => close(box));
        const body = add(box, 'div', 'toast-body');
        if (message instanceof Node) {
            body.append(message);
        } else if (message && message.jquery) {
            body.append(...message.get());
        } else {
            body.textContent = message === null || message === undefined ? '' : String(message);
        }
        add(box, 'div', 'toast-time').style.animationDuration = `${time}ms`;
        void box.offsetWidth;  // so it slides in from the hidden state
        box.classList.add('in');
        setTimeout(() => close(box), time);
    }

    const toast = {
        closeLabel: 'Close',
        defaultTitles: { success: 'Success', error: 'Error', warning: 'Warning', info: 'Info' },
        success: (message, title, time = 4000) => show('success', message, title, time),
        error: (message, title, time = 5000) => show('error', message, title, time),
        warning: (message, title, time = 4500) => show('warning', message, title, time),
        info: (message, title, time = 4000) => show('info', message, title, time)
    };
    return toast;
}());
