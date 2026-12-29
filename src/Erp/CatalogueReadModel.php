<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Local data for the catalogue and its delivery history, available during ERP outages.
 *
 * @phpstan-type BatchSummary array{
 *     id:int, filename:string, created_at:string, total:int,
 *     done:int, obsolete:int, failed:int, pending:int, fault:?string, last_offset:?int
 * }
 * @phpstan-type ExpectedProduct array{version:int,batch:int,state:string,expected:Product}
 */
interface CatalogueReadModel
{
    /**
     * Report whether each known background service has checked in recently.
     *
     * @return array<string, bool>
     */
    public function serviceStatus(): array;

    /**
     * Count deliveries for each batch in the history window, newest batch first.
     *
     * @return list<BatchSummary>
     */
    public function recentBatches(): array;

    /**
     * Yield the most recent submission per SKU, including pending and failed deliveries.
     * Iteration may trigger the database read.
     *
     * @return iterable<ExpectedProduct>
     */
    public function latestProducts(): iterable;
}
