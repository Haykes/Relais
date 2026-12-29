<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\ExcelRows;
use App\Import\ExportRequest;
use App\Import\FileTable;
use App\Import\XlsxXmlInspector;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Check workbook limits and relationships at the boundary with PhpSpreadsheet. */
final class ExcelBoundariesTest extends TestCase
{
    public function testSparseCellsAreReadInAddressOrderAndFormulasCountedOncePerPass(): void
    {
        $book = new Spreadsheet();
        try {
            $sheet = $book->getActiveSheet();
            $text = new RichText();
            $text->createTextRun('Tasse ');
            $text->createTextRun('bleue');
            $sheet->setCellValue('D800', '=2+2');
            $sheet->setCellValue('B800', $text);
            $sheet->setCellValue('A6', true);
            $sheet->setCellValue('C6', false);
            $rows = new ExcelRows($sheet);

            $expected = [['TRUE', '', 'FALSE'], ['', 'Tasse bleue', '', '=2+2']];
            self::assertSame($expected, iterator_to_array($rows->lines()));
            self::assertSame($expected, iterator_to_array($rows->lines()));
            self::assertSame(['Formules conservées comme texte, sans calcul : 1.'], $rows->warnings());
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function testExportFilterIncludesTheLastRowEvenIfAllItsCellsAreEmpty(): void
    {
        $request = ExportRequest::fromArray([
            'format' => 'xlsx',
            'columns' => ['SKU', 'Nom'],
            'rows' => [['003', 'Tasse'], ['', '']],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'relais-excel-');
        self::assertIsString($path);
        try {
            file_put_contents($path, (new FileTable())->export($request));
            $book = (new Xlsx())->load($path);
            $sheet = $book->getActiveSheet();
            self::assertSame('A1:B3', $sheet->getAutoFilter()->getRange());
            self::assertSame('A2', $sheet->getFreezePane());
            self::assertSame('003', $sheet->getCell('A2')->getValue());
        } finally {
            if (isset($book)) {
                $book->disconnectWorksheets();
            }
            unlink($path);
        }
    }

    public function testInvalidUtf8IsRejectedBeforeCreatingAWorkbook(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('texte invalide');
        ExportRequest::fromArray(['format' => 'xlsx', 'columns' => ['Nom'], 'rows' => [["Caf\xC3"]]]);
    }

    /** @return iterable<string, array{string}> */
    public static function externalImages(): iterable
    {
        yield 'absolute URL' => ['https://example.invalid/photo.png'];
        yield 'network path' => ['\\\\server\\share\\photo.png'];
        yield 'protocol-relative URL' => ['//example.invalid/photo.png'];
    }

    #[DataProvider('externalImages')]
    public function testExternalImageWithoutTargetModeIsRejectedEvenWhenLinksAreAllowed(string $target): void
    {
        $inspector = new XlsxXmlInspector();
        $inspector->check('<Relationship Type="office/hyperlink" TargetMode="External" Target="' . $target . '"/>');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ressource externe');
        $inspector->check('<Relationship Type="office/image" Target="' . $target . '"/>');
    }

    public function testRejectedXmlDoesNotChangeTheErrorModeForTheNextReader(): void
    {
        $previous = libxml_use_internal_errors(false);
        try {
            $inspector = new XlsxXmlInspector();
            try {
                $inspector->check('<!DOCTYPE worksheet><worksheet/>');
                self::fail('Le lecteur aurait dû refuser la déclaration.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('interdite', $exception->getMessage());
            }
            self::assertFalse(libxml_use_internal_errors());
            $inspector->check('<worksheet><c><v>0</v></c></worksheet>');
            self::assertFalse(libxml_use_internal_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }
    }
}
