<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\InstrumentControlService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstrumentControlNumberTest extends TestCase
{
    #[DataProvider('results')]
    public function testTheNumberInAResult(string $result, string $unit, ?float $expected): void
    {
        self::assertSame($expected, InstrumentControlService::number($result, $unit));
    }

    /** @return list<array{string, string, ?float}> */
    public static function results(): array
    {
        return [
            ['1523', 'Copies / mL', 1523.0],
            ['3.26E+05 cp/mL', '1/mL', 326000.0],
            ['2.52E+3 (3.40)', 'cp/mL', 2520.0],
            ['1420403,41', '', 1420403.41],
            ['3.18', 'Log (Copies / mL)', null],
            ['< 40', 'Copies / mL', null],
            ['Target Not Detected', '', null],
            ['12-34', '', null],
            ['', '', null],
        ];
    }
}
