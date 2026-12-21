<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

/**
 * Prints a PrintDocument as a PDF. The DI container names the one in use, so a
 * report never depends on a PDF library.
 */
interface PdfRenderer
{
    /** The PDF file's bytes. Throws when the document cannot be printed. */
    public function render(PrintDocument $document): string;
}
