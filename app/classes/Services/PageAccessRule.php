<?php

declare(strict_types=1);

namespace App\Services;

/**
 * The stricter ACL rule for pages the browser calls without opening them.
 *
 * Today AclMiddleware lets in any request that carries the AJAX header, or a
 * Referer naming a page the user may open. The client sets both headers, so
 * any signed-in user can call any helper. This rule decides from server-side
 * facts only:
 *
 * 1. A user with role 1 may call anything.
 * 2. A user may call a page they hold the privilege of.
 * 3. A page with a privilege of its own is refused to anyone else.
 * 4. A page in OPEN_PATHS may be called by any signed-in user.
 * 5. A page may be called by a user who may call one of its callers: the
 *    files whose source names it (see PageCallerScanner).
 * 6. Otherwise a page may be called by a user who holds a privilege in the
 *    same folder. This is the coarse fallback for helpers the scan cannot
 *    link to their page, such as forms loaded through a variable path.
 *
 * Nothing is refused by this rule yet: AclMiddleware only logs where it
 * differs from what the headers let in.
 */
final class PageAccessRule
{
    public const OWN = 'own';
    public const OPEN = 'open';
    public const CALLER = 'caller';
    public const FOLDER = 'folder';
    public const DENY = 'deny';

    /**
     * Pages any signed-in user may call, with no caller the scan can find.
     *
     * @var list<string>
     */
    public const OPEN_PATHS = [
        '/error/401.php',
        '/error/404.php',
        '/error/error.php',
    ];

    private const MAX_DEPTH = 6;

    /**
     * @param array<string, list<string>> $callers page => files that name it
     * @param array<string, true> $privilegedPaths every page with a privilege of its own, shared ones included
     */
    public function __construct(
        private readonly array $callers,
        private readonly array $privilegedPaths
    ) {
    }

    /**
     * Which step of the rule lets the user call $path, or DENY.
     *
     * @param array<array-key, mixed> $userPrivileges the session privilege map
     */
    public function verdict(string $path, array $userPrivileges, int $roleId): string
    {
        if ($roleId === 1) {
            return self::OWN;
        }
        $path = self::pathOnly($path);
        $held = self::heldPaths($userPrivileges);

        $memo = [];
        if ($this->mayCall($path, $held, 0, $memo)) {
            return $memo[$path];
        }

        $folder = dirname($path);
        foreach (array_keys($held) as $heldPath) {
            if (dirname($heldPath) === $folder && !isset($this->privilegedPaths[$path])) {
                return self::FOLDER;
            }
        }
        return self::DENY;
    }

    /**
     * @param array<string, true> $held
     * @param array<string, string|false> $memo path => verdict, false while being decided
     */
    private function mayCall(string $path, array $held, int $depth, array &$memo): bool
    {
        if (array_key_exists($path, $memo)) {
            return $memo[$path] !== false && $memo[$path] !== self::DENY;
        }
        if (isset($held[$path])) {
            $memo[$path] = self::OWN;
            return true;
        }
        if (isset($this->privilegedPaths[$path])) {
            $memo[$path] = self::DENY;
            return false;
        }
        if (in_array($path, self::OPEN_PATHS, true)) {
            $memo[$path] = self::OPEN;
            return true;
        }
        if ($depth >= self::MAX_DEPTH) {
            return false;
        }

        $memo[$path] = false;
        foreach ($this->callers[$path] ?? [] as $caller) {
            if ($this->mayCall($caller, $held, $depth + 1, $memo)) {
                $memo[$path] = self::CALLER;
                return true;
            }
        }
        $memo[$path] = self::DENY;
        return false;
    }

    /**
     * The full paths in the session privilege map. The map also holds bare
     * file names and query-string variants: neither counts here.
     *
     * @param array<array-key, mixed> $userPrivileges
     * @return array<string, true>
     */
    private static function heldPaths(array $userPrivileges): array
    {
        $held = [];
        foreach (array_keys($userPrivileges) as $name) {
            $name = (string) $name;
            if (str_starts_with($name, '/')) {
                $held[self::pathOnly($name)] = true;
            }
        }
        return $held;
    }

    private static function pathOnly(string $path): string
    {
        $only = strtok($path, '?#');
        return $only === false || $only === '' ? '/' : $only;
    }
}
