<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

/**
 * A report ready to print: plain HTML and CSS, and the page it goes on.
 *
 * The HTML is the report. A PdfRenderer prints it, and the report never names
 * the PDF library. So the HTML uses no library's own markup: no <pagebreak>, no
 * {PAGENO}. A page number in the header or footer is written as PAGE_NUMBER or
 * PAGE_COUNT, and each renderer puts in its own.
 *
 * The HTML is trusted: report code builds it. It escapes every stored value
 * where it goes in, and prints an image only once PdfImagePolicy accepts it.
 * Lengths are in mm or pt, so every renderer reads them the same way.
 */
final readonly class PrintDocument
{
    /** The page number, in the header or footer. Private-use characters, so no stored value holds them. */
    public const string PAGE_NUMBER = "\u{E000}page\u{E001}";

    /** The number of pages, in the header or footer. */
    public const string PAGE_COUNT = "\u{E000}pages\u{E001}";

    /**
     * @param string $css a style sheet for the whole document
     * @param float $marginTop the least space above the body, in mm: a taller header pushes the body down
     * @param ?string $watermark text printed large and faint across every page, such as "DRAFT"
     * @param ?string $letterhead a PDF file whose first page prints behind every page
     */
    public function __construct(
        public string $body,
        public string $header = '',
        public string $footer = '',
        public string $title = '',
        public string $css = '',
        public string $format = 'A4',
        public string $orientation = 'P',
        public float $marginTop = 27,
        public float $marginRight = 15,
        public float $marginBottom = 25,
        public float $marginLeft = 15,
        public float $marginHeader = 5,
        public float $marginFooter = 10,
        public ?string $watermark = null,
        public ?string $letterhead = null,
    ) {
    }
}
