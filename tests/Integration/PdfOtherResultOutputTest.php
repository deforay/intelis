<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\DownloadTokenUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\PdfFingerprint;
use Tests\Support\PdfOutputTestCase;

use const SAMPLE_STATUS\PENDING_APPROVAL;

/**
 * TB, CD4, Hepatitis and Custom Tests result PDFs. See Tests\Support\PdfOutputTestCase.
 */
final class PdfOtherResultOutputTest extends PdfOutputTestCase
{
    /** The harness's frozen clock. */
    private const NOW = '2026-10-01 12:00:00';

    private const NOT_PRINTED = [
        'result_printed_on_lis_datetime' => null,
        'result_printed_datetime' => null,
        'result_dispatched_datetime' => '2026-09-30 17:00:00',
        'print_events' => 0,
        'control_print_events' => 1,
        'in_pdf' => false,
    ];

    private const STS_REPRINTED = [
        'result_printed_on_sts_datetime' => '2026-09-30 16:00:00',
        'last_modified_datetime' => '2026-09-30 15:00:00',
        'sts_count' => 4,
    ];

    private const STS_FIRST_PRINT = [
        'result_printed_on_sts_datetime' => self::NOW,
        'last_modified_datetime' => self::NOW,
        'sts_count' => 1,
    ];

    private const REJECTED_PRINTED = [
        'result_printed_on_lis_datetime' => self::NOW,
        'result_printed_datetime' => self::NOW,
        'result_dispatched_datetime' => '2026-09-30 17:00:00',
        'print_events' => 1,
        'control_print_events' => 1,
        'in_pdf' => true,
    ];

    /** @return iterable<string, array{string, string, list<int>}> the module, its codes' prefix and the picks */
    public static function pickedSamples(): iterable
    {
        $modules = [
            'vl' => 'VL', 'eid' => 'EID', 'tb' => 'TB', 'cd4' => 'CD4', 'hepatitis' => 'HEP', 'covid-19' => 'COV',
            'generic-tests' => 'GEN',
        ];
        foreach ($modules as $module => $prefix) {
            yield "$prefix, first then second" => [$module, $prefix, [1, 2]];
            yield "$prefix, second then first" => [$module, $prefix, [2, 1]];
        }
    }

    /** A bulk print has one page per sample, in the order the samples were picked. */
    #[RunInSeparateProcess]
    #[DataProvider('pickedSamples')]
    public function testABulkPrintKeepsTheOrderTheSamplesWerePicked(string $module, string $prefix, array $ids): void
    {
        $this->resultReady($module);
        $file = DownloadTokenUtility::resolve($this->resultPrint($module, ids: implode(',', $ids)), $reason);
        self::assertNotNull($file, (string) $reason);
        $pdf = (string) file_get_contents($file);
        unlink($file);

        foreach ($ids as $index => $id) {
            self::assertStringContainsString("$prefix-TEST-000$id", self::pageText($pdf, $index + 1));
        }
    }

    public static function pdfProvider(): array
    {
        return [
            'TB result, South Sudan form' => ['tb-result-south-sudan'],
            'TB result, Sierra Leone form' => ['tb-result-sierra-leone'],
            'TB result, Rwanda form' => ['tb-result-rwanda'],
            'TB result, Burkina Faso form' => ['tb-result-burkina-faso'],
            'CD4 result, Rwanda form' => ['cd4-result-rwanda'],
            'Hepatitis result, Rwanda form' => ['hepatitis-result-rwanda'],
            'Custom Tests result' => ['generic-tests-result'],
        ];
    }

    /**
     * With the results table on, each sample's page lists only its own tests.
     * The table HTML was never cleared between samples, so sample 2's page also
     * listed sample 1's test.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsResultsTableListsOnlyTheSamplesOwnTests(): void
    {
        $pages = $this->customTestsTablePages();
        self::assertCount(2, $pages);
        // The print does not order its samples, so find each page by its sample code.
        $bySample = [];
        foreach ($pages as $page) {
            $bySample[str_contains($page, 'GEN-TEST-0001') ? 1 : 2] = $page;
        }
        self::assertCount(2, $bySample, 'one page per sample');
        self::assertStringContainsString('Malaria RDT', $bySample[1], "sample 1's page lists its test");
        self::assertStringNotContainsString('Malaria PCR', $bySample[1]);
        self::assertStringContainsString('Malaria PCR', $bySample[2], "sample 2's page lists its test");
        self::assertStringNotContainsString('Malaria RDT', $bySample[2], "sample 2's page lists sample 1's test");
    }

    /**
     * If a page cannot be drawn, the whole print fails. The sample already drawn
     * gets no print date and no print event, and no pages or report stay behind.
     */
    #[RunInSeparateProcess]
    public function testAFailedCustomTestsPrintSavesNothing(): void
    {
        // The print's page folders and its report. Other tests' files may come and go.
        $files = static fn(): array => glob(TEMP_PATH . '/{[0-9]*-*,InteLIS-LAB-TESTS-RESULT-*}', GLOB_BRACE) ?: [];
        $before = $files();

        $error = $this->customTestsPrintError();

        self::assertSame('The second page failed', $error->getMessage());
        self::assertSame([], array_values(array_diff($files(), $before)), 'no pages and no report stay behind');
        $db = \Tests\Support\LegacyAppHarness::db();
        $printed = $db->rawQueryOne(
            'SELECT COUNT(*) AS n FROM form_generic
              WHERE result_printed_datetime IS NOT NULL OR result_printed_on_lis_datetime IS NOT NULL
                 OR result_printed_on_sts_datetime IS NOT NULL'
        );
        self::assertSame(0, (int) $printed['n'], 'no print date is saved');
        $events = $db->rawQueryOne("SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'print-result'");
        self::assertSame(0, (int) $events['n'], 'no print event is saved');
    }

