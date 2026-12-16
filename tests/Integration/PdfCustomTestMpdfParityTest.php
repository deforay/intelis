<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\Depends;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\PdfOutputTestCase;

use const SAMPLE_STATUS\PENDING_APPROVAL;

/**
 * TRIAL: the Custom Test result PDF drawn by mPDF prints the same words, page
 * for page, as the one drawn by TCPDF. Layout may differ, content may not.
 *
 * Runs only when asked, never in CI:
 *
 *   PDF_ENGINE_PARITY=1 vendor/bin/phpunit tests/Integration/PdfCustomTestMpdfParityTest.php
 *
 * Set PDF_ENGINE_TRIAL_OUT to a folder as well to keep both PDFs for a side-by-side look.
 */
final class PdfCustomTestMpdfParityTest extends PdfOutputTestCase
{
    protected function setUp(): void
    {
        if (getenv('PDF_ENGINE_PARITY') !== '1') {
            self::markTestSkipped('Set PDF_ENGINE_PARITY=1 to compare the TCPDF and mPDF reports.');
        }
        parent::setUp();
    }

    /** The TCPDF report still matches its snapshot, so the engine switch changed nothing by default. */
    public static function pdfProvider(): array
    {
        return ['Custom Tests result' => ['generic-tests-result']];
    }

    private const PRELIMINARY_CONFIG = [
        'qualitative' => ['critical' => [1 => [1 => 'yes']]],
        'advancedFormConfig' => [
            'resultPdfNote' => "A positive result needs a repeat test.\nCall the lab with questions.",
        ],
    ];
    /** The fields table: four equal columns across A4 inside 15 mm margins, in points. */
    private const COLUMNS = 4;
    private const LEFT_EDGE = 42.52;
    private const COLUMN_WIDTH = 127.56;
    /** Wider than any word space, narrower than the padding between two cells. */
    private const CELL_GAP = 8.0;

    /** mPDF's ligature glyphs, read back as the letters they join. */
    private const LIGATURES = [
        "\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl', "\u{FB03}" => 'ffi', "\u{FB04}" => 'ffl',
    ];

    private const PRELIMINARY_SAMPLES = [1 => ['result_status' => PENDING_APPROVAL]];

    // The harness loads a page with require_once, so each print needs its own
    // process: the TCPDF test hands its PDF to the mPDF test that depends on it.

    #[RunInSeparateProcess]
    public function testTcpdfPrintsTheApprovedReport(): string
    {
        return base64_encode($this->customTestsPdf('tcpdf'));
    }

    #[RunInSeparateProcess]
    #[Depends('testTcpdfPrintsTheApprovedReport')]
    public function testMpdfPrintsTheSameWordsForTheApprovedReport(string $tcpdf): void
    {
        $this->assertSameWords('approved', (string) base64_decode($tcpdf), $this->customTestsPdf('mpdf'));
    }

    /** A preliminary, critical report with an interpretation note: every notice and extra line. */
    #[RunInSeparateProcess]
    public function testTcpdfPrintsThePreliminaryCriticalReport(): string
    {
        return base64_encode($this->customTestsPdf('tcpdf', self::PRELIMINARY_CONFIG, self::PRELIMINARY_SAMPLES));
    }

    #[RunInSeparateProcess]
    #[Depends('testTcpdfPrintsThePreliminaryCriticalReport')]
    public function testMpdfPrintsTheSameWordsForThePreliminaryCriticalReport(string $tcpdf): void
    {
        $this->assertSameWords(
            'preliminary-critical',
            (string) base64_decode($tcpdf),
            $this->customTestsPdf('mpdf', self::PRELIMINARY_CONFIG, self::PRELIMINARY_SAMPLES)
        );
    }

    private function assertSameWords(string $name, string $tcpdf, string $mpdf): void
    {
        $out = (string) getenv('PDF_ENGINE_TRIAL_OUT');
        if ($out !== '' && is_dir($out)) {
            file_put_contents("$out/$name-tcpdf.pdf", $tcpdf);
            file_put_contents("$out/$name-mpdf.pdf", $mpdf);
        }

        $tcpdfPages = $this->blocksByPage($tcpdf);
        $mpdfPages = $this->blocksByPage($mpdf);
        self::assertCount(count($tcpdfPages), $mpdfPages, 'mPDF prints as many pages as TCPDF');

        // Each engine embeds its own font. Checked page by page: if mPDF failed on
        // one sample, TCPDF drew that page, and it would match by definition.
        foreach (array_keys($tcpdfPages) as $i) {
            $page = $i + 1;
            self::assertStringNotContainsString(
                'DejaVuSansCondensed',
                $this->fonts($tcpdf, $page),
                "page $page of the first print is TCPDF's"
            );
            self::assertStringContainsString(
                'DejaVuSansCondensed',
                $this->fonts($mpdf, $page),
                "page $page of the second print is mPDF's"
            );
        }
        foreach ($tcpdfPages as $i => $blocks) {
            self::assertSame(
                array_keys($blocks),
                array_keys($mpdfPages[$i]),
                'page ' . ($i + 1) . ' has the same result blocks'
            );
            // Per block, printed line by printed line and in order: a result under
            // the wrong test, or a value under the wrong label, fails.
            foreach ($blocks as $block => $lines) {
                $other = $mpdfPages[$i][$block];
                self::assertSame(
                    $lines,
                    $other,
                    'page ' . ($i + 1) . ", block '$block' prints the same lines. Only in TCPDF: "
                        . implode(' / ', array_diff($lines, $other))
                        . ' | only in mPDF: ' . implode(' / ', array_diff($other, $lines))
                );
            }
        }
    }

