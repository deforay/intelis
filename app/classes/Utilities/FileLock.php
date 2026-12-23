<?php

declare(strict_types=1);

namespace App\Utilities;

use RuntimeException;

/**
 * A lock that belongs to this process. The system releases it when the process
 * ends, however it ends, so it neither expires during a long run nor outlives it.
 *
 * Held until release() or until the object is gone.
 */
final class FileLock
{
    /** @param resource|null $handle null once released */
    private function __construct(private $handle)
    {
    }

    /**
     * @param bool $wait wait for the holder to finish, instead of returning null
     * @return ?self null when another process holds the lock
     * @throws RuntimeException when the lock cannot be used: work that needs it must not start
     */
    public static function take(string $path, bool $wait = false): ?self
    {
        // Mode x never follows a link. Whoever did not create the file (root or the
        // web server) opens it to read, which is enough to lock it.
        $umask = umask(0022);
        $handle = @fopen($path, 'x') ?: (is_link($path) ? false : @fopen($path, 'r'));
        umask($umask);
        if ($handle === false) {
            throw new RuntimeException("The lock file cannot be opened: $path");
        }
        if (!flock($handle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB, $heldByAnother)) {
            fclose($handle);
            if ($wait || !$heldByAnother) {
                throw new RuntimeException("The lock cannot be taken: $path");
            }
            return null;
        }
        return new self($handle);
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
