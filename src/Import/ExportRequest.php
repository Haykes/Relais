<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** A validated snapshot of the editor selection and the requested output format. */
final readonly class ExportRequest
{
    /**
     * @param non-empty-list<string> $columns
     * @param list<list<string>> $rows
     * @param 'csv'|'xlsx' $format
     */
    private function __construct(
        public array $columns,
        public array $rows,
        public string $format,
    ) {
    }

    /**
     * Parse the format before allocating the grid. Legacy XLS is only supported on input.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $value = $data['format'] ?? null;
        $format = match (is_string($value) ? strtolower($value) : null) {
            'csv' => 'csv',
            'xlsx' => 'xlsx',
            default => throw new InvalidArgumentException('Export disponible en CSV ou XLSX.'),
        };

        // Editing can change the grid dimensions after import, or start with no file at all.
        $grid = new ExportGrid($data['columns'] ?? null, $data['rows'] ?? null);

        return new self($grid->columns, $grid->rows, $format);
    }
}
