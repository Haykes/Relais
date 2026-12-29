<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/** Limit cells visited, even when a sparse sheet contains a single row far down the page. */
final class ExcelCellLimit implements IReadFilter
{
    // The reader also visits the header row. TableBuilder checks the actual
    // width and number of nonblank data rows separately.
    private const MAX_CELLS = (TableLimits::MAX_ROWS + 1) * TableLimits::MAX_COLUMNS;
    private int $visited = 0;

    /** Stop the reader on overflow. Returning false would silently drop a cell. */
    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
    {
        if (++$this->visited > self::MAX_CELLS) {
            throw new InvalidArgumentException('La feuille Excel est trop grande. Retirez les cellules inutilisées ou scindez le fichier.');
        }

        return true;
    }
}
