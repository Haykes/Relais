<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** Route a local upload or a grid export to its format-specific adapter. */
final readonly class FileTable
{
    public const MAX_ROWS = TableLimits::MAX_ROWS;
    public const MAX_COLUMNS = TableLimits::MAX_COLUMNS;
    public const MAX_FILE_BYTES = ImportSource::MAX_FILE_BYTES;
    public const MAX_CELL_CHARS = TableLimits::MAX_CELL_CHARS;

    /** Bind readers and writers independently. Legacy XLS is only accepted on input. */
    public function __construct(
        private TableReader $csvReader = new CsvTable(),
        private TableReader $xlsReader = new ExcelTable('xls'),
        private TableReader $xlsxReader = new ExcelTable('xlsx'),
        private TableExporter $csvExporter = new CsvExporter(),
        private TableExporter $xlsxExporter = new ExcelExporter(),
    ) {
    }

    /**
     * Check the temporary file against the original filename before selecting a reader.
     * Sheet numbers are zero-based. CSV accepts only the first sheet.
     *
     * @throws InvalidArgumentException when the upload or requested sheet cannot be read
     */
    public function read(string $path, string $originalName, int $sheet = 0): ImportedTable
    {
        $source = new ImportSource($path, $originalName);

        try {
            return $this->reader($source)->read($source->path, $sheet);
        } catch (InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            // Keep server paths out of the API response, but retain the underlying exception.
            throw new InvalidArgumentException('Lecture impossible. Vérifiez le format du fichier et sa protection.', 0, $exception);
        }
    }

    private function reader(ImportSource $source): TableReader
    {
        return match ($source->extension) {
            'csv' => $this->csvReader,
            'xls' => $this->xlsReader,
            'xlsx' => $this->xlsxReader,
        };
    }

    /** Write the current selection even when the editor started from a blank grid. */
    public function export(ExportRequest $request): string
    {
        $stream = $this->openStream();
        try {
            $this->exporter($request)->write($request, $stream);

            return $this->contents($stream);
        } finally {
            fclose($stream);
        }
    }

    private function exporter(ExportRequest $request): TableExporter
    {
        return match ($request->format) {
            'csv' => $this->csvExporter,
            'xlsx' => $this->xlsxExporter,
        };
    }

    /** @return resource */
    private function openStream()
    {
        // php://temp spills large exports to disk and removes the file when the stream closes.
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Impossible de préparer l’export.');
        }

        return $stream;
    }

    /** @param resource $stream */
    private function contents($stream): string
    {
        $output = stream_get_contents($stream, offset: 0);
        if ($output === false) {
            throw new RuntimeException('Lecture de l’export impossible.');
        }

        return $output;
    }
}
