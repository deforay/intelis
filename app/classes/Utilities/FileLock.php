<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * A lock that belongs to this process. The system releases it when the process
 * ends, however it ends, so it neither expires during a long run nor outlives it.
 *
 * Held until release() or until the object is gone.
 */
final class FileLock
{
    /** @param resource|null $handle */
    private function __construct(private $handle)
    {
    }

    /**
     * @param bool $wait wait for the holder to finish, instead of returning null
     * @return ?self null when another process holds the lock
     */
    public static function take(string $path, bool $wait = false): ?self
    {
        // Whoever did not create the file (root or the web server) opens it to read. That is enough to lock it.
        $handle = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($handle === false) {
            // A lock file that cannot be made must not stop the work for good.
            LoggerUtility::logWarning("Working without a lock, its file cannot be opened: $path");
            return new self(null);
        }
        if (!flock($handle, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($handle);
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
