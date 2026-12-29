<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Give each CSV its own cursor and text budget, even when reusing the reader. */
final readonly class CsvTable implements TableReader
{
    public function __construct(private CsvDelimiter $delimiter = new CsvDelimiter())
    {
    }

    /** Decode before sampling so the cursor always scans UTF-8, even for UTF-16 input. */
    public function read(string $path, int $sheet): ImportedTable
    {
        if ($sheet !== 0) {
            throw new InvalidArgumentException('Un fichier CSV ne contient pas de feuilles.');
        }
        // Strip any Excel “sep=” directive before looking for the header row.
        $csv = $this->loadText($path);
        [$text, $delimiter] = $this->delimiter->resolve($csv->text);
        $reader = new CsvReader($text, $delimiter);
        $builder = new TableBuilder();
        $builder->appendRows($reader->lines());

        return $builder->build($csv->warnings(), delimiter: $delimiter);
    }

    private function loadText(string $path): CsvText
    {
        $bytes = file_get_contents($path);
        if ($bytes === false) {
            throw new InvalidArgumentException('Le CSV est illisible.');
        }

        return new CsvText($bytes);
    }
}
