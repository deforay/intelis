<?php

declare(strict_types=1);

namespace App\Services;

use Generator;
use Throwable;
use RuntimeException;
use App\Services\TestsService;
use App\Utilities\MiscUtility;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Utilities\ArchiveUtility;

/**
 * Archives audit_* tables to audit-trail/{testKey}/{unique_id}.csv.{zst|gz|zip}.
 *
 * - Always re-writes/normalizes the target file using preferred backend:
 *   zstd (.zst) → pigz/gzip (.gz) → zip (.zip), regardless of original format.
 * - Keeps header alignment with current DB columns (reheaders old rows if needed).
 * - De-duplicates by dt_datetime.
 * - Increments 'revision' (uses column by name; falls back to index 1 for legacy).
 * - Updates metadata/last_processed_date for bulk runs.
 *
 * Usage:
 *   $svc = new AuditArchiveUtility($db);
 *   $svc->run();                // bulk
 *   $svc->run('VL0622018');     // single sample
 */
final readonly class AuditArchiveService
{
    /**
     * Rows buffered before they are filed to disk.
     *
     * Matches the page fetchRecordBatches() reads with, so filing a page lines
     * up with a database round trip rather than cutting across one.
     */
    private const ARCHIVE_BATCH = 1000;

    /** The web server's account and group read and write a history file; nobody else does. */
    private const FILE_MODE = 0660;

    /** audit_log rows the drain reads per batch, in id order. */
    private const DRAIN_BATCH = 500;

    /**
     * The most audit_log rows the drain holds at once.
     *
     * Filing a sample reads, merges and rewrites its whole archive file, so the
     * drain takes every row of a sample at once and writes its file once. It
     * takes as many samples as fit here. The cap bounds memory: a row holds a
     * whole form row. One lab had 376 samples with 5,100 rows each.
     */
    private const DRAIN_ROWS = 5000;

    /**
     * No escape character: archives are written and read as RFC 4180.
     *
     * PHP's historical default escapes with a backslash, which loses data. A
     * field ending in one is written as "value\" — the backslash escapes the
     * closing quote, so on the way back the field swallows the delimiter and
     * everything after it on the line. An analyzer path such as C:\data\run.csv
     * in import_machine_file_name is enough to trigger it, and an audit trail
     * that cannot return what was written has failed at its one job.
     *
     * Disabling the escape is not a format change for existing archives. The
     * setting governs only how a backslash is treated, so for any content
     * without one both rules emit identical bytes and read back identical
     * values — verified over 20,000 generated cases carrying quotes, commas,
     * embedded newlines and unicode. Round-tripping under this rule is exact
     * for rows wider than one column, which every audit row is.
     */
    private const CSV_ESCAPE = '';

    /**
     * The rule archives were written under before the above.
     *
     * Only reached when a file does not parse cleanly as RFC 4180, which needs
     * a backslash to have been stored in the first place. See parseCsv().
     */
    private const LEGACY_CSV_ESCAPE = '\\';

    /** Account changes are audited too (AuditTriggerService::EXTRA_AUDITED_TABLES), filed by user id. */
    private const USERS_TABLE = 'user_details';
    private const USERS_FOLDER = 'users';

    /** A test type's per-test rows are filed in "{testKey}-test-rows/{sample unique_id}". */
    private const TEST_ROWS_SUFFIX = '-test-rows';

    private string $archiveRoot;
    private string $metadataPath;

    public function __construct(
        private DatabaseService $db
    ) {
        $this->archiveRoot  = VAR_PATH . '/audit-trail';
        $this->metadataPath = VAR_PATH . '/metadata/archive.mdata.json';
    }

    /**
     * Run archiving for all audit tables, or only for the given sample.
     *
     * @param string|null $sampleCode  If provided, archives only rows matching this sample code.
     * @param callable|null $progress  Optional progress callback(string $msg).
     * @param bool $useLock            Optional process lock to avoid concurrent runs.
     */
    public function run(?string $sampleCode = null, ?callable $progress = null, bool $useLock = false): void
    {
        $guard = AuditBundleService::writeGuard();
        if ($guard === null) {
            $this->log($progress, 'The audit trail is being restored; archiving waits until it finishes.');
            return;
        }
        $lockFile = null;

        try {
            if ($useLock) {
                $lockFile = MiscUtility::getLockFile(__FILE__ . '.audit-archive');
                if (!MiscUtility::isLockFileExpired($lockFile)) {
                    $this->log($progress, 'Another run is already active; exiting.');
                    return;
                }
                MiscUtility::touchLockFile($lockFile);
                MiscUtility::setupSignalHandler($lockFile);
            }

            MiscUtility::makeDirectory($this->archiveRoot);

            $metadata = $sampleCode === null || $sampleCode === '' || $sampleCode === '0' ? MiscUtility::loadMetadata($this->metadataPath) : [];

            // Build audit-table → testKey map using TestsService
            $tests = TestsService::getTestTypes();
            $auditToKey = [];
            foreach ($tests as $key => $meta) {
                $formTable = $meta['tableName'] ?? null;
                if (!$formTable) {
                    continue;
                }

                $auditTable = 'audit_' . $formTable;

                // keep the first key we see for this audit table (canonical),
                // so 'vl' wins over 'recency' if both point to form_vl
                if (!isset($auditToKey[$auditTable])) {
                    $auditToKey[$auditTable] = $key;
                }
            }


            foreach ($auditToKey as $auditTable => $testKey) {
                $this->archiveTable(
                    (string) $auditTable,
                    (string) $testKey,
                    $sampleCode,
                    $progress,
                    $metadata,
                    $lockFile,
                    $useLock
                );
            }

            $this->log($progress, 'Archiving process completed.');
        } catch (Throwable $e) {
            $this->log($progress, 'Archiving error: ' . $e->getMessage());
            /** @var DatabaseService|null $db */
            $db = $this->db ?? null;
            LoggerUtility::logError($e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'last_db_error' => $db?->getLastError(),
                'last_db_query' => $db?->getLastQuery(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        } finally {
            if ($useLock && $lockFile) {
                MiscUtility::deleteLockFile($lockFile);
            }
        }
    }

    /* ====================== Helpers ====================== */

    /**
     * Archive one legacy `audit_*` table, optionally narrowed to a single sample.
     *
     * The one implementation behind both entry points. run() and runForTables()
     * each used to carry their own copy of this loop, which is how they drifted:
     * the same bug had to be found twice.
     *
     * Rows are filed a sample at a time rather than one at a time. Archiving a
     * row means decompressing that sample's whole history, appending, and
     * recompressing it, so a per-row loop rewrote the file once per revision and
     * re-read everything it had just written — quadratic in a sample's revision
     * count, plus a bundle lookup in resolveExistingCompressed() for each pass.
     * The audit_log drain already groups by sample for this reason; this is the
     * legacy path catching up.
     *
     * Grouping is per page rather than per run. Rows are read in date order, so
     * a sample carrying more revisions than one page holds is filed once per
     * page its revisions fall in rather than once overall. Every one of those
     * passes is still correct -- de-duplication by dt_datetime sees to that --
     * and paginating by sample instead would need a cursor that is not a date,
     * which is more than a path being retired is worth.
     *
     * $metadata is the bulk-run cursor state, updated in place. Its keys are
     * audit table names, so there is no fixed shape to declare.
     */
    private function archiveTable(
        string $auditTable,
        string $testKey,
        ?string $sampleCode,
        ?callable $progress,
        array &$metadata,
        ?string $lockFile = null,
        bool $useLock = false
    ): void {
        // Post-cutover (after run-once/prune-legacy-audit-tables.php has dropped
        // the legacy table) this table simply won't exist. Skip silently so the
        // cron task keeps draining audit_log, and archiveSample() keeps working,
        // instead of throwing on the missing table.
        if (!$this->tableExists($auditTable)) {
            return;
        }

        $lastProcessedDate = $sampleCode ? null : ($metadata[$auditTable]['last_processed_date'] ?? null);

        // Folder is the test key, normalized to filesystem-friendly
        $folderName = preg_replace('/[^\w\-]+/', '-', $testKey);
        $targetDir  = $this->archiveRoot . DIRECTORY_SEPARATOR . $folderName;
        MiscUtility::makeDirectory($targetDir);

        $this->log($progress, "Archiving from {$auditTable} (test={$testKey})..");

        $currentHeaders = $this->getCurrentColumns($auditTable);

        // Robust indexes by name (fallbacks keep old assumption for legacy files)
        $idxRevision   = $this->idx($currentHeaders, 'revision') ?? 1;
        $idxDtDatetime = $this->idx($currentHeaders, 'dt_datetime') ?? 2;

        foreach ($this->fetchRecordBatches($auditTable, $lastProcessedDate, self::ARCHIVE_BATCH, $sampleCode) as $batch) {
            // Group the batch by sample, preserving the dt_datetime order the
            // query returned them in.
            $bySample = [];
            $batchMaxDt = null;
            foreach ($batch as $record) {
                if (!isset($record['unique_id'])) {
                    $this->log($progress, 'Skipping record without unique_id');
                    continue;
                }
                $bySample[(string) $record['unique_id']][] = $record;

                if (!empty($record['dt_datetime'])) {
                    $dt = (string) $record['dt_datetime'];
                    if ($batchMaxDt === null || $dt > $batchMaxDt) {
                        $batchMaxDt = $dt;
                    }
                }
            }

            foreach ($bySample as $uniqueId => $records) {
                if ($useLock && $lockFile !== null) {
                    MiscUtility::touchLockFile($lockFile);
                }
                $this->archiveSampleRows(
                    $targetDir,
                    (string) $uniqueId,
                    $records,
                    $currentHeaders,
                    $idxRevision,
                    $idxDtDatetime,
                    $progress
                );
            }

            // The cursor advances once the whole batch is on disk. A crash
            // mid-batch replays at most one batch on the next run, and the
            // dt_datetime de-dup makes that replay a no-op. Duplicates count
            // toward the cursor too, so a batch of nothing but rows already
            // archived still moves the run forward.
            if (!$sampleCode && $batchMaxDt !== null) {
                $this->updateLastProcessedDate($metadata, $auditTable, $batchMaxDt);
                MiscUtility::saveMetadata($this->metadataPath, $metadata);
            }
        }

        $this->log($progress, "Completed archiving for {$auditTable}.");
    }


    /**
     * File every buffered audit row for one sample, rewriting its archive once.
     *
     * Reads the sample's existing history a single time, appends the new rows in
     * the order they were read (fetchRecordBatches() orders by dt_datetime), and
     * writes the file once. De-duplication is by dt_datetime against both the
     * existing rows and the rows appended earlier in this same call, so a batch
     * carrying a repeat cannot slip one through.
     *
     * @param array<int, array<string, mixed>> $records
     * @param string[] $currentHeaders
     */
    private function archiveSampleRows(
        string $targetDir,
        string $uniqueId,
        array $records,
        array $currentHeaders,
        int $idxRevision,
        int $idxDtDatetime,
        ?callable $progress
    ): void {
        $fileLock = AuditBundleService::lockHistory(basename($targetDir), $uniqueId);
        $existing = $this->resolveExistingCompressed($targetDir, $uniqueId);

        $headers = $currentHeaders;
        $rows    = [];

        $existingDtSet  = [];
        $lastRevisionNo = 0;

        if ($existing) {
            $old = $this->readCompressedCsv($existing);

            // Union of the table's columns and the file's own, current order
            // first. A form that drops a field must not take that field's
            // history with it: the column is gone from the table, so mapping the
            // file onto the table alone would blank every value it ever held and
            // the rewrite below would then make that permanent. The audit_log
            // drain has kept the union for this reason since it was written;
            // this is the legacy path doing the same. Standard columns keep
            // their positions because currentHeaders leads, so the revision and
            // dt_datetime offsets the caller resolved still hold.
            foreach ($old['headers'] as $retired) {
                if (!in_array($retired, $headers, true)) {
                    $headers[] = $retired;
                }
            }

            // Map old rows onto that union (preserve cell strings as-is)
            $rows = $this->reheaderIfNeeded($old['headers'], $headers, $old['rows']);

            // Build dt_datetime set + last revision from the reheadered rows
            foreach ($rows as $r) {
                if (isset($r[$idxDtDatetime])) {
                    $existingDtSet[$this->jsonishScalar((string)$r[$idxDtDatetime])] = true;
                }
                if (isset($r[$idxRevision])) {
                    $revRaw = $this->jsonishScalar((string)$r[$idxRevision]); // handles "5" → 5
                    if (is_numeric($revRaw)) {
                        $lastRevisionNo = max($lastRevisionNo, (int)$revRaw);
                    }
                }
            }
        }

        $appended = false;
        foreach ($records as $record) {
            // De-dup by dt_datetime
            $thisDt = isset($record['dt_datetime']) ? (string)$record['dt_datetime'] : null;
            if ($thisDt !== null && isset($existingDtSet[$thisDt])) {
                $this->log($progress, "Skipping duplicate dt_datetime={$thisDt} for {$uniqueId}");
                continue;
            }
            if ($thisDt !== null) {
                $existingDtSet[$thisDt] = true;
            }

            // Revision
            $record['revision'] = ++$lastRevisionNo;

            // Append new row (values encoded like original writer)
            $rows[]   = $this->buildRow($headers, $record);
            $appended = true;
        }

        // Every row in the batch was already archived — leave the file alone
        // rather than rewriting it byte-identical, which would only cost the
        // next backup a re-copy.
        if (!$appended) {
            return;
        }

        // Write first, then remove the file in any other format.
        $out = $this->writeCompressedCsv($targetDir . DIRECTORY_SEPARATOR . $uniqueId, $headers, $rows);
        foreach (['.csv.zst', '.csv.gz', '.csv.zip', '.csv'] as $extension) {
            $leftover = $targetDir . DIRECTORY_SEPARATOR . $uniqueId . $extension;
            if ($leftover !== $out) {
                MiscUtility::deleteFile($leftover);
            }
        }
        $fileLock->release();
        $this->log($progress, 'Wrote ' . basename($out));
    }


    /**
     * Yield pages of rows from an audit table; bulk (by dt_datetime) or one sample.
     *
     * Pages rather than single rows because the caller files a whole page at a
     * time — see archiveTable(). Ordered by dt_datetime so a sample's revisions
     * arrive in the order they happened, which is the order they are appended in.
     *
     * @return Generator<int, array<int, array<string, mixed>>>
     */
    private function fetchRecordBatches(string $tableName, ?string $lastProcessedDate = null, int $limit = 1000, ?string $sampleCode = null): Generator
    {
        $where  = '1=1';
        $params = [];
        if ($sampleCode !== null && $sampleCode !== '' && $sampleCode !== '0') {
            $where  = '(sample_code = ? OR remote_sample_code = ? OR external_sample_code = ?)';
            $params = [$sampleCode, $sampleCode, $sampleCode];
        } elseif ($lastProcessedDate) {
            $where  = 'dt_datetime > ?';
            $params = [$lastProcessedDate];
        }

        $limit  = max(1, $limit);
        $offset = 0;
        while (true) {
            $batch = $this->db->rawQuery(
                "SELECT * FROM `$tableName` WHERE $where ORDER BY dt_datetime ASC LIMIT $limit OFFSET $offset",
                $params
            );

            if (!$batch || count($batch) === 0) {
                break;
            }
            yield $batch;
            if (count($batch) < $limit) {
                break;
            }
            $offset += $limit;
        }
    }

    /** DB columns ordered for a table. */
    private function getCurrentColumns(string $tableName): array
    {
        $cols = [];
        $result = $this->db->rawQuery("SHOW COLUMNS FROM `$tableName`");
        foreach ($result as $row) {
            $cols[] = $row['Field'];
        }
        return $cols;
    }

    /** Prefer existing file extension: .csv.zst → .csv.gz → .csv.zip → .csv */
    private function resolveExistingCompressed(string $dir, string $base): ?string
    {
        $candidates = ["$base.csv.zst", "$base.csv.gz", "$base.csv.zip", "$base.csv"];
        foreach ($candidates as $rel) {
            $p = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $rel;
            if (is_file($p)) {
                return $p;
            }
        }

        // Nothing loose. A sample that went quiet long enough will have settled
        // into a month bundle, so lift it back out before answering "no history
        // here" — every caller of this treats null as an empty past and rewrites
        // the file from scratch, which would drop everything already archived
        // for a sample that is simply being worked on again.
        $testType = basename(rtrim($dir, DIRECTORY_SEPARATOR));

        return AuditBundleService::unbundleSample($testType, $base);
    }

    /**
     * Read compressed or plain CSV into ['headers' => string[], 'rows' => string[][]].
     * For compressed content we rely on ArchiveUtility::decompressToString.
     */
    private function readCompressedCsv(string $path): array
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($ext === 'csv') {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException("Failed to read CSV: $path");
            }
        } else {
            $content = ArchiveUtility::decompressToString($path);
        }

        return $this->parseCsv($content);
    }

    /**
     * Parse archive CSV under whichever escape rule the file was written with.
     *
     * The header row fixes the width of every row beneath it, which catches the
     * common case: a mis-parsed field swallows the delimiter that should have
     * ended it, so the row comes back the wrong width and the other rule is
     * clearly the right one.
     *
     * Width alone is not enough, though. "a\"b" parses to the header width under
     * both rules and means something different under each, because the old
     * writer emitted a backslash before a quote for two unrelated reasons: a
     * backslash in the data followed by a quote, and a value that simply ended
     * in a backslash. Nothing in the bytes separates them — the writer lost that
     * when it wrote the row.
     *
     * So where both readings are coherent and they disagree, the legacy one
     * wins. That is the reading every earlier version of this application
     * showed and wrote back, which makes it the choice that cannot regress a
     * file already on disk; preferring the RFC reading there would change a
     * value and then, because a sample's file is rewritten in full whenever a
     * revision is appended, make the change permanent. New files are written
     * under one rule only and never reach the disagreement.
     *
     * @return array{headers: string[], rows: array<int, array<int, string|null>>}
     */
    private function parseCsv(string $content): array
    {
        $strict = self::parseCsvWith($content, self::CSV_ESCAPE);
        if ($strict['headers'] === []) {
            return $strict;
        }

        // The rules differ only in how a backslash is treated, so without one
        // the two parses are identical and the second is wasted work. Verified
        // over 20,000 generated cases carrying quotes, commas, embedded
        // newlines and unicode: not one differed.
        if (!str_contains($content, '\\')) {
            return $strict;
        }

        $width  = count($strict['headers']);
        $fits = static function (array $parsed) use ($width): bool {
            if (count($parsed['headers']) !== $width) {
                return false;
            }
            foreach ($parsed['rows'] as $row) {
                if (count($row) !== $width) {
                    return false;
                }
            }
            return true;
        };

        $legacy      = self::parseCsvWith($content, self::LEGACY_CSV_ESCAPE);
        $strictFits  = $fits($strict);
        $legacyFits  = $fits($legacy);

        if ($strictFits && !$legacyFits) {
            return $strict;
        }
        if ($legacyFits && !$strictFits) {
            return $legacy;
        }
        // Past those two, the readings are either both coherent or both not, so
        // $strictFits alone says which. Both coherent and disagreeing is the
        // ambiguous case -- and which reading is right depends on which writer
        // produced the file, so ask that before choosing.
        if ($strictFits && $strict['rows'] !== $legacy['rows']) {
            return $this->wasWrittenAsRfc($content, $strict) ? $strict : $legacy;
        }

        return $strict;
    }

    /**
     * Was this file written by the current writer rather than the old one?
     *
     * Asked by re-encoding: take the RFC reading and write it back out through
     * the same writer the archive uses. A file that writer produced reproduces
     * itself exactly, because nothing in between is lossy. A file the old writer
     * produced, in the cases where the two readings differ at all, does not --
     * the RFC reading of it is wrong, so what comes back out is wrong too.
     *
     * Without this the ambiguous case was resolved in favour of the old rule,
     * which is right for a file already on disk and wrong for every file written
     * since. A value like {"note":"he said \"no\""} is stored correctly by the
     * current writer, read back under the old rule as something else, and made
     * permanent by the next appended revision. Preferring the old reading turned
     * a bounded problem -- archives written before the escape was fixed -- into
     * one that would keep happening.
     *
     * @param array{headers: string[], rows: array<int, array<int, string|null>>} $parsed
     */
    private function wasWrittenAsRfc(string $content, array $parsed): bool
    {
        if ($parsed['headers'] === []) {
            return false;
        }

        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $parsed['headers'], escape: self::CSV_ESCAPE);
        foreach ($parsed['rows'] as $row) {
            fputcsv($handle, $row, escape: self::CSV_ESCAPE);
        }
        rewind($handle);
        $reencoded = stream_get_contents($handle);
        fclose($handle);

        return $reencoded === $content;
    }

    /**
     * Read a CSV string under one escape rule.
     *
     * @return array{headers: string[], rows: array<int, array<int, string|null>>}
     */
    private static function parseCsvWith(string $content, string $escape): array
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $headers = fgetcsv($handle, escape: $escape);
        if ($headers === false || $headers === null) {
            fclose($handle);
            return ['headers' => [], 'rows' => []];
        }

        $rows = [];
        while (($row = fgetcsv($handle, escape: $escape)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * If headers changed, remap existing rows to match the new header order.
     * Keeps cell strings exactly as they appear in the CSV (already JSON-encoded or "null").
     */
    private function reheaderIfNeeded(array $existingHeaders, array $currentHeaders, array $oldRows): array
    {
        if ($existingHeaders === $currentHeaders) {
            return $oldRows;
        }

        $map = [];
        foreach ($currentHeaders as $newIdx => $h) {
            $map[$newIdx] = array_search($h, $existingHeaders, true);
        }

        $newRows = [];
        foreach ($oldRows as $row) {
            $mapped = [];
            foreach ($map as $newIdx => $oldIdx) {
                $mapped[$newIdx] = ($oldIdx !== false && isset($row[$oldIdx])) ? $row[$oldIdx] : '';
            }
            $newRows[] = $mapped;
        }
        return $newRows;
    }

    /**
     * File what is still waiting in the database for one sample, so the viewer
     * shows it up to the latest change.
     *
     * The sample is named by its record id: its code can belong to other labs'
     * samples too. $sampleCode is only for a legacy audit_form_* table.
     */
    public function archiveSample(
        string $testType,
        int $recordId,
        string $sampleCode,
        ?callable $progress = null
    ): void {
        // Held for the whole call: the legacy path and the per-test drain below
        // both write the audit trail, and neither takes the guard itself.
        $guard = AuditBundleService::writeGuard();
        if ($guard === null) {
            $this->log($progress, 'The audit trail is being restored; archiving waits until it finishes.');
            return;
        }
        $tests = TestsService::getTestTypes();

        // normalize key (respect aliases in TestsService)
        if (!isset($tests[$testType])) {
            foreach ($tests as $k => $_) {
                if (strcasecmp((string) $k, $testType) === 0) {
                    $testType = $k;
                    break;
                }
            }
        }
        if (!isset($tests[$testType]['tableName'])) {
            throw new RuntimeException("Unknown test type: {$testType}");
        }

        $formTable  = $tests[$testType]['tableName'];
        $auditTable = 'audit_' . $formTable;

        // Legacy path: archive remaining rows from audit_form_* for this sample.
        // runForTables skips the table if it no longer exists (post-prune).
        $this->runForTables([$auditTable => $testType], $sampleCode, $progress);

        // v2 path: drain audit_log → file for THIS sample's record_id so the
        // view sees the latest revisions even between cron drains.
        if ($this->tableExists('audit_log')) {
            $this->runFromAuditLog($formTable, (string) $recordId, $progress, false);
            $child = TestsService::getChildResultTable($testType);
            if ($child !== null) {
                $this->drainTestRowsFor($child['table'], $child['key'], (string) $recordId, $progress);
            }
        }
    }

    /**
     * Audit Trail v2 drain — read the generic `audit_log` table → write per-sample
     * compressed CSV files (same format the view already reads) → DELETE the
     * archived rows from `audit_log`. Self-pruning: the DB only ever holds the
     * un-archived tail. Re-archiving is impossible (rows are gone after write),
     * so we don't need de-dup-by-dt_datetime here.
     *
     * Optional (formTable, recordId) filter scopes the drain to one record (for
     * on-demand archive-then-view from audit-trail.php). Otherwise drains
     * everything in id-order batches.
     *
     * Revision in the file is renumbered to CONTINUE the existing file's max,
     * not the DB revision — this preserves a contiguous display timeline even
     * when legacy pre-cutover history and post-cutover audit_log rows share the
     * same file. DB precision (for safe DELETE) lives on `audit_log.id`.
     */
    public function runFromAuditLog(
        ?string $formTableFilter = null,
        ?string $recordIdFilter = null,
        ?callable $progress = null,
        bool $useLock = false,
        int $batchSize = self::DRAIN_BATCH
    ): void {
        // The rows stay in audit_log, so waiting loses nothing.
        $guard = AuditBundleService::writeGuard();
        if ($guard === null) {
            $this->log($progress, 'The audit trail is being restored; archiving waits until it finishes.');
            return;
        }
        $lockFile = null;
        try {
            if ($useLock) {
                $lockFile = MiscUtility::getLockFile(__FILE__ . '.audit-log-drain');
                if (!MiscUtility::isLockFileExpired($lockFile)) {
                    $this->log($progress, 'Another audit_log drain is already active; exiting.');
                    return;
                }
                MiscUtility::touchLockFile($lockFile);
                MiscUtility::setupSignalHandler($lockFile);
            }

            MiscUtility::makeDirectory($this->archiveRoot);

            // No-op on instances that haven't reached v5.5.3 yet (audit_log absent).
            if (!$this->tableExists('audit_log')) {
                return;
            }

            // form_table → testKey, for the file folder layout.
            $formToKey = [];
            foreach (TestsService::getTestTypes() as $key => $meta) {
                $tbl = $meta['tableName'] ?? null;
                if (!is_string($tbl) || $tbl === '') {
                    continue;
                }
                if (!isset($formToKey[$tbl])) {
                    $formToKey[$tbl] = $key;
                }
            }

            $childTables = self::childTables();

            // Samples that threw this run (corrupt file, bad read, disk error).
            // Their rows stay in audit_log; we skip re-attempting them on later
            // batches so one bad sample can't slow or spam the whole drain.
            $failedUids = [];
            // Ascending id cursor. Every row before it is filed, or belongs to a
            // record in $leftAlone, so the loop always moves on and ends.
            $afterId = 0;
            // Records with rows this run could not file: a sample that threw, or a
            // test row whose sample cannot be found. The next run tries them again.
            $leftAlone = [];
            while (true) {
                // Build the batch query, walking strictly forward by id.
                $where  = 'id > ?';
                $params = [$afterId];
                if ($formTableFilter !== null) {
                    $where  .= ' AND form_table = ?';
                    $params[] = $formTableFilter;
                }
                if ($recordIdFilter !== null) {
                    $where  .= ' AND record_id = ?';
                    $params[] = $recordIdFilter;
                }
                $front = $this->db->rawQuery(
                    "SELECT id, form_table, record_id
                       FROM audit_log
                      WHERE $where
                      ORDER BY id ASC
                      LIMIT $batchSize",
                    $params
                );
                if (!$front) {
                    break;
                }
                [$ids, $nextId] = $this->wholeRecords($front, $leftAlone);
                $more = $nextId !== null || count($front) === $batchSize;
                $afterId = $nextId ?? (int) end($front)['id'];
                $batch = $this->auditRows($ids);
                $filesWritten = 0;

                // Group rows by (folder, uniqueId-from-row_data). Rows without a
                // unique_id (or an unknown form_table) can't be filed — we delete
                // them so the queue still drains.
                $groups    = [];
                $orphanIds = [];
                $pendingChildren = [];
                foreach ($batch as $r) {
                    $form = (string) $r['form_table'];
                    $data = json_decode((string) $r['row_data'], true);
                    if (!is_array($data)) {
                        $orphanIds[] = (int) $r['id'];
                        continue;
                    }
                    if (isset($formToKey[$form])) {
                        if (empty($data['unique_id'])) {
                            $orphanIds[] = (int) $r['id'];
                            continue;
                        }
                        $folder = preg_replace('/[^\w\-]+/', '-', (string) $formToKey[$form]);
                        $groups[$folder][(string) $data['unique_id']][] = ['row' => $r, 'data' => $data];
                    } elseif (isset($childTables[$form])) {
                        // A test row is filed with its sample, found by the sample's
                        // own id in the row; the sample's unique_id is looked up below.
                        $parentId = $data[$childTables[$form]['key']] ?? null;
                        if ($parentId === null || $parentId === '') {
                            $orphanIds[] = (int) $r['id'];
                            continue;
                        }
                        $pendingChildren[$form][(string) $parentId][] = ['row' => $r, 'data' => $data];
                    } elseif ($form === self::USERS_TABLE) {
                        $groups[self::USERS_FOLDER][(string) $r['record_id']][] = ['row' => $r, 'data' => $data];
                    } else {
                        $orphanIds[] = (int) $r['id'];
                    }
                }
                // A test row whose sample cannot be found stays in audit_log: it
                // is never dropped, and is filed once the sample can be named.
                foreach ($pendingChildren as $form => $byParent) {
                    $child = $childTables[$form];
                    $uids = $this->parentUniqueIds($child['parentTable'], $child['parentKey'], array_keys($byParent));
                    foreach ($byParent as $parentId => $entries) {
                        if (!isset($uids[$parentId])) {
                            foreach ($byParent[$parentId] as $entry) {
                                $leftAlone[self::recordKey($entry['row'])] = true;
                            }
                            continue;
                        }
                        foreach ($entries as $entry) {
                            $groups[$child['folder']][$uids[$parentId]][] = $entry;
                        }
                    }
                }

                $archived = 0;
                foreach ($groups as $folder => $byUid) {
                    $targetDir = $this->archiveRoot . DIRECTORY_SEPARATOR . $folder;
                    MiscUtility::makeDirectory($targetDir);

                    foreach ($byUid as $uniqueId => $entries) {
                        // A user id is numeric, and PHP made the key an int.
                        $uniqueId = (string) $uniqueId;
                        // Already failed earlier this run — leave its rows in
                        // audit_log and don't retry until the next run.
                        if (isset($failedUids[$uniqueId])) {
                            foreach ($entries as $entry) {
                                $leftAlone[self::recordKey($entry['row'])] = true;
                            }
                            continue;
                        }
                        // One writer at a time for each file: the scheduled run and someone
                        // opening the sample's audit trail both file its rows.
                        $fileLock = null;
                        try {
                            $fileLock = AuditBundleService::lockHistory($folder, $uniqueId);
                            // Another writer may have filed these rows since they were read.
                            $entries = $this->stillWaiting($entries);
                            if ($entries === []) {
                                continue;
                            }

                            // Derive a "current" header set: standards first, then the
                            // union of all columns we have on hand (existing file
                            // headers ∪ row_data keys from new entries). Union semantics
                            // are important: dropping a column from the form must NOT
                            // erase that column's history from older revisions.
                            $stdCols  = ['action', 'revision', 'dt_datetime'];
                            $dataCols = [];
                            foreach ($entries as $e) {
                                foreach (array_keys($e['data']) as $k) {
                                    if (!in_array($k, $stdCols, true)) {
                                        $dataCols[$k] = true;
                                    }
                                }
                            }

                            $existing      = $this->resolveExistingCompressed($targetDir, $uniqueId);
                            $existingRows  = [];
                            $existingHeaders = [];
                            if ($existing) {
                                $old = $this->readCompressedCsv($existing);
                                $existingHeaders = $old['headers'];
                                $existingRows    = $old['rows'];
                                foreach ($existingHeaders as $h) {
                                    if (!in_array($h, $stdCols, true)) {
                                        $dataCols[$h] = true;
                                    }
                                }
                            }

                            $currentHeaders = array_merge($stdCols, array_keys($dataCols));

                            // Align old rows to current headers (additive — never drops cells).
                            $reheaderedExisting = $existingHeaders === []
                                ? []
                                : $this->reheaderIfNeeded($existingHeaders, $currentHeaders, $existingRows);

                            // Compute the file's max revision so we can renumber the
                            // new rows to continue the sequence — keeps display
                            // contiguous across legacy + post-cutover history.
                            $idxRev = $this->idx($currentHeaders, 'revision') ?? 1;
                            $maxRev = 0;
                            foreach ($reheaderedExisting as $r) {
                                if (isset($r[$idxRev])) {
                                    $v = $this->jsonishScalar((string) $r[$idxRev]);
                                    if (is_numeric($v)) {
                                        $maxRev = max($maxRev, (int) $v);
                                    }
                                }
                            }

                            // Append new entries in id order (chronological). Collect
                            // this sample's ids locally — they only join the batch
                            // delete list after the file write below succeeds.
                            // Rows moved over from a legacy audit_form_* table carry a
                            // negative revision (see run-once/prune-legacy-audit-tables.php).
                            // Viewing a sample archived its legacy rows straight to the
                            // file, so one already there at the same second is skipped,
                            // the rule the legacy archive has always used. And they are
                            // older than what the file holds, so the file is put back in
                            // time order below: the view diffs neighbouring revisions.
                            $idxDt = $this->idx($currentHeaders, 'dt_datetime') ?? 2;
                            $fileDts = [];
                            $latestFileDt = '';
                            foreach ($reheaderedExisting as $r) {
                                $dt = $this->jsonishScalar((string) ($r[$idxDt] ?? ''));
                                $fileDts[$dt] = true;
                                $latestFileDt = max($latestFileDt, $dt);
                            }
                            $outOfOrder = false;

                            $newRows = [];
                            $newIds  = [];
                            foreach ($entries as $e) {
                                $r    = $e['row'];
                                $data = $e['data'];
                                $dt   = (string) $r['dt_datetime'];
                                if ((int) $r['revision'] < 0 && isset($fileDts[$dt])) {
                                    $newIds[] = (int) $r['id'];
                                    continue;
                                }
                                $fileDts[$dt] = true;
                                // Against everything before it, file and batch alike: a live row
                                // still queued can share a batch with older moved rows.
                                $outOfOrder = $outOfOrder || $dt < $latestFileDt;
                                $latestFileDt = max($latestFileDt, $dt);
                                $maxRev++;
                                $record = $data + [
                                    'action'      => $r['action'],
                                    'revision'    => $maxRev,
                                    'dt_datetime' => $r['dt_datetime'],
                                ];
                                $newRows[] = $this->buildRow($currentHeaders, $record);
                                $newIds[]  = (int) $r['id'];
                            }

                            if ($newRows === [] && $newIds !== []) {
                                // Every row was already in the file: drain them, write nothing.
                                $this->deleteAuditRows($newIds);
                                $archived += count($newIds);
                            }

                            if ($newRows !== []) {
                                $allRows = [...$reheaderedExisting, ...$newRows];
                                if ($outOfOrder) {
                                    // usort is stable, so rows at the same second keep the
                                    // order they had. Revisions are then renumbered 1..n.
                                    usort($allRows, fn(array $a, array $b): int => strcmp(
                                        $this->jsonishScalar((string) ($a[$idxDt] ?? '')),
                                        $this->jsonishScalar((string) ($b[$idxDt] ?? ''))
                                    ));
                                    foreach ($allRows as $i => $row) {
                                        $allRows[$i][$idxRev] = (string) ($i + 1);
                                    }
                                }
                                $dstBaseNoExt = $targetDir . DIRECTORY_SEPARATOR . $uniqueId;
                                // Write FIRST (overwrites the same-format file), then
                                // prune any other-format leftovers. If the write throws,
                                // the prior archive and the source rows are left intact
                                // for a clean retry — no half-written history loss.
                                $written = $this->writeCompressedCsv($dstBaseNoExt, $currentHeaders, $allRows);
                                foreach (["$uniqueId.csv.zst", "$uniqueId.csv.gz", "$uniqueId.csv.zip", "$uniqueId.csv"] as $leftover) {
                                    $lf = $targetDir . DIRECTORY_SEPARATOR . $leftover;
                                    if ($lf !== $written) {
                                        MiscUtility::deleteFile($lf);
                                    }
                                }
                                // Write succeeded — now safe to drain these rows, before the
                                // lock goes: the next writer must not find them again.
                                $this->deleteAuditRows($newIds);
                                $archived += count($newIds);
                                $filesWritten++;
                            }
                        } catch (Throwable $e) {
                            // One sample failing (corrupt .zst, bad read, disk error)
                            // must NOT wedge the whole drain. Log and skip: this
                            // sample's rows stay in audit_log so they retry on a later
                            // run, while the rest of the batch and queue keep draining.
                            $failedUids[$uniqueId] = true;
                            foreach ($entries as $entry) {
                                $leftAlone[self::recordKey($entry['row'])] = true;
                            }
                            $this->log($progress, "audit_log drain: skipping sample '$uniqueId' in '$folder': " . $e->getMessage());
                            LoggerUtility::logError('audit_log drain: sample skipped: ' . $e->getMessage(), [
                                'uniqueId' => $uniqueId,
                                'folder'   => $folder,
                                'file'     => $e->getFile(),
                                'line'     => $e->getLine(),
                            ]);
                        } finally {
                            $fileLock?->release();
                        }
                    }
                }

                // Orphans (unreadable, or a table nothing files) are dropped so the
                // queue keeps draining. Test rows and user accounts are filed above,
                // not dropped: they used to be.
                $this->deleteAuditRows($orphanIds);

                $this->log($progress, sprintf(
                    'audit_log drain: %d row(s) filed into %d file(s), %d dropped.',
                    $archived,
                    $filesWritten,
                    count($orphanIds)
                ));

                if ($useLock) {
                    MiscUtility::touchLockFile($lockFile);
                }
                if (!$more) {
                    break;
                }
            }
            $this->log($progress, 'audit_log drain completed.');
        } catch (Throwable $e) {
            $this->log($progress, 'audit_log drain error: ' . $e->getMessage());
            LoggerUtility::logError($e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'last_db_error' => $this->db?->getLastError(),
                'last_db_query' => $this->db?->getLastQuery(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        } finally {
            if ($useLock && $lockFile) {
                MiscUtility::deleteLockFile($lockFile);
            }
        }
    }

    /**
     * The rows to file next: every waiting row of the records at the front of the
     * queue, for as many records as fit in DRAIN_ROWS.
     *
     * Only u_rec_rev is read (the primary key is part of every secondary index).
     * record_id is a varchar and is bound as a string, or MySQL cannot use it.
     *
     * @param list<array<string, mixed>> $front the first rows of the queue, in id order
     * @param array<string, true> $leftAlone records to pass over
     * @return array{list<int>, ?int} the row ids, and the id to read on after, or
     *                                null when every record of the front is in
     */
    private function wholeRecords(array $front, array $leftAlone): array
    {
        $ids = [];
        $seen = [];
        foreach ($front as $row) {
            $record = self::recordKey($row);
            if (isset($seen[$record]) || isset($leftAlone[$record])) {
                continue;
            }
            $seen[$record] = true;
            $room = self::DRAIN_ROWS - count($ids);
            $found = $room <= 0 ? [] : array_column($this->db->rawQuery(
                'SELECT id FROM audit_log WHERE form_table = ? AND record_id = ?
                  ORDER BY revision LIMIT ' . ($room + 1),
                [(string) $row['form_table'], (string) $row['record_id']]
            ) ?: [], 'id');
            if ($room > 0 && count($found) <= $room) {
                array_push($ids, ...array_map(intval(...), $found));
                continue;
            }
            if ($ids === []) {
                // One record that fills a batch by itself is filed in parts.
                $ids = array_map(intval(...), array_slice($found, 0, $room));
            }
            // Read on from this record. The ones before it are gone by then.
            return [$ids, (int) $row['id'] - 1];
        }
        return [$ids, null];
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>> in the order they were written
     */
    private function auditRows(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        return $this->db->rawQuery(
            'SELECT id, form_table, record_id, revision, action, dt_datetime, row_data
               FROM audit_log
              WHERE id IN (' . implode(',', $ids) . ')
              ORDER BY id ASC'
        ) ?: [];
    }

    /**
     * @param list<array{row: array<string, mixed>, data: array<string, mixed>}> $entries
     * @return list<array{row: array<string, mixed>, data: array<string, mixed>}> those still in audit_log
     */
    private function stillWaiting(array $entries): array
    {
        $ids = array_map(static fn(array $entry): int => (int) $entry['row']['id'], $entries);
        $waiting = array_flip(array_map(intval(...), array_column($this->db->rawQuery(
            'SELECT id FROM audit_log WHERE id IN (' . implode(',', $ids) . ')'
        ) ?: [], 'id')));
        return array_values(array_filter(
            $entries,
            static fn(array $entry): bool => isset($waiting[(int) $entry['row']['id']])
        ));
    }

    /** @param list<int> $ids */
    private function deleteAuditRows(array $ids): void
    {
        if ($ids !== []) {
            $this->db->rawQuery('DELETE FROM audit_log WHERE id IN (' . implode(',', $ids) . ')');
        }
    }

    /** @param array<string, mixed> $row an audit_log row */
    private static function recordKey(array $row): string
    {
        return $row['form_table'] . ':' . $row['record_id'];
    }

    /** The latest dt_datetime the legacy archive has written to files for this table. */
    public function legacyHighWaterMark(string $auditTable): ?string
    {
        $mark = MiscUtility::loadMetadata($this->metadataPath)[$auditTable]['last_processed_date'] ?? null;
        return is_string($mark) && $mark !== '' ? $mark : null;
    }

    /**
     * Move a legacy audit_form_* table into audit_log, then drop it.
     *
     * Rows up to the table's archive high-water mark are already in the files,
     * written by the legacy archive, and go with the table. The rest are copied
     * into audit_log a batch at a time, one INSERT ... SELECT each, and every batch
     * is deleted once copied. runFromAuditLog() files them from there. The mark's
     * own second is copied again because a batch boundary in the legacy archive
     * could fall inside it, and the drain skips a copied row whose second the file
     * already holds. That also covers samples whose legacy rows were archived when
     * somebody opened their audit trail.
     *
     * A copied row carries its legacy revision negated: live revisions are
     * positive, so the two never meet on audit_log's unique key, and the drain can
     * tell a copied row from a live one. A key already present is a row an
     * interrupted run copied before it could delete it.
     *
     * @param string|null $archivedUpTo The table's high-water mark, see legacyHighWaterMark().
     * @param callable|null $afterBatch Called after each batch, to keep a lock fresh.
     * @return int The number of rows copied.
     */
    public function moveLegacyTableToAuditLog(
        string $auditTable,
        string $formTable,
        string $pk,
        ?string $archivedUpTo,
        ?callable $afterBatch = null
    ): int {
        $columns = array_column($this->db->rawQuery(
            "SELECT COLUMN_NAME FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION",
            [$auditTable]
        ) ?? [], 'COLUMN_NAME');
        $pairs = [];
        foreach ($columns as $col) {
            if (in_array($col, ['action', 'revision', 'dt_datetime'], true)) {
                continue;
            }
            // An old row without a unique_id cannot be filed. Take it from the sample.
            $value = $col === 'unique_id' ? 'COALESCE(a.`unique_id`, f.`unique_id`)' : "a.`{$col}`";
            $pairs[] = "'{$col}', {$value}";
        }
        if (!in_array('unique_id', $columns, true)) {
            $pairs[] = "'unique_id', f.`unique_id`";
        }
        $jsonObject = 'JSON_OBJECT(' . implode(', ', $pairs) . ')';

        $hasMark = $archivedUpTo !== null && $archivedUpTo !== '';
        // A row without a time was never archived by the legacy path: it is copied too.
        $pending = $hasMark ? '(a.dt_datetime >= ? OR a.dt_datetime IS NULL)' : '1 = 1';
        $markParams = $hasMark ? [$archivedUpTo] : [];

        // Under REPEATABLE READ an INSERT ... SELECT share-locks every row it reads,
        // the joined sample rows included, until the batch commits. On a slow disk a
        // batch runs past a minute, and the results sender, marking those samples in
        // flight, failed with "Lock wait timeout exceeded". READ COMMITTED reads them
        // without locking. Row-based binlog only: statement-based refuses the INSERT.
        $isolation = $this->db->rawQueryOne(
            'SELECT @@SESSION.transaction_isolation AS iso, @@SESSION.binlog_format AS fmt'
        ) ?: [];
        $restoreIsolation = ($isolation['iso'] ?? '') !== 'READ-COMMITTED'
            && strtoupper((string) ($isolation['fmt'] ?? '')) !== 'STATEMENT';
        if ($restoreIsolation) {
            $this->db->rawQuery('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        }

        try {
            return $this->copyLegacyRowsToAuditLog(
                $auditTable,
                $formTable,
                $pk,
                $jsonObject,
                $pending,
                $markParams,
                $afterBatch
            );
        } finally {
            if ($restoreIsolation) {
                $level = str_replace('-', ' ', (string) $isolation['iso']);
                $this->db->rawQuery("SET SESSION TRANSACTION ISOLATION LEVEL {$level}");
            }
        }
    }

    /**
     * The batch loop of moveLegacyTableToAuditLog().
     *
     * @param list<string> $markParams
     */
    private function copyLegacyRowsToAuditLog(
        string $auditTable,
        string $formTable,
        string $pk,
        string $jsonObject,
        string $pending,
        array $markParams,
        ?callable $afterBatch
    ): int {
        $moved = 0;
        // Resumes after the last key copied. Without it every batch would scan again
        // past all the rows below the mark, which stay until the table is dropped.
        $after = '1 = 1';
        $afterParams = [];
        while (true) {
            $keys = $this->db->rawQuery(
                "SELECT a.`{$pk}` AS k, a.revision AS r FROM `{$auditTable}` a
                  WHERE {$pending} AND {$after} ORDER BY a.`{$pk}`, a.revision LIMIT 2000",
                [...$markParams, ...$afterParams]
            ) ?? [];
            if ($keys === []) {
                break;
            }
            $first = $keys[0];
            $last = $keys[count($keys) - 1];
            // The BETWEEN is what lets MySQL range-scan the primary key. The two
            // conditions after it only trim the first and last record of the batch.
            $range = "{$pending}
                AND a.`{$pk}` BETWEEN ? AND ?
                AND (a.`{$pk}` > ? OR a.revision >= ?)
                AND (a.`{$pk}` < ? OR a.revision <= ?)";
            $rangeParams = [
                ...$markParams,
                $first['k'], $last['k'],
                $first['k'], $first['r'],
                $last['k'], $last['r'],
            ];

            // A plain INSERT, so a row that cannot be written fails the move instead
            // of being deleted unwritten.
            $this->db->rawQuery(
                "INSERT INTO audit_log (form_table, record_id, revision, action, dt_datetime, row_data)
                 SELECT ?, a.`{$pk}`, -a.revision,
                        IF(LOWER(a.action) IN ('insert', 'update', 'delete'), LOWER(a.action), 'update'),
                        COALESCE(a.dt_datetime, '1970-01-01 00:00:00'), {$jsonObject}
                   FROM `{$auditTable}` a
                   LEFT JOIN `{$formTable}` f ON f.`{$pk}` = a.`{$pk}`
                  WHERE {$range}
                 ON DUPLICATE KEY UPDATE id = id",
                [$formTable, ...$rangeParams]
            );
            $this->db->rawQuery("DELETE a FROM `{$auditTable}` a WHERE {$range}", $rangeParams);
            $moved += count($keys);
            $after = "a.`{$pk}` >= ? AND (a.`{$pk}` > ? OR a.revision > ?)";
            $afterParams = [$last['k'], $last['k'], $last['r']];
            if ($afterBatch !== null) {
                $afterBatch();
            }
        }

        $this->db->rawQuery("DROP TABLE `{$auditTable}`");
        return $moved;
    }

    /**
     * Per-test child tables, keyed by table: the sample table and key they hang
     * off, and the folder their history is filed in.
     *
     * @return array<string, array{key: string, parentTable: string, parentKey: string, folder: string}>
     */
    private static function childTables(): array
    {
        $out = [];
        foreach (TestsService::getTestTypes() as $testKey => $meta) {
            $table = $meta['childResultTable'] ?? null;
            if (!is_string($table) || $table === '' || isset($out[$table])) {
                continue;
            }
            $out[$table] = [
                'key' => (string) $meta['childResultKey'],
                'parentTable' => (string) $meta['tableName'],
                'parentKey' => (string) $meta['primaryKey'],
                'folder' => self::testRowsFolder((string) $testKey),
            ];
        }
        return $out;
    }

    private static function testRowsFolder(string $testKey): string
    {
        return preg_replace('/[^\w\-]+/', '-', $testKey) . self::TEST_ROWS_SUFFIX;
    }

    /**
     * @param list<int|string> $ids
     * @return array<string, string> sample id => unique_id
     */
    private function parentUniqueIds(string $table, string $key, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->db->rawQuery(
            "SELECT `$key` AS id, unique_id FROM `$table` WHERE `$key` IN ($placeholders)",
            array_map('strval', $ids)
        ) ?: [];
        $out = [];
        foreach ($rows as $row) {
            if (!empty($row['unique_id'])) {
                $out[(string) $row['id']] = (string) $row['unique_id'];
            }
        }
        return $out;
    }

    /**
     * The archived history of a sample's per-test rows, or null when the test type
     * keeps none or nothing has been archived for it yet. A sample settled into a
     * month bundle is read from a temporary copy of its member.
     *
     * Read-only on purpose: this serves the audit-trail view, which holds no
     * write lock. Lifting the member out to a loose file here could write during
     * a restore of the audit trail, and a loose file wins over the bundle.
     */
    public function resolveTestRowsFilePath(string $testType, string $uniqueId): ?string
    {
        if (TestsService::getChildResultTable($testType) === null || $uniqueId === '') {
            return null;
        }
        $folder = self::testRowsFolder($testType);
        $dir = $this->archiveRoot . DIRECTORY_SEPARATOR . $folder;
        if (!is_dir($dir)) {
            return null;
        }
        foreach (["$uniqueId.csv.zst", "$uniqueId.csv.gz", "$uniqueId.csv.zip", "$uniqueId.csv"] as $rel) {
            if (is_file($dir . DIRECTORY_SEPARATOR . $rel)) {
                return $dir . DIRECTORY_SEPARATOR . $rel;
            }
        }
        return AuditTrailService::extractFromBundle($folder, $uniqueId);
    }

    /**
     * Drain one sample's per-test audit rows into its file, so the viewer shows
     * them between cron drains.
     */
    private function drainTestRowsFor(string $childTable, string $childKey, string $parentId, ?callable $progress): void
    {
        $recordIds = $this->db->rawQuery(
            "SELECT DISTINCT record_id FROM audit_log
              WHERE form_table = ?
                AND JSON_UNQUOTE(JSON_EXTRACT(row_data, CONCAT('$.', ?))) = ?",
            [$childTable, $childKey, $parentId]
        ) ?: [];
        foreach ($recordIds as $row) {
            $this->runFromAuditLog($childTable, (string) $row['record_id'], $progress, false);
        }
    }

    /** Used by runFromAuditLog (and the legacy run() in case audit_form_* tables are gone). */
    private function tableExists(string $table): bool
    {
        return (bool) $this->db->rawQueryValue(
            "SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
            [$table]
        );
    }

    // factor the core loop so run() and archiveSample() can share it
    private function runForTables(array $auditToKey, ?string $sampleCode, ?callable $progress): void
    {
        // Every caller holds the guard already. Taken again here so a new caller
        // cannot write the audit trail during a restore by forgetting it.
        $guard = AuditBundleService::writeGuard();
        if ($guard === null) {
            return;
        }
        $metadata = $sampleCode === null || $sampleCode === '' || $sampleCode === '0' ? MiscUtility::loadMetadata($this->metadataPath) : [];

        foreach ($auditToKey as $auditTable => $testKey) {
            $this->archiveTable((string) $auditTable, (string) $testKey, $sampleCode, $progress, $metadata);
        }
    }



    /** 
     * Build row for current header order from DB record (encode values like original writer).
     * 
     * @param array $headers Column names in desired order
     * @param mixed $record Database record (array, generator yield, or iterable)
     * @return array Row values matching header order
     */
    private function buildRow(array $headers, mixed $record): array
    {
        // Convert iterable to array if needed (for array access)
        if (!is_array($record)) {
            $record = is_iterable($record) ? iterator_to_array($record) : (array)$record;
        }

        $row = [];
        foreach ($headers as $h) {
            $v = $record[$h] ?? null;
            if (is_array($v) || is_object($v)) {
                $v = json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            // use empty string for missing/null to keep CSV cleaner
            $row[] = $v ?? '';
        }
        return $row;
    }


    /** Write CSV (headers+rows) and compress using preferred backend (zst → gz → zip). */
    private function writeCompressedCsv(string $dstBaseNoExt, array $headers, array $rows): string
    {
        $backend = ArchiveUtility::pickBestBackend();

        $tmpCsv = tempnam(sys_get_temp_dir(), 'audit_');
        if ($tmpCsv === false) {
            throw new RuntimeException('Failed to create temp CSV file');
        }
        $csvH = fopen($tmpCsv, 'w');
        if ($csvH === false) {
            MiscUtility::deleteFile($tmpCsv);
            throw new RuntimeException('Failed to open temp CSV file');
        }
        fputcsv($csvH, $headers, escape: self::CSV_ESCAPE);
        foreach ($rows as $row) {
            fputcsv($csvH, $row, escape: self::CSV_ESCAPE);
        }
        fclose($csvH);

        // tempnam() makes a file only its owner can read, and zstd copies that
        // mode to the archive. The nightly drain runs as root, so the web server
        // could not open any file it wrote.
        chmod($tmpCsv, self::FILE_MODE);
        // The other compressors make a new file, whose mode comes from the umask.
        $umask = umask(~self::FILE_MODE & 0777);

        // Written beside the history file, then moved over it, so a reader or a
        // crash finds the old file or the new one, never half of one. The name has
        // no ".csv", so nothing takes an unfinished file for a history.
        // ArchiveUtility appends .zst/.gz/.zip.
        $part = dirname($dstBaseNoExt) . DIRECTORY_SEPARATOR . '.' . basename($dstBaseNoExt) . '.part';
        try {
            $written = ArchiveUtility::compressFile($tmpCsv, $part, $backend);
            $this->giveToTrailOwner($written);
            // The rows leave the database next, so the file must be on the disk by then.
            $handle = fopen($written, 'r');
            if ($handle === false || !fsync($handle)) {
                throw new RuntimeException("Could not save $written to the disk");
            }
            fclose($handle);
            $out = $dstBaseNoExt . '.csv' . substr($written, strlen($part));
            if (!rename($written, $out)) {
                throw new RuntimeException("Could not move $written to $out");
            }
            // The move itself, where the system can save a folder.
            $folder = @fopen(dirname($out), 'r');
            if ($folder !== false) {
                @fsync($folder);
                fclose($folder);
            }
        } finally {
            umask($umask);
            MiscUtility::deleteFile($tmpCsv);
        }
        return $out;
    }

    /**
     * As root, give a file to the account that owns the audit trail folder, the
     * web server's. lchown never follows a link put in the file's place.
     */
    private function giveToTrailOwner(string $file): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        $owner = @stat($this->archiveRoot);
        if ($owner !== false) {
            @lchown($file, $owner['uid']);
            @lchgrp($file, $owner['gid']);
        }
    }

    /** Update metadata helper. */
    private function updateLastProcessedDate(array &$metadata, string $tableName, string $lastProcessedDate): void
    {
        $metadata[$tableName]['last_processed_date'] = $lastProcessedDate;
    }

    /** Index of a column name, null if missing. */
    private function idx(array $headers, string $name): ?int
    {
        $i = array_search($name, $headers, true);
        return ($i === false) ? null : $i;
    }

    /** Decode a "json-ish" scalar from CSV cell into plain string for comparisons. */
    private function jsonishScalar(string $s): string
    {
        $d = json_decode($s, true);
        if (is_string($d) || is_numeric($d)) {
            return (string)$d;
        }
        // If it looks like a quoted string, strip quotes and unescape
        if (strlen($s) >= 2 && $s[0] === '"' && str_ends_with($s, '"')) {
            return stripcslashes(substr($s, 1, -1));
        }
        return $s;
    }

    /** Small logging helper. */
    private function log(?callable $progress, string $msg): void
    {
        if ($progress) {
            $progress($msg);
        } elseif (php_sapi_name() === 'cli') {
            // default to echo for CLI usage
            MiscUtility::safeCliEcho($msg . PHP_EOL);
        }
    }

    // Function to get column names for a specified table
    public function getColumns($db, $tableName)
    {
        $columnsSql = "SELECT COLUMN_NAME
                        FROM INFORMATION_SCHEMA.COLUMNS
                        WHERE TABLE_SCHEMA = ? AND table_name = ?
                        ORDER BY ordinal_position";
        return $db->rawQuery($columnsSql, [SYSTEM_CONFIG['database']['db'], $tableName]);
    }

    public function resolveAuditFilePath(string $testType, string $uniqueId): ?string
    {
        $tests = TestsService::getTestTypes();

        // Normalize posted key
        if (!isset($tests[$testType])) {
            foreach ($tests as $k => $_) {
                if (strcasecmp((string) $k, $testType) === 0) {
                    $testType = $k;
                    break;
                }
            }
        }
        if (!isset($tests[$testType])) {
            return null;
        }

        $table = $tests[$testType]['tableName'] ?? null;
        if (!$table) {
            return null;
        }

        // Find canonical and all aliases for this table
        $canonical = null;
        $aliases = [];
        foreach ($tests as $k => $meta) {
            if (($meta['tableName'] ?? null) === $table) {
                if ($canonical === null) {
                    $canonical = $k;
                } else {
                    $aliases[] = $k;
                }
            }
        }

        $candidates = [];
        $push = function ($key) use (&$candidates, $uniqueId): void {
            $folder = preg_replace('/[^\w\-]+/', '-', $key);
            $base   = VAR_PATH . "/audit-trail/{$folder}/{$uniqueId}.csv";
            foreach (['.zst', '.gz', '.zip', ''] as $ext) $candidates[] = $base . $ext;
        };

        if ($canonical) {
            $push($canonical);
        }
        $push($testType);                // whatever user posted
        foreach ($aliases as $a) $push($a);

        foreach ($candidates as $path) {
            if (is_file($path)) {
                return $path;
            }
        }

        // Final fallback: scan ALL subfolders for a matching file (legacy layouts)
        foreach (glob(VAR_PATH . '/audit-trail/*', GLOB_ONLYDIR) as $dir) {
            // Test-row and user histories are not a sample's own history.
            $folder = basename($dir);
            if ($folder === self::USERS_FOLDER || str_ends_with($folder, self::TEST_ROWS_SUFFIX)) {
                continue;
            }
            foreach (['.csv.zst', '.csv.gz', '.csv.zip', '.csv'] as $ext) {
                $p = $dir . '/' . $uniqueId . $ext;
                if (is_file($p)) {
                    return $p;
                }
            }
        }

        // Not loose, so a sample that went quiet may be in a month bundle.
        // A damaged bundle is reported only once every folder has been searched.
        $unreadable = null;
        foreach (array_unique(array_filter([$canonical, $testType, ...$aliases])) as $key) {
            try {
                $bundled = AuditTrailService::extractFromBundle(
                    (string) preg_replace('/[^\w\-]+/', '-', (string) $key),
                    $uniqueId
                );
            } catch (RuntimeException $e) {
                $unreadable = $e;
                continue;
            }
            if ($bundled !== null) {
                return $bundled;
            }
        }
        if ($unreadable !== null) {
            throw $unreadable;
        }
        return null;
    }

    /**
     * Read an archived audit CSV into rows keyed by column name.
     *
     * If $testType is provided, applies the v2 read-time rename aliases
     * (audit_column_aliases) so historical revisions stored under an old column
     * name are surfaced under the column's CURRENT name. Without $testType the
     * raw historical headers are returned unchanged (back-compat for any caller
     * that doesn't yet pass it). The alias map is empty on a fresh v5.5.3
     * install, so behavior is identical to today's until a rename migration
     * registers an alias.
     */
    /**
     * One archived row, keyed by column name.
     *
     * Two headers can resolve to one current name, and after a rename they
     * routinely do. A rewrite takes the union of the table's columns and the
     * file's own -- that is what keeps a retired column's history from being
     * erased -- so a renamed column ends up in the file twice, under the old
     * name and the new one. The alias map then resolves both to the new name.
     *
     * Only one of that pair is ever filled in on a given revision: the old name
     * on revisions written before the rename, the new name on the ones after.
     * So whichever of the two has something in it is the value, and an empty
     * cell must not overwrite a filled one. Assigning blindly meant the last
     * header won, and since the union puts the table's own columns first and
     * appends the retired ones, the last header is the OLD name -- empty on
     * every revision since the rename, and therefore blanking exactly the
     * values a reader is most likely to be looking for.
     *
     * Values arrive as the archiver wrote them (json_encode output that the
     * parser has unquoted) and are passed through as-is, literal "null"
     * included. Only the empty string counts as absent.
     *
     * @param string[] $resolvedHeaders
     * @param string[] $row
     * @return array<string, string>
     */
    private static function assembleRow(array $resolvedHeaders, array $row): array
    {
        $assoc = [];
        foreach ($resolvedHeaders as $i => $h) {
            // First non-empty wins. The union puts the table's own columns
            // ahead of the retired ones, so where both hold something the
            // current column is the authority; where only one does, it is the
            // answer whichever side it is on.
            if (($assoc[$h] ?? '') !== '') {
                continue;
            }
            $assoc[$h] = $row[$i] ?? '';
        }
        return $assoc;
    }

    public function readAuditDataFromCsvFlexible(string $filePath, ?string $testType = null): array
    {
        try {
            return $this->readAuditData($filePath, $testType);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The same, for a caller that has to tell "no history" from "history that
     * could not be read".
     *
     * @throws RuntimeException when the file is missing, locked or damaged
     */
    public function readAuditData(string $filePath, ?string $testType = null): array
    {
        $csvString = ArchiveUtility::decompressToString($filePath);

        $parsed  = $this->parseCsv($csvString);
        $headers = $parsed['headers'];
        if ($headers === []) {
            return [];
        }

        // Resolve historical header names → current names via audit_column_aliases,
        // scoped to the form table that backs this $testType. Alias service returns
        // the original name unchanged when there's no mapping, so this is safe
        // (and a near-no-op) when the table is empty.
        $resolvedHeaders = $headers;
        if ($testType !== null) {
            $formTable = (string) (TestsService::getTestTypes()[$testType]['tableName'] ?? '');
            if ($formTable !== '') {
                $aliasService = AuditColumnAliasService::instance();
                $resolvedHeaders = $aliasService->resolveMany($formTable, $headers);
            }
        }

        $rows = [];
        foreach ($parsed['rows'] as $row) {
            $rows[] = self::assembleRow($resolvedHeaders, $row);
        }

        return $rows;
    }
}
