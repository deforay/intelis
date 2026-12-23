<?php

declare(strict_types=1);

namespace App\Helpers\ResultPDFHelpers;

use App\Helpers\PdfImagePolicy;
use App\Utilities\MiscUtility;

/**
 * A CD4 or VL result report's page header, as HTML for a PrintDocument: the logo on
 * the left, a second logo on the right when the form gives one, then the
 * configured header text and the lab's name, centred and in capitals.
 */
final class LogoReportHeader
{
    /**
     * @param ?string $text the configured header: text, with <br> for a new line
     * @param ?string $lab the lab's name, as stored
     * @param ?string $rightLogo a country's second logo, as a file
     */
    public static function html(
        ?string $logo,
        ?string $text,
        ?string $lab,
        ?string $labFacilityId,
        ?string $rightLogo = null
    ): string {
        $left = self::image(self::logoFile($logo, $labFacilityId));
        $right = self::image($rightLogo);

        $rows = [];
        if ($text !== null && trim($text) !== '') {
            $rows[] = '<td style="font-size:16pt;text-align:center;vertical-align:top;text-transform:uppercase;'
                . 'padding-right:5mm;">'
                . self::lines($text) . '</td>';
        }
        if ($lab !== null && trim($lab) !== '') {
            // TCPDF prints the lab's name 8.4 mm below the header text. A renderer
            // may ignore a margin inside a cell, so the space is cell padding.
            $rows[] = '<td style="font-size:10pt;text-align:center;vertical-align:top;text-transform:uppercase;'
                . 'padding-right:7mm;' . ($rows === [] ? '' : 'padding-top:1.1mm;') . '">'
                . self::escape($lab) . '</td>';
        }
        if ($rows === []) {
            $rows[] = '<td></td>';
        }
        $span = count($rows);

        // The page has 15 mm margins. TCPDF puts the logos 20 mm and 180 mm from
        // the page's left edge, and the text 12 mm from its top. It centres the
        // header text between 10 mm and the right margin, and the lab's name
        // between 8 mm and the right margin: the right padding moves each centre
        // there.
        $html = '<div style="padding-top:7.8mm;"><table style="width:100%;border-collapse:collapse;">';
        foreach ($rows as $i => $middle) {
            $html .= '<tr>';
            if ($i === 0) {
                $html .= '<td rowspan="' . $span . '" style="width:20mm;padding-left:5mm;vertical-align:top;">'
                    . $left . '</td>'
                    . $middle
                    . '<td rowspan="' . $span . '" style="width:20mm;text-align:right;vertical-align:top;">'
                    . $right . '</td>';
            } else {
                $html .= $middle;
            }
            $html .= '</tr>';
        }
        return $html . '</table></div>';
    }

    /**
     * The header text, escaped, with its line breaks kept. Any other tag is
     * dropped and its text kept.
     */
    private static function lines(string $text): string
    {
        $lines = preg_split('/<br\s*\/?>/i', $text) ?: [];
        return implode('<br>', array_map(static fn(string $line): string => self::escape(strip_tags($line)), $lines));
    }

    /** An entity the value already holds, such as the input filter's &lt;, stays as it is. */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }

    /** The logo file: as given, then the lab's own, then the shared logo. */
    private static function logoFile(?string $logo, ?string $labFacilityId): ?string
    {
        if ($logo === null || trim($logo) === '') {
            return null;
        }
        $candidates = [
            $logo,
            UPLOAD_PATH . DIRECTORY_SEPARATOR . 'facility-logo' . DIRECTORY_SEPARATOR . $labFacilityId
                . DIRECTORY_SEPARATOR . $logo,
            UPLOAD_PATH . DIRECTORY_SEPARATOR . 'logo' . DIRECTORY_SEPARATOR . $logo,
        ];
        foreach ($candidates as $candidate) {
            if (MiscUtility::isImageValid($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    private static function image(?string $file): string
    {
        $file = $file === null ? null : PdfImagePolicy::rasterFile($file);
        return $file === null
            ? ''
            : '<img src="' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . '" style="width:15mm;" alt="" />';
    }
}
