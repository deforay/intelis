<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Support\PdfOutputTestCase;

use const SAMPLE_STATUS\PENDING_APPROVAL;

/**
 * TB, CD4, Hepatitis and Custom Tests result PDFs. See Tests\Support\PdfOutputTestCase.
 */
final class PdfOtherResultOutputTest extends PdfOutputTestCase
{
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
     * ISO 15189 7.4.1.6: an unapproved result prints as preliminary, a result the
     * test marks critical is flagged, and the test's interpretation note prints.
     * Sample 1 (one test, Positive) awaits approval. Sample 2 is approved and has a
     * Negative and a Positive test: only the Positive card carries the mark.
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
        foreach ($pages as $page) {
            self::assertStringNotContainsString('PRELIMINARY', $page);
            self::assertStringNotContainsString('INTERPRETATION', $page);
            self::assertStringContainsString('*** End of report ***', $page);
        }
    }
}
