<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use Tests\Support\VlServiceFactory;

/**
 * An instrument's Low VL Result Text replaces "Target Not Detected" only when it is a
 * result value.
 *
 * A lab pasted the Low Viral Load Message, which is advice for the result PDF, into the
 * instrument setting. Every interfaced "Target Not Detected" was then stored with that
 * advice as its result.
 */
final class VlServiceLowVlResultTextTest extends TestCase
{
    private const PDF_MESSAGE = 'Charge virale suffisamment contrôlée: poursuivre le traitement en cours';

    private const CONFIG = [
        'vl_interpret_and_convert_results' => 'yes',
        'l_vl_msg' => self::PDF_MESSAGE,
        'h_vl_msg' => 'Charge virale élevée',
    ];

    public function testTheLowVlMessageIsNeverStoredAsTheResult(): void
    {
        $interpreted = VlServiceFactory::build(self::CONFIG)
            ->interpretViralLoadResult('Target Not Detected', null, self::PDF_MESSAGE);

        $this->assertSame('Target Not Detected', $interpreted['result']);
        $this->assertSame('Target Not Detected', $interpreted['txtVal']);
    }

    public function testTheMessageIsRecognisedDespiteCaseAndSpacing(): void
    {
        $interpreted = VlServiceFactory::build(self::CONFIG)
            ->interpretViralLoadResult('TND', null, "  charge  virale\nélevée ");

        $this->assertSame('Target Not Detected', $interpreted['result']);
    }

    /** A lab that chose a long result text of its own gets it stored as set. */
    public function testALabsOwnLongResultTextIsStoredAsSet(): void
    {
        $ownText = 'Inférieur à la limite de détection (< 20 copies/mL)';
        $interpreted = VlServiceFactory::build(self::CONFIG)
            ->interpretViralLoadResult('Target Not Detected', null, $ownText);

        $this->assertSame($ownText, $interpreted['result']);
    }

    /** A Low VL Message that is itself a result value is still used as the result. */
    public function testAMessageThatIsAResultValueIsStillUsed(): void
    {
        $interpreted = VlServiceFactory::build(['l_vl_msg' => '< 20'] + self::CONFIG)
            ->interpretViralLoadResult('Target Not Detected', null, '< 20');

        $this->assertSame('< 20', $interpreted['result']);
    }

    public function testAShortResultValueStillReplacesTargetNotDetected(): void
    {
        $vlService = VlServiceFactory::build(self::CONFIG);

        $this->assertSame('< 20', $vlService->interpretViralLoadResult('Target Not Detected', null, '< 20')['result']);
        $this->assertSame(
            'Below Detection Limit',
            $vlService->interpretViralLoadResult('TND', null, 'Below Detection Limit')['result']
        );
    }

    public function testAShortLowVlMessageIsRefusedToo(): void
    {
        $interpreted = VlServiceFactory::build(['l_vl_msg' => 'Supprimée'] + self::CONFIG)
            ->interpretViralLoadResult('Target Not Detected', null, 'Supprimée');

        $this->assertSame('Target Not Detected', $interpreted['result']);
    }

    public function testAnalyzerResultsAndLimitsAreRecognisedAsResultText(): void
    {
        $vlService = VlServiceFactory::build(self::CONFIG);

        $results = ['BT', '< inf', '< 2.00E+1', 'HIV-1 Titer Min', 'HIV-1 > Titer Max', 'Suppressed', 'Failed'];
        foreach ($results as $text) {
            $this->assertTrue($vlService->isRecognisedResultText($text), $text);
        }
        $this->assertFalse($vlService->isRecognisedResultText(self::PDF_MESSAGE));
    }
}
