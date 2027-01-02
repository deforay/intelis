<?php

declare(strict_types=1);

namespace App\Services;

use App\HttpHandlers\Api\V2\VerifyLoginHandler;

/**
 * The code that signs an InteLIS user in to Recency without a password.
 *
 * Recency starts the sign-in and sends a random state, which only the user's
 * browser session there knows. The code holds that state, the login ID and the
 * time, so it works once, in that browser, and for two minutes.
 */
final class RecencySignInCode
{
    /** Whether this install links to Recency and shares a key with it. */
    public static function isSetUp(array $recency): bool
    {
        return ($recency['crosslogin'] ?? false) === true
            && !empty($recency['url'])
            && strlen((string) ($recency['authKey'] ?? '')) >= VerifyLoginHandler::MIN_KEY_LENGTH;
    }

    /** The Recency page that starts the sign-in, or ends it when given a code. */
    public static function address(array $recency, ?string $code = null): string
    {
        return rtrim((string) $recency['url'], '/') . '/login/intelis'
            . ($code === null ? '' : '?code=' . rawurlencode($code));
    }

    public static function isState(mixed $state): bool
    {
        return is_string($state) && preg_match('/^[0-9a-f]{32}$/D', $state) === 1;
    }

    public static function create(array $recency, string $loginId, string $state): string
    {
        // Not the key itself: another use of the shared key must not make a valid code
        $key = hash_hkdf('sha256', (string) $recency['authKey'], 32, 'recency-sign-in');
        return CommonService::encryptOrFail(
            json_encode(['loginId' => $loginId, 'state' => $state, 'time' => time()], JSON_THROW_ON_ERROR),
            $key
        );
    }
}
