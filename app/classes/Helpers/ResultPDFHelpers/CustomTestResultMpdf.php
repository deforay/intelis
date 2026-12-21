<?php

declare(strict_types=1);

namespace App\Helpers\ResultPDFHelpers;

use App\Helpers\Pdf\MpdfRenderer;
use App\Helpers\PdfImagePolicy;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * Custom Test result report, drawn with mPDF from plain HTML and CSS.
 *
 * generate-result-pdf.php prints every Custom Test report with it, except the
 * results-table layout. It renders a prepared array: the same sections in the
 * same order as the TCPDF report the page draws when mPDF fails, one
 * "Laboratory Result" section per test. The two match word for word.
 *
 * Font: DejaVu Sans Condensed, embedded as a subset of the characters used.
 * At the sizes below it matches the TCPDF report's Helvetica on the page.
 * The vendor package keeps the DejaVu Sans family and drops mPDF's other
 * fonts (see .github/workflows/vendor-package.yml).
 *
 * Every string in $report is plain text. This class escapes it. The one
 * exception is a signature or logo path, which must be a readable local file.
 *
 * @phpstan-type Field array{label: string, value: string, strong?: bool}
 * @phpstan-type Report array{
 *     logoPath?: ?string, headerText?: string, labName?: string, title: string,
 *     notices?: list<array{title: string, text: string}>,
 *     sections?: list<array{title: string, fields: list<Field>, comment?: string}>,
 *     finalResult?: string, finalCritical?: bool, interpretation?: string, rejectionReason?: string,
 *     criticalTests?: list<array{test: string, result: string}>,
 *     signatures?: list<array{role: string, name: string, date: string, signaturePath?: ?string}>,
 *     labComments?: string, printedOn: string, watermark?: ?string, rejected?: bool,
 *     labels: array<string, string>
 * }
 */
final class CustomTestResultMpdf
{
    /** @param Report $report */
    public function render(array $report): string
    {
        $mpdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font' => 'dejavusanscondensed',
            'margin_left' => 15,
            'margin_right' => 15,
            // At least 43 mm, as the TCPDF report. A taller header (a long test
            // name that wraps, a tall logo) pushes the body down instead of over it.
            'margin_top' => 43,
            'setAutoTopMargin' => 'stretch',
            'autoMarginPadding' => 3,
            'margin_bottom' => 20,
            'margin_header' => 4,
            'margin_footer' => 8,
            'tempDir' => (defined('TEMP_PATH') ? TEMP_PATH : sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'mpdf',
            // An <annotation file="..."> tag can attach a server file to the PDF.
            // The report never writes one and escapes stored values, and this
            // keeps attachments off even if a later mPDF turns them on.
            'allowAnnotationFiles' => false,
        ]);
        $mpdf->SetCreator('InteLIS');
        $mpdf->SetTitle($report['title']);

        if (!empty($report['watermark'])) {
            $mpdf->SetWatermarkText($report['watermark'], 0.08);
            $mpdf->showWatermarkText = true;
        }

