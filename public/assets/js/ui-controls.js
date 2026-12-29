// Pop-ups, tabs, dropdowns, sections that open and close, tooltips, button groups
// and alerts that close. They use the markup, calls and events of Bootstrap 3 that
// InteLIS uses, and Bootstrap's styles draw them:
//   $('#x').modal('show' | 'hide')    show, shown, hide and hidden .bs.modal
//   $('a').tab('show')                show and shown .bs.tab
//   $('#x').collapse('show' | 'hide' | 'toggle')    ... .bs.collapse
//   $('[title]').tooltip()            data-placement="top | bottom", .tooltip('hide')
//   data-card="..."                   a card with labels and values, from HoverCard.php
//   showModal(url, width, height), closeModal()    another page in a pop-up
//   data-toggle="modal | tab | dropdown | collapse | buttons", data-dismiss="modal | alert"
(function ($) {
    'use strict';

    // Loaded twice, a click would open a menu and close it again.
    if ($.fn.modal) {
        return;
    }

    const FADE_MS = 300;
    const SLIDE_MS = 350;
    const TIP_FADE_MS = 150;
    const CARD_SHOW_MS = 200;  // so that the mouse can cross a list without opening cards
    const CARD_HIDE_MS = 150;  // so that the mouse can move onto the card

    // The element a link or button points at.
    function targetOf(link) {
        const target = link.getAttribute('data-target') || link.getAttribute('href') || '';
        return /^#[\w-]+$/.test(target) ? $(document.getElementById(target.slice(1)) || []) : $();
    }

    // Fire an event that a page can stop. True when the action goes on.
    function allowed($element, name, relatedTarget) {
        const event = $.Event(name, { relatedTarget });
        $element.trigger(event);
        return !event.isDefaultPrevented();
    }

    // ---- Pop-ups ----

    const popUps = [];  // the open ones, the last on top

    const option = (element, name) => element.getAttribute('data-' + name);
    const fadeTime = element => (element.classList.contains('fade') ? FADE_MS : 0);

    // The one opened last lies on top, whatever their order in the page. The earlier
    // ones move down to just above the backdrops (1040).
    function arrange() {
        popUps.forEach(({ element }, i) => {
            element.style.zIndex = i < popUps.length - 1 ? 1041 + i : '';
        });
    }

    function lockPage() {
        const scrollbar = window.innerWidth - document.documentElement.clientWidth;
        $(document.body).css('padding-right', scrollbar > 0 ? scrollbar : '').addClass('modal-open');
    }

    function showPopUp(element, relatedTarget) {
        const $element = $(element);
        if (popUps.some(open => open.element === element) || !allowed($element, 'show.bs.modal', relatedTarget)) {
            return;
        }
        if (element.popUpEnd) {
            element.popUpEnd();  // still fading out from the last time
        }
        const popUp = { element, returnTo: document.activeElement };
        if (!popUps.length) {
            lockPage();
        }
        popUps.push(popUp);
        arrange();
        if (option(element, 'backdrop') !== 'false') {
            popUp.backdrop = $('<div class="modal-backdrop">').toggleClass('fade', !!fadeTime(element))
                .appendTo(document.body)[0];
        }
        if (!element.parentNode) {
            document.body.append(element);
        }
        $element.show().scrollTop(0);
        void element.offsetWidth;  // so the fade starts from the hidden state
        $element.add(popUp.backdrop || []).addClass('in');
        clearTimeout(element.popUpTimer);
        element.popUpTimer = setTimeout(function () {
            if (!element.contains(document.activeElement)) {
                element.focus();
            }
            $element.trigger($.Event('shown.bs.modal', { relatedTarget }));
        }, fadeTime(element));
    }

    function hidePopUp(element) {
        const $element = $(element);
        const popUp = popUps.find(open => open.element === element);
        if (!popUp || !allowed($element, 'hide.bs.modal')) {
            return;
        }
        popUps.splice(popUps.indexOf(popUp), 1);
        arrange();
        $element.add(popUp.backdrop || []).removeClass('in');
        clearTimeout(element.popUpTimer);
        element.popUpEnd = function () {
            clearTimeout(element.popUpTimer);
            element.popUpEnd = null;
            $element.hide();
            $(popUp.backdrop || []).remove();
            if (!popUps.length) {
                $(document.body).removeClass('modal-open').css('padding-right', '');
            }
            if (popUp.returnTo && popUp.returnTo.isConnected) {
                popUp.returnTo.focus({ preventScroll: true });
            }
            $element.trigger('hidden.bs.modal');
        };
        element.popUpTimer = setTimeout(element.popUpEnd, fadeTime(element));
    }

    $.fn.modal = function (action) {
        return this.each(function () {
            const open = popUps.some(popUp => popUp.element === this);
            if (action === 'hide' || (action === 'toggle' && open)) {
                hidePopUp(this);
            } else {
                showPopUp(this);
            }
        });
    };

    // ---- Another page in a pop-up ----

    // showModal('/support/index.php', 900, 520) opens a page. That page closes it with
    // window.parent.closeModal().
    window.showModal = function (url, width, height) {
        let popUp = document.getElementById('dDiv');
        if (!popUp) {
            popUp = $('<div class="modal fade page-pop-up" id="dDiv" tabindex="-1" role="dialog" aria-modal="true">'
                + '<div class="modal-dialog"><div class="modal-content">'
                + '<button type="button" class="page-pop-up-close" data-dismiss="modal">&times;</button>'
                + '<iframe id="dFrame" referrerpolicy="no-referrer"></iframe></div></div></div>')
                .on('hidden.bs.modal', () => { document.getElementById('dFrame').src = ''; })
                .appendTo(document.body)[0];
            $(popUp).find('button').attr('aria-label', showModal.closeLabel);
            $(popUp).find('iframe').attr('title', showModal.pageLabel);
        }
        popUp.style.setProperty('--width', `${parseInt(width, 10)}px`);
        popUp.style.setProperty('--height', `${parseInt(height, 10)}px`);
        showPopUp(popUp);  // first: one that is still fading out empties the frame
        document.getElementById('dFrame').src = url;
    };
    showModal.closeLabel = 'Close';
    showModal.pageLabel = 'Details';

    // At once, without the fade: the Support page takes a picture of the page right after.
    window.closeModal = function () {
        const popUp = document.getElementById('dDiv');
        if (popUp) {
            hidePopUp(popUp);
            if (popUp.popUpEnd) {
                popUp.popUpEnd();
            }
        }
    };

    // ---- Tabs ----

    function showTab(link) {
        const $link = $(link);
        const $item = $link.closest('li');
        const $pane = targetOf(link);
        const $earlier = $link.closest('ul').find('> .active > a');
        if ($item.hasClass('active') || !allowed($link, 'show.bs.tab', $earlier[0])) {
            return;
        }
        $item.addClass('active').siblings('.active').removeClass('active');
        $link.attr('aria-expanded', true);
        $earlier.attr('aria-expanded', false);
        $pane.siblings('.active').removeClass('active in');
        $pane.addClass('active in');
        $link.trigger($.Event('shown.bs.tab', { relatedTarget: $earlier[0] }));
    }

    $.fn.tab = function () {
        return this.each(function () {
            showTab(this);
        });
    };

    // ---- Sections that open and close ----

    function setSection(element, open) {
        const $element = $(element);
        if ($element.hasClass('collapsing') || $element.hasClass('in') === open
            || !allowed($element, open ? 'show.bs.collapse' : 'hide.bs.collapse')) {
            return;
        }
        $('[data-toggle="collapse"]').filter((_, link) => targetOf(link)[0] === element)
            .toggleClass('collapsed', !open).attr('aria-expanded', open);
        $element.attr('aria-expanded', open);
        // The style of "collapsing" slides the height from one value to the other.
        $element.height(open ? 0 : $element.height());
        void element.offsetHeight;
        $element.removeClass('collapse in').addClass('collapsing').height(open ? element.scrollHeight : 0);
        setTimeout(function () {
            $element.removeClass('collapsing').addClass('collapse').toggleClass('in', open).height('')
                .trigger(open ? 'shown.bs.collapse' : 'hidden.bs.collapse');
        }, SLIDE_MS);
    }

    $.fn.collapse = function (action) {
        return this.each(function () {
            setSection(this, action === 'show' || (action !== 'hide' && !this.classList.contains('in')));
        });
    };

    // ---- Dropdowns ----

    function closeDropdowns(except) {
        $('[data-toggle="dropdown"]').each(function () {
            const $holder = $(this).parent();
            if (this !== except && $holder.hasClass('open')) {
                $(this).attr('aria-expanded', false);
                $holder.removeClass('open').trigger($.Event('hidden.bs.dropdown', { relatedTarget: this }));
            }
        });
    }

    // Up, Down and Space open a dropdown. Up and Down then move through its links.
    function moveInDropdown(event) {
        const $toggle = $(event.target).closest('[data-toggle="dropdown"]');
        if ($toggle.length && (event.key === ' ' || !$toggle.parent().hasClass('open'))) {
            event.preventDefault();
            $toggle.trigger('click');
            return;
        }
        const $holder = $(event.target).closest('.open');
        const $links = $holder.find('.dropdown-menu li:not(.disabled):visible a');
        if (!$holder.children('[data-toggle="dropdown"]').length || !$links.length
            || event.key === ' ' || $(event.target).is('input, textarea, select')) {
            return;
        }
        event.preventDefault();
        const now = $links.index(event.target);
        const next = event.key === 'ArrowDown' ? now + 1 : Math.max(now - 1, 0);
        $links.eq(Math.min(next, $links.length - 1)).trigger('focus');
    }

    // ---- Tooltips ----

    let tip = null;  // the one shown: { element, $box }
    let cardTimer = 0;

    // Hides the one shown. With an element, only when it is that element's.
    function hideTip(element) {
        if (tip && (!element || tip.element === element)) {
            tip.element.removeAttribute('aria-describedby');
            const $box = tip.$box.removeClass('in');
            setTimeout(() => $box.remove(), TIP_FADE_MS);
            tip = null;
        }
    }

    // Labels and values, or a table when the card has a heading for each column
    function cardContent({ head, rows }) {
        const line = (cells, tag) => $('<tr>').append(cells.map((text, i) => {
            const alone = cells.length === 1 && !head;
            return $(`<${tag}>`).text(text).attr('colspan', alone ? 2 : null)
                .toggleClass('card-label', !head && !alone && i === 0);
        }));
        return $('<table>').toggleClass('card-table', !!head).append(
            head ? $('<thead>').append(line(head, 'th')) : null,
            $('<tbody>').append(rows.map(cells => line(cells, 'td')))
        );
    }

    function showTip(element) {
        const card = element.getAttribute('data-card');
        const text = card || element.getAttribute('data-original-title');
        if (!text || !element.isConnected || (tip && tip.element === element)) {
            return;
        }
        clearTimeout(cardTimer);
        hideTip();
        let below = element.tipPlacement === 'bottom';
        const id = 'tooltip' + Math.floor(Math.random() * 1e6);
        const $box = $('<div class="tooltip fade" role="tooltip"><div class="tooltip-arrow"></div>'
            + '<div class="tooltip-inner"></div></div>').attr('id', id).addClass(below ? 'bottom' : 'top');
        if (card) {
            $box.addClass('hover-card').find('.tooltip-inner').append(cardContent(JSON.parse(card)));
        } else {
            $box.find('.tooltip-inner').text(text);
        }
        $box.css({ top: 0, left: 0, display: 'block' });
        // Next to its element: the box around both then limits how wide it gets
        const container = card ? document.body : element.tipContainer;
        container ? $box.appendTo(container) : $box.insertAfter(element);

        const place = element.getBoundingClientRect();
        if (card && place.top < $box.outerHeight(true)) {
            below = true;
            $box.removeClass('top').addClass('bottom');
        }
        const width = $box[0].offsetWidth;
        const middle = window.scrollX + place.left + place.width / 2;
        const gap = parseFloat($box.css('margin-top'));
        const top = () => window.scrollY + gap + (below ? place.bottom : place.top - $box[0].offsetHeight);
        $box.offset({ top: top(), left: middle - width / 2 });
        // Inside the window, with the arrow still at the element
        const most = window.scrollX + document.documentElement.clientWidth - $box[0].offsetWidth;
        const left = Math.max(window.scrollX, Math.min(middle - width / 2, most));
        $box.offset({ top: top(), left }).find('.tooltip-arrow').css('left', middle - left);
        $box.addClass('in');
        element.setAttribute('aria-describedby', id);
        tip = { element, $box };
    }

    // The rich text box also calls it, with settings of its own, and with 'hide'.
    $.fn.tooltip = function (settings) {
        return this.each(function () {
            if (settings === 'hide') {
                hideTip(this);
                return;
            }
            const { placement = option(this, 'placement'), trigger = 'hover focus', container } = settings || {};
            this.tipPlacement = placement;
            this.tipContainer = container;
            const onFocus = trigger.includes('focus');
            const title = this.getAttribute('title');
            if (title) {
                // The browser would show its own next to this one.
                $(this).attr({ 'data-original-title': title, title: '' });
            }
            $(this).off('.uiTip')
                .on(onFocus ? 'mouseenter.uiTip focusin.uiTip' : 'mouseenter.uiTip', () => showTip(this))
                .on('mouseleave.uiTip', () => (onFocus && this === document.activeElement) || hideTip(this))
                .on('focusout.uiTip', () => this.matches(':hover') || hideTip(this));
        });
    };

    // ---- What the user clicks and types ----

    $(document)
        .on('mouseenter', '[data-card]', function () {
            clearTimeout(cardTimer);
            cardTimer = setTimeout(() => showTip(this), CARD_SHOW_MS);
        })
        .on('mouseenter', '.hover-card', () => clearTimeout(cardTimer))
        .on('mouseleave', '[data-card], .hover-card', function () {
            clearTimeout(cardTimer);
            cardTimer = setTimeout(() => hideTip(), CARD_HIDE_MS);
        })
        .on('focusin', '[data-card]', function () {
            // The keyboard. A click also gives the focus, but the mouse shows the card already.
            if (this.matches(':focus-visible')) {
                showTip(this);
            }
        })
        .on('focusout', '[data-card]', function () {
            // A press on the card, to select its text, takes the focus away
            if (!document.querySelector('.hover-card:hover')) {
                hideTip(this);
            }
        })
        .on('click', '[data-toggle="modal"]', function (event) {
            event.preventDefault();
            targetOf(this).each((_, element) => showPopUp(element, this));
        })
        .on('click', '[data-dismiss="modal"]', function (event) {
            event.preventDefault();
            $(this).closest('.modal').modal('hide');
        })
        // A click beside the pop-up closes it. One that began inside it, such as selecting text, does not.
        .on('mousedown', '.modal', function (event) {
            this.pressedBeside = event.target === this;
        })
        .on('click', '.modal', function (event) {
            if (event.target === this && this.pressedBeside && option(this, 'backdrop') !== 'static') {
                hidePopUp(this);
            }
        })
        .on('click', '[data-toggle="tab"]', function (event) {
            event.preventDefault();
            showTab(this);
        })
        .on('click', '[data-toggle="collapse"]', function (event) {
            event.preventDefault();
            targetOf(this).collapse('toggle');
        })
        .on('click', '[data-dismiss="alert"]', function (event) {
            event.preventDefault();
            $(this).closest('.alert').remove();
        })
        .on('click', '[data-toggle="dropdown"]', function (event) {
            event.preventDefault();
            const $holder = $(this).parent();
            const open = !$holder.hasClass('open');
            closeDropdowns(this);
            $holder.toggleClass('open', open).trigger(
                $.Event(open ? 'shown.bs.dropdown' : 'hidden.bs.dropdown', { relatedTarget: this })
            );
            $(this).attr('aria-expanded', open);
        })
        .on('click', function (event) {
            const inside = $(event.target).closest('[data-toggle="dropdown"], .dropdown-menu form')[0];
            if (!inside) {
                closeDropdowns();
            }
        })
        // A group of radio buttons or checkboxes that look like buttons
        .on('change', '[data-toggle="buttons"] input', function () {
            $(this).closest('[data-toggle="buttons"]').find('input').each(function () {
                $(this).closest('.btn').toggleClass('active', this.checked);
            });
        })
        .on('focusin focusout', '[data-toggle="buttons"] input', function (event) {
            $(this).closest('.btn').toggleClass('focus', event.type === 'focusin');
        })
        .on('keydown', function (event) {
            if (['ArrowDown', 'ArrowUp', ' '].includes(event.key)) {
                moveInDropdown(event);
            }
            if (event.key !== 'Escape') {
                return;
            }
            clearTimeout(cardTimer);
            hideTip();
            const top = popUps[popUps.length - 1];
            // Escape in a list or calendar that a field of the pop-up opened closes only that.
            const inPopUp = top && (top.element.contains(event.target) || event.target === document.body);
            if (inPopUp && option(top.element, 'keyboard') !== 'false') {
                hidePopUp(top.element);
            }
            const $open = $(event.target).closest('.open').children('[data-toggle="dropdown"]');
            closeDropdowns();
            $open.trigger('focus');
        })
        // An element that the page replaced leaves no tooltip behind.
        .on('mouseover', function () {
            if (tip && !tip.element.isConnected) {
                hideTip();
            }
        })
        // The keyboard stays in the pop-up on top.
        .on('focusin', function (event) {
            const top = popUps[popUps.length - 1];
            if (top && !top.element.contains(event.target)
                && !$(event.target).closest('.select2-container, .mentat-list, .date-picker, .daterangepicker').length) {
                top.element.focus();
            }
        });
}(jQuery));
