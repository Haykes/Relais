<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Validate the rectangular grid shared by CSV and Excel exports. */
final readonly class ExportGrid
{
    /** @var non-empty-list<string> */
    public array $columns;

    /** @var list<list<string>> */
    public array $rows;

    /**
     * Check the submitted shape before passing any values to a writer.
     * One text budget covers the original headings, data and generated titles.
     */
    public function __construct(mixed $columns, mixed $rows, private TableLimits $limits = new TableLimits())
    {
        $headers = $this->validateColumns($columns);
        $this->rows = $this->validateRows($rows, count($headers));
        // Report invalid cells before any overflow caused by filling blank headings.
        $this->columns = $this->titles($headers);
    }

    /** @return non-empty-list<string> */
    private function validateColumns(mixed $columns): array
    {
        if (!self::isList($columns, TableLimits::MAX_COLUMNS) || !$columns) {
            throw new InvalidArgumentException('Le tableau doit contenir entre 1 et 60 colonnes.');
        }
        $this->limits->accept($columns);

        return $columns;
    }

    /** @return list<list<string>> */
    private function validateRows(mixed $rows, int $width): array
    {
        if (!self::isList($rows, TableLimits::MAX_ROWS)) {
            throw new InvalidArgumentException('Le tableau doit contenir au maximum 3 000 lignes.');
        }

        $this->checkGrid($rows, $width);

        return $rows;
    }

    /**
     * Only charge the extra bytes needed for generated titles. The originals already count.
     *
     * @param non-empty-list<string> $columns
     * @return non-empty-list<string>
     */
    private function titles(array $columns): array
    {
        $titles = (new ColumnTitles($columns))->forExport();
        $this->limits->checkTitleGrowth($columns, $titles);

        return $titles;
    }

    /**
     * @param list<mixed> $rows
     * @phpstan-assert list<list<string>> $rows
     */
    private function checkGrid(array $rows, int $width): void
    {
        foreach ($rows as $index => $line) {
            // Add one for the header and one for the zero-based index.
            self::checkWidth($line, $width, $index + 2);
            $this->limits->accept($line);
        }
    }

    /**
     * The editor can repair ragged imports. Each exported row must preserve column positions.
     *
     * @phpstan-assert list<mixed> $line
     */
    private static function checkWidth(mixed $line, int $width, int $rowNumber): void
    {
        if (!self::isList($line) || count($line) !== $width) {
            throw new InvalidArgumentException("La ligne $rowNumber ne correspond pas aux colonnes du tableau.");
        }
    }

    /** @phpstan-assert-if-true list<mixed> $value */
    private static function isList(mixed $value, int $maximum = PHP_INT_MAX): bool
    {
        return is_array($value) && array_is_list($value) && count($value) <= $maximum;
    }
}
