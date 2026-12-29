<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\BatchRepository;
use App\Erp\CatalogueGateway;
use App\Erp\CatalogueWriter;
use App\Erp\ImportBatch;
use App\Erp\ImportBatchFactory;
use PHPUnit\Framework\TestCase;

final class CatalogueWriterTest extends TestCase
{
    public function testAnImportWithoutAPreviewDoesNotDependOnErpAvailability(): void
    {
        $batch = ImportBatchFactory::fromArray([
            'key' => 'import-offline-01',
            'rows' => [['sku' => 'A', 'name' => 'Lampe', 'category' => '', 'price' => '17.30', 'stock' => 0]],
        ]);
        $erp = $this->createMock(CatalogueGateway::class);
        $erp->expects(self::never())->method('products');
        $batches = $this->createMock(BatchRepository::class);
        $batches->expects(self::once())->method('submit')->with($batch, self::isCallable())
            ->willReturnCallback(static function (ImportBatch $batch, callable $verify): int {
                $verify([]);

                return 42;
            });

        self::assertSame(['batch' => 42, 'count' => 1], (new CatalogueWriter($batches, $erp))->submit($batch));
    }
}
