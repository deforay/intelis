<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\PdfOutputTestCase;

/**
 * The CD4 result PDF keeps the layout TCPDF printed it with (see
 * KeepsTcpdfLayout).
 */
final class PdfCd4MpdfParityTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;

    private const TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/cd4-result-rwanda-tcpdf.json';

    /** The CD4 report still matches its snapshot. */
    public static function pdfProvider(): array
    {
        return ['CD4 result, Rwanda form' => ['cd4-result-rwanda']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->assertKeepsTcpdfLayout($this->cd4Pdf(), self::TCPDF_LAYOUT);
    }
}
