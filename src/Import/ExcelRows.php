<?php

declare(strict_types=1);

namespace App\Import;

use Generator;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Walk the populated cells of a sparse sheet without allocating the missing rows. */
final class ExcelRows
{
    private int $formulas = 0;

    public function __construct(private readonly Worksheet $sheet)
    {
    }

    /**
     * Coordinates arrive in row order, so only one row needs to be assembled
     * at a time. TableBuilder adds trailing blanks once it knows the width
     * of the entire sheet.
     *
     * @return Generator<int, list<string>>
     */
    public function lines(): Generator
    {
        $this->formulas = 0;
        $row = [];
        $rowNumber = null;
        foreach ($this->cells() as $cell) {
            // A jump in row numbers should yield one row, even across a gap of thousands.
            if ($row && $cell->row !== $rowNumber) {
                yield $row;
                $row = [];
            }
            $rowNumber = $cell->row;
            $row = $cell->appendTo($row);
        }
        if ($row) {
            yield $row;
        }
    }

    /**
     * Read after consuming the generator. The formula count grows as cells are read.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        if ($this->formulas === 0) {
            return [];
        }

        return [sprintf('Formules conservées comme texte, sans calcul : %d.', $this->formulas)];
    }

    /** @return Generator<int, ExcelCell> */
    private function cells(): Generator
    {
        foreach ($this->sheet->getCoordinates() as $address) {
            $cell = ExcelCell::capture($this->sheet->getCell($address));
            if ($cell !== null) {
                $this->formulas += (int) $cell->formula;
                yield $cell;
            }
        }
    }
}
