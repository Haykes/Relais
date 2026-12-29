<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use RuntimeException;

/**
 * Write a UTF-8 byte order mark and Windows line endings for Excel.
 * Semicolons keep decimal commas inside price fields.
 */
final readonly class CsvExporter implements TableExporter
{
    /**
     * Write the edited headings first, then stream the selected rows in their current order.
     *
     * @param resource $stream
     */
    public function write(ExportRequest $request, $stream): void
    {
        $this->writeHeader($stream, $request->columns);
        foreach ($request->rows as $line) {
            $this->writeLine($stream, $line);
        }
    }

    /**
     * @param resource $stream
     * @param list<string> $line
     */
    private function writeLine($stream, array $line): void
    {
        if (fputcsv($stream, array_map(self::neutralize(...), $line), ';', '"', '', "\r\n") === false) {
            throw new RuntimeException('Échec de l’écriture CSV.');
        }
    }

    /**
     * @param resource $stream
     * @param non-empty-list<string> $columns
     */
    private function writeHeader($stream, array $columns): void
    {
        $titles = implode(';', array_map($this->quotedTitle(...), $columns));
        $header = "\xEF\xBB\xBF{$this->directive($columns)}$titles\r\n";
        if (fwrite($stream, $header) !== strlen($header)) {
            throw new RuntimeException('Échec de l’écriture de l’en-tête CSV.');
        }
    }

    /** @param non-empty-list<string> $columns */
    private function directive(array $columns): string
    {
        // If the only heading looks like an Excel directive, add a real one first.
        // This keeps the heading intact on the next import.
        return count($columns) === 1 && preg_match('/^sep=[;,\t|]$/iD', $columns[0]) ? "sep=;\r\n" : '';
    }

    private function quotedTitle(string $title): string
    {
        // Always quote headings so commas and pipes cannot influence delimiter detection.
        return '"' . str_replace('"', '""', self::neutralize($title)) . '"';
    }

    /** Guard both headings and data against spreadsheet formula interpretation. */
    private static function neutralize(string $value): string
    {
        // A leading tab forces fputcsv to quote formula-like values.
        // Keep an existing tab so repeated exports never add more.
        if (str_starts_with($value, "\t") || !preg_match('/\A[\p{Z}\p{C}]*[=+\-@＝＋－＠]/u', $value)) {
            return $value;
        }
        if (mb_strlen($value, 'UTF-8') === TableLimits::MAX_CELL_CHARS) {
            throw new InvalidArgumentException('La protection CSV dépasserait 32 767 caractères. Choisissez l’export XLSX.');
        }

        return "\t" . $value;
    }
}
