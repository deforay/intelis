<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\CaptchaUtility;
use PHPUnit\Framework\TestCase;

/**
 * The captcha code was 4 plain digits: 10,000 codes, drawn with no distortion.
 * A code is now 5 characters that cannot be misread as one another.
 */
final class CaptchaUtilityTest extends TestCase
{
    public function testANewCodeIsFiveCharactersThatCannotBeMisread(): void
    {
        for ($i = 0; $i < 200; $i++) {
            self::assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{5}$/', CaptchaUtility::newCode());
        }
    }

    public function testNewCodesAreNotAllDigits(): void
    {
        $codes = '';
        for ($i = 0; $i < 50; $i++) {
            $codes .= CaptchaUtility::newCode();
        }
        self::assertMatchesRegularExpression('/[A-Z]/', $codes);
    }

    public function testAGuessMatchesIgnoringCaseAndSurroundingSpaces(): void
    {
        self::assertTrue(CaptchaUtility::matches('K7MPX', 'k7mpx'));
        self::assertTrue(CaptchaUtility::matches('K7MPX', ' K7MPX '));
        self::assertFalse(CaptchaUtility::matches('K7MPX', 'K7MPY'));
    }

    public function testNoCodeMatchesNothing(): void
    {
        self::assertFalse(CaptchaUtility::matches(null, ''));
        self::assertFalse(CaptchaUtility::matches('', ''));
        self::assertFalse(CaptchaUtility::matches(null, null));
    }

    public function testAnArrayGuessNeverMatches(): void
    {
        self::assertFalse(CaptchaUtility::matches('K7MPX', ['K7MPX']));
    }
}
