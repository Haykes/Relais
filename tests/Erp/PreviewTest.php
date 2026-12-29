<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\CatalogueConflict;
use App\Erp\CatalogueEntry;
use App\Erp\ImportBatch;
use App\Erp\ImportBatchFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreviewTest extends TestCase
{
    /** @param list<array<string,int|null>> $basis */
    private static function batch(array $basis = [['version' => 5, 'stock' => 0]]): ImportBatch
    {
        return ImportBatchFactory::fromArray([
            'rows' => [['sku' => '001', 'name' => 'Lampe', 'category' => '', 'price' => '9.5', 'stock' => 0]],
            'key' => 'test-preview-1',
            'basis' => $basis,
        ]);
    }

    public function testZeroStockIsDifferentFromANewArticle(): void
    {
        $batch = self::batch();
        $latest = ['001' => ['id' => 5, 'state' => 'done']];
        $batch->check($latest, ['001' => new CatalogueEntry($batch->products[0], 5)]);
        self::batch([['version' => null, 'stock' => null]])->check([], []);
        $this->expectException(CatalogueConflict::class);
        $batch->check($latest, []);
    }

    /** @return iterable<string,array{int,int,string}> */
    public static function stale(): iterable
    {
        yield 'changed stock' => [5, 1, 'done'];
        yield 'later import' => [6, 0, 'done'];
        yield 'in flight' => [5, 0, 'sent'];
        yield 'retry queued' => [5, 0, 'queued'];
    }

    #[DataProvider('stale')]
    public function testConflictingPreview(int $version, int $stock, string $state): void
    {
        $batch = self::batch([['version' => $version, 'stock' => $stock]]);
        $this->expectException(CatalogueConflict::class);
        $this->expectExceptionMessage($state === 'done' ? '001 a changé' : 'en cours pour la référence 001');
        $batch->check(['001' => ['id' => 5, 'state' => $state]], ['001' => new CatalogueEntry($batch->products[0], 5)]);
    }

    /** @return iterable<string,array{array<string,mixed>}> */
    public static function invalidObservations(): iterable
    {
        yield 'version textuelle' => [['version' => '5']];
        yield 'version égale à zéro' => [['version' => 0]];
        yield 'stock textuel' => [['stock' => '0']];
        yield 'stock négatif' => [['stock' => -1]];
        yield 'stock excessif' => [['stock' => 100_000_000]];
    }

    /** @param array<string,mixed> $values */
    #[DataProvider('invalidObservations')]
    public function testInvalidLocalObservationsDoNotBecomeValidPreviews(array $values): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ligne 1 —');
        ImportBatchFactory::fromArray([
            'key' => 'test-invalid-preview',
            'rows' => [self::batch()->products[0]->toArray()],
            'basis' => [$values + ['version' => 5, 'stock' => 0]],
        ]);
    }

    public function testAnIncompletePreviewIsNotAnImplicitCreate(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::batch([['stock' => null]]);
    }

    public function testAnEmptyPreviewIsRejectedForANonEmptyBatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::batch([]);
    }

    public function testRetryWithUnchangedStockMakesTheOldCategoryStale(): void
    {
        $batch = self::batch([['version' => 28, 'erpVersion' => 27, 'stock' => 0]]);
        $product = $batch->products[0];
        $latest = ['001' => ['id' => 28, 'state' => 'failed']];
        $batch->check($latest, ['001' => new CatalogueEntry($product, 27)]);

        // The same delivery ID was retried between preview and confirmation.
        $latest['001']['state'] = 'done';
        $this->expectException(CatalogueConflict::class);
        $this->expectExceptionMessage('001 a changé');
        $batch->check($latest, ['001' => new CatalogueEntry($product, 28)]);
    }

    public function testExplicitAbsenceDiffersFromAnItemThatHasJustArrived(): void
    {
        $batch = self::batch([['version' => 5, 'erpVersion' => null, 'stock' => null]]);
        $batch->check(['001' => ['id' => 5, 'state' => 'failed']], []);

        $this->expectException(CatalogueConflict::class);
        $batch->check(['001' => ['id' => 5, 'state' => 'done']], ['001' => new CatalogueEntry($batch->products[0], 5)]);
    }

    public function testOlderClientsStillCheckStockEvenWhenTheyDoNotKnowTheErpVersion(): void
    {
        $batch = self::batch();
        $latest = ['001' => ['id' => 5, 'state' => 'failed']];
        $batch->check($latest, ['001' => new CatalogueEntry($batch->products[0], 4)]);
        $this->expectException(CatalogueConflict::class);
        $batch->check($latest, []);
    }

    /** @return iterable<string,array{mixed,?int}> */
    public static function invalidErpVersions(): iterable
    {
        yield 'texte' => ['4', 0];
        yield 'booléen' => [true, 0];
        yield 'zéro' => [0, 0];
        yield 'négatif' => [-1, 0];
        yield 'version sans stock' => [4, null];
        yield 'stock sans version' => [null, 0];
    }

    #[DataProvider('invalidErpVersions')]
    public function testPreviewErrorsIdentifyTheAffectedLine(mixed $erpVersion, ?int $stock): void
    {
        $row = ['name' => 'Lampe', 'category' => '', 'price' => '9.5', 'stock' => 0];
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Ligne 2 —');
        ImportBatchFactory::fromArray([
            'key' => 'test-preview-2',
            'rows' => [['sku' => 'A'] + $row, ['sku' => 'B'] + $row],
            'basis' => [
                ['version' => null, 'erpVersion' => null, 'stock' => null],
                ['version' => 5, 'erpVersion' => $erpVersion, 'stock' => $stock],
            ],
        ]);
    }
}
