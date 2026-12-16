<?php

declare(strict_types=1);

// A bootstrap both defines constants and requires files by definition, which is the one
// thing PSR1's side-effects rule asks a file not to do. The rule is right about ordinary
// files and cannot be satisfied by this one.
// phpcs:disable PSR1.Files.SideEffects

require_once dirname(__DIR__) . '/vendor/autoload.php';

// The application's constants -- sample statuses, country identifiers -- are plain
// namespaced consts rather than class constants, so the autoloader never sees them and
// any code path referencing one fatals in a unit test. Loading them here means a test
// can drive real service code instead of steering around it.
//
// constants.php resolves CORE\SYSADMIN_SECRET_KEY_FILE against VAR_PATH at load time, so
// that has to exist first. It points at a throwaway directory: nothing under test writes
// there, and a test that did would be reaching further than a unit test should.
// LegacyRequestHandler resolves a page against APPLICATION_PATH, and several
// utilities resolve paths against ROOT_PATH. bootstrap.php defines both; a test
// driving that code needs them to mean the same thing.
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__));
}
if (!defined('APPLICATION_PATH')) {
    define('APPLICATION_PATH', ROOT_PATH . DIRECTORY_SEPARATOR . 'app');
}

// The test MySQL login saved by composer setup-tests. A login already in the environment wins.
\Tests\Support\TestDbSettings::load();

// Each run, and each ParaTest worker in it, gets its own directory and database names,
// so two runs on one machine never touch each other's files or tables. Removed when the
// run ends. See Tests\Support\TestRun.
\Tests\Support\TestRun::start();
if (!defined('VAR_PATH')) {
    define('VAR_PATH', \Tests\Support\TestRun::varPath());
}
if (!is_dir(VAR_PATH)) {
    mkdir(VAR_PATH, 0777, true);
}

