<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\KeepsTcpdfLayout;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;

use const SAMPLE_STATUS\REJECTED;

/**
 * The Hepatitis result PDF: printed from its HTML, with TCPDF's layout (see
 * KeepsTcpdfLayout), and saved as printed only for the samples it printed.
 * Samples 1 and 2 have one count each, and sample 3 has both.
 */
#[Group('poppler')]
final class PdfHepatitisResultTest extends PdfOutputTestCase
{
    use KeepsTcpdfLayout;

    private const TCPDF_LAYOUT = __DIR__ . '/../Fixtures/pdf-layout/hepatitis-result-rwanda-tcpdf.json';

    /** The Hepatitis report still matches its snapshot. */
    public static function pdfProvider(): array
    {
        return ['Hepatitis result, Rwanda form' => ['hepatitis-result-rwanda']];
    }

    #[RunInSeparateProcess]
    public function testThePrintKeepsTcpdfsLinesInTheirPlaces(): void
    {
        $this->assertKeepsTcpdfLayout($this->printedPdf('hepatitis'), self::TCPDF_LAYOUT);
    }

    /**
     * The report prints bold where TCPDF did, read from its last print of
     * sample 3: the labels, the test requested and the results, and not the
     * values or the section titles.
     */
    #[RunInSeparateProcess]
    public function testTheReportPrintsBoldWhereTcpdfDid(): void
    {
        $words = PdfFingerprint::boldWords($this->printedPdf('hepatitis'), 3);
        $weights = [];
        foreach (['DISTRICT', 'FUNDING', 'TRACNET', 'REQUESTED', 'HBV', 'RESULTS', '2400', '310'] as $word) {
            $weights[$word] = $words[$word] ?? null;
        }
        foreach (['Riverside', 'Esther', 'HEP-TEST-0003', 'SITE', 'APPROVED', 'Printed'] as $word) {
            $weights[$word] = $words[$word] ?? null;
        }
        self::assertSame([
            'DISTRICT' => true, 'FUNDING' => true, 'TRACNET' => true, 'REQUESTED' => true,
            'HBV' => true, 'RESULTS' => true, '2400' => true, '310' => true,
            'Riverside' => false, 'Esther' => false, 'HEP-TEST-0003' => false, 'SITE' => false,
            'APPROVED' => false, 'Printed' => false,
        ], $weights);
    }

    /**
     * Each page prints its own sample's result, and TCPDF is never loaded. A
     * sample with both counts prints both. A count prints as a whole number,
     * as VlResultDisplayUtility rounds it.
     */
    #[RunInSeparateProcess]
    public function testEachPagePrintsItsOwnSamplesResult(): void
    {
        $pdf = $this->printedPdf('hepatitis', sampleChanges: [
            1 => ['hcv_vl_count' => '1499.6'],
            2 => ['hbv_vl_count' => '1500.4'],
            3 => ['hcv_vl_count' => '2400.4', 'hbv_vl_count' => '309.5'],
        ]);

        self::assertFalse(class_exists(\TCPDF::class, false), 'the print loads no TCPDF');
        self::assertSame(3, PdfFingerprint::of($pdf)['pages']);
        self::assertMatchesRegularExpression('/HEP-TEST-0001.*HCV VL RESULT : 1500\b/s', self::pageText($pdf, 1));
        self::assertMatchesRegularExpression('/HEP-TEST-0002.*HBV VL RESULT : 1500\b/s', self::pageText($pdf, 2));
        self::assertMatchesRegularExpression(
            '/HEP-TEST-0003.*HCV VL RESULTS : 2400\s+HBV VL RESULTS : 310/s',
            self::pageText($pdf, 3)
        );
    }

    /** A rejected sample prints that it was rejected, and why, in place of a result. */
    #[RunInSeparateProcess]
    public function testRejectedSamplePrintsItsRejection(): void
    {
        $this->rejectSample1(withCount: false);
        $file = \App\Utilities\DownloadTokenUtility::resolve($this->resultPrint('hepatitis'), $reason);
        self::assertNotNull($file, "the print answered with a token ($reason)");
        $pdf = (string) file_get_contents($file);

        $text = self::pageText($pdf, 1);
        self::assertMatchesRegularExpression('/HEP-TEST-0001.*RESULT : Rejected/s', $text);
        self::assertMatchesRegularExpression('/Rejection Reason\s+:\s+Sample leaked/', $text);
        self::assertStringNotContainsString('TESTED BY', $text, 'a rejected sample was not tested');
    }