    /**
     * A sub-test's result of 0 prints, with its range. The ordered name, the saved
     * row's and the test type's match whatever their case. A sub-test without
     * a saved row still has its line.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsResultsTablePrintsAZeroAndEverySubTestOrdered(): void
    {
        [$page] = $this->customTestsTablePages(
            self::NUMBER_AND_ANSWER,
            [1 => ['sub_tests' => 'PARASITE Count##Species Grade', 'result' => '0']],
            [1 => ['sub_test_name' => 'Parasite Count'] + self::subTest('Parasite Count', '0')]
        );

        self::assertMatchesRegularExpression('/Test Name\s+Result\s+Range\s+Unit/', $page);
        self::assertMatchesRegularExpression('/PARASITE Count\s+0\s+100 - 50 - 10\s+-/', $page);
        self::assertStringContainsString('Species Grade', $page);
    }

    /** A revised report with no revision date names its reviser and prints no date, not 01/Jan/1970. */
    #[RunInSeparateProcess]
    public function testCustomTestsReportPrintsNoDateForAnUndatedRevision(): void
    {
        [$page] = $this->customTestsPageTexts([], [1 => ['revised_by' => '1', 'revised_on' => null]]);

        self::assertStringContainsString('REPORT REVISED BY', $page);
        self::assertStringNotContainsString('1970', $page);
    }

    /** A test's result prints bold on its card. The card's other values stay regular. */
    #[RunInSeparateProcess]
    public function testCustomTestsCardPrintsItsResultBold(): void
    {
        // Sample 2 has two tests, each on a card. Its final result is Negative, so
        // "Positive" on that page is the first card's result.
        $bold = PdfFingerprint::boldWords($this->customTestsPdf(), 2);

        self::assertTrue($bold['Positive'] ?? null, "the card's result is bold");
        self::assertFalse($bold['Central'] ?? null, "the card's lab is regular");
    }

    /**
     * A print stamps only the samples it prints. A sample without a result gets
     * no page, so it keeps no print dates and its own dispatch date.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsPrintDoesNotStampASampleWithoutAResult(): void
    {
        self::assertSame(
            self::NOT_PRINTED,
            $this->lisStampOfSampleWithoutResult('generic-tests', 'form_generic', 'sample_id', 3, ['result' => ''])
        );
    }

    #[RunInSeparateProcess]
    public function testHepatitisPrintDoesNotStampASampleWithoutAResult(): void
    {
        self::assertSame(
            self::NOT_PRINTED,
            $this->lisStampOfSampleWithoutResult('hepatitis', 'form_hepatitis', 'hepatitis_id', 4, [
                'hcv_vl_count' => null, 'hbv_vl_count' => null,
            ])
        );
    }

    /**
     * A reprint on a LIS keeps the first-print date, counts the print, and does
     * not queue the sample for another result sync. The print loop read a
     * variable that was not set yet, so every print counted as the first.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReprintKeepsTheFirstPrintDate(): void
    {
        self::assertSame(
            ['result_printed_on_lis_datetime' => '2026-09-30 16:00:00', 'data_sync' => 1, 'lis_count' => 4],
            $this->normalisedStamps($this->lisReprintStamps('generic-tests', 'form_generic', 'sample_id', 1))
        );
    }

    #[RunInSeparateProcess]
    public function testHepatitisReprintKeepsTheFirstPrintDate(): void
    {
        self::assertSame(
            ['result_printed_on_lis_datetime' => '2026-09-30 16:00:00', 'data_sync' => 1, 'lis_count' => 4],
            $this->normalisedStamps($this->lisReprintStamps('hepatitis', 'form_hepatitis', 'hepatitis_id', 1))
        );
    }

    /**
     * On an STS, a reprint keeps the first print date and leaves last_modified
     * alone, so the row does not re-enter the lab's sync window. It still counts.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsStsReprintKeepsTheFirstPrintDate(): void
    {
        self::assertSame(
            self::STS_REPRINTED,
            $this->stsReprintStamps('generic-tests', 'form_generic', 'sample_id', 1)
        );
    }

    #[RunInSeparateProcess]
    public function testHepatitisStsReprintKeepsTheFirstPrintDate(): void
    {
        self::assertSame(
            self::STS_REPRINTED,
            $this->stsReprintStamps('hepatitis', 'form_hepatitis', 'hepatitis_id', 1)
        );
    }

    #[RunInSeparateProcess]
    public function testCustomTestsStsPrintAfterAZeroDateIsTheFirstPrint(): void
    {
        self::assertSame(
            self::STS_FIRST_PRINT,
            $this->stsReprintStamps('generic-tests', 'form_generic', 'sample_id', 1, '0000-00-00 00:00:00')
        );
    }

    #[RunInSeparateProcess]
    public function testHepatitisStsPrintAfterAZeroDateIsTheFirstPrint(): void
    {
        self::assertSame(
            self::STS_FIRST_PRINT,
            $this->stsReprintStamps('hepatitis', 'form_hepatitis', 'hepatitis_id', 1, '0000-00-00 00:00:00')
        );
    }

    /**
     * A rejected sample has no result but gets a page, so it is stamped as printed.
     * Its dispatch date stays: the first print sets only the print dates.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsPrintStampsARejectedSampleWithoutAResult(): void
    {
        self::assertSame(
            self::REJECTED_PRINTED,
            $this->lisStampOfSampleWithoutResult('generic-tests', 'form_generic', 'sample_id', 3, [
                'result' => '', 'result_status' => 4, 'is_sample_rejected' => 'yes',
            ])
        );
    }

    #[RunInSeparateProcess]
    public function testHepatitisPrintStampsARejectedSampleWithoutAResult(): void
    {
        self::assertSame(
            self::REJECTED_PRINTED,
            $this->lisStampOfSampleWithoutResult('hepatitis', 'form_hepatitis', 'hepatitis_id', 4, [
                'hcv_vl_count' => null, 'hbv_vl_count' => null, 'result_status' => 4, 'is_sample_rejected' => 'yes',
            ])
        );
    }

    /**
     * A zero date is no print. The next print is the first one: it sets the date
     * and queues the row for the STS.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsPrintAfterAZeroDateIsTheFirstPrint(): void
    {
        self::assertSame(
            ['result_printed_on_lis_datetime' => self::NOW, 'data_sync' => 0, 'lis_count' => 1],
            $this->normalisedStamps(
                $this->lisReprintStamps('generic-tests', 'form_generic', 'sample_id', 1, '0000-00-00 00:00:00')
            )
        );
    }

    #[RunInSeparateProcess]
    public function testHepatitisPrintAfterAZeroDateIsTheFirstPrint(): void
    {
        self::assertSame(
            ['result_printed_on_lis_datetime' => self::NOW, 'data_sync' => 0, 'lis_count' => 1],
            $this->normalisedStamps(
                $this->lisReprintStamps('hepatitis', 'form_hepatitis', 'hepatitis_id', 1, '0000-00-00 00:00:00')
            )
        );
    }

    /**
     * @param array<string, mixed> $stamps
     * @return array<string, mixed>
     */
    private function normalisedStamps(array $stamps): array
    {
        return [
            'result_printed_on_lis_datetime' => (string) $stamps['result_printed_on_lis_datetime'],
            'data_sync' => (int) $stamps['data_sync'],
            'lis_count' => (int) $stamps['lis_count'],
        ];
    }

