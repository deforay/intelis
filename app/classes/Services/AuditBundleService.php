<?php

declare(strict_types=1);

namespace App\Services;

use Generator;
use RuntimeException;
use ZipArchive;
use App\Utilities\FileLock;
use App\Utilities\LoggerUtility;
use App\Utilities\MiscUtility;

/**
 * Rolls settled per-sample audit files into one archive per test type per month.
 *
 * The audit archive stores one file per sample: var/audit-trail/{testKey}/{uniqueId}.csv.zst.
 * That shape is right for reading — the audit trail view asks for exactly one
 * sample and gets exactly one file — and wrong for everything else at scale. A
 * working lab accumulates one file per sample it has ever run, so the directory
 * reaches hundreds of thousands of entries and audit-trail alone reaches
 * gigabytes. Two costs follow, and neither is about the data:
 *
 *   - Block slack. A measured audit file is 2141 bytes of content occupying 4K
 *     on disk, and a sample with one revision wastes far more. Most of the
 *     gigabytes are the tail of a filesystem block, repeated per sample.
 *
 *   - Per-file cost in the backup. rsync stats every file on both ends to
 *     decide it has nothing to do. Over SMB that is a network round trip each,
 *     so an eight-hourly backup spends most of its time re-confirming that
 *     files which can no longer change still have not changed.
 *
 * Bundling addresses both at once: one archive per month per test type instead
 * of a file per sample.
 *
 * ZIP rather than tar.zst, deliberately. The reader does point lookups by
 * unique_id, and ZipArchive reads a single member by name from the central
 * directory without decompressing the archive; a solidly-compressed tar would
 * have to be unpacked in full to answer one lookup. It also keeps the archive
 * openable by any file manager, which is the property that lets an operator
 * recover a lab from a backup with no InteLIS installed. Compression stays
 * per-member, exactly as it is today with one .zst per sample, so the ratio is
 * unchanged and the win is file count and reclaimed slack.
 *
 * Only settled samples are bundled. AuditArchiveService rewrites a sample's
 * file whenever new audit rows arrive for it, so a file is mutable for as long
 * as the sample is being worked on. Bundling one of those would put the writer
 * and the bundle out of step, so a file is only eligible once it has not been
 * touched for SETTLE_DAYS. Should a bundled sample come back to life,
 * unbundleSample() lifts it out to a loose file again and the next pass
 * re-absorbs it.
 */
final class AuditBundleService
{
    /** The web server's account and group read and write a history file; nobody else does. */
    private const FILE_MODE = 0660;

    /** How many locks the history files share. */
    private const FILE_LOCKS = 64;

    /**
     * How long a sample's audit file must go untouched before it is bundled.
     *
     * Not a guess about how long a sample stays open — it is the window during
     * which a file may still be rewritten. Long enough that re-opening a
     * bundled sample is rare; short enough that the bulk of a lab's history is
     * bundled. Matches the ninety-day window the requests grid already treats
     * as "recent".
     */
    public const SETTLE_DAYS = 90;

    /**
     * Loose files moved per run.
     *
     * The first run on an existing lab has every sample it has ever recorded to
     * get through, and that is not work to do in one pass while the cron slot is
     * held and the audit view is being read. The backlog drains a chunk at a
     * time across runs, the way prune-legacy-audit-tables.php drains its own.
     */
    public const DEFAULT_BATCH = 5000;

    private const BUNDLE_PATTERN = '/^\d{4}-\d{2}\.zip$/';

    /** Its text changes each time a bundle does. */
    private const BUNDLES_CHANGED = '.bundles-changed';

    private static bool $keepOpen = false;

    /** @var array<string, array{ZipArchive, string}> the bundles that are open, and which version each one is */
    private static array $openBundles = [];

    /** @var array<string, array{string, array<string>}> the bundles of each directory, and the text of its marker */
    private static array $listed = [];

    private static function archiveRoot(): string
    {
        return VAR_PATH . '/audit-trail';
    }

    /**
     * True while the audit trail is being restored from a backup.
     *
     * restore_audit_trail in scripts/shared-functions.sh creates this marker
     * before it copies anything and removes it once the copy is complete. Until
     * then, nothing may write the audit trail: a file written now could be
     * replaced by the backup's older copy, and its rows are already gone from
     * the database. Archiving waits instead, and the rows stay in audit_log
     * until the next run after the restore.
     */
    public static function restoreInProgress(): bool
    {
        return file_exists(VAR_PATH . '/.audit-trail-restore-incomplete');
    }

