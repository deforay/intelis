#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Lists bin/ scripts with a one-line summary, grouped by purpose.
 *
 * Default view shows production-facing scripts only. Subsystem dispatchers
 * (smart-connect/*, tb/*, external/*) and build helpers are hidden until you
 * ask for them.
 *
 * Usage:
 *   php bin/help.php              production-facing scripts only
 *   php bin/help.php subsystems   subsystem dispatchers (smart-connect, tb, external)
 *   php bin/help.php build        build / release helpers
 *   php bin/help.php all          everything under bin/
 *   php bin/help.php <pattern>    filter by substring across everything
 *   php bin/help.php --help       print this docblock
 *
 * Add a new script? Start it with a /** ... *\/ block (first line becomes the
 * summary), call bin_help_if_requested() before bootstrap, and add it to
 * bin_help_category_map() in bin/lib/help.php. bin/README.md has the rest.
 */

require __DIR__ . '/lib/help.php';
bin_help_if_requested(__FILE__);

$BIN_DIR = __DIR__;

// Categories, the script index and how a summary is read live in bin/lib/help.php,
// where tests/Unit/DevTools/BinScriptsTest.php checks them.
$CATEGORIES = bin_help_categories() + ['Other' => 99];
$CATEGORY_MAP = bin_help_category_map();

// Parse mode: subsystems / build / all / <pattern> / null.
$arg = $argv[1] ?? null;
$mode = 'default';
$filter = null;
if ($arg !== null) {
    $lower = strtolower($arg);
    if (in_array($lower, ['subsystems', 'build', 'all'], true)) {
        $mode = $lower;
    } else {
        $mode = 'filter';
        $filter = $lower;
    }
}

// Default view hides subsystem dispatchers + build helpers — they're machine-
// invoked, not human-invoked. Filter mode searches everything.
$HIDDEN_IN_DEFAULT = ['Subsystems', 'Build & release', 'Dev tools'];

// 1. Discover scripts (top-level + curated subdirs).
$scripts = bin_help_scripts($BIN_DIR);

// 2. Extract summary for each, apply visibility filter.
$rows = [];
foreach ($scripts as $name) {
    $summary = bin_help_summary($BIN_DIR . '/' . $name);
    $category = $CATEGORY_MAP[$name] ?? 'Other';

    // Visibility per mode.
    if ($mode === 'default' && in_array($category, $HIDDEN_IN_DEFAULT, true)) {
        continue;
    }
    if ($mode === 'subsystems' && $category !== 'Subsystems') {
        continue;
    }
    if ($mode === 'build' && $category !== 'Build & release') {
        continue;
    }

    if ($filter !== null) {
        $hay = strtolower($name . ' ' . $summary);
        if (!str_contains($hay, $filter)) {
            continue;
        }
    }

    $rows[$category][] = ['name' => $name, 'summary' => $summary];
}

if ($rows === []) {
    fwrite(STDERR, 'no scripts matched: ' . ($filter ?? '(none)') . "\n");
    exit(1);
}

// 3. Print, ordered by category weight.
$useColor = stream_isatty(STDOUT);
$bold = $useColor ? "\033[1m" : '';
$dim = $useColor ? "\033[2m" : '';
$cyan = $useColor ? "\033[36m" : '';
$reset = $useColor ? "\033[0m" : '';

$orderedCategories = array_keys($rows);
usort($orderedCategories, fn($a, $b) => ($CATEGORIES[$a] ?? 99) <=> ($CATEGORIES[$b] ?? 99));

$maxName = 0;
foreach ($rows as $list) {
    foreach ($list as $r) {
        $maxName = max($maxName, strlen($r['name']));
    }
}

foreach ($orderedCategories as $cat) {
    echo "\n{$bold}{$cat}{$reset}\n";
    foreach ($rows[$cat] as $r) {
        $pad = str_repeat(' ', $maxName - strlen($r['name']) + 2);
        $summary = $r['summary'] !== '' ? $r['summary'] : "{$dim}(no description){$reset}";
        echo "  {$cyan}{$r['name']}{$reset}{$pad}{$summary}\n";
    }
}

if ($mode === 'default') {
    echo "\n{$dim}Hidden: {$reset}{$cyan}php bin/help.php subsystems{$reset}{$dim}  php bin/help.php build  php bin/help.php all{$reset}\n";
}
echo "\n";
