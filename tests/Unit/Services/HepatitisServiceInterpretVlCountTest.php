<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\HepatitisService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * The Rwanda DHIS2 send compared the stored count with 20 as text, so "< 15"
 * went to DHIS2 as Detected and "1,500" as Not Detected.
 */
final class HepatitisServiceInterpretVlCountTest extends TestCase
{
    /** @return iterable<string, array{mixed, string}> */
    public static function counts(): iterable
    {
        yield 'a number' => [1500, 'Detected'];
        yield 'thousands commas' => ['1,500', 'Detected'];
        yield 'below a limit not in the suppressed list' => ['< 15', 'Not Detected'];
        yield 'below 20' => ['< 20', 'Not Detected'];
        yield 'above, with an exponent' => ['>1.7E+08', 'Detected'];
        yield 'a suppressed word' => ['Target Not Detected', 'Not Detected'];
        yield '20 is not above 20' => ['20', 'Not Detected'];
        yield '21' => ['21', 'Detected'];
        yield 'empty' => ['', ''];
        yield 'no number' => ['Invalid', ''];
        yield 'what the send turns a suppressed value into' => [10, 'Not Detected'];
    }

    #[DataProvider('counts')]
    public function testACountIsReadAsANumber(mixed $count, string $expected): void
    {
        $service = (new ReflectionClass(HepatitisService::class))->newInstanceWithoutConstructor();

        self::assertSame($expected, $service->interpretVlCount($count));
    }
}
