<?php

namespace App\Services;

use Generator;
use RuntimeException;
use Exception;
use App\Utilities\MiscUtility;
use App\Utilities\LoggerUtility;
use App\Utilities\SpreadsheetUtility;

class AuditTrailService
{
    private static ?string $compressionType = null;

    /**
     * Detect available compression type
     */
    private static function detectCompressionType(): string
    {
        if (self::$compressionType !== null) {
            return self::$compressionType;
        }

        // Check for zstd
        exec('which zstd 2>/dev/null', $output, $returnVar);
        if ($returnVar === 0) {
            self::$compressionType = 'zstd';
            return 'zstd';
        }

        // Check for pigz
        exec('which pigz 2>/dev/null', $output, $returnVar);
        if ($returnVar === 0) {
            self::$compressionType = 'pigz';
            return 'pigz';
        }

        // Fallback to gzip
        self::$compressionType = 'gzip';
        return 'gzip';
    }

    /**
     * Read CSV lines from compressed file using generator
     */
    private static function readCsvLines(string $compressedFile): Generator
    {
        if (!file_exists($compressedFile)) {
            return;
        }

        // Chosen by what the file IS, not by what happens to be installed.
        //
        // detectCompressionType() reports the best compressor available on this
        // machine, which is the right answer when writing and the wrong one when
        // reading: the extension a file got depended on what was installed the
        // day it was written, so a directory holds both .zst and .gz, and a lab
        // that gained zstd since then would have fed its older .gz files to
        // `zstd -d`. Dispatching on the extension reads each file with the tool
        // that actually wrote it.
        $arg = escapeshellarg($compressedFile);

        if (str_ends_with($compressedFile, '.zst')) {
            $command = "zstd -d -c {$arg} 2>/dev/null";
        } elseif (self::detectCompressionType() === 'pigz') {
            $command = "pigz -d -c {$arg} 2>/dev/null";
        } else {
            $command = "gzip -d -c {$arg} 2>/dev/null";
        }

        $handle = popen($command, 'r');
        if ($handle === false) {
            return;
        }

        while (($line = fgets($handle)) !== false) {
            yield str_getcsv($line);
        }

        pclose($handle);
    }

    /**
     * Find the audit trail file for a given sample
     */
    private static function findAuditFile(string $testType, string $uniqueId): ?string
    {
        $archivePath = VAR_PATH . "/audit-trail/{$testType}";

        if (!is_dir($archivePath)) {
            return null;
        }

        // Try different extensions in priority order
        $extensions = ['.csv.zst', '.csv.gz'];

        foreach ($extensions as $ext) {
            $filePath = "{$archivePath}/{$uniqueId}{$ext}";
            if (file_exists($filePath)) {
                return $filePath;
            }
        }

        // Not loose, so it may have settled into a month bundle. A loose file
        // always wins: after a bundled sample is reopened its bundle member is
        // the stale copy until the next bundling pass overwrites it.
        return self::extractFromBundle($testType, $uniqueId);
    }

    /**
     * Materialise a bundled sample as a temporary file.
     *
     * The readers below all take a path and shell out to a decompressor, so a
     * member lifted out of a bundle is written to a temp file rather than
     * threading in-memory contents through every one of them. The member keeps
     * its own .csv.zst or .csv.gz name so the extension dispatch above still
     * picks the right tool.
     *
     * Registered for deletion at shutdown: the caller reads lazily through a
     * generator, so the file has to outlive this function.
     */
    public static function extractFromBundle(string $testType, string $uniqueId): ?string
    {
        $member = AuditBundleService::readSample($testType, $uniqueId);
        if ($member === null) {
            return null;
        }

        $tmpDir = VAR_TEMP_PATH . '/audit-bundle';
        MiscUtility::makeDirectory($tmpDir);

        $tmp = $tmpDir . '/' . bin2hex(random_bytes(8)) . '-' . $member['name'];
        if (file_put_contents($tmp, $member['contents']) === false) {
            throw new RuntimeException("Could not write $tmp");
        }

        register_shutdown_function(static function () use ($tmp): void {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        });

        return $tmp;
    }

