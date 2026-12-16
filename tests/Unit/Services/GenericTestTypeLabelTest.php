<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Services\GenericTestsService;
use PHPUnit\Framework\TestCase;

/**
 * The test pickers name a Custom Test "Name (LOINC code)". A test with no
 * LOINC code showed "Name ()".
 */
final class GenericTestTypeLabelTest extends TestCase
{
    public function testLabelCarriesTheLoincCodeWhenTheTestHasOne(): void
    {
        self::assertSame(
            'Malaria (70569-9)',
            GenericTestsService::testTypeLabel(['test_standard_name' => 'Malaria', 'test_loinc_code' => '70569-9'])
        );
    }

    public function testLabelIsTheNameAloneWithoutALoincCode(): void
    {
        foreach ([null, '', '  '] as $loinc) {
            self::assertSame(
                'Human Papillomavirus (HPV) DNA Test',
                GenericTestsService::testTypeLabel([
                    'test_standard_name' => 'Human Papillomavirus (HPV) DNA Test',
                    'test_loinc_code' => $loinc,
                ])
            );
        }
    }
}
