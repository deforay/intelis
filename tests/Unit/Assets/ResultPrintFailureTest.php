<?php

declare(strict_types=1);

namespace Tests\Unit\Assets;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Every page that asks the server for a result PDF says so when the print fails.
 * Without it the page stays covered by "please wait", and nobody knows why.
 */
final class ResultPrintFailureTest extends TestCase
{
    /** $.post( with its balanced brackets, and what is chained to it. */
    private const POST = '/\$\.post(\((?:[^()]++|(?1))*\))(?:\.fail((?1)))?/';

    public function testEveryResultPrintSaysWhenItFails(): void
    {
        $app = dirname(__DIR__, 3) . '/app';
        $prints = 0;
        $silent = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($app, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $page = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (!str_contains($page, 'result-pdf') && !str_contains($page, "['pdfPath']")) {
                continue;
            }
            preg_match_all(self::POST, $page, $posts, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($posts as $post) {
                [$call, $at] = $post[0];
                // The address is in the call, or in the $path set last before it.
                preg_match_all("/\\\$path = '([^']+)'/", substr($page, 0, $at), $paths);
                $address = str_contains(substr($call, 0, 60), '$path') ? (string) end($paths[1]) : $call;
                $asksForPdf = str_contains($address, 'result-pdf') || str_contains($address, "['pdfPath']");
                if ($asksForPdf) {
                    $prints++;
                    // It tells the user, and lifts the "please wait" the page put up.
                    $handler = $post[2][0] ?? '';
                    $waits = str_contains($page, '$.blockUI()') || str_contains($page, 'blockForPdf()');
                    if (!str_contains($handler, 'alert(') || ($waits && !str_contains($handler, '$.unblockUI()'))) {
                        $silent[] = substr($file->getPathname(), strlen($app)) . ':'
                            . (substr_count($page, "\n", 0, $at) + 1);
                    }
                }
            }
        }

        self::assertGreaterThan(30, $prints, 'the print requests are found');
        self::assertSame([], $silent, 'these print requests need a .fail() that tells the user');
    }

    /** The finished PDF opens first. Then the printed rows leave the list, without a reload of both lists. */
    public function testAPrintPageOpensThePdfAndDoesNotReloadItsLists(): void
    {
        $prints = 0;
        $emptied = 0;
        foreach (glob(dirname(__DIR__, 3) . '/app/*/results/*print-result*.php') ?: [] as $file) {
            $page = (string) file_get_contents($file);
            preg_match_all(self::POST, $page, $posts, PREG_OFFSET_CAPTURE);
            foreach ($posts[0] as [$post, $at]) {
                $open = strpos($post, 'openResultPdf(data);');
                if ($open === false) {
                    continue;
                }
                $prints++;
                $before = substr($page, 0, $at);
                self::assertMatchesRegularExpression(
                    '/^\s*blockForPdf\(\);/m',
                    substr($before, (int) strrpos($before, 'function ')),
                    basename($file) . ' says it is preparing the PDF'
                );
                $remove = strpos($post, 'removePrintedRows(');
                self::assertNotFalse($remove, basename($file) . ' takes the printed rows off its list');
                self::assertLessThan($remove, $open, basename($file) . ' opens the PDF first');
                self::assertMatchesRegularExpression(
                    '/removePrintedRows\([^;]*, data\.printed\);/',
                    $post,
                    basename($file) . ' keeps the rows the server did not mark as printed'
                );
                self::assertStringContainsString("answer: 'json'", $post, basename($file));
                self::assertStringNotContainsString('window.open(', $post, basename($file) . ' warns first');
                // A bulk print empties the whole selection: a row still on the list must not look ticked.
                foreach (['Rows', 'PrintedRows'] as $rows) {
                    if (str_contains($post, "selected$rows = [];")) {
                        $emptied++;
                        self::assertStringContainsString("selected{$rows}Id = [];", $post, basename($file));
                        self::assertStringContainsString("$(\"#checked$rows\").val('');", $post, basename($file));
                    }
                }
                self::assertDoesNotMatchRegularExpression('/fnDraw\(|printedResults\(/', $post, basename($file));
            }
        }
        self::assertSame(14, $prints, 'one print and one bulk print for each test');
        self::assertSame(14, $emptied, 'each bulk print empties the selection of its list');
    }

    /** A manifest print covers the page while it works, and says when it fails. */
    public function testAManifestPrintShowsThatItWorks(): void
    {
        foreach (['view.php', '_referral-list-body.php'] as $page) {
            $source = (string) file_get_contents(dirname(__DIR__, 3) . "/app/manifests/$page");
            $print = substr($source, (int) strpos($source, 'function generateManifestPDF('));
            preg_match(self::POST, $print, $post);
            self::assertLessThan(strpos($print, '$.post('), strpos($print, 'blockForPdf();') ?: PHP_INT_MAX, $page);
            self::assertStringContainsString('$.unblockUI();', $post[1] ?? '', $page);
            self::assertStringContainsString('alert(', $post[1] ?? '', $page . ' says when no PDF came');
            self::assertStringContainsString('$.unblockUI();', $post[2] ?? '', $page);
            self::assertStringContainsString('alert(', $post[2] ?? '', $page);
        }
    }
}
