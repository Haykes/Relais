<?php

declare(strict_types=1);

namespace App\Erp;

use InvalidArgumentException;

/**
 * The local and ERP versions seen by the editor. Zero means sold out and null means the SKU
 * was absent.
 */
final readonly class Preview
{
    private function __construct(
        public ?int $version,
        public ?int $stock,
        public ?int $erpVersion,
    ) {
        if ($this->stock !== null && ($this->stock < 0 || $this->stock > Product::MAX_STOCK)) {
            throw new InvalidArgumentException('Stock de l’aperçu incorrect.');
        }
    }

    /**
     * Read stock first so clients that include an ERP version must provide a consistent pair.
     *
     * @param array<mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $fields = new PreviewFields($row);
        $stock = $fields->stock();

        return new self($fields->version(), $stock, $fields->erpVersion($stock));
    }

    /**
     * Reject the submission if the local delivery or the observed ERP values changed since
     * preview.
     */
    public function assertCurrent(string $sku, ?int $version, ?CatalogueEntry $actual): void
    {
        // A manual edit can change stock alone. Conversely, retrying a failed delivery can
        // change the category while preserving the stock.
        if ($this->version !== $version
            || $this->stock !== $actual?->product->stock
            || ($this->erpVersion !== null && $this->erpVersion !== $actual?->version)) {
            throw CatalogueConflict::stale($sku);
        }
    }
}
