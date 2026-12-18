<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\InputSanitizer;
use App\Utilities\SampleExportUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const COUNTRY\DRC;
use const COUNTRY\CAMEROON;

final class SampleExportUtilityTest extends TestCase
{
    public static function storageProvider(): array
    {
        $slot = ['rack' => 'R2', 'box' => 'B7', 'position' => '14', 'volume' => '1.5'];
        return [
            'current saves: an object with storageCode' => [
                json_encode(['storage' => ['storageId' => 'x', 'storageCode' => 'FRZ-1'] + $slot]),
            ],
            'older saves: a JSON string with freezerCode' => [
                json_encode(['storage' => json_encode(['freezer' => null, 'freezerCode' => 'FRZ-1'] + $slot)]),
            ],
        ];
    }

    #[DataProvider('storageProvider')]
    public function testStorageSlotIsReadFromEitherSavedShape(string $formAttributes): void
    {
        $row = SampleExportUtility::prepareShared(['form_attributes' => $formAttributes], 'reason_for_result_changes');
        $slot = ['storage_freezer', 'storage_rack', 'storage_box', 'storage_position', 'storage_volume'];

        $this->assertSame(
            ['FRZ-1', 'R2', 'B7', '14', '1.5'],
            array_map(static fn(string $field) => $row[$field], $slot)
        );
    }

    public function testNoStorageLeavesTheSlotBlank(): void
    {
        foreach ([null, '', '{"ip_address":"1.2.3.4"}', '{"storage":null}'] as $formAttributes) {
            $row = SampleExportUtility::prepareShared(
                ['form_attributes' => $formAttributes],
                'reason_for_result_changes'
            );
            $this->assertSame('', $row['storage_freezer']);
            $this->assertSame('', $row['storage_volume']);
        }
    }

    public function testColumnsFollowTheirFormAndPatientRules(): void
    {
        $columns = [
            SampleExportUtility::text('Everyone', 'a'),
            SampleExportUtility::text('DRC only', 'b', ['forms' => [DRC]]),
            SampleExportUtility::text('Not DRC', 'c', ['exceptForms' => [DRC]]),
            SampleExportUtility::text('Patient', 'd', ['pii' => true]),
            SampleExportUtility::text('STS', 'e', ['sts' => true]),
        ];
        $headings = static fn(array $cols): array => array_column($cols, 'heading');

        $this->assertSame(
            ['Everyone', 'DRC only', 'Patient', 'STS'],
            $headings(SampleExportUtility::forForm($columns, DRC, true, false))
        );
        $this->assertSame(
            ['Everyone', 'Not DRC'],
            $headings(SampleExportUtility::forForm($columns, CAMEROON, false, true))
        );
    }

    public function testDetailColumnsOnlyComeOutWhenAskedFor(): void
    {
        $columns = [
            SampleExportUtility::text('Patient Name', 'a', ['pii' => true]),
            SampleExportUtility::text('Tested By', 'b', ['detail' => true]),
        ];
        $headings = static fn(array $cols): array => array_column($cols, 'heading');

        $this->assertSame(['Patient Name'], $headings(SampleExportUtility::forForm($columns, DRC, true, false, false)));
        $this->assertSame(
            ['Patient Name', 'Tested By'],
            $headings(SampleExportUtility::forForm($columns, DRC, true, false, true))
        );
    }

    public function testStaffNameColumnsAreDetailOnly(): void
    {
        $compact = array_column(
            SampleExportUtility::forForm(SampleExportUtility::recordColumns(), DRC, true, false, false),
            'heading'
        );
        foreach (['Tested By', 'Reviewed By', 'Approved By', 'Request Created By', 'Last Modified By'] as $heading) {
            $this->assertNotContains($heading, $compact);
        }
    }

