<?php

declare(strict_types=1);

namespace App\Import;

use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/** Use a fresh PhpSpreadsheet reader for each file of the configured format. */
final readonly class ExcelTable implements TableReader
{
    /** @param 'xls'|'xlsx' $extension */
    public function __construct(private string $extension, private XlsxInspector $inspector = new XlsxInspector())
    {
    }

    /** Load the requested sheet by its position in the original workbook. */
    public function read(string $path, int $sheet): ImportedTable
    {
        $reader = $this->reader($path);

        // Keep the full sheet list available to the editor while loading only one sheet.
        return (new ExcelSheet($reader->listWorksheetNames($path), $sheet))->read($reader, $path);
    }

    /** Skip formatting and external images. The editor only needs cell contents. */
    private function configure(Xls|Xlsx $reader): Xls|Xlsx
    {
        return $reader->setReadDataOnly(true)
            ->setReadEmptyCells(false)
            ->setAllowExternalImages(false)
            ->setReadFilter(new ExcelCellLimit());
    }

    /**
     * Inspect the XLSX archive before even asking for its sheet names.
     * Legacy XLS is a binary format with a separate reader.
     */
    private function reader(string $path): Xls|Xlsx
    {
        if ($this->extension === 'xlsx') {
            $this->inspector->check($path);

            return $this->configure(new Xlsx());
        }

        return $this->configure(new Xls());
    }
}
