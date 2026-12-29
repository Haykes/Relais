<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use InvalidArgumentException;

/** Report logical record numbers so line breaks inside a field do not skew diagnostics. */
final class CsvReader
{
    private readonly CsvCursor $cursor;
    private int $number = 0;

    public function __construct(string $text, private readonly string $delimiter)
    {
        $this->cursor = new CsvCursor($text, $delimiter);
    }

    /**
     * Read once per instance. Yield records as they finish so TableBuilder can
     * stop parsing as soon as the sheet exceeds a limit.
     *
     * @return Generator<int, list<string>>
     */
    public function lines(): Generator
    {
        while ($this->cursor->current() !== '') {
            ++$this->number;
            $row = [$this->cell(0)];
            // A trailing delimiter introduces one more empty field.
            while ($this->cursor->separator() === $this->delimiter) {
                $row[] = $this->cell(count($row));
            }

            yield $row;
        }
    }

    private function cell(int $index): string
    {
        if ($index >= TableLimits::MAX_COLUMNS) {
            throw new InvalidArgumentException("La ligne CSV $this->number dépasse 60 colonnes.");
        }
        if ($this->cursor->current() !== '"') {
            return $this->cursor->plain();
        }

        return $this->quoted();
    }

    private function quoted(): string
    {
        $cell = $this->cursor->quoted()
            ?? throw new InvalidArgumentException("Guillemet non fermé à la ligne CSV $this->number.");

        // Allow spaces after the closing quote, but reject anything that would lose data.
        $this->cursor->skip(' ');
        if (!$this->cursor->atBoundary()) {
            throw new InvalidArgumentException("Caractère inattendu après les guillemets à la ligne CSV $this->number.");
        }

        return $cell;
    }
}
