<?php

declare(strict_types=1);

namespace App\Import;

/**
 * Grid data and import diagnostics. Text cells preserve leading zeroes in product codes.
 *
 * @phpstan-type TablePayload array{
 *     columns:list<string>, rows:list<list<string>>, sheets:list<string>,
 *     sheet:int, delimiter:?string, mapping:array<string, ?int>, warnings:list<string>
 * }
 */
final readonly class ImportedTable
{
    /**
     * @param list<string> $columns
     * @param list<list<string>> $rows
     * @param list<string> $sheets
     * @param array<string, ?int> $mapping
     * @param list<string> $warnings
     */
    public function __construct(
        public array $columns,
        public array $rows,
        public array $sheets,
        public int $sheet,
        public ?string $delimiter,
        public array $mapping,
        public array $warnings,
    ) {
    }

    /**
     * Keep sheet selection, column suggestions and warnings alongside the grid in the API.
     *
     * @return TablePayload
     */
    public function toArray(): array
    {
        return [
            'columns' => $this->columns,
            'rows' => $this->rows,
            'sheets' => $this->sheets,
            'sheet' => $this->sheet,
            'delimiter' => $this->delimiter,
            'mapping' => $this->mapping,
            'warnings' => $this->warnings,
        ];
    }
}
