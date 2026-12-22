<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;
use Throwable;

/**
 * Joins PDFs with mPDF, which reads each page of a file as a template and
 * places it on a page of the same size.
 *
 * mPDF holds every file it reads open until it is cleaned up. So a long list
 * is joined in parts of FILES_PER_PART, each closing its files when done, and
 * the parts are then joined.
 *
 * The joined file holds each font and image once: see SharingMpdf.
 */
final class MpdfJoiner implements PdfJoiner
{
    private const int FILES_PER_PART = 50;

    /** @param array<string, mixed> $engine mPDF settings to use over the usual ones, such as a test's fontDir */
    public function __construct(private readonly array $engine = [])
    {
    }

    #[\Override]
    public function joinFiles(array $files, string $output): void
    {
        if ($files === []) {
            throw new RuntimeException('There are no PDFs to join');
        }
        if (count($files) <= self::FILES_PER_PART) {
            $this->joinPart($files, $output);
            return;
        }
        $parts = [];
        try {
            foreach (array_chunk($files, self::FILES_PER_PART) as $n => $chunk) {
                $part = $output . '.part' . ($n + 1);
                $parts[] = $part;
                $this->joinPart($chunk, $part);
            }
            // The parts are joined the same way, so no join opens more than FILES_PER_PART files.
            $this->joinFiles($parts, $output);
        } finally {
            foreach ($parts as $part) {
                if (is_file($part)) {
                    unlink($part);
                }
            }
        }
    }

    /** @param list<string> $files */
    private function joinPart(array $files, string $output): void
    {
        $mpdf = new SharingMpdf($this->engine + MpdfRenderer::engineSettings());
        $mpdf->SetCreator('InteLIS');
        try {
            $bytes = $this->pages($mpdf, $files);
        } finally {
            // Closes every file this part read.
            $mpdf->cleanup();
        }
        if (file_put_contents($output, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Could not write the joined PDF');
        }
    }

    /**
     * Places every page of $files, in order, and returns the joined PDF.
     *
     * @param list<string> $files
     */
    private function pages(Mpdf $mpdf, array $files): string
    {
        foreach ($files as $file) {
            try {
                $pages = $mpdf->setSourceFile($file);
            } catch (Throwable $e) {
                throw new RuntimeException('Could not read a PDF to join: ' . basename($file), 0, $e);
            }
            for ($page = 1; $page <= $pages; $page++) {
                $template = $mpdf->importPage($page);
                $size = $mpdf->getTemplateSize($template);
                // The sheet as it is, width then height. mPDF would turn a sheet
                // given with orientation L, so a landscape page goes in as one.
                $mpdf->AddPageByArray([
                    'orientation' => 'P',
                    'sheet-size' => [$size['width'], $size['height']],
                    'margin-left' => 0,
                    'margin-right' => 0,
                    'margin-top' => 0,
                    'margin-bottom' => 0,
                ]);
                $mpdf->useTemplate($template);
            }
        }
        return $mpdf->Output('', Destination::STRING_RETURN);
    }
}
