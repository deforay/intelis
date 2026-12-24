<?php

declare(strict_types=1);

namespace App\Utilities;

/** The address a page loads a stylesheet or a script from. Pages call _asset(). */
final class AssetUtility
{
    /**
     * The path, with the time the file changed, so browsers fetch it again after
     * an update. A path with no file comes back as it is.
     *
     * @param string $path the readable file, such as /assets/css/style.css
     * @param bool $small whether to send the small copy, style.min.css, when there
     *                    is one. bin/build/minify-assets.php makes it.
     */
    public static function url(string $path, string $webRoot, bool $small): string
    {
        $path = '/' . ltrim($path, '/');
        if ($small && !str_contains($path, '.min.')) {
            $copy = (string) preg_replace('/\.(css|js)$/', '.min.$1', $path);
            $path = is_file($webRoot . $copy) ? $copy : $path;
        }

        return is_file($webRoot . $path) ? "$path?v=" . filemtime($webRoot . $path) : $path;
    }
}
