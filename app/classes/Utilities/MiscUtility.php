<?php

namespace App\Utilities;

use App\Exceptions\RedirectException;
use DirectoryIterator;
use RuntimeException;
use Throwable;
use Normalizer;
use Sqids\Sqids;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use App\Exceptions\SystemException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use function strlen;

final class MiscUtility
{

    /**
     * The value as a row id (a whole number from 1 to 2147483647, the largest
     * INT), or null when it is not one. Leading zeros are allowed: "007" is 7.
     * Anything else, such as "", "0", "-3", " 5", "12abc" or an array, is null.
     */
    public static function rowIdOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 && $value <= 2147483647 ? $value : null;
        }
        if (!is_string($value) || preg_match('/^0*([1-9][0-9]{0,9})$/D', $value, $m) !== 1) {
            return null;
        }
        $id = (int) $m[1];

        return $id <= 2147483647 ? $id : null;
    }

    public static function sanitizeFilename($filename, $regex = '/[^a-zA-Z0-9\-]/', $replace = ''): string
    {
        return preg_replace($regex, (string) $replace, (string) $filename);
    }

    public static function sqid($data): string
    {
        $data = is_array($data) ? $data : [$data];
        $sqids = new Sqids('', 10);
        return $sqids->encode($data);
    }

    public static function desqid(string $data, bool $returnArray = false)
    {
        if ($data === '' || $data === '0' || $data === '' || !is_string($data)) {
            return $returnArray ? [] : null;
        }

        $sqids = new Sqids();
        $ids = $sqids->decode($data);
        return $returnArray === false && count($ids) == 1 ? $ids[0] : $ids;
    }

    /**
     * The IDs of a list of choices, each one once. Dualbox posts them as one JSON field.
     * A page that was open before an update still posts them as Sqids or as an array.
     *
     * A save replaces the old choices with these. So a damaged list is refused, and never
     * read as an empty one.
     *
     * @return list<int>
     * @throws SystemException when the value is not a list of IDs
     */
    public static function postedIds(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $ids = $value;
        if (is_string($value)) {
            $isJson = str_starts_with(trim($value), '[');
            $ids = $isJson ? json_decode($value, true) : self::desqid($value, returnArray: true);
            // A Sqids text that lost its end can still read as other IDs.
            if (!$isJson && !in_array($value, [(new Sqids())->encode($ids), self::sqid($ids)], true)) {
                $ids = null;
            }
        }
        $read = [];
        foreach (is_array($ids) ? $ids : [null] as $id) {
            $id = is_int($id) || is_string($id) ? filter_var($id, FILTER_VALIDATE_INT) : false;
            if ($id === false || $id < 1) {
                throw new SystemException(_translate('The list of choices is damaged. Open the page again and save.'), 400);
            }
            $read[$id] = $id;
        }
        return array_values($read);
    }

    /**
     * The texts of a list of choices. Dualbox posts them as one JSON field. A page that was
     * open before an update still posts them as an array.
     *
     * @return list<string>
     * @throws SystemException when the value is not a list of texts
     */
    public static function postedTexts(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        $texts = $value;
        if (is_string($value)) {
            $texts = str_starts_with(trim($value), '[') ? json_decode($value, true) : null;
        }
        if (!is_array($texts) || !array_all($texts, static fn(mixed $text): bool => is_string($text))) {
            throw new SystemException(_translate('The list of choices is damaged. Open the page again and save.'), 400);
        }
        return array_values(array_unique($texts));
    }

    public static function generateRandomString(int $length = 32): string
    {
        try {
            $bytes = random_bytes($length);
            $result = '';

            // Create a character set of alphanumeric characters
            $charSet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
            $charSetLength = strlen($charSet);

            // Convert random bytes to characters from our character set
            for ($i = 0; $i < $length; $i++) {
                $result .= $charSet[ord($bytes[$i]) % $charSetLength];
            }

            return $result;
        } catch (Throwable $e) {
            throw new SystemException('Failed to generate random string: ' . $e->getMessage());
        }
    }

    public static function generateRandomNumber(int $length = 8): string
    {
        $result = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= random_int(0, 9);
        }
        return $result;
    }

    public static function randomHexColor(): string
    {
        $hexColorPart = fn(): string => str_pad(dechex(random_int(0, 255)), 2, '0', STR_PAD_LEFT);

        return strtoupper($hexColorPart() . $hexColorPart() . $hexColorPart());
    }

    public static function makeDirectory($path, int $mode = 0755, $recursive = true): bool
    {
        $filesystem = new Filesystem();

        if ($filesystem->exists($path)) {
            return true; // Directory already exists
        }

        try {
            $filesystem->mkdir($path, $mode); // Handles recursive creation automatically
            return true;
        } catch (Throwable) {
            return false; // Directory creation failed
        }
    }

    /**
     * As root, give a file to the account that owns the folder, the web server's.
     * lchown never follows a link put in the file's place.
     */
    public static function giveToOwnerOf(string $folder, string $file): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @stat($folder);
        if ($owner !== false) {
            @lchown($file, $owner['uid']);
            @lchgrp($file, $owner['gid']);
        }
    }

    /**
     * Remove control characters from CLI-bound strings to prevent terminal escapes.
     */
    public static function sanitizeCliString(mixed $value, bool $preserveLineBreaks = true): string
    {
        if (is_bool($value)) {
            $string = $value ? '1' : '0';
        } elseif (is_scalar($value) || $value === null) {
            $string = (string) $value;
        } else {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $string = $encoded === false ? '' : $encoded;
        }

        $string = (string) self::toUtf8($string, trim: false, stripInvisible: true);

        $pattern = $preserveLineBreaks
            ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u'
            : '/[\x00-\x1F\x7F]/u';

        $sanitized = preg_replace($pattern, '', $string);
        return $sanitized ?? '';
    }

    /**
     * Echo sanitized CLI text, optionally appending a newline.
     */
    public static function safeCliEcho(mixed $message, bool $appendNewline = true, bool $preserveLineBreaks = true): void
    {
        $safe = self::sanitizeCliString($message, $preserveLineBreaks);
        if ($appendNewline) {
            echo $safe . PHP_EOL;
        } else {
            echo $safe;
        }
    }

    public static function detectCSVDelimiter(string $csvLine): string
    {
        $delimiters = [',', ';', "\t", '|'];
        $counts = [];

        foreach ($delimiters as $delimiter) {
            $counts[$delimiter] = substr_count($csvLine, $delimiter);
        }

        arsort($counts);
        return array_key_first($counts);
    }

    public static function removeDirectory($dirname): bool
    {
        $filesystem = new Filesystem();

        if (!$filesystem->exists($dirname)) {
            return false; // Directory doesn't exist, so nothing to remove
        }

        try {
            // This handles both files and directories recursively
            $filesystem->remove($dirname);
            return true; // Removal was successful
        } catch (Throwable) {
            return false; // Removal failed
        }
    }

    /**
     * Delete one or more files.
     *
     * @param string|array<int,string> $filePath Single path or list of paths
     * @return bool True only if every provided file was deleted successfully
     */
    public static function deleteFile(string|array $filePath): bool
    {
        $filesystem = new Filesystem();
        $paths = is_array($filePath) ? array_values($filePath) : [$filePath];

        $allDeleted = true;

        foreach ($paths as $path) {
            if (!$filesystem->exists($path) || !is_file($path)) {
                $allDeleted = false;
                continue;
            }

            try {
                $filesystem->remove($path);
            } catch (Throwable) {
                $allDeleted = false;
            }
        }

        return $allDeleted;
    }


    //dump the contents of a variable to the error log in a readable format
    public static function dumpToErrorLog($object = null, $useVarDump = true): void
    {
        // Get caller information - fetch 3 frames to show 2 layers
        $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3);

        // First caller (immediate caller)
        $caller = $backtrace[0];
        $callerFile = basename($caller['file'] ?? 'unknown');
        $callerLine = $caller['line'] ?? 'unknown';

        $callerInfo = "[{$callerFile}:{$callerLine}]";

        ob_start();
        if ($useVarDump) {
            var_dump($object);
            $output = ob_get_clean();
            // Remove newline characters
            $output = str_replace("\n", "", $output);
        } else {
            print_r($object);
            $output = ob_get_clean();
        }

        // Additional context with caller info
        $context = "[{" . DateUtility::getCurrentDateTime() . "}]{$callerInfo}:::DUMP:::";

        LoggerUtility::logDebug($context . $output);
    }
    /**
     * Checks if the array contains any null or empty string values.
     *
     * @param array $array The array to check.
     * @return bool Returns true if any value is null or an empty string, false otherwise.
     */
    public static function hasEmpty(array $array): bool
    {
        foreach ($array as $value) {
            if ($value === null || trim((string) $value) === "") {
                return true;
            }
        }
        return false;
    }

    public static function fileExists(string|iterable $filePath): bool
    {
        $filesystem = new Filesystem();

        // The exists() method checks if the file exists (whether it's a file or directory)
        return $filesystem->exists($filePath) && is_file($filePath) && is_readable($filePath);
    }

    /**
     * Deletes a file that is not an image. Returns true when one was deleted.
     * A missing file is left alone. Checked without the validation cache, which
     * a one-off check would only fill.
     */
    public static function deleteIfNotAnImage(string $filePath): bool
    {
        if (!is_file($filePath) || self::isImageValid($filePath, cacheDays: 0)) {
            return false;
        }
        return self::deleteFile($filePath);
    }

    /**
     * Check if a file is a valid, non-corrupted image with caching support.
     *
     * @param string $filePath Path to the image file
     * @param array $allowedMimeTypes Array of allowed MIME types
     * @param int $minWidth Minimum valid width in pixels
     * @param int $minHeight Minimum valid height in pixels
     * @param int $maxFileSize Maximum file size in bytes
     * @param int $cacheDays Number of days to cache validation results (0 to disable cache)
     * @param string $cacheDir Directory to store cache files
     * @return bool True if the image is valid, false otherwise
     */
    public static function isImageValid(
        string $filePath,
        array $allowedMimeTypes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/svg+xml'],
        int $minWidth = 1,
        int $minHeight = 1,
        int $maxFileSize = 0,
        int $cacheDays = 7,
        string $cacheDir = CACHE_PATH . '/image_validation_cache'
    ): bool {
        // Skip cache if cacheDays is 0
        if ($cacheDays <= 0) {
            return self::validateImageWithoutCache($filePath, $allowedMimeTypes, $minWidth, $minHeight, $maxFileSize);
        }

        // Check if file exists and is readable
        if (!self::fileExists($filePath)) {
            return false;
        }

        // Create cache directory if it doesn't exist
        if (!self::makeDirectory($cacheDir)) {
            // If we can't create the cache directory, fall back to non-cached validation
            return self::validateImageWithoutCache($filePath, $allowedMimeTypes, $minWidth, $minHeight, $maxFileSize);
        }

        // Generate a unique cache key based on file path and modification time
        $fileModTime = filemtime($filePath);
        $fileSize = filesize($filePath);
        $cacheKey = md5($filePath . $fileModTime . $fileSize . implode(',', $allowedMimeTypes) .
            $minWidth . $minHeight . $maxFileSize);
        $cacheFile = "$cacheDir/$cacheKey.cache";

        // Check if valid cache entry exists
        if (file_exists($cacheFile)) {
            $cacheAge = time() - filemtime($cacheFile);
            $cacheExpiryTime = $cacheDays * 86400; // Convert days to seconds

            if ($cacheAge < $cacheExpiryTime) {
                // Cache is still valid, return cached result
                return (bool) file_get_contents($cacheFile);
            }
        }

        // Cache doesn't exist or is expired, perform validation
        $isValid = self::validateImageWithoutCache($filePath, $allowedMimeTypes, $minWidth, $minHeight, $maxFileSize);

        // Store result in cache
        file_put_contents($cacheFile, $isValid ? '1' : '0');

        return $isValid;
    }

    /**
     * Internal helper method to validate an image without caching.
     *
     * @param string $filePath Path to the image file
     * @param array $allowedMimeTypes Array of allowed MIME types
     * @param int $minWidth Minimum valid width in pixels
     * @param int $minHeight Minimum valid height in pixels
     * @param int $maxFileSize Maximum file size in bytes
     * @return bool True if the image is valid, false otherwise
     */
    private static function validateImageWithoutCache(
        string $filePath,
        array $allowedMimeTypes,
        int $minWidth,
        int $minHeight,
        int $maxFileSize
    ): bool {
        // Check if file exists and is readable
        if (!self::fileExists($filePath)) {
            return false;
        }

        // Check file size if specified
        if ($maxFileSize > 0 && filesize($filePath) > $maxFileSize) {
            return false;
        }

        // Validate MIME type
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return false;
        }

        $mimeType = finfo_file($finfo, $filePath);

        if (!in_array($mimeType, $allowedMimeTypes)) {
            return false;
        }

        // Special handling for SVG files
        if ($mimeType === 'image/svg+xml') {
            // Try to parse the SVG to check if it's valid
            $svgContent = @file_get_contents($filePath);
            if ($svgContent === false) {
                return false;
            }

            // LIBXML_NONET disables network access during parsing, hardening
            // against XXE/SSRF via external entities in a malicious SVG.
            return @simplexml_load_string($svgContent, SimpleXMLElement::class, LIBXML_NONET) !== false;
        }

        // For raster images, use getimagesize() to validate the image data
        $imageInfo = @getimagesize($filePath);

        // Check if the image data is valid and meets dimension requirements
        if (
            $imageInfo === false ||
            !isset($imageInfo[0]) ||
            !isset($imageInfo[1]) ||
            $imageInfo[0] < $minWidth ||
            $imageInfo[1] < $minHeight
        ) {
            return false;
        }

        // Additional check for JPEG files - try to create a valid image resource
        if ($mimeType === 'image/jpeg') {
            $image = @imagecreatefromjpeg($filePath);
            if ($image === false) {
                return false;
            }
            unset($image);
        }

        // Additional check for PNG files
        if ($mimeType === 'image/png') {
            $image = @imagecreatefrompng($filePath);
            if ($image === false) {
                return false;
            }
            unset($image);
        }

        // Additional check for GIF files
        if ($mimeType === 'image/gif') {
            $image = @imagecreatefromgif($filePath);
            if ($image === false) {
                return false;
            }
            unset($image);
        }

        // Additional check for WebP files if supported
        if ($mimeType === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $image = @imagecreatefromwebp($filePath);
            if ($image === false) {
                return false;
            }
            unset($image);
        }

        return true;
    }

    /**
     * Clears the image validation cache
     *
     * @param int $maxAge Maximum age of cache files to keep in seconds (0 to clear all)
     * @param string $cacheDir Directory where cache files are stored
     * @return int Number of cache files removed
     */
    public static function clearImageValidationCache(
        int $maxAge = 0,
        string $cacheDir = CACHE_PATH . '/image_validation_cache'
    ): int {
        if (!is_dir($cacheDir)) {
            return 0;
        }

        $count = 0;
        $now = time();

        foreach (new DirectoryIterator($cacheDir) as $fileInfo) {
            if ($fileInfo->isDot() || !$fileInfo->isFile() || !str_ends_with($fileInfo->getFilename(), '.cache')) {
                continue;
            }

            // If maxAge is 0, delete all cache files, otherwise check file age
            if (($maxAge <= 0 || $now - $fileInfo->getMTime() > $maxAge) && self::deleteFile($fileInfo->getPathname())) {
                $count++;
            }
        }

        return $count;
    }
    public static function getMimeType($file, $allowedMimeTypes): false|string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return false;
        }

        $mime = finfo_file($finfo, $file);

        return in_array($mime, $allowedMimeTypes) ? $mime : false;
    }

    public static function generateCsv($headings, $data, $filename, $delimiter = ',', $enclosure = '"')
    {
        $handle = fopen($filename, 'w'); // Open file for writing

        // Write the UTF-8 BOM
        fwrite($handle, "\xEF\xBB\xBF");

        // The headings first
        if (!empty($headings)) {
            SpreadsheetUtility::putCsv($handle, $headings, $delimiter, $enclosure);
        }
        // Then the data
        if (!empty($data)) {
            foreach ($data as $line) {
                SpreadsheetUtility::putCsv($handle, $line, $delimiter, $enclosure);
            }
        }

        //Clear Memory
        unset($data);
        fclose($handle);
        return $filename;
    }

    /**
     * Generate CSV file by streaming data directly to disk
     * Memory-efficient for large datasets
     * 
     * @param array $headings Column headers
     * @param iterable $dataGenerator Generator or iterator that yields rows
     * @param string $filename Full path to output file
     * @param string $delimiter CSV delimiter (default: ',')
     * @param string $enclosure CSV enclosure (default: '"')
     * @param callable|null $rowTransformer Optional callback to transform each row before writing
     * @return string The filename
     */
    public static function generateCsvStream(
        array $headings,
        iterable $dataGenerator,
        string $filename,
        string $delimiter = ',',
        string $enclosure = '"',
        ?callable $rowTransformer = null
    ): string {
        $handle = fopen($filename, 'w');

        if ($handle === false) {
            throw new RuntimeException("Unable to open file: $filename");
        }

        // Write UTF-8 BOM
        fwrite($handle, "\xEF\xBB\xBF");

        // Write headings
        if ($headings !== []) {
            SpreadsheetUtility::putCsv($handle, $headings, $delimiter, $enclosure);
        }

        // Stream data rows
        $rowCount = 0;
        foreach ($dataGenerator as $data) {
            // Transform row if callback provided
            $row = $rowTransformer ? $rowTransformer($data, $rowCount) : $data;

            SpreadsheetUtility::putCsv($handle, $row, $delimiter, $enclosure);
            $rowCount++;

            // Periodic garbage collection for very large datasets
            if ($rowCount % 1000 === 0) {
                gc_collect_cycles();
            }
        }

        fclose($handle);

        return $filename;
    }

    /**
     * For a column that holds "yes" or "no". API clients also send true and false,
     * and a varchar(3) column kept the first three letters of those as text.
     */
    public static function yesOrNo(mixed $value): string
    {
        return in_array($value, [true, 1], true)
            || (is_string($value) && in_array(strtolower(trim($value)), ['yes', 'true', 'tru', '1'], true))
            ? 'yes' : 'no';
    }

    public static function getGenderFromString(?string $gender): string
    {
        return match (strtolower((string) $gender)) {
            'male', 'm' => _translate('Male'),
            'female', 'f' => _translate('Female'),
            default => _translate('Unreported')
        };
    }
    public static function excludeKeys(array $fullArray, array $unwantedKeys): array
    {
        return array_diff_key($fullArray, array_flip($unwantedKeys));
    }

    // Updates entries in targetArray with values from sourceArray where keys exist in targetArray
    public static function updateMatchingKeysOnly(?array $targetArray, ?array $sourceArray): ?array
    {

        if ($targetArray === null || $targetArray === [] || ($sourceArray === null || $sourceArray === [])) {
            return $targetArray;
        }
        return array_merge($targetArray, array_intersect_key($sourceArray, $targetArray));
    }


    // Helper function to convert file size string to bytes
    public static function convertToBytes(string $sizeString): int
    {
        return match (substr($sizeString, -1)) {
            'M', 'm' => (int) $sizeString * 1048576,
            'K', 'k' => (int) $sizeString * 1024,
            'G', 'g' => (int) $sizeString * 1073741824,
            default => (int) $sizeString,
        };
    }

    public static function getMimeTypeStrings(array $extensions): array
    {
        $mimeTypesMap = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pdf' => 'application/pdf',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'ppt' => 'application/vnd.ms-powerpoint',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'mp3' => 'audio/mpeg',
            'mp4' => 'video/mp4',
            'avi' => 'video/x-msvideo',
            'zip' => 'application/zip',
            'rar' => 'application/x-rar-compressed',
            'html' => 'text/html',
            'xml' => 'application/xml',
            'json' => 'application/json'
        ];

        $mappedMimeTypes = [];
        foreach ($extensions as $ext) {
            $ext = strtolower((string) $ext);
            $mappedMimeTypes[$ext] = $mimeTypesMap[$ext] ?? $ext;
        }
        return $mappedMimeTypes;
    }

    public static function arrayToGenerator(array $array)
    {
        foreach ($array as $item) {
            yield $item;
        }
    }

    public static function removeMatchingElements(array $array, array $removeArray): array
    {
        return array_values(array_diff($array, $removeArray));
    }

    public static function arrayEmptyStringsToNull(?array $array, bool $convertEmptyJson = false): array
    {
        if (!$array) {
            return $array;
        }

        foreach ($array as &$value) {
            if (is_array($value)) {
                $value = $value === [] ? null : self::arrayEmptyStringsToNull($value, $convertEmptyJson);
            } elseif ($value === '' || ($convertEmptyJson && in_array($value, ['{}', '[]'], true))) {
                $value = null;
            }
        }
        return $array;
    }


    // Generate a UUIDv4 with an optional extra string
    public static function generateUUID($attachExtraString = true): string
    {
        $uuid = Uuid::v4()->toRfc4122();
        if ($attachExtraString) {
            $uuid .= '-' . self::generateRandomString(6);
        }
        return $uuid;
    }


    /**
     * Generate a UUIDv5 based on a name and optional namespace.
     *
     * @param string $name The input string for UUID generation
     * @param string|null $namespace The namespace UUID (or null to use NAMESPACE_OID)
     * @return string The generated UUIDv5 as an RFC 4122 string
     */
    public static function generateUUIDv5(string $name, ?string $namespace = Uuid::NAMESPACE_OID): string
    {
        $namespaceUuid = is_string($namespace) ? Uuid::fromString($namespace) : $namespace;
        return Uuid::v5($namespaceUuid, $name)->toRfc4122();
    }


    // Generate a ULID
    public static function generateULID($attachExtraString = true): string
    {
        $ulid = (new Ulid())->toRfc4122();
        if ($attachExtraString) {
            $ulid .= '-' . self::generateRandomString(6);
        }
        return $ulid;
    }

    public static function generatePrefixedULID(string $prefix = '', int $length = 16): string
    {
        $ulid = self::generateULID(attachExtraString: false); // Full 26-char ULID

        // Truncate the ULID only if total length allows
        $prefix = strtoupper((string) preg_replace('/[^A-Z0-9]/', '', $prefix));
        $remaining = max(0, $length - strlen($prefix));
        return $prefix . substr($ulid, 0, $remaining);
    }

    public static function getFileExtension($filename): string
    {
        if (empty($filename)) {
            return '';
        }

        // pathinfo() already discards any directory part, so the extension can
        // never hold a path separator. Allowlist to alphanumerics as well, so a
        // crafted upload/client filename can't smuggle odd characters into a
        // server-built file path (defense in depth for every upload/import
        // call site; legitimate extensions are alphanumeric).
        $extension = pathinfo((string) $filename, PATHINFO_EXTENSION);
        return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $extension) ?? '');
    }


    public static function isFileType(string $filePath, string $expectedMimeType): bool
    {
        // Check if the file exists
        if (!file_exists($filePath)) {
            return false;
        }

        // Get the MIME type of the file
        $actualMimeType = mime_content_type($filePath);

        // Compare the actual MIME type with the expected MIME type
        return $actualMimeType === $expectedMimeType;
    }

    public static function progressBar($current, $total = null, $size = 30): void
    {
        static $startTime;

        // Initialize the timer on the first call
        if (!isset($startTime)) {
            $startTime = time();
        }

        // Calculate elapsed time
        $elapsed = time() - $startTime;

        if ($total !== null) {
            // Calculate progress percentage
            $progress = ($current / $total);
            $barLength = (int) floor($progress * $size);

            // Generate the progress bar
            $progressBar = str_repeat('=', $barLength) . str_repeat(' ', $size - $barLength);

            // Output the progress bar
            printf("\r[%s] %3d%% Complete (%d/%d) - %d sec elapsed", $progressBar, $progress * 100, $current, $total, $elapsed);
        } else {
            // Output the progress without percentage
            printf("\rProcessed %d items - %d sec elapsed", $current, $elapsed);
        }

        // Flush output for real-time updates
        fflush(STDOUT);

        // Print a newline and reset the timer when done
        if ($total !== null && $current === $total) {
            echo PHP_EOL;
            $startTime = null; // Reset timer for reuse
        }
    }

    public static function removeDuplicates($input)
    {
        // Check if the input is a string
        if (is_string($input)) {
            // Split the string into an array
            $inputArray = explode(',', $input);
        } elseif (is_array($input)) {
            // Use the input array directly
            $inputArray = $input;
        } else {
            // Invalid input type
            return $input;
        }

        // Remove duplicate values
        $uniqueArray = array_unique($inputArray);

        // Optionally, remove any empty values
        $uniqueArray = array_filter($uniqueArray);

        // Return the same type as the input
        if (is_string($input)) {
            // Convert the array back to a comma-separated string
            return implode(',', $uniqueArray);
        } else {
            // Return the unique array
            return $uniqueArray;
        }
    }

    public static function getMacAddress(): ?string
    {
        $commands = (strncasecmp(PHP_OS, 'WIN', 3) == 0)
            ? ['getmac']
            : ['ifconfig -a', 'ip addr show'];

        foreach ($commands as $command) {
            $output = [];
            @exec($command, $output);

            foreach ($output as $line) {
                if (preg_match('/([0-9A-F]{2}[:-]){5}([0-9A-F]{2})/i', $line, $matches)) {
                    return $matches[0]; // Return the MAC address as soon as it's found
                }
            }
        }

        return null; // Return null if no MAC address was found
    }


    public static function getLockFile(string $file): string
    {
        if (!str_starts_with($file, TEMP_PATH)) {
            $fileName = ltrim($file, DIRECTORY_SEPARATOR);

            // Normalize to use only single hyphens
            $fileName = preg_replace('/[\/\\\\]+/', '-', $fileName); // Convert slashes to hyphen
            $fileName = preg_replace('/-+/', '-', (string) $fileName); // Collapse multiple hyphens
            $fileName = strtolower(trim((string) $fileName, '-')); // Remove leading/trailing hyphens

            $file = rtrim(TEMP_PATH, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $fileName . '.lock';
        }

        return $file;
    }


    public static function touchLockFile(string $file): void
    {
        touch(self::getLockFile($file));
    }

    public static function deleteLockFile(string $file): void
    {
        $lockFile = self::getLockFile($file);
        if (file_exists($lockFile)) {
            self::deleteFile($lockFile);
        }
    }

    public static function isLockFileExpired(string $file, int $maxAgeInSeconds = 900): bool
    {
        $lockFile = self::getLockFile($file);
        if (!file_exists($lockFile)) {
            return true;
        }

        return (time() - filemtime($lockFile)) > $maxAgeInSeconds;
    }

    public static function setupSignalHandler(string $file): void
    {
        if (!function_exists('pcntl_signal')) {
            return;
        }

        // Make sure ticks is declared globally
        if (!ini_get('zend.enable_gc')) {
            echo "Note: Garbage collection should be enabled for better signal handling" . PHP_EOL;
        }

        pcntl_signal(SIGINT, function () use ($file): never {
            echo PHP_EOL . "Interrupted. Cleaning up lock file..." . PHP_EOL;
            self::deleteLockFile($file);
            exit(130);
        });

        pcntl_signal(SIGTERM, function () use ($file): never {
            echo PHP_EOL . "Terminated. Cleaning up lock file..." . PHP_EOL;
            self::deleteLockFile($file);
            exit(143);
        });

        // Add SIGQUIT handler too
        pcntl_signal(SIGQUIT, function () use ($file): never {
            echo PHP_EOL . "Quit signal received. Cleaning up lock file..." . PHP_EOL;
            self::deleteLockFile($file);
            exit(131);
        });
    }

    /**
     * Self-fork a long-running CLI script into a detached background process so
     * the caller (e.g. an upgrade flow / `composer post-update` sequence) is
     * not blocked while the script runs.
     *
     * Call this at the top of the script, right after `require_once bootstrap`:
     *
     *     MiscUtility::forkToBackground(__FILE__, 'cleanup');
     *
     * On the first invocation (parent), this:
     *   1. Skips if another instance is already running (lock file).
     *   2. Claims the lock BEFORE forking so a racing parent invocation sees it.
     *   3. shell_execs `php <scriptFile> --child` with output redirected to
     *      `var/logs/<name>-<timestamp>.log`, detached via nohup + & so the
     *      shell returns immediately.
     *   4. Prints a one-line "started in background" message and exits 0.
     *
     * The detached child re-enters the script with `--child` in argv, this
     * function returns to the caller, and the caller proceeds with the actual
     * work. Output goes to the log file. The child is expected to refresh and
     * release the same lock (see setupSignalHandler() / deleteLockFile()).
     *
     * Manual sync debug invocation: pass `--child` yourself to skip the fork
     * and run inline (output to the terminal).
     *
     * The scheduler passes `--foreground`: the run takes the same lock, skips
     * if another run holds it, and then runs in place, so its exit code is the
     * run's own. A forked run's would always be the parent's 0. The lock is
     * released when the run exits, unless another run has taken it since. A
     * long run keeps it with touchLockFile().
     */
    public static function forkToBackground(string $scriptFile, string $logName): void
    {
        if (PHP_SAPI !== 'cli') {
            return;
        }
        // Already the detached child — caller continues with the real work.
        if (in_array('--child', $_SERVER['argv'] ?? [], true)) {
            return;
        }

        $lockFile = self::getLockFile($scriptFile);
        if (!self::isLockFileExpired($lockFile)) {
            echo "{$logName} is already running in background — skipping.\n";
            exit(0);
        }

        if (in_array('--foreground', $_SERVER['argv'] ?? [], true)) {
            // The lock names this run, so a run that took it over after it went
            // stale is not left without one when this run ends.
            $owner = getmypid() . '-' . bin2hex(random_bytes(8));
            file_put_contents($lockFile, $owner, LOCK_EX);
            register_shutdown_function(static function () use ($lockFile, $owner): void {
                if (@file_get_contents($lockFile) === $owner) {
                    self::deleteLockFile($lockFile);
                }
            });
            return;
        }
        // Claim the lock BEFORE forking so a near-simultaneous second parent
        // invocation sees it and exits cleanly. The child refreshes the same
        // lock as it runs. Written, not touched: a foreground run whose lock
        // this takes over then sees it is no longer its own.
        file_put_contents($lockFile, getmypid() . '-' . bin2hex(random_bytes(8)), LOCK_EX);

        $logDir = defined('VAR_PATH') ? VAR_PATH . '/logs' : sys_get_temp_dir();
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logFile = $logDir . '/' . $logName . '-' . date('Ymd-His') . '.log';

        // Forward the parent's argv to the child so positional args (e.g.
        // `php housekeeping.php 30` where 30 is retention days) survive the fork.
        // --child is APPENDED — original positions stay intact for the
        // script's $argv[N] lookups; in_array() finds --child wherever it is.
        $origArgs    = array_slice($_SERVER['argv'] ?? [], 1);
        $forwardArgs = [...$origArgs, '--child'];
        $argString   = implode(' ', array_map('escapeshellarg', $forwardArgs));

        // nohup + redirect + & detaches the child from the controlling TTY so
        // PHP's shell_exec returns immediately rather than waiting on the job.
        $cmd = sprintf(
            'nohup %s %s %s >> %s 2>&1 &',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($scriptFile),
            $argString,
            escapeshellarg($logFile)
        );
        @shell_exec($cmd);

        echo "{$logName} started in background.\n";
        echo "  Log: {$logFile}\n";
        exit(0);
    }

    /**
     * Checks if the given string is base64 encoded.
     *
     * @param string $data The string to check.
     * @return bool Returns true if $data is base64 encoded, false otherwise.
     */
    public static function isBase64(string $data): bool
    {
        // Ensure the length is a multiple of 4 by adding necessary padding
        $paddedData = str_pad($data, strlen($data) % 4 === 0 ? strlen($data) : strlen($data) + 4 - (strlen($data) % 4), '=');

        $decodedData = base64_decode($paddedData, true);

        // Check if decoding was successful and if re-encoding matches (ignoring padding)
        return $decodedData !== false && base64_encode($decodedData) === $paddedData;
    }

    /**
     * Safely constructs a file path by combining predefined and user-supplied components.
     * Recursively creates the folder structure if it doesn't exist.
     *
     * @param string $baseDirectory The predefined base directory.
     * @param array $pathComponents An array of path components, where some may be user-supplied.
     * @return string|bool Returns the constructed, sanitized path if valid, or false if the path is invalid.
     */
    public static function buildSafePath($baseDirectory, array $pathComponents)
    {
        if (!is_dir($baseDirectory) && !self::makeDirectory($baseDirectory)) {
            return false; // Failed to create the directory
        }

        // Normalize the base directory
        $baseDirectory = realpath($baseDirectory);

        // Clean and sanitize each component of the path
        $cleanComponents = [];
        foreach ($pathComponents as $component) {
            // Remove dangerous characters from user-supplied components
            $cleanComponent = preg_replace('/[^a-zA-Z0-9-_]/', '', (string) $component);
            $cleanComponents[] = $cleanComponent;
        }

        // Join the base directory with the cleaned components to create the full path
        $fullPath = $baseDirectory . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $cleanComponents);

        // Check if the directory exists, if not, create it recursively
        if (!is_dir($fullPath) && !self::makeDirectory($fullPath)) {
            return false; // Failed to create the directory
        }

        return realpath($fullPath); // Clean and validated path
    }

    /**
     * Cleans up the input file name, removing any unsafe characters and returning the base file name with its extension.
     *
     * @param string $filePath The input file name or full path.
     * @return string The cleaned base file name with its extension.
     */
    public static function cleanFileName($filePath)
    {
        // Extract the base file name (removes the path if provided)
        $baseFileName = basename($filePath);

        // Separate the file name from its extension
        $extension = strtolower(pathinfo($baseFileName, PATHINFO_EXTENSION));
        $fileNameWithoutExtension = pathinfo($baseFileName, PATHINFO_FILENAME);

        // Clean the file name, keeping only alphanumeric characters, dashes, and underscores
        $cleanFileName = preg_replace('/[^a-zA-Z0-9-_]/', '', $fileNameWithoutExtension);

        // Reconstruct the file name with its extension
        return $cleanFileName . ($extension !== '' && $extension !== '0' ? '.' . $extension : '');
    }


    // Functions for metadata management
    /**
     * @return array<string, mixed> Empty when the file is absent or unreadable JSON.
     */
    public static function loadMetadata($metadataPath): array
    {
        if (file_exists($metadataPath)) {
            $decoded = json_decode((string) file_get_contents($metadataPath), true);
            // A file truncated mid-write (a power cut during saveMetadata) decodes
            // to null. Treat it as no metadata rather than handing callers a null
            // they would have to guard at every read.
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    public static function saveMetadata($metadataPath, $newData): void
    {
        self::makeDirectory(dirname((string) $metadataPath));
        $existingData = self::loadMetadata($metadataPath);
        $mergedData = array_merge($existingData, $newData ?? []);
        file_put_contents($metadataPath, json_encode($mergedData, JSON_PRETTY_PRINT));
    }

    public static function readCSVFile($filename)
    {
        if (($handle = fopen($filename, 'r')) !== false) {
            $headers = fgetcsv($handle); // Read the header row
            while (($row = fgetcsv($handle)) !== false) {
                yield array_combine($headers, $row);
            }
            fclose($handle);
        }
    }

    /**
     * Send the browser somewhere else and stop.
     *
     * Under CLI this throws instead. Nothing in production reaches it there -- every
     * CLI entry point requires only bootstrap, vendor and config, and no task, cron
     * or run-once script calls this -- and it could not work if it did: header() is a
     * no-op under CLI, so the call amounted to a silent exit(0). Throwing lets a test
     * drive one of the procedural helpers to completion and see where it meant to
     * send the user, which is half of what those files decide.
     */
    public static function redirect(string $url): void
    {
        if (PHP_SAPI === 'cli') {
            throw new RedirectException($url);
        }

        if (str_contains(strtolower($url), 'location:')) {
            header($url);
        } else {
            header("Location: $url");
        }
        exit;
    }


    /**
     * Recursively convert input to valid UTF-8 and remove invisible characters.
     *
     * @param array|string|null $input
     * @return array|string|null
     */
    /**
     * Recursively convert input to valid UTF-8 and (optionally) remove invisible characters.
     *
     * @param array|string|object|int|float|bool|null $input
     * @param bool $trim                Trim leading/trailing whitespace for strings
     * @param bool $stripInvisible      Remove zero-width, NBSP, and control chars (except \t\r\n)
     */
    public static function toUtf8(
        array|string|object|int|float|bool|null $input,
        bool $trim = false,
        bool $stripInvisible = true
    ): array|string|object|int|float|bool|null {
        if (is_array($input)) {
            foreach ($input as $k => $v) {
                $input[$k] = self::toUtf8($v, $trim, $stripInvisible);
            }
            return $input;
        }

        if (is_object($input)) {
            foreach (get_object_vars($input) as $prop => $val) {
                $input->{$prop} = self::toUtf8($val, $trim, $stripInvisible);
            }
            return $input;
        }

        if (!is_string($input)) {
            return $input;
        }

        $s = $trim ? trim($input) : $input;

        if (function_exists('mb_check_encoding') && !mb_check_encoding($s, 'UTF-8')) {
            $order = function_exists('mb_detect_order') ? (mb_detect_order() ?: ['UTF-8', 'Windows-1252', 'ISO-8859-1', 'UTF-16']) : ['UTF-8', 'Windows-1252', 'ISO-8859-1', 'UTF-16'];
            $enc = function_exists('mb_detect_encoding') ? mb_detect_encoding($s, $order, true) : false;
            if ($enc === false) {
                foreach (['UTF-16', 'Windows-1252', 'ISO-8859-1', 'UTF-8'] as $fallback) {
                    if (mb_check_encoding($s, $fallback)) {
                        $enc = $fallback;
                        break;
                    }
                }
                $enc = $enc ?: 'UTF-8';
            }
            $s = mb_convert_encoding($s, 'UTF-8', $enc);
        }

        // Strip raw UTF-8 BOM bytes
        if (str_starts_with($s, "\xEF\xBB\xBF")) {
            $s = substr($s, 3);
        }

        // Normalize Unicode NFC if intl is available
        if (class_exists('Normalizer')) {
            $norm = Normalizer::normalize($s, Normalizer::FORM_C);
            if ($norm !== false) {
                $s = $norm;
            }
        }

        if ($stripInvisible) {
            // Remove zero-width & NBSP
            $clean = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00A0}]/u', '', $s);
            if ($clean !== null) {
                $s = $clean;
            }

            // Remove other control chars except TAB/CR/LF
            $cleanCtl = preg_replace('/[^\P{C}\t\r\n]/u', '', $s);
            if ($cleanCtl !== null) {
                $s = $cleanCtl;
            }
        }

        return $s;
    }




    public static function cleanString($string): null|array|string
    {
        if ($string === null || $string === '') {
            return null;
        }

        if (class_exists('Normalizer')) {
            $string = Normalizer::normalize($string, Normalizer::FORM_C);
        }

        // Remove common invisible Unicode characters
        $string = preg_replace('/[\x{00A0}\x{200B}\x{FEFF}\x{202F}\x{2060}\x{00AD}]/u', '', (string) $string);

        // Remove ASCII control characters, but not tab, newline or carriage
        // return. Those three are ordinary text, and stripping them silently
        // flattened every multi-line value that passed through _sanitizeInput()
        // — which is every request body the app parses.
        //
        // It surfaced on the remote command plane: a LIS reported the tail of an
        // upgrade, the runner having produced proper lines, and the STS stored
        // several hundred lines of output as one unbroken paragraph with the
        // failure somewhere inside it. Nothing was lost in transit; it was
        // removed on arrival.
        $string = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $string);

        // Trim Unicode whitespace and control characters from both ends
        $string = preg_replace('/^[\p{Z}\p{C}]+/u', '', (string) $string);
        return $string === null ? null : preg_replace('/[\p{Z}\p{C}]+$/u', '', $string);
    }

    public static function getFullImagePath(string $imageName, string $basePath): ?string
    {
        if ($imageName === '' || $imageName === '0') {
            return null;
        }

        // Normalize slashes for comparison
        $normalizedImageName = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $imageName);
        $normalizedBasePath = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $basePath), DIRECTORY_SEPARATOR);

        if (str_starts_with($normalizedImageName, $normalizedBasePath)) {
            return $normalizedImageName;
        }

        return $normalizedBasePath . DIRECTORY_SEPARATOR . $imageName;
    }

    public static function isArrayEqual(array $a, array $b, array $excludeKeys = []): bool
    {
        foreach ($excludeKeys as $key) {
            unset($a[$key], $b[$key]);
        }

        // Determine which array has fewer keys — treat it as reference
        if (count($a) <= count($b)) {
            $reference = $a;
            $other = $b;
        } else {
            $reference = $b;
            $other = $a;
        }

        // Every key of the reference must be in the other with an identical value.
        // Compared key by key rather than with === on the arrays, which also
        // requires the same key order: a record built in the sender's column order
        // then read as changed against the same record read back from the table.
        foreach ($reference as $key => $value) {
            if (!array_key_exists($key, $other) || $other[$key] !== $value) {
                return false;
            }
        }
        return true;
    }


    /**
     * Short, phone-friendly error reference, e.g. ERR-7K3Q-X9M2.
     * Crockford base32 (no I, L, O, U) so it survives being read aloud; the
     * time lives in the log line and the error page, not in the ID.
     */
    public static function generateErrorId(string $prefix = 'ERR'): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $bytes = random_bytes(8);
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[ord($bytes[$i]) & 31];
        }
        return $prefix . '-' . substr($code, 0, 4) . '-' . substr($code, 4);
    }

    /** Lazily-created global console output */
    public static function console(): ConsoleOutput
    {
        static $out = null;
        if (!$out) {
            $out = new ConsoleOutput();
        }
        return $out;
    }

    /**
     * The verbosity flags a standalone script reads itself: only a Symfony Application
     * applies -v on its own, so ConsoleOutput built by hand ignores it.
     */
    public const VERBOSITY_FLAGS = [
        '-v' => OutputInterface::VERBOSITY_VERBOSE,
        '--verbose' => OutputInterface::VERBOSITY_VERBOSE,
        '-vv' => OutputInterface::VERBOSITY_VERY_VERBOSE,
        '-vvv' => OutputInterface::VERBOSITY_DEBUG,
    ];

    /** @param list<string> $argv */
    public static function verbosityFromArgv(array $argv): int
    {
        $level = OutputInterface::VERBOSITY_NORMAL;
        foreach ($argv as $arg) {
            $level = max($level, self::VERBOSITY_FLAGS[$arg] ?? $level);
        }
        return $level;
    }

    /** Lazily-created SymfonyStyle wrapper around the global console output (CLI only). */
    public static function consoleStyle(): SymfonyStyle
    {
        static $io = null;
        if (!$io) {
            $io = new SymfonyStyle(new ArgvInput(), self::console());
        }
        return $io;
    }

    /** Render a green "[OK] …" success block to the console (CLI only). */
    public static function consoleSuccess(string $message): void
    {
        self::consoleStyle()->success($message);
    }

    /** Render a red "[ERROR] …" error block to the console (CLI only). */
    public static function consoleError(string $message): void
    {
        self::consoleStyle()->error($message);
    }

    /**
     * Render a yellow "[WARNING] …" block to the console (CLI only).
     * Accepts a single line or an array of lines.
     *
     * @param string|string[] $message
     */
    public static function consoleWarn(string|array $message): void
    {
        self::consoleStyle()->warning($message);
    }

    /**
     * Start a reusable spinner/progress bar.
     * - If $maxSteps is null → indeterminate spinner
     * - If $maxSteps is int   → determinate progress
     */
    public static function spinnerStart(
        ?int $maxSteps = null,
        string $message = 'Working…',
        string $barChar = '█',
        string $emptyChar = '░',
        string $progressChar = '█',
        string $color = 'cyan'
    ): ProgressBar {
        $out = self::console();
        $bar = $maxSteps === null ? new ProgressBar($out) : new ProgressBar($out, $maxSteps);

        $bar->setFormat("%message%\n <fg={$color}>[%bar%]</> %percent:3s%%  %current%/%max%  %elapsed:6s%  %memory:6s%");
        $bar->setBarCharacter($barChar);
        $bar->setEmptyBarCharacter($emptyChar);
        $bar->setProgressCharacter($progressChar);

        if (method_exists($bar, 'setRedrawFrequency')) {
            $bar->setRedrawFrequency(1);
        }
        if (method_exists($bar, 'minSecondsBetweenRedraws')) {
            $bar->minSecondsBetweenRedraws(0.0);
            $bar->maxSecondsBetweenRedraws(0.25);
        }
        if (method_exists($bar, 'setOverwrite')) {
            $bar->setOverwrite(true);
        }

        $bar->setMessage($message);
        $bar->start();
        $bar->display();
        return $bar;
    }



    /** Update the message (table/column, etc.) without moving progress */
    public static function spinnerUpdate(ProgressBar $bar, string $table, ?string $column = null, ?int $idx = null, ?int $total = null): void
    {
        $t = strlen($table) > 40 ? substr($table, 0, 37) . '…' : $table;
        if ($column !== null) {
            $c = strlen($column) > 36 ? substr($column, 0, 33) . '…' : $column;
            $suffix = ($idx !== null && $total !== null) ? " ($idx/$total)" : "";
            $bar->setMessage("Converting {$t}  →  {$c}{$suffix}");
        } else {
            $bar->setMessage("Converting {$t} …");
        }
        $bar->display(); // <-- force repaint now
    }


    /** Advance the bar by a number of steps (default 1) */
    public static function spinnerAdvance(ProgressBar $bar, int $steps = 1): void
    {
        $bar->advance($steps);
    }

    /**
     * Temporarily clear the bar, run a printer (echo/log), then restore the bar.
     * Use this for verbose lines so they don’t fight with the bar.
     */
    public static function spinnerPausePrint(ProgressBar $bar, callable $printer): void
    {
        $bar->clear();
        $printer();        // e.g., echo "message\n";
        $bar->display();   // restore bar to the console
    }

    /**
     * Run $work while keeping the bar's clock moving.
     *
     * The bar repaints only when PHP code runs, so a single long SQL statement froze
     * the elapsed time and the bar looked stuck. A blocked mysqlnd read retries its
     * own interrupted calls, so a signal handler would not run until the statement
     * ended either. Instead a forked child repaints the bar every $interval seconds
     * while the parent waits, and is stopped before $work returns or throws, so it
     * never writes over anything the parent prints next.
     *
     * The child shares the parent's database socket. It never touches it, and it
     * leaves by SIGKILL rather than exit(), so no destructor sends COM_QUIT on the
     * parent's connection. Without pcntl/posix (Windows, some builds) $work simply
     * runs as before.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public static function spinnerKeepAlive(?ProgressBar $bar, callable $work, float $interval = 0.5): mixed
    {
        if (!$bar instanceof ProgressBar) {
            return $work();
        }
        try {
            return self::whileRepainting(fn() => $bar->display(), $work, $interval);
        } finally {
            $bar->display();
        }
    }

    /**
     * Run $work while a forked child calls $repaint every $interval seconds.
     *
     * spinnerKeepAlive() is this for a ProgressBar; SyncConsole::during() is this for
     * the sync scripts' live line. $repaint runs in the child, on the child's copy of
     * whatever it draws, so it must only write to the terminal: anything it changes
     * stays in the child. The child is stopped and reaped before this returns or
     * rethrows. Without pcntl/posix $work runs alone.
     *
     * @template T
     * @param callable():void $repaint
     * @param callable():T $work
     * @return T
     */
    public static function whileRepainting(callable $repaint, callable $work, float $interval = 0.5): mixed
    {
        $pid = self::startRepainter($repaint, $interval);
        try {
            return $work();
        } finally {
            if ($pid !== null) {
                posix_kill($pid, SIGTERM);
                pcntl_waitpid($pid, $status);
            }
        }
    }

    /** Whether spinnerKeepAlive() can repaint here: every process function the repainter calls must exist. */
    public static function canKeepSpinnerAlive(): bool
    {
        if (PHP_SAPI !== 'cli') {
            return false;
        }
        $needed = [
            'pcntl_fork', 'pcntl_signal', 'pcntl_async_signals', 'pcntl_waitpid', 'pcntl_sigprocmask',
            'posix_kill', 'posix_getppid', 'getmypid', 'usleep',
        ];
        foreach ($needed as $fn) {
            if (!function_exists($fn)) {
                return false;
            }
        }
        return true;
    }

    /** Fork a child that calls $repaint until told to stop. Returns its pid, or null when it cannot. */
    private static function startRepainter(callable $repaint, float $interval): ?int
    {
        if (!self::canKeepSpinnerAlive()) {
            return null;
        }

        $parentPid = getmypid();
        // The child starts with the parent's signal handlers. A stop that comes
        // before it has set its own would run the parent's in it: remove the
        // script's lock file, and exit(). Both signals wait until it has.
        pcntl_sigprocmask(SIG_BLOCK, [SIGTERM, SIGINT], $signalsBefore);
        $pid = pcntl_fork();
        if ($pid !== 0) {
            pcntl_sigprocmask(SIG_SETMASK, $signalsBefore);
            return $pid === -1 ? null : $pid;
        }

        // Child from here on: repaint, then die without running any PHP shutdown.
        try {
            $stop = false;
            pcntl_async_signals(true);
            pcntl_signal(SIGTERM, function () use (&$stop): void {
                $stop = true;
            });
            // Ctrl+C reaches the whole process group; the parent handles it, the child just dies.
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_sigprocmask(SIG_SETMASK, $signalsBefore);
            $sleepMicros = (int) ($interval * 1_000_000);
            $sleepMicros = $sleepMicros < 100_000 ? 100_000 : $sleepMicros;
            // Stop on our own if the parent is gone, so an orphan never draws forever.
            while (!$stop && posix_getppid() === $parentPid) {
                usleep($sleepMicros);
                if ($stop) {
                    break;
                }
                $repaint();
            }
        } finally {
            posix_kill(getmypid(), SIGKILL);
        }
        return null; // unreachable
    }

    /** Finish the bar and print a trailing newline */
    public static function spinnerFinish(ProgressBar $bar): void
    {
        $bar->finish();
        self::console()->writeln(""); // newline after the bar
    }

    public static function startTimer(): float
    {
        return microtime(true);
    }
    public static function elapsedTime(float $startTimer): string
    {
        if ($startTimer <= 0) {
            return '0.00';
        }
        return number_format(microtime(true) - $startTimer, 2);
    }

    /**
     * Parse the result-change history stored in the various reason columns
     * (reason_for_test_result_changes / reason_for_result_changes / reason_for_changing /
     * tb_tests.reason_for_result_change).
     *
     * Returns a normalized, oldest-first list of entries:
     *   [['usr' => mixed, 'msg' => string, 'dtime' => string, ...], ...]
     *
     * Tolerates every historical shape so nothing is lost during/after the migration to the canonical
     * JSON array:
     *   - canonical JSON array of {usr, msg, dtime, previousResult?, ...} entries;
     *   - a single JSON object {user, dateOfChange, previousResult, previousResultStatus, reasonForChange}
     *     (the pre-audit EID/COVID/hepatitis/VL-request format) -> wrapped into one entry;
     *   - the legacy "userName##message##datetime" entries joined by the literal separator "vlsm".
     * The "usr" value may be a numeric user id (current) or a user name string (legacy); callers
     * should resolve it accordingly.
     */
    public static function parseResultChangeHistory(?string $raw): array
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            // A non-list (associative) decode is a single change object; wrap it as one entry.
            $entries = array_is_list($decoded) ? $decoded : [$decoded];
            $history = [];
            foreach ($entries as $entry) {
                if (is_array($entry)) {
                    $history[] = self::normalizeChangeEntry($entry);
                }
            }
            return $history;
        }

        // Legacy format: "userName##message##datetime" entries joined by "vlsm", newest first.
        // Reverse so the returned list is oldest-first like the JSON format.
        $history = [];
        foreach (array_reverse(explode('vlsm', $raw)) as $entry) {
            if (trim($entry) === '') {
                continue;
            }
            $parts = explode('##', $entry);
            if (count($parts) >= 2) {
                $history[] = [
                    'usr' => $parts[0],
                    'msg' => $parts[1],
                    'dtime' => $parts[2] ?? '',
                ];
            } else {
                // Plain reason text with no delimiters (e.g. a legacy raw eid/covid/cd4 value) --
                // preserve it as the message so nothing is lost during normalization.
                $history[] = ['usr' => '', 'msg' => trim($entry), 'dtime' => ''];
            }
        }
        return $history;
    }

    /**
     * Normalize a single decoded change entry (either {usr,msg,dtime,...} or the legacy
     * {user,dateOfChange,reasonForChange,...} object) into the canonical entry shape.
     */
    private static function normalizeChangeEntry(array $e): array
    {
        $entry = [
            'usr' => $e['usr'] ?? $e['user'] ?? null,
            'msg' => (string) ($e['msg'] ?? $e['reasonForChange'] ?? ''),
            'dtime' => (string) ($e['dtime'] ?? $e['dateOfChange'] ?? ''),
        ];
        foreach (['previousResult', 'previousResultStatus', 'previousRejection'] as $k) {
            if (array_key_exists($k, $e)) {
                $entry[$k] = $e[$k];
            }
        }
        return $entry;
    }

    /**
     * The one rule for "this result was modified": either the result value moved away from a
     * previously stored (non-empty) value, or the sample flipped between rejected and not rejected.
     *
     * Every module sets form_*.result_modified from this and logs its change history on the same
     * condition, so the "Result Modified" chip, the printed reports and the stored history can never
     * disagree about what counts as a change.
     *
     * @param array $previous ['result' => , 'is_sample_rejected' => ]
     * @param array $current  ['result' => , 'is_sample_rejected' => ]
     */
    public static function resultOrRejectionChanged(array $previous, array $current): bool
    {
        $prevResult = $previous['result'] ?? null;
        $newResult = $current['result'] ?? null;
        $resultChanged = $prevResult !== null
            && trim((string) $prevResult) !== ''
            && (string) $prevResult !== (string) $newResult;

        // Only a flip between rejected / not-rejected counts (avoids null<->"no" noise).
        $prevRejected = ((string) ($previous['is_sample_rejected'] ?? '')) === 'yes';
        $newRejected = ((string) ($current['is_sample_rejected'] ?? '')) === 'yes';

        return $resultChanged || $prevRejected !== $newRejected;
    }

    /**
     * Append a result/rejection change entry to the existing (any-format) reason history and return
     * the canonical JSON array string. Existing history is preserved (never overwritten).
     *
     * A new entry is appended only when the result OR the rejection state actually changed AND a
     * non-empty reason was provided. Returns null only when there is no history at all to store.
     *
     * @param array $previous ['result' => , 'result_status' => , 'is_sample_rejected' => ]
     * @param array $current  ['result' => , 'is_sample_rejected' => ]
     */
    public static function appendResultChangeReason(?string $existingRaw, $userId, ?string $reasonText, array $previous, array $current): ?string
    {
        $history = self::parseResultChangeHistory($existingRaw);

        $prevResult = $previous['result'] ?? null;
        $reasonText = trim((string) $reasonText);

        if (self::resultOrRejectionChanged($previous, $current) && $reasonText !== '') {
            $history[] = [
                'usr' => $userId,
                'dtime' => DateUtility::getCurrentDateTime(),
                'msg' => $reasonText,
                'previousResult' => $prevResult,
                'previousResultStatus' => $previous['result_status'] ?? null,
                'previousRejection' => $previous['is_sample_rejected'] ?? null,
            ];
        }

        return empty($history) ? null : json_encode($history);
    }

    /**
     * Keep only the history entries that record an actual result / rejection change.
     *
     * The reason column is not exclusively a result-change log: legacy "name##message##datetime"
     * rows, the free-text reasons older forms saved on any edit, and the per-test reason fields
     * (TB / custom tests) all land in the same column but say nothing about the result having
     * changed. Only appendResultChangeReason() writes the pre-change state alongside the reason,
     * and it does so only when the result or the rejection status actually moved -- so an entry
     * carrying any of those keys is proof of a change, and an entry without them is not.
     *
     * @return array oldest-first, canonical entry shape
     */
    public static function genuineResultChangeHistory(?string $raw): array
    {
        return array_values(array_filter(
            self::parseResultChangeHistory($raw),
            static fn(array $entry): bool => array_key_exists('previousResult', $entry)
                || array_key_exists('previousResultStatus', $entry)
                || array_key_exists('previousRejection', $entry)
        ));
    }

    /** True when the stored history proves the result (or the rejection status) was changed. */
    public static function hasGenuineResultChange(?string $raw): bool
    {
        return self::genuineResultChangeHistory($raw) !== [];
    }

    /**
     * Return the most recent recorded result/rejection change (canonical shape), or [] when the
     * history holds none. Entries that do not record a result change are skipped, so the caller
     * never reports an unrelated reason as the reason the result changed.
     */
    public static function latestResultChangeReason(?string $raw): array
    {
        $history = self::genuineResultChangeHistory($raw);
        return empty($history) ? [] : (array) end($history);
    }

    /**
     * Resolve a change entry's 'usr' to a display name.
     *
     * Current records store a user_id (a UUID), while the legacy
     * "userName##message##datetime" entries store the user name itself. The
     * lookup returns nothing for the legacy form, so fall back to the raw value
     * rather than showing a blank -- and never show a bare UUID.
     */
    public static function resultChangeUserName($usr, $usersService): string
    {
        $usr = trim((string) ($usr ?? ''));
        if ($usr === '') {
            return '';
        }
        return (string) ($usersService->getUserName($usr) ?: $usr);
    }

    /**
     * Build the tooltipster title="..." attribute holding the result change
     * history (newest first), for the "Result Modified" chip on the print pages.
     *
     * Each stored entry records what the result was *before* that edit, so the
     * "Changed To" column is read from the next entry down -- and the newest entry
     * is the one that produced $currentResult.
     *
     * Only entries that record an actual result / rejection change are listed
     * (see genuineResultChangeHistory), so an unrelated reason never shows up as
     * a result change and never breaks the Changed From -> Changed To walk-back.
     *
     * Returns '' when nothing in the history proves a change, which is also the
     * signal for the caller not to render the chip at all.
     *
     * @param string|null $raw           The stored history column, any supported format.
     * @param mixed       $usersService  Resolves user ids to names.
     * @param string|null $currentResult The result as it stands now.
     */
    public static function resultChangeHistoryTooltipAttribute(?string $raw, $usersService, ?string $currentResult): string
    {
        $history = array_reverse(self::genuineResultChangeHistory($raw));
        if (empty($history)) {
            return '';
        }

        // A rejection-only flip is recorded with an empty previousResult, so the
        // from/to columns would be blank for those records. Show them only when at
        // least one entry can actually fill them in.
        $showResultColumns = false;
        foreach ($history as $change) {
            if (($change['previousResult'] ?? '') !== '') {
                $showResultColumns = true;
                break;
            }
        }

        $rows = [];
        $changedTo = (string) ($currentResult ?? '');

        foreach ($history as $change) {
            $row = [
                !empty($change['dtime']) ? DateUtility::humanReadableDateFormat($change['dtime'], true) : '',
                self::resultChangeUserName($change['usr'] ?? null, $usersService),
            ];
            if ($showResultColumns) {
                $row[] = $change['previousResult'] ?? '';
                $row[] = $changedTo;
            }
            $row[] = $change['msg'] ?? '';
            $rows[] = $row;

            // Walking backwards in time: this entry's "before" is the previous
            // entry's "after".
            $changedTo = $change['previousResult'] ?? '';
        }

        $headers = [_translate("Changed On"), _translate("Changed By")];
        if ($showResultColumns) {
            $headers[] = _translate("Changed From");
            $headers[] = _translate("Changed To");
        }
        $headers[] = _translate("Reason");

        return _tooltipTableAttribute($headers, $rows);
    }

    /**
     * Build the read-only "Result Changes History" table (newest first) for the edit/result forms.
     * Returns '' when there is no history. $usersService resolves user ids to names.
     */
    public static function renderResultChangeHistoryHtml(?string $raw, $usersService): string
    {
        $history = self::parseResultChangeHistory($raw);
        if (empty($history)) {
            return '';
        }

        $html = '<h4>' . _htmlTranslate('Result Changes History') . '</h4>'
            . '<table style="width:100%;"><thead><tr style="border-bottom:2px solid #d3d3d3;">'
            . '<th style="width:20%;">' . _htmlTranslate('User') . '</th>'
            . '<th style="width:60%;">' . _htmlTranslate('Message') . '</th>'
            . '<th style="width:20%;text-align:center;">' . _htmlTranslate('Date') . '</th>'
            . '</tr></thead><tbody>';
        foreach (array_reverse($history) as $change) {
            $changedBy = self::resultChangeUserName($change['usr'] ?? null, $usersService);
            $parts = explode(' ', trim((string) ($change['dtime'] ?? '')));
            $changedOn = ($parts[0] ?? '') !== ''
                ? DateUtility::humanReadableDateFormat($parts[0]) . ' ' . ($parts[1] ?? '')
                : '';
            $html .= '<tr><td>' . htmlspecialchars($changedBy) . '</td>'
                . '<td>' . htmlspecialchars((string) ($change['msg'] ?? '')) . '</td>'
                . '<td style="text-align:center;">' . htmlspecialchars(trim($changedOn)) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

}