    /**
     * The report prints the approver's own signature, not that of whoever
     * prints it. The test operator is user 1, of no lab, and sample 1's
     * approver is a second user, of the operator's lab, with a signature of
     * their own.
     */
    #[RunInSeparateProcess]
    public function testReportPrintsTheApproversOwnSignature(): void
    {
        [$logo, $approver, $images] = $this->printApprovedBySecondUser(self::OPERATORS_LAB);

        self::assertSame([$logo, $logo], $images(2), "page 2 prints the logo and user 1's signature");
        self::assertSame([$logo, $approver], $images(1), "page 1 prints the logo and its approver's signature");
    }

    /**
     * A result keeps its history: an approver who has since moved to another
     * lab and been made inactive still prints, name and signature, as they
     * signed.
     */
    #[RunInSeparateProcess]
    public function testReportPrintsAnApproverWhoHasMovedLabAndLeft(): void
    {
        [$logo, $approver, $images, $pageOne] = $this->printApprovedBySecondUser(999999, 'inactive');

        self::assertSame([$logo, $approver], $images(1), "page 1 prints the logo and its approver's signature");
        self::assertStringContainsString('Second Approver', $pageOne, "page 1 prints its approver's name");
    }

    /** The testing lab the test samples belong to, and the operator acts as. */
    private const OPERATORS_LAB = 5;

    /**
     * Prints the samples with sample 1 approved by a second user of $usersLab,
     * whose signature is an opaque picture drawn here, so a page's image can be
     * matched to it. The test logo and user 1's signature are one picture.
     *
     * @return array{string, string, callable(int): list<string>, string} the
     *         logo's and the second user's picture hashes, each page's pictures,
     *         top down, and page 1's text
     */
    private function printApprovedBySecondUser(int $usersLab, string $status = 'active'): array
    {
        $this->resultReady('hepatitis');
        $_SESSION['labId'] = self::OPERATORS_LAB;
        $signature = UPLOAD_PATH . '/users-signature/approver-signature.png';
        $image = imagecreatetruecolor(80, 40);
        for ($y = 0; $y < 40; $y++) {
            for ($x = 0; $x < 80; $x++) {
                imagesetpixel($image, $x, $y, (int) imagecolorallocate($image, ($x * 3) % 256, ($y * 6) % 256, 90));
            }
        }
        imagepng($image, $signature);
        $db = \Tests\Support\LegacyAppHarness::db();
        $db->insert('user_details', [
            'user_id' => '2', 'user_name' => 'Second Approver', 'login_id' => 'approver', 'status' => $status,
            'role_id' => 1, 'user_signature' => 'approver-signature.png', 'testing_lab_id' => $usersLab,
        ]);
        $db->whereEq('hepatitis_id', 1);
        $db->update('form_hepatitis', ['result_approved_by' => '2']);
        try {
            $file = \App\Utilities\DownloadTokenUtility::resolve($this->resultPrint('hepatitis'), $reason);
            self::assertNotNull($file, "the print answered with a token ($reason)");
            $pdf = (string) file_get_contents($file);
            $all = PdfFingerprint::of($pdf)['images'];
            $approver = PdfFingerprint::pixelHash($signature);
        } finally {
            unlink($signature);
        }
        $images = static fn(int $page): array => array_map(
            static fn(string $image): string => explode(' ', $image)[5],
            array_values(array_filter($all, static fn(string $image): bool => (int) $image === $page))
        );
        return [$images(3)[0], $approver, $images, self::pageText($pdf, 1)];
    }

    /** A sample with no unique ID has no view link: it prints without a QR code, and the others print theirs. */
    #[RunInSeparateProcess]
    public function testSampleWithNoUniqueIdPrintsWithoutAQrCode(): void
    {
        $codes = self::qrCodes($this->printedPdf(
            'hepatitis',
            ['hepatitis_report_qr_code' => 'yes'],
            sampleChanges: [2 => ['unique_id' => null]]
        ));

        self::assertSame('', $codes[2]);
        self::assertNotSame('', $codes[1]);
        self::assertNotSame('', $codes[3]);
    }

