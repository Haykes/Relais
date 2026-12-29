<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Compare each SKU's latest import with the current ERP product.
 *
 * @phpstan-import-type BatchSummary from CatalogueReadModel
 * @phpstan-type CatalogueItem array{
 *     version:int, batch:int, state:string, expected:array<string,int|string>,
 *     actual:array<string,int|string>|null, diff:list<string>
 * }
 */
interface CatalogueView
{
    /**
     * When offline, items still contain their expected values. In that case an empty diff
     * conveys no information about agreement with the ERP.
     *
     * @return array{batches:list<BatchSummary>,items:list<CatalogueItem>,online:bool,services:array<string,bool>}
     */
    public function build(): array;
}
