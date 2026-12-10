<?php

/**
 * Privilege editor shared by add-role.php and edit-role.php.
 *
 * Layout: a toolbar (search, All / Granted / Differences, Compare with a
 * role), a sticky list of modules on the left (a row of chips on narrow
 * screens) and the modules on the right, each a grid of resource cards with
 * one checkbox per privilege.
 *
 * Every privilege posts resource[<privilege_id>]: a hidden "deny" first, then
 * the checkbox's "allow", so the last value wins. The save helpers read that
 * format and re-check the Access Type -> show_mode rule themselves; what this
 * page hides and unticks for the Access Type is only for the person editing.
 *
 * show_mode: lis = testing-lab, sts = collection-site, always = both.
 *
 * Expected in scope (set by the including page before require):
 *   $rInfo         array  module rows with module_resources ("id,name##id,name")
 *   $db                   DatabaseService
 *   $isSuperAdmin  bool   role 1: everything granted and locked (default false)
 *   $priId         int[]  privilege ids already granted (edit); [] for add
 *   $currentRoleId int    the role being edited, left out of "Compare with" (0 for add)
 */

use App\Services\UsersService;
use App\Utilities\PrivilegeTree;

$priId = array_map('intval', $priId ?? []);
$isSuperAdmin = $isSuperAdmin ?? false;
$currentRoleId = (int) ($currentRoleId ?? 0);

$privilegesByResource = [];
foreach ($db->rawQuery("SELECT privilege_id, resource_id, privilege_name, display_name, show_mode FROM privileges ORDER BY display_order IS NULL, display_order ASC, privilege_id ASC") ?: [] as $privilege) {
    $privilegesByResource[(string) $privilege['resource_id']][] = $privilege;
}
// Which privilege each one needs first; the rules stand in until update-privileges.php has run.
$storedParents = PrivilegeTree::storedParents($db);

// Other roles and what each of them grants, for "Compare with".
$compareRoles = [];
foreach ($db->rawQuery("SELECT role_id, role_name, status FROM roles WHERE role_id <> ? ORDER BY role_name ASC", [$currentRoleId]) ?: [] as $role) {
    $compareRoles[(int) $role['role_id']] = [
        // Plain text: the page puts it in with textContent.
        'name' => (string) _plainText((string) $role['role_name']),
        'inactive' => ($role['status'] ?? '') === 'inactive',
        'privileges' => [],
    ];
}
foreach ($db->rawQuery("SELECT role_id, privilege_id FROM roles_privileges_map ORDER BY role_id, privilege_id") ?: [] as $map) {
    if (isset($compareRoles[(int) $map['role_id']])) {
        $compareRoles[(int) $map['role_id']]['privileges'][] = (int) $map['privilege_id'];
    }
}
// Admin (role 1) has every privilege whatever its stored list says.
if (isset($compareRoles[1])) {
    $compareRoles[1]['privileges'] = [];
    foreach ($privilegesByResource as $rows) {
        foreach ($rows as $row) {
            $compareRoles[1]['privileges'][] = (int) $row['privilege_id'];
        }
    }
    sort($compareRoles[1]['privileges']);
}

