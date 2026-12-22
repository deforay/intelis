<?php

use App\Services\AppMenuService;
use App\Services\TestSettingsMenu;
use App\Exceptions\SystemException;
use App\Registries\ContainerRegistry;

// Excluded from AclMiddleware: this page has no privilege of its own. It lists
// the per-test reference pages from the menu table, already filtered by active
// module and by role, and refuses anyone who may open none of them.

/** @var AppMenuService $appMenuService */
$appMenuService = ContainerRegistry::get(AppMenuService::class);
$hub = $appMenuService->getHub(TestSettingsMenu::PAGE);
if ($hub === null) {
    throw new SystemException(_translate('You do not have permission to access this page or resource.'), 403);
}
$tests = TestSettingsMenu::fromHub($hub)->tests;

$title = _translate("Test Settings") . " - " . _translate("Admin");
require_once APPLICATION_PATH . '/header.php';
?>
<style>
    #testSettings .ts-intro {
        margin: 6px 0 0;
        color: #5b6670;
        font-size: 15px;
    }

    #testSettings .ts-choose {
        display: none;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 15px;
    }

    #testSettings .ts-list h2 {
        margin: 5px 0 12px;
        font-size: 21px;
        font-weight: 600;
    }

    #testSettings .ts-row {
        display: flex;
        align-items: center;
        gap: 16px;
        padding: 13px 8px;
        border-top: 1px solid #e6ebee;
        color: #333;
    }

    #testSettings .ts-row:hover,
    #testSettings .ts-row:focus {
        background-color: #eaf3fa;
        text-decoration: none;
    }

    #testSettings .ts-icon {
        flex: 0 0 30px;
        color: #3c8dbc;
        font-size: 20px;
        text-align: center;
    }

    #testSettings .ts-name {
        display: block;
        font-size: 16px;
        font-weight: 600;
    }

    #testSettings .ts-help {
        color: #5b6670;
        font-size: 15px;
    }

    #testSettings .ts-open {
        margin-left: auto;
        padding: 6px 16px;
        border: 1px solid #3c8dbc;
        border-radius: 4px;
        background-color: #fff;
        color: #2a6d96;
        font-weight: 600;
        white-space: nowrap;
    }

    #testSettings .ts-row:hover .ts-open,
    #testSettings .ts-row:focus .ts-open {
        background-color: #3c8dbc;
        color: #fff;
    }

    /* The tests are in the menu on the left. Where that menu is closed, they
       are buttons above the lists. */
    .sidebar-collapse #testSettings .ts-choose {
        display: flex;
    }

    @media (max-width: 767px) {
        #testSettings .ts-choose {
            display: flex;
        }
    }
</style>
<div class="content-wrapper" id="testSettings">
    <section class="content-header">
        <h1><em class="fa-solid fa-sliders"></em> <?= _htmlTranslate("Test Settings"); ?></h1>
        <ol class="breadcrumb">
            <li><a href="/"><em class="fa-solid fa-chart-pie"></em> <?= _htmlTranslate("Home"); ?></a></li>
            <li><?= _htmlTranslate("Admin"); ?></li>
            <li class="active"><?= _htmlTranslate("Test Settings"); ?></li>
        </ol>
        <p class="ts-intro"><?= _htmlTranslate("Change the choices that people see in the request and result forms."); ?></p>
    </section>
    <section class="content">
        <div class="box box-primary">
            <div class="box-body">
                <?php if (count($tests) > 1) { ?>
                    <div class="ts-choose">
                        <?php foreach ($tests as $test) { ?>
                            <button type="button" class="btn btn-default" data-test="<?= _escapeRequestValue($test['code']); ?>"><?= _htmlTranslate($test['text']); ?></button>
                        <?php } ?>
                    </div>
                <?php } ?>
                <?php foreach ($tests as $i => $test) { ?>
                    <div class="ts-list" data-test="<?= _escapeRequestValue($test['code']); ?>" <?= $i === 0 ? '' : 'hidden'; ?>>
                        <h2><?= _htmlTranslate($test['text']); ?></h2>
                        <?php foreach ($test['items'] as $item) { ?>
                            <a class="ts-row" href="<?= _escapeRequestValue($item['link']); ?>">
                                <em class="ts-icon <?= TestSettingsMenu::icon($item['text']); ?>" aria-hidden="true"></em>
                                <span>
                                    <span class="ts-name"><?= _htmlTranslate($item['text']); ?></span>
                                    <span class="ts-help"><?= _escapeRequestValue(TestSettingsMenu::help($item['text'])); ?></span>
                                </span>
                                <span class="ts-open"><?= _htmlTranslate("Open"); ?></span>
                            </a>
                        <?php } ?>
                    </div>
                <?php } ?>
            </div>
        </div>
    </section>
</div>
<script>
    $(function() {
        const storageKey = 'testSettingsTest';
        const $lists = $('#testSettings .ts-list');
        const $buttons = $('#testSettings .ts-choose button');
        const $menu = $('.sidebar-menu .ts-test');
        // Compared as strings, never built into a selector: the hash and the
        // stored value come from outside the page.
        const forTest = ($all, code) => $all.filter((i, el) => $(el).attr('data-test') === code);

        function show(code) {
            if (!forTest($lists, code).length) {
                return false;
            }
            $lists.prop('hidden', true);
            forTest($lists, code).prop('hidden', false);
            $buttons.removeClass('btn-primary').addClass('btn-default');
            forTest($buttons, code).removeClass('btn-default').addClass('btn-primary');
            $menu.removeClass('active');
            forTest($menu, code).addClass('active');
            try {
                localStorage.setItem(storageKey, code);
            } catch (e) {
                // Remembering the test is a convenience only.
            }
            return true;
        }

        function choose(code) {
            if (show(code)) {
                history.replaceState(null, '', '#' + code);
            }
        }

        let last = null;
        try {
            last = localStorage.getItem(storageKey);
        } catch (e) {
            // Storage blocked: start with the first test.
        }
        // The test named in the address, else the one last used, else the first.
        const first = $lists.first().attr('data-test');
        const start = show(window.location.hash.substring(1)) || show(last) || show(first);
        if (start) {
            $menu.filter('.active').addClass('menu-open');
        }

        $menu.children('a').on('click', function() {
            choose($(this).parent().attr('data-test'));
        });
        $buttons.on('click', function() {
            choose($(this).attr('data-test'));
        });
        $(window).on('hashchange', function() {
            show(window.location.hash.substring(1));
        });
    });
</script>
<?php
require_once APPLICATION_PATH . '/footer.php';
