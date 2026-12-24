<?php

/**
 * Static check: every page loads its /assets/ scripts and stylesheets through _asset(),
 * and none from another website.
 *
 * _asset() adds ?v= and the file's modification time to an asset path, so the
 * browser downloads the file again when it changes. A link without ?v= can stay
 * in the browser cache after an upgrade, and the lab then runs old JavaScript or
 * CSS with new PHP pages.
 *
 * The check reads every .php file in app/ and public/ and looks for a src= or
 * href= that points at a .js or .css file under /assets/ with no query string:
 *
 *     <script src="/assets/js/example.js"></script>             fails
 *     <script src="<?= _asset('/assets/js/example.js') ?>"></script>   passes
 *
 * The attribute name can be in any case, and whitespace, line breaks included,
 * can stand around the =, as browsers allow. The quotes can be left out.
 * data-src and data-href do not count.
 *
 * Labs work without internet, and the Content-Security-Policy header in
 * public/index.php refuses scripts and stylesheets from other websites. So a
 * quoted address of a .js, .mjs or .css file on another website fails too,
 * wherever it stands in the page. So does one with no quotes in a src or href,
 * and any address of another website in a script or link element:
 *
 *     <script src="https://cdn.example.org/example.js"></script>       fails
 *
 * It prints the file and line of each link it finds and exits 1. No file is
 * allowed to keep such a link.
 *
 * Usage: php bin/build/check-asset-links.php [<dir>...]
 *   <dir>  folders to read in place of app/ and public/
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

// Folders named on the command line are read from where the command runs.
$dirs = [];
foreach (array_slice($argv, 1) as $arg) {
    $dir = realpath($arg);
    if ($dir === false || !is_dir($dir)) {
        fwrite(STDERR, "check-asset-links: {$arg} is not a folder.\n");
        exit(2);
    }
    $dirs[] = $dir;
}

// CHECK_ASSET_LINKS_ROOT stands in for the repository, for this check's test.
$root = getenv('CHECK_ASSET_LINKS_ROOT') ?: dirname(__DIR__, 2);
if (!is_dir($root) || !@chdir($root)) {
    fwrite(STDERR, "check-asset-links: {$root} is not a folder.\n");
    exit(2);
}

// src or href, not part of a longer name such as data-src. Whatever stands
// before it (whitespace, a quote, PHP that may print nothing) can end up next
// to it in the page, so the check does not try to tell an attribute from text
// inside another attribute's value: such text fails too, and is rare. The path
// must end in .js or .css before any # (the browser does not send the
// fragment after it), and the link must close there: at its closing quote,
// spaces the browser strips allowed (around the URL and before the fragment,
// not inside the path), or, with no quotes, at whitespace or >.
// A link with ?v= never matches. The source is read as written: character
// references such as &#35; are not decoded. Asset links here are written
// plainly, and a path that needs them should go through _asset() anyway.
// One branch for each way of quoting, each without backtracking into the
// fragment, so a long fragment cannot exhaust the regular expression engine.
const PATTERN = '#(?<![\\w-])(?:src|href)\\s*=\\s*(?:'
    . '"\\s*/assets/[^"?\\#]+\\.(?:js|css)\\s*(?:\\#[^"]*+)?"'
    . "|'\\s*/assets/[^'?\\#]+\\.(?:js|css)\\s*(?:\\#[^']*+)?'"
    . '|/assets/[^?\\#\\s>]+\\.(?:js|css)(?:\\#[^\\s>]*+)?(?=[\\s>]|$))#i';

// A quoted http://, https:// or // address of a script or stylesheet. An
// address with PHP in it holds a space and does not match.
const OUTSIDE = '#(["\'`])\\s*(?:https?:)?//[^"\'`\\s]+\\.(?:m?js|css)(?:[?\\#][^"\'`\\s]*+)?\\s*\\1'
    // The same with no quotes, in a src or an href.
    . '|(?<![\\w-])(?:src|href)\\s*=\\s*(?:https?:)?//[^"\'`\\s>?\\#]+\\.(?:m?js|css)(?:[?\\#][^\\s>]*+)?(?=[\\s>]|$)'
    // Any address in a script or link element, such as https://fonts.example.org/css2?family=Roboto.
    . '|<(?:script\\b[^>]*?\\ssrc|link\\b[^>]*?\\shref)\\s*=\\s*["\']?\\s*(?:https?:)?//#i';

$problems = [];
$dirs = $dirs ?: ['app', 'public'];
foreach ($dirs as $dir) {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $path = str_replace('\\', '/', $file->getPathname());
        $source = file_get_contents($path);
        if ($source === false) {
            fwrite(STDERR, "check-asset-links: {$path} could not be read.\n");
            exit(2);
        }
        if (preg_match_all(PATTERN, $source, $matches, PREG_OFFSET_CAPTURE) === false) {
            fwrite(STDERR, "check-asset-links: {$path} could not be read: " . preg_last_error_msg() . ".\n");
            exit(2);
        }
        foreach ($matches[0] as [, $offset]) {
            $problems[] = sprintf(
                "%s:%d: an /assets/ link does not use _asset(). Write it as <?= _asset('/assets/...') ?>.",
                $path,
                substr_count($source, "\n", 0, $offset) + 1
            );
        }
        if (preg_match_all(OUTSIDE, $source, $matches, PREG_OFFSET_CAPTURE) === false) {
            fwrite(STDERR, "check-asset-links: {$path} could not be read: " . preg_last_error_msg() . ".\n");
            exit(2);
        }
        foreach ($matches[0] as [, $offset]) {
            $problems[] = sprintf(
                '%s:%d: a script or stylesheet comes from another website. Labs work without internet: '
                    . 'keep a copy in public/assets/.',
                $path,
                substr_count($source, "\n", 0, $offset) + 1
            );
        }
    }
}
sort($problems, SORT_NATURAL);

if ($problems !== []) {
    foreach ($problems as $problem) {
        fwrite(STDERR, "check-asset-links: {$problem}\n");
    }
    exit(1);
}

echo "check-asset-links: every /assets/ script and stylesheet link uses _asset(), and none comes from another website.\n";
