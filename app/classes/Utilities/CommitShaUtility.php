<?php

namespace App\Utilities;

/**
 * The git commit of the running code.
 *
 * Read from files only, with no cache or container, so the logger can use it
 * while either of those is broken. Remembered for the rest of the request.
 */
final class CommitShaUtility
{
    private static ?string $root = null;
    private static bool $resolved = false;
    private static ?string $sha = null;

    /**
     * The full commit SHA, or null when neither source has one:
     *   1. .git/HEAD of the install root, for git installs and dev clones.
     *   2. VERSION.txt at the install root, which scripts/upgrade.sh writes
     *      for installs made from a tarball.
     */
    public static function current(): ?string
    {
        if (!self::$resolved) {
            $root = self::$root ?? ROOT_PATH;
            self::$sha = self::fromGit($root) ?? self::fromVersionFile($root);
            self::$resolved = true;
        }
        return self::$sha;
    }

    /** The first 7 characters of current(), as the footer shows it. */
    public static function short(): ?string
    {
        $sha = self::current();
        return $sha === null ? null : substr($sha, 0, 7);
    }

    /** Tests only: read from another root, and forget the remembered SHA. */
    public static function useRoot(?string $root): void
    {
        self::$root = $root;
        self::$resolved = false;
        self::$sha = null;
    }

    private static function fromGit(string $root): ?string
    {
        $gitHead = $root . '/.git/HEAD';
        if (!is_file($gitHead) || !is_readable($gitHead)) {
            return null;
        }
        $head = trim((string) @file_get_contents($gitHead));
        // A detached HEAD holds the SHA itself.
        if (preg_match('/^[0-9a-f]{40}$/', $head)) {
            return $head;
        }
        if (!str_starts_with($head, 'ref: ')) {
            return null;
        }
        // An attached HEAD names a branch: "ref: refs/heads/<branch>".
        $ref = trim(substr($head, 5));
        $refPath = $root . '/.git/' . $ref;
        if (is_file($refPath) && is_readable($refPath)) {
            $sha = trim((string) @file_get_contents($refPath));
            if (preg_match('/^[0-9a-f]{40}$/', $sha)) {
                return $sha;
            }
        }
        // git gc moves refs into .git/packed-refs.
        $packed = $root . '/.git/packed-refs';
        if (is_file($packed) && is_readable($packed)) {
            foreach (file($packed, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (isset($line[0]) && $line[0] === '#') {
                    continue;
                }
                if (preg_match('/^([0-9a-f]{40})\s+' . preg_quote($ref, '/') . '$/', $line, $m)) {
                    return $m[1];
                }
            }
        }
        return null;
    }

    private static function fromVersionFile(string $root): ?string
    {
        $versionTxt = $root . '/VERSION.txt';
        if (!is_file($versionTxt) || !is_readable($versionTxt)) {
            return null;
        }
        $sha = trim((string) @file_get_contents($versionTxt));
        return preg_match('/^[0-9a-f]{7,40}$/', $sha) ? $sha : null;
    }
}