    /**
     * Permission to write the audit trail, held until the returned object is
     * released. Null while a restore is in progress, and then nothing is written.
     *
     * The marker alone cannot stop a writer that had already started, which
     * could read a sample's history before the restore brought it back and
     * write over it afterwards. So every writer holds a shared lock on
     * var/.audit-trail.lock while it works, and restore_audit_trail creates
     * the marker first and then takes the lock exclusively. That waits for any
     * writer still running, and a writer that starts later either finds the
     * lock taken or sees the marker once it has the lock.
     */
    public static function writeGuard(): ?object
    {
        if (self::restoreInProgress()) {
            return null;
        }
        $path = VAR_PATH . '/.audit-trail.lock';
        $handle = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($handle !== false && !flock($handle, LOCK_SH | LOCK_NB)) {
            fclose($handle);
            return null;
        }
        if (self::restoreInProgress()) {
            if ($handle !== false) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            return null;
        }

        return new class ($handle === false ? null : $handle) {
            /** @param resource|null $handle */
            public function __construct(private $handle)
            {
            }

            public function __destruct()
            {
                if (is_resource($this->handle)) {
                    flock($this->handle, LOCK_UN);
                    fclose($this->handle);
                }
            }
        };
    }

    /**
     * Bundle settled files for every test type. Returns per-type counts.
     *
     * @param callable|null $progress Optional progress callback(string $msg).
     * @return array{bundled:int, archives:int, skipped:int, errors:int}
     */
    public static function run(?int $batch = null, ?callable $progress = null): array
    {
        $batch = $batch ?? self::DEFAULT_BATCH;
        $totals = ['bundled' => 0, 'archives' => 0, 'skipped' => 0, 'errors' => 0];

        $guard = self::writeGuard();
        if ($guard === null) {
            if ($progress !== null) {
                $progress('The audit trail is being restored; bundling waits until it finishes.');
            }
            return $totals;
        }

        $root = self::archiveRoot();
        if (!is_dir($root)) {
            return $totals;
        }

        $remaining = $batch;

        foreach (self::testTypeDirs() as $testKey => $dir) {
            if ($remaining <= 0) {
                break;
            }

            $result = self::bundleTestType($testKey, $dir, $remaining, $progress);

            $totals['bundled']  += $result['bundled'];
            $totals['archives'] += $result['archives'];
            $totals['skipped']  += $result['skipped'];
            $totals['errors']   += $result['errors'];

            $remaining -= $result['bundled'];
        }

        return $totals;
    }

    /**
     * Bundle one test type's settled files, up to $limit of them.
     *
     * @return array{bundled:int, archives:int, skipped:int, errors:int}
     */
    private static function bundleTestType(
        string $testKey,
        string $dir,
        int $limit,
        ?callable $progress = null
    ): array {
        $result = ['bundled' => 0, 'archives' => 0, 'skipped' => 0, 'errors' => 0];

        // Group by the month the file was last written, so a bundle holds one
        // month of settled history.
        $byMonth = [];
        $cutoff  = time() - (self::SETTLE_DAYS * 86400);

        foreach (self::looseFiles($dir) as $path) {
            $mtime = @filemtime($path);
            if ($mtime === false) {
                $result['errors']++;
                continue;
            }

            // Still within the window in which the writer may rewrite it.
            if ($mtime > $cutoff) {
                $result['skipped']++;
                continue;
            }

            $byMonth[date('Y-m', $mtime)][] = $path;
        }

        // Oldest month first, and filled to completion before the next is
        // started. This is about what the backup has to carry, not about tidy
        // ordering. Adding to a ZIP rewrites it, so a bundle that gains members
        // on many consecutive days is a changed file on each of those days —
        // and while rsync's delta transfer would send only the new tail over
        // SSH, it uses --whole-file for a local or mounted destination, so SMB
        // and USB re-copy the entire archive every time. Draining one month at
        // a time means each bundle is written over as few runs as possible and
        // is then never touched again.
        ksort($byMonth, SORT_STRING);

        $budget = $limit;
        foreach ($byMonth as $month => $paths) {
            if ($budget <= 0) {
                $result['skipped'] += count($paths);
                continue;
            }
            if (count($paths) > $budget) {
                // Take part of this month now and the rest next run, rather than
                // starting a second month and leaving two archives unfinished.
                $paths = array_slice($paths, 0, $budget);
            }
            $budget -= count($paths);

            $added = self::addToBundle($dir, $month, $paths);
            if ($added < 0) {
                $result['errors'] += count($paths);
                continue;
            }
            $result['bundled'] += $added;
            $result['archives']++;

            if ($progress !== null) {
                $progress(sprintf('%s/%s.zip: %d file(s) bundled', $testKey, $month, $added));
            }
        }

        return $result;
    }

