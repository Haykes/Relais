<?php

declare(strict_types=1);

namespace App\Erp;

/** Coordinate asynchronous imports and synchronous stock corrections from the editor. */
final readonly class CatalogueWriter implements CatalogueCommands
{
    public function __construct(private BatchRepository $batches, private CatalogueGateway $erp)
    {
    }

    /**
     * Check the preview inside the repository callback so a replay skips validation against
     * stock that the original request may already have changed.
     *
     * @return array{batch:int,count:int}
     */
    public function submit(ImportBatch $batch): array
    {
        $id = $this->batches->submit($batch, function (array $latest) use ($batch): void {
            // An import without a preview only needs the local registry, even during an ERP
            // outage.
            $actual = $batch->basis === null ? [] : $this->erp->products();
            $batch->check($latest, $actual);
        });

        return ['batch' => $id, 'count' => count($batch->products)];
    }

    /**
     * Hold the catalogue lock across the ERP call to prevent an import between the version check
     * and the write.
     *
     * @return array{ok:true}
     */
    public function changeStock(StockChange $change): array
    {
        $this->batches->onCurrentVersion($change->sku, $change->version, function () use ($change): void {
            $this->erp->changeStock($change);
        });

        return ['ok' => true];
    }

    /**
     * Report how many failed deliveries were requeued and how many a later import superseded.
     *
     * @return array{count:int,obsolete:int}
     */
    public function retry(int $batch): array
    {
        return $this->batches->retry($batch);
    }
}
