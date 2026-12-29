<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\ExcelCellLimit;
use App\Import\ExportRequest;
use App\Import\FileTable;
use App\Import\ImportedTable;
use App\Import\TableExporter;
use App\Import\TableReader;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Exercise actual file readers and writers through the same entry points as the API. */
final class FileTableTest extends TestCase
{
    private string $path;
    private FileTable $table;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'relais-table-');
        $this->table = new FileTable();
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    public function testSignatureIsCheckedBeforeInvokingTheSelectedReader(): void
    {
        $reader = $this->createMock(TableReader::class);
        $reader->expects(self::never())->method('read');
        $service = new FileTable(xlsxReader: $reader);
        file_put_contents($this->path, "Référence\n001\n");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('extension');
        $service->read($this->path, 'articles.xlsx');
    }

    public function testExportStreamIsClosedEvenIfTheExporterFails(): void
    {
        $stream = null;
        $writer = $this->createMock(TableExporter::class);
        $writer->expects(self::once())->method('write')->willReturnCallback(
            static function (ExportRequest $request, mixed $target) use (&$stream): void {
                $stream = $target;
                throw new InvalidArgumentException('Échec ' . $request->format);
            }
        );
        $service = new FileTable(csvExporter: $writer);
        $request = ExportRequest::fromArray(['columns' => ['SKU'], 'rows' => [], 'format' => 'CSV']);

        try {
            $service->export($request);
            self::fail('L’erreur d’écriture aurait dû remonter.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Échec csv', $exception->getMessage());
        }

        self::assertIsClosedResource($stream);
    }

    public function testSharedServiceStartsEachReadWithFreshCsvState(): void
    {
        $first = $this->csv("sep=|\nCode|Nom\n001|\"Lampe \"\"Bleue\"\"\"  ");
        self::assertSame([['001', 'Lampe "Bleue"']], $first->rows);

        $next = $this->csv("Code,Quantité\n002,0");
        self::assertSame(',', $next->delimiter);
        self::assertSame([['002', '0']], $next->rows);
    }

    public function testAQuotedExcelDirectiveIsRemovedBeforeReadingColumnNames(): void
    {
        $table = $this->csv("\"sep=|\"\r\nCode|Stock\r\n007|0");
        self::assertSame('|', $table->delimiter);
        self::assertSame(['Code', 'Stock'], $table->columns);
        self::assertSame([['007', '0']], $table->rows);
    }

    public function testFirstLineOfAMultilineTitleCannotBeAnExcelDirective(): void
    {
        $table = $this->csv("\"sep=;\nsuite du titre\"|Nom\n001|Lampe");
        self::assertSame('|', $table->delimiter);
        self::assertSame(["sep=;\nsuite du titre", 'Nom'], $table->columns);
        self::assertSame([['001', 'Lampe']], $table->rows);
    }

    public function testQuotedTitleIdentifiesACommaEvenWhenSemicolonsAreMoreFrequent(): void
    {
        $table = $this->csv("\"Réf. \"\"fournisseur\"\"\",Gamme;format;taille\r\n\"001\",Papier;bleu;A4");
        self::assertSame(',', $table->delimiter);
        self::assertSame(['Réf. "fournisseur"', 'Gamme;format;taille'], $table->columns);
        self::assertSame([['001', 'Papier;bleu;A4']], $table->rows);
    }

    /** @return iterable<string, array{string}> */
    public static function exportFormats(): iterable
    {
        yield 'CSV' => ['csv'];
        yield 'XLSX' => ['xlsx'];
    }

    #[DataProvider('exportFormats')]
    public function testEmptyEditedHeadingsCannotTurnTheFirstProductIntoATitle(string $format): void
    {
        $rows = [['001', '', ''], ['002', 'Encre', '']];
        file_put_contents($this->path, $this->export(['', ' ', ''], $rows, $format));
        $table = $this->table->read($this->path, 'articles.' . $format);

        self::assertSame(['Colonne 1', 'Colonne 2', 'Colonne 3'], $table->columns);
        self::assertSame($rows, $table->rows);
    }

    #[DataProvider('exportFormats')]
    public function testGeneratedTitlesDoNotRenameAnExistingColumnOnReimport(string $format): void
    {
        $titles = ['', 'COLONNE 1', 'Colonne 1 (2)'];
        $rows = [['A', 'B', 'C']];
        file_put_contents($this->path, $this->export($titles, $rows, $format));
        $table = $this->table->read($this->path, 'articles.' . $format);

        self::assertSame(['Colonne 1 (3)', 'COLONNE 1', 'Colonne 1 (2)'], $table->columns);
        self::assertSame($rows, $table->rows);
    }

    public function testRenamedHeadersCannotExceedTheTextBudget(): void
    {
        // Exactly 8 MiB: 256 full cells of 32,767 bytes, 254 more bytes and two one-byte headings.
        $cell = str_repeat('é', 16_383) . 'x';
        $rows = array_fill(0, 128, [$cell, $cell]);
        $rows[] = [str_repeat('x', 254), ''];
        file_put_contents($this->path, $this->export(['A', 'A'], $rows, 'xlsx'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('8 Mio');
        $this->table->read($this->path, 'articles.xlsx');
    }

    public function testFrenchCsvWithDecimalCommasAndMultilineQuotes(): void
    {
        $data = $this->csv("\xEF\xBB\xBFRéf. article;Désignation;Famille;P.U. H.T. (€);Qté disponible\r\n"
            . "0004;\"Bloc \"\"Épure\"\";\nA5\";Papeterie;5,40;0\r\n");

        self::assertSame(';', $data->delimiter);
        self::assertSame(['sku' => 0, 'name' => 1, 'category' => 2, 'price' => 3, 'stock' => 4], $data->mapping);
        self::assertSame([['0004', "Bloc \"Épure\";\nA5", 'Papeterie', '5,40', '0']], $data->rows);
        self::assertSame([], $data->warnings);
    }

    public function testFinalEmptyCellsAndDoubledQuotesWorkWithMixedLineEndings(): void
    {
        $table = $this->csv("Code;Nom;Stock\r\n1;\"\"\"A\"\"\";\r2;\"B\"\"C\";\n3;D;");

        self::assertSame([['1', '"A"', ''], ['2', 'B"C', ''], ['3', 'D', '']], $table->rows);
        self::assertSame([], $table->warnings);
    }

    public function testDuplicateTitleSkipsAUserProvidedSuffixIgnoringCase(): void
    {
        $table = $this->csv("Nom;Nom (2);nom;Nom\nA;B;C;D");

        self::assertSame(['Nom', 'Nom (2)', 'nom (3)', 'Nom (4)'], $table->columns);
        self::assertSame([['A', 'B', 'C', 'D']], $table->rows);
    }

    public function testDelimiterSkipsBlankRecordsAndQuotedPunctuation(): void
    {
        $data = $this->csv(" \r\n\r\n\"Code,article;\"\"lot\"\"\nHT\"|Nom\r\n001|\"Lampe;rouge,\npetite\"");
        self::assertSame('|', $data->delimiter);
        self::assertSame(["Code,article;\"lot\"\nHT", 'Nom'], $data->columns);
        self::assertSame([['001', "Lampe;rouge,\npetite"]], $data->rows);
    }

    public function testDelimiterSampleCountsLogicalRecordsIncludingTheHeader(): void
    {
        $data = $this->csv("Code;Nom,Prix\r\n" . str_repeat("A;B,C\r\n", 23) . 'D,E');
        self::assertSame(';', $data->delimiter);
        self::assertSame(['D,E', ''], $data->rows[23]);
    }

    public function testUtf32LeMarkerIsNotMistakenForUtf16Le(): void
    {
        $encoded = mb_convert_encoding("Réf\tNom\n001\tCafé", 'UTF-32LE', 'UTF-8');
        $data = $this->csv("\xFF\xFE\x00\x00" . $encoded);
        self::assertSame([['001', 'Café']], $data->rows);
        self::assertSame(['Encodage UTF-32LE converti en UTF-8.'], $data->warnings);
    }

    public function testPreferExplicitTaxExclusiveHeadingAndKeepUnknownColumns(): void
    {
        $data = $this->csv("Price,Price Ex VAT,ProductName,item_code,Stock Qty,Color,Category\n"
            . "12,10,\"Pen, blue\",P-01,3,blue,Office\n");
        self::assertSame(',', $data->delimiter);
        self::assertSame(['sku' => 3, 'name' => 2, 'category' => 6, 'price' => 1, 'stock' => 4], $data->mapping);
        self::assertSame('blue', $data->rows[0][5]);
        self::assertSame('Pen, blue', $data->rows[0][2]);
    }

    #[DataProvider('exportFormats')]
    public function testAmbiguousPricesRequireAChoiceEvenIfAGenericPriceIsAvailable(string $format): void
    {
        $titles = ['SKU', 'Prix', 'Prix HT', 'Prix H.T. (€)', 'Stock'];
        $rows = [['001', '5', '4', '3', '0']];
        file_put_contents($this->path, $this->export($titles, $rows, $format));
        $table = $this->table->read($this->path, 'articles.' . $format);

        self::assertNull($table->mapping['price']);
        self::assertSame(4, $table->mapping['stock']);
        self::assertSame($rows, $table->rows);
        self::assertStringContainsString('Colonnes 3, 4', implode(' ', $table->warnings));
    }

    public function testAmbiguousFieldsEachKeepTheirOriginalColumnNumbers(): void
    {
        $table = $this->csv("Prix HT;SKU;Nom;Prix;Code SKU;Prix H.T. (€);SKU.;Stock\n"
            . "5;001;Stylo;6;002;4;003;0\n");

        // A lower-priority alias cannot settle a tie, even when it is unique.
        self::assertSame(['sku' => null, 'name' => 2, 'category' => null, 'price' => null, 'stock' => 7], $table->mapping);
        self::assertCount(2, $table->warnings);
        self::assertStringContainsString('Colonnes 2, 7', $table->warnings[0]);
        self::assertStringContainsString('Colonnes 1, 6', $table->warnings[1]);
    }

    public function testInchMarkInsideAnUnquotedHeadingDoesNotHideTheDelimiter(): void
    {
        $table = $this->csv("Écran 15\",Stock,SKU\r\n\"Lampe, bleue\",0,0007\r\n");
        self::assertSame(',', $table->delimiter);
        self::assertSame(['Écran 15"', 'Stock', 'SKU'], $table->columns);
        self::assertSame([['Lampe, bleue', '0', '0007']], $table->rows);
    }

    public function testNoSilentGuessWhenPriceIncludesTax(): void
    {
        $data = $this->csv("Article\tPrix TTC\nLampe\t12\n");
        self::assertSame("\t", $data->delimiter);
        self::assertNull($data->mapping['price']);
    }

    public function testForeignCurrencyIsNotMistakenForEuros(): void
    {
        $data = $this->csv("SKU;Prix HT ($);Prix HT (£);Prix (€)\nP-01;10;8;9\n");
        self::assertSame(3, $data->mapping['price']);
    }

    public function testCsvHeaderSeparatorsDoNotChangeTheExportedTable(): void
    {
        foreach (['Nom,complet', 'Couleur|type', 'sep=;', 'sep=,'] as $name) {
            $rows = [['Stylo,bois'], ['Bleu|mat']];
            $data = $this->csv($this->export([$name], $rows, 'csv'));
            self::assertSame(';', $data->delimiter);
            self::assertSame([$name], $data->columns);
            self::assertSame($rows, $data->rows);
        }
    }

    public function testRepeatedCsvExportsDoNotAccumulateTabs(): void
    {
        $first = $this->export(['Code'], [['=1+2'], [' +4'], ["\t@5"]], 'csv');
        $data = $this->csv($first);
        self::assertSame([["\t=1+2"], ["\t +4"], ["\t@5"]], $data->rows);
        self::assertSame($first, $this->export($data->columns, $data->rows, 'csv'));
    }

    public function testAddedCsvProtectionCannotExceedTheCellLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('32 767');
        $this->export(['Valeur'], [['=' . str_repeat('1', 32766)]], 'csv');
    }

    public function testLongDuplicateHeadersCanStillBeExported(): void
    {
        $header = str_repeat('É', 32767);
        $data = $this->csv($header . ';' . $header . "\nA;B\n");
        self::assertSame($header, $data->columns[0]);
        self::assertStringEndsWith(' (2)', $data->columns[1]);
        self::assertSame(32767, mb_strlen($data->columns[1]));
        self::assertNotEmpty($this->export($data->columns, $data->rows, 'csv'));
    }

    public function testCsvEncodingAndExcelSeparatorDirective(): void
    {
        $data = $this->csv("sep=|\rR\xe9f|Nom\r001|Crayon \x80\r");
        self::assertSame('|', $data->delimiter);
        self::assertSame(['Réf', 'Nom'], $data->columns);
        self::assertSame([['001', 'Crayon €']], $data->rows);
        self::assertNotEmpty($data->warnings);
        $utf = $this->csv("\xFF\xFE" . mb_convert_encoding("Nom;Qté\nÉquerre;4", 'UTF-16LE', 'UTF-8'));
        self::assertSame([['Équerre', '4']], $utf->rows);
    }

    public function testTrimmingTitlesDoesNotAlterValuesOrTriggerARenamingWarning(): void
    {
        $data = $this->csv("  SKU ; Nom \n 001 ; Papier ");
        self::assertSame(['SKU', 'Nom'], $data->columns);
        self::assertSame([[' 001 ', ' Papier ']], $data->rows);
        self::assertSame([], $data->warnings);
    }

    public function testDuplicateAndBlankHeadersAreUniqueAndNoValueIsDropped(): void
    {
        $data = $this->csv("\nSKU;;sku\n0;;Z;A\n\n0002;Bloc;");
        self::assertSame(['SKU', 'Colonne 2', 'sku (2)', 'Colonne 4'], $data->columns);
        self::assertSame([['0', '', 'Z', 'A'], ['0002', 'Bloc', '', '']], $data->rows);
        self::assertNull($data->mapping['sku']);
        self::assertCount(4, $data->warnings);
        self::assertStringContainsString('Colonnes 1, 3', $data->warnings[3]);
    }

    public function testCsvExportProtectsHeadersAndPotentialFormulas(): void
    {
        $csv = $this->export(['=1+1', 'Nom'], [['001', ' @texte'], ['+1', 'a;b'], ['-1', '＝1']], 'csv');
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv);
        self::assertStringContainsString("\"\t=1+1\"", $csv);
        self::assertSame([['001', "\t @texte"], ["\t+1", 'a;b'], ["\t-1", "\t＝1"]], $this->csv($csv)->rows);
    }

    public function testXlsxExportUsesExplicitTextAndPreservesLeadingZeroes(): void
    {
        $bytes = $this->export(['SKU', 'Nom'], [['001', '=1+2'], ['002', 'Chaise']], 'xlsx');
        file_put_contents($this->path, $bytes);
        $book = (new XlsxReader())->load($this->path);
        self::assertSame(DataType::TYPE_STRING, $book->getActiveSheet()->getCell('B2')->getDataType());
        $book->disconnectWorksheets();
        $result = $this->table->read($this->path, 'export.xlsx');
        self::assertSame([['001', '=1+2'], ['002', 'Chaise']], $result->rows);
        self::assertSame([], $result->warnings);
    }

    /** @return iterable<string, array{string}> */
    public static function workbooks(): iterable
    {
        yield 'Excel XML' => ['xlsx'];
        yield 'Excel 97-2003' => ['xls'];
    }

    #[DataProvider('workbooks')]
    public function testFifteenDigitNumericIdentifiersAreNotRounded(string $extension): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setCellValue('A1', 'Code')->setCellValue('A2', 123456789012345);
        $writer = $extension === 'xls' ? new Xls($book) : new Xlsx($book);
        $writer->save($this->path);
        $book->disconnectWorksheets();
        $data = $this->table->read($this->path, 'articles.' . $extension);
        self::assertSame([['123456789012345']], $data->rows);
    }

    public function testXlsxIsRejectedBeforeTheReaderWouldSilentlyShortenText(): void
    {
        file_put_contents($this->path, $this->export(['Nom'], [['VALEUR']], 'xlsx'));
        $zip = new ZipArchive();
        $zip->open($this->path);
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        self::assertIsString($xml);
        $zip->addFromString('xl/sharedStrings.xml', str_replace('VALEUR', str_repeat('É', 32768), $xml));
        $zip->close();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('32 767');
        $this->table->read($this->path, 'articles.xlsx');
    }

    public function testRichTextRunsShareTheSameCellLimit(): void
    {
        $run = '<r><t>' . str_repeat('É', 16384) . '</t></r>';
        $this->archive('xl/sharedStrings.xml', '<sst><si>' . $run . $run . '</si></sst>');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('32 767');
        $this->table->read($this->path, 'articles.xlsx');
    }

    public function testDoctypeInSheetIsRejected(): void
    {
        $this->archive('xl/worksheets/sheet1.xml', '<!DOCTYPE worksheet><worksheet/>');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Déclaration XML interdite');
        $this->table->read($this->path, 'articles.xlsx');
    }

    public function testExcelCellBudgetIncludesTheHeaderAndCountsVisits(): void
    {
        $filter = new ExcelCellLimit();
        for ($visit = 1; $visit < 180060; ++$visit) {
            $filter->readCell('A', $visit);
        }
        self::assertTrue($filter->readCell('A', 180060));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('trop grande');
        $filter->readCell('A', 180061);
    }

    public function testMaximumXlsxTextLengthCountsCharactersAndNotBytes(): void
    {
        $rows = [[str_repeat('É', 32767)]];
        file_put_contents($this->path, $this->export(['Libellé'], $rows, 'xlsx'));
        self::assertSame($rows, $this->table->read($this->path, 'articles.xlsx')->rows);
    }

    public function testInvalidXmlCodePointCannotProduceACorruptWorkbook(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->export(['Libellé'], [["Nom\u{FFFF}"]], 'xlsx');
    }

    public function testPartialWorksheetXmlCannotProduceAPartialTable(): void
    {
        $this->archive('xl/worksheets/sheet1.xml', '<worksheet><sheetData><row>');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('XML illisibles');
        $this->table->read($this->path, 'articles.xlsx');
    }

    #[DataProvider('workbooks')]
    public function testExcelSheetSelectionAndFormulasRemainInert(string $extension): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('Notes')->setCellValue('A1', 'Notes');
        $sheet = $book->createSheet()->setTitle('Été');
        $sheet->fromArray([['Référence', 'Nom', 'Prix HT'], ['R-1', 'Lampe', '=2+2']]);
        $sheet->setCellValue('C5', 0);
        $writer = $extension === 'xls' ? new Xls($book) : new Xlsx($book);
        $writer->setPreCalculateFormulas(false);
        $writer->save($this->path);
        $book->disconnectWorksheets();

        $data = $this->table->read($this->path, 'test.' . $extension, 1);
        self::assertSame(['Notes', 'Été'], $data->sheets);
        self::assertSame(1, $data->sheet);
        self::assertNull($data->delimiter);
        self::assertSame(['R-1', 'Lampe', '=2+2'], $data->rows[0]);
        self::assertSame(['', '', '0'], $data->rows[1]);
        self::assertStringContainsString('sans calcul', implode(' ', $data->warnings));
    }

    public function testSparseExcelRowsKeepZeroBooleanAndEmptyPositions(): void
    {
        $book = new Spreadsheet();
        $page = $book->getActiveSheet();
        $page->fromArray([['SKU', 'Nom', 'Stock']]);
        $page->setCellValueExplicit('A50', '001', DataType::TYPE_STRING);
        $page->setCellValue('C50', 0);
        $page->setCellValue('B700', '  Texte  ');
        $page->setCellValue('C700', false);
        (new Xlsx($book))->save($this->path);
        $book->disconnectWorksheets();

        $table = $this->table->read($this->path, 'articles.xlsx');
        self::assertSame([['001', '', '0'], ['', '  Texte  ', 'FALSE']], $table->rows);
        self::assertSame([], $table->warnings);
    }

    public function testTooWideExcelSheetFailsWithoutTruncation(): void
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setCellValue('A1', 'SKU')->setCellValue('BI2', 'hors plage');
        (new Xlsx($book))->save($this->path);
        $book->disconnectWorksheets();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('60 colonnes');
        $this->table->read($this->path, 'plage.xlsx');
    }

    public function testZipEntriesCannotReferToTheSameSheetWithDifferentCase(): void
    {
        $zip = new ZipArchive();
        $zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet/>');
        $zip->addFromString('XL/WORKSHEETS/SHEET1.XML', '<worksheet/>');
        $zip->close();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('chemin non autorisé');
        $this->table->read($this->path, 'articles.xlsx');
    }

    public function testUnexpectedExternalLinksInArchiveAreRefused(): void
    {
        $this->archive('xl/externalLinks/externalLink1.xml', '<test/>');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('référence externe');
        $this->table->read($this->path, 'classeur.xlsx');
    }

    public function testExternalPictureRejectedBeforeLoading(): void
    {
        $this->archive(
            'xl/drawings/_rels/demo.xml.rels',
            '<Relationships><Relationship Type="image" TargetMode="External" Target="https://example.invalid/test.png"/></Relationships>'
        );
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ressource externe');
        $this->table->read($this->path, 'classeur.xlsx');
    }

    public function testUncompressedArchiveLimit(): void
    {
        $this->archive('xl/worksheets/sheet1.xml', str_repeat(' ', 24 * 1024 * 1024 + 1));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('24 Mio');
        $this->table->read($this->path, 'classeur.xlsx');
    }

    public function testRenamedArchiveCannotBeImportedAsCsv(): void
    {
        $this->archive('note.txt', 'données');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('extension');
        $this->table->read($this->path, 'classeur.csv');
    }

    public function testExampleFilesRemainReadableAndHaveTheSameSchema(): void
    {
        $dir = dirname(__DIR__, 2) . '/examples/';
        $csv = $this->table->read($dir . 'catalogue.csv', 'catalogue.csv');
        $excel = $this->table->read($dir . 'catalogue.xlsx', 'catalogue.xlsx');
        self::assertSame($csv->columns, $excel->columns);
        self::assertSame(['sku' => 0, 'name' => 1, 'category' => 2, 'price' => 3, 'stock' => 4], $excel->mapping);
        self::assertSame(['Catalogue', 'À corriger'], $excel->sheets);
        self::assertCount(12, $excel->rows);
        self::assertSame('NOM-001', $excel->rows[0][0]);
    }

    public function testMaximumCsvSizeInRowsIsInclusive(): void
    {
        $data = $this->csv("Réf\n" . str_repeat("0\n", 3000));
        self::assertCount(3000, $data->rows);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidFiles(): iterable
    {
        yield 'empty' => ['', 'empty.csv'];
        yield 'no usable rows' => [" ; \n;;\n", 'blank.csv'];
        yield 'binary' => ["X\0Y", 'binary.csv'];
        yield 'bad quotes' => ["a;b\n1;\"open", 'bad.csv'];
        yield 'trailing characters' => ["a;b\n1;\"name\"xyz", 'bad.csv'];
        yield 'too wide' => [str_repeat('a;', 60) . 'x', 'many.csv'];
        yield 'too many rows' => ["Nom\n" . str_repeat("X\n", 3001), 'many.csv'];
        yield 'cell too long' => ['Nom' . str_repeat('a', 32765), 'cell.csv'];
        yield 'unknown extension' => ['a,b', 'data.txt'];
        yield 'corrupt workbook' => ['a,b', 'data.xlsx'];
        yield 'xlsx mismatched signature' => ["PK\x03\x04invalid", 'data.xlsx'];
        yield 'csv disguised as xls' => ['a,b', 'data.xls'];
        yield 'unsupported macros' => ['a,b', 'data.xlsm'];
    }

    #[DataProvider('invalidFiles')]
    public function testInvalidFilesFailExplicitly(string $contents, string $filename): void
    {
        file_put_contents($this->path, $contents);
        $this->expectException(InvalidArgumentException::class);
        $this->table->read($this->path, $filename);
    }

    public function testBinaryLimitAppliedBeforeParsing(): void
    {
        file_put_contents($this->path, str_repeat('x', FileTable::MAX_FILE_BYTES + 1));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('5 Mio');
        $this->table->read($this->path, 'large.csv');
    }

    public function testPartialRowRejectedOnExport(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->export(['SKU', 'Nom'], [['001']], 'csv');
    }

    /**
     * @param list<string> $columns
     * @param list<list<string>> $rows
     */
    private function export(array $columns, array $rows, string $format): string
    {
        return $this->table->export(ExportRequest::fromArray(compact('columns', 'rows', 'format')));
    }

    private function csv(string $text): ImportedTable
    {
        file_put_contents($this->path, $text);

        return $this->table->read($this->path, 'CATALOGUE.CSV');
    }

    private function archive(string $filename, string $contents): void
    {
        $zip = new ZipArchive();
        $zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($filename, $contents);
        $zip->close();
    }
}
