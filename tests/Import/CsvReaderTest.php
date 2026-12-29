<?php

declare(strict_types=1);

namespace App\Tests\Import;

use App\Import\CsvDelimiter;
use App\Import\CsvReader;
use App\Import\CsvText;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercise field boundaries independently of delimiter detection and sheet validation. */
final class CsvReaderTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function invalidFields(): iterable
    {
        yield 'unterminated quote' => ['"bleu""', 'Guillemet non fermé'];
        yield 'unexpected suffix' => ['"bleu" x', 'Caractère inattendu après les guillemets'];
    }

    #[DataProvider('invalidFields')]
    public function testMalformedFieldReportsTheLogicalRecordAfterAMultilineValue(string $field, string $reason): void
    {
        $csv = "SKU|Nom\r\n1|\"A,\r\nB;\"\"C\"\"\"\r\n2|" . $field;
        [$text, $delimiter] = (new CsvDelimiter())->resolve($csv);
        self::assertSame('|', $delimiter);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($reason . ' à la ligne CSV 3.');
        iterator_to_array((new CsvReader($text, $delimiter))->lines());
    }

    public function testAnExplicitUtf8MarkerPreventsFallbackToWindows1252(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Encodage CSV invalide');
        new CsvText("\xEF\xBB\xBFNom\nCaf\xE9");
    }
}
