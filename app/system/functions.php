<?php

use Slim\Psr7\UploadedFile;
use App\Services\UsersService;
use App\Utilities\JsonUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Services\SystemService;
use App\Utilities\LoggerUtility;
use App\Utilities\InputSanitizer;
use App\Exceptions\SystemException;
use App\Utilities\FileCacheUtility;
use App\Utilities\DownloadTokenUtility;
use App\Registries\ContainerRegistry;
use function iter\count as iterCount;
use Psr\Http\Message\UploadedFileInterface;
use Symfony\Component\String\UnicodeString;
use Symfony\Component\String\Slugger\AsciiSlugger;


function _translate(?string $text, bool|string $escapeTextOrContext = false): string
{
    $sessionLocale = '';
    if (session_status() !== PHP_SESSION_NONE) {
        $sessionLocale = $_SESSION['APP_LOCALE'] ?? '';
    }
    // Backward compatibility: treat true/false as 'js'/'plain'
    $context = match (gettype($escapeTextOrContext)) {
        'boolean' => $escapeTextOrContext ? 'js' : 'plain',
        'string' => $escapeTextOrContext,
        default => 'plain',
    };

    // Escaping must apply even when translation is skipped (en_US or empty text)
    if ($text === null || $text === '' || $text === '0' || !is_string($text) || $sessionLocale === 'en_US') {
        return _escapeTranslated($text ?? '', $context);
    }

    // The catalogue is an array OPcache keeps in memory, so a lookup costs less
    // than any cache in front of it. A file-cache memo used to sit here: it did a
    // backtrace, a reflection and a disk read for every text, and from the command
    // line, where no session is started, it shared one entry across all languages.
    return _escapeTranslated(SystemService::translate($text), $context);
}

function _escapeTranslated(string $text, string $context): string
{
    return match ($context) {
        'js' => \App\Utilities\OutputEscapeUtility::jsString($text),
        'html' => htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), // HTML attribute-safe
        default => $text, // Plain, unescaped
    };
}

function _jsTranslate(?string $text): string
{
    return _translate($text, 'js');
}

function _htmlTranslate(?string $text): string
{
    return _translate($text, 'html');
}


function _isAllowed($currentRequest, $privileges = null): bool
{
    /** @var UsersService  $usersService */
    $usersService = ContainerRegistry::get(UsersService::class);
    return $usersService->isAllowed($currentRequest, $privileges);
}

/**
 * Hard authorization guard for action/helper (BFF) endpoints.
 *
 * The ACL middleware skips AJAX requests, so a state-changing helper that is
 * only ever reached from a privileged page is otherwise callable by any
 * authenticated user. Call this at the top of such a helper, passing the
 * privilege its legitimate caller already holds (i.e. the page that hosts the
 * form/action). A caller without that privilege is, by definition, not a
 * legitimate one, so this can deny only illegitimate requests.
 */
function _requirePrivilege(string $page, ?string $message = null): void
{
    if (!_isAllowed($page)) {
        throw new SystemException(
            $message ?? _translate('You do not have permission to perform this action.'),
            403
        );
    }
}

/**
 * Reads a value straight from the request body, deliberately skipping _sanitizeInput().
 *
 * Secrets must never be sanitized. _sanitizeInput() runs the value through HTML
 * Purifier, which is an HTML sanitizer and behaves like one: it rewrites & as
 * &amp; and removes anything shaped like a tag. So the password "mko)(*&^" is
 * stored as "mko)(*&amp;^" and "P@ss<word>" is silently cut down to "P@ss".
 *
 * What gets saved is then not what was typed, and nothing complains at the time.
 * A user password mangled this way can never be used to log in, because the login
 * form reads $_POST directly; a database password mangled this way is written into
 * configs/config.production.php and fails every connection from then on.
 *
 * Passwords are never rendered back into a page, so there is nothing to escape
 * against here - they are hashed, or handed to MySQL as a bound value.
 *
 * @param string $key Field name in the parsed request body
 * @param mixed $default Returned when the field is absent
 * @return mixed The raw, untouched submitted value
 */
