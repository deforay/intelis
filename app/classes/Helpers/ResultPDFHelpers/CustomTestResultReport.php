<?php

declare(strict_types=1);

namespace App\Helpers\ResultPDFHelpers;

use App\Helpers\Pdf\PrintDocument;
use App\Helpers\PdfImagePolicy;

/**
 * The Custom Test result report, as plain HTML and CSS.
 *
 * generate-result-pdf.php prepares one sample's data as an array, and this class
 * lays it out: the same sections in the same order for every test type.
 *
 * Every string in $report is plain text. This class escapes it. The one
 * exception is a signature or logo path, which must be a readable local file.
 *
 * @phpstan-type Field array{label: string, value: string, strong?: bool}
 * @phpstan-type Report array{
 *     logoPath?: ?string, headerText?: string, labName?: string, title: string,
 *     notices?: list<array{title: string, text: string}>,
 *     sections?: list<array{title: string, fields: list<Field>, comment?: string}>,
 *     resultsTable?: array{headings: list<string>, rows: list<list<string>>},
 *     finalResult?: string, finalCritical?: bool, interpretation?: string, rejectionReason?: string,
 *     criticalTests?: list<array{test: string, result: string}>,
 *     signatures?: list<array{role: string, name: string, date: string, signaturePath?: ?string}>,
 *     labComments?: string, printedOn: string, rejected?: bool
 * }
 */
final class CustomTestResultReport
{
    /** @param Report $report */
    public function document(array $report): PrintDocument
    {
        return new PrintDocument(
            body: $this->body($report),
            header: $this->header($report),
            footer: '<div style="text-align:center;font-size:8pt;">' . $this->e(_translate('Page')) . ' '
                . PrintDocument::PAGE_NUMBER . ' ' . $this->e(_translate('of')) . ' '
                . PrintDocument::PAGE_COUNT . '</div>',
            title: $report['title'],
            css: $this->css(),
            marginTop: 43,
            marginBottom: 20,
            marginHeader: 4,
            marginFooter: 8,
        );
    }

    private function css(): string
    {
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
            table.results { width: 100%; border-collapse: collapse; margin-top: 3mm;
                border-bottom: 0.2mm solid #000; }
            table.results th { text-align: left; font-size: 8.2pt; font-weight: bold; padding: 1.2mm 0.7mm;
                border-top: 0.2mm solid #000; border-bottom: 0.2mm solid #000; }
            table.results td { width: 25%; font-size: 8.2pt; vertical-align: top; padding: 1mm 0.7mm; }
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
    private function body(array $report): string
    {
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
                $out .= '<div class="small">' . $this->e(_translate('Lab Comment')) . ': '
                    . $this->e($section['comment']) . '</div>';
            }
            $out .= '</div>';
        }

        if (($report['resultsTable']['rows'] ?? []) !== []) {
            $cells = fn(string $tag, array $row): string => '<tr>' . implode('', array_map(
                fn(string $cell): string => "<$tag>" . $this->e($cell) . "</$tag>",
                $row
            )) . '</tr>';
            $out .= '<table class="results"><thead>' . $cells('th', $report['resultsTable']['headings'])
                . '</thead><tbody>'
                . implode('', array_map(fn(array $row): string => $cells('td', $row), $report['resultsTable']['rows']))
                . '</tbody></table>';
        }

        // A rejected sample says so in the result box, with or without a stored
        // result and a reason.
        if (!empty($report['rejected'])) {
            $report['finalResult'] = ($report['finalResult'] ?? '') === ''
                ? _translate('Rejected') : $report['finalResult'] . ' (' . _translate('Rejected') . ')';
        }
        if (($report['finalResult'] ?? '') !== '') {
            // One row, label left and value right, in one tinted box.
            $critical = !empty($report['finalCritical']) ? ' (' . $this->e(_translate('Critical')) . ')' : '';
            $out .= '<table class="final"><tr>'
                . '<td class="label" style="width:20%;">' . $this->e(_translate('Result')) . '</td>'
                . '<td class="value">' . $this->e($report['finalResult']) . $critical . '</td>'
                . '</tr></table>';
        }
        // A critical test result the sample's result is not, so the page shows it.
        foreach ($report['criticalTests'] ?? [] as $test) {
            $out .= '<div class="note"><b>' . $this->e($test['test']) . ':</b> '
                . $this->e($test['result']) . ' (' . $this->e(_translate('Critical')) . ')</div>';
        }
        if (($report['rejectionReason'] ?? '') !== '') {
            $out .= '<div class="note"><b>' . $this->e(_translate('Rejection Reason')) . ':</b> '
                . $this->e($report['rejectionReason']) . '</div>';
        } elseif (($report['interpretation'] ?? '') !== '') {
            $out .= '<div class="note"><div class="label">' . $this->e(_translate('Interpretation')) . '</div>'
                . '<div class="value">' . nl2br($this->e($report['interpretation'])) . '</div></div>';
        }
        if (($report['labComments'] ?? '') !== '') {
            $out .= '<div class="note"><b>' . $this->e(_translate('Lab Comments')) . ':</b> '
                . $this->e($report['labComments']) . '</div>';
        }

        // One row per signer, three columns.
        $signatures = $report['signatures'] ?? [];
        if ($signatures !== []) {
            $out .= '<table class="signs">';
            foreach ($signatures as $sign) {
                $signatureFile = PdfImagePolicy::rasterFile((string) ($sign['signaturePath'] ?? ''));
                $image = $signatureFile !== null
                    ? '<img src="' . $this->e($signatureFile) . '" style="width:13mm;" />' : '';
                $out .= '<tr><td class="label">' . $this->e($sign['role']) . '</td>'
                    . '<td class="label">' . $this->e(_translate('Signature')) . '</td>'
                    . '<td class="label">' . $this->e(_translate('Date')) . '</td></tr>'
                    . '<tr><td class="value">' . $this->e($sign['name']) . '</td>'
                    . '<td>' . $image . '</td>'
                    . '<td class="value">' . $this->e($sign['date']) . '</td></tr>';
            }
            $out .= '</table>';
        }

        $out .= '<div class="printed">' . $this->e(_translate('Printed on')) . ' : '
            . $this->e($report['printedOn']) . '</div>';
        return $out . '<div class="end">*** ' . $this->e(_translate('End of report')) . ' ***</div>';
    }

    private function e(string $value): string
    {
        // Stored values may already carry entities; decode first so nothing is double-encoded.
        return htmlspecialchars(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES, 'UTF-8');
    }
}
