#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * bin/lib/help.php — zero-dependency `--help` helper and the bin/ script index.
 *
 * Scripts call `bin_help_if_requested(__FILE__)` BEFORE bootstrap so `--help`
 * keeps working even when the DB / env / vendor is broken. It prints the
 * script's leading comment (a /** ... *\/ docblock or a run of // lines) and
 * exits 0.
 *
 * Usage in a script:
 *
 *   require __DIR__ . '/lib/help.php';
 *   bin_help_if_requested(__FILE__);
 *   require_once __DIR__ . '/../bootstrap.php';
 *
 * The index (categories, which script is in which, and how a summary is read)
 * lives here rather than in bin/help.php, so tests/Unit/DevTools/BinScriptsTest.php
 * can check it without running the lister. See bin/README.md.
 */

function bin_help_if_requested(string $file, ?array $argv = null): void
{
    $argv ??= $GLOBALS['argv'] ?? [];
    foreach ($argv as $a) {
        if ($a === '--help' || $a === '-h') {
            echo bin_extract_docblock($file) . "\n";
            exit(0);
        }
    }
}

/**
 * The leading comment of a script, as text: a /** ... *\/ docblock or a run of
 * // lines, whichever comes first after the shebang, `<?php`, `declare` and
 * `namespace`. Only the LEADING comment: a later `/** @var Foo $x *\/` type
 * hint is not the script's description.
 */
function bin_extract_docblock(string $file): string
{
    $lines = bin_help_leading_comment($file);

    return $lines === [] ? basename($file) . ' — (no description)' : trim(implode("\n", $lines));
}

/**
 * The leading comment's lines, comment markers removed, blank lines kept.
 *
 * @return list<string>
 */
function bin_help_leading_comment(string $file): array
{
    $src = @file($file, FILE_IGNORE_NEW_LINES);
    if ($src === false) {
        return [];
    }

    $out = [];
    $mode = null; // null until a comment starts: 'doc' or 'slashes'
    foreach ($src as $i => $line) {
        $trim = trim($line);

        if ($mode === null) {
            $preamble = ($i === 0 && str_starts_with($trim, '#!')) || $trim === ''
                || str_starts_with($trim, '<?php') || str_starts_with($trim, 'declare(')
                || str_starts_with($trim, 'namespace ');
            if ($preamble) {
                continue;
            }
            if (str_starts_with($trim, '/**')) {
                $inner = trim(substr($trim, 3));
                if (str_ends_with($inner, '*/')) {
                    $inner = trim(substr($inner, 0, -2));
                    return ($inner === '' || str_starts_with($inner, '@')) ? [] : [$inner];
                }
                $mode = 'doc';
                if ($inner !== '') {
                    $out[] = $inner;
                }
                continue;
            }
            if (str_starts_with($trim, '//')) {
                $mode = 'slashes';
            } else {
                return [];
            }
        }

        if ($mode === 'doc') {
            if (str_contains($trim, '*/')) {
                $last = trim((string) preg_replace('#^\*\s?#', '', trim(substr($trim, 0, (int) strpos($trim, '*/')))));
                if ($last !== '') {
                    $out[] = $last;
                }
                break;
            }
            $out[] = (string) preg_replace('/^\s*\*\s?/', '', $line);
            continue;
        }

        // A run of // lines ends at the first line that is not one.
        if (!str_starts_with($trim, '//')) {
            break;
        }
        $out[] = (string) preg_replace('#^//\s?#', '', $trim);
    }

    return $out;
}

/**
 * The first useful line of a script's leading comment, for the index. A line
 * that only names the script (`bin/foo.php`) is skipped, and a `bin/foo.php —`
 * prefix is dropped.
 */
function bin_help_summary(string $file): string
{
    foreach (bin_help_leading_comment($file) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '@')) {
            continue;
        }
        $line = (string) preg_replace('#^bin/[a-z0-9/.-]+\s+[—:-]\s*#u', '', $line);
        if (preg_match('#^bin/[a-z0-9/.-]+\.php\s*$#u', $line)) {
            continue;
        }
        if ($line !== '') {
            return $line;
        }
    }

    return '';
}

/** Subdirectories of bin/ whose scripts are indexed. */
function bin_help_subdirs(): array
{
    return ['setup', 'smart-connect', 'tb', 'external', 'build', 'dev'];
}

/**
 * Every indexed PHP script, as a path relative to bin/, sorted.
 *
 * @return list<string>
 */
function bin_help_scripts(string $binDir): array
{
    $scripts = [];
    foreach (scandir($binDir) ?: [] as $entry) {
        $path = $binDir . '/' . $entry;
        if (is_file($path) && str_ends_with($entry, '.php')) {
            $scripts[] = $entry;
        } elseif (is_dir($path) && in_array($entry, bin_help_subdirs(), true)) {
            foreach (scandir($path) ?: [] as $sub) {
                if (is_file($path . '/' . $sub) && str_ends_with($sub, '.php')) {
                    $scripts[] = $entry . '/' . $sub;
                }
            }
        }
    }
    sort($scripts);

    return $scripts;
}

/**
 * Category → display order. Lower number = earlier in output.
 *
 * @return array<string, int>
 */