    /**
     * ISO 15189 7.4.1.6: an unapproved result prints as preliminary, a result the
     * test marks critical is flagged, and the test's interpretation note prints.
     * Sample 1 (one test, Positive) awaits approval. Sample 2 is approved, with a
     * Positive test, a Negative one and a Negative final result: the Positive card
     * carries the mark, and alone sets off the notice.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReportFlagsPreliminaryAndCriticalResultsAndPrintsTheNote(): void
    {
        $pages = $this->customTestsPageTexts(
            [
                'qualitative' => ['critical' => ['1' => ['1' => 'yes', '2' => 'no']]],
                'advancedFormConfig' => ['resultPdfNote' => "Positive means <b>treat</b> now.\nRetest in 3 months."],
            ],
            [1 => ['result_status' => PENDING_APPROVAL]]
        );
        self::assertCount(2, $pages, 'each sample prints on its own page');
        [$pending, $approved] = $pages;

        self::assertStringContainsString('PRELIMINARY REPORT', $pending);
        self::assertStringNotContainsString('PRELIMINARY REPORT', $approved, 'an approved result is final');

        foreach ([$pending, $approved] as $page) {
            self::assertStringContainsString('CRITICAL RESULT', $page);
            // The note prints as text: markup in it is shown, never rendered.
            self::assertStringContainsString('Positive means <b>treat</b> now.', $page);
            self::assertStringContainsString('Retest in 3 months.', $page);
            self::assertStringContainsString('*** End of report ***', $page);
        }
        self::assertStringContainsString('Positive (Critical)', $pending);
        self::assertStringContainsString('Positive (Critical)', $approved);
        self::assertStringNotContainsString('Negative (Critical)', $approved);
    }

    /**
     * Positive is critical, Negative is not. Sample 2's results are all Negative,
     * so its page carries no flag; the test has no note, so no page prints one.
     * Both samples are approved, so neither is preliminary.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReportFlagsOnlyResultsTheTestMarksCritical(): void
    {
        $pages = $this->customTestsPageTexts(
            ['qualitative' => ['critical' => ['1' => ['1' => 'yes', '2' => 'no']]]],
            [2 => ['result' => 'Negative']],
            [2 => 'Negative']
        );
        self::assertCount(2, $pages);
        [$positive, $negative] = $pages;

        self::assertStringContainsString('CRITICAL RESULT', $positive);
        self::assertStringNotContainsString('Critical', $negative, 'a Negative result is not marked critical');
        self::assertStringNotContainsString('CRITICAL RESULT', $negative, 'nor has the notice');
        foreach ($pages as $page) {
            self::assertStringNotContainsString('PRELIMINARY', $page);
            self::assertStringNotContainsString('INTERPRETATION', $page);
            self::assertStringContainsString('*** End of report ***', $page);
        }
    }

    /**
     * Group 1 reports a number and group 2 an answer that is critical when it is
     * 1. Group 1 was qualitative once, and still holds the critical answer 5.
     */
    private const NUMBER_AND_ANSWER = [
        'result_type' => ['1' => 'quantitative', '2' => 'qualitative'],
        'sub_test_name' => ['1' => 'Parasite Count', '2' => 'Species Grade'],
        'qualitative' => [
            'expectedResult' => ['1' => ['1' => '5', '2' => 'Negative'], '2' => ['1' => '1', '2' => '2']],
            'critical' => ['1' => ['1' => 'yes', '2' => 'no'], '2' => ['1' => 'yes', '2' => 'no']],
        ],
        'quantitative' => [
            'high_range' => ['1' => '100'], 'threshold_range' => ['1' => '50'], 'low_range' => ['1' => '10'],
        ],
    ];

    /** The columns a saved sub-test row holds: its name in lower case, and its final result. */
    private static function subTest(string $name, string $result): array
    {
        return ['sub_test_name' => strtolower($name), 'result' => $result, 'final_result' => $result];
    }

    /**
     * A group changed to quantitative keeps its old critical answers, hidden on the
     * form. They flag nothing. A current answer of the other group still does.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReportIgnoresCriticalAnswersOfAGroupThatIsNowQuantitative(): void
    {
        $pages = $this->customTestsPageTexts(
            self::NUMBER_AND_ANSWER,
            [1 => ['result' => '5'], 2 => ['result' => '1']],
            [1 => '5', 2 => '1']
        );
        self::assertCount(2, $pages);

        self::assertStringNotContainsStringIgnoringCase('critical', $pages[0]);
        self::assertStringContainsString('CRITICAL RESULT', $pages[1]);
    }

    /**
     * A sub-test's result is judged by its own group. The number 1 is not critical
     * because another group's answer 1 is, not as the sample's result either.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReportJudgesASubTestByItsOwnGroup(): void
    {
        [$answer, $number] = $this->customTestsTablePages(
            self::NUMBER_AND_ANSWER,
            [
                1 => ['sub_tests' => 'Species Grade', 'result' => '1'],
                2 => ['sub_tests' => 'Parasite Count', 'result' => '1'],
            ],
            [1 => self::subTest('Species Grade', '1'), 2 => self::subTest('Parasite Count', '1')]
        );

        self::assertStringContainsString('Parasite Count', $number);
        self::assertStringNotContainsStringIgnoringCase('critical', $number);
        self::assertStringContainsString('Species Grade', $answer);
        self::assertStringContainsString('CRITICAL RESULT', $answer);
        self::assertSame(2, substr_count($answer, '1 (Critical)'), 'in the table and as the result');
    }

    /** The results table marks the critical answer, as the cards do. */
    #[RunInSeparateProcess]
    public function testCustomTestsResultsTableMarksTheCriticalAnswer(): void
    {
        [$positive, $negative] = $this->customTestsTablePages(
            ['qualitative' => ['critical' => ['1' => ['1' => 'yes', '2' => 'no']]]]
        );

        self::assertStringContainsString('CRITICAL RESULT', $positive);
        self::assertSame(2, substr_count($positive, 'Positive (Critical)'), 'in the table and as the result');
        self::assertStringNotContainsStringIgnoringCase('critical', $negative);
    }

