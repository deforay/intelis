<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The password rule, on the server and in the pages that print it.
 */
final class PasswordRuleTest extends TestCase
{
    /** @return array<string, array{string, bool}> */
    public static function passwords(): array
    {
        return [
            'letters and a number' => ['practice1', true],
            'every allowed sign' => ['a1!@#$%^&*)(+=. _-', true],
            'long' => [str_repeat('a1', 100), true],
            'seven characters' => ['practi1', false],
            'no number' => ['practices', false],
            'no letter' => ['12345678', false],
            'only spaces' => ['          ', false],
            'a sign outside the list' => ['practice1?', false],
            'long, with a sign outside the list' => [str_repeat('a1', 100) . '?', false],
        ];
    }

    #[DataProvider('passwords')]
    public function testTheRule(string $password, bool $allowed): void
    {
        self::assertSame($allowed ? 1 : 0, preg_match(UsersService::passwordRule(), $password));
    }

    public function testThePagesPrintThisRule(): void
    {
        $pages = [
            'setup/index.php',
            'system-admin/edit-config/reset-password.php',
            'system-admin/reset-password/reset-password.php',
            'system-admin/setup/index.php',
            'users/add-user.php',
            'users/change-password.php',
            'users/edit-profile.php',
            'users/edit-user.php',
        ];
        $line = 'regex = <?= \App\Services\UsersService::passwordRule(); ?>;';
        foreach ($pages as $page) {
            $source = (string) file_get_contents(APPLICATION_PATH . '/' . $page);
            self::assertStringContainsString($line, $source, $page);
        }
    }
}