    /**
     * Add files to one month's archive and delete the originals.
     *
     * Returns the number added, or -1 if the archive could not be written.
     *
     * The originals are removed only after the archive has been closed and
     * reopened and each member confirmed present. Closing is where ZipArchive
     * actually writes, so a failure at that point with the loose files already
     * gone would lose audit history that exists nowhere else — these files ARE
     * the record once prune-legacy-audit-tables.php has dropped the tables.
     */
    private static function addToBundle(string $dir, string $month, array $paths): int
    {
        $bundlePath = $dir . DIRECTORY_SEPARATOR . $month . '.zip';

        $zip = new ZipArchive();
        $flags = file_exists($bundlePath) ? 0 : ZipArchive::CREATE;
        if ($zip->open($bundlePath, $flags) !== true) {
            LoggerUtility::logError('Could not open audit bundle', ['bundle' => $bundlePath]);
            return -1;
        }

        $staged = [];
        $packed = [];
        foreach ($paths as $path) {
            $member = basename($path);

            // A member of this name may already be here: an earlier run was
            // interrupted after writing but before deleting, or this sample was
            // unbundled, edited, and has now settled again. Either way the loose
            // file is the current one and the member is stale, so it is removed
            // and re-added rather than skipped. Skipping it would delete the
            // newer loose file below and leave the stale copy as the only
            // record — the exact history loss this class exists to protect.
            if ($zip->locateName($member) !== false) {
                $zip->deleteName($member);
            }

            // Taken before the file is read, to tell below whether it changed since.
            clearstatcache(true, $path);
            $packed[$member] = self::version($path);
            if ($zip->addFile($path, $member) === false) {
                LoggerUtility::logError('Could not add file to audit bundle', [
                    'bundle' => $bundlePath,
                    'member' => $member,
                ]);
                $zip->close();
                return -1;
            }

            // Stored, not deflated. The member is already a .csv.zst or .csv.gz
            // and zstd beats what ZIP's deflate would achieve, so the members
            // keep their own compression and the archive is only a container.
            // Left to itself ZipArchive would deflate them a second time: real
            // CPU spent on bytes that are already incompressible, for a result
            // no smaller and occasionally larger.
            $zip->setCompressionName($member, ZipArchive::CM_STORE);

            $staged[$member] = $path;
        }

        if ($zip->close() !== true) {
            LoggerUtility::logError('Could not write audit bundle', ['bundle' => $bundlePath]);
            return -1;
        }

        // Reopen and confirm before deleting anything.
        $check = new ZipArchive();
        if ($check->open($bundlePath, ZipArchive::CHECKCONS) !== true) {
            LoggerUtility::logError('Audit bundle failed its consistency check', ['bundle' => $bundlePath]);
            return -1;
        }

        // A run that archives new changes keeps the bundles open. It must hear of this
        // one before a loose file goes, or it finds no history and starts a new file.
        try {
            self::publish($dir . DIRECTORY_SEPARATOR . self::BUNDLES_CHANGED, bin2hex(random_bytes(8)));
        } catch (RuntimeException $e) {
            LoggerUtility::logError('Could not mark the audit bundles as changed: ' . $e->getMessage(), ['folder' => $dir]);
            $check->close();
            return -1;
        }

        $removed = 0;
        foreach ($staged as $member => $path) {
            if ($check->locateName($member) === false) {
                LoggerUtility::logError('Audit bundle is missing a member it should hold', [
                    'bundle' => $bundlePath,
                    'member' => $member,
                ]);
                continue;
            }
            // New history may have been filed since the file was packed. Then the
            // loose file stays, and a later run packs it again.
            $fileLock = self::lockHistory(basename($dir), (string) preg_replace('/\.csv\.\w+$/', '', $member));
            clearstatcache(true, $path);
            if (self::version($path) === $packed[$member] && @unlink($path)) {
                $removed++;
            }
            $fileLock->release();
        }
        $check->close();

        return $removed;
    }

    /** Which version of a file this is: a history file is replaced whole, never changed in place. */
    private static function version(string $path): string
    {
        $stat = @stat($path);
        return $stat === false ? '' : "{$stat['ino']}:{$stat['mtime']}:{$stat['size']}";
    }

