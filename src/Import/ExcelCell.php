<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Stringable;

/** Snapshot the value and position before PhpSpreadsheet detaches the cell on the next read. */
final readonly class ExcelCell
{
    public int $row;
    public bool $formula;
    private int $column;

    private function __construct(Cell $cell, private string $text)
    {
        $this->row = $cell->getRow();
        $this->formula = $cell->isFormula();
        $this->column = Coordinate::columnIndexFromString($cell->getColumn());
        TableLimits::checkColumnCount($this->column);
    }

    /** Skip blank cells without evaluating formulas or collapsing false and zero. */
    public static function capture(Cell $cell): ?self
    {
        // Calling getCalculatedValue() would execute a formula from the upload.
        $value = $cell->getValue();

        return in_array($value, [null, ''], true) ? null : new self($cell, self::toText($value));
    }

    /** Preserve Excel scalar values as editable text before detaching the cell. */
    private static function toText(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? 'TRUE' : 'FALSE',
            // Casting to string can round XLS product codes beyond 14 significant digits.
            is_float($value) => json_encode($value, JSON_THROW_ON_ERROR),
            // PhpSpreadsheet rich text exposes its plain text through Stringable.
            is_scalar($value), $value instanceof Stringable => (string) $value,
            default => throw new InvalidArgumentException('La cellule contient une valeur Excel non reconnue.'),
        };
    }

    /**
     * Cells arrive from left to right. Fill only the gaps before this cell.
     *
     * @param list<string> $row
     * @return list<string>
     */
    public function appendTo(array $row): array
    {
        return [...array_pad($row, $this->column - 1, ''), $this->text];
    }
}
