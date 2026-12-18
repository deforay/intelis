<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\SystemException;
use App\Services\SecurityService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The sign-in page's count of failed attempts lives in the browser's session
 * under one key. It names no address, so a request that arrives with another
 * address, through another proxy, still finds the count.
 */
final class LoginAttemptsSessionTest extends TestCase
{
    private static function startSession(): void
    {
        ini_set('session.use_cookies', '0');
        ini_set('session.cache_limiter', '');
        session_start();
    }

    #[RunInSeparateProcess]
    public function testTenRecentFailuresLockTheSession(): void
    {
        self::startSession();
        $_SESSION[SecurityService::LOGIN_ATTEMPTS_KEY] = [
            'failedAttempts' => 10,
            'lastFailedLogin' => date('Y-m-d H:i:s', time() - 60),
        ];

        $this->expectException(SystemException::class);
        $this->expectExceptionCode(403);
        SecurityService::checkLoginAttempts();
    }

    #[RunInSeparateProcess]
    public function testTheLockEndsAfterFifteenMinutes(): void
    {
        self::startSession();
        $_SESSION[SecurityService::LOGIN_ATTEMPTS_KEY] = [
            'failedAttempts' => 10,
            'lastFailedLogin' => date('Y-m-d H:i:s', time() - 16 * 60),
        ];

        SecurityService::checkLoginAttempts();

        $this->assertSame(0, $_SESSION[SecurityService::LOGIN_ATTEMPTS_KEY]['failedAttempts']);
    }

    #[RunInSeparateProcess]
    public function testNineFailuresDoNotLock(): void
    {
        self::startSession();
        $_SESSION[SecurityService::LOGIN_ATTEMPTS_KEY] = [
            'failedAttempts' => 9,
            'lastFailedLogin' => date('Y-m-d H:i:s', time() - 60),
        ];

        SecurityService::checkLoginAttempts();

        $this->assertSame(9, $_SESSION[SecurityService::LOGIN_ATTEMPTS_KEY]['failedAttempts']);
    }
}
