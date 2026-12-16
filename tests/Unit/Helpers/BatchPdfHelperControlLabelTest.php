<?php

declare(strict_types=1);

namespace Tests\Unit\Helpers;

use App\Helpers\BatchPdfHelper;
use App\Services\CommonService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A control on the pooled TB worksheet is labelled as on the other worksheets: by
 * the name the lab gave it, or else by its kind, translated, never by its key.
 */
final class BatchPdfHelperControlLabelTest extends TestCase
{
    public function testAControlIsLabelledAsTheOtherWorksheetsLabelIt(): void
    {
        $cartridges = [
            ['kind' => 'control', 'code' => 'in_house_controls_1', 'samples' => []],
            ['kind' => 'control', 'code' => 'calibrators_1', 'samples' => []],
            ['kind' => 'control', 'code' => 'manufacturer_controls_1', 'samples' => []],
        ];
        // The save fills a name left empty with one made from the key.
        $names = [
            'in_house_controls_1' => 'In House Controls 1',
            'calibrators_1' => 'Cal <A>',
        ];

        $html = BatchPdfHelper::buildTbCartridgesTable($this->general(), $cartridges, $names, 'C39');

        $this->assertStringContainsString('>In-House Control 1<', $html);
        $this->assertStringContainsString('>Manufacturer Control 1<', $html);
        // Escaped once: the name prints as typed.
        $this->assertStringContainsString('>Cal &lt;A&gt;<', $html);
        $this->assertStringNotContainsString('&amp;lt;', $html);
    }

    public function testAControlIsLabelledInTheLabsLanguage(): void
    {
        $cartridges = [
            ['kind' => 'control', 'code' => 'in_house_controls_1', 'samples' => []],
            ['kind' => 'control', 'code' => 'manufacturer_controls_1', 'samples' => []],
            ['kind' => 'control', 'code' => 'calibrators_1', 'samples' => []],
        ];
        $GLOBALS['testTranslations'] = [
            'In-House Control' => 'Contrôle interne',
            'Manufacturer Control' => 'Contrôle du fabricant',
            'Calibrator' => 'Calibrateur',
        ];
        try {
            $html = BatchPdfHelper::buildTbCartridgesTable($this->general(), $cartridges, [], 'C39');
        } finally {
            unset($GLOBALS['testTranslations']);
        }

        foreach (['Contrôle interne 1', 'Contrôle du fabricant 1', 'Calibrateur 1'] as $label) {
            $this->assertStringContainsString('>' . $label . '<', $html);
        }
    }

    private function general(): CommonService
    {
        // A control has no barcode, so nothing here reaches the service.
        return (new ReflectionClass(CommonService::class))->newInstanceWithoutConstructor();
    }
}