$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$privilegeTexts = [
    'onlyThisRole' => _translate('only this role'),
    'needs' => _translate('needs %s'),
    'tickedFor' => _translate('ticked for %s'),
    'untickedWith' => _translate('unticked with %s'),
    'theyHaveIt' => _translate('%s has it'),
    'granted' => _translate('%1$s of %2$s privileges granted'),
    'comparedWith' => _translate('compared with %s'),
    'copyConfirm' => _translate('Replace the privileges ticked here with the privileges of %s?'),
];
?>
<style>
    .priv-editor {
        --priv-top: 60px;
        --priv-accent: #3c8dbc;
        --priv-line: #e3e6ea;
        margin-bottom: 10px;
    }

    .priv-toolbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 10px 16px;
        padding: 10px 12px;
        margin-bottom: 14px;
        background: #f7f9fb;
        border: 1px solid var(--priv-line);
        border-radius: 4px;
    }

    .priv-search {
        position: relative;
        flex: 1 1 240px;
        max-width: 360px;
    }

    .priv-search .fa-magnifying-glass {
        position: absolute;
        left: 10px;
        top: 50%;
        transform: translateY(-50%);
        color: #999;
    }

    .priv-search input {
        padding-left: 30px;
    }

    .priv-show .btn.active {
        background: var(--priv-accent);
        border-color: var(--priv-accent);
        color: #fff;
        box-shadow: none;
    }

    .priv-compare {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 8px;
        margin-left: auto;
        min-width: 0;
    }

    .priv-compare label {
        margin: 0;
        font-weight: 600;
        white-space: nowrap;
    }

    .priv-compare select {
        width: auto;
        min-width: 180px;
        max-width: 260px;
    }

    .priv-message {
        padding: 18px;
        text-align: center;
        color: #777;
        border: 1px dashed #ccc;
        border-radius: 4px;
        margin: 0 0 14px;
    }

    .priv-layout {
        display: flex;
        align-items: flex-start;
        gap: 18px;
    }

    .priv-rail {
        position: sticky;
        top: var(--priv-top);
        flex: 0 0 210px;
        max-height: calc(100vh - var(--priv-top) - 90px);
        overflow-y: auto;
        border: 1px solid var(--priv-line);
        border-radius: 4px;
        background: #fff;
        padding: 6px;
    }

    .priv-rail-item {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 2px 8px;
        padding: 7px 10px;
        border-radius: 3px;
        color: #333;
        text-decoration: none;
        border-left: 3px solid transparent;
    }

    .priv-rail-item:hover,
    .priv-rail-item:focus {
        background: #f2f6f9;
        color: #333;
        text-decoration: none;
    }

    .priv-rail-item.is-current {
        background: #eaf3f9;
        border-left-color: var(--priv-accent);
        font-weight: 600;
    }

    .priv-rail-item .name {
        flex: 1 1 auto;
        text-transform: uppercase;
        font-size: 12.5px;
    }

    .priv-rail-item .count {
        font-size: 12px;
        color: #777;
        font-weight: normal;
        white-space: nowrap;
    }

    .priv-rail-item.is-empty {
        opacity: 0.45;
    }

    .priv-diff {
        font-size: 11.5px;
        font-weight: 600;
        white-space: nowrap;
    }

    .priv-diff .plus {
        color: #2e7d32;
    }

    .priv-diff .minus {
        color: #b26a00;
        margin-left: 4px;
    }

    .priv-modules {
        flex: 1 1 auto;
        min-width: 0;
    }

    .priv-module {
        scroll-margin-top: calc(var(--priv-top) + 10px);
        margin-bottom: 22px;
    }

    .priv-module-head {
        display: flex;
        align-items: baseline;
        flex-wrap: wrap;
        gap: 4px 12px;
        padding-bottom: 6px;
        margin-bottom: 10px;
        border-bottom: 2px solid var(--priv-accent);
    }

    .priv-module-head h3 {
        margin: 0;
        font-size: 16px;
        font-weight: 700;
        text-transform: uppercase;
        color: #2c3e50;
    }

    .priv-module-head .priv-module-count {
        color: #777;
        font-size: 13px;
    }

    .priv-module-actions {
        margin-left: auto;
    }

    .priv-module-actions .btn-link {
        padding: 0 4px;
    }

    /* Two columns that fill top to bottom, so short and long cards pack without gaps. */
    .priv-resources {
        column-count: 2;
        column-gap: 12px;
    }

    .priv-resource {
        break-inside: avoid;
        margin-bottom: 12px;
        border: 1px solid var(--priv-line);
        border-radius: 4px;
        background: #fff;
    }

    .priv-resource-head {
        display: flex;
        align-items: center;
        gap: 8px;
        margin: 0;
        padding: 8px 12px;
        background: #f7f9fb;
        border-bottom: 1px solid var(--priv-line);
        border-radius: 4px 4px 0 0;
        cursor: pointer;
        font-weight: 700;
    }

    .priv-resource-head .priv-resource-name {
        flex: 1 1 auto;
    }

    .priv-resource-head .priv-resource-count {
        color: #777;
        font-weight: normal;
        font-size: 12px;
    }

    .priv-list {
        list-style: none;
        margin: 0;
        padding: 4px 0;
    }

    .priv-item {
        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 2px 8px;
        padding: 3px 12px;
    }

    /* Tree: every privilege hangs from its resource heading, a child from its
       parent, joined by guide lines. A guide per level above the row carries
       that level's line on; the elbow joins the row to its own line. */
    .priv-item {
        position: relative;
    }

    .priv-item.depth-0 {
        padding-left: 34px;
    }

    .priv-item.depth-1 {
        padding-left: 56px;
    }

    .priv-item.depth-2 {
        padding-left: 78px;
    }

    .priv-guide {
        position: absolute;
        top: 0;
        bottom: 0;
        border-left: 1px solid #c9d3db;
        pointer-events: none;
    }

    .priv-guide.l0 {
        left: 16px;
    }

    .priv-guide.l1 {
        left: 38px;
    }

    .priv-guide.l2 {
        left: 60px;
    }

    .priv-guide.elbow::after {
        content: "";
        position: absolute;
        top: 50%;
        left: 0;
        width: 11px;
        border-top: 1px solid #c9d3db;
    }

    .priv-guide.elbow.last {
        bottom: 50%;
    }

    .priv-guide.elbow.last::after {
        top: 100%;
    }

    /* A privilege that others hang from reads as their heading. */
    .priv-item.has-children .priv-name {
        font-weight: 600;
    }

    .priv-item label {
        display: flex;
        align-items: flex-start;
        gap: 8px;
        margin: 0;
        font-weight: normal;
        cursor: pointer;
        flex: 1 1 auto;
        min-width: 0;
    }

    .priv-item input[type=checkbox],
    .priv-resource-head input[type=checkbox] {
        margin: 2px 0 0;
        width: 16px;
        height: 16px;
        flex: 0 0 auto;
        cursor: pointer;
        accent-color: #398439;
    }

    .priv-item .priv-name {
        font-weight: 400;
        line-height: 1.35;
        word-break: break-word;
    }

    .priv-item.is-granted .priv-name {
        color: #1b5e20;
        font-weight: 600;
    }

    .priv-tag {
        font-size: 11px;
        line-height: 1.3;
        padding: 1px 7px;
        border-radius: 10px;
        white-space: nowrap;
    }

    .priv-auto {
        font-size: 11px;
        color: #2a6f97;
        font-style: italic;
        white-space: nowrap;
    }

    .priv-auto:empty {
        display: none;
    }

    .priv-item.just-changed {
        background: #eaf3f9;
        transition: background 0.6s ease-out;
    }

    .priv-tag:empty {
        display: none;
    }

    .priv-tag.every-role {
        background: #eef1f4;
        color: #555;
        border: 1px solid #d5dbe1;
    }

    .priv-tag.plus {
        background: #e6f4e7;
        color: #2e7d32;
        border: 1px solid #b9dfbc;
    }

    .priv-tag.needs {
        background: #fdecea;
        color: #a12a1e;
        border: 1px solid #f1b8b1;
    }

    .priv-tag.minus {
        background: #fff8e6;
        color: #8a5300;
        border: 1px dashed #d99a2b;
    }

    .priv-item.mode-hidden,
    .priv-item.filter-hidden,
    .priv-resource.filter-hidden,
    .priv-module.filter-hidden,
    .priv-rail-item.mode-empty {
        display: none !important;
    }

    .priv-match {
        padding: 0;
        background: #fff3a0;
        border-radius: 2px;
    }

    .priv-editor.is-locked input[type=checkbox] {
        cursor: not-allowed;
    }

    .role-sticky-footer {
        position: sticky;
        bottom: 0;
        z-index: 100;
        background: #fff;
        border-top: 1px solid #d2d6de;
        box-shadow: 0 -2px 10px rgba(0, 0, 0, 0.12);
        padding: 12px 16px;
        margin-top: 10px;
        border-radius: 0 0 3px 3px;
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }

    .role-sticky-footer .priv-summary {
        margin-left: auto;
        color: #555;
    }

    @media (max-width: 1199px) {
        .priv-resources {
            column-count: 1;
        }
    }

    @media (max-width: 991px) {
        .priv-layout {
            display: block;
        }

        .priv-compare {
            margin-left: 0;
            width: 100%;
        }

        .priv-compare select {
            flex: 1 1 160px;
            min-width: 0;
            max-width: none;
        }

        .priv-search {
            max-width: none;
        }

        .priv-rail {
            display: flex;
            gap: 6px;
            max-height: none;
            overflow-x: auto;
            overflow-y: hidden;
            z-index: 50;
            margin-bottom: 12px;
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.06);
            scrollbar-width: none;
        }

        .priv-rail::-webkit-scrollbar {
            display: none;
        }

        .priv-rail-item {
            flex: 0 0 auto;
            flex-wrap: nowrap;
            border-left: 0;
            border: 1px solid var(--priv-line);
            border-radius: 16px;
            padding: 4px 12px;
        }

        .priv-rail-item.is-current {
            border-color: var(--priv-accent);
        }
    }
