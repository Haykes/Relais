<?php

declare(strict_types=1);

namespace App\Import;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Build a fresh workbook from the current selection so the export cannot
 * inherit styles, links or macros from the source file.
 */
final readonly class ExcelExporter implements TableExporter
{
    /**
     * Write the selected cells as text in a new workbook and release it after export.
     *
     * @param resource $stream
     */
    public function write(ExportRequest $request, $stream): void
    {
        $book = new Spreadsheet();
        try {
            $this->fillWorksheet($book->getActiveSheet(), $request);
            // Write exactly what the editor shows, without calculating formulas.
            (new XlsxWriter($book))->setPreCalculateFormulas(false)->save($stream);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function fillWorksheet(Worksheet $page, ExportRequest $request): void
    {
        $this->writeRow($page, 1, $request->columns);
        foreach ($request->rows as $index => $line) {
            $this->writeRow($page, $index + 2, $line);
        }
        $this->formatWorksheet($page);
    }

    /** @param list<string> $line */
    private function writeRow(Worksheet $page, int $row, array $line): void
    {
        foreach ($line as $index => $text) {
            // Keep both leading zeroes in codes like “0007” and literal formula text.
            $page->setCellValueExplicit([$index + 1, $row], $text, DataType::TYPE_STRING);
        }
    }

    private function formatWorksheet(Worksheet $page): void
    {
        $page->setTitle('Catalogue')->freezePane('A2');
        // Compute the filter range only after writing the last row.
        $page->setAutoFilter($page->calculateWorksheetDimension());
        $page->getDefaultColumnDimension()->setWidth(22);
        $title = $page->getStyle("A1:{$page->getHighestColumn()}1");
        $title->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $title->getFill()->setFillType('solid')->getStartColor()->setRGB('155E54');
    }
}
