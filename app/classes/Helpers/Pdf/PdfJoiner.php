<?php

declare(strict_types=1);

namespace App\Helpers\Pdf;

/**
 * Joins PDF files into one: every page of each file, in order. A result print
 * prints a file per sample, and the lab downloads one.
 */
interface PdfJoiner
{
    /**
     * @param list<string> $files the PDFs to join, in order
     * @throws \RuntimeException when a file cannot be read or the result cannot be written
     */
    public function joinFiles(array $files, string $output): void;
}