function _rawInput(string $key, mixed $default = null): mixed
{
    $request = \App\Registries\AppRegistry::get('request');
    $body = ($request instanceof \Psr\Http\Message\ServerRequestInterface)
        ? $request->getParsedBody()
        : null;

    if (!is_array($body)) {
        // Fall back to the superglobal so callers still work outside the Slim
        // request cycle (CLI helpers, legacy includes).
        $body = $_POST ?? [];
    }

    return $body[$key] ?? $default;
}

/**
 * Sanitizes input data against XSS and other injection attacks
 *
 * NOTE: do not use this for passwords, API keys or any other secret. See
 * _rawInput() for why.
 *
 * @param mixed $input The input to sanitize
 * @param bool $nullifyEmptyStrings Whether to convert empty strings to null
 * @return mixed The sanitized input
 */
function _sanitizeInput(mixed $input, bool $nullifyEmptyStrings = false): mixed
{
    if (is_array($input)) {
        foreach ($input as $key => $value) {
            $input[$key] = _sanitizeInput($value, $nullifyEmptyStrings);
        }
    } elseif (is_object($input)) {
        $reflection = new ReflectionObject($input);
        $properties = $reflection->getProperties();
        foreach ($properties as $property) {
            $value = $property->getValue($input);
            $property->setValue($input, _sanitizeInput($value, $nullifyEmptyStrings));
        }
    } elseif (is_string($input)) {
        // Normalize encoding to UTF-8
        $input = MiscUtility::toUtf8($input);

        // FULL Unicode and invisible junk cleaning
        $input = MiscUtility::cleanString($input);

        // XSS cleaning via HTML Purifier
        $input = InputSanitizer::clean($input);

        // Convert empty strings to null if $nullifyEmptyStrings is true
        if ($nullifyEmptyStrings && $input === '') {
            $input = null;
        }
    }

    return $input;
}

/**
 * Sanitizes uploaded files, validating type, size, and name
 *
 * @param UploadedFile|array $files The file(s) to sanitize
 * @param array $allowedTypes Allowed file extensions
 * @param bool $sanitizeFileName Whether to sanitize filenames
 * @param int|null $maxSize Maximum file size in bytes
 * @return UploadedFileInterface|array|null The sanitized file(s)
 */