    /**
     * Each sub-test prints its own range. Sample 1's quantitative sub-test has a
     * range and its qualitative one has none, so the qualitative row shows "-".
     */
    #[RunInSeparateProcess]
    public function testCustomTestsResultsTablePrintsNoRangeForAQualitativeSubTestAfterAQuantitativeOne(): void
    {
        $pages = $this->customTestsTablePages(
            self::NUMBER_AND_ANSWER,
            [1 => ['sub_tests' => 'Parasite Count##Species Grade', 'result' => '2']],
            [1 => self::subTest('Parasite Count', '120')],
            [[1, self::subTest('Species Grade', '2')]]
        );
        $page = current(array_filter($pages, static fn(string $p): bool => str_contains($p, 'GEN-TEST-0001')));
        self::assertIsString($page, "sample 1's page");

        self::assertMatchesRegularExpression('/Parasite Count\s+120\s+100\s*-\s*50\s*-\s*10/', $page);
        self::assertMatchesRegularExpression('/Species Grade\s+2\s+-\s/', $page, 'no range for an answer');
    }

    /**
     * With the results table off, a page shows only the sample's result. Sample 1's
     * one test is Positive, which is critical, and its final result is Negative:
     * the page names the critical test result below the final one, so the critical
     * notice points at a result the page shows.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReportShowsTheCriticalTestResultTheFinalResultIsNot(): void
    {
        $pages = $this->customTestsPageTexts(
            ['qualitative' => ['critical' => ['1' => ['1' => 'yes', '2' => 'no']]]],
            [1 => ['result' => 'Negative']]
        );
        self::assertCount(2, $pages);
        [$sample1] = $pages;

        self::assertStringContainsString('CRITICAL RESULT', $sample1);
        self::assertStringNotContainsString('Negative (Critical)', $sample1, 'the final result is not critical');
        self::assertStringContainsString('Malaria: Positive (Critical)', $sample1);
        self::assertMatchesRegularExpression(
            '/\bRESULT\s+Negative\b.*Malaria: Positive \(Critical\)/s',
            $sample1,
            'the final result prints first, then the critical test'
        );
    }

    /**
     * A test saved with only a final result is judged by that one, so the page
     * names it. It used to print "Malaria: (Critical)", with no value.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsReportShowsTheFinalResultThatMadeATestCritical(): void
    {
        [$sample1] = $this->customTestsPageTexts(
            ['qualitative' => ['critical' => ['1' => ['1' => 'yes', '2' => 'no']]]],
            [1 => ['result' => 'Negative']],
            [1 => ['result' => '', 'final_result' => 'Positive']]
        );

        self::assertStringContainsString('CRITICAL RESULT', $sample1);
        self::assertStringContainsString('Malaria: Positive (Critical)', $sample1);
    }

    /** A sub-test with two kits saves a row for each, with one final result: it prints once. */
    #[RunInSeparateProcess]
    public function testCustomTestsReportListsACriticalSubTestWithTwoKitsOnce(): void
    {
        [$sample1] = $this->customTestsPageTexts(
            self::NUMBER_AND_ANSWER,
            [1 => ['sub_tests' => 'Species Grade', 'result' => '2']],
            [1 => self::subTest('Species Grade', '1')],
            [[1, ['test_name' => 'Second Kit']]]
        );

        self::assertStringContainsString('CRITICAL RESULT', $sample1);
        self::assertSame(1, substr_count($sample1, 'Species Grade: 1 (Critical)'));
    }

    /**
     * Two tests of sample 1 have its result, Positive. The first test's method
     * marks Positive critical and the second's does not. One critical test is
     * enough: the sample's result is critical, whichever test came last. The
     * notice alone would print either way, since a critical test sets it off.
     */
    #[RunInSeparateProcess]
    public function testASampleResultIsCriticalWhenAnyOfItsTestsWithThatResultIs(): void
    {
        $pages = $this->customTestsTablePages(
            [
                'result_type' => ['1' => 'qualitative', '2' => 'qualitative'],
                'sub_test_name' => ['1' => 'Malaria', '2' => 'Malaria'],
                'methods' => ['1' => [1], '2' => [2]],
                'qualitative' => [
                    'expectedResult' => ['2' => ['1' => 'Positive', '2' => 'Negative']],
                    'critical' => ['1' => ['1' => 'yes', '2' => 'no'], '2' => ['1' => 'no', '2' => 'no']],
                ],
            ],
            [],
            [1 => ['test_name' => 'Rapid Test']],
            [[1, ['test_name' => 'Microscopy']]],
            [
                'r_generic_test_methods' => [
                    ['test_method_id' => 1, 'test_method_name' => 'Rapid Test', 'test_method_status' => 'active'],
                    ['test_method_id' => 2, 'test_method_name' => 'Microscopy', 'test_method_status' => 'active'],
                ],
                'generic_test_methods_map' => [
                    ['test_method_id' => 1, 'test_type_id' => 1],
                    ['test_method_id' => 2, 'test_type_id' => 1],
                ],
            ]
        );
        $page = current(array_filter($pages, static fn(string $p): bool => str_contains($p, 'GEN-TEST-0001')));
        self::assertIsString($page, "sample 1's page");

        self::assertStringContainsString('CRITICAL RESULT', $page);
        self::assertSame(
            2,
            substr_count($page, 'Positive (Critical)'),
            "on the first test's card and as the sample's result, not on the second test's card"
        );
    }

