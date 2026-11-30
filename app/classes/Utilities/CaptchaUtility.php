<?php

namespace App\Utilities;

use Gregwar\Captcha\CaptchaBuilder;

final class CaptchaUtility
{
    /** Letters and digits that cannot be misread as one another: no 0/O, 1/I/L. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    private const LENGTH = 5;

    /** A new code: 5 characters from 31, about 28.6 million codes. */
    public static function newCode(): string
    {
        $code = '';
        $last = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }
        return $code;
    }

    /**
     * Whether a typed guess is the code. Case and surrounding spaces do not count.
     * A missing code never matches: a session that never drew an image has none.
     */
    public static function matches(?string $code, mixed $guess): bool
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '' || !is_scalar($guess)) {
            return false;
        }
        return hash_equals($code, strtoupper(trim((string) $guess)));
    }

    public function getCaptcha(): void
    {
        //if it is development environment, then let us keep it simple
        $phrase = APPLICATION_ENV == "development" ? "zaq" : self::newCode();

        $builder = new CaptchaBuilder($phrase);
        $builder->setDistortion(true);
        $builder->build(200, 70);

        $_SESSION['captchaCode'] = $phrase;

        header('Content-type: image/jpeg');
        $builder->output();
    }
}
