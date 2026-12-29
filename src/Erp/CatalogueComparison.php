<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Compare all local deliveries against the same ERP response.
 *
 * @phpstan-import-type ExpectedProduct from CatalogueReadModel
 * @phpstan-import-type CatalogueItem from CatalogueView
 */
final readonly class CatalogueComparison
{
    /** @param array<array-key, CatalogueEntry>|null $products */
    public function __construct(private ?array $products)
    {
    }

    /** An empty catalogue is a successful response. Only null means the ERP is unavailable. */
    public function isOnline(): bool
    {
        return $this->products !== null;
    }

    /**
     * A missing SKU counts as a difference only after a complete ERP response.
     * During an outage the editor can still show the locally imported product.
     *
     * @param ExpectedProduct $row
     * @return CatalogueItem
     */
    public function compare(array $row): array
    {
        $expected = $row['expected'];
        $actual = $this->products[$expected->sku] ?? null;

        return [
            'version' => $row['version'],
            'batch' => $row['batch'],
            'state' => $row['state'],
            'expected' => $expected->toArray(),
            'actual' => $actual?->toArray(),
            'diff' => $this->isOnline() ? $expected->differencesFrom($actual?->product) : [],
        ];
    }
}
