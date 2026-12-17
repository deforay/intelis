<?php

declare(strict_types=1);

namespace Tests\Unit\STS;

use App\Services\STS\LabConnectService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * sts-setup keeps a lab's token while the STS address names the same STS,
 * and drops it for another STS. setup-sts-url.test.cjs runs the same cases
 * against the web setup's sameStsUrl().
 */
final class LabConnectSameStsTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function addresses(): iterable
    {
        yield 'same address' => ['https://sts.example.org', 'https://sts.example.org', true];
        yield 'trailing slash' => ['https://sts.example.org/', 'https://sts.example.org', true];
        yield 'case and spaces' => [' https://STS.Example.org ', 'https://sts.example.org', true];
        yield 'default port' => ['https://sts.example.org:443', 'https://sts.example.org', true];
        yield 'same path' => ['https://sts.example.org/intelis/', 'https://sts.example.org/intelis', true];
        yield 'another host' => ['https://other.example.org', 'https://sts.example.org', false];
        yield 'another port' => ['https://sts.example.org:8443', 'https://sts.example.org', false];
        yield 'another scheme' => ['http://sts.example.org', 'https://sts.example.org', false];
        yield 'another path' => ['https://sts.example.org/intelis', 'https://sts.example.org', false];
        yield 'both empty' => ['', '', false];
        yield 'one empty' => ['', 'https://sts.example.org', false];
        yield 'not a URL, same' => ['sts.example.org/', 'sts.example.org', true];
        yield 'not a URL, other' => ['sts.example.org', 'other.example.org', false];
    }

    #[DataProvider('addresses')]
    public function testOnlyAnotherStsIsAnotherSts(string $a, string $b, bool $same): void
    {
        self::assertSame($same, LabConnectService::sameSts($a, $b));
        self::assertSame($same, LabConnectService::sameSts($b, $a));
    }
}
