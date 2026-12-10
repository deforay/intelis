<?php

namespace App\Utilities;

/**
 * Pages whose file was renamed, read from app/system/renamed-pages.php.
 *
 * Paths start at the app folder ("/roles/add-role.php") and carry no query
 * string.
 */
final class RenamedPages
{
    /** @var array<string, string>|null old path => new path */
    private static ?array $map = null;

    /** @var array<string, list<string>>|null new path => every old path */
    private static ?array $previous = null;

    /** Tests point this at their own map. */
    public static ?string $file = null;

    /** @return array<string, string> old path => new path */
    public static function all(): array
    {
        if (self::$map === null) {
            $file = self::$file ?? APPLICATION_PATH . '/system/renamed-pages.php';
            $map = is_file($file) ? require $file : [];
            self::$map = is_array($map) ? $map : [];
        }
        return self::$map;
    }

    /** The path a renamed page has now, or null if it was not renamed. */
    public static function currentPath(string $path): ?string
    {
        $map = self::all();
        $seen = [];
        $current = null;
        // A page renamed twice is followed to its last name. $seen stops a loop.
        while (isset($map[$path]) && !isset($seen[$path])) {
            $seen[$path] = true;
            $current = $path = $map[$path];
        }
        return $current;
    }

    /**
     * A link with a renamed page's path replaced by its current path, query
     * kept. Menus are read into the session at sign-in and stay in the
     * database until the upgrade's migration runs, so they can still hold old
     * paths; drawn through this, they still link to, and highlight on, the
     * page that is there now.
     */
    public static function currentLink(string $link): string
    {
        $queryAt = strcspn($link, '?#');
        $current = self::currentPath(substr($link, 0, $queryAt));
        return $current === null ? $link : $current . substr($link, $queryAt);
    }

    /** @return list<string> every earlier path of a page, nearest first */
    public static function previousPaths(string $path): array
    {
        if (self::$previous === null) {
            self::$previous = [];
            foreach (self::all() as $old => $new) {
                self::$previous[$new][] = $old;
            }
        }
        $found = [];
        $queue = [$path];
        while ($queue !== []) {
            foreach (self::$previous[array_shift($queue)] ?? [] as $old) {
                if (!in_array($old, $found, true) && $old !== $path) {
                    $found[] = $old;
                    $queue[] = $old;
                }
            }
        }
        return $found;
    }

    public static function reset(): void
    {
        self::$map = self::$previous = null;
    }
}
