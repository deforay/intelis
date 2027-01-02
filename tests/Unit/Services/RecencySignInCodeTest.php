<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\RecencySignInCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The pass for Recency, and the older way: a new password goes there only encrypted. */
final class RecencySignInCodeTest extends TestCase
{
    /** About one hash in 25 starts like the end of a number, such as 14e1. */
    public function testEveryPassOfTheLastHoursIsGood(): void
    {
        $now = time();
        for ($age = 0; $age < 5000; $age++) {
            $pass = RecencySignInCode::pass('u-1', 'saved-hash', $now - $age);
            self::assertTrue(RecencySignInCode::isGood($pass, 'u-1', 'saved-hash'), $pass);
        }
    }

    #[DataProvider('settings')]
    public function testAPasswordIsSentOnlyWithAUsableSalt(array $change, bool $sends): void
    {
        $recency = $change + [
            'crosslogin' => true,
            'url' => 'https://recency.example.org',
            'crossloginSalt' => base64_encode(str_repeat('k', 32)),
        ];

        self::assertSame($sends, RecencySignInCode::sendsPasswords($recency));
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function settings(): array
    {
        return [
            'as before' => [[], true],
            'new install without a salt' => [['crossloginSalt' => ''], false],
            'text of the old example file' => [['crossloginSalt' => 'VALID LIBSODIUM KEY'], false],
            'link off' => [['crosslogin' => false], false],
            'no address' => [['url' => ''], false],
        ];
    }

    public function testEveryPageThatSendsAPasswordAsksFirst(): void
    {
        $pages = [];
        foreach (glob(ROOT_PATH . '/app/users/*.php') ?: [] as $file) {
            $source = (string) file_get_contents($file);
            if (str_contains($source, '/api/update-password')) {
                $pages[basename($file)] = preg_match('/(if \(|&& )RecencySignInCode::sendsPasswords\(/', $source) === 1;
            }
        }

        self::assertSame([
            'change-password-helper.php' => true,
            'edit-profile-helper.php' => true,
            'edit-user-helper.php' => true,
        ], $pages);
    }
}