function _sanitizeFiles($files, array $allowedTypes = [], bool $sanitizeFileName = true, ?int $maxSize = null): UploadedFileInterface|array|null
{
    if ($maxSize === null) {
        $uploadMaxSize = ini_get('upload_max_filesize');
        $uploadMaxSize = $uploadMaxSize ? trim($uploadMaxSize) : '500M';
        $maxSize = MiscUtility::convertToBytes($uploadMaxSize);
    }

    $sanitizedFiles = [];
    $allowedMimeTypes = MiscUtility::getMimeTypeStrings($allowedTypes);

    $isSingleFile = !is_array($files);
    if ($isSingleFile) {
        $files = [$files];
    }


    $slugger = new AsciiSlugger();
    foreach ($files as $file) {
        if ($file instanceof UploadedFileInterface) {
            try {
                if ($file->getError() === UPLOAD_ERR_NO_FILE) {
                    throw new SystemException("No file was uploaded");
                }

                if ($file->getError() !== UPLOAD_ERR_OK) {
                    $errorMessage = match ($file->getError()) {
                        UPLOAD_ERR_INI_SIZE => 'File exceeds upload_max_filesize directive in php.ini',
                        UPLOAD_ERR_FORM_SIZE => 'File exceeds MAX_FILE_SIZE directive specified in the HTML form',
                        UPLOAD_ERR_PARTIAL => 'File was only partially uploaded',
                        UPLOAD_ERR_NO_TMP_DIR => 'Missing a temporary folder',
                        UPLOAD_ERR_CANT_WRITE => 'Failed to write file to disk',
                        UPLOAD_ERR_EXTENSION => 'A PHP extension stopped the file upload',
                        default => 'Unknown upload error',
                    };
                    throw new SystemException("File upload error: $errorMessage");
                }

                if ($file->getSize() > $maxSize) {
                    throw new SystemException('File size exceeds the maximum allowed size of ' .
                        round($maxSize / 1048576, 2) . ' MB');
                }

                $fileExtension = strtolower(pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION));
                $fileMimeType = $file->getClientMediaType();

                if (
                    $allowedTypes !== [] &&
                    (!in_array($fileExtension, $allowedTypes) ||
                        !in_array($fileMimeType, $allowedMimeTypes))
                ) {
                    throw new SystemException('File type is not allowed. Allowed types: ' .
                        implode(', ', $allowedTypes));
                }

                // Additional MIME type validation if possible
                if (function_exists('mime_content_type') && $file->getStream()->isReadable()) {
                    $tempFile = $file->getStream()->getMetadata('uri');
                    if ($tempFile && file_exists($tempFile)) {
                        $actualMimeType = mime_content_type($tempFile);
                        if ($allowedMimeTypes !== [] && !in_array($actualMimeType, $allowedMimeTypes)) {
                            throw new SystemException('File content type does not match the allowed types');
                        }
                    }
                }

                if ($sanitizeFileName) {
                    // Option 1: Preserve original filename with sanitization
                    $sanitizedFilename = $slugger->slug(pathinfo((string) $file->getClientFilename(), PATHINFO_FILENAME))->lower() . '.' . pathinfo((string) $file->getClientFilename(), PATHINFO_EXTENSION);
                    if (strlen($sanitizedFilename) > 0 && $sanitizedFilename[0] === '.') {
                        $sanitizedFilename = '_' . ltrim($sanitizedFilename, '.');
                    }

                    // Option 2: Generate a random filename while preserving the extension
                    // Uncomment to use this approach instead
                    /*
                    $fileExtension = strtolower(pathinfo($file->getClientFilename(), PATHINFO_EXTENSION));
                    $sanitizedFilename = bin2hex(random_bytes(8)) . '.' . $fileExtension;
                    */

                    $file = new UploadedFile(
                        $file->getStream(),
                        $sanitizedFilename,
                        $file->getClientMediaType(),
                        (int) $file->getSize(),
                        $file->getError()
                    );
                }

                $sanitizedFiles[] = $file;
            } catch (SystemException $e) {
                $sanitizedFiles[] = null;
                LoggerUtility::logError('File validation error: ' . $e->getMessage(), [
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                    'trace' => $e->getTraceAsString()
                ]);
            } catch (Throwable $e) {
                $sanitizedFiles[] = null;
                LoggerUtility::logError('Unexpected file processing error: ' . $e->getMessage(), [
                    'line' => $e->getLine(),
                    'file' => $e->getFile(),
                    'trace' => $e->getTraceAsString()
                ]);
            }
        } else {
            $sanitizedFiles[] = null;
        }
    }

    return $isSingleFile ? $sanitizedFiles[0] : $sanitizedFiles;
}

/**
 * Sanitizes and validates JSON input
 *
 * @param string $jsonString The JSON string to sanitize
 * @param bool $nullifyEmptyStrings Whether to convert empty strings to null
 * @param bool $returnAsArray Whether to return sanitized data as array instead of JSON string
 * @return string|array Sanitized JSON string or array
 */
function _sanitizeJson(string $jsonString, bool $nullifyEmptyStrings = false, bool $returnAsArray = false): string|array
{
    // Decode JSON string
    $decoded = json_decode($jsonString, true);

    // Check for JSON errors
    if (json_last_error() !== JSON_ERROR_NONE) {
        return $returnAsArray ? [] : '{}';
    }

    // Sanitize the decoded data
    $sanitized = _sanitizeInput($decoded, $nullifyEmptyStrings);

    return $returnAsArray ? $sanitized : json_encode($sanitized);
}

/**
 * Mints a short-lived, signed grant for a generated file, to be handed to
 * download.php in place of the file name.
 *
 * Every export/report endpoint ends by telling the browser which file to fetch.
 * That echo is the one place in the app that knows the user was entitled to the
 * file, so it is where the grant is issued. Callers echo the return value
 * exactly where they used to echo the (url-encoded, or base64) file name, and
 * the existing `/download.php?f=' + data` JavaScript keeps working unchanged.
 *
 * Returns an empty string if the file is not under a trusted root, which the
 * calling JavaScript already treats as "generation failed".
 *
 * @param string $filePath Absolute path, or a name relative to a trusted root
 * @param int|null $ttlSeconds Overrides the default grant lifetime
 * @return string URL-safe token, safe to concatenate into a query string as-is
 */
function _downloadToken(string $filePath, ?int $ttlSeconds = null): string
{
    return DownloadTokenUtility::sign($filePath, $ttlSeconds);
}

