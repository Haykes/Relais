<?php

declare(strict_types=1);

namespace App\Erp;

use Symfony\Component\Validator\Constraints as Assert;

/**
 * Correct one imported version, optionally checking the previous stock to detect a concurrent
 * edit.
 */
final readonly class StockChange
{
    public function __construct(
        #[Assert\Regex(pattern: Product::SKU_PATTERN, message: 'Référence incorrecte.')]
        #[Assert\NotBlank(message: 'Référence requise.')]
        public string $sku,
        #[Assert\Range(min: 0, max: Product::MAX_STOCK, notInRangeMessage: 'Stock hors limites.')]
        public int $stock,
        #[Assert\Positive(message: 'Version incorrecte.')]
        public int $version,
        #[Assert\Range(min: 0, max: Product::MAX_STOCK, notInRangeMessage: 'Stock précédent hors limites.')]
        public ?int $previous = null,
    ) {
    }

    /**
     * Keep the previous stock explicit, including null for clients that only check the version.
     *
     * @return array{sku:string,stock:int,version:int,previous:?int}
     */
    public function toArray(): array
    {
        return [
            'sku' => $this->sku,
            'stock' => $this->stock,
            'version' => $this->version,
            'previous' => $this->previous,
        ];
    }
}
