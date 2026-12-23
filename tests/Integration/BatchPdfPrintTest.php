<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\BatchService;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\PdfFingerprint;
use Tests\Support\ReadsBarcodes;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The batch worksheet prints return the PDF as the page's response.
 *
 * generate-batch-pdf.php used to end with exit, which skipped the response
 * path and ended any process that drove it, so no test could print one. A
 * print that exits again fails here, because the test never reaches its
 * assertions.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test that drives a page runs in its own process.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BatchPdfPrintTest extends TestCase
{
    use ReadsBarcodes;

    private const DATABASE = 'intelis_batch_pdf_print_test';

    private const BATCH_ID = 3;
    private const BATCH_CODE = 'BATCH-TEST-0003';

    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'activity_log',
        'roles', 'user_details', 'facility_details', 'geographical_divisions', 'instruments', 'instrument_controls',
        'batch_details', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
        'form_vl', 'form_tb', 'form_covid19', 'covid19_tests',
        'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
    ];

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    public static function printProvider(): array
    {
        return [
            'the worksheet' => ['/batch/generate-batch-pdf.php'],
            'the compact worksheet' => ['/batch/generate-compact-batch-pdf.php'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('printProvider')]
    public function testPrintReturnsThePdfAndRecordsThePrint(string $path): void
    {
        $this->boot();

        $body = $this->print($path, MiscUtility::sqid(self::BATCH_ID));

        self::assertStringStartsWith('%PDF-', $body);
        self::assertStringContainsString('%%EOF', substr($body, -32));
        $text = self::pdfText($body);
        if ($text !== null) {
            self::assertStringContainsString(self::BATCH_CODE, $text);
            self::assertStringContainsString('VL-TEST-0001', $text);
        }
        $printed = LegacyAppHarness::db()->rawQueryOne(
            'SELECT printed_datetime FROM batch_details WHERE batch_id = ?',
            [self::BATCH_ID]
        );
        self::assertNotEmpty($printed['printed_datetime']);
    }

    /**
     * The header is printed from the batch, and the creator's name on the full
     * worksheet. Nothing else of the creator's row is read, least of all the
     * password hash.
     */
    #[RunInSeparateProcess]
    #[DataProvider('headerProvider')]
    public function testOnlyTheColumnsTheWorksheetUsesAreRead(string $path, array $printed, array $columns): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('user_details', [
            'user_id' => 'creator-1', 'user_name' => 'Asha Creator', 'email' => 'asha@example.org',
            'login_id' => 'asha', 'password' => 'a-password-hash', 'status' => 'active',
        ]);
        $db->insert('instruments', [
            'instrument_id' => '1', 'machine_name' => 'Analyser', 'max_no_of_samples_in_a_batch' => 96,
            'status' => 'active',
        ]);
        // Printed before: a first print puts the result of its UPDATE in $bResult.
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', [
            'created_by' => 'creator-1', 'lab_assigned_batch_code' => 'LAB-0003',
            'printed_datetime' => '2026-10-02 09:00:00',
        ]);

        [$body, $batch] = self::printAndReadBatch($path);

        self::assertSame(self::BATCH_CODE, $batch['batch_code'] ?? null);
        // Exactly these, so a query back on b_d.* or u.* fails here.
        self::assertSame($columns, array_keys($batch));
        $text = self::pdfText($body);
        if ($text !== null) {
            foreach ($printed as $item) {
                self::assertStringContainsString($item, $text);
            }
        }
    }

    public static function headerProvider(): array
    {
        return [
            'the worksheet' => [
                '/batch/generate-batch-pdf.php',
                [self::BATCH_CODE, 'Created By : Asha Creator', 'Result On : 01-Oct-2026 10:00'],
                [
                    'batch_code', 'machine', 'position_type', 'label_order', 'control_names',
                    'batch_attributes', 'printed_datetime', 'user_name',
                ],
            ],
            // The compact header names no creator.
            'the compact worksheet' => [
                '/batch/generate-compact-batch-pdf.php',
                [self::BATCH_CODE . ' (01-Oct-2026 09:00', 'Lab Assigned Batch Code: LAB-0003'],
                [
                    'batch_code', 'lab_assigned_batch_code', 'request_created_datetime', 'machine',
                    'position_type', 'label_order', 'control_names', 'batch_attributes', 'printed_datetime',
                ],
            ],
        ];
    }

    public static function staleOrderProvider(): array
    {
        $cases = [];
        foreach (self::printProvider() as $name => [$path]) {
            foreach (['numeric', 'alpha-numeric'] as $positions) {
                $cases["$name, $positions positions"] = [$path, $positions, null, 'asc'];
            }
            $cases["$name, sorted by request date"] = [$path, 'numeric', 'requestCreated', 'asc'];
            $cases["$name, sorted by request date, latest first"] = [$path, 'numeric', 'requestCreated', 'desc'];
        }
        return $cases;
    }

    /**
     * The order was saved before the batch changed: it names sample 9, taken out
     * of the batch since, and not samples 2 and 4, put in since. The worksheet
     * keeps the saved arrangement (3, the control under the name the batch gave
     * it, then 1), leaves 9 out, and adds 2 and 4 at the end in the page's order:
     * by sample code, or by the sort saved with the batch. On the compact sheet
     * 3 and the control share a row, and 1 starts the next.
     */
    #[RunInSeparateProcess]
    #[DataProvider('staleOrderProvider')]
    public function testASamplePutInAfterTheOrderWasSavedIsPrinted(
        string $path,
        string $positions,
        ?string $sortBy,
        string $sortType
    ): void {
        $this->boot();
        $db = LegacyAppHarness::db();
        // Put in since: 2 and 4. By id: 2, 4. By sample code: 4, 2. By request date: 2, 4;
        // latest first: 4, 2.
        $samples = [
            2 => ['VL-TEST-0006', self::BATCH_ID, '2026-09-01 10:00:00'],
            3 => ['VL-TEST-0004', self::BATCH_ID, '2026-09-03 10:00:00'],
            4 => ['VL-TEST-0005', self::BATCH_ID, '2026-09-02 10:00:00'],
            9 => ['VL-TEST-0009', null, '2026-09-01 10:00:00'],
        ];
        foreach ($samples as $sampleId => [$code, $batchId, $created]) {
            $db->insert('form_vl', [
                'vl_sample_id' => $sampleId, 'unique_id' => 'batch-pdf-test-' . $sampleId, 'sample_code' => $code,
                'lab_id' => 5, 'sample_batch_id' => $batchId, 'result_status' => ACCEPTED,
                'request_created_datetime' => $created,
            ]);
        }
        $order = ['s_9', 's_3', 'in_house_controls_1', 's_1'];
        if ($positions === 'alpha-numeric') {
            $order = array_combine(['A1', 'A2', 'A3', 'A4'], $order);
        }
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', [
            'position_type' => $positions,
            'label_order' => json_encode($order),
            'control_names' => json_encode(['in_house_controls_1' => 'Positive QC']),
            'batch_attributes' => $sortBy === null
                ? null
                : json_encode(['sort_by' => $sortBy, 'sort_type' => $sortType]),
        ]);

        $body = $this->print($path, MiscUtility::sqid(self::BATCH_ID));

        self::assertStringStartsWith('%PDF-', $body);
        $text = self::pdfText($body);
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        self::assertStringNotContainsString('VL-TEST-0009', $text);
        // Samples 2 (VL-TEST-0006) and 4 (VL-TEST-0005) go at the end.
        $added = match (true) {
            $sortBy === null => ['VL-TEST-0005', 'VL-TEST-0006'],
            $sortType === 'desc' => ['VL-TEST-0005', 'VL-TEST-0006'],
            default => ['VL-TEST-0006', 'VL-TEST-0005'],
        };
        $printed = array_merge(['VL-TEST-0004', 'Positive QC', 'VL-TEST-0001'], $added);
        foreach ($printed as $item) {
            self::assertSame(1, substr_count($text, $item), "$item is printed once");
        }
        if ($path === '/batch/generate-compact-batch-pdf.php') {
            // Two cells to a row, so the text does not come out in order: read
            // the number each sample's cell carries.
            foreach ($printed as $n => $item) {
                if (str_starts_with($item, 'VL-')) {
                    $cell = '~\b' . ($n + 1) . '\. ?Sample ID : ' . $item . '~';
                    self::assertMatchesRegularExpression($cell, $text, "$item in cell " . ($n + 1));
                }
            }
            $rows = (string) self::pdfText($body, true);
            $shared = '~^.*VL-TEST-0004.*Positive QC.*$~m';
            self::assertMatchesRegularExpression($shared, $rows, 'sample 3 and the control share a row');
            $third = '~^.*Positive QC.*VL-TEST-0001.*$~m';
            self::assertDoesNotMatchRegularExpression($third, $rows, 'sample 1 starts the next');
        } else {
            $at = array_map(static fn(string $item): int|false => strpos($text, $item), $printed);
            $sorted = $at;
            sort($sorted);
            self::assertSame($sorted, $at, 'printed in the order ' . implode(', ', $printed));
        }
        if ($path === '/batch/generate-batch-pdf.php') {
            // Each position, then what is in it, on the next line.
            foreach ($printed as $n => $item) {
                $position = ($positions === 'alpha-numeric' ? 'A' : '') . ($n + 1) . '.';
                $pair = '~^' . preg_quote((string) $position, '~') . '\s*\n\s*' . preg_quote($item, '~') . '~m';
                self::assertMatchesRegularExpression($pair, $text, "$item at $position");
            }
            $sixth = $positions === 'alpha-numeric' ? 'A6' : '6';
            self::assertDoesNotMatchRegularExpression('~^' . $sixth . '\.$~m', $text, 'no sixth position');
        }
    }

    /**
     * An empty saved order with named controls prints those controls, under
     * their names, before the samples, as the positions page lists them.
     */
    #[RunInSeparateProcess]
    #[DataProvider('printProvider')]
    public function testAnEmptyOrderPrintsTheBatchsNamedControls(string $path): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', [
            'label_order' => '[]',
            'control_names' => json_encode(['calibrators_1' => 'Positive QC']),
        ]);

        $text = self::pdfText($this->print($path, MiscUtility::sqid(self::BATCH_ID)));
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        self::assertSame(1, substr_count($text, 'Positive QC'));
        self::assertSame(1, substr_count($text, 'VL-TEST-0001'));
        self::assertLessThan(strpos($text, 'VL-TEST-0001'), strpos($text, 'Positive QC'));
    }

    /**
     * An order that cannot be read (here cut short) is built again from the
     * batch's named controls, as the positions page builds it.
     */
    #[RunInSeparateProcess]
    #[DataProvider('printProvider')]
    public function testAnUnreadableOrderPrintsTheBatchsNamedControls(string $path): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', [
            'label_order' => '["s_1", "calibr',
            'control_names' => json_encode(['calibrators_1' => 'Positive QC']),
        ]);

        $text = self::pdfText($this->print($path, MiscUtility::sqid(self::BATCH_ID)));
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        self::assertSame(1, substr_count($text, 'Positive QC'));
        self::assertSame(1, substr_count($text, 'VL-TEST-0001'));
    }

    /**
     * The compact worksheet of a batch with no saved order puts two cells on a
     * row, counting the controls and the samples together: two controls of two
     * kinds fill the first row and the samples the next; one control shares its
     * row with the first sample. A1 to H12
     * positions used to stop it with a TypeError, and the rows were counted
     * apart for each kind of control and for the samples.
     */
    #[RunInSeparateProcess]
    #[DataProvider('compactRows')]
    public function testTheCompactWorksheetPutsTwoSamplesOnARow(string $positions, int $calibrators): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('form_vl', [
            'vl_sample_id' => 2, 'unique_id' => 'batch-pdf-test-2', 'sample_code' => 'VL-TEST-0000',
            'lab_id' => 5, 'sample_batch_id' => self::BATCH_ID, 'result_status' => ACCEPTED,
        ]);
        // Sample 3 has a result. The compact sheet lists it, as the full sheet does.
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', ['result' => null]);
        $db->insert('form_vl', [
            'vl_sample_id' => 3, 'unique_id' => 'batch-pdf-test-3', 'sample_code' => 'VL-TEST-0003',
            'lab_id' => 5, 'sample_batch_id' => self::BATCH_ID, 'result' => 'Target Not Detected',
            'result_status' => ACCEPTED,
        ]);
        // The counts come from the instrument page's controls for the test; the
        // columns on instruments are left over and must not count.
        $db->insert('instruments', [
            'instrument_id' => '1', 'machine_name' => 'Analyser', 'max_no_of_samples_in_a_batch' => 96,
            'number_of_manufacturer_controls' => 1, 'status' => 'active',
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'vl',
            'number_of_in_house_controls' => 1, 'number_of_calibrators' => $calibrators,
        ]);
        // Another test's controls on the same machine are not this batch's.
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'eid', 'number_of_manufacturer_controls' => 2,
        ]);
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', ['position_type' => $positions, 'label_order' => null]);

        $body = $this->print('/batch/generate-compact-batch-pdf.php', MiscUtility::sqid(self::BATCH_ID));

        $text = self::pdfText($body, true);
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        $row = static fn(string $first, string $second): string => '~^.*' . $first . '.*' . $second . '.*$~m';
        $because = 'neither the old instrument columns nor another test\'s controls count';
        self::assertStringNotContainsString('Manufacturer Control', $text, $because);
        self::assertSame(1, substr_count($text, 'VL-TEST-0003'), 'a sample with a result is listed');
        self::assertStringContainsString('Target Not Detected', $text);
        if ($calibrators === 1) {
            $controlsRow = $row('In-House Control 1', 'Calibrator 1');
            self::assertMatchesRegularExpression($controlsRow, $text, 'the controls share a row');
            $third = $row('Calibrator 1', 'VL-TEST-0000');
            self::assertDoesNotMatchRegularExpression($third, $text, 'no third cell on it');
            // By sample code, as the positions page lists them, not by insertion.
            $samplesRow = $row('VL-TEST-0000', 'VL-TEST-0001');
            self::assertMatchesRegularExpression($samplesRow, $text, 'the samples share the next');
            $last = $row('VL-TEST-0001', 'VL-TEST-0003');
            self::assertDoesNotMatchRegularExpression($last, $text, 'the third sample starts a row');
        } else {
            // One control: the first sample takes the other cell of its row.
            $shared = $row('In-House Control 1', 'VL-TEST-0000');
            self::assertMatchesRegularExpression($shared, $text, 'the first sample shares the control\'s row');
            self::assertSame(1, substr_count($text, 'VL-TEST-0001'), 'the second sample is printed');
            $samplesRow = $row('VL-TEST-0000', 'VL-TEST-0001');
            self::assertDoesNotMatchRegularExpression($samplesRow, $text, 'the second starts a row');
            $last = $row('VL-TEST-0001', 'VL-TEST-0003');
            self::assertMatchesRegularExpression($last, $text, 'and the third shares it');
        }
    }

    /**
     * With no saved order the full worksheet lists the instrument's controls for the
     * test, then the samples, on one run of positions: a sample never takes a
     * control's number.
     */
    #[RunInSeparateProcess]
    #[DataProvider('fullPositions')]
    public function testTheFullWorksheetNumbersControlsAndSamplesInOneRun(string $positions, array $expected): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('form_vl', [
            'vl_sample_id' => 2, 'unique_id' => 'batch-pdf-test-2', 'sample_code' => 'VL-TEST-0000',
            'lab_id' => 5, 'sample_batch_id' => self::BATCH_ID, 'result_status' => ACCEPTED,
        ]);
        $db->insert('instruments', [
            'instrument_id' => '1', 'machine_name' => 'Analyser', 'max_no_of_samples_in_a_batch' => 96,
            'status' => 'active',
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'vl',
            'number_of_in_house_controls' => 1, 'number_of_calibrators' => 1,
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'eid', 'number_of_manufacturer_controls' => 2,
        ]);
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', ['position_type' => $positions, 'label_order' => null]);

        $text = self::pdfText($this->print('/batch/generate-batch-pdf.php', MiscUtility::sqid(self::BATCH_ID)), true);
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        foreach ($expected as $position => $item) {
            $line = '~^\s*' . preg_quote((string) $position, '~') . '\.\s+' . preg_quote($item, '~') . '~m';
            self::assertMatchesRegularExpression($line, $text, "$item is at $position");
        }
        self::assertStringNotContainsString('Manufacturer Control', $text, 'another test\'s controls do not count');
    }

    public static function fullPositions(): array
    {
        // Sample 2 is VL-TEST-0000: by sample code it comes first, as on the positions page.
        $items = ['In-House Control 1', 'Calibrator 1', 'VL-TEST-0000', 'VL-TEST-0001'];
        return [
            'numeric' => ['numeric', array_combine(['1', '2', '3', '4'], $items)],
            'alpha-numeric' => ['alpha-numeric', array_combine(['A1', 'A2', 'A3', 'A4'], $items)],
        ];
    }

    /**
     * The covid19 type the worksheets are printed with reads the instrument's COVID-19
     * controls under either spelling: adding an instrument saves covid19, older rows
     * hold covid-19.
     */
    #[TestWith(['covid19'])]
    #[TestWith(['covid-19'])]
    public function testCovid19ReadsTheCovid19Controls(string $storedAs): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => $storedAs,
            'number_of_in_house_controls' => 2, 'number_of_calibrators' => 1,
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'vl', 'number_of_manufacturer_controls' => 3,
        ]);

        $counts = ContainerRegistry::get(BatchService::class)->instrumentControlCounts('1', 'covid19');

        self::assertSame([
            'number_of_in_house_controls' => 2,
            'number_of_manufacturer_controls' => 0,
            'number_of_calibrators' => 1,
        ], $counts);
    }

    /**
     * A fixed pool keeps a sample taken out of the batch, so the pooled TB worksheet
     * keeps the pool where the saved order put that sample: a cartridge already
     * labelled from an earlier print does not move.
     */
    #[RunInSeparateProcess]
    #[DataProvider('worksheetPaths')]
    public function testAFixedPoolKeepsItsPlaceWhenASampleLeavesTheBatch(string $path): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $pool = 'POOL-' . self::BATCH_CODE . '-1';
        foreach ([[1, null, $pool], [2, self::BATCH_ID, $pool], [3, self::BATCH_ID, null]] as [$tbId, $batch, $code]) {
            $db->insert('form_tb', [
                'tb_id' => $tbId, 'unique_id' => "batch-pdf-tb-$tbId", 'sample_code' => "TB-TEST-000$tbId",
                'lab_id' => 5, 'sample_batch_id' => $batch, 'pool_code' => $code, 'result_status' => ACCEPTED,
            ]);
        }
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', [
            'test_type' => 'tb',
            'label_order' => json_encode(['s_1', 'in_house_controls_1', 's_2', 's_3']),
            'control_names' => json_encode(['in_house_controls_1' => 'Positive QC']),
        ]);

        $text = self::pdfText($this->print($path, MiscUtility::sqid(self::BATCH_ID), 'tb'), true);
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        $cartridges = [1 => $pool, 2 => 'Positive QC', 3 => 'TB-TEST-0003'];
        foreach ($cartridges as $number => $cartridge) {
            $line = '~^\s*' . $number . '\s+' . preg_quote($cartridge, '~') . '(\s|$)~m';
            self::assertMatchesRegularExpression($line, $text, "cartridge $number is $cartridge");
        }
        foreach (['Pool of 2', 'Control', 'Single sample'] as $contents) {
            self::assertSame(1, substr_count($text, $contents), $contents);
        }
    }

    /** Each kind of control the instrument has for the test prints, and only those. */
    #[RunInSeparateProcess]
    #[DataProvider('worksheetPaths')]
    public function testTheInstrumentsControlsForTheTestPrint(string $path): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('instruments', [
            'instrument_id' => '1', 'machine_name' => 'Analyser', 'max_no_of_samples_in_a_batch' => 96,
            'status' => 'active',
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'vl', 'number_of_in_house_controls' => 1,
            'number_of_manufacturer_controls' => 2, 'number_of_calibrators' => 1,
        ]);
        $db->insert('instrument_controls', [
            'instrument_id' => '1', 'test_type' => 'eid', 'number_of_in_house_controls' => 4,
            'number_of_calibrators' => 3,
        ]);
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', ['label_order' => null]);

        $text = self::pdfText($this->print($path, MiscUtility::sqid(self::BATCH_ID)));
        if ($text === null) {
            self::markTestSkipped('pdftotext is needed to read the worksheet.');
        }
        // A label can wrap in its cell.
        $text = (string) preg_replace('~\s+~', ' ', $text);
        $printed = ['In-House Control 1', 'Manufacturer Control 1', 'Manufacturer Control 2', 'Calibrator 1'];
        foreach ($printed as $control) {
            self::assertStringContainsString($control, $text, "$control is printed");
        }
        foreach (['In-House Control 2', 'Manufacturer Control 3', 'Calibrator 2'] as $control) {
            self::assertStringNotContainsString($control, $text, "$control is another test's");
        }
    }

    public static function worksheetPaths(): array
    {
        return [
            'full' => ['/batch/generate-batch-pdf.php'],
            'compact' => ['/batch/generate-compact-batch-pdf.php'],
        ];
    }

    public static function compactRows(): array
    {
        return [
            'two controls, numeric positions' => ['numeric', 1],
            'two controls, alpha-numeric positions' => ['alpha-numeric', 1],
            'one control, numeric positions' => ['numeric', 0],
            'one control, alpha-numeric positions' => ['alpha-numeric', 0],
        ];
    }

    /**
     * An empty batch has no samples to tell whose it is, so it is its creator's
     * lab's. A lab user prints it only when the creator is of the user's lab: the
     * worksheet names the batch and its creator. A user and a creator with no lab
     * are of no lab, not of the same one.
     */
    #[RunInSeparateProcess]
    #[DataProvider('emptyBatchProvider')]
    public function testAnEmptyBatchPrintsOnlyForItsCreatorsLab(
        string $path,
        int $userLab,
        ?int $creatorLab,
        bool $prints
    ): void {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->insert('user_details', [
            'user_id' => 'creator-7', 'user_name' => 'Lab Seven Creator', 'login_id' => 'seven',
            'status' => 'active', 'testing_lab_id' => $creatorLab,
        ]);
        $db->whereEq('batch_id', self::BATCH_ID);
        $db->update('batch_details', ['created_by' => 'creator-7', 'label_order' => null]);
        $db->whereEq('vl_sample_id', 1);
        $db->update('form_vl', ['sample_batch_id' => null]);
        LegacyAppHarness::withSession(['roleId' => 2, 'accessType' => 'testing-lab', 'labId' => $userLab]);

        if (!$prints) {
            $this->expectException(SystemException::class);
            $this->expectExceptionCode(403);
        }
        $body = $this->print($path, MiscUtility::sqid(self::BATCH_ID));

        self::assertStringStartsWith('%PDF-', $body);
    }

    public static function emptyBatchProvider(): array
    {
        $cases = [];
        foreach (self::printProvider() as $name => [$path]) {
            $cases["$name, another lab's user"] = [$path, 8, 7, false];
            $cases["$name, the creator's lab's user"] = [$path, 7, 7, true];
            $cases["$name, a user and a creator with no lab"] = [$path, 0, null, false];
        }
        return $cases;
    }

    public static function barcodeFormats(): array
    {
        $cases = [];
        foreach (self::printProvider() as $name => [$path]) {
            $cases["$name, Code 39"] = [$path, 'C39', 'code39'];
            $cases["$name, Code 39 with a check character"] = [$path, 'C39+', 'code39'];
            $cases["$name, Code 128"] = [$path, 'C128', 'code128'];
            $cases["$name, QR code"] = [$path, 'QRCODE', 'qrcode'];
        }
        return $cases;
    }

    /**
     * Every sample of a long batch prints once, in its place, with a barcode a
     * scanner reads, in the lab's barcode format.
     */
    #[RunInSeparateProcess]
    #[DataProvider('barcodeFormats')]
    public function testEveryBarcodeOfALongBatchReads(string $path, string $format, string $scanner): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = ? WHERE name = 'barcode_format'", [$format]);
        $order = ['s_1'];
        for ($i = 2; $i <= 45; $i++) {
            $db->insert('form_vl', [
                'vl_sample_id' => $i, 'unique_id' => "batch-pdf-test-$i", 'lab_id' => 5,
                'sample_code' => sprintf('VL-TEST-%04d', $i), 'sample_batch_id' => self::BATCH_ID,
                'patient_art_no' => $i === 2 ? 'A <b> & C' : "PT-$i", 'result_status' => ACCEPTED,
            ]);
            $order[] = "s_$i";
        }
        $db->rawQuery('UPDATE batch_details SET label_order = ?', [json_encode($order)]);

        $pdf = $this->print($path, MiscUtility::sqid(self::BATCH_ID));

        $read = [];
        $pages = PdfFingerprint::of($pdf)['pages'];
        self::assertGreaterThan(1, $pages);
        for ($page = 1; $page <= $pages; $page++) {
            array_push($read, ...self::barcodes($pdf, $page, $scanner));
        }
        $codes = array_map(static fn(int $i): string => sprintf('VL-TEST-%04d', $i), range(1, 45));
        self::assertSame($format === 'C39+' ? array_map(self::withCheckCharacter(...), $codes) : $codes, $read);
        $text = (string) self::pdfText($pdf);
        self::assertStringContainsString('A <b> & C', $text, 'a value prints as text');
        if ($path === '/batch/generate-batch-pdf.php') {
            self::assertSame($pages, substr_count($text, 'BARCODE'), 'the labels print on each page');
        }
    }

    /** Code 39's check character: the sum of the characters' places in its alphabet, modulo 43. */
    private static function withCheckCharacter(string $code): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%';
        $sum = array_sum(array_map(static fn(string $c): int => (int) strpos($alphabet, $c), str_split($code)));
        return $code . $alphabet[$sum % 43];
    }

    /** A COVID-19 worksheet names its kit and each sample's remote ID. */
    #[RunInSeparateProcess]
    #[DataProvider('printProvider')]
    public function testCovid19WorksheetNamesItsKit(string $path): void
    {
        $this->boot();
        $db = LegacyAppHarness::db();
        $db->insert('form_covid19', [
            'covid19_id' => 1, 'unique_id' => 'batch-pdf-covid-1', 'sample_code' => 'COV-TEST-0001',
            'remote_sample_code' => 'R-COV-0001', 'patient_id' => 'PT-COV-1', 'lab_id' => 5,
            'sample_batch_id' => self::BATCH_ID, 'result' => 'negative', 'result_status' => ACCEPTED,
        ]);
        $db->insert('covid19_tests', [
            'covid19_id' => 1, 'test_name' => 'Kit A', 'kit_lot_no' => 'LOT-9', 'kit_expiry_date' => '2027-01-31',
            'sample_tested_datetime' => '2026-10-01 10:00:00', 'result' => 'negative',
        ]);
        $db->rawQuery("UPDATE batch_details SET test_type = 'covid19'");

        $text = (string) self::pdfText($this->print($path, MiscUtility::sqid(self::BATCH_ID), 'covid19'));

        foreach (['Kit A', 'LOT-9', '31-Jan-2027', 'COV-TEST-0001', 'R-COV-0001', 'PT-COV-1', 'Negative'] as $item) {
            self::assertStringContainsString($item, $text);
        }
    }

    #[RunInSeparateProcess]
    public function testUnknownBatchIsAnInvalidBatch(): void
    {
        $this->boot();

        $this->expectException(SystemException::class);
        $this->expectExceptionMessage('Invalid Batch');

        $this->print('/batch/generate-batch-pdf.php', MiscUtility::sqid(self::BATCH_ID + 1));
    }

    private function boot(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        foreach (['logo' => '', 'header' => 'Test Lab', 'barcode_format' => 'C39', 'key' => ''] as $name => $value) {
            $db->insert('global_config', ['display_name' => $name, 'name' => $name, 'value' => $value]);
        }
        $db->insert('facility_details', [
            'facility_id' => 5, 'facility_name' => 'Lab 5', 'facility_type' => 2, 'status' => 'active',
        ]);
        $db->insert('r_sample_status', ['status_id' => ACCEPTED, 'status_name' => 'Accepted', 'status' => 'active']);
        $db->insert('form_vl', [
            'vl_sample_id' => 1, 'unique_id' => 'batch-pdf-test-1', 'sample_code' => 'VL-TEST-0001',
            'lab_id' => 5, 'sample_batch_id' => self::BATCH_ID, 'result' => 'Target Not Detected',
            'sample_tested_datetime' => '2026-10-01 10:00:00', 'result_status' => ACCEPTED,
        ]);
        $db->insert('batch_details', [
            'batch_id' => self::BATCH_ID, 'machine' => '1', 'batch_code' => self::BATCH_CODE,
            'test_type' => 'vl', 'position_type' => 'numeric', 'label_order' => json_encode(['s_1']),
            'request_created_datetime' => '2026-10-01 09:00:00',
        ]);

        LegacyAppHarness::withSession(['labId' => 5, 'instance' => ['type' => 'vluser']]);
    }

    protected function tearDown(): void
    {
        $_GET = [];
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** The PDF's text, or null where pdftotext is not installed. $layout keeps the columns. */
    private static function pdfText(string $pdf, bool $layout = false): ?string
    {
        exec('command -v pdftotext', $found, $status);
        if ($status !== 0) {
            return null;
        }
        $file = tempnam(sys_get_temp_dir(), 'batch-pdf-');
        file_put_contents($file, $pdf);
        $text = shell_exec('pdftotext ' . ($layout ? '-layout ' : '') . escapeshellarg($file) . ' -');
        unlink($file);
        return (string) $text;
    }

    /**
     * Prints a worksheet by requiring the page here, so its $bResult can be read.
     *
     * @return array{string, array<string, mixed>} the PDF, and the batch row the page read
     */
    private static function printAndReadBatch(string $path): array
    {
        AppRegistry::set('request', (new ServerRequestFactory())
            ->createServerRequest('GET', $path)
            ->withQueryParams(['type' => 'vl', 'id' => MiscUtility::sqid(self::BATCH_ID)]));
        $bResult = [];
        ob_start();
        try {
            require APPLICATION_PATH . $path;
        } finally {
            $body = (string) ob_get_clean();
        }
        return [$body, $bResult];
    }

    private function print(string $path, string $id, string $type = 'vl'): string
    {
        // The prints read the query string, not a posted body
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', $path)
            ->withQueryParams(['type' => $type, 'id' => $id])
            ->withHeader('User-Agent', 'intelis-tests')
            ->withHeader('X-Forwarded-For', '127.0.0.1');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return (string) $handler->handle($request)->getBody();
    }
}
