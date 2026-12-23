<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Helpers\Pdf\BarcodeImage;
use App\Helpers\Pdf\PdfRenderer;
use App\Helpers\Pdf\PrintDocument;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use RuntimeException;

/**
 * The sheet that travels with a manifest's samples, the same for every test.
 * Each page under app/manifests names its own title, columns and samples.
 */
final readonly class ManifestSheet
{
    private const string CSS = <<<'CSS'
        body { font-size: 8pt; color: #111; }
        table { border-collapse: collapse; width: 100%; }
        .small { font-size: 7pt; }
        .label { font-size: 7.5pt; color: #555; }
        .big { font-size: 16pt; font-weight: bold; }
        table.head td { vertical-align: top; padding-bottom: 1.5mm; }
        div.rule { border-top: 0.4mm solid #222; height: 3mm; }
        div.samples-page { page-break-before: always; }
        .title { font-size: 14pt; font-weight: bold; }
        .lab { font-size: 10pt; }
        table.code td { padding: 1mm 0 4mm 0; vertical-align: middle; }
        table.samples th { background-color: #e9ecef; font-size: 7.5pt; font-weight: bold;
            border: 0.2mm solid #888; padding: 1.8mm 1mm; text-align: center; }
        table.samples td { border: 0.2mm solid #888; padding: 2mm 1mm; text-align: center; vertical-align: middle; }
        table.samples td.tests { background-color: #f6f7f8; font-size: 7.5pt; text-align: left; padding: 1.5mm 4mm; }
        table.signatures { margin-top: 9mm; page-break-inside: avoid; }
        table.signatures td { width: 29%; vertical-align: top; }
        table.signatures td.gap { width: 6.5%; }
        table.signatures td.line { border-bottom: 0.2mm solid #444; height: 11mm; }
        table.history { margin-top: 3mm; }
        table.history th { background-color: #e9ecef; font-size: 7.5pt; border: 0.2mm solid #888; padding: 1.5mm; }
        table.history td { width: 33.3%; border: 0.2mm solid #888; padding: 1.5mm; }
        p.heading { font-weight: bold; margin: 4mm 0 1mm 0; }
        table.plain td { width: 50%; padding: 0.8mm; }
        table.custody { page-break-inside: avoid; }
        table.custody td { width: 25%; border: 0.2mm solid #888; padding: 1.5mm; vertical-align: top; }
        CSS;

    public function __construct(private PdfRenderer $renderer, private UsersService $users)
    {
    }

    /**
     * Prints the sheet to the temporary manifest folder, and returns the file's name.
     *
     * The sheet itself adds each row's number and barcode. A sample's values are
     * plain text, and fill the columns between them, sample ID first. A value of
     * two parts prints on two lines, the second small.
     *
     * @param string $title the sheet's title, translated
     * @param array<string, mixed> $config the global config: its logo and header text
     * @param list<array{string, int}> $columns each column's label, translated, and its width in %
     * @param list<list<string|array{string, string}>> $samples
     * @param array<int, list<array{string, list<array{string, ?string}>}>> $testsDone the tests done so far
     *        on a sample, by its place in $samples: each test's name, then its labels with their values
     * @param ?string $history the manifest's change history, as stored
     * @param ?array<string, mixed> $releaser who released the samples, for a country that
     *        prints the chain of custody: see custody()
     */
    public function save(
        string $title,
        array $config,
        string $manifestCode,
        string $labName,
        array $columns,
        array $samples,
        array $testsDone = [],
        ?string $history = null,
        ?array $releaser = null,
    ): string {
        $document = new PrintDocument(
            body: ($releaser === null ? '' : self::custody($releaser))
                . self::code($manifestCode, count($samples))
                . self::samples($columns, $samples, $testsDone)
                . self::signatures((string) ($_SESSION['userName'] ?? ''), $labName)
                . $this->history($history),
            header: self::header($title, $config, $labName),
            footer: self::footer($manifestCode),
            title: 'Specimen Referral Manifest',
            css: self::CSS,
            orientation: 'L',
            marginTop: 25,
            marginRight: 12,
            marginBottom: 16,
            marginLeft: 12,
            marginHeader: 8,
            marginFooter: 7,
        );
        $name = MiscUtility::cleanFileName(
            trim($manifestCode) . '-' . date('Ymd') . '-' . MiscUtility::generateRandomString(6) . '-Manifest.pdf'
        );
        $folder = MiscUtility::buildSafePath(VAR_TEMP_PATH, ['sample-manifests']);
        $bytes = $this->renderer->render($document);
        if (file_put_contents($folder . DIRECTORY_SEPARATOR . $name, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the manifest PDF');
        }
        return $name;
    }

    /** @return list<array{string, int}> the columns patientSamples() fills */
    public static function patientColumns(bool $showName): array
    {
        return [
            [_translate('S. No.'), 4],
            [_translate('SAMPLE ID'), 13],
            [_translate('Health facility, District'), $showName ? 15 : 18],
            ...($showName ? [[_translate('Patient Name'), 12]] : []),
            [_translate('Patient ID'), $showName ? 11 : 15],
            [_translate('Date of Birth'), $showName ? 8 : 9],
            [_translate('Patient Sex'), $showName ? 7 : 9],
            [_translate('Sample Collection Date'), $showName ? 10 : 12],
            [_translate('Sample Barcode'), 20],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows from decryptManifestRows()
     * @return list<list<string|array{string, string}>>
     */
    public static function patientSamples(array $rows, bool $showName): array
    {
        return array_map(static fn(array $row): array => [
            (string) $row['remote_sample_code'],
            [ucwords((string) $row['clinic_name']), (string) $row['facility_district']],
            ...($showName ? [(string) $row['patient_fullname']] : []),
            (string) $row['patient_id'],
            self::date($row['patient_dob']),
            self::sex($row['patient_gender']),
            self::date($row['sample_collection_date'], true),
        ], $rows);
    }

    public static function date(?string $date, bool $withTime = false): string
    {
        return (string) DateUtility::humanReadableDateFormat($date, $withTime);
    }

    public static function sex(?string $sex): string
    {
        return ucwords(str_replace('_', ' ', (string) $sex));
    }

    /** @param array<string, mixed> $config */
    private static function header(string $title, array $config, string $labName): string
    {
        $logo = ResultReportHeader::logo([], $config)
            . '<div class="small">' . ResultReportHeader::text($config) . '</div>';
        return '<table class="head"><tr><td style="width:18%;">' . $logo . '</td>'
            . '<td style="width:64%;text-align:center;"><span class="title">' . self::e($title) . '</span><br>'
            . '<span class="lab">' . self::e($labName) . '</span></td>'
            . '<td style="width:18%;text-align:right;">' . $logo . '</td></tr></table><div class="rule"></div>';
    }

    private static function footer(string $manifestCode): string
    {
        $now = DateUtility::humanReadableDateFormat(DateUtility::getCurrentDateTime(), true);
        return '<table class="small"><tr><td style="width:30%;">' . self::e($manifestCode) . '</td>'
            . '<td style="width:40%;text-align:center;">' . self::e(_translate('Specimen Manifest Generated On'))
            . ' : ' . self::e($now) . '</td>'
            . '<td style="width:30%;text-align:right;">' . self::e(_translate('Page')) . ' '
            . PrintDocument::PAGE_NUMBER . '/' . PrintDocument::PAGE_COUNT . '</td></tr></table>';
    }

    private static function code(string $manifestCode, int $count): string
    {
        return '<table class="code"><tr><td style="width:40%;"><span class="label">'
            . self::e(_translate('Manifest code')) . '</span><br><span class="big">' . self::e($manifestCode)
            . '</span></td><td style="width:35%;text-align:center;">'
            . BarcodeImage::html($manifestCode, 'C39', 70, 10)
            . '</td><td style="width:25%;text-align:right;"><span class="label">'
            . self::e(_translate('Number of samples')) . '</span><br><span class="big">' . $count
            . '</span></td></tr></table>';
    }

    /**
     * @param list<array{string, int}> $columns
     * @param list<list<string|array{string, string}>> $samples
     * @param array<int, list<array{string, list<array{string, ?string}>}>> $testsDone
     */
    private static function samples(array $columns, array $samples, array $testsDone): string
    {
        // In a thead, so the labels print again on each page
        $html = '<table class="samples"><thead><tr>';
        foreach ($columns as [$label, $width]) {
            $html .= '<th style="width:' . $width . '%;">' . self::e($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($samples as $index => $values) {
            $html .= '<tr><td>' . ($index + 1) . '</td>';
            foreach ($values as $column => $value) {
                $text = self::value($value);
                $html .= '<td>' . ($column === 0 ? "<b>$text</b>" : $text) . '</td>';
            }
            // Narrower than its column: a barcode needs white space on both sides
            $html .= '<td>' . BarcodeImage::html((string) $values[0], 'C39', 46, 8) . '</td></tr>';
            if (!empty($testsDone[$index])) {
                $html .= '<tr><td class="tests" colspan="' . count($columns) . '"><b>'
                    . self::e(_translate('Tests Done')) . '</b>';
                foreach ($testsDone[$index] as $number => [$test, $details]) {
                    $html .= '<br>' . ($number + 1) . '. <b>' . self::e($test) . '</b>';
                    foreach ($details as [$label, $value]) {
                        $html .= ' &nbsp; ' . self::e($label) . ': '
                            . self::e(trim((string) $value) === '' ? '-' : $value);
                    }
                }
                $html .= '</td></tr>';
            }
        }
        return $html . '</tbody></table>';
    }

    /** @param string|array{string, string} $value */
    private static function value(string|array $value): string
    {
        [$first, $second] = is_array($value) ? $value : [$value, ''];
        if (trim($first) === '' || trim($second) === '') {
            return self::e(trim($first) === '' ? $second : $first);
        }
        return self::e($first) . '<br><span class="label">' . self::e($second) . '</span>';
    }

    private static function signatures(string $generatedBy, string $labName): string
    {
        $names = [
            [_translate('Generated By'), $generatedBy],
            [_translate('Verified By'), ''],
            [_translate('Received By'), $labName === '' ? '' : '(' . _translate('at') . ' ' . $labName . ')'],
        ];
        $who = $lines = $notes = [];
        foreach ($names as [$label, $name]) {
            $who[] = '<td><b>' . self::e($label) . '</b><br>' . self::e($name) . '</td>';
            $lines[] = '<td class="line"></td>';
            $notes[] = '<td class="label">' . self::e(_translate('Signature and date')) . '</td>';
        }
        $html = '<table class="signatures">';
        foreach ([$who, $lines, $notes] as $cells) {
            $html .= '<tr>' . implode('<td class="gap"></td>', $cells) . '</tr>';
        }
        return $html . '</table>';
    }

    private function history(?string $history): string
    {
        $changes = json_decode((string) $history, true);
        if (!is_array($changes) || $changes === []) {
            return '';
        }
        $html = '<p class="heading">' . self::e(_translate('Manifest Change History')) . '</p>'
            . '<table class="history"><thead><tr>';
        foreach ([_translate('Reason for Change'), _translate('Changed By'), _translate('Changed On')] as $label) {
            $html .= '<th>' . self::e($label) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($changes as $change) {
            $user = $this->users->findUserByUserId($change['changedBy'] ?? '');
            $html .= '<tr><td>' . self::e((string) ($change['reason'] ?? '')) . '</td><td>'
                . self::e((string) ($user['user_name'] ?? '')) . '</td><td>'
                . self::e(self::date($change['date'] ?? '')) . '</td></tr>';
        }
        return $html . '</tbody></table>';
    }

    /**
     * Who released the samples, how they are packed, and the boxes each person
     * who hands them over or receives them fills in by hand.
     *
     * @param array<string, mixed> $releaser its releaser_name, phone, email, created_date,
     *        clinic_name, facility_district, and the number_of_samples the manifest was made with
     */
    private static function custody(array $releaser): string
    {
        $value = static fn(string $label, string $key): string => $label . ' : '
            . self::e((string) ($releaser[$key] ?? ''));
        $plain = static function (array $rows): string {
            $html = '<table class="plain">';
            foreach ($rows as [$left, $right]) {
                $html .= "<tr><td>$left</td><td>$right</td></tr>";
            }
            return $html . '</table>';
        };
        $person = '<td>' . _htmlTranslate('Name') . ' :<br><br>' . _htmlTranslate('Sign')
            . ' :<br><br>' . _htmlTranslate('Phone No.') . ' :</td>'
            . '<td>' . _htmlTranslate('Date') . ' :<br><br><br><br>' . _htmlTranslate('Time') . ' :</td>';
        $handOver = static fn(string $from, string $to): string => '<table class="custody"><tr><td colspan="2">'
            . $from . '</td><td colspan="2">' . $to . '</td></tr><tr>' . $person . $person . '</tr></table>';

        return '<p class="heading">' . _htmlTranslate('FACILITY RELEASER INFORMATION') . '</p>'
            . $plain([
                [$value(_htmlTranslate('Releaser Name'), 'releaser_name'), $value(_htmlTranslate('Date'), 'created_date')],
                [$value(_htmlTranslate('Phone No.'), 'phone'), $value(_htmlTranslate('Email'), 'email')],
                [
                    $value(_htmlTranslate('Facility Name'), 'clinic_name'),
                    $value(_htmlTranslate('District'), 'facility_district'),
                ],
            ])
            . '<p class="heading">' . _htmlTranslate('SPECIMEN PACKAGING') . '</p>'
            . $plain([
                [
                    $value(_htmlTranslate('Number of specimen included'), 'number_of_samples'),
                    _htmlTranslate('Forms completed and included') . ' : ' . _htmlTranslate('Yes') . ' / '
                        . _htmlTranslate('No'),
                ],
                [_htmlTranslate('Packaged By') . ' : ..................', _htmlTranslate('Date') . ' : ...................'],
            ])
            . '<p class="heading">' . _htmlTranslate('CHAIN OF CUSTODY') . ' : <span style="font-weight:normal;">('
            . _htmlTranslate('persons relinquishing and receiving specimen fill their respective sections')
            . ')</span></p>'
            . '<p class="heading">'
            . _htmlTranslate('To be completed at facility in the presence of specimen courier') . '</p>'
            . $handOver(_htmlTranslate('Relinquished By (Laboratory)'), _htmlTranslate('Received By (Courier)'))
            . '<p class="heading">'
            . _htmlTranslate('To be completed at testing laboratory by specimen reception personnel') . '</p>'
            . $handOver(_htmlTranslate('Relinquished By (Courier)'), _htmlTranslate('Received By (Laboratory)'))
            // The samples start on a page of their own, so their labels never print alone
            . '<div class="samples-page"></div>';
    }

    /** An entity the value already holds, such as the input filter's &lt;, stays as it is. */
    private static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }
}