    /**
     * The renderer, mPDF today, draws each CD4 page from the form's HTML and the
     * joiner joins them: every page embeds mPDF's font
     * and prints its own sample's result.
     */
    #[RunInSeparateProcess]
    public function testCd4ResultIsPrintedFromItsHtmlWithoutTcpdf(): void
    {
        $pdf = $this->cd4Pdf();

        self::assertStringNotContainsString('Powered by TCPDF', PdfFingerprint::plainText($pdf));
        foreach ([1 => ['CD4-TEST-0001', '350'], 2 => ['CD4-TEST-0002', '820']] as $page => [$code, $cd4]) {
            $text = self::pageText($pdf, $page);
            self::assertStringContainsString($code, $text, "page $page prints its sample");
            $result = '/CD4 RESULT \(value\)\s+:\s+' . $cd4 . '\b/';
            self::assertMatchesRegularExpression($result, $text, "page $page prints its result");
        }
    }

    /**
     * A stored value prints as the text it holds. Markup in it is text, an mPDF
     * marker prints as typed, an entity the input filter stored prints as its
     * character, and nothing after the value goes missing.
     */
    #[RunInSeparateProcess]
    public function testCd4StoredValuesPrintAsText(): void
    {
        $pdf = $this->cd4Pdf(sampleChanges: [1 => [
            'request_clinician_name' => 'Dr <b>Bold</b> {PAGENO}',
            'lab_tech_comments' => 'Below &lt;LDL <title>hidden?',
        ]]);

        // The renderer keeps a marker as text with an invisible word joiner after its brace.
        $text = str_replace("\u{2060}", '', self::pageText($pdf, 1));
        self::assertStringContainsString('Dr <b>Bold</b> {PAGENO}', $text);
        self::assertStringContainsString('Below <LDL <title>hidden?', $text);
        self::assertStringContainsString('PREVIOUS RESULTS', $text, 'nothing after the comment goes missing');
        self::assertStringContainsString('Printed on', $text);
    }

    /** A result missing a field the lab requires prints as a draft, across every page. */
    #[RunInSeparateProcess]
    public function testCd4ResultMissingARequiredFieldPrintsAsADraft(): void
    {
        $pdf = $this->cd4Pdf(['r_mandatory_fields' => 'sample_code,result_approved_by,lab_tech_comments']);

        foreach ([1, 2] as $page) {
            self::assertStringContainsString('DRAFT', self::watermarkText($pdf, $page), "page $page is marked a draft");
        }
    }