    /** The fonts one page of the PDF uses, as pdffonts lists them. */
    private function fonts(string $pdf, int $page): string
    {
        $file = tempnam(sys_get_temp_dir(), 'parity');
        file_put_contents($file, $pdf);
        $list = (string) shell_exec("pdffonts -f $page -l $page " . escapeshellarg($file));
        unlink($file);
        return $list;
    }

    /**
     * Each page's printed lines, split into the part above the first
     * "Laboratory Result n" heading and one block per heading.
     *
     * @return list<array<string, list<string>>>
     */
    private function blocksByPage(string $pdf): array
    {
        $pages = [];
        foreach ($this->linesByPage($pdf) as $lines) {
            $blocks = ['top' => []];
            $current = 'top';
            foreach ($lines as $line) {
                if (preg_match('/^\[c\d\] LABORATORY RESULT (\d+)$/', $line, $m) === 1) {
                    $current = 'result ' . $m[1];
                    $blocks[$current] = [];
                }
                $blocks[$current][] = $line;
            }
            $pages[] = $blocks;
        }
        return $pages;
    }

    /**
     * Each page's printed lines, top to bottom, from the word boxes pdftotext
     * reports. Words whose tops sit within 3pt share a line, left to right.
     *
     * @return list<list<string>>
     */
    private function linesByPage(string $pdf): array
    {
        $file = tempnam(sys_get_temp_dir(), 'parity');
        file_put_contents($file, $pdf);
        $html = (string) shell_exec('pdftotext -bbox ' . escapeshellarg($file) . ' -');
        unlink($file);

        $pages = [];
        foreach (preg_split('/<page\b/', $html) ?: [] as $n => $page) {
            if ($n === 0) {
                continue;
            }
            preg_match_all(
                '/<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)"[^>]*>([^<]*)<\/word>/',
                $page,
                $m,
                PREG_SET_ORDER
            );
            $words = [];
            foreach ($m as [, $x, $y, $xEnd, $word]) {
                // Case is kept: "Negative" printed as "NEGATIVE" is a difference. mPDF
                // joins "fi" and "fl" into one ligature glyph, so read those back as letters.
                $text = strtr(html_entity_decode($word, ENT_QUOTES | ENT_HTML5, 'UTF-8'), self::LIGATURES);
                $words[] = [(float) $y, (float) $x, $text, (float) $xEnd];
            }
            usort($words, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $rows = [];
            foreach ($words as [$y, $x, $word, $xEnd]) {
                $last = array_key_last($rows);
                if ($last === null || $y - $rows[$last]['y'] > 3) {
                    $rows[] = ['y' => $y, 'words' => []];
                    $last = array_key_last($rows);
                }
                $rows[$last]['words'][] = [$x, $word, $xEnd];
            }
            $lines = [];
            foreach ($rows as $row) {
                usort($row['words'], static fn(array $a, array $b): int => $a[0] <=> $b[0]);
                $line = implode(' ', array_column($row['words'], 1));
                // TCPDF stamps its own credit line on every page. It is not report content.
                if ($line === 'Powered by TCPDF (www.tcpdf.org)') {
                    continue;
                }
                // A gap wider than a word space starts a new cell. Mark the column edge
                // each cell starts at: a value moved under another label keeps its words
                // and their order, but not its column.
                $placed = [];
                $end = null;
                foreach ($row['words'] as [$x, $word, $xEnd]) {
                    if ($end === null || $x - $end > self::CELL_GAP) {
                        // Cells start on a column edge, so the nearest edge names the column.
                        $at = (int) round(($x - self::LEFT_EDGE) / self::COLUMN_WIDTH);
                        $placed[] = '[c' . max(0, min(self::COLUMNS, $at)) . ']';
                    }
                    $placed[] = $word;
                    $end = $xEnd;
                }
                $line = implode(' ', $placed);
                // Only the print time comes from date(), so the two prints may fall a
                // second apart. Every other time is a sample's own and must match.
                if (preg_match('/^\[c\d\] Printed on /', $line) === 1) {
                    $line = (string) preg_replace('/\b\d{2}:\d{2}:\d{2}\b/', 'HH:MM:SS', $line);
                }
                $lines[] = $line;
            }
            // Keep a blank page too: an extra blank page is a difference.
            $pages[] = $lines;
        }
        self::assertNotSame([], $pages, 'pdftotext read no pages');
        return $pages;
    }
}
