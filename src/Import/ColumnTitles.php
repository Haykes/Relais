<?php

declare(strict_types=1);

namespace App\Import;

/** Disambiguate headings for editing and keep user-supplied titles intact on export. */
final readonly class ColumnTitles
{
    /** @param non-empty-list<string> $headers */
    public function __construct(private array $headers)
    {
    }

    /**
     * Create names for extra columns when a data row is wider than its header.
     *
     * @return list<string>
     */
    public function forImport(int $width): array
    {
        $titles = array_pad($this->headers, $width, '');
        $bases = array_map($this->displayName(...), $titles, array_keys($titles));

        return array_map((new ColumnNames())->unique(...), $bases);
    }

    /**
     * Fill empty headings without renaming columns the user has already named.
     *
     * @return non-empty-list<string>
     */
    public function forExport(): array
    {
        // Reserve the whole row first. A generated name must never displace a later title.
        $names = new ColumnNames($this->headers);

        return array_map(
            fn (string $title, int $index): string => trim($title) === '' ? $names->unique($this->placeholder($index)) : $title,
            $this->headers,
            array_keys($this->headers),
        );
    }

    private function displayName(string $title, int $index): string
    {
        $trimmed = trim($title);

        return $trimmed === '' ? $this->placeholder($index) : $trimmed;
    }

    private function placeholder(int $index): string
    {
        return 'Colonne ' . ($index + 1);
    }
}
