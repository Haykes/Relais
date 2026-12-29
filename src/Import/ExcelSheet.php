<?php

declare(strict_types=1);

namespace App\Import;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Identify a sheet by name. Its index can change when only one sheet is loaded. */
final readonly class ExcelSheet
{
    /** @var list<string> */
    private array $names;
    private string $name;

    /** @param array<string> $names */
    public function __construct(array $names, private int $index)
    {
        $this->names = array_values($names);
        $this->name = $this->names[$index] ?? throw new InvalidArgumentException('Cette feuille Excel est introuvable.');
    }

    /** Release the workbook as soon as the grid and its warnings have been copied. */
    public function read(IReader $reader, string $path): ImportedTable
    {
        $book = $reader->setLoadSheetsOnly($this->name)->load($path);
        try {
            return $this->table($book);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function table(Spreadsheet $book): ImportedTable
    {
        $rows = new ExcelRows($this->worksheet($book));
        $table = new TableBuilder();
        $table->appendRows($rows->lines());

        return $table->build($rows->warnings(), $this->names, $this->index);
    }

    private function worksheet(Spreadsheet $book): Worksheet
    {
        return $book->getSheetByName($this->name) ?? throw new InvalidArgumentException('Impossible d’ouvrir cette feuille Excel.');
    }
}
