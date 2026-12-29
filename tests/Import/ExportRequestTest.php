<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\ExportRequest;
use App\Import\FileTable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A grid can be edited after import, so the export request must validate it again. */
final class ExportRequestTest extends TestCase
{
    private const TABLE = ['format' => 'CSV', 'columns' => ['SKU'], 'rows' => [['001']]];

    public function testFormatIsCanonicalAndTheInputIsPreserved(): void
    {
        $request = ExportRequest::fromArray(self::TABLE);
        self::assertSame('csv', $request->format);
        self::assertSame([['001']], $request->rows);
    }

    public function testEditorCanExportTheExactMaximumDimensions(): void
    {
        $columns = array_fill(0, 60, 'Titre');
        $rows = array_fill(0, 3_000, array_fill(0, 60, '0'));
        $request = ExportRequest::fromArray(['columns' => $columns, 'rows' => $rows, 'format' => 'XLSX']);

        self::assertSame('xlsx', $request->format);
        self::assertCount(60, $request->columns);
        self::assertCount(3_000, $request->rows);
    }

    public function testOnlyBlankTitlesAreReplacedAndLaterTitlesKeepPriority(): void
    {
        $columns = ['  ', '0', ' colonne 1 ', 'Colonne 1 (2)', '0'];
        $request = ExportRequest::fromArray(['columns' => $columns, 'rows' => []] + self::TABLE);

        self::assertSame(['Colonne 1 (3)', '0', ' colonne 1 ', 'Colonne 1 (2)', '0'], $request->columns);
        self::assertSame([], $request->rows);
    }

    public function testIncompleteRowReportsItsNumberIncludingTheHeader(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('La ligne 3 ne correspond pas aux colonnes du tableau.');
        ExportRequest::fromArray([
            'format' => 'csv',
            'columns' => ['SKU', 'Nom'],
            'rows' => [['001', 'Lampe'], ['002']],
        ]);
    }

    public function testBlankHeadingReplacementAlsoCountsAgainstTheTextBudget(): void
    {
        $rows = array_fill(0, 256, [str_repeat('a', 32_767)]);
        $rows[] = [str_repeat('b', 255)];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('8 Mio');
        ExportRequest::fromArray(['columns' => [''], 'rows' => $rows] + self::TABLE);
    }

    public function testTextBudgetIncludesHeadersAndRowsTogether(): void
    {
        $rows = array_fill(0, 256, [str_repeat('a', 32767)]);
        $header = str_repeat('A', 256);
        $table = ExportRequest::fromArray(['columns' => [$header], 'rows' => $rows] + self::TABLE);
        self::assertCount(256, $table->rows);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('8 Mio');
        ExportRequest::fromArray(['columns' => [$header . 'B'], 'rows' => $rows] + self::TABLE);
    }

    public function testImportedPayloadRetainsTheEditorContract(): void
    {
        $source = dirname(__DIR__, 2) . '/examples/catalogue.csv';
        $table = (new FileTable())->read($source, 'catalogue.csv');
        $payload = $table->toArray();
        self::assertSame(['columns', 'rows', 'sheets', 'sheet', 'delimiter', 'mapping', 'warnings'], array_keys($payload));
        self::assertSame($table->rows, $payload['rows']);
        self::assertSame($table->columns, $payload['columns']);
        self::assertSame(0, $payload['sheet']);
        self::assertSame([], $payload['sheets']);
        self::assertSame(';', $payload['delimiter']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedInput(): iterable
    {
        yield 'non-string format' => [['format' => ['CSV']]];
        yield 'unknown format' => [['format' => 'xls']];
        yield 'extra column after editing' => [['columns' => array_fill(0, 61, 'Titre'), 'rows' => []]];
        yield 'extra row after editing' => [['rows' => array_fill(0, 3_001, ['001'])]];
        yield 'associative cell positions' => [['rows' => [['B' => '001']]]];
        yield 'no headers' => [['columns' => []]];
        yield 'associative columns' => [['columns' => ['A' => 'SKU']]];
        yield 'invalid header' => [['columns' => [null]]];
        yield 'scalar collection' => [['rows' => '123']];
        yield 'associative rows' => [['rows' => [1 => ['SKU']]]];
        yield 'scalar row' => [['rows' => ['SKU']]];
        yield 'empty row' => [['rows' => [[]]]];
        yield 'extra cell in a row' => [['rows' => [['001', 'Lampe']]]];
        yield 'invalid UTF-8' => [['rows' => [["\xC3\x28"]]]];
        yield 'invalid cell' => [['rows' => [[false]]]];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('malformedInput')]
    public function testMalformedInputFailsAtTheBoundary(array $change): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExportRequest::fromArray($change + self::TABLE);
    }
}
