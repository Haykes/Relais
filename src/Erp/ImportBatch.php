<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * An ordered selection submitted under one request key. Each preview belongs to the product at
 * the same index.
 */
final readonly class ImportBatch
{
    /** @var non-empty-list<Product> */
    public array $products;

    /**
     * @param list<Product> $products
     * @param list<Preview>|null $basis
     */
    public function __construct(
        public string $key,
        public string $filename,
        array $products,
        public ?array $basis,
    ) {
        self::assertSize($products);
        $this->products = $products;
        $this->assertValidSelection();
        $this->assertUniqueReferences();
    }

    /**
     * Require a valid request key and matching indexes so every preview guards the intended SKU.
     */
    private function assertValidSelection(): void
    {
        if (!preg_match('/^[a-zA-Z0-9-]{12,68}$/D', $this->key)) {
            throw new \InvalidArgumentException('Clé du lot invalide.');
        }
        if ($this->basis !== null && array_keys($this->products) !== array_keys($this->basis)) {
            throw new \InvalidArgumentException('L’aperçu ne correspond pas aux lignes du lot.');
        }
    }

    /**
     * Enforce the selection limit before parsing any cells and again for batches constructed
     * directly in PHP.
     *
     * @param list<mixed> $rows
     * @phpstan-assert non-empty-list<mixed> $rows
     */
    public static function assertSize(array $rows): void
    {
        if (!$rows || count($rows) > 3_000) {
            throw new \InvalidArgumentException('Sélectionnez entre 1 et 3 000 produits.');
        }
    }

    /**
     * Normalization can turn two different inputs into the same SKU. Report both one-based row
     * numbers so the operator can locate the collision.
     */
    private function assertUniqueReferences(): void
    {
        $firstLine = [];
        foreach ($this->products as $index => $item) {
            $number = $index + 1;
            $previous = $firstLine[$item->sku] ?? null;
            if ($previous !== null) {
                throw new \InvalidArgumentException("Ligne $number — Référence en double avec la ligne $previous.");
            }
            $firstLine[$item->sku] = $number;
        }
    }

    /**
     * Keep the selection order when looking up deliveries and matching previews.
     *
     * @return non-empty-list<string>
     */
    public function skus(): array
    {
        return array_column($this->products, 'sku');
    }

    /**
     * Check the entire selection under the catalogue lock. A single conflict rejects the batch.
     * Local versions come from the registry, while manual stock changes are visible only in the
     * ERP.
     *
     * @param array<array-key, array{id:int,state:string}> $latest
     * @param array<array-key, CatalogueEntry> $actual
     */
    public function check(array $latest, array $actual): void
    {
        foreach ($this->skus() as $index => $sku) {
            $delivery = new LatestDelivery($sku, $latest[$sku] ?? null);
            $delivery->checkPreview($this->basis[$index] ?? null, $actual[$sku] ?? null);
        }
    }
}
