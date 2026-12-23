<?php

declare(strict_types=1);

namespace App\Helpers\ResultPDFHelpers\CountrySpecificHelpers;

use App\Helpers\PdfImagePolicy;
use App\Helpers\ResultPDFHelpers\ResultReportHeader;

/**
 * The DRC result reports' page header, as HTML for a PrintDocument: the logo sits
 * left of the ministry, the configured header text, the lab and the title.
 */
final class DrcReportHeader
{
    /** The space above the body, in mm. The header is lower without a header text. */
    public static function height(array $config): int
    {
        return self::text($config) === '' ? 34 : 41;
    }

    /**
     * @param array<string, mixed> $result the sample: its lab_id, labName and facilityLogo
     * @param array<string, mixed> $config the global config: its header text and logo
     * @param ?string $rightLogo a second logo, as a file
     */
    public static function html(array $result, array $config, string $title, ?string $rightLogo = null): string
    {
        $headings = [self::heading('MINISTERE DE LA SANTE PUBLIQUE', '14pt', '19pt')];
        $text = self::text($config);
        if ($text !== '') {
            $headings[] = self::heading(mb_strtoupper($text, 'UTF-8'), '12pt', '19pt');
        }
        $headings[] = self::heading(mb_strtoupper((string) ($result['labName'] ?? ''), 'UTF-8'), '9pt', '15pt');
        $headings[] = self::heading($title, '12pt', '20pt');

        $rows = count($headings);
        $right = $rightLogo === null ? null : PdfImagePolicy::rasterFile($rightLogo);
        $headings[0] = '<td rowspan="' . $rows . '" style="width:25mm;padding:4mm 0 0 5mm;">'
            . ResultReportHeader::logo($result, $config) . '</td>' . $headings[0]
            . '<td rowspan="' . $rows . '" style="width:25mm;padding:4mm 0 0 0;text-align:right;">'
            . ($right === null ? '' : '<img style="width:15mm;" src="' . self::escape($right) . '" alt="">') . '</td>';
        return '<div style="height:3.5mm;"></div><table><tr>' . implode('</tr><tr>', $headings) . '</tr></table>'
            . '<div style="border-bottom:0.75pt solid #000;margin-top:1mm;"></div>';
    }

    private static function text(array $config): string
    {
        return trim(strip_tags((string) ($config['header'] ?? '')));
    }

    private static function heading(string $text, string $size, string $height): string
    {
        return '<td style="width:130mm;text-align:center;font-size:' . $size . ';line-height:' . $height . ';">'
            . self::escape($text) . '</td>';
    }

    /** An entity the value already holds, such as the input filter's &lt;, stays as it is. */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }
}
