/**
 * Lets the user drag the items of a list into another order, or move the item
 * that has the focus with Alt and an arrow key.
 *
 *   dragOrder(document.getElementById('sortableRow'), function (ids) { … });
 *
 * The function gets the ids of the items in their new order.
 */
function dragOrder(list, changed) {
    'use strict';

    const order = () => Array.from(list.children);
    const report = () => changed(order().map(item => item.id).filter(id => id !== ''));
    let dragged = null;
    let before = [];

    for (const item of order()) {
        item.draggable = true;
        item.tabIndex = 0;
    }

    list.addEventListener('dragstart', event => {
        dragged = event.target.closest('li');
        before = order();
        event.dataTransfer.effectAllowed = 'move';
        // Firefox starts a drag only when it carries something. Never the text of
        // the item: it holds a patient ID, and a drop in another program takes it.
        event.dataTransfer.setData('text/plain', '-');
        // The picture under the pointer is taken first, then the item fades.
        setTimeout(() => dragged && dragged.classList.add('is-dragged'));
    });

    // On the whole page, so a drop beside the list keeps the new order.
    document.addEventListener('dragover', event => {
        if (!dragged) {
            return;
        }
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        const over = order().find(item => {
            const at = item.getBoundingClientRect();
            return event.clientY >= at.top && event.clientY <= at.bottom;
        });
        if (!over || over === dragged) {
            return;
        }
        const at = over.getBoundingClientRect();
        const lower = event.clientY > at.top + at.height / 2;
        const next = lower ? over.nextElementSibling : over;
        if (next !== dragged && next !== dragged.nextElementSibling) {
            list.insertBefore(dragged, next);
        }
    });

    document.addEventListener('drop', event => {
        if (dragged) {
            event.preventDefault();
        }
    });

    list.addEventListener('dragend', event => {
        dragged.classList.remove('is-dragged');
        dragged = null;
        if (event.dataTransfer.dropEffect === 'none') {
            // Escape: back to the order from before the drag.
            list.append(...before);
        } else if (order().some((item, index) => item !== before[index])) {
            report();
        }
    });

    list.addEventListener('keydown', event => {
        const item = event.target.closest('li');
        if (!item || !event.altKey || (event.key !== 'ArrowUp' && event.key !== 'ArrowDown')) {
            return;
        }
        event.preventDefault();
        const other = event.key === 'ArrowUp' ? item.previousElementSibling : item.nextElementSibling;
        if (other) {
            list.insertBefore(item, event.key === 'ArrowUp' ? other : other.nextElementSibling);
            item.focus();
            report();
        }
    });
}