</style>

<div class="priv-editor<?= $isSuperAdmin ? ' is-locked' : ''; ?>" id="privEditor">
    <div class="priv-toolbar">
        <div class="priv-search">
            <em class="fa-solid fa-magnifying-glass" aria-hidden="true"></em>
            <input type="search" class="form-control input-sm" id="privSearch" autocomplete="off"
                placeholder="<?= htmlspecialchars(_translate('Find a privilege or page'), ENT_QUOTES); ?>"
                aria-label="<?= htmlspecialchars(_translate('Find a privilege or page'), ENT_QUOTES); ?>">
        </div>
        <div class="btn-group priv-show" role="group" aria-label="<?= htmlspecialchars(_translate('Show'), ENT_QUOTES); ?>">
            <button type="button" class="btn btn-default btn-sm active" data-show="all" aria-pressed="true"><?= _translate('All'); ?></button>
            <button type="button" class="btn btn-default btn-sm" data-show="granted" aria-pressed="false"><?= _translate('Granted'); ?></button>
            <button type="button" class="btn btn-default btn-sm" data-show="diff" aria-pressed="false" disabled
                title="<?= htmlspecialchars(_translate('Choose a role to compare with first'), ENT_QUOTES); ?>"><?= _translate('Differences'); ?></button>
        </div>
        <?php if (!$isSuperAdmin && !empty($compareRoles)) { ?>
            <div class="priv-compare">
                <label for="privCompare"><?= _translate('Compare with'); ?></label>
                <select id="privCompare" class="form-control input-sm">
                    <option value=""><?= _translate('-- No role --'); ?></option>
                    <?php foreach ($compareRoles as $roleId => $role) { ?>
                        <option value="<?= (int) $roleId; ?>"><?= _escapeRequestValue($role['name'] . ($role['inactive'] ? ' (' . _translate('Inactive') . ')' : '')); ?></option>
                    <?php } ?>
                </select>
                <button type="button" class="btn btn-default btn-sm" id="privCopy" disabled>
                    <em class="fa-regular fa-copy" aria-hidden="true"></em> <?= _translate('Copy its privileges'); ?>
                </button>
            </div>
        <?php } ?>
    </div>

    <p class="priv-message" id="privNoAccessType" hidden><?= _translate('Choose an Access Type above to see the privileges.'); ?></p>
    <p class="priv-message" id="privNoMatch" hidden><?= _translate('No privileges match.'); ?></p>

    <div class="priv-layout">
        <nav class="priv-rail" id="privRail" aria-label="<?= htmlspecialchars(_translate('Modules'), ENT_QUOTES); ?>">
            <?php foreach ($rInfo as $moduleRow) {
                $module = (string) $moduleRow['module'];
                $moduleLabel = _translate($module === 'generic-tests' ? 'Other Lab Tests' : $module);
                ?>
                <a href="#privModule-<?= htmlspecialchars($module, ENT_QUOTES); ?>" class="priv-rail-item" data-module="<?= htmlspecialchars($module, ENT_QUOTES); ?>">
                    <span class="name"><?= htmlspecialchars((string) $moduleLabel); ?></span>
                    <span class="count"></span>
                    <span class="priv-diff"></span>
                </a>
            <?php } ?>
        </nav>

        <div class="priv-modules" id="privModules">
            <?php foreach ($rInfo as $moduleRow) {
                $module = (string) $moduleRow['module'];
                $moduleLabel = _translate($module === 'generic-tests' ? 'Other Lab Tests' : $module);
                ?>
                <section class="priv-module" id="privModule-<?= htmlspecialchars($module, ENT_QUOTES); ?>" data-module="<?= htmlspecialchars($module, ENT_QUOTES); ?>">
                    <header class="priv-module-head">
                        <h3 class="priv-module-name"><?= htmlspecialchars((string) $moduleLabel); ?></h3>
                        <span class="priv-module-count"></span>
                        <span class="priv-diff"></span>
                        <?php if (!$isSuperAdmin) { ?>
                            <span class="priv-module-actions">
                                <button type="button" class="btn btn-link btn-xs" data-bulk="1"><?= _translate('Tick all'); ?></button>
                                <button type="button" class="btn btn-link btn-xs" data-bulk="0"><?= _translate('Untick all'); ?></button>
                            </span>
                        <?php } ?>
                    </header>
                    <div class="priv-resources">
                        <?php foreach (explode('##', (string) $moduleRow['module_resources']) as $resourceText) {
                            $resourceParts = explode(',', $resourceText, 2);
                            $resourceId = $resourceParts[0];
                            $resourceName = $resourceParts[1] ?? $resourceParts[0];
                            $resourcePrivileges = $privilegesByResource[$resourceId] ?? [];
                            if (empty($resourcePrivileges)) {
                                continue;
                            }
                            ?>
                            <div class="priv-resource" data-resource="<?= htmlspecialchars($resourceId, ENT_QUOTES); ?>">
                                <label class="priv-resource-head">
                                    <input type="checkbox" class="priv-resource-toggle" <?= $isSuperAdmin ? 'checked disabled' : ''; ?>>
                                    <span class="priv-resource-name"><?= htmlspecialchars((string) _translate($resourceName)); ?></span>
                                    <span class="priv-resource-count"></span>
                                </label>
                                <ul class="priv-list">
                                    <?php
                                    $tree = PrivilegeTree::order($resourcePrivileges, $storedParents ?: null);
                                    $hasChildren = array_flip(array_filter(array_column($tree, 'parent_id')));
                                    foreach ($tree as $privilege) {
                                        $pid = (int) $privilege['privilege_id'];
                                        $itemClass = 'priv-item depth-' . min(2, (int) $privilege['depth']);
                                        $everyRole = in_array($privilege['privilege_name'], UsersService::ALWAYS_ALLOWED_PAGES, true);
                                        $granted = $isSuperAdmin || $everyRole || in_array($pid, $priId, true);
                                        $locked = $isSuperAdmin || $everyRole;
                                        $showMode = (string) ($privilege['show_mode'] ?? 'always');
                                        ?>
                                        <li class="<?= $itemClass . (isset($hasChildren[$pid]) ? ' has-children' : '') . ($everyRole ? ' every-role' : ''); ?>" data-privilegeid="<?= $pid; ?>" data-page="<?= htmlspecialchars((string) $privilege['privilege_name'], ENT_QUOTES); ?>" data-parent="<?= (int) ($privilege['parent_id'] ?? 0); ?>" data-show-mode="<?= htmlspecialchars($showMode, ENT_QUOTES); ?>">
                                            <?php foreach (array_slice($privilege['guides'], 0, 2) as $level => $carriesOn) {
                                                echo $carriesOn ? '<span class="priv-guide l' . (int) $level . '"></span>' : '';
                                            } ?>
                                            <span class="priv-guide elbow l<?= min(2, (int) $privilege['depth']); ?><?= $privilege['is_last'] ? ' last' : ''; ?>"></span>
                                            <input type="hidden" name="resource[<?= $pid; ?>]" value="<?= $locked ? 'allow' : 'deny'; ?>">
                                            <label>
                                                <input type="checkbox" class="priv-check" name="resource[<?= $pid; ?>]" value="allow" <?= $granted ? 'checked' : ''; ?> <?= $locked ? 'disabled' : ''; ?>>
                                                <span class="priv-name"><?= htmlspecialchars((string) _translate($privilege['display_name'])); ?></span>
                                            </label>
                                            <span class="priv-tag<?= $everyRole ? ' every-role' : ''; ?>"><?= $everyRole ? _translate('every role has this') : ''; ?></span>
                                            <span class="priv-auto" aria-live="polite"></span>
                                        </li>
                                    <?php } ?>
                                </ul>
                            </div>
                        <?php } ?>
                    </div>
                </section>
            <?php } ?>
        </div>
    </div>