function bin_help_categories(): array
{
    return [
        'Scheduled (cron)' => 10,
        'Sync & remote' => 20,
        'Setup & install' => 30,
        'Database & migrations' => 40,
        'Maintenance' => 50,
        'Admin one-shots' => 60,
        'Ops' => 70,
        'Subsystems' => 80,
        'Build & release' => 85,
        'Dev tools' => 87,
        'Help' => 90,
    ];
}

/**
 * Script path (relative to bin/) → category. Every script is listed:
 * BinScriptsTest fails on one that is missing, and on an entry whose script
 * is gone.
 *
 * @return array<string, string>
 */
function bin_help_category_map(): array
{
    return [
        // Scheduled (cron): automation, see sys/cron/ScheduledTasks.php.
        'housekeeping.php' => 'Scheduled (cron)',
        'scheduled-task.php' => 'Scheduled (cron)',
        'sample-code-generator.php' => 'Scheduled (cron)',
        'backup-configs.php' => 'Scheduled (cron)',
        'update-sample-status.php' => 'Scheduled (cron)',
        'update-vl-suppression.php' => 'Scheduled (cron)',
        'prune-remote-commands.php' => 'Scheduled (cron)',
        'sync-interface-sqlite-mysql.php' => 'Scheduled (cron)',
        'interface.php' => 'Scheduled (cron)',
        'run-jobs.php' => 'Scheduled (cron)',
        'flag-data-issues.php' => 'Scheduled (cron)',
        'apply-rejection-reason-map.php' => 'Scheduled (cron)',

        // Sync & remote (STS connectivity).
        'token.php' => 'Sync & remote',

        // Setup & install.
        'provision.php' => 'Setup & install',
        'backup-key.php' => 'Setup & install',
        'setup/setup-sts.php' => 'Setup & install',
        'setup/setup-interface.php' => 'Setup & install',
        'setup/system-admin.php' => 'Setup & install',
        'setup/update-privileges.php' => 'Setup & install',
        'setup/encryption-key.php' => 'Setup & install',
        'setup/fix-app-menu.php' => 'Setup & install',
        'setup/fix-settings.php' => 'Setup & install',
        'setup/regenerate-audit-triggers.php' => 'Setup & install',
        'setup/change-db-collation.php' => 'Setup & install',

        // Database & migrations.
        'migrate.php' => 'Database & migrations',
        'heal-schema.php' => 'Database & migrations',
        'run-once-pending.php' => 'Database & migrations',
        'duplicate-indexes.php' => 'Database & migrations',
        'reset-seq.php' => 'Database & migrations',
        'interface-migrate.php' => 'Database & migrations',

        // Maintenance / retention / repair.
        'clear-logs.php' => 'Maintenance',
        'vl-recompute-derived.php' => 'Maintenance',

        // Admin one-shots.
        'create-api-user.php' => 'Admin one-shots',
        'reset-user-password.php' => 'Admin one-shots',
        'send-email.php' => 'Admin one-shots',
        'geocode-facilities.php' => 'Admin one-shots',
        'backup-key-admin.php' => 'Admin one-shots',

        // Ops: is this instance well?
        'health.php' => 'Ops',
        'check-mail-server.php' => 'Ops',
        'preflight.php' => 'Ops',
        'scan.php' => 'Ops',
        'httpd-graceful.php' => 'Ops',
        'interface-api.php' => 'Ops',

        // Subsystems: machine-invoked (hidden by default).
        'smart-connect/sync.php' => 'Subsystems',
        'referrals.php' => 'Subsystems',
        'external/results.php' => 'Subsystems',
        'export-worker.php' => 'Subsystems',

        // Build / release / quality checks (hidden by default).
        'build/generate-version.php' => 'Build & release',
        'build/generate-page-callers.php' => 'Build & release',
        'build/qc.php' => 'Build & release',
        'build/setup-tests.php' => 'Build & release',
        'build/check-vendor.php' => 'Build & release',
        'build/check-di.php' => 'Build & release',
        'build/check-count-invariants.php' => 'Build & release',
        'build/check-interface-seed.php' => 'Build & release',
        'build/check-query-builder.php' => 'Build & release',
        'build/check-repository-boundaries.php' => 'Build & release',
        'build/check-sample-links.php' => 'Build & release',
        'build/check-asset-links.php' => 'Build & release',
        'build/minify-assets.php' => 'Build & release',
        'build/check-page-rethrows.php' => 'Build & release',
        'build/check-spreadsheet-cells.php' => 'Build & release',
        'build/check-invariants.php' => 'Build & release',
        'build/check-request-output-escaping.php' => 'Build & release',
        'build/check-schema-drift.php' => 'Build & release',
        'build/check-shell-loaders.php' => 'Build & release',
        'build/check-sql-value-safety.php' => 'Build & release',
        'build/check-versions.php' => 'Build & release',
        'build/check-sync-ownership.php' => 'Build & release',
        'build/ship-release.php' => 'Build & release',
        'build/publish-release.php' => 'Build & release',
        'guard-composer-update.php' => 'Build & release',

        // Dev tools (hidden by default; dev machines only).
        'dev/switch-mode.php' => 'Dev tools',
        'dev/regenerate-init-sql.php' => 'Dev tools',
        'dev/bump-shared-fn-version.php' => 'Dev tools',
        'dev/rename-pages.php' => 'Dev tools',
        'dev/integration-shards.php' => 'Dev tools',

        // Help.
        'help.php' => 'Help',
    ];
}
