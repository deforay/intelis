<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\PdfOutputTestCase;

/**
 * The CD4 result PDF, printed from its HTML by the renderer, keeps the layout
 * TCPDF printed: the same lines, page for page and in order, each cell where
 * TCPDF put it. TCPDF's layout is recorded in
 * tests/Fixtures/pdf-layout/cd4-result-rwanda-tcpdf.json, from the last
 * TCPDF print of these samples. It is a fixed reference: nothing updates it.
 *
 * The two engines use different fonts, so a cell may start a little apart, and
 * a centred cell keeps its centre rather than its start. A cell may move 3 mm
 * either way, and a line 3 mm up or down. The page number is the exception:
 * TCPDF centred it by the width of its page-count placeholders, not of the
 * numbers it printed, so it sat left of centre. The renderer centres it.
 */
final class PdfCd4MpdfParityTest extends PdfOutputTestCase
{
    private const MM = 72 / 25.4;
    /** How far a cell or a line may move, in pt. */
    private const TOLERANCE = 3 * self::MM;
    /** Wider than any word space, narrower than the space between two cells. */
    private const CELL_GAP = 8.0;
    private const TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/cd4-result-rwanda-tcpdf.json';

    /** The CD4 report still matches its snapshot. */
    public static function pdfProvider(): array
    {
        return ['CD4 result, Rwanda form' => ['cd4-result-rwanda']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        /** @var list<list<array{text: string, y: float, cells: list<array{float, float}>}>> $tcpdfPages */
        $tcpdfPages = json_decode((string) file_get_contents(self::TCPDF_LAYOUT), true, 512, JSON_THROW_ON_ERROR);
        $pages = $this->linesByPage($this->cd4Pdf());
        self::assertCount(count($tcpdfPages), $pages, 'as many pages as TCPDF printed');

        foreach ($tcpdfPages as $i => $lines) {
            $page = $i + 1;
            $other = $pages[$i];
            self::assertSame(
                array_column($lines, 'text'),
                array_column($other, 'text'),
                "page $page prints the same lines, in the same order"
            );
            foreach ($lines as $n => $line) {
                self::assertEqualsWithDelta(
                    $line['y'],
                    $other[$n]['y'],
                    self::TOLERANCE,
                    "page $page: '{$line['text']}' stays on its line"
                );
                if (preg_match('/^\[Page \d+ of \d+\]$/', $line['text']) === 1) {
                    continue;
                }
                foreach ($line['cells'] as $c => [$start, $end]) {
                    [$otherStart, $otherEnd] = $other[$n]['cells'][$c];
                    $moved = min(abs($otherStart - $start), abs(($otherStart + $otherEnd) / 2 - ($start + $end) / 2));
                    self::assertLessThanOrEqual(
                        self::TOLERANCE,
                        $moved,
                        "page $page: cell $c of '{$line['text']}' stays where TCPDF printed it"
                    );
                }
            }
        }
    }

    /**
     * Each page's printed lines, top to bottom. Words whose tops sit within 3 pt
     * share a line, left to right. A gap wider than a word space starts a cell.
     * The cells' texts, each in [brackets], make the line's text.
     *
     * @return list<list<array{text: string, y: float, cells: list<array{float, float}>}>>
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
                // Case is kept: a value printed in other capitals is a difference.
                $text = html_entity_decode($word, ENT_QUOTES | ENT_HTML5, 'UTF-8');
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
                $cells = [];
                foreach ($row['words'] as [$x, $word, $xEnd]) {
                    $last = array_key_last($cells);
                    if ($last === null || $x - $cells[$last]['end'] > self::CELL_GAP) {
                        $cells[] = ['words' => [$word], 'start' => $x, 'end' => $xEnd];
                    } else {
                        $cells[$last]['words'][] = $word;
                        $cells[$last]['end'] = $xEnd;
                    }
                }
                $text = implode(' ', array_map(
                    static fn(array $c): string => '[' . implode(' ', $c['words']) . ']',
                    $cells
                ));
                // TCPDF stamped its own credit line on the last page of each file it wrote.
                if ($text === '[Powered by TCPDF (www.tcpdf.org)]') {
                    continue;
                }
                // The minute the page was printed is no part of its layout.
                if (str_starts_with($text, '[Printed on')) {
                    $text = (string) preg_replace('/\b\d{2}:\d{2}\b/', 'HH:MM', $text);
                }
                $lines[] = [
                    'text' => $text,
                    'y' => $row['y'],
                    'cells' => array_map(static fn(array $c): array => [$c['start'], $c['end']], $cells),
                ];
            }
            // Keep a blank page too: an extra blank page is a difference.
            $pages[] = $lines;
        }
        self::assertNotSame([], $pages, 'pdftotext read no pages');
        return $pages;
    }
}