// Derived from VAR_PATH in bootstrap.php. Anything that logs or caches on a failure
// path -- DatabaseService does both -- resolves these at call time, so a test that
// drives real service code needs them to exist.
if (!defined('LOG_PATH')) {
    define('LOG_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'logs');
}
if (!defined('CACHE_PATH')) {
    define('CACHE_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'cache');
}
foreach ([LOG_PATH, CACHE_PATH] as $path) {
    if (!is_dir($path)) {
        mkdir($path, 0777, true);
    }
}

// download.php serves out of exactly two roots and DownloadTokenUtility refuses to sign
// anything outside them, so a test that exercises a grant needs these to be real
// directories it can drop a file into.
if (!defined('WEB_ROOT')) {
    define('WEB_ROOT', VAR_PATH . DIRECTORY_SEPARATOR . 'public');
}
if (!defined('TEMP_PATH')) {
    define('TEMP_PATH', WEB_ROOT . DIRECTORY_SEPARATOR . 'temporary');
}
// TCPDF's Error() calls die() unless K_TCPDF_THROW_EXCEPTION_ERROR is true, and a
// die() inside a test ends PHPUnit with exit code 0 and the remaining tests unrun.
// TCPDF's own config file defines that constant without checking, so it is skipped,
// and TCPDF's autoconfig fills in the same defaults for everything else.
if (!defined('K_TCPDF_EXTERNAL_CONFIG')) {
    define('K_TCPDF_EXTERNAL_CONFIG', true);
}
if (!defined('K_TCPDF_THROW_EXCEPTION_ERROR')) {
    define('K_TCPDF_THROW_EXCEPTION_ERROR', true);
}
if (!defined('VAR_TEMP_PATH')) {
    define('VAR_TEMP_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'temporary');
}
foreach ([TEMP_PATH, VAR_TEMP_PATH] as $path) {
    if (!is_dir($path)) {
        mkdir($path, 0777, true);
    }
}

require_once dirname(__DIR__) . '/app/system/constants.php';

// The app's translation helpers live in app/system/functions.php, which pulls in the
// whole framework on load. A unit test only needs _translate() to hand back the string
// it was given, so it is stubbed here rather than dragging the framework into the suite.
// Guarded, so if the real one is ever loaded first it wins. A test that has to see a
// string go through translation puts it in $GLOBALS['testTranslations'] (and takes
// it out after): text => what to hand back.
if (!function_exists('_translate')) {
    function _translate(?string $text, bool|string $escapeTextOrContext = false): string
    {
        return (string) ($GLOBALS['testTranslations'][(string) $text] ?? $text);
    }
}

// Result PDFs print names and headings through these. Same as the real ones.
if (!function_exists('_toUpperCase')) {
    function _toUpperCase(?string $string): ?string
    {
        return $string ? (new \Symfony\Component\String\UnicodeString($string))->upper()->toString() : $string;
    }
}
if (!function_exists('_capitalizeFirstLetter')) {
    function _capitalizeFirstLetter(?string $string): string
    {
        if ($string === null || $string === '' || $string === '0') {
            return (string) $string;
        }
        $str = new \Symfony\Component\String\UnicodeString($string);
        return $str->slice(0, 1)->upper()->append($str->slice(1)->toString())->toString();
    }
}

// The escaping wrappers pages print into scripts and markup. Stubbed with the
// same escaping as the real ones, so a test sees what a page would print.
if (!function_exists('_jsTranslate')) {
    function _jsTranslate(?string $text): string
    {
        return \App\Utilities\OutputEscapeUtility::jsString((string) $text);
    }
}
if (!function_exists('_htmlTranslate')) {
    function _htmlTranslate(?string $text): string
    {
        return htmlspecialchars(_translate($text), ENT_QUOTES, 'UTF-8');
    }
}

// The output escapers pages wrap request values in. The real helpers live in
// functions.php with the framework, but each is one line over
// OutputEscapeUtility, so these call the same class and a test sees exactly
// what the page would print.
if (!function_exists('_sanitizeOutput')) {
    function _sanitizeOutput($string): string
    {
        return \App\Utilities\OutputEscapeUtility::html($string);
    }
}
if (!function_exists('_escapeRequestValue')) {
    function _escapeRequestValue($value): string
    {
        return \App\Utilities\OutputEscapeUtility::requestValue($value);
    }
}
if (!function_exists('_jsEscape')) {
    function _jsEscape($value): string
    {
        return \App\Utilities\OutputEscapeUtility::js($value);
    }
}
if (!function_exists('_jsStringEscape')) {
    function _jsStringEscape($value): string
    {
        return \App\Utilities\OutputEscapeUtility::jsString($value);
    }
}
if (!function_exists('_jsAttributeEscape')) {
    function _jsAttributeEscape($value): string
    {
        return \App\Utilities\OutputEscapeUtility::jsInAttribute($value);
    }
}
if (!function_exists('_plainText')) {
    function _plainText(mixed $value): mixed
    {
        return \App\Utilities\OutputEscapeUtility::plainText($value);
    }
}

// Pages load their /assets/ scripts and stylesheets through this. Copied as
// it is, since it needs only WEB_ROOT.
if (!function_exists('_asset')) {
    function _asset(string $path): string
    {
        static $versions = [];
        $path = '/' . ltrim($path, '/');
        if (!isset($versions[$path])) {
            $file = WEB_ROOT . $path;
            $versions[$path] = is_file($file) ? (string) filemtime($file) : '';
        }
        return $versions[$path] !== '' ? "{$path}?v={$versions[$path]}" : $path;
    }
}

// Same reasoning for the request helpers the swept endpoints call. _sanitizeInput()
// does what the real one does to a string, so a test sees the value a page stores:
// "<" and "&" arrive as "&lt;" and "&amp;". A passthrough here hid that the real one
// deleted "<LDL". _rawInput() mirrors the real lookup order: the registered
// request's parsed body, then $_POST.
if (!function_exists('_sanitizeInput')) {
    function _sanitizeInput(mixed $input, bool $nullifyEmptyStrings = false): mixed
    {
        if (is_array($input)) {
            foreach ($input as $key => $value) {
                $input[$key] = _sanitizeInput($value, $nullifyEmptyStrings);
            }
            return $input;
        }
        if (!is_string($input)) {
            return $input;
        }
        $input = \App\Utilities\MiscUtility::toUtf8($input);
        $input = \App\Utilities\MiscUtility::cleanString($input);
        $input = \App\Utilities\InputSanitizer::clean(is_string($input) ? $input : '');
        return ($nullifyEmptyStrings && $input === '') ? null : $input;
    }
}

// The API endpoints read appVersion off the streamed payload with this. Copied
// as it is, since it needs nothing of the framework.
if (!function_exists('_getIteratorKey')) {
    function _getIteratorKey(mixed $iterator, $key): mixed
    {
        if (!$iterator instanceof Traversable) {
            return null;
        }
        try {
            foreach ($iterator as $iteratorKey => $value) {
                if ((string) $iteratorKey === (string) $key) {
                    return $value;
                }
            }
        } catch (\JsonMachine\Exception\PathNotFoundException) {
            return null;
        }
        return null;
    }
}

// The request helpers cast posted values with this. Copied as it is, since it
// needs nothing of the framework.
if (!function_exists('_castVariable')) {
    function _castVariable(mixed $variable, ?string $expectedType = null, bool $isNullable = true): mixed
    {
        if ($variable === null || (is_string($variable) && trim($variable) === '') || $variable === []) {
            if ($isNullable) {
                return null;
            }
            return match ($expectedType) {
                'array' => [],
                'json' => '{}',
                'string' => '',
                'int' => 0,
                'float' => 0.0,
                'bool' => false,
                default => null,
            };
        }

        return match ($expectedType) {
            'int' => (int) $variable,
            'float' => (float) $variable,
            'string' => (string) $variable,
            'bool' => (bool) $variable,
            'array' => is_array($variable) ? $variable : (array) $variable,
            'json' => \App\Utilities\JsonUtility::toJSON($variable),
            default => $variable,
        };
    }
}

// The AJAX guard the endpoints call. The real one asks UsersService, which the
// suite does not boot; this keeps the one rule a test relies on -- superadmin
// (role 1) always passes, anyone else needs the privilege in their session --
// so an endpoint under test still refuses a caller without the page's privilege.
if (!function_exists('_requirePrivilege')) {
    function _requirePrivilege(string $page, ?string $message = null): void
    {
        if ((int) ($_SESSION['roleId'] ?? 0) === 1 || isset($_SESSION['privileges'][$page])) {
            return;
        }
        throw new \App\Exceptions\SystemException(
            $message ?? 'You do not have permission to perform this action.',
            403
        );
    }
}

// The soft check listing endpoints make to decide which row actions to show.
// Same rule as the guard above, answered instead of thrown.
if (!function_exists('_isAllowed')) {
    function _isAllowed($currentRequest, $privileges = null): bool
    {
        return (int) ($_SESSION['roleId'] ?? 0) === 1
            || isset(($privileges ?? $_SESSION['privileges'] ?? [])[(string) $currentRequest]);
    }
}

// A title attribute for a row's hover text. Listings build it per row; what
// it says is not what an endpoint test asserts.
if (!function_exists('_tooltipAttribute')) {
    function _tooltipAttribute(array $lines): string
    {
        return '';
    }
}

// The Batch and Manifest labels the request listings add to the Sample ID
// cell, and the filter panel's Batch / Manifest select. Same output as the
// real helpers, built on the stubs above.
if (!function_exists('_sampleGroupingLabels')) {
    function _sampleGroupingLabels(?string $batchCode, ?string $manifestCode): string
    {
        $tags = [];
        $codes = [
            'batch' => ['fa-layer-group', _htmlTranslate('Batch Code'), $batchCode],
            'manifest' => ['fa-truck', _htmlTranslate('Manifest Code'), $manifestCode],
        ];
        foreach ($codes as $kind => [$icon, $label, $code]) {
            $code = trim((string) $code);
            if ($code !== '') {
                $tags[] = '<span class="sample-tag sample-tag-' . $kind . '" title="' . $label . '">'
                    . '<i class="fa-solid ' . $icon . '" aria-hidden="true"></i>'
                    . '<span class="sr-only">' . $label . ': </span>' . _sanitizeOutput($code) . '</span>';
            }
        }

        return $tags === [] ? '' : '<div class="sample-tags">' . implode('', $tags) . '</div>';
    }
}
if (!function_exists('_sampleGroupingFilterSelect')) {
    function _sampleGroupingFilterSelect(string $id = 'groupingFilter'): string
    {
        $options = [
            '' => _htmlTranslate('All'),
            \App\Utilities\ListingFilterClauseBuilder::NOT_BATCHED => _htmlTranslate('Not in a batch'),
            \App\Utilities\ListingFilterClauseBuilder::NOT_MANIFESTED => _htmlTranslate('Not on a manifest'),
        ];
        $html = '<select class="form-control" id="' . _sanitizeOutput($id) . '" name="' . _sanitizeOutput($id) . '"'
            . ' style="width:220px;">';
        foreach ($options as $value => $label) {
            $html .= '<option value="' . _sanitizeOutput($value) . '">' . $label . '</option>';
        }
        return $html . '</select>';
    }
}

// The real helper is one line over DownloadTokenUtility, which works against the
// TEMP_PATH defined above, so the stub does the same rather than pretend.
if (!function_exists('_downloadToken')) {
    function _downloadToken(string $filePath, ?int $ttlSeconds = null): string
    {
        return \App\Utilities\DownloadTokenUtility::sign($filePath, $ttlSeconds);
    }
}

// The API files read their body through ApiService::getJsonFromRequest(), which
// hands it to _sanitizeJson(). That helper catches any Throwable and answers
// with an empty body, so without this stub every filter an API test sends is
// silently dropped and the endpoint appears to work. Mirrors the real helper
// on top of the passthrough _sanitizeInput() above.
if (!function_exists('_sanitizeJson')) {
    function _sanitizeJson(
        string $jsonString,
        bool $nullifyEmptyStrings = false,
        bool $returnAsArray = false
    ): string|array {
        $decoded = json_decode($jsonString, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $returnAsArray ? [] : '{}';
        }
        $sanitized = _sanitizeInput($decoded, $nullifyEmptyStrings);

        return $returnAsArray ? $sanitized : json_encode($sanitized);
    }
}

if (!function_exists('_rawInput')) {
    function _rawInput(string $key, mixed $default = null): mixed
    {
        try {
            $request = \App\Registries\AppRegistry::get('request');
        } catch (\Throwable) {
            $request = null;
        }
        $body = ($request instanceof \Psr\Http\Message\ServerRequestInterface)
            ? $request->getParsedBody()
            : null;

        if (!is_array($body)) {
            $body = $_POST ?? [];
        }

        return $body[$key] ?? $default;
    }
}

// The repository invalidates file-cache tags after reference writes; the real
// helper needs the container-built FileCacheUtility, which the suite does not
// boot. This stub records the tags instead, so a test can assert that a write
// actually invalidates what its entity declares.
if (!function_exists('_invalidateFileCacheByTags')) {
    function _invalidateFileCacheByTags($tags): void
    {
        $GLOBALS['__invalidatedCacheTags'][] = is_array($tags) ? $tags : [$tags];
    }
}

// The sign-in page screens the login name for injection-shaped input before
// anything else. What a test of the sign-in checks is the password, so the
// screen lets every name through.
if (!function_exists('_isPotentiallyMalicious')) {
    function _isPotentiallyMalicious(string $input): bool
    {
        return false;
    }
}
