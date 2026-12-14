<?php

/**
 * Static check: the number of old-style where(), orWhere() and join() calls only
 * goes down.
 *
 * DatabaseService has strict condition builders: whereEq(), whereNotEq(),
 * whereIn(), whereNotIn(), whereNull(), whereNotNull(), whereBetween(),
 * whereRaw(), leftJoin() and innerJoin(). New code uses them. Old calls move
 * over when a file is changed for other work.
 *
 * The check counts calls to ->where(), ->orWhere() and ->join() in every source
 * folder (SOURCE_DIRS), using PHP's tokenizer, so a call inside a comment or a
 * string does not count. It fails when the count is above BASELINE. It also fails when the count
 * is below BASELINE, so that the commit that removes calls lowers BASELINE too
 * and the removed calls cannot quietly come back.
 *
 * Usage: php bin/build/check-query-builder.php
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

/** The number of old-style calls on master. Lower it when you remove calls. */
const BASELINE = [
    'where' => 0,
    'orWhere' => 0,
    'join' => 0,
];

/**
 * Files that define the methods rather than call them, and the tests of where()
 * itself, which call it on purpose.
 */
const EXEMPT = [
    'app/classes/Services/Database/MysqliDb.php',
    'app/classes/Services/DatabaseService.php',
    'tests/Integration/DatabaseConditionBuildersTest.php',
    'tests/Integration/DatabaseReconnectTest.php',
];

/** Every folder that holds the application's own PHP. */
const SOURCE_DIRS = ['app', 'bin', 'tests', 'run-once', 'scripts', 'dev', 'sys', 'public', 'configs'];

$root = dirname(__DIR__, 2);
chdir($root);

$counts = array_fill_keys(array_keys(BASELINE), 0);
$names = array_combine(array_map('strtolower', array_keys(BASELINE)), array_keys(BASELINE));
$operators = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR];

foreach (SOURCE_DIRS as $dir) {
    if (!is_dir($dir)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $path = str_replace('\\', '/', $file->getPathname());
        if ($file->getExtension() !== 'php' || in_array($path, EXEMPT, true)) {
            continue;
        }

        $ignored = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($path)),
            static fn($token): bool => !is_array($token) || !in_array($token[0], $ignored, true)
        ));
        $last = count($tokens) - 2;
        for ($i = 0; $i < $last; $i++) {
            if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], $operators, true)) {
                continue;
            }
            $name = $tokens[$i + 1];
            if (!is_array($name) || $name[0] !== T_STRING || $tokens[$i + 2] !== '(') {
                continue;
            }
            // PHP method names are case-insensitive: ->Where( calls where().
            $method = $names[strtolower($name[1])] ?? null;
            if ($method !== null) {
                $counts[$method]++;
            }
        }
    }
}

$problems = [];
foreach (BASELINE as $method => $baseline) {
    $count = $counts[$method];
    if ($count > $baseline) {
        $added = $count - $baseline;
        $problems[] = "{$added} new ->{$method}() call(s): {$count} found, the baseline is {$baseline}. "
            . 'Use the strict builders on DatabaseService instead: whereEq(), whereIn(), whereNull(), '
            . 'whereBetween(), whereRaw(), leftJoin(), innerJoin() and the rest.';
    } elseif ($count < $baseline) {
        $problems[] = "->{$method}() calls went down from {$baseline} to {$count}. "
            . "Set '{$method}' => {$count} in BASELINE in bin/build/check-query-builder.php.";
    }
}

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-query-builder: {$problem}\n");
    }
    exit(1);
}

echo 'check-query-builder: ' . implode(', ', array_map(
    static fn(string $method, int $count): string => "{$count} ->{$method}()",
    array_keys($counts),
    $counts
)) . " calls left, none added.\n";