    /**
     * Waits until no other process is writing or removing this history file.
     *
     * The files share a fixed number of locks, so there is not one for each sample.
     */
    public static function lockHistory(string $folder, string $uniqueId): FileLock
    {
        $locks = VAR_PATH . '/.audit-trail-locks';
        if (!is_dir($locks)) {
            MiscUtility::makeDirectory($locks);
            // Made by root, it would refuse the web server's lock files.
            MiscUtility::giveToOwnerOf(VAR_PATH, $locks);
        }
        $path = $locks . '/' . (crc32("$folder/$uniqueId") % self::FILE_LOCKS) . '.lock';
        return FileLock::take($path, wait: true) ?? throw new RuntimeException("The lock cannot be taken: $path");
    }

    /**
     * Put a history file in place, whole and saved to the disk.
     *
     * It is written beside the old file, then moved over it, so a reader or a
     * crash finds the old file or the new one, never half of one. The name ends in
     * ".part", so nothing takes an unfinished file for a history. Hold the file's
     * lock: two writers share that name.
     *
     * Root writes here, in a folder the web server can change. Mode x makes a new
     * file or fails, so a link put in its place is never written through.
     */
    public static function publish(string $target, string $contents): void
    {
        $part = dirname($target) . DIRECTORY_SEPARATOR . '.' . basename($target) . '.part';
        // Left by a run that was cut off.
        if (is_file($part) || is_link($part)) {
            @unlink($part);
        }
        $umask = umask(~self::FILE_MODE & 0777);
        $handle = @fopen($part, 'x');
        umask($umask);
        if ($handle === false) {
            throw new RuntimeException("Could not create $part");
        }
        $saved = fwrite($handle, $contents) === strlen($contents) && fsync($handle);
        fclose($handle);
        MiscUtility::giveToOwnerOf(self::archiveRoot(), $part);
        if (!$saved || !rename($part, $target)) {
            @unlink($part);
            throw new RuntimeException("Could not save $target");
        }
        // The move itself. Not every file system can save a folder, and PHP does not
        // say whether it cannot or failed, so this one is not checked.
        $folder = @fopen(dirname($target), 'r');
        if ($folder !== false) {
            @fsync($folder);
            fclose($folder);
        }
    }

    /**
     * Lift one sample back out to a loose file so the writer can rewrite it.
     *
     * Called when audit rows arrive for a sample that has already been bundled.
     * The member is left in the archive rather than deleted: rewriting a ZIP to
     * remove one entry is expensive, the loose file takes precedence on read,
     * and the next bundling pass overwrites the stale member by name.
     *
     * Returns the loose path, or null if the sample is not in any bundle.
     *
     * @throws RuntimeException when a bundle that may hold it cannot be read. The new
     *                          changes then wait, and are not filed without the old ones.
     */
    public static function unbundleSample(string $testType, string $uniqueId): ?string
    {
        $found = self::readSample($testType, $uniqueId);
        if ($found === null) {
            return null;
        }
        $loose = implode(DIRECTORY_SEPARATOR, [self::archiveRoot(), $testType, $found['name']]);
        self::publish($loose, $found['contents']);
        return $loose;
    }

    /**
     * Read one sample's audit file out of a bundle, without unpacking the rest.
     *
     * Returns the raw (still compressed) member contents, or null when no
     * bundle holds it. The caller decompresses according to the member's own
     * extension, exactly as it would for a loose file.
     *
     * @return array{name:string, contents:string}|null
     * @throws RuntimeException when a bundle that may hold the sample, or a newer copy of it, could not be read,
     *                          or the bundles could not be listed
     */
    public static function readSample(string $testType, string $uniqueId): ?array
    {
        $unreadable = null;
        $dir = self::archiveRoot() . DIRECTORY_SEPARATOR . $testType;
        if (!is_dir($dir)) {
            return null;
        }

        // Newest bundle first: a sample that was recently active is far likelier
        // to sit in a recent month than in one years old.
        foreach (self::bundles($dir) as $bundlePath) {
            $zip = self::openBundle($bundlePath);
            if ($zip === null) {
                $unreadable = $bundlePath;
                continue;
            }

            foreach (self::memberNamesFor($uniqueId) as $member) {
                if ($zip->locateName($member) === false) {
                    continue;
                }
                // A newer bundle that cannot be opened may hold a newer copy.
                if ($unreadable !== null) {
                    break 2;
                }
                $contents = @$zip->getFromName($member);
                if ($contents === false) {
                    throw new RuntimeException("Could not read $member in audit bundle $bundlePath");
                }
                return ['name' => $member, 'contents' => $contents];
            }
        }

        if ($unreadable !== null) {
            throw new RuntimeException("Could not open audit bundle $unreadable");
        }

        return null;
    }

