<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * The editor can inspect the ERP catalogue and correct stock against the observed version.
 */
interface CatalogueGateway extends CatalogueReader
{
    /** Reject the edit if the version or the supplied previous stock has changed. */
    public function changeStock(StockChange $change): void;
}