    public function testAnalyzerReadingsAreWrittenAsOneLine(): void
    {
        $columns = array_column(SampleExportUtility::analyzerColumns(), 'value', 'heading');
        $readings = $columns['Analyzer Readings'];
        $row = ['analyzer_readings' => json_encode([
            ['name' => 'HIV-1 Ct', 'value' => '26.4', 'unit' => null],
            ['name' => '1006.C IC', 'value' => '15.70', 'unit' => 'CN'],
        ])];

        $this->assertSame('HIV-1 Ct: 26.4; 1006.C IC: 15.70 CN', $readings($row));
        $this->assertNull($readings(['analyzer_readings' => null]));
        $this->assertNull($readings([]), 'an export from before the column existed');
    }

    /** A reading synced from a lab is stored with "<" as "&lt;", and is written as the lab sent it. */
    public function testASyncedReadingIsWrittenAsTheLabSentIt(): void
    {
        $columns = array_column(SampleExportUtility::analyzerColumns(), 'value', 'heading');
        $stored = InputSanitizer::clean('[{"name":"Ct","value":"<Titer min","unit":null}]');

        $this->assertSame('Ct: <Titer min', $columns['Analyzer Readings'](['analyzer_readings' => $stored]));
    }

    /** A value that starts with "=" is written as text, not as a formula that runs when the file is opened. */
    public function testAValueThatLooksLikeAFormulaIsWrittenAsText(): void
    {
        $file = VAR_PATH . '/export-' . bin2hex(random_bytes(6)) . '.xlsx';
        $columns = [
            ['heading' => 'Patient', 'value' => static fn(array $r): string => $r['patient']],
            ['heading' => 'Count', 'value' => static fn(array $r): int => $r['count']],
        ];

        SampleExportUtility::writeXlsx(
            $file,
            [['id' => 1]],
            'id',
            static fn(array $ids): array => [1 => ['patient' => '=HYPERLINK("http://x","y")', 'count' => 5]],
            $columns
        );

        // Read the sheet itself: a reader turns any text starting with "=" back
        // into a formula cell, so only the file shows how it was written.
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file));
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($file);

        $this->assertStringNotContainsString('<f>', $sheet, 'No cell is stored as a formula.');
        $this->assertStringContainsString('=HYPERLINK(&quot;http://x&quot;,&quot;y&quot;)', $sheet);
    }

    public function testAModuleCanKeepARecordColumnUnderItsOwnHeading(): void
    {
        $headings = array_column(
            SampleExportUtility::without(SampleExportUtility::recordColumns(), 'Sample Status', 'Result Printed Date'),
            'heading'
        );

        $this->assertNotContains('Sample Status', $headings);
        $this->assertNotContains('Result Printed Date', $headings);
        $this->assertContains('Result Sent On', $headings);
        $this->assertSame($headings, array_values($headings));
    }

    public function testRejectionColumnsTakeTheirFormRule(): void
    {
        $columns = SampleExportUtility::rejectionColumns(['exceptForms' => [DRC]]);
        $headings = static fn(array $cols): array => array_column($cols, 'heading');

        $this->assertSame([], $headings(SampleExportUtility::forForm($columns, DRC, true, false, true)));
        $this->assertSame(
            ['Is Sample Rejected?', 'Rejection Reason'],
            $headings(SampleExportUtility::forForm($columns, CAMEROON, true, false, false))
        );
    }

    public function testACodedValueShowsItsLabel(): void
    {
        $result = SampleExportUtility::label('Result', 'result', ['1' => 'Positive', '2' => 'Negative'])['value'];

        $this->assertSame('Positive', $result(['result' => '1']));
        $this->assertSame('< 40', $result(['result' => '&lt; 40']), 'saved HTML-escaped, shown as typed');
        $this->assertNull($result(['result' => null]));
    }

    public function testLabelsFromALoaderAreLoadedOnceAtTheFirstRow(): void
    {
        $loads = 0;
        $column = SampleExportUtility::label('Result', 'result', static function () use (&$loads): array {
            $loads++;
            return ['1' => 'Positive'];
        });
        $this->assertSame(0, $loads, 'building the column list loads nothing');

        $result = $column['value'];
        $this->assertSame('Positive', $result(['result' => '1']));
        $this->assertSame('9', $result(['result' => '9']));
        $this->assertSame(1, $loads);
    }
}