/**
 * Securely serves a file for download or inline display with proper headers
 *
 * @param string $filePath Path to the file to serve
 * @param string|null $fileName Optional custom filename for the download
 * @param string|null $contentType Optional content type (defaults to autodetect)
 * @param bool $forceDownload Whether to force download (attachment) or allow inline display
 * @return bool Returns false if file doesn't exist, otherwise exits after serving
 */
function _serveSecureFile(
    string $filePath,
    ?string $fileName = null,
    ?string $contentType = null,
    bool $forceDownload = true
): bool {
    if (!file_exists($filePath) || !is_readable($filePath)) {
        return false;
    }

    // Use provided filename or original filename
    $fileName ??= basename($filePath);
    $fileName = _sanitizeInput($fileName);

    // Determine content type if not provided
    if ($contentType === null) {
        $contentType = mime_content_type($filePath) ?: 'application/octet-stream';
    }

    // Prevent caching
    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
    header('Cache-Control: private', false);
    header('Pragma: public');
    header('Expires: 0');

    // Set security headers
    header('Content-Security-Policy: default-src \'none\'; img-src \'self\'; script-src \'self\'; style-src \'self\'');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-XSS-Protection: 1; mode=block');

    // Set appropriate headers
    header("Content-Type: $contentType");

    // Determine disposition (attachment forces download, inline allows browser display if possible)
    $disposition = $forceDownload ? 'attachment' : 'inline';
    header("Content-Disposition: $disposition; filename=\"$fileName\"");

    header('Content-Length: ' . filesize($filePath));
    header('Content-Transfer-Encoding: binary');

    // Clear output buffer before sending the file
    if (ob_get_level() !== 0) {
        ob_end_clean();
    }

    // Send file
    readfile($filePath);
    exit;
}

/**
 * Checks if a string potentially contains an injection attempt
 *
 * @param string $input String to check
 * @return bool True if potentially malicious, false otherwise
 */
function _isPotentiallyMalicious(string $input): bool
{
    // Common SQL injection patterns
    $sqlPatterns = [
        '/(\%27)|(\')|(\-\-)|(\%23)|(#)/',
        '/((\%3D)|(=))[^\n]*((\%27)|(\')|(\-\-)|(\%3B)|;)/',
        '/\w*((\%27)|(\'))((\%6F)|o|(\%4F))((\%72)|r|(\%52))/',
        '/((\%27)|(\'))union/',
        '/exec(\s|\+)+(s|x)p\w+/',
        '/UNION\s+ALL\s+SELECT/i',
        '/SELECT\s+.*\s+FROM/i',
        '/INSERT\s+INTO/i',
        '/DELETE\s+FROM/i',
        '/DROP\s+TABLE/i'
    ];

    // Common XSS patterns
    $xssPatterns = [
        '/<script[^>]*>.*?<\/script>/is',
        '/on\w+\s*=\s*["\'][^"\']*["\']/',
        '/<\s*embed[^>]*>.*?<\s*\/\s*embed\s*>/is',
        '/<\s*object[^>]*>.*?<\s*\/\s*object\s*>/is',
        '/<\s*iframe[^>]*>.*?<\s*\/\s*iframe\s*>/is',
        '/javascript\s*:/i',
        '/vbscript\s*:/i',
        '/data\s*:/i'
    ];

    // Check SQL patterns
    foreach ($sqlPatterns as $pattern) {
        if (preg_match($pattern, $input)) {
            return true;
        }
    }

    // Check XSS patterns
    foreach ($xssPatterns as $pattern) {
        if (preg_match($pattern, $input)) {
            return true;
        }
    }

    return false;
}


/**
 * Casts a variable to the specified type
 *
 * @param mixed $variable The variable to cast
 * @param string|null $expectedType The type to cast to ('int', 'float', 'string', 'bool', 'array', 'json')
 * @param bool $isNullable Whether to return null for empty values
 * @return mixed The cast variable
 */
