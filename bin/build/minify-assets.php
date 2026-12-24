<?php

/**
 * Writes the small copy of each of our stylesheets and scripts, such as
 * public/assets/css/style.min.css for style.css. Edit the readable file, run
 * this, and commit both. _asset() sends the small copy, except on a machine
 * with APPLICATION_ENV=development.
 *
 * It needs Node: esbuild runs through npx, at the version below. Servers need
 * neither. The first line of a small copy holds a checksum of the readable file
 * and one of the small copy. With --check the script compares them, needs no
 * Node, changes nothing, and exits 1 when a copy is missing, old or changed by
 * hand.
 *
 * Usage: php bin/build/minify-assets.php [--check] [--root=<dir>]
 *
 *   --root  the folder holding public/assets (default: this repo)
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

const ESBUILD = 'esbuild@0.28.2';
const BROWSERS = 'chrome109,firefox115';
const FOLDERS = ['css', 'js', 'plugins/datatables', 'plugins/daterangepicker'];
/** These arrive small from their makers. */
const ALREADY_SMALL = '/^(highcharts|dayjs|DYMO)/';

/** @return list<string> the readable files, from public/assets */
function readableFiles(string $assets): array
{
    $files = [];
    foreach (FOLDERS as $folder) {
        foreach (glob("$assets/$folder/*.{css,js}", GLOB_BRACE) ?: [] as $file) {
            $name = basename($file);
            if (!str_contains($name, '.min.') && !preg_match(ALREADY_SMALL, $name)) {
                $files[] = "$folder/$name";
            }
        }
    }
    sort($files);
    return $files;
}

function smallCopyOf(string $file): string
{
    return (string) preg_replace('/\.(css|js)$/', '.min.$1', $file);
}

function checksumLine(string $file, string $readable, string $small): string
{
    return sprintf(
        "/* Made from %s by bin/build/minify-assets.php. %s %s */\n",
        basename($file),
        substr(hash('sha256', $readable), 0, 16),
        substr(hash('sha256', $small), 0, 16)
    );
}

/** What is wrong with a small copy, or null. */
function problemWith(string $assets, string $file): ?string
{
    $copy = "$assets/" . smallCopyOf($file);
    if (!is_file($copy)) {
        return 'has no small copy';
    }
    [$line, $small] = explode("\n", (string) file_get_contents($copy), 2) + ['', ''];
    if ("$line\n" === checksumLine($file, (string) file_get_contents("$assets/$file"), $small)) {
        return null;
    }
    return 'does not match its small copy';
}

$options = getopt('', ['check', 'root:']);
$assets = rtrim((string) ($options['root'] ?? dirname(__DIR__, 2)), '/') . '/public/assets';
$files = readableFiles($assets);
if ($files === []) {
    fwrite(STDERR, "minify-assets: no stylesheets or scripts under $assets\n");
    exit(1);
}

$problems = [];
foreach ($files as $file) {
    $problem = problemWith($assets, $file);
    if ($problem !== null) {
        $problems[$file] = $problem;
    }
}

if (isset($options['check'])) {
    foreach ($problems as $file => $problem) {
        fwrite(STDERR, "public/assets/$file $problem.\n");
    }
    if ($problems !== []) {
        fwrite(STDERR, "minify-assets: run composer minify-assets and commit the .min files.\n");
        exit(1);
    }
    echo 'minify-assets: ' . count($files) . " small copies match.\n";
    exit(0);
}

foreach (array_keys($problems) as $file) {
    // Read first: if someone saves the file meanwhile, --check finds the copy old.
    $readable = (string) file_get_contents("$assets/$file");
    $command = [
        'npx', '--yes', '--ignore-scripts', ESBUILD, "$assets/$file",
        '--minify', '--target=' . BROWSERS, '--legal-comments=inline', '--log-level=warning',
    ];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    $small = is_resource($process) ? (string) stream_get_contents($pipes[1]) : '';
    if (!is_resource($process) || proc_close($process) !== 0 || trim($small) === '') {
        fwrite(STDERR, "minify-assets: could not make the small copy of $file. Is Node installed?\n");
        exit(1);
    }
    $copy = checksumLine($file, $readable, $small) . $small;
    if (@file_put_contents("$assets/" . smallCopyOf($file), $copy) !== strlen($copy)) {
        fwrite(STDERR, "minify-assets: could not write the small copy of $file.\n");
        exit(1);
    }
    printf("%-46s %7d -> %6d bytes\n", $file, strlen($readable), strlen($small));
}
echo 'minify-assets: ' . count($problems) . ' made, ' . (count($files) - count($problems)) . " were up to date.\n";
