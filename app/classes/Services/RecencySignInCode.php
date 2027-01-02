<?php

declare(strict_types=1);

namespace App\Services;

use App\HttpHandlers\Api\V2\VerifyLoginHandler;

/**
 * The codes that sign a user in to Recency from InteLIS, and back, without a password.
 *
 * The app that signs the user in starts, and sends a random state, which only the
 * user's browser session there knows. The code holds that state and the time, so it
 * works once, in that browser, and for two minutes.
 *
 * Recency cannot name the user it sends. It hands back the pass that InteLIS gave it
 * for that user, so the shared key alone opens no InteLIS account.
 */
final class RecencySignInCode
{
    public const int CODE_SECONDS = 120;

    /** How long Recency can open InteLIS for a user after the user typed the password. */
    public const int PASS_SECONDS = 43200;

    /** Whether this install links to Recency and shares a key with it. */
    public static function isSetUp(array $recency): bool
    {
        return ($recency['crosslogin'] ?? false) === true
            && !empty($recency['url'])
            && strlen((string) ($recency['authKey'] ?? '')) >= VerifyLoginHandler::MIN_KEY_LENGTH;
    }

    /**
     * Whether a new password still goes to Recency, as before the codes. Only with a usable
     * salt: without one, encrypt() returns the password as it is, and it would be sent so.
     */
    public static function sendsPasswords(array $recency): bool
    {
        return !empty($recency['crosslogin']) && !empty($recency['url'])
            && strlen((string) base64_decode((string) ($recency['crossloginSalt'] ?? '')))
                === SODIUM_CRYPTO_SECRETBOX_KEYBYTES;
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

    /** The Recency page that answers with a code for this state. */
    public static function requestAddress(array $recency, string $state): string
    {
        return rtrim((string) $recency['url'], '/') . '/login/to-intelis?state=' . $state;
    }

    /**
     * Says that this user typed the right password at this time. Signed with the saved
     * password hash, which never leaves InteLIS, so a new password ends it.
     */
    public static function pass(string $userId, string $passwordHash, int $time): string
    {
        // Not a dot: (int) would read a hash such as 14e1... as a part of the number
        return $time . ':' . hash_hmac('sha256', "recency-pass\n$time\n$userId", $passwordHash) . ':' . $userId;
    }

    /** The pass of a user who typed the password now, or null where the link is off. */
    public static function passFor(
        UsersService $users,
        DatabaseService $db,
        array $recency,
        string $userId,
        string $password
    ): ?string {
        if (!self::isSetUp($recency)) {
            return null;
        }
        // Read again, because the password check can save a new hash of the same password.
        // Checked again, because somebody can have set another password in the meantime.
        $user = $db->rawQueryOne('SELECT login_id, password FROM user_details WHERE user_id = ?', [$userId]);
        $hash = (string) ($user['password'] ?? '');
        return $users->passwordVerify((string) ($user['login_id'] ?? ''), $password, $hash, $userId, false)
            ? self::pass($userId, $hash, time())
            : null;
    }

    /** Whether the pass is from the last 12 hours and the password is still the same. */
    public static function isGood(string $pass, string $userId, string $passwordHash): bool
    {
        $time = (int) $pass;
        $age = time() - $time;
        return $age >= 0 && $age <= self::PASS_SECONDS && $passwordHash !== ''
            && hash_equals(self::pass($userId, $passwordHash, $time), $pass);
    }

    /**
     * The pass in a code from Recency and the user it names, or null. Only user() says
     * whether the pass is good.
     *
     * @return array{pass: string, userId: string}|null
     */
    public static function open(array $recency, mixed $code, mixed $state): ?array
    {
        if (!self::isSetUp($recency) || !is_string($code) || !self::isState($state)) {
            return null;
        }
        $key = hash_hkdf('sha256', (string) $recency['authKey'], 32, 'intelis-sign-in');
        $data = json_decode(CommonService::decrypt($code, $key), true);
        $isValid = is_array($data)
            && is_string($data['state'] ?? null) && hash_equals($state, $data['state'])
            && is_int($data['time'] ?? null) && abs(time() - $data['time']) <= self::CODE_SECONDS
            && is_string($data['pass'] ?? null)
            && preg_match('/^\d{1,12}:[0-9a-f]{64}:(.+)$/Ds', $data['pass'], $found) === 1;
        return $isValid ? ['pass' => $data['pass'], 'userId' => $found[1]] : null;
    }

    /**
     * The active user of a good pass, or null.
     *
     * @param array{pass: string, userId: string} $opened from open()
     * @return array<string, mixed>|null the row of user_details with its role
     */
    public static function user(DatabaseService $db, array $opened): ?array
    {
        $user = $db->rawQueryOne(
            "SELECT * FROM user_details as ud
                INNER JOIN roles as r ON ud.role_id=r.role_id
                WHERE ud.user_id = ? AND ud.status = 'active'",
            [$opened['userId']]
        );
        return !empty($user) && self::isGood($opened['pass'], (string) $user['user_id'], (string) $user['password'])
            ? $user
            : null;
    }

    public static function create(array $recency, string $loginId, string $state, ?string $pass): string
    {
        // Not the key itself: another use of the shared key must not make a valid code
        $key = hash_hkdf('sha256', (string) $recency['authKey'], 32, 'recency-sign-in');
        return CommonService::encryptOrFail(
            json_encode(
                ['loginId' => $loginId, 'state' => $state, 'time' => time(), 'pass' => $pass],
                JSON_THROW_ON_ERROR
            ),
            $key
        );
    }
}