function _castVariable(mixed $variable, ?string $expectedType = null, bool $isNullable = true): mixed
{
    // Check if variable is empty
    if ($variable === null || (is_string($variable) && trim($variable) === '') || $variable === []) {
        if ($isNullable) {
            return null;
        } else {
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
    }

    return match ($expectedType) {
        'int' => (int) $variable,
        'float' => (float) $variable,
        'string' => (string) $variable,
        'bool' => (bool) $variable,
        'array' => is_array($variable) ? $variable : (array) $variable,
        'json' => JsonUtility::toJSON($variable),
        default => $variable,
    };
}

/**
 * Capitalizes the first letter of each word in a string
 *
 * @param string $string The input string
 * @param string $encoding The character encoding
 * @return string The string with the first letter of each word capitalized
 */
function _capitalizeWords(string $string): string
{
    return (new UnicodeString($string))->title()->toString();
}

/**
 * Capitalizes only the first letter of a string
 *
 * @param string|null $string The input string. NULL gives an empty string,
 *                            because result PDFs pass columns that can be NULL,
 *                            such as patient_gender.
 * @return string The string with only the first letter capitalized
 */
function _capitalizeFirstLetter(?string $string): string
{
    if ($string === null || $string === '' || $string === '0') {
        return (string) $string;
    }

    $str = new UnicodeString($string);
    return $str->slice(0, 1)->upper()->append($str->slice(1)->toString())->toString();
}

/**
 * Converts a string to uppercase
 *
 * @param string|null $string The input string
 * @param string $encoding The character encoding
 * @return string|null The uppercase string or null if input was null
 */
function _toUpperCase(?string $string): ?string
{
    return $string ? (new UnicodeString($string))->upper()->toString() : $string;
}

/**
 * Converts a string to lowercase
 *
 * @param string|null $string The input string
 * @param string $encoding The character encoding
 * @return string|null The lowercase string or null if input was null
 */
function _toLowerCase(?string $string): ?string
{
    return $string ? (new UnicodeString($string))->lower()->toString() : $string;
}

/**
 * Read the first matching key without materializing the remaining iterator.
 *
 * @param mixed $iterator The potential iterator or IteratorAggregate.
 * @param string|int $key The key to retrieve.
 * @return mixed The value, or null for a missing key or non-Traversable input.
 */
function _getIteratorKey(mixed $iterator, $key): mixed
{
    // JsonMachine Items implements IteratorAggregate, not Iterator.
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
        // appVersion is optional in legacy API payloads. A missing JSON pointer
        // is reported during iteration and must remain a missing value.
        return null;
    }

    return null;
}

/**
 * Safely counts the elements of an iterator or Traversable object.
 *
 * @param mixed $iterator The potential iterator or Traversable object.
 * @return int Returns the count of elements. Returns 0 if the input is not Traversable.
 */
function _getIteratorCount(mixed $iterator): int
{
    if ($iterator instanceof Traversable) {
        return iterCount($iterator);
    }
    return 0;
}

function _sanitizeOutput($string): string
{
    return \App\Utilities\OutputEscapeUtility::html($string);
}

/**
 * Escape a request value for HTML output (body or quoted attribute) without
 * encoding entities _sanitizeInput() already produced. Not for inline handlers
 * or <script>. See OutputEscapeUtility::requestValue().
 */
function _escapeRequestValue($value): string
{
    return \App\Utilities\OutputEscapeUtility::requestValue($value);
}

/**
 * Stored text as plain text, for an API answer, an export cell or any other
 * place that is not an HTML page. Reverses the &lt; &gt; &amp; that
 * _sanitizeInput() stored. Never print the result into HTML. See
 * OutputEscapeUtility::plainText().
 */
function _plainText(mixed $value): mixed
{
    return \App\Utilities\OutputEscapeUtility::plainText($value);
}

/**
 * Build a title="..." attribute for a tooltipster tooltip, from a list of lines.
 *
 * The request grids initialise tooltipster with contentAsHTML, so it re-renders
 * the title attribute as HTML *after* the browser has already decoded that
 * attribute once. A single escape is consumed by the decode, which would leave a
 * stored value such as <img src=x onerror=...> to be parsed as markup and run.
 * Each line is therefore escaped twice, so it survives the decode still escaped
 * and renders as literal text; only the <br> joining the lines stays markup.
 *
 * Pass raw values and plain-context labels (`_translate("Patient DoB")`). Do not
 * pre-escape with _sanitizeOutput()/_htmlTranslate(), and do not pass the 'js'
 * context (`_translate($label, true)`) -- that mangles apostrophes into '.
 *
 * Empty and whitespace-only lines are dropped; an empty result means the caller
 * should render the element without a tooltip at all.
 *
 * @param array<int, string|null> $lines One tooltip line per entry, unescaped.
 * @return string ' title="..."' including a leading space, or '' if no lines.
 */
