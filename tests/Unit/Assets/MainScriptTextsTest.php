<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use PHPUnit\Framework\TestCase;

/** The shared scripts take their translated texts from settings.js.php. A wrong name shows "undefined". */
final class MainScriptTextsTest extends TestCase
{
    public function testEveryTextOfTheMainScriptIsInTheSettings(): void
    {
        $folder = dirname(__DIR__, 3) . '/public/assets/js/';
        $main = (string) file_get_contents($folder . 'main.js');
        $scripts = $main . file_get_contents($folder . 'reserve-sample.js');
        $settings = (string) file_get_contents($folder . 'settings.js.php');
        $texts = substr($settings, (int) strpos($settings, "    'texts' => ["));
        preg_match_all("/^ {8}'(\w+)' => /m", $texts, $names);
        preg_match_all('/\bintelisSettings\.texts\.(\w+)/', $scripts, $used);

        self::assertGreaterThan(50, count($names[1]));
        self::assertSame([], array_values(array_diff($used[1], $names[1])), 'texts that do not exist');
        self::assertSame([], array_values(array_diff($names[1], $used[1])), 'texts that nothing uses');
        // A text inside a group, such as table.info
        preg_match_all('/\bintelisSettings\.texts\.(\w+)\.(\w+)\b(?!\()/', $main, $nested, PREG_SET_ORDER);
        self::assertNotSame([], $nested);
        foreach ($nested as [$path, $group, $key]) {
            $inGroup = "/^ {8}'$group' => \[\n(?: {12}.*\n)* {12}'$key' => /m";
            self::assertMatchesRegularExpression($inGroup, $texts, $path);
        }

        // Every value goes through _translate(), also in the groups for the libraries.
        preg_match_all("/=> (?!\[|_translate\(|'[^'\w]*(?:_MENU_ )?' \. _translate\().*/", $texts, $plain);
        self::assertSame([], $plain[0], 'texts that are not translated');
        self::assertDoesNotMatchRegularExpression('/_(js)?[tT]ranslate\(/', $main);
    }
}
