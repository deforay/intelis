<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

use Mpdf\Container\SimpleContainer;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use Mpdf\WatermarkText;

/**
 * Prints a PrintDocument with mPDF.
 *
 * Font: DejaVu Sans Condensed, embedded as a subset of the characters used. At
 * the sizes the reports use it takes the same space as Helvetica on the page. The vendor
 * package keeps only the DejaVu Sans family (see .github/workflows/vendor-package.yml).
 */
final class MpdfRenderer implements PdfRenderer
{
    /**
     * No ligatures: DejaVu joins "fi", "fl" and "ffi" into one glyph, and the PDF's
     * text then reads "ﬁ", so a search or a copied value no longer matches.
     * mPDF does not pass this setting down to a table cell,
     * so it is set on every tag that holds text.
     */
    public const string BASE_CSS = 'body, div, p, span, table, thead, tbody, tfoot, tr, td, th, caption, li, ol,'
        . ' ul, h1, h2, h3, h4, h5, h6, b, strong, i, em, u, s, strike, del, ins, small, big, sub, sup, font, a,'
        . ' label, center, pre, code, blockquote { font-feature-settings: "liga" 0, "clig" 0; }';

    /**
     * The brace of each marker mPDF replaces in printed text, in any case: CSS
     * such as text-transform: uppercase makes "{pageno}" the marker "{PAGENO}".
     * {iteration ...} is one only with mPDF's iterationCounter setting on, and
     * these settings leave it off.
     */
    private const string MARKER = '/\{(?=PAGENO\}|nbpg\}|nb\}|DATE\s|colsum)/i';

    /** @param array<string, mixed> $engine mPDF settings to use over the usual ones, such as a test's fontDir */
    public function __construct(private readonly array $engine = [])
    {
    }

    #[\Override]
    public function render(PrintDocument $document): string
    {
        $mpdf = new Mpdf(
            $this->engine + self::settings($document),
            new SimpleContainer(['httpClient' => new NoWebClient()])
        );
        $mpdf->SetCreator('InteLIS');
        $mpdf->SetTitle($document->title);
        if ($document->watermark !== null && $document->watermark !== '') {
            // 50 pt bold, light blue, at 45 degrees.
            // mPDF centres it on the page and draws it over the content, so it is
            // half transparent.
            $mpdf->SetWatermarkText(new WatermarkText($document->watermark, 50, 45, '#94A2CC', 0.5));
            $mpdf->showWatermarkText = true;
        }

        if ($document->letterhead !== null) {
            $mpdf->setSourceFile($document->letterhead);
            $mpdf->SetPageTemplate($mpdf->importPage(1));
        }

        // CSS first: mPDF measures the header when it is set, and the top margin
        // stretches to that height.
        $mpdf->WriteHTML(self::BASE_CSS, HTMLParserMode::HEADER_CSS);
        if ($document->css !== '') {
            $mpdf->WriteHTML($document->css, HTMLParserMode::HEADER_CSS);
        }
        if ($document->header !== '') {
            $mpdf->SetHTMLHeader($this->html($document->header));
        }
        if ($document->footer !== '') {
            $mpdf->SetHTMLFooter($this->html($document->footer));
        }
        $mpdf->WriteHTML($this->html($document->body), HTMLParserMode::HTML_BODY);

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /** mPDF's own folder for the files it works with: setup and upgrades make it writable. */
    public static function tempDir(): string
    {
        return (defined('TEMP_PATH') ? TEMP_PATH : sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'mpdf';
    }

    /**
     * The settings every mPDF use shares. The font is the one the vendor package
     * keeps: mPDF's own default is a font that package leaves out.
     *
     * @return array<string, mixed>
     */
    public static function engineSettings(): array
    {
        return [
            'mode' => 'utf-8',
            'default_font' => 'dejavusanscondensed',
            'tempDir' => self::tempDir(),
        ];
    }

    /**
     * The mPDF settings for $document.
     *
     * @return array<string, mixed>
     */
    public static function settings(PrintDocument $document): array
    {
        return self::engineSettings() + [
            'format' => $document->format,
            'orientation' => $document->orientation,
            'margin_left' => $document->marginLeft,
            'margin_right' => $document->marginRight,
            // The least space above the body. A taller header (a long lab name
            // that wraps, a tall logo) pushes the body down instead of over it.
            'margin_top' => $document->marginTop,
            'setAutoTopMargin' => 'stretch',
            'autoMarginPadding' => 3,
            // The least space below the body: a taller footer ends the body higher up.
            'margin_bottom' => $document->marginBottom,
            'setAutoBottomMargin' => 'stretch',
            'margin_header' => $document->marginHeader,
            'margin_footer' => $document->marginFooter,
            // An <annotation file="..."> tag can attach a server file to the PDF.
            // Reports never write one, and this keeps attachments off even if a
            // later mPDF turns them on.
            'allowAnnotationFiles' => false,
        ];
    }

    /**
     * mPDF swaps markers such as {PAGENO}, {nbpg} and {DATE Y} anywhere in the
     * printed text, so a patient ID "AB{PAGENO}" would print "AB1". An invisible
     * word joiner after the brace of each of mPDF's markers keeps them as text.
     * Any other brace, as in "AB{12}" or "AB{abc}", is left as typed. mPDF
     * decodes entities before it looks for markers, so the text's entities are
     * decoded first, and the text escaped again: "{PAGENO&#125;" is a marker
     * too. Tags are left as they are: a brace in an image's path is part of its
     * file name.
     *
     * The document's own page markers become mPDF's. A page marker that only
     * decoding an entity made, as from a stored "&#57344;page&#57345;", is no
     * marker of the document's, and is dropped.
     */
    private function html(string $html): string
    {
        $markers = [PrintDocument::PAGE_NUMBER => '{PAGENO}', PrintDocument::PAGE_COUNT => '{nbpg}'];
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $i => $part) {
            // Odd parts are the tags the split kept.
            if ($i % 2 === 0) {
                $split = '/(' . implode('|', array_map('preg_quote', array_keys($markers))) . ')/u';
                $pieces = preg_split($split, $part, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$part];
                foreach ($pieces as $n => $piece) {
                    // Odd pieces are the document's page markers.
                    $pieces[$n] = $n % 2 === 1 ? $markers[$piece] : $this->text($piece, array_keys($markers));
                }
                $parts[$i] = implode('', $pieces);
            }
        }
        return implode('', $parts);
    }

    /**
     * Text between tags and markers: decoded, rid of any page marker the decoding
     * made, escaped again, and with mPDF's markers kept as text.
     *
     * @param list<string> $markers
     */
    private function text(string $text, array $markers): string
    {
        $text = str_replace($markers, '', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return (string) preg_replace(self::MARKER, "{\u{2060}", $text);
    }
}
