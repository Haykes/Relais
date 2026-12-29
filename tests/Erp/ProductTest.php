<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\ImportBatch;
use App\Erp\ImportBatchFactory;
use App\Erp\LocalCatalogue;
use App\Erp\ProductFactory;
use App\Erp\StockChange;
use App\Erp\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProductTest extends TestCase
{
    private const PRODUCT = ['sku' => ' nom-001 ', 'name' => 'Lampe', 'category' => 'Bureau', 'price' => '1 020,5 €', 'stock' => '12'];

    public function testZeroIsAValidFilename(): void
    {
        $batch = ImportBatchFactory::fromArray([
            'key' => 'batch-name-0',
            'filename' => ' 0 ',
            'rows' => [self::PRODUCT],
        ]);

        self::assertSame('0', $batch->filename);
    }

    public function testFrenchFormatDoesNotRoundMoney(): void
    {
        $item = ProductFactory::fromArray(self::PRODUCT);
        self::assertSame('NOM-001', $item->sku);
        self::assertSame('1020.50', $item->price);
        self::assertSame(12, $item->stock);
        self::assertSame('12345678.90', ProductFactory::fromArray(['price' => "12\u{202f}345\u{00a0}678,9 €"] + self::PRODUCT)->price);
        self::assertSame('99999999.99', ProductFactory::fromArray(['price' => '99 999 999,99'] + self::PRODUCT)->price);
        self::assertSame('0.00', ProductFactory::fromArray(['price' => '0'] + self::PRODUCT)->price);
    }

    public function testInvalidBytesCannotSilentlyClearAnOptionalCategory(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Encodage de cellule invalide.');
        ProductFactory::fromArray(['category' => "Bureau\xff"] + self::PRODUCT);
    }

    public function testAPreviewErrorTakesPriorityOverAnInvalidProductOnTheNextLine(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ligne 1 — Aperçu incomplet.');
        ImportBatchFactory::fromArray([
            'key' => 'test-first-error',
            'rows' => [(object) self::PRODUCT, null],
            'basis' => [(object) ['version' => 5], null],
        ]);
    }

    /** @return iterable<array{array<string,string>}> */
    public static function invalid(): iterable
    {
        yield [['price' => '1,232']];
        yield [['price' => '-1']];
        yield [['price' => '1 2']];
        yield [['price' => '12.0 0']];
        yield [['price' => '2 51.00']];
        yield [['price' => '1, 5']];
        yield [['price' => '123 456 789']];
        yield [['price' => '1,2€€']];
        yield [['price' => '1' . "\0"]];
        yield [['stock' => '-1']];
        yield [['stock' => '0.5']];
        yield [['sku' => '=CMD()']];
        yield [['name' => ' ']];
        yield [['category' => str_repeat('É', 81)]];
        yield [['name' => str_repeat('É', 161)]];
        yield [['category' => "Divers\nMaison"]];
        yield [['name' => "A\tB"]];
    }

    /** @param array<string,string> $delta */
    #[DataProvider('invalid')]
    public function testInvalidLineIsRejected(array $delta): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProductFactory::fromArray($delta + self::PRODUCT);
    }

    public function testUnicodeLabelLimitsAreMeasuredInCharacters(): void
    {
        $name = str_repeat('É', 160);
        $category = str_repeat('À', 80);
        $product = ProductFactory::fromArray(['name' => $name, 'category' => $category] + self::PRODUCT);
        self::assertSame($name, $product->name);
        self::assertSame($category, $product->category);
    }

    public function testSkuIsUniqueWithinEachBatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ligne 2 — Référence en double avec la ligne 1.');
        ImportBatchFactory::fromArray([
            'key' => 'test-duplicate-1',
            'rows' => [self::PRODUCT, ['sku' => 'NOM-001'] + self::PRODUCT],
        ]);
    }

    public function testTheBatchItselfRejectsDuplicatesEvenOutsideHttp(): void
    {
        $first = ProductFactory::fromArray(self::PRODUCT);
        $second = ProductFactory::fromArray(['sku' => 'NOM-002'] + self::PRODUCT);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ligne 3 — Référence en double avec la ligne 2.');
        new ImportBatch('test-duplicate-2', 'Exemple', [$first, $second, $second], null);
    }

    /** @return iterable<string,array{mixed}> */
    public static function invalidSecondRows(): iterable
    {
        yield 'non-object' => ['erreur'];
        yield 'missing name' => [['sku' => 'A']];
        yield 'invalid price' => [['price' => 'x'] + self::PRODUCT];
    }

    #[DataProvider('invalidSecondRows')]
    public function testErrorsReferToTheEditedRow(mixed $row): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ligne 2 —');
        ImportBatchFactory::fromArray(['key' => 'test-invalid-row', 'rows' => [self::PRODUCT, $row]]);
    }

    public function testProvidedNullDoesNotDisablePreviewChecks(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Aperçu incorrect.');
        ImportBatchFactory::fromArray(['key' => 'test-invalid-basis', 'rows' => [self::PRODUCT], 'basis' => null]);
    }

    public function testAnotherEditorCannotSilentlyOverwriteAStockChange(): void
    {
        $catalogue = new LocalCatalogue(new \PDO('sqlite::memory:'));
        $catalogue->apply(ProductFactory::fromArray(self::PRODUCT), 3);
        $catalogue->changeStock(new StockChange('NOM-001', 0, 3, 12));

        $this->expectException(\InvalidArgumentException::class);
        $catalogue->changeStock(new StockChange('NOM-001', 8, 3, 12));
    }

    public function testRetryAfterALostResponsePreservesAManualStockCorrection(): void
    {
        $catalogue = new LocalCatalogue(new \PDO('sqlite::memory:'));
        $product = ProductFactory::fromArray(self::PRODUCT);
        $catalogue->apply($product, 3);
        $catalogue->changeStock(new StockChange($product->sku, 0, 3, $product->stock));

        // The worker never received the first response and resends the original quantity.
        self::assertSame(WriteResult::Duplicate, $catalogue->apply($product, 3));
        self::assertSame(0, $catalogue->all()[0]['stock']);
    }

    public function testReplayingAnOlderVersionDoesNotOverwriteStock(): void
    {
        $catalogue = new LocalCatalogue(new \PDO('sqlite::memory:'));
        $product = ProductFactory::fromArray(self::PRODUCT);
        self::assertSame(WriteResult::Applied, $catalogue->apply($product, 3));
        self::assertSame(WriteResult::Duplicate, $catalogue->apply($product, 3));
        $catalogue->changeStock(new StockChange($product->sku, 5, 3));

        self::assertSame(WriteResult::Obsolete, $catalogue->apply($product, 2));
        self::assertSame(5, $catalogue->all()[0]['stock']);

        self::assertSame(WriteResult::Applied, $catalogue->apply($product, 4));
        self::assertSame(12, $catalogue->all()[0]['stock']);
        self::assertCount(1, $catalogue->all());
    }

    public function testAnEmptySelectionCannotCreateAnEmptyBatchInPhp(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('entre 1 et 3 000');
        new ImportBatch('test-batch-empty', 'Vide', [], null);
    }

    public function testSizeIsCheckedBeforeLookingForDuplicateReferences(): void
    {
        $product = ProductFactory::fromArray(self::PRODUCT);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('entre 1 et 3 000');
        new ImportBatch('test-batch-too-large', 'Trop long', array_fill(0, 3_001, $product), null);
    }

    public function testALargeInvalidRequestIsRejectedBeforeMappingItsFirstCell(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('entre 1 et 3 000');
        ImportBatchFactory::fromArray(['key' => 'test-large-request', 'rows' => array_fill(0, 3_001, null)]);
    }

    public function testTheErpDoesNotReturnAProductUnderAnotherReference(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $catalogue = new LocalCatalogue($pdo);
        $catalogue->apply(ProductFactory::fromArray(self::PRODUCT), 3);
        $pdo->exec("UPDATE items SET sku = 'AUTRE'");

        $this->expectException(\UnexpectedValueException::class);
        $catalogue->all();
    }
}
