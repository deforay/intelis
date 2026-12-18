<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\SystemException;
use App\Services\ApiService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * An STS endpoint hands its failure to the error handler through
 * ApiService::failureForErrorHandler(): a refused request keeps its own message
 * for the lab, any other failure gets the safe one, and the original is kept.
 */
final class ApiServiceFailureForErrorHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        $_SESSION = [];
    }

    /** @return array<string, array{int}> */
    public static function refusals(): array
    {
        return ['bad request' => [400], 'no key' => [401], 'needs a setup key' => [403], 'no such lab' => [404]];
    }

    public function testARefusalNamesThePlaceThatRefused(): void
    {
        $refused = SystemException::refusal('Lab ID is missing in the request');
        $line = __LINE__ - 1;

        self::assertSame(__FILE__, $refused->getFile());
        self::assertSame($line, $refused->getLine());
    }

    #[DataProvider('refusals')]
    public function testARefusalKeepsItsOwnMessageForTheLab(int $code): void
    {
        $refused = SystemException::refusal('Lab ID is missing in the request', $code);

        $e = ApiService::failureForErrorHandler($refused, 'Unable to process the request', ['lab' => 3]);

        self::assertSame('Lab ID is missing in the request', $_SESSION['errorDisplayMessage']);
        self::assertSame($code, $e->getCode());
        self::assertSame($refused, $e->getPrevious());
        self::assertSame(['lab' => 3], $e->logContext());
    }

    /** @return array<string, array{Throwable, int}> */
    public static function failures(): array
    {
        return [
            'a server failure' => [new SystemException('Disk full at /var/lib/mysql', 500), 500],
            // It can name a lab or its token state to a caller that has not
            // shown it may know them.
            'a 4xx not marked safe to show' => [
                new SystemException('no bearer token was sent for lab \'Lab Eleven\' (id 11)', 401),
                401,
            ],
            'a refusal-marked server failure' => [SystemException::refusal('Server', 500), 500],
            'a database error code' => [new RuntimeException('Duplicate entry', 1062), 1062],
            'no code' => [new RuntimeException('Broke'), 500],
            'a 4xx code that is not a refusal of ours' => [new RuntimeException('Library said 404', 404), 404],
            'just below the refusals' => [SystemException::refusal('Odd', 399), 399],
        ];
    }

    #[DataProvider('failures')]
    public function testAnyOtherFailureGetsTheSafeMessage(Throwable $failure, int $code): void
    {
        $e = ApiService::failureForErrorHandler($failure, 'Unable to process the request');

        self::assertSame('Unable to process the request', $_SESSION['errorDisplayMessage']);
        self::assertSame($code, $e->getCode());
        self::assertSame($failure, $e->getPrevious(), 'the handler logs the original');
        self::assertSame($failure->getMessage(), $e->getMessage());
    }

    /** @return array<string, array{mixed, int|string|null}> */
    public static function requestValues(): array
    {
        return [
            'a lab ID' => [11, 11],
            'a request ID' => ['01JF8Z3K-x.y:1', '01JF8Z3K-x.y:1'],
            'an object with patient details' => [['patient' => 'Jane Doe'], null],
            'a long string' => [str_repeat('a', 65), null],
            'a name with a space' => ['Jane Doe', null],
            'a number as text' => ['11', '11'],
            'a float' => [1.5, null],
            'nothing' => [null, null],
        ];
    }

    #[DataProvider('requestValues')]
    public function testOnlyAnIdShapedValueFromTheRequestReachesTheLog(mixed $value, int|string|null $kept): void
    {
        $e = ApiService::failureForErrorHandler(new RuntimeException('x'), 'safe', ['requested_lab' => $value]);

        self::assertSame(['requested_lab' => $kept], $e->logContext());
    }
}
