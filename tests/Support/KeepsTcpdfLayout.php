<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Checks that a result PDF keeps the layout TCPDF printed it with: the same
 * lines, page for page and in order, each cell where TCPDF put it.
 *
 * TCPDF's layout is recorded once, in tests/Fixtures/pdf-layout/, from the
 * last TCPDF print of the test's samples, before the report moves off TCPDF.
 * It is a fixed reference: nothing updates it.
 *
 * The engines use different fonts, so a cell may start a little apart, and a
 * centred cell keeps its centre rather than its start. A cell may move 3 mm
 * either way, and a line 3 mm up or down. The page number may move sideways:
 * TCPDF centred it by the width of its page-count placeholders, not of the
 * numbers it printed.
 */
trait KeepsTcpdfLayout
{
    /**
     * Asserts $pdf keeps the layout in $fixture. With no $fixture yet, records
     * $pdf's layout there and marks the test incomplete.
     */
    protected function assertKeepsTcpdfLayout(string $pdf, string $fixture): void
    {
        $mm = 72 / 25.4;
        $tolerance = 3 * $mm;
        $pages = self::linesByPage($pdf);
        if (!is_file($fixture)) {
            file_put_contents($fixture, json_encode($pages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            self::markTestIncomplete('Recorded the layout in ' . basename($fixture));
        }
        /** @var list<list<array{text: string, y: float, cells: list<array{float, float}>}>> $tcpdfPages */
        $tcpdfPages = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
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
                    $tolerance,
                    "page $page: '{$line['text']}' stays on its line"
                );
                if (preg_match('/^\[Page \d+ (of|sur) \d+\]$/', $line['text']) === 1) {
                    continue;
                }
                foreach ($line['cells'] as $c => [$start, $end]) {
                    [$otherStart, $otherEnd] = $other[$n]['cells'][$c];
                    $moved = min(abs($otherStart - $start), abs(($otherStart + $otherEnd) / 2 - ($start + $end) / 2));
                    self::assertLessThanOrEqual(
                        $tolerance,
                        $moved,
                        "page $page: cell $c of '{$line['text']}' stays where TCPDF printed it"
                    );
                }
            }
        }
    }

    /**
     * Each page's printed lines, top to bottom. Words whose tops sit within 3 pt
     * share a line, left to right. A gap wider than a word space (8 pt) starts a
     * cell. The cells' texts, each in [brackets], make the line's text.
     *
     * @return list<list<array{text: string, y: float, cells: list<array{float, float}>}>>
     */
    private static function linesByPage(string $pdf): array
    {
        $file = tempnam(sys_get_temp_dir(), 'layout');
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
                    if ($last === null || $x - $cells[$last]['end'] > 8.0) {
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
                // When the page was printed is no part of its layout.
                if (str_starts_with($text, '[Printed on') || str_starts_with($text, '[Imprimé le')) {
                    $text = (string) preg_replace(
                        ['/\b\d{2}:\d{2}(:\d{2})?\b/', '/\b\d{2}-[A-Za-z]{3}-\d{4}\b/'],
                        ['HH:MM', 'DD-MMM-YYYY'],
                        $text
                    );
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
