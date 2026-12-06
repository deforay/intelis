<?php

/**
 * Static check: request values are escaped where a page prints them.
 *
 * _sanitizeInput() runs HTML Purifier, which strips tags but leaves quotes. A
 * request value echoed into an attribute or a JS string can still close it and
 * add its own script, so every page that prints one has to escape it for the
 * place it lands: _escapeRequestValue() in HTML, _jsEscape() in <script>, and
 * _jsAttributeEscape() inside an inline handler such as onclick.
 *
 * Four shapes are caught, across every PHP file under app/:
 *
 * - a superglobal printed as is: `<?= $_GET['x'] ?>`, `echo $_POST['x']`, or the
 *   request URI. Comparisons (`echo $_GET['x'] == 'y' ? ... : ...`) are fine.
 * - htmlspecialchars() output inside a quoted JS string in an on*="..." handler.
 *   The browser decodes the attribute before running the handler, so &#039;
 *   turns back into a quote that ends the JS string.
 * - a stored value printed as is into a value="..." attribute:
 *   `value="<?= $row['name'] ?>"`. Stored text keeps its quotes, so a name
 *   holding `"` ends the attribute and adds its own. Print it with
 *   _escapeRequestValue(), which escapes the quote and leaves &lt; as it is.
 * - a select2 escapeMarkup that returns the markup unchanged. select2 then
 *   writes the option text into the page as HTML, and the browser has already
 *   read the stored &lt; back into <. Use select2Text from main.js.php.
 *   This one is also checked in public/assets/js.
 *
 * A value copied into a variable first is not traced: this is a guardrail
 * against the copy-paste shapes the sweep removed, not a proof.
 *
 * Usage: php bin/build/check-request-output-escaping.php
 */

declare(strict_types=1);

require __DIR__ . '/../lib/help.php';
bin_help_if_requested(__FILE__);

const REPO_DIR = __DIR__ . '/../..';

const SUPERGLOBAL = '(?:\$_(?:GET|POST|REQUEST|COOKIE)\[|'
    . '\$_SERVER\[\s*[\'"](?:REQUEST_URI|QUERY_STRING|PHP_SELF|HTTP_REFERER)[\'"]\s*\])';

/** `<?=`, echo or print followed straight by a superglobal (parentheses allowed). */
const RAW_ECHO_PATTERN = '/(?:<\?=|\becho\b|\bprint\b)[\s(]*' . SUPERGLOBAL . '/';

/** The superglobal is only compared, never printed. */
const COMPARISON_PATTERN = '/' . SUPERGLOBAL . '[^\]]*\]\s*(?:==|!=|<>)/';

/** An inline handler whose quoted JS string holds htmlspecialchars() output. */
const HANDLER_PATTERN = '/\bon[a-z]+\s*=\s*"[^"]*\'<\?(?:=|php\s+echo)[^?]*htmlspecialchars/i';

/** A variable or array read, or several joined with string literals. */
const READ = '\$[A-Za-z_]\w*(?:\[[^\]]*\]|->[A-Za-z_]\w*)*';
const PRINTED = READ . '(?:\s*\.\s*(?:' . READ . '|\'[^\'\\\\]*\'|"[^"\\\\$]*"))*'
    . '(?:\s*\?\?\s*(?:\'\'|""|null))?';

/** A read printed as is into a quoted value attribute, even after a line break. */
const RAW_VALUE_PATTERN = '/\bvalue\s*=\s*(["\'])\s*<\?(?:=|php\s+echo)\s*(?:\(\s*(?:\(string\)\s*)?)?'
    . PRINTED . '\s*\)?\s*;?\s*\?>\1/';

/** A select2 escapeMarkup that hands the markup back unchanged. */
const PASS_THROUGH_PATTERN = '/[\'"]?escapeMarkup[\'"]?\s*:\s*(?:function\s*\(\s*(\w+)\s*\)\s*\{\s*return\s+\1\s*;?\s*\}'
    . '|\(?\s*(\w+)\s*\)?\s*=>\s*(?:\{\s*return\s+\2\s*;?\s*\}|\2\s*(?=[,}\s])))/';

$violations = [];
$checked = 0;

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(REPO_DIR . '/app', FilesystemIterator::SKIP_DOTS)
);
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $name = substr($file->getPathname(), strlen(REPO_DIR) + 1);
    if (str_starts_with($name, 'app/locales/')) {
        continue;
    }
    $checked++;
    foreach (file($file->getPathname()) as $i => $line) {
        if (preg_match(RAW_ECHO_PATTERN, $line) && !preg_match(COMPARISON_PATTERN, $line)) {
            $violations[] = [
                'where' => $name . ':' . ($i + 1),
                'hint' => 'request value printed without escaping: ' . trim($line),
            ];
        } elseif (preg_match(HANDLER_PATTERN, $line)) {
            $violations[] = [
                'where' => $name . ':' . ($i + 1),
                'hint' => 'htmlspecialchars() inside an inline handler\'s JS string: ' . trim($line),
            ];
        }
    }
}

$scripts = glob(REPO_DIR . '/public/assets/js/*.php') ?: [];
$pages = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(REPO_DIR . '/app', FilesystemIterator::SKIP_DOTS)
);
foreach ([...iterator_to_array($pages, false), ...$scripts] as $file) {
    $path = (string) $file;
    if (!str_ends_with($path, '.php')) {
        continue;
    }
    $source = (string) file_get_contents($path);
    $rules = [
        RAW_VALUE_PATTERN => 'stored value printed into value="..." without escaping: use _escapeRequestValue()',
        PASS_THROUGH_PATTERN => 'select2 escapeMarkup returns the markup unchanged: use select2Text(markup)',
    ];
    foreach ($rules as $pattern => $hint) {
        preg_match_all($pattern, $source, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [, $offset]) {
            $violations[] = [
                'where' => substr($path, strlen(REPO_DIR) + 1) . ':' . (substr_count($source, "\n", 0, $offset) + 1),
                'hint' => $hint,
            ];
        }
    }
}

echo "check-request-output-escaping: {$checked} files scanned" . PHP_EOL;

if ($violations === []) {
    echo 'check-request-output-escaping: no page prints a request or stored value unescaped.' . PHP_EOL;
    exit(0);
}

echo PHP_EOL;
foreach ($violations as $violation) {
    echo "  {$violation['where']}" . PHP_EOL;
    echo "      {$violation['hint']}" . PHP_EOL;
}
echo PHP_EOL;
echo 'Escape for where the value lands: _escapeRequestValue() in HTML text or a' . PHP_EOL;
echo 'quoted attribute, _jsEscape() in <script> (it adds the quotes), and' . PHP_EOL;
echo '_jsAttributeEscape() inside onclick="..." and other handlers.' . PHP_EOL;
echo 'A select2 escapeMarkup returns select2Text(markup).' . PHP_EOL;

exit(1);