        // CSS first: mPDF measures the header when it is set, and the top margin
        // stretches to that height.
        $mpdf->WriteHTML(MpdfRenderer::BASE_CSS, \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->WriteHTML($this->css(), \Mpdf\HTMLParserMode::HEADER_CSS);
        $mpdf->SetHTMLHeader($this->header($report));
        $mpdf->SetHTMLFooter($this->footer($report));
        $mpdf->WriteHTML($this->body($report), \Mpdf\HTMLParserMode::HTML_BODY);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    private function css(): string
    {
        // Sizes, weights and spacing match the TCPDF report: the header text,
        // section titles, labels, notice titles, the final result and the end
        // line print bold, as TCPDF printed them.
        return <<<'CSS'
            body { font-family: dejavusanscondensed; font-size: 9pt; color: #000; }
            .head { text-align: center; }
            .head .org { font-size: 8pt; margin-top: 9mm; font-weight: bold; }
            .head .lab { font-size: 9pt; text-transform: uppercase; }
            .head .title { font-size: 14pt; }
            .head-rule { border-bottom: 0.2mm solid #000; margin-top: 2mm; }
            .notice { border: 0.4mm solid #000; padding: 1.5mm; margin-top: 1.3mm; font-size: 9pt; }
            .notice b { text-transform: uppercase; }
            .section { margin-top: 2.6mm; }
            .section-title { background: #e6e6e6; border: 0.2mm solid #bbb; padding: 1.2mm 1mm;
                font-size: 8.2pt; text-transform: uppercase; font-weight: bold; }
            table.fields { width: 100%; border-collapse: collapse; margin-top: 0.8mm; }
            table.fields td { width: 25%; vertical-align: top; padding: 0.6mm 0.7mm 2.2mm 0.7mm; }
            .label { font-size: 6.5pt; color: #777; text-transform: uppercase; font-weight: bold; }
            .value { font-size: 9pt; }
            .strong { font-size: 9pt; font-weight: bold; }
            .small { font-size: 8.2pt; }
            table.final { width: 100%; border-collapse: collapse; margin-top: 2mm;
                background: #f2f2f2; border: 0.2mm solid #bbb; }
            table.final td { padding: 1.8mm; vertical-align: middle; }
            table.final td.value { font-size: 11.5pt; font-weight: bold; }
            .note { margin-top: 1mm; padding: 1mm; }
            .note .value { font-size: 8.2pt; }
            table.signs { width: 100%; border-collapse: collapse; margin-top: 4mm; page-break-inside: avoid; }
            table.signs td { width: 33%; vertical-align: top; padding: 0.7mm; }
            table.signs td.value { padding-bottom: 7mm; }
            .printed { text-align: right; font-size: 6.5pt; color: #777;
                border-top: 0.2mm solid #ccc; margin-top: 3mm; padding-top: 1mm; }
            .end { text-align: center; font-size: 7.4pt; margin-top: 3mm; font-weight: bold; }
            CSS;
    }

    /** @param Report $report */
    private function header(array $report): string
    {
        $logo = '';
        $logoFile = PdfImagePolicy::rasterFile((string) ($report['logoPath'] ?? ''));
        if ($logoFile !== null) {
            $logo = '<img src="' . $this->e($logoFile) . '" style="max-width:15mm;max-height:15mm;" /><br/>';
        }
        return '<div class="head">' . $logo
            . '<div class="org">' . nl2br($this->e($report['headerText'] ?? ''), false) . '</div>'
            . (!empty($report['labName']) ? '<div class="lab">' . $this->e($report['labName']) . '</div>' : '')
            . '<div class="title">' . $this->e(mb_strtoupper($report['title'], 'UTF-8')) . '</div>'
            . '<div class="head-rule"></div></div>';
    }

    /** @param Report $report */
    private function footer(array $report): string
    {
        $l = $report['labels'];
        return '<div style="text-align:center;font-size:8pt;">'
            . $this->e($l['page']) . ' {PAGENO} ' . $this->e($l['of']) . ' {nbpg}</div>';
    }

    /** @param Report $report */
    private function body(array $report): string
    {
        $l = $report['labels'];
        $out = '';
        foreach ($report['notices'] ?? [] as $notice) {
            $out .= '<div class="notice"><b>' . $this->e($notice['title']) . '</b>&nbsp;&nbsp;'
                . $this->e($notice['text']) . '</div>';
        }

        foreach ($report['sections'] ?? [] as $section) {
            $fields = array_values($section['fields']);
            if ($fields === []) {
                continue;
            }
            $out .= '<div class="section"><div class="section-title">' . $this->e($section['title']) . '</div>'
                . '<table class="fields">';
            foreach (array_chunk($fields, 4) as $row) {
                $out .= '<tr>';
                foreach ($row as $field) {
                    $value = trim($field['value']) !== '' ? $field['value'] : "\u{2014}";
                    $out .= '<td><div class="label">' . $this->e($field['label']) . '</div>'
                        . '<div class="' . (!empty($field['strong']) ? 'strong' : 'value') . '">'
                        . $this->e($value) . '</div></td>';
                }
                $out .= str_repeat('<td></td>', 4 - count($row)) . '</tr>';
            }
            $out .= '</table>';
            if (($section['comment'] ?? '') !== '') {
                $out .= '<div class="small">' . $this->e($l['comment']) . ': '
                    . $this->e($section['comment']) . '</div>';
            }
            $out .= '</div>';
        }

        // A rejected sample says so in the result box, with or without a stored
        // result and a reason. TCPDF draws a cross image there.
        if (!empty($report['rejected'])) {
            $report['finalResult'] = ($report['finalResult'] ?? '') === ''
                ? $l['rejected'] : $report['finalResult'] . ' (' . $l['rejected'] . ')';
        }
        if (($report['finalResult'] ?? '') !== '') {
            // One row, label left and value right, as the TCPDF report prints it.
            $critical = !empty($report['finalCritical']) ? ' (' . $this->e($l['critical']) . ')' : '';
            $out .= '<table class="final"><tr>'
                . '<td class="label" style="width:20%;">' . $this->e($l['finalResult']) . '</td>'
                . '<td class="value">' . $this->e($report['finalResult']) . $critical . '</td>'
                . '</tr></table>';
        }
        // A critical test result the sample's result is not, so the page shows it.
        foreach ($report['criticalTests'] ?? [] as $test) {
            $out .= '<div class="note"><b>' . $this->e($test['test']) . ':</b> '
                . $this->e($test['result']) . ' (' . $this->e($l['critical']) . ')</div>';
        }
        if (($report['rejectionReason'] ?? '') !== '') {
            $out .= '<div class="note"><b>' . $this->e($l['rejectionReason']) . ':</b> '
                . $this->e($report['rejectionReason']) . '</div>';
        } elseif (($report['interpretation'] ?? '') !== '') {
            $out .= '<div class="note"><div class="label">' . $this->e($l['interpretation']) . '</div>'
                . '<div class="value">' . nl2br($this->e($report['interpretation'])) . '</div></div>';
        }
        if (($report['labComments'] ?? '') !== '') {
            $out .= '<div class="note"><b>' . $this->e($l['labComments']) . ':</b> '
                . $this->e($report['labComments']) . '</div>';
        }

        // One row per signer, three columns, as the TCPDF report prints them.
        $signatures = $report['signatures'] ?? [];
        if ($signatures !== []) {
            $out .= '<table class="signs">';
            foreach ($signatures as $sign) {
                $signatureFile = PdfImagePolicy::rasterFile((string) ($sign['signaturePath'] ?? ''));
                $image = $signatureFile !== null
                    ? '<img src="' . $this->e($signatureFile) . '" style="width:13mm;" />' : '';
                $out .= '<tr><td class="label">' . $this->e($sign['role']) . '</td>'
                    . '<td class="label">' . $this->e($l['signature']) . '</td>'
                    . '<td class="label">' . $this->e($l['date']) . '</td></tr>'
                    . '<tr><td class="value">' . $this->e($sign['name']) . '</td>'
                    . '<td>' . $image . '</td>'
                    . '<td class="value">' . $this->e($sign['date']) . '</td></tr>';
            }
            $out .= '</table>';
        }

        $out .= '<div class="printed">' . $this->e($l['printedOn']) . ' : ' . $this->e($report['printedOn']) . '</div>';
        return $out . '<div class="end">*** ' . $this->e($l['endOfReport']) . ' ***</div>';
    }

    private function e(string $value): string
    {
        // Stored values may already carry entities; decode first so nothing is double-encoded.
        $text = htmlspecialchars(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
        // mPDF swaps markers such as {PAGENO}, {nbpg} and {DATE Y} anywhere on the
        // page. An invisible word joiner after every brace keeps them as text.
        return str_replace('{', "{\u{2060}", $text);
    }
}
