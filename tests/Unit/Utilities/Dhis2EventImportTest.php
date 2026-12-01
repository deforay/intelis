<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Interop\Dhis2;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * When a result sent to DHIS2 may be marked as sent, and when a lookup may be
 * read as "no event yet".
 *
 * The send scripts marked every row as sent whatever DHIS2 replied, so a
 * refused or lost result was skipped by every later run. A failed lookup was
 * read as "no event", which creates a second event for the same result.
 */
final class Dhis2EventImportTest extends TestCase
{
    /** @param array<string, mixed> $summary */
    private static function webMessage(int $code, array $summary): Response
    {
        return new Response($code, [], (string) json_encode([
            'httpStatus' => $code === 200 ? 'OK' : 'Conflict',
            'httpStatusCode' => $code,
            'status' => $code === 200 ? 'OK' : 'ERROR',
            'response' => $summary,
        ]));
    }

    /** @return array<string, mixed> */
    private static function summaries(
        string $status,
        int $imported,
        int $updated,
        int $ignored,
        string ...$eventStatuses
    ): array {
        return [
            'responseType' => 'ImportSummaries',
            'status' => $status,
            'imported' => $imported,
            'updated' => $updated,
            'deleted' => 0,
            'ignored' => $ignored,
            'importSummaries' => array_map(
                fn(string $s): array => ['responseType' => 'ImportSummary', 'status' => $s],
                $eventStatuses
            ),
        ];
    }

    /** @return iterable<string, array{0: ?Response, 1: bool}> */
    public static function importReplies(): iterable
    {
        $ok = fn(array $summary): Response => self::webMessage(200, $summary);

        yield 'new event imported' => [$ok(self::summaries('SUCCESS', 1, 0, 0, 'SUCCESS')), true];
        yield 'existing event updated' => [$ok(self::summaries('SUCCESS', 0, 1, 0, 'SUCCESS')), true];
        yield 'bare ImportSummary with importCount' => [
            new Response(200, [], (string) json_encode([
                'responseType' => 'ImportSummary',
                'status' => 'SUCCESS',
                'importCount' => ['imported' => 1, 'updated' => 0, 'ignored' => 0, 'deleted' => 0],
            ])),
            true,
        ];

        yield 'no reply (network error, refused login)' => [null, false];
        yield 'HTTP 409 conflict' => [self::webMessage(409, self::summaries('ERROR', 0, 0, 1, 'ERROR')), false];
        yield 'HTTP 500 with SUCCESS body' => [
            self::webMessage(500, self::summaries('SUCCESS', 1, 0, 0, 'SUCCESS')),
            false,
        ];
        yield '200 but summary ERROR' => [$ok(self::summaries('ERROR', 0, 0, 1, 'ERROR')), false];
        yield '200 but summary WARNING' => [$ok(self::summaries('WARNING', 1, 0, 0, 'WARNING')), false];
        yield 'WARNING with clean counts' => [$ok(self::summaries('WARNING', 1, 0, 0)), false];
        yield 'ERROR with clean counts' => [$ok(self::summaries('ERROR', 1, 0, 0)), false];
        yield 'SUCCESS but nothing stored' => [$ok(self::summaries('SUCCESS', 0, 0, 0)), false];
        yield 'SUCCESS but one event ignored' => [
            $ok(self::summaries('SUCCESS', 2, 0, 1, 'SUCCESS', 'SUCCESS')),
            false,
        ];
        yield 'SUCCESS overall, one event ERROR' => [
            $ok(self::summaries('SUCCESS', 1, 0, 0, 'SUCCESS', 'ERROR')),
            false,
        ];
        yield 'HTML login page' => [new Response(200, [], '<html><body>Login</body></html>'), false];
        yield 'empty body' => [new Response(200, [], ''), false];
    }

    #[DataProvider('importReplies')]
    public function testMarksSentOnlyWhenDhis2ConfirmsTheImport(?Response $reply, bool $expected): void
    {
        $this->assertSame($expected, Dhis2::eventImportSucceeded($reply));
    }

    public function testStableUidIsAValidDhis2Uid(): void
    {
        $seeds = ['dhis2::abc|QaAb8G10EKp', '', 'x', str_repeat('long seed ', 50)];
        for ($i = 0; $i < 500; $i++) {
            $seeds[] = "dhis2::tei$i|stage";
        }
        foreach ($seeds as $seed) {
            $this->assertMatchesRegularExpression('/^[a-zA-Z][a-zA-Z0-9]{10}$/', Dhis2::stableUid($seed));
        }
    }

    public function testRetryOfTheSameEventGetsTheSameUid(): void
    {
        $this->assertSame(
            Dhis2::stableUid('dhis2::tei1|QaAb8G10EKp'),
            Dhis2::stableUid('dhis2::tei1|QaAb8G10EKp')
        );
    }

    public function testDifferentEventsGetDifferentUids(): void
    {
        $seeds = [
            'dhis2::tei1|QaAb8G10EKp',
            'dhis2::tei2|QaAb8G10EKp',
            'dhis2::tei1|stageB|1',
            'dhis2::tei1|stageB|2',
        ];
        $uids = array_map(Dhis2::stableUid(...), $seeds);

        $this->assertCount(count($seeds), array_unique($uids));
    }

    public function testLookupWithNoEventsIsAnEmptyList(): void
    {
        $this->assertSame([], Dhis2::eventsFromLookup(new Response(200, [], '{"events":[]}')));
    }

    public function testLookupReturnsTheEventsFound(): void
    {
        $reply = new Response(200, [], '{"events":[{"event":"abc123","programStage":"KPBuhvFV5bK"}]}');

        $this->assertSame([['event' => 'abc123', 'programStage' => 'KPBuhvFV5bK']], Dhis2::eventsFromLookup($reply));
    }

    /** @return iterable<string, array{0: ?Response}> */
    public static function untrustedLookups(): iterable
    {
        yield 'no reply' => [null];
        yield 'HTTP 500' => [new Response(500, [], '{"events":[]}')];
        yield 'HTML login page' => [new Response(200, [], '<html>Login</html>')];
        yield 'JSON without events' => [new Response(200, [], '{"httpStatus":"Unauthorized"}')];
        yield 'events is not a list' => [new Response(200, [], '{"events":"none"}')];
    }

    #[DataProvider('untrustedLookups')]
    public function testUntrustedLookupIsNotReadAsNoEvent(?Response $reply): void
    {
        $this->assertNull(Dhis2::eventsFromLookup($reply));
    }
}
