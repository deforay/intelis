<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

use Mpdf\Mpdf;
use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfType;

/**
 * An mPDF that writes a stream found in several imported PDFs once.
 *
 * Each result PDF holds its own copy of the fonts, the logo and the signatures.
 * mPDF copies them all, so a joined file repeats them on every page. Here the
 * first copy is written, and every later one points to it. Two streams are the
 * same only when their settings and all their bytes are.
 */
final class SharingMpdf extends Mpdf
{
    /** @var array<string, int> the number each stream is written under, by its content */
    private array $written = [];

    #[\Override]
    public function writePdfType(PdfType $value)
    {
        if ($value instanceof PdfIndirectObjectReference) {
            $this->share($value->value);
        }
        parent::writePdfType($value);
    }

    /** Points an object of the file being read to the same stream, when one is written already. */
    private function share(int $object): void
    {
        $reader = $this->currentReaderId;
        if (isset($this->objectMap[$reader][$object])) {
            return;
        }
        $stream = $this->getPdfReader($reader)->getParser()->getIndirectObject($object)->value;
        // A form holds a page's content, which is never the same twice.
        if (!$stream instanceof PdfStream || ($stream->value->value['Subtype']->value ?? null) === 'Form') {
            return;
        }
        $content = hash('sha256', $this->describe($stream->value) . "\n" . $stream->getStream());
        if (isset($this->written[$content])) {
            $this->objectMap[$reader][$object] = $this->written[$content];
            return;
        }
        $this->written[$content] = $this->objectMap[$reader][$object] = ++$this->n;
        $this->objectsToCopy[$reader][] = $object;
    }

    /**
     * A stream's settings as text. One that points to another stream, as an image does
     * to its transparency, names the number that stream is written under.
     */
    private function describe(PdfType $value): string
    {
        if ($value instanceof PdfIndirectObjectReference) {
            $this->share($value->value);
            $number = $this->objectMap[$this->currentReaderId][$value->value] ?? null;
            // Not a stream: the same number in another file is another object.
            return $number === null ? "{$this->currentReaderId}:{$value->value}" : "$number 0 R";
        }
        if ($value instanceof PdfArray || $value instanceof PdfDictionary) {
            $parts = [];
            foreach ($value->value as $name => $entry) {
                $parts[] = $name . ' ' . $this->describe($entry);
            }
            return $value::class . '[' . implode(',', $parts) . ']';
        }
        return ($value instanceof PdfName ? '/' : $value::class) . json_encode($value->value, JSON_THROW_ON_ERROR);
    }
}