function _tooltipAttribute(array $lines): string
{
    $lines = array_filter(
        array_map(static fn($line): string => trim((string) $line), $lines),
        static fn(string $line): bool => $line !== ''
    );

    if ($lines === []) {
        return '';
    }

    $escaped = array_map(
        static fn(string $line): string => _sanitizeOutput(_sanitizeOutput($line)),
        $lines
    );

    return ' title="' . implode('<br>', $escaped) . '"';
}

/**
 * Build the Batch and Manifest codes, each with an icon, for a request grid's Sample ID cell.
 *
 * The labels show at a glance whether a sample is in a batch or on a manifest.
 * The codes go into the cell, not into a tooltip, so this escapes them once.
 *
 * @return string HTML to append to the cell, or '' when the sample has neither.
 */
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

/**
 * Build the "Batch / Manifest" select for a request grid's filter panel.
 *
 * The options are All, Not in a batch and Not on a manifest. The page posts
 * the choice as `groupingFilter`. ListingFilterClauseBuilder::groupingClauses()
 * turns that value into SQL.
 */
function _sampleGroupingFilterSelect(string $id = 'groupingFilter'): string
{
    $options = [
        '' => _htmlTranslate('All'),
        App\Utilities\ListingFilterClauseBuilder::NOT_BATCHED => _htmlTranslate('Not in a batch'),
        App\Utilities\ListingFilterClauseBuilder::NOT_MANIFESTED => _htmlTranslate('Not on a manifest'),
    ];

    $html = '<select class="form-control" id="' . _sanitizeOutput($id) . '" name="' . _sanitizeOutput($id) . '"'
        . ' style="width:220px;">';
    foreach ($options as $value => $label) {
        $html .= '<option value="' . _sanitizeOutput($value) . '">' . $label . '</option>';
    }
    return $html . '</select>';
}

/**
 * Build a title="..." attribute holding a compact HTML table, for tooltipster.
 *
 * Same double-escaping contract as _tooltipAttribute(): each cell is escaped
 * twice so it survives the browser's attribute decode still escaped, and
 * tooltipster's contentAsHTML render shows it as literal text.
 *
 * The table markup deliberately carries no attributes of its own. Any attribute
 * would need quotes, and a double quote inside title="..." terminates the
 * attribute early. Style it from CSS instead, via `.tooltipster-content table`.
 *
 * @param array<int, string> $headers Column headings, unescaped.
 * @param array<int, array<int, string|null>> $rows One array of cells per row, unescaped.
 * @return string ' title="..."' including a leading space, or '' if there are no rows.
 */
function _tooltipTableAttribute(array $headers, array $rows): string
{
    if ($rows === []) {
        return '';
    }

    $cell = static fn($value): string => _sanitizeOutput(_sanitizeOutput(trim((string) $value)));

    $html = '<table><thead><tr>';
    foreach ($headers as $header) {
        $html .= '<th>' . $cell($header) . '</th>';
    }
    $html .= '</tr></thead><tbody>';

    foreach ($rows as $cells) {
        $html .= '<tr>';
        foreach ($cells as $value) {
            $html .= '<td>' . $cell($value) . '</td>';
        }
        $html .= '</tr>';
    }

    return ' title="' . $html . '</tbody></table>"';
}

/**
 * Escape a value for safe output inside a JavaScript context (inside a
 * <script> block or an inline handler). Returns a complete, quoted JS literal
 * via json_encode, so do NOT wrap the output in additional quotes.
 *
 * The JSON_HEX_* flags make the output safe inside <script> (no </script>
 * breakout) and inside single- or double-quoted HTML attributes.
 *
 * Example:  $('#field').val(<?= _jsEscape($_GET['daterange'] ?? '') ?>);
 */
function _jsEscape($value): string
{
    return \App\Utilities\OutputEscapeUtility::js($value);
}

/**
 * Escape a value for the inside of a JS string the page already opened, without
 * adding quotes:  alert("<?= _jsStringEscape($message) ?>");
 * Use _jsEscape() where the value is the whole literal. See OutputEscapeUtility::jsString().
 */
function _jsStringEscape($value): string
{
    return \App\Utilities\OutputEscapeUtility::jsString($value);
}

