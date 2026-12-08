<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\SingleLineText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pasted one-line values lose their tabs, line breaks and invisible
 * characters, and keep their letters, accents and punctuation.
 */
final class SingleLineTextTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function pasted(): array
    {
        return [
            'tab and line breaks become one space' => ["Lab\tData\r\n Manager", 'Lab Data Manager'],
            'non-breaking and narrow spaces become spaces' => ["Lab\u{00A0}Data\u{202F}Manager", 'Lab Data Manager'],
            'zero-width space inside a word removed' => ["Mana\u{200B}ger", 'Manager'],
            'byte order mark and direction marks removed' => ["\u{FEFF}\u{200E}Amina\u{200F}", 'Amina'],
            'control characters removed' => ["Ami\x07na\x00", 'Amina'],
            'soft hyphen removed' => ["Infir\u{00AD}mière", 'Infirmière'],
            'ends trimmed, runs of spaces collapsed' => ["  Jean   Paul  ", 'Jean Paul'],
            'accents, scripts and punctuation kept' => ["O'Brien-Núñez, Ж 李", "O'Brien-Núñez, Ж 李"],
            'saved entity left alone' => ['Lab &amp; Admin', 'Lab &amp; Admin'],
            'invalid UTF-8 does not empty the value' => ["Ami\xC3na", 'Ami?na'],
        ];
    }

    #[DataProvider('pasted')]
    public function testPastedTextIsCleaned(string $pasted, string $saved): void
    {
        self::assertSame($saved, SingleLineText::clean($pasted));
    }

    public function testNullIsEmpty(): void
    {
        self::assertSame('', SingleLineText::clean(null));
    }
}
