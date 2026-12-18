#!/usr/bin/env php
<?php

/**
 * Ensure the runtime directories the app writes to exist and are writable.
 *
 * Creates the var/* tree, upload/temp dirs, backups and configs if missing,
 * then (when run as root, e.g. from composer post-install / post-update under
 * sudo) sets owner:group to the invoking user : www-data and makes them
 * group-writable so both the CLI user and the web server can write.
 *
 * This complements the setfacl sweep in scripts/shared-functions.sh
 * (set_permissions), which only fixes permissions on paths that already exist
 * and never creates missing directories.
 *
 * Idempotent and non-fatal: it warns about anything it cannot create or chown
 * but always exits 0, so it is safe at the head of the composer hook chain.
 *
 * Usage:
 *   php bin/provision.php            create + fix permissions
 *   php bin/provision.php --dry-run  report what would change, touch nothing
 */

declare(strict_types=1);

use App\Utilities\MiscUtility;
use App\Utilities\LoggerUtility;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Output\ConsoleOutput;

$io = null;

try {
    require __DIR__ . '/lib/help.php';
    bin_help_if_requested(__FILE__);

    require_once __DIR__ . "/../bootstrap.php";

    $io = new SymfonyStyle(new ArgvInput(), new ConsoleOutput());

    if (PHP_SAPI !== 'cli') {
        $io->error("provision can only be run from the command line.");
        exit(CLI\ERROR);
    }

    $flags = array_slice($argv, 1);
    $dryRun = in_array('--dry-run', $flags, true);

    // The web server's account and group. `sudo intelis provision` names the
    // account it found, which is apache or nginx on some servers. Otherwise
    // www-data, as scripts/shared-functions.sh::set_permissions uses.
    $named = (string) getenv('INTELIS_WEB_ACCOUNT');
    $webGroup = preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $named) === 1 ? $named : 'www-data';
    $isRoot = function_exists('posix_geteuid') ? posix_geteuid() === 0 : false;
    // Owner to grant. As root (a developer's `sudo composer provision`), the
    // invoking user. Otherwise this account, which owns what it creates:
    // `sudo intelis provision` runs this as the web server's account, where
    // SUDO_USER names root.
    $self = function_exists('posix_getpwuid') && function_exists('posix_geteuid')
        ? (posix_getpwuid(posix_geteuid())['name'] ?? null)
        : null;
    $owner = $isRoot
        ? (getenv('SUDO_USER') ?: 'root')
        : ($self ?? (getenv('USER') ?: 'root'));

    // Directories the app writes to at runtime. Roots are enough — runtime code
    // lazily creates leaf subdirs (audit-trail/<type>, uploads/lab, logs/db…),
    // which succeeds once the parent exists and is group-writable. A few
    // well-known leaves are listed so they get correct ownership up front.
    $required = [
        VAR_PATH,
        CACHE_PATH,
        LOG_PATH,
        VAR_PATH . '/audit-trail',
        VAR_PATH . '/metadata',
        BACKUP_PATH,
        UPLOAD_PATH,
        VAR_PATH . '/track-api',
        TEMP_PATH,
        CONFIG_PATH,
    ];
    // De-dup while preserving order (constants can overlap in odd layouts).
    $required = array_values(array_unique($required));

    $haveGroup = function_exists('posix_getgrnam') && posix_getgrnam($webGroup) !== false;

    $io->title('Provision runtime directories');
    if ($dryRun) {
        $io->note('Dry run — nothing will be created or changed.');
    }
    // Said as one sentence about what this run will do. The previous
    // Owner/Group/As-root block listed the things it was NOT doing — "not
    // present on this host", "permissions left to..." — which reads as three
    // failures on a machine where every one of them is the normal state. A
    // developer's laptop has no www-data and a non-root run is the usual way to
    // call this; neither is a problem, and neither stops the directories being
    // created, which is the part that always happens and the part that matters.
    if (!$haveGroup) {
        $io->text([
            "Creating any missing directories, owned by <info>$owner</info>.",
            "No <info>$webGroup</info> account on this machine, which is usual off a server —"
                . ' web server ownership gets set on the hosts that have one.',
        ]);
    } elseif ($isRoot) {
        $io->text("Creating any missing directories, then setting <info>$owner:$webGroup</info> ownership and group-write.");
    } else {
        $io->text([
            "Creating any missing directories, owned by <info>$owner</info>.",
            'Folders another account owns need root: run sudo intelis provision,'
                . ' which gives them to the web server\'s account first.',
        ]);
    }

    $created = 0;
    $problems = [];

    foreach ($required as $dir) {
        $existed = is_dir($dir);

        if (!$existed) {
            if ($dryRun) {
                $io->text("  would create  <info>$dir</info>");
                $created++;
                continue;
            }
            if (!MiscUtility::makeDirectory($dir, 0770)) {
                $problems[] = "could not create $dir";
                continue;
            }
            $created++;
            $io->text("  created       <info>$dir</info>");
        }

        if ($dryRun) {
            continue;
        }

        // Group-writable so the CLI user and www-data can both write. Additive,
        // like scripts/shared-functions.sh::set_permissions (u+rwX,g+rwX):
        // "other" keeps whatever it had and is never granted anything here.
        $perms = @fileperms($dir);
        if ($perms !== false) {
            @chmod($dir, ($perms & 07777) | 0770);
        }

        // We are (usually) root here, so hand ownership to user:www-data.
        if ($isRoot) {
            if (!@chown($dir, $owner)) {
                $problems[] = "could not chown $dir to $owner";
            }
            if ($haveGroup && !@chgrp($dir, $webGroup)) {
                $problems[] = "could not chgrp $dir to $webGroup";
            }
        }

        if (!is_writable($dir)) {
            $problems[] = "$dir is not writable";
        }
    }

    // The download signing key has exactly one workable state on a server: owned
    // by the web-server account, mode 0600. DownloadTokenUtility refuses a key
    // any other account can read, so there is no group-readable middle ground,
    // and a key minted by anyone else — root, or a developer whose own composer
    // post-update touched it — is unopenable by www-data. Every export then 500s
    // on a permission-denied fopen, and the owner's own provision run sees a
    // file it can read perfectly well, which is why this checks the owner rather
    // than readability. Root hands it over; anyone else deletes it, which needs
    // only write on var/, and the next request mints a fresh one. Grants live 15
    // minutes, so a new key costs at worst a stale download link.
    $signingKey = VAR_PATH . '/download-signing.key';
    $webUid = $haveGroup && function_exists('posix_getpwnam')
        ? (posix_getpwnam($webGroup)['uid'] ?? null)
        : null;

    if ($webUid !== null && is_file($signingKey) && fileowner($signingKey) !== $webUid) {
        if ($dryRun) {
            $io->text("  would repair  <info>$signingKey</info> (not owned by $webGroup)");
        } elseif ($isRoot) {
            if (@chown($signingKey, $webGroup) && @chgrp($signingKey, $webGroup) && @chmod($signingKey, 0600)) {
                $io->text("  handed over   <info>$signingKey</info> to <info>$webGroup</info>");
            } else {
                $problems[] = "could not hand $signingKey to $webGroup";
            }
        } elseif (@unlink($signingKey)) {
            $io->text("  removed       <info>$signingKey</info> (not owned by $webGroup;"
                . ' it will be recreated on the next request)');
        } else {
            $problems[] = "$signingKey is not owned by $webGroup and could not be removed"
                . ' — downloads will keep failing until it is';
        }
    }

    if ($dryRun) {
        $io->success("Dry run complete — $created director" . ($created === 1 ? 'y' : 'ies') . " would be created.");
        exit(CLI\OK);
    }

    if ($problems !== []) {
        // Warn but never fail the hook chain — exit 0 by design.
        MiscUtility::consoleWarn(array_merge(
            ['Provisioning completed with warnings:'],
            array_map(static fn(string $p): string => "  - $p", $problems),
            $isRoot ? [] : ['Run sudo intelis provision to fix ownership.']
        ));
        LoggerUtility::logWarning('provision: completed with warnings', ['problems' => $problems]);
        exit(CLI\OK);
    }

    $io->success($created > 0
        ? "Provisioned runtime directories ($created created)."
        : "Runtime directories already in place — nothing to do.");
    exit(CLI\OK);
} catch (Throwable $e) {
    // Even on unexpected failure, don't break post-install / post-update.
    if ($io !== null) {
        MiscUtility::consoleWarn("Provision skipped: " . $e->getMessage());
    } else {
        fwrite(STDERR, "Provision skipped: " . $e->getMessage() . PHP_EOL);
    }
    LoggerUtility::logError("provision failure: " . $e->getMessage(), [
        'line' => $e->getLine(),
        'file' => $e->getFile(),
        'trace' => $e->getTraceAsString(),
    ]);
    exit(CLI\OK);
}
