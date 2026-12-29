<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;

/** Build one editable grid as the reader yields rows, checking limits along the way. */
final class TableBuilder
{
    /** @var list<string> */
    private array $headers = [];
    /** @var list<list<string>> */
    private array $rows = [];
    private int $width = 0;
    private int $emptyRows = 0;
    private bool $unevenRows = false;

    public function __construct(private readonly TableLimits $limits = new TableLimits())
    {
    }

    /**
     * The first nonblank row supplies the headings in both formats.
     * It does not count towards the data row limit.
     *
     * @param iterable<list<mixed>> $lines
     */
    public function appendRows(iterable $lines): void
    {
        foreach ($lines as $line) {
            if (!$this->acceptLine($line)) {
                ++$this->emptyRows;
                continue;
            }
            $this->append($line);
        }
    }

    /**
     * Validate before trimming so whitespace still counts towards the text budget.
     *
     * @param list<mixed> $line
     * @phpstan-assert list<string> $line
     */
    private function acceptLine(array $line): bool
    {
        TableLimits::checkColumnCount(count($line));
        $this->limits->accept($line);

        return array_any($line, static fn (string $cell): bool => trim($cell) !== '');
    }

    /** @param list<string> $line */
    private function append(array $line): void
    {
        // Keep data beyond the last heading. Those columns get names when the sheet ends.
        $this->width = max($this->width, count($line));
        if (!$this->headers) {
            $this->headers = $line;

            return;
        }

        // Only data rows count towards this limit.
        if (count($this->rows) >= TableLimits::MAX_ROWS) {
            throw new InvalidArgumentException('La feuille dépasse 3 000 lignes de données. Scindez-la avant l’import.');
        }
        if (count($line) !== count($this->headers)) {
            $this->unevenRows = true;
        }
        $this->rows[] = $line;
    }

    /**
     * Pad short rows and combine reader diagnostics with any changes made to the grid.
     *
     * @param list<string> $sheets
     * @param list<string> $warnings
     */
    public function build(array $warnings = [], array $sheets = [], int $sheet = 0, ?string $delimiter = null): ImportedTable
    {
        if (!$this->headers) {
            throw new InvalidArgumentException('Aucune ligne de données lisible dans ce fichier ou cette feuille.');
        }
        $columns = $this->columns($this->headers);
        // Match the original headings. Renaming a second “Prix HT” to “Prix HT (2)”
        // for display would otherwise hide the ambiguity from the matcher.
        $matcher = new ColumnMatcher($this->headers);

        return new ImportedTable(
            columns: $columns,
            rows: $this->rectangularRows(),
            sheets: $sheets,
            sheet: $sheet,
            delimiter: $delimiter,
            mapping: $matcher->mapping,
            warnings: [...$warnings, ...$this->warnings($columns), ...$matcher->warnings],
        );
    }

    /**
     * @param non-empty-list<string> $headers
     * @return list<string>
     */
    private function columns(array $headers): array
    {
        // The widest row determines how many extra titles to generate.
        // Include their text in the final size check.
        $columns = (new ColumnTitles($headers))->forImport($this->width);
        $this->limits->checkTitleGrowth($headers, $columns);

        return $columns;
    }

    /** @return list<list<string>> */
    private function rectangularRows(): array
    {
        if (!$this->unevenRows) {
            return $this->rows;
        }

        return array_map(fn (array $row): array => array_pad($row, $this->width, ''), $this->rows);
    }

    /**
     * @param list<string> $columns
     * @return list<string>
     */
    private function warnings(array $columns): array
    {
        $warnings = [];
        if ($this->emptyRows) {
            $warnings[] = sprintf('Lignes vides ignorées : %d.', $this->emptyRows);
        }
        if ($this->unevenRows) {
            $warnings[] = 'Longueurs de lignes différentes. Les cellules manquantes ont été laissées vides.';
        }
        if (array_map(trim(...), $this->headers) !== $columns) {
            $warnings[] = 'Les titres vides ou en double ont été renommés pour distinguer chaque colonne.';
        }

        return $warnings;
    }
}
