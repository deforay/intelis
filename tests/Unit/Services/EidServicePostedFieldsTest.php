<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\EidService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What an EID request form's ARV protocol and weight are saved as. */
final class EidServicePostedFieldsTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, ?string}> */
    public static function protocols(): array
    {
        return [
            'picked' => [['motherArvProtocol' => 'TELE (TDF+TC+EFV)', 'motherArvProtocolOther' => 'x'],
                'TELE (TDF+TC+EFV)'],
            'typed' => [['motherArvProtocol' => 'other', 'motherArvProtocolOther' => ' ABC+3TC '], 'ABC+3TC'],
            'other, nothing typed' => [['motherArvProtocol' => 'other', 'motherArvProtocolOther' => ' '], 'other'],
            'none picked' => [['motherArvProtocol' => '', 'motherArvProtocolOther' => 'x'], null],
            'a form without the field' => [[], null],
        ];
    }

    #[DataProvider('protocols')]
    public function testProtocolIsSavedAsItWasPickedOrTyped(array $post, ?string $saved): void
    {
        self::assertSame($saved, EidService::postedArvProtocol($post));
    }

    public function testAStoredZeroIsNoProtocol(): void
    {
        self::assertNull(EidService::arvProtocol('0'));
        self::assertNull(EidService::arvProtocol(0));
        self::assertNull(EidService::arvProtocol(null));
        self::assertSame('3', EidService::arvProtocol(3));
    }

    /** @return array<string, array{mixed, ?float}> */
    public static function weights(): array
    {
        return [
            'a point' => ['3.5', 3.5], 'a comma' => [' 3,5 ', 3.5], 'whole' => ['4', 4.0],
            'blank' => ['', null], 'not sent' => [null, null], 'not a number' => ['3 kg', null],
        ];
    }

    #[DataProvider('weights')]
    public function testWeightKeepsItsDecimals(mixed $typed, ?float $saved): void
    {
        self::assertSame($saved, EidService::postedWeight($typed));
    }
}
