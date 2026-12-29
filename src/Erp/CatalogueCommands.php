<?php

declare(strict_types=1);

namespace App\Erp;

/** Commands available to the editor, independent of how deliveries reach the ERP. */
interface CatalogueCommands
{
    /**
     * Accept a batch for asynchronous delivery. The count is the number of submitted products,
     * including on an idempotent retry.
     *
     * @return array{batch:int,count:int}
     */
    public function submit(ImportBatch $batch): array;

    /**
     * Confirm a manual correction only after the ERP has accepted it.
     *
     * @return array{ok:true}
     */
    public function changeStock(StockChange $change): array;

    /**
     * Report how many failures were requeued and how many a later import superseded.
     *
     * @return array{count:int,obsolete:int}
     */
    public function retry(int $batch): array;
}
