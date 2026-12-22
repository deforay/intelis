<?php

namespace App\Helpers;

use RuntimeException;

class PdfConcatenateHelper extends BasePdf
{
	public array $files = [];
	public function setFiles(array $files): void
	{
		$this->files = $files;
	}

	/**
	 * Merge PDFs with optional chunking to avoid file handle limits.
	 *
	 * @param array<int,string> $files
	 * @throws RuntimeException when a file is missing: the PDF would leave a result out
	 */
	public function mergeFiles(array $files, string $outputPath, int $chunkSize = 50): void
	{
		$missing = array_filter($files, static fn(string $file): bool => !is_file($file));
		if ($files === [] || $missing !== []) {
			throw new RuntimeException('A page of the PDF is missing');
		}

		$parts = [];
		try {
			if ($chunkSize > 0 && count($files) > $chunkSize) {
				foreach (array_chunk(array_values($files), $chunkSize) as $number => $chunk) {
					// Named after this PDF: prints that run at the same time share the folder.
					$parts[] = $part = "$outputPath.part-$number";
					(new self())->mergeInto($chunk, $part);
				}
				$files = $parts;
			}
			$this->mergeInto($files, $outputPath);
		} finally {
			array_map(unlink(...), array_filter($parts, is_file(...)));
		}
	}

	/** @param array<int,string> $files */
	private function mergeInto(array $files, string $outputPath): void
	{
		$this->setFiles($files);
		$this->setPrintHeader(false);
		$this->setPrintFooter(false);
		$this->concat();
		$this->Output($outputPath, "F");
	}

	public function concat(): void
	{
		foreach ($this->files as $file) {
			$pagecount = $this->setSourceFile($file);
			for ($i = 1; $i <= $pagecount; $i++) {
				$tplidx = $this->importPage($i);
				$s = $this->getTemplateSize($tplidx);
				$this->AddPage($s['orientation'], [$s['width'], $s['height']]);
				$this->useTemplate($tplidx);
			}
		}
	}
}
