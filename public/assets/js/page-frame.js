// The page frame: the side menu, its submenus, boxes that close, and the page height.
// It fires expanded.pushMenu, collapsed.pushMenu, expanded.tree and collapsed.tree.
(function ($) {
    'use strict';

    const PHONE_WIDTH = 767;
    const SLIDE_MS = 500;
    const $body = $(document.body);
    const onPhone = () => window.innerWidth <= PHONE_WIDTH;

    // The content reaches the bottom of the window, or the end of a longer menu.
    function fitHeight() {
        const height = selector => $(selector).outerHeight() || 0;
        const header = height('.main-header');
        const menu = height('.sidebar');
        const windowHeight = $(window).height();
        $('.content-wrapper').css(
            'min-height',
            menu + header <= windowHeight ? windowHeight - header - height('.main-footer') : menu
        );
    }

    // On a phone the menu slides over the page. On a wide screen it shrinks to its icons.
    function setMenu(open) {
        if (onPhone()) {
            $body.toggleClass('sidebar-open', open);
            if (!open) {
                $body.removeClass('sidebar-collapse');
            }
        } else {
            $body.toggleClass('sidebar-collapse', !open);
        }
        $body.trigger($.Event(open ? 'expanded.pushMenu' : 'collapsed.pushMenu'));
    }

    function closeSubmenu($item) {
        const $menu = $item.closest('.sidebar-menu');
        $item.removeClass('menu-open').children('.treeview-menu').stop().slideUp(SLIDE_MS, function () {
            $item.find('.treeview').removeClass('menu-open').find('.treeview-menu').hide();
            $menu.trigger('collapsed.tree');
        });
    }

    function openSubmenu($item) {
        const $menu = $item.closest('.sidebar-menu');
        $item.siblings('.menu-open, .active').each(function () {
            closeSubmenu($(this));
        });
        $item.addClass('menu-open').children('.treeview-menu').stop().slideDown(SLIDE_MS, function () {
            $menu.trigger('expanded.tree');
            $item.height('auto');
        });
    }

    function toggleBox($box) {
        const closed = $box.hasClass('collapsed-box');
        const $parts = $box.children('.box-body, .box-footer');
        $box.find('> .box-header > .box-tools').find(closed ? '.fa-plus' : '.fa-minus')
            .toggleClass('fa-plus fa-minus');
        if (closed) {
            $box.removeClass('collapsed-box');
            $parts.slideDown(SLIDE_MS);
        } else {
            $parts.slideUp(SLIDE_MS, () => $box.addClass('collapsed-box'));
        }
    }

    $(document)
        .on('click', '[data-toggle="push-menu"]', function (event) {
            event.preventDefault();
            setMenu(onPhone() ? !$body.hasClass('sidebar-open') : $body.hasClass('sidebar-collapse'));
        })
        .on('click', '.content-wrapper', function () {
            if (onPhone() && $body.hasClass('sidebar-open')) {
                setMenu(false);
            }
        })
        .on('click', '.sidebar-menu .treeview > a', function (event) {
            const $item = $(this).parent();
            event.preventDefault();
            if ($item.hasClass('menu-open')) {
                closeSubmenu($item);
            } else {
                openSubmenu($item);
            }
        })
        .on('click', '[data-widget="collapse"]', function (event) {
            event.preventDefault();
            toggleBox($(this).closest('.box'));
        })
        .on('expanded.tree collapsed.tree', '.sidebar-menu', fitHeight);

    // The heading of a table that scrolls sideways is a table of its own. Fit it to the rows
    // again once the menu gave the page more or less room.
    function fitTableHeadings(event) {
        if (event.target !== this || !$.fn.dataTable) {
            return;
        }
        $.fn.dataTable.tables().forEach(function (table) {
            if ($(table).closest('.dataTables_scrollBody').length) {
                $(table).DataTable().columns.adjust();
            }
        });
    }
    $('.content-wrapper').on('transitionend', fitTableHeadings);

    $(window).on('load', function () {
        $('.sidebar-menu').addClass('tree').find('.treeview.active').addClass('menu-open');
        $body.removeClass('hold-transition');
        $('body, html, .wrapper').css({ height: 'auto', 'min-height': '100%' });
        fitHeight();
        $(window).on('resize', fitHeight);
        $('.sidebar').on('transitionend', fitHeight);
    });
}(jQuery));
