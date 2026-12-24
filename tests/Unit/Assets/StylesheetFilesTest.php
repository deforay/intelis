<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A picture or font that a stylesheet names but the server does not have goes missing without an error. */
final class StylesheetFilesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function stylesheets(): iterable
    {
        foreach (glob(dirname(__DIR__, 3) . '/public/assets/css/*.css') ?: [] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('stylesheets')]
    public function testEveryNamedFileExists(string $stylesheet): void
    {
        $css = (string) file_get_contents($stylesheet);
        preg_match_all('/url\(\s*["\']?(?!data:|https?:|#)([^"\')?#]+)/', $css, $named);
        $missing = array_filter(
            array_unique($named[1]),
            static fn(string $file): bool => !is_file(dirname($stylesheet) . '/' . trim($file))
        );

        self::assertSame([], array_values($missing));
    }

    public function testThePageHasEveryWeightOfItsLetters(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__, 3) . '/public/assets/css/layout.css');

        preg_match_all(
            '/font-style: (\w+);\s+font-weight: (\d+);\s+src: [^;]*sourcesanspro\/SourceSansPro-(\w+)\.woff2\)/',
            $css,
            $faces,
            PREG_SET_ORDER
        );
        $files = [];
        foreach ($faces as [, $style, $weight, $file]) {
            $files["$weight $style"] = $file;
        }

        self::assertSame([
            '200 normal' => 'ExtraLight',
            '200 italic' => 'ExtraLightItalic',
            '300 normal' => 'Light',
            '300 italic' => 'LightItalic',
            '400 normal' => 'Regular',
            '400 italic' => 'Italic',
            '600 normal' => 'SemiBold',
            '600 italic' => 'SemiBoldItalic',
            '700 normal' => 'Bold',
            '700 italic' => 'BoldItalic',
            '900 normal' => 'Black',
            '900 italic' => 'BlackItalic',
        ], $files);
    }
}