</div>

<script>
    (function () {
        var editor = document.getElementById('privEditor');
        if (!editor) { return; }

        var compareRoles = <?= json_encode((object) $compareRoles, $jsonFlags); ?>;
        var texts = <?= json_encode($privilegeTexts, $jsonFlags); ?>;
        var locked = <?= $isSuperAdmin ? 'true' : 'false'; ?>;

        var searchInput = document.getElementById('privSearch');
        var compareSelect = document.getElementById('privCompare');
        var copyButton = document.getElementById('privCopy');
        var rail = document.getElementById('privRail');
        var showButtons = editor.querySelectorAll('.priv-show [data-show]');
        var modules = Array.prototype.slice.call(editor.querySelectorAll('.priv-module'));
        var items = Array.prototype.slice.call(editor.querySelectorAll('.priv-item'));

        var show = 'all';
        var compareSet = null;
        var compareName = '';

        function format(text) {
            var args = Array.prototype.slice.call(arguments, 1);
            var n = 0;
            return text.replace(/%(?:(\d)\$)?s/g, function (m, pos) {
                return String(pos ? args[pos - 1] : args[n++]);
            });
        }

        function accessType() {
            var el = document.getElementById('accessType');
            return el ? String(el.value || '') : 'testing-lab';
        }

        function modeAllowed(mode) {
            var at = accessType();
            if (at === 'testing-lab') { return mode !== 'sts'; }
            if (at === 'collection-site') { return mode !== 'lis'; }
            return false; // no Access Type chosen yet
        }

        function checkOf(item) { return item.querySelector('.priv-check'); }

        // Locked: every role has it (or the role is Admin). Nothing here changes it.
        function isLocked(item) { return checkOf(item).disabled; }

        function parentOf(item) {
            var id = item.getAttribute('data-parent');
            return id && id !== '0' ? editor.querySelector('.priv-item[data-privilegeid="' + id + '"]') : null;
        }

        function diffMarkup(plus, minus) {
            if (!compareSet || (plus === 0 && minus === 0)) { return ''; }
            return (plus ? '<span class="plus">+' + plus + '</span>' : '') +
                (minus ? '<span class="minus">−' + minus + '</span>' : '');
        }

        // ---- Search: every word must match somewhere (module, resource, privilege
        // or page path), in any order. A word of four letters or more forgives a
        // typo (two from seven letters), and may be the start of a longer word.
        // Three letters or more may abbreviate a word: "usr", "mgmt".

        function plainText(el) {
            var text = el.getAttribute('data-text');
            if (text === null) {
                text = el.textContent;
                el.setAttribute('data-text', text);
            }
            return text;
        }

        function tokensOf(query) {
            return query.toLowerCase().split(/[\s\/,.:;_?=&-]+/).filter(Boolean);
        }

        function wordsOf(text) {
            return text.toLowerCase().split(/[^a-z0-9\u00c0-\u024f]+/).filter(Boolean);
        }

        function distance(a, b, limit) {
            if (Math.abs(a.length - b.length) > limit) { return limit + 1; }
            var prev = [], cur, i, j;
            for (j = 0; j <= b.length; j++) { prev[j] = j; }
            for (i = 1; i <= a.length; i++) {
                cur = [i];
                var best = i;
                for (j = 1; j <= b.length; j++) {
                    cur[j] = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1));
                    best = Math.min(best, cur[j]);
                }
                if (best > limit) { return limit + 1; }
                prev = cur;
            }
            return prev[b.length];
        }

        // An abbreviation: the token's letters in order, starting the word ("usr" in users).
        function abbreviates(token, word) {
            if (token.length < 3 || word.length <= token.length || token[0] !== word[0]) { return false; }
            for (var i = 0, j = 0; j < word.length && i < token.length; j++) {
                if (token[i] === word[j]) { i++; }
            }
            return i === token.length;
        }

        // Whether token is close to word, or to its start, or abbreviates it.
        function near(token, word) {
            if (abbreviates(token, word)) { return true; }
            if (token.length < 4) { return false; }
            var limit = token.length >= 7 ? 2 : 1;
            return distance(token, word, limit) <= limit ||
                (word.length > token.length && distance(token, word.slice(0, token.length), limit) <= limit);
        }

        function tokenHit(token, text, words) {
            return text.indexOf(token) > -1 || words.some(function (w) { return near(token, w); });
        }

        // Marks what the search words hit in el: exact parts, or whole words for a near match.
        function markTokens(el, tokens) {
            var text = plainText(el);
            var lower = text.toLowerCase();
            var ranges = [];
            tokens.forEach(function (token) {
                var at = lower.indexOf(token);
                if (at > -1) {
                    ranges.push([at, at + token.length]);
                    return;
                }
                var re = /[a-z0-9\u00c0-\u024f]+/g, m;
                while ((m = re.exec(lower)) !== null) {
                    if (near(token, m[0])) { ranges.push([m.index, m.index + m[0].length]); }
                }
            });
            el.textContent = '';
            if (!ranges.length) {
                el.textContent = text;
                return;
            }
            ranges.sort(function (a, b) { return a[0] - b[0]; });
            var pos = 0;
            ranges.forEach(function (r) {
                if (r[1] <= pos) { return; }
                var from = Math.max(r[0], pos);
                el.appendChild(document.createTextNode(text.slice(pos, from)));
                var mark = document.createElement('mark');
                mark.className = 'priv-match';
                mark.textContent = text.slice(from, r[1]);
                el.appendChild(mark);
                pos = r[1];
            });
            el.appendChild(document.createTextNode(text.slice(pos)));
        }

        function refresh() {
            var tokens = tokensOf(searchInput.value || '');
            var anyAccess = accessType() !== '';
            var grantedTotal = 0, availableTotal = 0, plusTotal = 0, minusTotal = 0, anyVisible = false;

            modules.forEach(function (moduleEl) {
                var moduleName = moduleEl.querySelector('.priv-module-name');
                var moduleText = plainText(moduleName);
                markTokens(moduleName, tokens);
                var mGranted = 0, mAvailable = 0, mPlus = 0, mMinus = 0, moduleVisible = false;

                moduleEl.querySelectorAll('.priv-resource').forEach(function (resourceEl) {
                    var resourceName = resourceEl.querySelector('.priv-resource-name');
                    var groupText = moduleText + ' ' + plainText(resourceName);
                    markTokens(resourceName, tokens);
                    var rGranted = 0, rAvailable = 0, resourceVisible = false;

                    resourceEl.querySelectorAll('.priv-item').forEach(function (item) {
                        var check = checkOf(item);
                        var allowed = locked || modeAllowed(item.getAttribute('data-show-mode') || 'always');
                        item.classList.toggle('mode-hidden', !allowed);
                        if (!allowed) {
                            check.checked = false; // never save a privilege this Access Type cannot use
                            markTokens(item.querySelector('.priv-name'), []);
                            return;
                        }

                        var mine = check.checked;
                        var everyRole = item.classList.contains('every-role');
                        var theirs = compareSet && !everyRole ? compareSet.has(Number(item.getAttribute('data-privilegeid'))) : mine;
                        var tag = everyRole ? document.createElement('span') : item.querySelector('.priv-tag');
                        tag.className = 'priv-tag';
                        tag.textContent = '';
                        if (mine && !theirs) { mPlus++; }
                        if (!mine && theirs) { mMinus++; }
                        var parent = parentOf(item);
                        if (mine && parent && !checkOf(parent).checked && !parent.classList.contains('mode-hidden')) {
                            tag.className = 'priv-tag needs';
                            var parentName = parent.querySelector('.priv-name');
                            tag.textContent = format(texts.needs, parentName.getAttribute('data-text') || parentName.textContent);
                        } else if (mine && !theirs) {
                            tag.className = 'priv-tag plus';
                            tag.textContent = '+ ' + texts.onlyThisRole;
                        } else if (!mine && theirs) {
                            tag.className = 'priv-tag minus';
                            tag.textContent = '− ' + format(texts.theyHaveIt, compareName);
                        }

                        rAvailable++;
                        if (mine) { rGranted++; }
                        item.classList.toggle('is-granted', mine);

                        var nameEl = item.querySelector('.priv-name');
                        var itemText = (groupText + ' ' + plainText(nameEl) + ' ' + (item.getAttribute('data-page') || '')).toLowerCase();
                        var itemWords = wordsOf(itemText);
                        var searchOk = tokens.every(function (token) { return tokenHit(token, itemText, itemWords); });
                        markTokens(nameEl, searchOk ? tokens : []);
                        var showOk = show === 'all' || (show === 'granted' && mine) || (show === 'diff' && mine !== theirs);
                        var visible = searchOk && showOk;
                        item.classList.toggle('filter-hidden', !visible);
                        if (visible) { resourceVisible = true; }
                    });

                    var toggle = resourceEl.querySelector('.priv-resource-toggle');
                    toggle.checked = rAvailable > 0 && rGranted === rAvailable;
                    toggle.indeterminate = rGranted > 0 && rGranted < rAvailable;
                    resourceEl.querySelector('.priv-resource-count').textContent = rGranted + ' / ' + rAvailable;
                    resourceEl.classList.toggle('filter-hidden', !resourceVisible);

                    mGranted += rGranted;
                    mAvailable += rAvailable;
                    if (resourceVisible) { moduleVisible = true; }
                });

                moduleEl.classList.toggle('filter-hidden', !moduleVisible);
                moduleEl.querySelector('.priv-module-count').textContent = mGranted + ' / ' + mAvailable;
                moduleEl.querySelector('.priv-module-head .priv-diff').innerHTML = diffMarkup(mPlus, mMinus);

                var railItem = rail.querySelector('[data-module="' + moduleEl.getAttribute('data-module') + '"]');
                if (railItem) {
                    railItem.querySelector('.count').textContent = mGranted + ' / ' + mAvailable;
                    railItem.querySelector('.priv-diff').innerHTML = diffMarkup(mPlus, mMinus);
                    railItem.classList.toggle('mode-empty', mAvailable === 0);
                    railItem.classList.toggle('is-empty', !moduleVisible);
                }

                grantedTotal += mGranted;
                availableTotal += mAvailable;
                plusTotal += mPlus;
                minusTotal += mMinus;
                if (moduleVisible) { anyVisible = true; }
            });

            document.getElementById('privNoAccessType').hidden = anyAccess || locked;
            document.getElementById('privNoMatch').hidden = !anyAccess || anyVisible || locked;
            editor.querySelector('.priv-layout').style.display = (anyAccess || locked) ? '' : 'none';

            var summary = document.getElementById('privSummary');
            if (summary) {
                var line = availableTotal ? format(texts.granted, grantedTotal, availableTotal) : '';
                if (compareSet && availableTotal) {
                    line += ' · ' + format(texts.comparedWith, compareName) + ': +' + plusTotal + ' / −' + minusTotal;
                }
                summary.textContent = line;
            }
        }

        function setShow(value) {
            show = value;
            showButtons.forEach(function (button) {
                var on = button.getAttribute('data-show') === value;
                button.classList.toggle('active', on);
                button.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
            refresh();
        }

        // Ticks or unticks every privilege the Access Type allows inside el.
        function setAll(el, on) {
            var changed = [];
            el.querySelectorAll('.priv-item:not(.mode-hidden)').forEach(function (item) {
                if (!isLocked(item) && checkOf(item).checked !== on) {
                    checkOf(item).checked = on;
                    changed.push(item);
                }
            });
            // Parents and children can sit outside el.
            changed.forEach(function (item) { if (on) { tickParents(item); } else { untickChildren(item); } });
            refresh();
        }

        function nameOf(item) {
            var el = item.querySelector('.priv-name');
            return el.getAttribute('data-text') || el.textContent;
        }

        // A short note beside a privilege that changed because of another one.
        function note(item, text) {
            var el = item.querySelector('.priv-auto');
            el.textContent = text;
            item.classList.add('just-changed');
            clearTimeout(item.noteTimer);
            item.noteTimer = setTimeout(function () {
                el.textContent = '';
                item.classList.remove('just-changed');
            }, 3500);
        }

        // A privilege needs its parents: ticking it ticks them.
        function tickParents(item) {
            var seen = [];
            for (var parent = parentOf(item); parent && seen.indexOf(parent) < 0; parent = parentOf(parent)) {
                seen.push(parent);
                var check = checkOf(parent);
                if (!check.checked && !parent.classList.contains('mode-hidden')) {
                    check.checked = true;
                    note(parent, format(texts.tickedFor, nameOf(item)));
                }
            }
        }

        // Unticking a privilege unticks everything that needs it.
        function untickChildren(item) {
            items.forEach(function (other) {
                if (other === item || !checkOf(other).checked || isLocked(other)) { return; }
                for (var parent = parentOf(other), steps = 0; parent && steps < 10; parent = parentOf(parent), steps++) {
                    if (parent === item) {
                        checkOf(other).checked = false;
                        note(other, format(texts.untickedWith, nameOf(item)));
                        return;
                    }
                }
            });
        }

        editor.addEventListener('change', function (event) {
            var target = event.target;
            if (target.classList.contains('priv-resource-toggle')) {
                setAll(target.closest('.priv-resource'), target.checked);
            } else if (target.classList.contains('priv-check')) {
                var item = target.closest('.priv-item');
                if (target.checked) { tickParents(item); } else { untickChildren(item); }
                refresh();
            }
        });

        editor.addEventListener('click', function (event) {
            var bulk = event.target.closest('[data-bulk]');
            if (bulk) {
                setAll(bulk.closest('.priv-module'), bulk.getAttribute('data-bulk') === '1');
                return;
            }
            var showButton = event.target.closest('.priv-show [data-show]');
            if (showButton && !showButton.disabled) {
                setShow(showButton.getAttribute('data-show'));
            }
        });

        searchInput.addEventListener('input', refresh);
        // Enter in the search box must not submit the role form.
        searchInput.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') { event.preventDefault(); }
        });

        if (compareSelect) {
            compareSelect.addEventListener('change', function () {
                var role = compareRoles[compareSelect.value];
                compareSet = role ? new Set(role.privileges) : null;
                compareName = role ? role.name : '';
                copyButton.disabled = !role;
                var diffButton = editor.querySelector('.priv-show [data-show="diff"]');
                diffButton.disabled = !role;
                if (!role && show === 'diff') {
                    setShow('all');
                    return;
                }
                refresh();
            });

            copyButton.addEventListener('click', function () {
                if (!compareSet || !window.confirm(format(texts.copyConfirm, compareName))) { return; }
                items.forEach(function (item) {
                    if (item.classList.contains('mode-hidden') || isLocked(item)) { return; }
                    checkOf(item).checked = compareSet.has(Number(item.getAttribute('data-privilegeid')));
                });
                // The other role may hold a privilege without its parent.
                items.forEach(function (item) {
                    if (checkOf(item).checked) { tickParents(item); }
                });
                refresh();
            });
        }

        // Access Type: listen both ways, since jQuery's trigger() fires no native event.
        var accessTypeEl = document.getElementById('accessType');
        if (accessTypeEl) {
            accessTypeEl.addEventListener('change', refresh);
            if (window.jQuery) { window.jQuery(accessTypeEl).on('change', refresh); }
        }

        // Module list: scroll to the module, and mark the one in view.
        rail.addEventListener('click', function (event) {
            var link = event.target.closest('.priv-rail-item');
            if (!link) { return; }
            event.preventDefault();
            var target = document.getElementById('privModule-' + link.getAttribute('data-module'));
            if (target) { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
        });

        function markCurrent(moduleName) {
            rail.querySelectorAll('.priv-rail-item').forEach(function (link) {
                var on = link.getAttribute('data-module') === moduleName;
                link.classList.toggle('is-current', on);
                // On narrow screens the list is a row of chips: keep the current one in view.
                if (on && rail.scrollWidth > rail.clientWidth) {
                    var left = link.offsetLeft - rail.offsetLeft;
                    if (left < rail.scrollLeft || left + link.offsetWidth > rail.scrollLeft + rail.clientWidth) {
                        rail.scrollLeft = left - 12;
                    }
                }
            });
        }

        if ('IntersectionObserver' in window) {
            var observer = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) { markCurrent(entry.target.getAttribute('data-module')); }
                });
            }, { rootMargin: '-20% 0px -70% 0px' });
            modules.forEach(function (moduleEl) { observer.observe(moduleEl); });
        }
        if (modules.length) { markCurrent(modules[0].getAttribute('data-module')); }

        refresh();
        // The footer that shows the count comes after this script.
        document.addEventListener('DOMContentLoaded', refresh);
    })();
</script>