    /**
     * A stored value prints as the text it holds. Markup in it is text, an mPDF
     * marker prints as typed, an entity the input filter stored prints as its
     * character, and nothing after the value goes missing.
     */
    #[RunInSeparateProcess]
    public function testStoredValuesPrintAsText(): void
    {
        $pdf = $this->printedPdf('hepatitis', sampleChanges: [1 => [
            'vl_testing_site' => 'Dr <b>Bold</b> {PAGENO}',
            'lab_tech_comments' => 'Below &lt;LDL <title>hidden?',
        ]]);

        // The renderer keeps a marker as text with an invisible word joiner after its brace.
        $text = str_replace("\u{2060}", '', self::pageText($pdf, 1));
        self::assertStringContainsString('Dr <b>Bold</b> {PAGENO}', $text);
        self::assertStringContainsString('Below <LDL <title>hidden?', $text);
        self::assertStringContainsString('Printed on', $text, 'nothing after the comment goes missing');
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    public function testDraftMarkFollowsEachSample(): void
    {
        $pdf = $this->printedPdf(
            'hepatitis',
            ['r_mandatory_fields' => 'sample_code,lab_tech_comments'],
            sampleChanges: [2 => ['lab_tech_comments' => 'Checked twice']]
        );

        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 1), 'sample 1 lacks a comment');
        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 2), 'sample 2 has every field');
        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 3), 'the mark is not carried over');
    }

    /** The QR code opens each page's own sample, on the page the view link expects. */
    #[RunInSeparateProcess]
    public function testQrCodeOpensThePagesOwnSample(): void
    {
        $codes = self::qrCodes($this->printedPdf('hepatitis', ['hepatitis_report_qr_code' => 'yes']));

        $prefix = 'https://sts.example.org/hepatitis/results/view.php?q=';
        foreach ([1, 2, 3] as $page) {
            self::assertStringStartsWith($prefix, $codes[$page], "page $page holds one QR code");
            self::assertSame(
                "pdf-output-hep-$page&&&qr",
                \App\Services\CommonService::decryptViewQRCode(urldecode(substr($codes[$page], strlen($prefix)))),
                "page $page links to its own sample"
            );
        }
    }

    /** With the QR code turned off, no page prints one. */
    #[RunInSeparateProcess]
    public function testQrCodePrintsOnlyWhenTurnedOn(): void
    {
        $codes = self::qrCodes($this->printedPdf('hepatitis', ['hepatitis_report_qr_code' => 'no']));

        self::assertSame([1 => '', 2 => '', 3 => ''], $codes);
    }

    /**
     * What a QR reader finds on each page, read at print resolution.
     *
     * @return array<int, string> by page
     */
    private static function qrCodes(string $pdf): array
    {
        if (trim((string) shell_exec('command -v zbarimg')) === '') {
            self::markTestSkipped('Install zbar (zbarimg) to read the QR codes.');
        }
        $file = tempnam(sys_get_temp_dir(), 'hepatitis-qr');
        file_put_contents($file, $pdf);
        $codes = [];
        try {
            for ($page = 1; $page <= PdfFingerprint::of($pdf)['pages']; $page++) {
                $render = "pdftoppm -f $page -l $page -r 300 -png ";
                shell_exec($render . escapeshellarg($file) . ' ' . escapeshellarg("$file-p"));
                $images = glob("$file-p*.png") ?: [];
                $codes[$page] = trim((string) shell_exec('zbarimg --raw -q ' . escapeshellarg((string) end($images))));
                array_map('unlink', $images);
            }
        } finally {
            unlink($file);
        }
        return $codes;
    }

    /** A print saves each sample it printed, with one event each from the print page. */
    #[RunInSeparateProcess]
    public function testPrintRecordsEachSampleItPrinted(): void
    {
        $this->resultReady('hepatitis');
        self::assertNotNull(\App\Utilities\DownloadTokenUtility::resolve($this->resultPrint('hepatitis'), $reason));

        self::assertSame([1 => true, 2 => true, 3 => true], self::printed());
        self::assertSame(3, self::printEvents());
    }

    /**
     * A sample with no result and not rejected prints no page, and is not
     * recorded as printed.
     */
    #[RunInSeparateProcess]
    public function testSampleWithNoResultIsNotRecordedAsPrinted(): void
    {
        $this->resultPrint('hepatitis', [2 => ['hbv_vl_count' => null]]);

        self::assertSame([1 => true, 2 => false, 3 => true], self::printed());
        self::assertSame(2, self::printEvents());
    }

    /**
     * A result changed while the print ran is not the one printed, and is not
     * recorded as printed. Each count and the status are results.
     */
    #[RunInSeparateProcess]
    public function testPrintLeavesAResultChangedMeanwhileUnprinted(): void
    {
        $this->resultReady('hepatitis');
        $this->whileJoining(
            "UPDATE form_hepatitis SET hcv_vl_count = '9' WHERE hepatitis_id = 1",
            "UPDATE form_hepatitis SET hbv_vl_count = '9' WHERE hepatitis_id = 2"
        );
        $this->resultPrint('hepatitis');

        self::assertSame([1 => false, 2 => false, 3 => true], self::printed());
    }

    /** A rejection reason corrected while the print ran is not the one printed, and is not recorded as printed. */
    #[RunInSeparateProcess]
    public function testPrintLeavesARejectionChangedMeanwhileUnprinted(): void
    {
        $reason = $this->rejectSample1(withCount: true);
        $this->whileJoining(
            'UPDATE form_hepatitis SET reason_for_sample_rejection = ' . ($reason + 1) . ' WHERE hepatitis_id = 1',
            "UPDATE form_hepatitis SET is_sample_rejected = 'yes' WHERE hepatitis_id = 2"
        );
        $this->resultPrint('hepatitis');

        self::assertSame([1 => false, 2 => false, 3 => true], self::printed());
    }

    #[RunInSeparateProcess]
    public function testPrintLeavesAStatusChangedMeanwhileUnprinted(): void
    {
        $this->resultReady('hepatitis');
        $this->whileJoining('UPDATE form_hepatitis SET result_status = 99 WHERE hepatitis_id = 3');
        $this->resultPrint('hepatitis');

        self::assertSame([1 => true, 2 => true, 3 => false], self::printed());
    }

    /** A page that fails to print, after others printed, leaves no file and records nothing. */
    #[RunInSeparateProcess]
    public function testPrintThatFailsOnALaterPageLeavesNothing(): void
    {
        $this->resultReady('hepatitis');
        $leftovers = static fn(): array => glob(
            TEMP_PATH . '/{InteLIS-Hepatitis-Test-result-*,[0-9]*-*}',
            GLOB_BRACE
        ) ?: [];
        $before = $leftovers();
        $container = \App\Registries\ContainerRegistry::getContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $renderer = $container->get(\App\Helpers\Pdf\PdfRenderer::class);
        $interface = \App\Helpers\Pdf\PdfRenderer::class;
        $container->set($interface, new class ($renderer) implements \App\Helpers\Pdf\PdfRenderer {
            private int $pages = 0;

            public function __construct(private \App\Helpers\Pdf\PdfRenderer $renderer)
            {
            }

            public function render(\App\Helpers\Pdf\PrintDocument $document): string
            {
                if (++$this->pages === 2) {
                    throw new \RuntimeException('second page failed');
                }
                return $this->renderer->render($document);
            }
        });
        try {
            $this->resultPrint('hepatitis');
            self::fail('the print reports the failed page');
        } catch (\App\Exceptions\SystemException $e) {
            self::assertStringContainsString('second page failed', $e->getMessage());
        }

        self::assertSame($before, $leftovers(), 'no page and no report is left behind');
        self::assertSame([1 => false, 2 => false, 3 => false], self::printed());
        self::assertSame(0, self::printEvents());
    }

    /** When a save fails partway, nothing is recorded as printed, and no file is left behind. */
    #[RunInSeparateProcess]
    public function testPrintThatFailsToSaveRecordsNothing(): void
    {
        $this->resultReady('hepatitis');
        $leftovers = static fn(): array => glob(
            TEMP_PATH . '/{InteLIS-Hepatitis-Test-result-*,[0-9]*-*}',
            GLOB_BRACE
        ) ?: [];
        $before = $leftovers();
        // The first sample's save goes through, and the second one's fails.
        $this->whileJoining("CREATE TRIGGER print_test_fail BEFORE UPDATE ON form_hepatitis FOR EACH ROW BEGIN
            SET @print_saves = COALESCE(@print_saves, 0) + 1;
            IF @print_saves = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'save failed'; END IF;
            END");
        try {
            $this->resultPrint('hepatitis');
            self::fail('the print reports the failed save');
        } catch (\App\Exceptions\SystemException $e) {
            self::assertStringContainsString('save failed', $e->getMessage());
        } finally {
            \Tests\Support\LegacyAppHarness::db()->mysqli()->query('DROP TRIGGER IF EXISTS print_test_fail');
        }

        self::assertSame([1 => false, 2 => false, 3 => false], self::printed());
        self::assertSame(0, self::printEvents());
        self::assertSame($before, $leftovers(), 'the failed print leaves no report and no pages behind');
    }

    /**
     * A standalone install's first print sets the print and dispatch dates, and
     * a reprint keeps both.
     */
    #[RunInSeparateProcess]
    public function testStandaloneFirstPrintSetsTheDispatchDate(): void
    {
        $this->resultReady('hepatitis', [], [1 => [
            'result_printed_datetime' => '2026-09-30 16:00:00',
            'result_dispatched_datetime' => '2026-09-30 16:30:00',
        ]]);
        $_SESSION['instance']['type'] = 'standalone';
        $this->resultPrint('hepatitis');

        $rows = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            'SELECT result_printed_datetime AS printed, result_dispatched_datetime AS dispatched
               FROM form_hepatitis WHERE hepatitis_id IN (1, 2) ORDER BY hepatitis_id'
        );
        self::assertSame([
            ['printed' => '2026-09-30 16:00:00', 'dispatched' => '2026-09-30 16:30:00'],
            ['printed' => '2026-10-01 12:00:00', 'dispatched' => '2026-10-01 12:00:00'],
        ], $rows);
    }

    /** A PDF made elsewhere than the print page records no event, and on a standalone install nothing. */
    #[RunInSeparateProcess]
    public function testStandalonePdfFromElsewhereThanThePrintPageRecordsNothing(): void
    {
        $this->resultReady('hepatitis');
        $_SESSION['instance']['type'] = 'standalone';
        $file = \App\Utilities\DownloadTokenUtility::resolve($this->resultPrint('hepatitis', source: 'email'), $reason);
        self::assertNotNull($file, "the PDF is made ($reason)");
        self::assertSame(3, PdfFingerprint::of((string) file_get_contents($file))['pages'], 'one page a sample');

        self::assertSame([1 => false, 2 => false, 3 => false], self::printed());
        self::assertSame(0, self::printEvents());
    }

    /** Runs each statement while the print joins its pages: after every page printed, before anything is saved. */
    private function whileJoining(string ...$statements): void
    {
        $container = \App\Registries\ContainerRegistry::getContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $joiner = $container->get(\App\Helpers\Pdf\PdfJoiner::class);
        $interface = \App\Helpers\Pdf\PdfJoiner::class;
        $container->set($interface, new class ($joiner, $statements) implements \App\Helpers\Pdf\PdfJoiner {
            /** @param list<string> $statements */
            public function __construct(private \App\Helpers\Pdf\PdfJoiner $joiner, private array $statements)
            {
            }

            public function joinFiles(array $files, string $output): void
            {
                // Not prepared: MySQL cannot prepare every statement, such as CREATE TRIGGER.
                foreach ($this->statements as $statement) {
                    \Tests\Support\LegacyAppHarness::db()->mysqli()->query($statement);
                }
                $this->joiner->joinFiles($files, $output);
            }
        });
    }

    /**
     * Boots the app with sample 1 rejected for a reason added here, "Sample
     * leaked", and returns that reason's id. Printing must not boot again: that
     * seeds the tables afresh.
     */
    private function rejectSample1(bool $withCount): int
    {
        $this->resultReady('hepatitis');
        $db = \Tests\Support\LegacyAppHarness::db();
        $reason = (int) $db->insert('r_hepatitis_sample_rejection_reasons', [
            'rejection_reason_name' => 'Sample leaked', 'rejection_reason_status' => 'active',
        ]);
        $db->whereEq('hepatitis_id', 1);
        $db->update('form_hepatitis', [
            'is_sample_rejected' => 'yes', 'result_status' => REJECTED, 'reason_for_sample_rejection' => $reason,
        ] + ($withCount ? [] : ['hcv_vl_count' => null]));
        return $reason;
    }

    /** @return array<int, bool> by hepatitis_id: whether the sample has a print date */
    private static function printed(): array
    {
        $printed = [];
        $rows = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            'SELECT hepatitis_id, result_printed_datetime FROM form_hepatitis
              WHERE hepatitis_id IN (1, 2, 3) ORDER BY hepatitis_id'
        );
        foreach ($rows as $row) {
            $printed[(int) $row['hepatitis_id']] = $row['result_printed_datetime'] !== null;
        }
        return $printed;
    }

    private static function printEvents(): int
    {
        return (int) \Tests\Support\LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'print-result'"
        )['n'];
    }
}
