<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\HoverCard;
use PHPUnit\Framework\TestCase;

final class HoverCardTest extends TestCase
{
    public function testTheLabelAndTheValueOfALineAreApart(): void
    {
        $card = self::card(HoverCard::lines(['Created On : 29-Dec-2026 11:24', 'Note : a : b', 'A line of its own']));
        self::assertSame(
            [['Created On', '29-Dec-2026 11:24'], ['Note', 'a : b'], ['A line of its own']],
            $card['rows']
        );
    }

    public function testALineWithoutAValueIsLeftOut(): void
    {
        $card = self::card(HoverCard::lines(['Last Modified By : ', 'Batch Code : 0', '', null]));
        self::assertSame([['Batch Code', '0']], $card['rows']);
        self::assertSame('', HoverCard::lines(['Last Modified By : ', ' ']));
        self::assertSame('', HoverCard::table(['Changed On'], []));
    }

    public function testATableKeepsItsEmptyCells(): void
    {
        $card = self::card(HoverCard::table(['Changed From', 'Changed To'], [[null, '&lt; 40']]));
        self::assertSame(['Changed From', 'Changed To'], $card['head']);
        self::assertSame([['', '< 40']], $card['rows']);
    }

    public function testAValueCannotCloseTheAttribute(): void
    {
        $value = '"><img src=x onerror=alert(1)>\'';
        $html = HoverCard::lines(["Batch Code : $value"]);
        self::assertStringNotContainsString('<', $html);
        self::assertSame([['Batch Code', $value]], self::card($html)['rows']);
    }

    /** What the browser reads from the attribute. */
    private static function card(string $attributes): array
    {
        self::assertSame(1, preg_match('/^ tabindex="0" data-card="([^"]*)"$/', $attributes, $match));
        return json_decode(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'), true, 512, JSON_THROW_ON_ERROR);
    }
}