    /**
     * Get audit trail history for a sample
     *
     * @param array $sampleData Sample data containing unique_id
     * @param string $testType Test type (vl, eid, covid19, etc.)
     * @param array $options Optional filters and sorting
     * @return array Array of audit records
     */
    public static function getAuditHistory(array $sampleData, string $testType, array $options = []): array
    {
        try {
            $uniqueId = $sampleData['unique_id'] ?? null;

            if (empty($uniqueId)) {
                LoggerUtility::logError("Missing unique_id in sample data", ['testType' => $testType]);
                return [];
            }

            // Find the audit file
            $auditFile = self::findAuditFile($testType, $uniqueId);

            if ($auditFile === null) {
                // No audit trail exists for this sample
                return [];
            }

            $auditHistory = [];
            $headers = [];
            $lineNumber = 0;

            foreach (self::readCsvLines($auditFile) as $row) {
                $lineNumber++;

                // First line is headers
                if ($lineNumber === 1) {
                    $headers = $row;
                    continue;
                }

                // Convert CSV row to associative array
                $record = [];
                foreach ($headers as $index => $header) {
                    $value = $row[$index] ?? 'null';
                    // Decode JSON-encoded values
                    $record[$header] = $value === 'null' ? null : json_decode((string) $value, true);
                }

                // Apply filters if specified
                if (isset($options['action']) && $record['action'] !== $options['action']) {
                    continue;
                }

                if (
                    isset($options['from_date'])
                    && strtotime($record['dt_datetime'] ?? '') < strtotime((string) $options['from_date'])
                ) {
                    continue;
                }

                if (
                    isset($options['to_date'])
                    && strtotime($record['dt_datetime'] ?? '') > strtotime((string) $options['to_date'])
                ) {
                    continue;
                }

                $auditHistory[] = $record;
            }

            // Sort by revision (default: descending - newest first)
            $sortOrder = $options['sort_order'] ?? 'desc';
            usort($auditHistory, function ($a, $b) use ($sortOrder): int {
                $comparison = ($a['revision'] ?? 0) <=> ($b['revision'] ?? 0);
                return $sortOrder === 'desc' ? -$comparison : $comparison;
            });

            return $auditHistory;
        } catch (Exception $e) {
            LoggerUtility::logError("Error reading audit trail", [
                'testType' => $testType,
                'uniqueId' => $uniqueId ?? 'unknown',
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            return [];
        }
    }

    /**
     * Get specific revision from audit trail
     */
    public static function getRevision(array $sampleData, string $testType, int $revision): ?array
    {
        $history = self::getAuditHistory($sampleData, $testType);

        foreach ($history as $record) {
            if (($record['revision'] ?? 0) === $revision) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Get latest revision from audit trail
     */
    public static function getLatestRevision(array $sampleData, string $testType): ?array
    {
        $history = self::getAuditHistory($sampleData, $testType, ['sort_order' => 'desc']);

        return $history === [] ? null : $history[0];
    }

    /**
     * Compare two revisions and return the differences
     */
    public static function compareRevisions(array $revision1, array $revision2, array $fieldsToCompare = []): array
    {
        $differences = [];

        // If no specific fields specified, compare all fields
        if ($fieldsToCompare === []) {
            $fieldsToCompare = array_unique(array_merge(
                array_keys($revision1),
                array_keys($revision2)
            ));
        }

        foreach ($fieldsToCompare as $field) {
            // Skip audit metadata fields
            if (in_array($field, ['action', 'revision', 'dt_datetime'])) {
                continue;
            }

            $value1 = $revision1[$field] ?? null;
            $value2 = $revision2[$field] ?? null;

            // Handle array/object comparisons
            if (is_array($value1) || is_array($value2)) {
                if (json_encode($value1) !== json_encode($value2)) {
                    $differences[$field] = [
                        'old' => $value1,
                        'new' => $value2
                    ];
                }
            } elseif ($value1 !== $value2) {
                $differences[$field] = [
                    'old' => $value1,
                    'new' => $value2
                ];
            }
        }

        return $differences;
    }

    /**
     * Get changes between consecutive revisions
     */
    public static function getChangeLog(array $sampleData, string $testType): array
    {
        $history = self::getAuditHistory($sampleData, $testType, ['sort_order' => 'asc']);

        if (count($history) < 2) {
            return [];
        }

        $changeLog = [];
        $counter = count($history);

        for ($i = 1; $i < $counter; $i++) {
            $previous = $history[$i - 1];
            $current = $history[$i];

            $differences = self::compareRevisions($previous, $current);

            if ($differences !== []) {
                $changeLog[] = [
                    'from_revision' => $previous['revision'],
                    'to_revision' => $current['revision'],
                    'action' => $current['action'],
                    'datetime' => $current['dt_datetime'],
                    'changes' => $differences
                ];
            }
        }

        return $changeLog;
    }

    /**
     * Get audit statistics for a sample
     */
    public static function getAuditStats(array $sampleData, string $testType): array
    {
        $history = self::getAuditHistory($sampleData, $testType);

        if ($history === []) {
            return [
                'total_revisions' => 0,
                'first_created' => null,
                'last_modified' => null,
                'actions' => [],
                'insert_count' => 0,
                'update_count' => 0,
                'delete_count' => 0
            ];
        }

        $actions = array_count_values(array_column($history, 'action'));

        // Sort history by datetime for chronological stats
        usort($history, fn($a, $b): int => strtotime($a['dt_datetime'] ?? '') <=> strtotime($b['dt_datetime'] ?? ''));

        return [
            'total_revisions' => count($history),
            'first_created' => $history[0]['dt_datetime'] ?? null,
            'last_modified' => end($history)['dt_datetime'] ?? null,
            'actions' => $actions,
            'insert_count' => $actions['insert'] ?? 0,
            'update_count' => $actions['update'] ?? 0,
            'delete_count' => $actions['delete'] ?? 0
        ];
    }

    /**
     * Export audit history to CSV
     */
    public static function exportToCSV(array $sampleData, string $testType, array $columns = []): string
    {
        $history = self::getAuditHistory($sampleData, $testType);

        if ($history === []) {
            return '';
        }

        // Use specified columns or all columns from first record
        if ($columns === []) {
            $columns = array_keys($history[0]);
        }

        $output = fopen('php://temp', 'r+');

        // Write headers
        SpreadsheetUtility::putCsv($output, $columns);

        // Write data rows
        foreach ($history as $record) {
            $row = [];
            foreach ($columns as $column) {
                $value = $record[$column] ?? '';
                // Convert arrays/objects to JSON for CSV export
                if (is_array($value) || is_object($value)) {
                    $value = json_encode($value);
                }
                $row[] = $value;
            }
            SpreadsheetUtility::putCsv($output, $row);
        }

        rewind($output);
        $csv = stream_get_contents($output);
        fclose($output);

        return $csv;
    }
}
