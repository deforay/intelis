<?php

declare(strict_types=1);

namespace Tests\Integration;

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
     * listed sample 1's test. The mPDF report has no table, so TCPDF draws
     * these pages.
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
     * If mPDF fails, here because it cannot use its temporary folder, TCPDF draws
     * every page. The print stamps are already saved, so the report must arrive.
     */
    #[RunInSeparateProcess]
    public function testCustomTestsPrintFallsBackToTcpdfWhenMpdfFails(): void
    {
        $text = PdfFingerprint::plainText($this->customTestsPdf('tcpdf'));

        self::assertStringContainsString('GEN-TEST-0001', $text);
        self::assertStringContainsString('GEN-TEST-0002', $text);
        self::assertSame(2, $this->mpdfTries, 'mPDF was tried for each page');
        self::assertSame(2, substr_count($text, 'Powered by TCPDF'), 'TCPDF drew both pages');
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
}
