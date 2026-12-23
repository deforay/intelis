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
        // Mode x never follows a link. A file root makes goes to the web server's
        // account, so both can open it. Opening it to read is enough to lock it.
        $umask = umask(0027);
        $handle = @fopen($path, 'x');
        umask($umask);
        if ($handle !== false) {
            MiscUtility::giveToOwnerOf(dirname($path), $path);
        } elseif (!is_link($path)) {
            $handle = @fopen($path, 'r');
        }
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