    /** In one print, each sample is a draft or not by its own fields. */
    #[RunInSeparateProcess]
    public function testCd4DraftMarkFollowsEachSample(): void
    {
        $pdf = $this->cd4Pdf(
            ['r_mandatory_fields' => 'sample_code,lab_tech_comments'],
            null,
            // The draft comes first, so a draft mark carried over to the next sample shows.
            [2 => ['lab_tech_comments' => 'Checked twice']]
        );

        self::assertStringContainsString('CD4-TEST-0001', self::pageText($pdf, 1));
        self::assertStringContainsString('DRAFT', self::watermarkText($pdf, 1), 'sample 1 lacks a comment');
        self::assertStringContainsString('CD4-TEST-0002', self::pageText($pdf, 2));
        self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, 2), 'sample 2 has every field');
    }

    /**
     * A print that fails saves nothing: no print date, count or event, so the
     * sample still reads as never printed and its turnaround stays right.
     */
    #[RunInSeparateProcess]
    public function testCd4PrintThatFailsRecordsNoPrint(): void
    {
        $error = $this->cd4PrintThatFails();
        $db = \Tests\Support\LegacyAppHarness::db();

        self::assertStringContainsString('mpdf', strtolower($error->getMessage() . $error::class));
        $rows = $db->rawQuery(
            'SELECT result_printed_datetime, result_printed_on_lis_datetime, result_printed_on_sts_datetime,
                    form_attributes
               FROM form_cd4 WHERE cd4_id IN (1, 2)'
        );
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame(
                [null, null, null],
                [
                    $row['result_printed_datetime'],
                    $row['result_printed_on_lis_datetime'],
                    $row['result_printed_on_sts_datetime'],
                ]
            );
            self::assertStringNotContainsString('result_printed', (string) $row['form_attributes']);
        }
        self::assertSame(0, (int) $db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'print-result'"
        )['n']);
    }

    /** A print saves, for each sample it printed, its print dates, its count and one event. */
    #[RunInSeparateProcess]
    public function testCd4PrintRecordsEachSampleItPrinted(): void
    {
        $this->cd4Ready();
        self::assertNotNull(\App\Utilities\DownloadTokenUtility::resolve($this->cd4Print(), $reason));

        self::assertSame([1 => true, 2 => true], self::cd4Printed());
        self::assertSame(2, self::cd4PrintEvents());
    }

    /**
     * On the LIS, a first print sets the LIS print date, starts the count and
     * marks the row to send to the STS. A reprint keeps the date and the sync
     * flag and adds 1 to the count, also to a count someone else's print saved
     * while this one ran.
     */
    #[RunInSeparateProcess]
    public function testCd4LisPrintStampsFirstPrintsAndCountsReprints(): void
    {
        $this->cd4Ready([
            1 => [
                'result_printed_on_lis_datetime' => '2026-09-30 16:00:00',
                'form_attributes' => '{"result_printed_lis_count": 3, "kept": "yes"}',
                'data_sync' => '1',
            ],
            // A count left from before the first print date was kept starts again at 1.
            2 => ['data_sync' => '1', 'form_attributes' => '{"result_printed_lis_count": 7}'],
        ]);
        $this->whileJoining("UPDATE form_cd4 SET form_attributes = JSON_SET(form_attributes,
            '$.result_printed_lis_count', 4) WHERE cd4_id = 1");
        $this->cd4Print();

        [$reprint, $first] = self::cd4Stamps('lis');
        $expected = ['2026-09-30 16:00:00', 5, '1', 'yes'];
        self::assertSame($expected, $reprint, 'the reprint counts the print saved meanwhile');
        self::assertNotNull($first[0]);
        self::assertSame([1, '0'], [$first[1], $first[2]], 'a first print starts the count and is sent');
    }

    /**
     * On the STS, a first print sets the STS print date, starts the count and
     * moves last_modified_datetime, so the lab hears of it. A reprint moves
     * neither date.
     */
    #[RunInSeparateProcess]
    public function testCd4StsPrintStampsFirstPrintsAndCountsReprints(): void
    {
        $this->cd4Ready([
            1 => [
                'result_printed_on_sts_datetime' => '2026-09-30 16:00:00',
                'last_modified_datetime' => '2026-09-30 17:00:00',
                'form_attributes' => '{"result_printed_sts_count": 2, "kept": "yes"}',
            ],
            2 => [
                'last_modified_datetime' => '2026-09-30 17:00:00',
                'form_attributes' => '{"result_printed_sts_count": 7}',
            ],
        ]);
        $_SESSION['instance']['type'] = 'remoteuser';
        $_SESSION['accessType'] = 'collection-site';
        $this->cd4Print();

        [$reprint, $first] = self::cd4Stamps('sts');
        self::assertSame(['2026-09-30 16:00:00', 3, '2026-09-30 17:00:00', 'yes'], $reprint);
        // The test clock: the print's own time.
        self::assertSame(['2026-10-01 12:00:00', 1, '2026-10-01 12:00:00'], array_slice($first, 0, 3));
    }

    /** An STS request edited while its first print ran keeps the edit's newer time, so the lab still hears of it. */
    #[RunInSeparateProcess]
    public function testCd4StsFirstPrintKeepsANewerEditsTime(): void
    {
        $this->cd4Ready();
        $_SESSION['instance']['type'] = 'remoteuser';
        $_SESSION['accessType'] = 'collection-site';
        $this->whileJoining("UPDATE form_cd4 SET last_modified_datetime = '2026-10-01 12:05:00' WHERE cd4_id = 2");
        $this->cd4Print();

        [, $first] = self::cd4Stamps('sts');
        self::assertSame(['2026-10-01 12:00:00', 1, '2026-10-01 12:05:00'], array_slice($first, 0, 3));
    }

    /** A CrAg result prints under the CD4 result, on its own sample's page only. */
    #[RunInSeparateProcess]
    public function testCd4CragResultPrintsOnItsOwnSamplesPage(): void
    {
        $pdf = $this->cd4Pdf(sampleChanges: [1 => ['crag_test_results' => 'positive']]);

        self::assertMatchesRegularExpression('/CrAg Test Result\s+:\s+Positive/', self::pageText($pdf, 1));
        self::assertStringNotContainsString('CrAg', self::pageText($pdf, 2));
    }

    /** A page that fails to print, after others printed, leaves no page and no report behind. */
    #[RunInSeparateProcess]
    public function testCd4PrintThatFailsOnALaterPageLeavesNoFiles(): void
    {
        $this->cd4Ready();
        $leftovers = static fn(): array => glob(TEMP_PATH . '/{InteLIS-CD4-Test-result-*,[0-9]*-*}', GLOB_BRACE) ?: [];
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
            $this->cd4Print();
            self::fail('the print reports the failed page');
        } catch (\App\Exceptions\SystemException $e) {
            self::assertStringContainsString('second page failed', $e->getMessage());
        }

        self::assertSame($before, $leftovers(), 'no page and no report is left behind');
        self::assertSame([1 => false, 2 => false], self::cd4Printed());
    }

    /** A result changed while the print ran is not the one printed, and is not recorded as printed. */
    #[RunInSeparateProcess]
    public function testCd4PrintLeavesAResultChangedMeanwhileUnprinted(): void
    {
        $this->cd4Ready();
        $this->whileJoining("UPDATE form_cd4 SET cd4_result = '999' WHERE cd4_id = 2");
        $this->cd4Print();

        self::assertSame([1 => true, 2 => false], self::cd4Printed());
    }

    /** The CrAg result is a result too: changed while the print ran, its sample is not recorded as printed. */
    #[RunInSeparateProcess]
    public function testCd4PrintLeavesACragResultChangedMeanwhileUnprinted(): void
    {
        $this->cd4Ready([1 => ['crag_test_results' => 'negative']]);
        $this->whileJoining("UPDATE form_cd4 SET crag_test_results = IF(cd4_id = 1, 'positive', 'negative')");
        $this->cd4Print();

        self::assertSame([1 => false, 2 => false], self::cd4Printed());
    }

    /** A reprint saved by someone else while this print ran is newer, and keeps its print date. */
    #[RunInSeparateProcess]
    public function testCd4PrintKeepsANewerPrintDate(): void
    {
        $this->cd4Ready();
        $this->whileJoining("UPDATE form_cd4 SET result_printed_datetime = '2026-10-01 12:05:00' WHERE cd4_id = 2");
        $this->cd4Print();

        $dates = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            'SELECT result_printed_datetime FROM form_cd4 WHERE cd4_id IN (1, 2) ORDER BY cd4_id'
        );
        $expected = ['2026-10-01 12:00:00', '2026-10-01 12:05:00'];
        self::assertSame($expected, array_column($dates, 'result_printed_datetime'));
    }

    /** When a save fails partway, nothing is recorded as printed, and no file is left behind. */
    #[RunInSeparateProcess]
    public function testCd4PrintThatFailsToSaveRecordsNothing(): void
    {
        $this->cd4Ready();
        $leftovers = static fn(): array => glob(TEMP_PATH . '/{InteLIS-CD4-Test-result-*,[0-9]*-*}', GLOB_BRACE) ?: [];
        $before = $leftovers();
        // The first sample's save goes through, and the second one's fails.
        $this->whileJoining("CREATE TRIGGER print_test_fail BEFORE UPDATE ON form_cd4 FOR EACH ROW BEGIN
            SET @print_saves = COALESCE(@print_saves, 0) + 1;
            IF @print_saves = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'save failed'; END IF;
            END");
        try {
            $this->cd4Print();
            self::fail('the print reports the failed save');
        } catch (\App\Exceptions\SystemException $e) {
            self::assertStringContainsString('save failed', $e->getMessage());
        } finally {
            \Tests\Support\LegacyAppHarness::db()->mysqli()->query('DROP TRIGGER IF EXISTS print_test_fail');
        }

        self::assertSame([1 => false, 2 => false], self::cd4Printed());
        self::assertSame(0, self::cd4PrintEvents());
        self::assertSame($before, $leftovers(), 'the failed print leaves no report and no pages behind');
    }

    /**
     * Samples 1 and 2, each as [print date, count, then data_sync on the LIS or
     * last_modified_datetime on the STS, then form_attributes' "kept"].
     *
     * @return list<array{?string, ?int, ?string, ?string}>
     */
    private static function cd4Stamps(string $place): array
    {
        $third = $place === 'lis' ? 'data_sync' : 'last_modified_datetime';
        $rows = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            "SELECT result_printed_on_{$place}_datetime AS printed,
                    JSON_EXTRACT(form_attributes, '$.result_printed_{$place}_count') AS n,
                    $third AS third, JSON_UNQUOTE(JSON_EXTRACT(form_attributes, '$.kept')) AS kept
               FROM form_cd4 WHERE cd4_id IN (1, 2) ORDER BY cd4_id"
        );
        return array_map(static fn(array $row): array => [
            $row['printed'],
            $row['n'] === null ? null : (int) $row['n'],
            $row['third'] === null ? null : (string) $row['third'],
            $row['kept'],
        ], $rows);
    }

    /** A sample with no result prints no page, and so is not recorded as printed. */
    #[RunInSeparateProcess]
    public function testCd4SampleWithNoResultIsNotRecordedAsPrinted(): void
    {
        $this->cd4Ready([2 => ['cd4_result' => null]]);
        $this->cd4Print();

        self::assertSame([1 => true, 2 => false], self::cd4Printed());
        self::assertSame(1, self::cd4PrintEvents());
    }

    /** A print whose pages cannot be joined saves nothing, though each page printed. */
    #[RunInSeparateProcess]
    public function testCd4PrintThatFailsToJoinRecordsNoPrint(): void
    {
        $this->cd4Ready();
        $container = \App\Registries\ContainerRegistry::getContainer();
        self::assertInstanceOf(\DI\Container::class, $container);
        $container->set(\App\Helpers\Pdf\PdfJoiner::class, new class implements \App\Helpers\Pdf\PdfJoiner {
            public function joinFiles(array $files, string $output): void
            {
                throw new \RuntimeException('Could not write the joined PDF');
            }
        });
        try {
            $this->cd4Print();
            self::fail('The print did not fail');
        } catch (\App\Exceptions\SystemException $e) {
            self::assertSame('Could not write the joined PDF', $e->getMessage());
        }

        self::assertSame([1 => false, 2 => false], self::cd4Printed());
        self::assertSame(0, self::cd4PrintEvents());
    }

    /**
     * The saves write only to the operator's lab's samples. A sample moved to
     * another lab while the print ran is that lab's, and is left as it is.
     */
    #[RunInSeparateProcess]
    public function testCd4PrintSavesNothingToAnotherLabsSample(): void
    {
        $this->cd4Ready();
        // Another lab takes sample 2 while the print runs.
        $this->whileJoining('UPDATE form_cd4 SET lab_id = 999999 WHERE cd4_id = 2');
        $this->cd4Print();

        self::assertSame([1 => true, 2 => false], self::cd4Printed());
    }

    /**
     * A PDF made elsewhere than the print page still counts as a print on the
     * LIS, but records no print event. On a standalone install it records
     * nothing.
     */
    #[RunInSeparateProcess]
    public function testCd4PdfFromElsewhereThanThePrintPageRecordsNoEvent(): void
    {
        $this->cd4Ready();
        $file = \App\Utilities\DownloadTokenUtility::resolve($this->cd4Print(source: 'email'), $reason);
        self::assertNotNull($file, "the PDF is made ($reason)");
        self::assertSame([1 => true, 2 => true], self::cd4Printed());
        self::assertSame(0, self::cd4PrintEvents());
    }

    #[RunInSeparateProcess]
    public function testCd4StandalonePdfFromElsewhereThanThePrintPageRecordsNothing(): void
    {
        $this->cd4Ready();
        $_SESSION['instance']['type'] = 'standalone';
        $file = \App\Utilities\DownloadTokenUtility::resolve($this->cd4Print(source: 'email'), $reason);
        self::assertNotNull($file, "the PDF is made ($reason)");
        self::assertSame(2, PdfFingerprint::of((string) file_get_contents($file))['pages'], 'one page a sample');

        $dates = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            'SELECT result_printed_datetime FROM form_cd4 WHERE cd4_id IN (1, 2)'
        );
        self::assertSame([null, null], array_column($dates, 'result_printed_datetime'));
        self::assertSame(0, self::cd4PrintEvents());
    }

    /** A standalone install records a sample's first print date, and keeps it on a reprint. */
    #[RunInSeparateProcess]
    public function testCd4StandalonePrintKeepsTheFirstPrintDate(): void
    {
        $this->cd4Ready([1 => ['result_printed_datetime' => '2026-09-30 16:00:00']]);
        $_SESSION['instance']['type'] = 'standalone';
        $this->cd4Print();

        $dates = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            'SELECT cd4_id, result_printed_datetime FROM form_cd4 WHERE cd4_id IN (1, 2) ORDER BY cd4_id'
        );
        self::assertSame('2026-09-30 16:00:00', $dates[0]['result_printed_datetime'], 'a reprint keeps the first date');
        self::assertNotNull($dates[1]['result_printed_datetime'], 'a first print records its date');
        self::assertSame(2, self::cd4PrintEvents());
    }

    /** @return array<int, bool> by cd4_id: whether the sample has a print date */
    private static function cd4Printed(): array
    {
        $printed = [];
        $rows = \Tests\Support\LegacyAppHarness::db()->rawQuery(
            'SELECT cd4_id, result_printed_datetime FROM form_cd4 WHERE cd4_id IN (1, 2) ORDER BY cd4_id'
        );
        foreach ($rows as $row) {
            $printed[(int) $row['cd4_id']] = $row['result_printed_datetime'] !== null;
        }
        return $printed;
    }

    private static function cd4PrintEvents(): int
    {
        return (int) \Tests\Support\LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'print-result'"
        )['n'];
    }

    #[RunInSeparateProcess]
    public function testCd4CompleteResultPrintsNoDraftMark(): void
    {
        $pdf = $this->cd4Pdf(['r_mandatory_fields' => 'sample_code']);

        foreach ([1, 2] as $page) {
            self::assertStringNotContainsString('DRAFT', self::watermarkText($pdf, $page), "page $page is no draft");
        }
    }

    /**
     * A lab with its own logo prints it in the header. The form chose the lab's
     * logo but never told the header which lab, so the header looked in the
     * wrong folder and printed no logo at all.
     */
    #[RunInSeparateProcess]
    public function testCd4HeaderPrintsTheLabsOwnLogo(): void
    {
        // An opaque logo, drawn here: the renderer keeps its pixels as they are,
        // so the header's picture can be matched against the lab's own file.
        $base = tempnam(sys_get_temp_dir(), 'cd4-lab-logo');
        $logo = "$base.png";
        $image = imagecreatetruecolor(96, 64);
        for ($y = 0; $y < 64; $y++) {
            for ($x = 0; $x < 96; $x++) {
                $colour = (int) imagecolorallocate($image, ($x * 5) % 256, ($y * 7) % 256, ($x * $y) % 256);
                imagesetpixel($image, $x, $y, $colour);
            }
        }
        imagepng($image, $logo);
        try {
            $pdf = $this->cd4Pdf([], $logo);
            $expected = PdfFingerprint::pixelHash($logo);
        } finally {
            unlink($logo);
            unlink($base);
        }
        self::assertSame(
            [$expected, $expected],
            self::headerLogos(PdfFingerprint::of($pdf)['images']),
            "every page's header prints the lab's own logo"
        );
    }

    /**
     * The pixels of each page's one header image, in page order.
     *
     * @param list<string> $images as PdfFingerprint lists them: "page top left width height pixels"
     * @return list<string>
     */
    private static function headerLogos(array $images): array
    {
        $logos = [];
        foreach ([1, 2] as $page) {
            $header = [];
            foreach ($images as $image) {
                $fields = explode(' ', $image);
                // The header is the top 150 px.
                if ((int) $fields[0] === $page && (float) $fields[1] < 150) {
                    $header[] = $fields[5];
                }
            }
            self::assertCount(1, $header, "page $page prints one logo in its header");
            $logos[] = $header[0];
        }
        return $logos;
    }

    /** The QR code linking to the STS prints only when the lab turns it on. */
    /** A sample with no unique ID has no view link: it prints without a QR code, and the other prints its own. */
    #[RunInSeparateProcess]
    public function testCd4SampleWithNoUniqueIdPrintsWithoutAQrCode(): void
    {
        $pdf = $this->cd4Pdf(['vl_report_qr_code' => 'yes'], sampleChanges: [2 => ['unique_id' => null]]);

        self::assertGreaterThan(0, self::qrInk($pdf, 1), 'page 1 prints its QR code');
        self::assertSame(0, self::qrInk($pdf, 2), 'page 2 prints none');
    }

    #[RunInSeparateProcess]
    public function testCd4QrCodePrintsOnlyWhenTurnedOn(): void
    {
        $pdf = $this->cd4Pdf(['vl_report_qr_code' => 'no']);

        foreach ([1, 2] as $page) {
            self::assertSame(0, self::qrInk($pdf, $page), "page $page prints no QR code");
        }
    }

    #[RunInSeparateProcess]
    public function testCd4QrCodePrintsOnEachPageWhenTurnedOn(): void
    {
        $pdf = $this->cd4Pdf(['vl_report_qr_code' => 'yes']);

        foreach ([1, 2] as $page) {
            self::assertGreaterThanOrEqual(2, self::qrInk($pdf, $page), "page $page prints the QR code");
        }
    }

    /**
     * The faintest ink in the middle of where the QR code prints: 150 to 180 mm
     * from the left and 158.5 to 188.5 mm from the top, ink cells 22 to 24 of
     * rows 23 to 25. A QR code darkens every one of them. It is drawn as vector
     * shapes, so its ink shows it.
     */
    private static function qrInk(string $pdf, int $page): int
    {
        $cells = [];
        foreach (PdfFingerprint::of($pdf)['ink'] as $line) {
            [$onPage, $row, $digits] = explode(' ', $line);
            if ((int) $onPage === $page && (int) $row >= 23 && (int) $row <= 25) {
                array_push($cells, ...str_split(substr($digits, 22, 3)));
            }
        }
        self::assertCount(9, $cells, "page $page has ink rows where the QR code prints");
        return (int) min($cells);
    }

    /**
     * Each page's QR code has no text on it, and opens that page's own sample
     * on the STS: the link it holds decrypts to the unique id of the sample
     * whose code the page prints.
     */
    #[RunInSeparateProcess]
    public function testCd4QrCodeOpensThePagesOwnSample(): void
    {
        $pdf = $this->cd4Pdf(['vl_report_qr_code' => 'yes']);

        $prefix = 'https://sts.example.org/cd4/results/view.php?q=';
        foreach (self::qrCodes($pdf) as $page => $code) {
            $found = preg_match('/CD4-TEST-000(\d)/', self::pageText($pdf, $page), $sample);
            self::assertSame(1, $found, "page $page prints a sample code");
            self::assertStringStartsWith($prefix, $code, "page $page holds one QR code");
            self::assertSame(
                'pdf-output-cd4-' . $sample[1] . '&&&qr',
                \App\Services\CommonService::decryptViewQRCode(urldecode(substr($code, strlen($prefix)))),
                "page $page links to sample {$sample[1]}"
            );
        }
    }
}
