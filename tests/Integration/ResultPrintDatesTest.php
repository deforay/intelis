<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\ResultPrintRecorder;
use App\Services\ResultQrCodeService;
use App\Utilities\DownloadTokenUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfOutputTestCase;

/**
 * Every test records its result prints the same way, through
 * App\Services\ResultPrintRecorder. A test type that saves its own print dates
 * fails here.
 *
 * Sample 1 was printed before and sample 2 was not, unless a test says otherwise.
 */
final class ResultPrintDatesTest extends PdfOutputTestCase
{
    /** The harness's frozen clock. */
    private const NOW = '2026-10-01 12:00:00';
    private const BEFORE = '2026-09-30 16:00:00';
    private const EDITED = '2026-09-30 17:00:00';

    /** @return array<string, array{string}> */
    public static function pdfProvider(): array
    {
        return ['Custom Test result' => ['generic-tests-result']];
    }

    /** @return iterable<string, array{string}> */
    public static function modules(): iterable
    {
        foreach (array_keys(self::PRINTED_MODULES) as $module) {
            yield $module => [$module];
        }
    }

    /** @return iterable<string, array{string, string}> each module by who prints it */
    public static function modulesByInstance(): iterable
    {
        foreach (array_keys(self::PRINTED_MODULES) as $module) {
            yield "$module on a LIS" => [$module, 'lis'];
            yield "$module on an STS" => [$module, 'sts'];
            yield "$module by a lab that works on the STS" => [$module, 'cloud'];
        }
    }

    /** @param array<int, array<string, ?string>> $changes */
    private function ready(string $module, string $instanceType, array $changes = []): void
    {
        $never = [
            'result_printed_datetime' => null, 'result_printed_on_lis_datetime' => null,
            'result_printed_on_sts_datetime' => null, 'result_dispatched_datetime' => null,
            'last_modified_datetime' => self::EDITED, 'data_sync' => '1', 'form_attributes' => '{"kept": "yes"}',
        ];
        $this->resultReady($module, [], [1 => ($changes[1] ?? []) + $never, 2 => ($changes[2] ?? []) + $never]);
        $_SESSION['instance']['type'] = $instanceType;
        $_SESSION['userName'] = 'Test User';
    }

    /** @return array<string, mixed> */
    private static function saved(string $module, int $id): array
    {
        [$table, $key] = self::PRINTED_MODULES[$module];
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT * FROM $table WHERE $key = ?", [$id]);
        $attributes = json_decode((string) $row['form_attributes'], true) ?: [];
        return [
            'printed' => $row['result_printed_datetime'],
            'lis' => $row['result_printed_on_lis_datetime'],
            'sts' => $row['result_printed_on_sts_datetime'],
            'dispatched' => $row['result_dispatched_datetime'],
            'modified' => $row['last_modified_datetime'],
            'sync' => (int) $row['data_sync'],
            'lis_count' => $attributes['result_printed_lis_count'] ?? null,
            'sts_count' => $attributes['result_printed_sts_count'] ?? null,
            'kept' => $attributes['kept'] ?? null,
        ];
    }