/**
 * Escape a value as a JS literal inside an inline handler: onclick="fn(<?= _jsAttributeEscape($v) ?>)".
 * Adds its own quotes. See OutputEscapeUtility::jsInAttribute().
 */
function _jsAttributeEscape($value): string
{
    return \App\Utilities\OutputEscapeUtility::jsInAttribute($value);
}

/**
 * Returns a public asset URL with a cache-busting version query based on the
 * file's modification time, so browsers refetch assets after an update.
 * Falls back to the plain path if the file cannot be found.
 */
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

/**
 * The DataTables Buttons HTML5 script, with csv-cell.js inline right after it,
 * or nothing when csv-cell.js cannot be read. See
 * SpreadsheetUtility::buttonsWithCsvGuard(). check-spreadsheet-cells refuses
 * buttons.html5 named anywhere but here.
 */
function _buttonsHtml5Scripts(): string
{
    return \App\Utilities\SpreadsheetUtility::buttonsWithCsvGuard(
        _asset('/assets/js/buttons.html5.min.js'),
        WEB_ROOT . '/assets/js/csv-cell.js'
    );
}

function _getFromFileCache(string $key, callable $computeValueCallback, ?array $tags = [], int $expiration = 3600)
{
    /** @var FileCacheUtility $fileCache */
    $fileCache = ContainerRegistry::get(FileCacheUtility::class);
    return $fileCache->get($key, $computeValueCallback, $tags, $expiration);
}


function _invalidateFileCacheByTags($tags): void
{
    /** @var FileCacheUtility $fileCache */
    $fileCache = ContainerRegistry::get(FileCacheUtility::class);
    $tags = is_array($tags) ? $tags : [$tags];
    $fileCache->invalidateTags($tags);
}

function _selectedIf(?string $saved, string ...$values): string
{
    $saved = trim(html_entity_decode((string) $saved, ENT_QUOTES));
    return in_array($saved, $values, true) ? " selected='selected'" : '';
}
/**
 * Memoizes the result of a callable function
 * 
 * Shorthand for MemoUtility::remember(). Caches the result of the callable
 * based on its arguments and returns the cached value on subsequent calls
 * with the same arguments.
 *
 * @param callable $callback The function to memoize
 * @param int $ttl Time to live in seconds (default: 3600 = 1 hour)
 * @return mixed The result of the callable (cached or fresh)
 */
function _memoize(callable $callback, int $ttl = 3600): mixed
{
    return MemoUtility::remember($callback, $ttl);
}

function _logdump($data, $useVardump = true): void
{
    MiscUtility::dumpToErrorLog($data, $useVardump);
}

/**
 * Render an autocomplete-backed manifest code filter input (and its init JS).
 *
 * Both arguments are optional. `$module` scopes suggestions to a test type
 * (e.g. 'vl', 'eid', 'covid19') and `$manifestType` to a manifest_type
 * (e.g. 'collection', 'referral'). Pass null/empty to leave unfiltered.
 *
 * The input id/name defaults to `manifestCode` so server-side handlers can
 * read `$_POST['manifestCode']` consistently.
 */
function _manifestFilter(
    string $inputId = 'manifestCode',
    ?string $module = null,
    ?string $manifestType = null,
    ?string $placeholder = null
): string {
    $placeholder ??= _translate('Enter Manifest Code');
    $idAttr = htmlspecialchars($inputId, ENT_QUOTES, 'UTF-8');
    $phAttr = htmlspecialchars($placeholder, ENT_QUOTES, 'UTF-8');
    $jsId = json_encode($inputId);
    $jsModule = json_encode((string) $module);
    $jsManifestType = json_encode((string) $manifestType);

    return <<<HTML
<input type="text" id="{$idAttr}" name="{$idAttr}" class="form-control autocomplete"
    placeholder="{$phAttr}" style="background:#fff;" autocomplete="off" />
<script>
$(function () {
    $("#" + {$jsId}).autocomplete({
        minLength: 0,
        source: function (request, response) {
            $.ajax({
                url: "/manifests/get-manifest-code.php",
                type: 'post',
                dataType: "json",
                data: {
                    search: request.term,
                    module: {$jsModule},
                    manifestType: {$jsManifestType}
                },
                success: function (data) { response(data); }
            });
        }
    });
});
</script>
HTML;
}
