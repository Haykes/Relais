<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * A normalized catalogue product. The price before tax is a decimal string with exactly two
 * fractional digits.
 */
final readonly class Product
{
    public const string SKU_PATTERN = '/^[A-Z0-9][A-Z0-9._\/-]{0,63}$/D';
    public const int MAX_STOCK = 99_999_999;

    public function __construct(
        public string $sku,
        public string $name,
        public string $category,
        public string $price,
        public int $stock,
    ) {
        $this->validateLabels();
        $this->validateAmounts();
    }

    /**
     * Keep stock and price within the ranges shared by the grid, database and Kafka payload.
     */
    private function validateAmounts(): void
    {
        if (!preg_match('/^(0|[1-9][0-9]{0,7})\.[0-9]{2}$/D', $this->price)) {
            throw new \InvalidArgumentException('Le prix HT doit être compris entre 0 et 99 999 999,99 €.');
        }
        if ($this->stock < 0 || $this->stock > self::MAX_STOCK) {
            throw new \InvalidArgumentException('Stock invalide.');
        }
    }

    /** Validate the SKU separately from the free-form Unicode labels. */
    private function validateLabels(): void
    {
        if (!preg_match(self::SKU_PATTERN, $this->sku)) {
            throw new \InvalidArgumentException('Référence invalide.');
        }
        // Count characters including internal spaces. Only the category may be empty.
        if (!preg_match('/^[^\x00-\x1f]{1,160}$/uD', $this->name)
            || !preg_match('/^[^\x00-\x1f]{0,80}$/uD', $this->category)) {
            throw new \InvalidArgumentException('Vérifier le libellé et la catégorie.');
        }
    }

    /**
     * List the product fields that differ, ignoring delivery metadata. Pass null only when the
     * ERP confirms the product is absent, in which case every field differs.
     *
     * @return list<string>
     */
    public function differencesFrom(?self $actual): array
    {
        // Each field has a stable scalar type on both sides, including the decimal price.
        return array_keys(array_diff_assoc($this->toArray(), $actual?->toArray() ?? []));
    }

    /**
     * Export the product fields shared by the batch, Kafka message and ERP.
     *
     * @return array{sku:string, name:string, category:string, price:string, stock:int}
     */
    public function toArray(): array
    {
        // Field order affects the fingerprints of previously submitted batches.
        return [
            'sku' => $this->sku,
            'name' => $this->name,
            'category' => $this->category,
            'price' => $this->price,
            'stock' => $this->stock,
        ];
    }
}
