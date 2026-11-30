<?php

declare(strict_types=1);

namespace App\Utilities;

/**
 * Turns the result-PDF reference a mail form posts back into a file that may be
 * attached, or null.
 *
 * The result mail screens generate a PDF, keep the download grant (dl1.…) the
 * generator returned in a hidden field, and post it back to be attached, at
 * once or through the temp_mail queue that bin/send-email.php works through.
 *
 * A posted value is taken only as a grant made for the signed-in user. A posted
 * path or file name is refused: it can name any file in the temporary or upload
 * folders, such as another lab's result PDF, an export or an imported result
 * file, and the form mails it to the address it names.
 *
 * The queue stores the file as base64 of its path, which only the mail sender
 * reads back (resolveQueued()). Either way the file has to exist inside the
 * temporary or upload folders.
 */
final class MailAttachmentUtility
{
    /** A value a form posted: a grant made for the signed-in user, or nothing. */
    public static function resolve(mixed $value): ?string
    {
        if (!is_string($value) || !DownloadTokenUtility::looksLikeToken(trim($value))) {
            return null;
        }
        $path = DownloadTokenUtility::resolve(trim($value));

        return $path !== null && is_file($path) && self::isInsideAllowedFolder($path) ? $path : null;
    }

    /**
     * A temp_mail.attachment value as queueValue() stored it: base64 of a path.
     * Rows queued before that may hold a bare file name inside the temporary folder.
     */
    public static function resolveQueued(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $value = trim($value);
        $decoded = base64_decode($value, true);
        $candidate = ($decoded !== false && str_contains($decoded, DIRECTORY_SEPARATOR))
            ? urldecode($decoded)
            : TEMP_PATH . DIRECTORY_SEPARATOR . basename($value);
        $path = realpath($candidate) ?: null;

        return $path !== null && is_file($path) && self::isInsideAllowedFolder($path) ? $path : null;
    }

    /**
     * The value to store in temp_mail.attachment for bin/send-email.php, or null
     * when there is nothing that may be attached.
     */
    public static function queueValue(mixed $value): ?string
    {
        $path = self::resolve($value);
        return $path === null ? null : base64_encode($path);
    }

    private static function isInsideAllowedFolder(string $path): bool
    {
        foreach (['TEMP_PATH', 'VAR_TEMP_PATH', 'UPLOAD_PATH'] as $folder) {
            $root = defined($folder) ? realpath((string) constant($folder)) : false;
            if ($root !== false && str_starts_with($path, $root . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }
        return false;
    }
}