    /**
     * The member names a sample could be stored under.
     *
     * Which extension a file got depended on what was installed on the machine
     * when it was written, so a single directory holds both and a lookup has to
     * try each.
     */
    private static function memberNamesFor(string $uniqueId): array
    {
        return ["{$uniqueId}.csv.zst", "{$uniqueId}.csv.gz"];
    }

    /**
     * Runs $work, which reads the history of many samples, with the bundles kept open.
     *
     * Without this, each sample lists a directory of hundreds of thousands of
     * files, and opens every bundle, which reads the list of all its members.
     */
    public static function withBundlesOpen(callable $work): mixed
    {
        $before = self::$keepOpen;
        self::$keepOpen = true;
        try {
            return $work();
        } finally {
            self::$keepOpen = $before;
            self::$openBundles = [];
            self::$listed = [];
        }
    }

    private static function openBundle(string $bundlePath): ?ZipArchive
    {
        clearstatcache(true, $bundlePath);
        $version = self::version($bundlePath);
        [$zip, $opened] = self::$openBundles[$bundlePath] ?? [null, ''];
        if ($zip === null || $version !== $opened) {
            unset(self::$openBundles[$bundlePath]);
            $zip = new ZipArchive();
            if ($zip->open($bundlePath) !== true) {
                return null;
            }
            if (self::$keepOpen) {
                self::$openBundles[$bundlePath] = [$zip, $version];
            }
        }
        return $zip;
    }

    /**
     * Month archives in a directory, newest first.
     *
     * In a run that keeps them open, the directory is listed again when the
     * bundler has made or changed a bundle.
     */
    private static function bundles(string $dir): array
    {
        // Read before the directory is, so a change while it is listed is seen next time
        $marker = '';
        if (self::$keepOpen) {
            $path = $dir . DIRECTORY_SEPARATOR . self::BUNDLES_CHANGED;
            clearstatcache(true, $path);
            $marker = @file_get_contents($path);
            if ($marker === false && file_exists($path)) {
                throw new RuntimeException("Could not read $path");
            }
            $marker = (string) $marker;
        }
        if (self::$keepOpen && isset(self::$listed[$dir]) && self::$listed[$dir][0] === $marker) {
            return self::$listed[$dir][1];
        }

        $entries = @scandir($dir);
        if ($entries === false) {
            throw new RuntimeException("Could not list the audit bundles in $dir");
        }
        $found = [];
        foreach ($entries as $entry) {
            if (preg_match(self::BUNDLE_PATTERN, $entry) === 1) {
                $found[] = $dir . DIRECTORY_SEPARATOR . $entry;
            }
        }
        rsort($found, SORT_STRING);

        if (self::$keepOpen) {
            self::$listed[$dir] = [$marker, $found];
            self::$openBundles = [];
        }
        return $found;
    }

    /**
     * Per-sample audit files in a directory, bundles and dot-files excluded.
     *
     * A generator rather than a glob: the directory this walks is the one with
     * hundreds of thousands of entries in it, and building an array of every
     * path before looking at any of them is the memory spike worth avoiding.
     */
    private static function looseFiles(string $dir): Generator
    {
        $handle = @opendir($dir);
        if ($handle === false) {
            return;
        }

        try {
            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                    continue;
                }
                if (!str_ends_with($entry, '.csv.zst') && !str_ends_with($entry, '.csv.gz')) {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $entry;
                if (is_file($path)) {
                    yield $path;
                }
            }
        } finally {
            closedir($handle);
        }
    }

    /**
     * Test type directories under the archive root, keyed by test key.
     */
    private static function testTypeDirs(): array
    {
        $root = self::archiveRoot();
        $dirs = [];

        foreach ((array) @scandir($root) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $path = $root . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $dirs[$entry] = $path;
            }
        }

        return $dirs;
    }

    /**
     * Counts for reporting: loose files, bundles, and how many are settled.
     *
     * @return array{loose:int, settled:int, bundles:int}
     */
    public static function stats(): array
    {
        $out = ['loose' => 0, 'settled' => 0, 'bundles' => 0];
        $cutoff = time() - (self::SETTLE_DAYS * 86400);

        foreach (self::testTypeDirs() as $dir) {
            $out['bundles'] += count(self::bundles($dir));
            foreach (self::looseFiles($dir) as $path) {
                $out['loose']++;
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime <= $cutoff) {
                    $out['settled']++;
                }
            }
        }

        return $out;
    }
}
