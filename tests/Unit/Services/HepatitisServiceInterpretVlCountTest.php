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

        // Forms stored in the Rwanda data.
        yield 'unit, upper case' => ['61100 IU/ML', 'Detected'];
        yield 'exponent with unit' => ['6.23E+4 IU/ML', 'Detected'];
        yield 'unit with no space' => ['582IU/mL', 'Detected'];
        yield 'words before the count' => ['hbv detected 164 iu/ml', 'Detected'];
        yield 'log value in brackets, no space' => ['185IU/ml(log2.27)', 'Detected'];
        yield 'words, unit and log value' => ['HBV DETECTED 670 IU/mL (log 2.83)', 'Detected'];
        yield 'unsigned exponent with unit and log' => ['1.38E05IU/ML(LOG5.14)', 'Detected'];
        yield 'French unit, below 20' => ['15ui/ml', 'Not Detected'];
        yield 'HTML-encoded below a limit' => ['&lt;10 IU/ML', 'Not Detected'];
        yield 'below 20 with unit' => ['<20 IU/mL', 'Not Detected'];
        yield 'virus name and not detected' => ['HCV NOT DETECTED', 'Not Detected'];
        yield 'TND' => ['TND', 'Not Detected'];
        yield 'Error' => ['Error', ''];
        yield 'Failed' => ['Failed', ''];
        yield 'Invalid, any case' => ['INVALID', ''];
        yield 'not detected next to a high count' => ['not detected 5000 iu/ml', ''];
        yield 'words after the count' => ['5000 iu/ml detected', 'Detected'];
        yield 'log10 as the log word' => ['log10 3.5', 'Detected'];
        yield 'log10 with no log value' => ['log10', ''];
        yield 'detected next to below 20' => ['HBV DETECTED <20 IU/mL', ''];
        yield 'detected next to a count of 20 or less' => ['detected 15', ''];
    }

    #[DataProvider('counts')]
    public function testACountIsReadAsANumber(mixed $count, string $expected): void
    {
        $service = (new ReflectionClass(HepatitisService::class))->newInstanceWithoutConstructor();

        self::assertSame($expected, $service->interpretVlCount($count));
    }
}