    private static function events(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM activity_log WHERE event_type = 'print-result'"
        )['n'];
    }

    #[RunInSeparateProcess]
    #[DataProvider('modulesByInstance')]
    public function testAPrintSavesItsDates(string $module, string $by): void
    {
        // A lab that works on the STS prints as a lab. No other install has to hear of it.
        $place = $by === 'sts' ? 'sts' : 'lis';
        $on = "result_printed_on_{$place}_datetime";
        $this->ready($module, $by === 'lis' ? 'vluser' : 'remoteuser', [1 => [
            $on => self::BEFORE, 'result_printed_datetime' => self::BEFORE,
            'form_attributes' => json_encode(['kept' => 'yes', "result_printed_{$place}_count" => 3]),
        ]]);
        $_SESSION['accessType'] = $by === 'sts' ? 'collection-site' : 'testing-lab';
        $_SESSION['labId'] = 5;
        $file = DownloadTokenUtility::resolve($this->resultPrint($module, ids: '1,2'), $reason);
        self::assertNotNull($file, (string) $reason);

        $none = ['dispatched' => null, 'lis' => null, 'sts' => null, 'lis_count' => null, 'sts_count' => null];
        // A reprint: the first date stays, and nothing is sent or moved.
        self::assertEquals(
            [$place => self::BEFORE, "{$place}_count" => 4] + $none
                + ['printed' => self::NOW, 'modified' => self::EDITED, 'sync' => 1, 'kept' => 'yes'],
            self::saved($module, 1)
        );
        // A first print: the LIS queues the row for the STS, and the STS moves it into the lab's sync window.
        self::assertEquals(
            [$place => self::NOW, "{$place}_count" => 1] + $none + [
                'printed' => self::NOW,
                'modified' => $place === 'sts' ? self::NOW : self::EDITED,
                'sync' => $by === 'lis' ? 0 : 1,
                'kept' => 'yes',
            ],
            self::saved($module, 2)
        );
        self::assertSame(2, self::events());
    }

    /** Someone who scans the QR code on a report looks at it. Nothing was printed. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAReportOpenedFromItsQrCodeIsNotPrinted(string $module): void
    {
        $this->ready($module, 'vluser');
        $before = self::saved($module, 1);
        $path = "/$module/results/generate-result-pdf.php";
        $request = LegacyAppHarness::withPost(['id' => '1', 'source' => 'print'], $path);
        $token = trim($this->body(ResultQrCodeService::asView($request)));

        self::assertNotNull(DownloadTokenUtility::resolve($token, $reason), (string) $reason);
        self::assertSame($before, self::saved($module, 1));
        self::assertSame(0, self::events());
    }

    /** Only the page a code opens marks a view. A browser cannot keep its print out of the history. */
    #[RunInSeparateProcess]
    public function testAPrintThatSaysItIsAViewStillCounts(): void
    {
        $this->ready('vl', 'vluser');
        $this->resultPrint('vl', ids: '1', post: ['type' => 'qr', 'resultQrView' => '1']);

        self::assertSame(self::NOW, self::saved('vl', 1)['printed']);
        self::assertSame(1, self::events());
    }

    /** The report shows which print it is. A look at it is not one more. */
    #[RunInSeparateProcess]
    public function testAReportOpenedFromItsQrCodeShowsTheNumberOfTheLastPrint(): void
    {
        $this->ready('eid', 'vluser');
        $number = static function (int $count, bool $view): int {
            $request = LegacyAppHarness::withPost([]);
            AppRegistry::set('request', $view ? ResultQrCodeService::asView($request) : $request);
            $recorder = new ResultPrintRecorder(
                LegacyAppHarness::db(),
                ContainerRegistry::get(CommonService::class),
                'form_eid',
                'eid_id',
                ['result'],
                true
            );
            return $recorder->printNumber([
                'result_printed_on_lis_datetime' => self::BEFORE,
                'form_attributes' => json_encode(['result_printed_lis_count' => $count]),
            ]);
        };

        self::assertSame([3, 2, 1], [$number(2, false), $number(2, true), $number(0, true)]);
    }

    /** The first sample's save goes through and the second one's fails. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAPrintThatFailsSavesNoDates(string $module): void
    {
        $this->ready($module, 'vluser');
        $table = self::PRINTED_MODULES[$module][0];
        $mysqli = LegacyAppHarness::db()->mysqli();
        $mysqli->query("CREATE TRIGGER print_dates_fail BEFORE UPDATE ON $table FOR EACH ROW BEGIN
            SET @print_saves = COALESCE(@print_saves, 0) + 1;
            IF @print_saves = 2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'save failed'; END IF;
            END");
        $files = static fn(): array => glob(TEMP_PATH . '/*') ?: [];
        $before = $files();
        try {
            $this->resultPrint($module, ids: '1,2');
            self::fail('the print reports the failed save');
        } catch (SystemException $e) {
            self::assertStringContainsString('save failed', $e->getMessage());
        } finally {
            $mysqli->query('DROP TRIGGER IF EXISTS print_dates_fail');
        }

        foreach ([1, 2] as $id) {
            self::assertNull(self::saved($module, $id)['printed'], "sample $id is not printed");
            self::assertNull(self::saved($module, $id)['lis'], "sample $id is not printed");
        }
        self::assertSame(0, self::events());
        self::assertSame([], array_values(array_diff($files(), $before)), 'no report and no pages are left behind');
    }

    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testASampleWithNoPageIsNotPrinted(string $module): void
    {
        $none = match ($module) {
            'cd4' => ['cd4_result' => null, 'crag_test_results' => null],
            'hepatitis' => ['hcv_vl_count' => null, 'hbv_vl_count' => null],
            default => ['result' => null],
        };
        $this->ready($module, 'vluser', [2 => $none]);
        $this->resultPrint($module, ids: '1,2');

        self::assertSame(self::NOW, self::saved($module, 1)['printed']);
        if ($module === 'tb') {
            return; // A TB sample prints its tests, also with no final result.
        }
        self::assertNull(self::saved($module, 2)['printed']);
        self::assertNull(self::saved($module, 2)['lis']);
        self::assertSame(1, self::events());
    }

    /** A standalone install keeps the first print date, and saves only what its print page printed. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAStandaloneInstallKeepsTheFirstPrintDate(string $module): void
    {
        $this->ready($module, 'standalone', [1 => ['result_printed_datetime' => self::BEFORE]]);
        $this->resultPrint($module, ids: '1,2');

        self::assertSame(self::BEFORE, self::saved($module, 1)['printed']);
        self::assertSame(self::NOW, self::saved($module, 2)['printed']);
        // A CD4 print never sets the dispatch date.
        self::assertSame($module === 'cd4' ? null : self::NOW, self::saved($module, 2)['dispatched']);
        self::assertSame(2, self::events());
    }

    /** A dispatch date the lab entered stays when the result is first printed. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAFirstPrintKeepsTheDispatchDate(string $module): void
    {
        $this->ready($module, 'standalone', [2 => ['result_dispatched_datetime' => self::BEFORE]]);
        $this->resultPrint($module, ids: '1,2');

        self::assertSame(self::NOW, self::saved($module, 2)['printed']);
        self::assertSame(self::BEFORE, self::saved($module, 2)['dispatched']);
    }

    /**
     * A result changed while the print runs is not the one on paper. The first
     * sample's save comes before the second one's, so it changes the second here.
     */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAResultChangedDuringThePrintIsNotPrinted(string $module): void
    {
        $this->ready($module, 'vluser');
        $change = self::change($module);
        $mysqli = LegacyAppHarness::db()->mysqli();
        $mysqli->query("CREATE TRIGGER print_dates_edit AFTER INSERT ON activity_log FOR EACH ROW
            $change");
        try {
            $this->resultPrint($module, ids: '1,2');
        } finally {
            $mysqli->query('DROP TRIGGER IF EXISTS print_dates_edit');
        }

        self::assertSame(self::NOW, self::saved($module, 1)['printed']);
        self::assertNull(self::saved($module, 2)['printed']);
        self::assertNull(self::saved($module, 2)['lis']);
    }

    /** A report also prints the comments of the lab, so changing only those makes its page an old one. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testCommentsChangedDuringThePrintAreNotPrinted(string $module): void
    {
        $this->assertNotPrintedAfter($module, "lab_tech_comments = 'changed'");
    }

    #[RunInSeparateProcess]
    #[TestWith(["cd4_result_percentage = '99'"])]
    #[TestWith(["is_sample_rejected = 'yes'"])]
    #[TestWith(["reason_for_sample_rejection = '99'"])]
    #[TestWith(["result_status = 99"])]
    public function testACd4FieldChangedDuringThePrintIsNotPrinted(string $edit): void
    {
        $this->assertNotPrintedAfter('cd4', $edit);
    }

    private function assertNotPrintedAfter(string $module, string $edit): void
    {
        [$table, $key] = self::PRINTED_MODULES[$module];
        $this->ready($module, 'vluser');
        $mysqli = LegacyAppHarness::db()->mysqli();
        $mysqli->query("CREATE TRIGGER print_dates_edit AFTER INSERT ON activity_log FOR EACH ROW
            UPDATE $table SET $edit WHERE $key = 2");
        try {
            $this->resultPrint($module, ids: '1,2');
        } finally {
            $mysqli->query('DROP TRIGGER IF EXISTS print_dates_edit');
        }

        self::assertSame(self::NOW, self::saved($module, 1)['printed']);
        self::assertNull(self::saved($module, 2)['printed']);
    }

    /** The SQL that changes the results of sample 2, as an edit does. */
    private static function change(string $module): string
    {
        [$table, $key] = self::PRINTED_MODULES[$module];
        $change = match ($module) {
            'vl' => "result_value_log = '9.99'",
            'cd4' => "cd4_result = '999'",
            'hepatitis' => "hcv_vl_count = '999'",
            'eid' => "result = 'changed'",
            // The results are in rows of their own, whose saves move this date.
            default => "last_modified_datetime = '2026-10-01 11:59:00'",
        };
        return "UPDATE $table SET $change WHERE $key = 2";
    }

    /** @return array{file: ?string, printed: list<string>, changed: list<string>} what a print page is told */
    private function details(string $module, string $ids): array
    {
        $answer = json_decode($this->resultPrint($module, ids: $ids, post: ['answer' => 'json']), true);
        self::assertIsArray($answer);
        sort($answer['printed']);
        return $answer;
    }

    private static function assertOpens(?string $token): void
    {
        self::assertNotNull(DownloadTokenUtility::resolve((string) $token, $reason), (string) $reason);
    }

    /** Sample 1 was printed before. Both have a print date now, so both leave the "not yet printed" list. */
    #[RunInSeparateProcess]
    #[DataProvider('modulesByInstance')]
    public function testThePrintPageHearsWhichSamplesArePrinted(string $module, string $by): void
    {
        $place = $by === 'sts' ? 'sts' : 'lis';
        $this->ready($module, $by === 'lis' ? 'vluser' : 'remoteuser', [1 => [
            "result_printed_on_{$place}_datetime" => self::BEFORE, 'result_printed_datetime' => self::BEFORE,
        ]]);
        $_SESSION['accessType'] = $by === 'sts' ? 'collection-site' : 'testing-lab';
        $_SESSION['labId'] = 5;
        $answer = $this->details($module, '1,2');

        self::assertSame(['1', '2'], $answer['printed']);
        self::assertSame([], $answer['changed']);
        self::assertOpens($answer['file']);
    }

    /** On a standalone install a reprint saves no date. The sample is still a printed one. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAStandaloneReprintIsStillPrinted(string $module): void
    {
        $this->ready($module, 'standalone', [1 => ['result_printed_datetime' => self::BEFORE]]);
        $answer = $this->details($module, '1,2');

        self::assertSame(['1', '2'], $answer['printed']);
        self::assertSame([], $answer['changed']);
    }

    /** The PDF still opens for the other sample, and the page can name the one that changed. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testThePrintPageHearsWhichResultChanged(string $module): void
    {
        $this->ready($module, 'vluser');
        $this->whileJoining(self::change($module));
        $answer = $this->details($module, '1,2');

        self::assertSame(['1'], $answer['printed']);
        self::assertCount(1, $answer['changed']);
        self::assertStringContainsString('0002', $answer['changed'][0]);
        self::assertOpens($answer['file']);
        self::assertSame(2, self::events(), 'the PDF holds both pages');
    }

    /** A PDF with only old results does not open, also when the sample was printed before. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAPdfWithOnlyChangedResultsIsNotOffered(string $module): void
    {
        $this->ready($module, 'vluser', [2 => [
            'result_printed_on_lis_datetime' => self::BEFORE, 'result_printed_datetime' => self::BEFORE,
        ]]);
        $this->whileJoining(self::change($module));
        $files = static fn(): array => glob(TEMP_PATH . '/*.pdf') ?: [];
        $before = $files();
        $answer = $this->details($module, '2');

        self::assertNull($answer['file']);
        self::assertSame(['2'], $answer['printed'], 'its first print date stays');
        self::assertCount(1, $answer['changed']);
        self::assertSame([], array_values(array_diff($files(), $before)), 'the old PDF is deleted');
        self::assertSame(0, self::events(), 'nobody got the PDF');
    }

    /** Other pages, such as the import summary, open the PDF also when its results changed. */
    #[RunInSeparateProcess]
    #[DataProvider('modules')]
    public function testAnOldPdfThatStillOpensIsInTheActivityLog(string $module): void
    {
        $this->ready($module, 'vluser');
        $this->whileJoining(self::change($module));

        self::assertOpens($this->resultPrint($module, ids: '2'));
        self::assertSame(1, self::events());
    }
}
