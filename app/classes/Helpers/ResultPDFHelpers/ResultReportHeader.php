<?php

declare(strict_types=1);

namespace App\Helpers\ResultPDFHelpers;

use App\Helpers\PdfImagePolicy;

/**
 * A TB or EID result report's page header, as HTML for a PrintDocument: the logo,
 * the configured header text, the lab's name and the report's title, centred,
 * above a line.
 */
final class ResultReportHeader
{
    /**
     * @param array<string, mixed> $result the sample: its lab_id, labName and facilityLogo
     * @param array<string, mixed> $config the global config: its header text and logo
     * @param string $title the report's title, translated
     * @param int $lineInset how far in, in mm, the line starts
     */
    public static function html(array $result, array $config, string $title, int $lineInset = 0): string
    {
        return '<div style="text-align:center;height:17.6mm;">' . self::logo($result, $config) . '</div>'
            . '<div style="text-align:center;font-size:8pt;font-weight:bold;">' . self::text($config) . '</div>'
            . '<div style="text-align:center;font-size:9pt;text-transform:uppercase;">'
            . self::escape((string) ($result['labName'] ?? '')) . '</div>'
            . '<div style="text-align:center;font-size:14pt;">'
            . self::escape($title) . '</div>'
            . '<div style="border-bottom:0.75pt solid #000;margin:1mm 0 0 ' . $lineInset . 'mm;"></div>';
    }

    /**
     * The configured header text, as HTML. It keeps its line breaks. Any other tag
     * is dropped, and its text kept.
     */
    public static function text(array $config): string
    {
        return implode('<br>', array_map(
            static fn(string $line): string => self::escape(strip_tags($line)),
            preg_split('/<br\s*\/?>/i', (string) ($config['header'] ?? '')) ?: []
        ));
    }

    /** The lab's own logo, or else the country's, as an image tag. */
    public static function logo(array $result, array $config): string
    {
        $folders = [
            'facility-logo' . DIRECTORY_SEPARATOR . ($result['lab_id'] ?? '') => $result['facilityLogo'] ?? null,
            'logo' => $config['logo'] ?? null,
        ];
        foreach ($folders as $folder => $name) {
            if (trim((string) $name) === '') {
                continue;
            }
            $file = PdfImagePolicy::rasterFile(
                UPLOAD_PATH . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . $name
            );
            if ($file !== null) {
                return '<img style="max-width:15mm;max-height:15mm;" src="' . self::escape($file) . '" alt="">';
            }
        }
        return '';
    }

    /** An entity the value already holds, such as the input filter's &lt;, stays as it is. */
    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8', false);
    }
}
