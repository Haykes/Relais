<?php

declare(strict_types=1);

namespace App\Erp;

/** Read access to the ERP for preview validation and catalogue comparison. */
interface CatalogueReader
{
    /**
     * Return the complete catalogue indexed by SKU. Throw if the service fails or the result is
     * incomplete, since the caller interprets a missing key as an absent product.
     *
     * @return array<array-key, CatalogueEntry>
     */
    public function products(): array;
}
