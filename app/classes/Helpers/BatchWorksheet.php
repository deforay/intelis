<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Helpers\Pdf\BarcodeImage;
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Services\BatchService;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\TbPoolService;
use App\Services\TestsService;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;

/**
 * A batch's worksheet: its samples and controls, each at its position. The full
 * sheet has a row for each, the compact one a box, two to a row.
 */
final readonly class BatchWorksheet
{
    private const string CSS = <<<'CSS'
        body { font-size: 9pt; color: #111; }
        table { border-collapse: collapse; width: 100%; }
        .small { font-size: 7pt; }
        .muted { font-size: 7.5pt; color: #555; }
        table.head td { vertical-align: top; padding-bottom: 1.5mm; }
        .title { font-size: 12pt; font-weight: bold; }
        div.rule { border-top: 0.4mm solid #222; height: 2mm; }
        table.kit td { font-size: 8pt; padding: 1mm 0 2mm 0; }
        table.rows th { background-color: #e9ecef; font-size: 8pt; border-bottom: 0.3mm solid #222;
            padding: 2mm 1mm; text-align: center; }
        table.rows td { border-bottom: 0.2mm solid #888; height: 15mm; padding: 1mm; text-align: center;
            vertical-align: middle; }
        table.rows td.control { height: 8mm; background-color: #f6f7f8; }
        table.rows td.name { text-align: left; padding-left: 7mm; }
        table.boxes td { width: 50%; height: 25mm; border: 0.2mm solid #888; padding: 2.5mm 2mm; text-align: center;
            vertical-align: top; font-size: 8.5pt; }
        table.boxes td.control { background-color: #f6f7f8; }
        .gap { font-size: 3pt; }
        table.cartridges th { background-color: #e9ecef; font-size: 8pt; border: 0.2mm solid #888; padding: 2mm 1mm;
            text-align: center; }
        table.cartridges td { border: 0.2mm solid #888; padding: 2mm; text-align: center; vertical-align: middle; }
        table.cartridges td.contents { text-align: left; }
        CSS;

    /** The tests whose worksheet names the patient, until the batch's positions are saved. */
    private const array NAMES_PATIENT = ['hepatitis', 'tb', 'generic-tests'];

    public function __construct(
        private DatabaseService $db,
        private CommonService $general,
        private BatchService $batches,
        private TbPoolService $pools,
        private PdfRenderer $renderer,
    ) {
    }

    /**
     * The worksheet, as a PDF.
     *
     * @param array<string, mixed> $batch the batch_details row, with its creator's user_name for the full sheet
     * @param list<int> $sampleIds the batch's samples, from SampleAccessService::batchSamplesTheUserMayPrint()
     */
    public function pdf(array $batch, int $batchId, string $type, array $sampleIds, bool $compact = false): string
    {
        [$body, $batch['label_order']] = $this->positions($batch, $batchId, $type, $sampleIds, $compact);
        // A pooled batch is run cartridge by cartridge, so its worksheet lists the
        // cartridges instead of the samples one by one. Its controls come from the
        // saved order: pools are made only when the positions are saved.
        if ($type === 'tb') {
            $body = $this->pooled($batch, $batchId) ?: $body;
        }
        if ($type === 'covid19') {
            $body = $this->kit($batchId) . $body;
        }
        return $this->renderer->render($compact
            ? new PrintDocument(
                body: $body,
                header: self::compactHeader($batch),
                footer: '<div class="small" style="text-align:center;">' . self::page() . '</div>',
                title: _translate('LIS BATCH'),
                css: self::CSS,
                marginTop: 16,
                marginRight: 12,
                marginBottom: 14,
                marginLeft: 12,
                marginHeader: 8,
                marginFooter: 6,
            )
            : new PrintDocument(
                body: $body,
                header: $this->header($batch, $batchId, $type),
                footer: '<table class="small"><tr><td style="width:70%;">' . _htmlTranslate('Batch file generated on')
                    . ' : ' . self::now() . '</td><td style="width:30%;text-align:right;">' . self::page()
                    . '</td></tr></table>',
                title: _translate('LIS BATCH PDF'),
                css: self::CSS,
                marginTop: 25,
                marginRight: 12,
                marginBottom: 16,
                marginLeft: 12,
                marginHeader: 8,
                marginFooter: 7,
            ));
    }

    /**
     * The rows or boxes, and the batch's order made to match its samples now, for
     * the pools: see BatchService::worksheetOrder().
     *
     * @param array<string, mixed> $batch
     * @param list<int> $sampleIds
     * @return array{string, mixed}
     */
    private function positions(array $batch, int $batchId, string $type, array $sampleIds, bool $compact): array
    {
        $test = TestsService::getAllData($type);
        $order = $batch['label_order'];
        $controlNames = json_decode((string) ($batch['control_names'] ?? ''), true);
        $usesSavedOrder = BatchService::usesSavedOrder($batch);
        $saved = json_decode((string) $order, true);
        if (!is_array($saved) && trim((string) $order) !== '') {
            // Built again from the batch's controls if it names them, and otherwise listed as a new batch
            LoggerUtility::logError('Batch worksheet: unreadable label_order', [
                'batch_id' => $batchId,
                'type' => $type,
                'compact' => $compact,
            ]);
        }

        $sorted = $this->batches->sortedBatchSampleIds(
            $batch,
            $batchId,
            $test['tableName'],
            $test['primaryKey'],
            $sampleIds
        );
        if ($usesSavedOrder) {
            $saved = is_array($saved) ? $saved : [];
            // A fixed pool keeps a sample taken out of the batch, so the pools' order keeps every saved sample
            $order = BatchService::worksheetOrder($saved, $sorted, $controlNames, true);
            $entries = BatchService::worksheetOrder($saved, $sorted, $controlNames);
        } else {
            // As the positions page lists a batch with no saved order: the
            // instrument's controls for this test, then the samples.
            $entries = [];
            foreach ($this->batches->instrumentControlCounts($batch['machine'], $type) as $kind => $count) {
                for ($i = 1; $i <= $count; $i++) {
                    $entries[] = str_replace('number_of_', '', $kind) . "_$i";
                }
            }
            array_push($entries, ...array_map(static fn(int $id): string => "s_$id", $sorted));
        }

        $samples = $this->samples($test, $batchId, $type, !$usesSavedOrder);
        if ($compact && !$usesSavedOrder) {
            $samples = array_filter($samples, static fn(array $sample): bool => $sample['result'] === null);
        }
        $isSample = static fn(string $entry): bool => preg_match('/^s_\d+$/', $entry) === 1;
        $entries = array_values(array_filter(
            $entries,
            static fn(string $entry): bool => !$isSample($entry) || isset($samples[(int) substr($entry, 2)])
        ));

        // Past H12 the positions go on 97, 98 ...
        $plate = !$compact && ($batch['position_type'] ?? '') === 'alpha-numeric'
            ? BatchService::platePositions(count($entries))
            : [];
        $cells = [];
        foreach ($entries as $index => $entry) {
            $position = self::e((string) ($plate[$index] ?? $index + 1)) . '.';
            $cells[] = $isSample($entry)
                ? [$position, $samples[(int) substr($entry, 2)], '']
                : [$position, null, BatchService::controlLabel($entry, $controlNames)];
        }
        return [$compact ? $this->boxes($cells, $type) : $this->rows($cells, $type), $order];
    }

    /**
     * What the worksheet prints of each of the batch's samples, by ID.
     *
     * @param array<string, mixed> $test from TestsService::getAllData()
     * @return array<int, array<string, ?string>>
     */
    private function samples(array $test, int $batchId, string $type, bool $mayNamePatient): array
    {
        $result = $type === 'cd4' ? 'cd4_result' : 'result';
        $patientColumns = [$test['patientId'], $test['patientFirstName'], $test['patientLastName']];
        $rows = $this->db->rawQuery(
            "SELECT {$test['primaryKey']} AS id, sample_code, remote_sample_code, lab_assigned_code, is_encrypted,
                lot_number, lot_expiration_date, $result AS result, " . implode(', ', array_filter($patientColumns)) . "
                FROM {$test['tableName']} WHERE sample_batch_id = ?" . $this->labScope(),
            [(string) $batchId]
        ) ?: [];

        $key = (string) $this->general->getGlobalConfig('key');
        $names = $mayNamePatient && in_array($type, self::NAMES_PATIENT, true);
        $samples = [];
        foreach ($rows as $row) {
            $patient = [];
            foreach ($names ? $patientColumns : [$test['patientId']] as $column) {
                $value = (string) ($row[$column] ?? '');
                $patient[] = $value !== '' && $row['is_encrypted'] === 'yes'
                    ? (string) $this->general->crypto('decrypt', $value, $key)
                    : $value;
            }
            $row['patient'] = trim(implode(' ', array_filter($patient, static fn(string $v): bool => $v !== '')));
            $row['lot_expiration_date'] = DateUtility::humanReadableDateFormat($row['lot_expiration_date'] ?? '');
            $samples[(int) $row['id']] = $row;
        }
        return $samples;
    }

    /** @param list<array{string, ?array<string, ?string>, string}> $cells position, sample, or a control's label */
    private function rows(array $cells, string $type): string
    {
        $columns = $type === 'covid19'
            ? [
                [_htmlTranslate('Pos.'), 7],
                [_htmlTranslate('Sample ID'), 18],
                [_htmlTranslate('BARCODE'), 30],
                [_htmlTranslate('Remote Sample ID'), 17],
                [_htmlTranslate('Patient Code'), 14],
                [_htmlTranslate('Test Result'), 14],
            ]
            : [
                [_htmlTranslate('Pos.'), 7],
                [_htmlTranslate('Sample ID'), 19],
                [_htmlTranslate('BARCODE'), 31],
                [_htmlTranslate('Patient Code'), 15],
                // The label holds a line break
                [_translate('Lot Number / <br>Exp. Date'), 13],
                [_htmlTranslate('Test Result'), 15],
            ];
        $html = '<table class="rows"><thead><tr>';
        foreach ($columns as [$label, $width]) {
            $html .= '<th style="width:' . $width . '%;">' . $label . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($cells as [$position, $sample, $control]) {
            if ($sample === null) {
                // The last three cells stay, to write in
                $html .= '<tr><td class="control">' . $position . '</td><td class="control name" colspan="2">'
                    . $control . '</td>' . str_repeat('<td class="control"></td>', 3) . '</tr>';
                continue;
            }
            $values = $type === 'covid19'
                ? [self::e($sample['remote_sample_code']), self::e($sample['patient'])]
                : [self::e($sample['patient']), self::lines($sample['lot_number'], $sample['lot_expiration_date'])];
            $labCode = trim((string) $sample['lab_assigned_code']);
            $html .= '<tr><td>' . $position . '</td><td><b>' . self::e($sample['sample_code']) . '</b>'
                . ($labCode === '' ? '' : '<br><span class="muted">' . self::e($labCode) . '</span>') . '</td><td>'
                . $this->barcode($sample['sample_code'], 50, 9) . '</td><td>' . implode('</td><td>', $values)
                . '</td><td>' . self::e(ucwords((string) $sample['result'])) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** @param list<array{string, ?array<string, ?string>, string}> $cells position, sample, or a control's label */
    private function boxes(array $cells, string $type): string
    {
        // White space above and below a barcode: padding inside a cell does not print
        $gap = '<span class="gap">&nbsp;</span>';
        $boxes = [];
        foreach ($cells as [$position, $sample, $control]) {
            if ($sample === null) {
                $boxes[] = '<td class="control">' . $position . ' ' . $control . '</td>';
                continue;
            }
            $labCode = trim((string) $sample['lab_assigned_code']);
            $lines = [
                $position . ' ' . _htmlTranslate('Sample ID') . ' : <b>' . self::e($sample['sample_code']) . '</b>',
                $labCode === '' ? '' : '<span class="muted">(' . self::e($labCode) . ')</span>',
                $gap,
                $this->barcode($sample['sample_code'], 50, 8),
                $gap,
                $type === 'covid19'
                    ? _htmlTranslate('Remote Sample ID') . ' : ' . self::e($sample['remote_sample_code'])
                    : '',
                _htmlTranslate('Patient Code') . ' : ' . self::e($sample['patient']),
            ];
            $lot = implode(' ', array_filter([$sample['lot_number'], $sample['lot_expiration_date']]));
            if ($lot !== '' && $type !== 'covid19') {
                $lines[] = _htmlTranslate('Lot Number / Exp. Date') . ' : ' . self::e($lot);
            }
            if (trim((string) $sample['result']) !== '') {
                $lines[] = _htmlTranslate('Test Result') . ' : ' . self::e(ucwords((string) $sample['result']));
            }
            $lines = array_filter($lines, static fn(string $line): bool => $line !== '');
            $boxes[] = '<td>' . implode('<br>', $lines) . '</td>';
        }
        if ($boxes === []) {
            return '';
        }
        $html = '<table class="boxes">';
        foreach (array_chunk($boxes, 2) as $pair) {
            $html .= '<tr>' . implode('', array_pad($pair, 2, '<td></td>')) . '</tr>';
        }
        return $html . '</table>';
    }

    /** @param array<string, mixed> $batch */
    private function pooled(array $batch, int $batchId): string
    {
        $cartridges = $this->pools->cartridgesOfBatch(
            $batchId,
            (string) $batch['batch_code'],
            $batch['label_order'] ?? null,
            $this->general->labScopeWhere('')
        );
        if ($cartridges === []) {
            return '';
        }
        // Cartridges may be labelled from this print, so the pools are fixed from now.
        $this->pools->markPoolsPrinted($batchId, DateUtility::getCurrentDateTime());
        $names = json_decode((string) ($batch['control_names'] ?? ''), true);
        return self::cartridges($cartridges, is_array($names) ? $names : [], $this->barcodeFormat());
    }

    /**
     * The rows of a pooled TB worksheet, one per cartridge with the barcode to scan as
     * its sample ID: a pool's code with the samples to mix into it, or a sample's own
     * code when it runs alone. Controls keep their place in the run.
     *
     * @param list<array{kind: string, code: string, samples: list<array<string, mixed>>}> $cartridges
     *        from TbPoolService::cartridgesOfBatch()
     * @param array<string, string> $controlNames batch_details.control_names
     */
    public static function cartridges(array $cartridges, array $controlNames, string $barcodeFormat): string
    {
        $sampleLabel = static function (array $sample): string {
            $code = self::e($sample['sample_code'] ?: $sample['remote_sample_code']);
            return empty($sample['lab_assigned_code'])
                ? $code
                : $code . ' (' . self::e($sample['lab_assigned_code']) . ')';
        };

        $html = '<h3>' . _htmlTranslate('GeneXpert cartridges') . '</h3><p>'
            // One literal, so a catalogue refresh finds it
            // phpcs:ignore Generic.Files.LineLength.TooLong
            . _htmlTranslate('Run one cartridge per row. Scan its barcode as the cartridge\'s sample ID. For a pool, mix the samples listed into one cartridge.')
            . '</p><table class="cartridges"><thead><tr><th style="width:5%;">#</th>'
            . '<th style="width:22%;">' . _htmlTranslate('Cartridge Sample ID') . '</th>'
            . '<th style="width:38%;">' . _htmlTranslate('BARCODE') . '</th>'
            . '<th style="width:35%;">' . _htmlTranslate('Samples') . '</th></tr></thead><tbody>';

        foreach ($cartridges as $index => $cartridge) {
            $code = self::e($cartridge['code']);
            $barcode = '';
            if ($cartridge['kind'] === 'control') {
                // The label the lab gave the control, or its kind translated, as the
                // sample list prints it. controlLabel() returns it escaped.
                $code = BatchService::controlLabel((string) $cartridge['code'], $controlNames);
                $contents = '<b>' . _htmlTranslate('Control') . '</b>';
            } else {
                $barcode = BarcodeImage::html((string) $cartridge['code'], $barcodeFormat, 62, 9);
                $isPool = $cartridge['kind'] === 'pool';
                $contents = '<b>' . ($isPool
                    ? self::e(sprintf(_translate('Pool of %d'), count($cartridge['samples'])))
                    : _htmlTranslate('Single sample'))
                    . '</b><br>' . implode('<br>', array_map($sampleLabel, $cartridge['samples']));
                $result = $isPool ? ($cartridge['samples'][0]['pool_result'] ?? null) : null;
                if (!empty($result)) {
                    $contents .= '<br><i>' . ($result === 'negative'
                        ? _htmlTranslate('Pool negative')
                        : _htmlTranslate('Pool not negative: test individually')) . '</i>';
                }
            }
            $html .= '<tr><td>' . ($index + 1) . '</td><td>' . $code . '</td><td>' . $barcode
                . '</td><td class="contents">' . $contents . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /** The kit a COVID-19 batch was tested with, and who prints the sheet. */
    private function kit(int $batchId): string
    {
        $kit = $this->db->rawQueryOne(
            'SELECT ct.test_name, ct.kit_lot_no, ct.kit_expiry_date, covid19.lot_number, covid19.lot_expiration_date
                FROM form_covid19 AS covid19
                LEFT JOIN covid19_tests AS ct ON covid19.covid19_id = ct.covid19_id
                WHERE covid19.sample_batch_id = ?' . $this->labScope('covid19') . ' LIMIT 1',
            [(string) $batchId]
        ) ?: [];
        $expiry = ($kit['kit_expiry_date'] ?? '') ?: ($kit['lot_expiration_date'] ?? '');
        $lines = [
            [_htmlTranslate('Reagent/Kit Name'), $kit['test_name'] ?? ''],
            [_htmlTranslate('Lot Number'), ($kit['kit_lot_no'] ?? '') ?: ($kit['lot_number'] ?? '')],
            [_htmlTranslate('Lot Expiry Date'), DateUtility::humanReadableDateFormat($expiry)],
            [_htmlTranslate('Printed By'), $_SESSION['userName'] ?? ''],
        ];
        $html = '<table class="kit"><tr>';
        foreach ($lines as [$label, $value]) {
            $html .= '<td style="width:25%;"><b>' . $label . '</b> : ' . self::e((string) $value) . '</td>';
        }
        return $html . '</tr></table>';
    }

    /** @param array<string, mixed> $batch */
    private function header(array $batch, int $batchId, string $type): string
    {
        $test = TestsService::getAllData($type);
        $dates = $this->db->rawQueryOne(
            "SELECT sample_tested_datetime, result_reviewed_datetime FROM {$test['tableName']}
                WHERE sample_batch_id = ?" . $this->labScope(),
            [(string) $batchId]
        ) ?: [];
        $config = $this->general->getGlobalConfig();
        $about = [
            [_htmlTranslate('Result On'), self::dateTime($dates['sample_tested_datetime'] ?? '')],
            [_htmlTranslate('Reviewed On'), self::dateTime($dates['result_reviewed_datetime'] ?? '')],
            [_htmlTranslate('Created By'), self::e($batch['user_name'] ?? '')],
        ];
        return '<table class="head"><tr><td style="width:17%;">' . ResultReportHeader::logo([], $config)
            . '<div class="small">' . ResultReportHeader::text($config) . '</div></td>'
            . '<td style="width:52%;text-align:center;"><span class="title">' . _htmlTranslate('Batch Number/Code')
            . ' : ' . self::e($batch['batch_code']) . '</span><br>'
            . self::e($test['testName'] . ' ' . _translate('Test Worksheet')) . '</td>'
            . '<td style="width:31%;text-align:right;font-size:7.5pt;">'
            . implode('<br>', array_map(static fn(array $line): string => $line[0] . ' : ' . $line[1], $about))
            . '</td></tr></table><div class="rule"></div>';
    }

    /** @param array<string, mixed> $batch */
    private static function compactHeader(array $batch): string
    {
        $parts = [
            _htmlTranslate('Batch Code') . ' : ' . self::e($batch['batch_code']) . ' ('
                . self::dateTime($batch['request_created_datetime'] ?? '') . ')',
        ];
        if (!empty($batch['lab_assigned_batch_code'])) {
            $parts[] = _htmlTranslate('Lab Assigned Batch Code') . ': ' . self::e($batch['lab_assigned_batch_code']);
        }
        $parts[] = _htmlTranslate('Generated on') . ': ' . self::now();
        return '<div style="font-size:8pt;font-weight:bold;">' . implode(' | ', $parts) . '</div>';
    }

    /** The user's lab again: a sample can move to another lab after the page checked the batch. */
    private function labScope(string $alias = ''): string
    {
        $scope = $this->general->labScopeWhere($alias);
        return $scope === '' ? '' : " AND ($scope)";
    }

    private function barcode(?string $code, float $widthMm, float $heightMm): string
    {
        $format = $this->barcodeFormat();
        // A QR code is square. At 12 mm, a scanner reads each one on a page full of them
        return BarcodeImage::html(trim((string) $code), $format, $widthMm, $format === 'QRCODE' ? 12 : $heightMm);
    }

    private function barcodeFormat(): string
    {
        return strtoupper((string) $this->general->getGlobalConfig('barcode_format')) ?: 'C39';
    }

    private static function lines(?string ...$values): string
    {
        $values = array_filter($values, static fn(?string $value): bool => trim((string) $value) !== '');
        return implode('<br>', array_map(self::e(...), $values));
    }

    private static function page(): string
    {
        return _htmlTranslate('Page') . ' ' . PrintDocument::PAGE_NUMBER . '/' . PrintDocument::PAGE_COUNT;
    }

    private static function now(): string
    {
        return self::dateTime(DateUtility::getCurrentDateTime());
    }

    private static function dateTime(?string $date): string
    {
        return self::e(DateUtility::humanReadableDateFormat($date, true));
    }

    /** An entity the value already holds, such as the input filter's &lt;, stays as it is. */
    private static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }
}
