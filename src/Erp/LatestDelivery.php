<?php

declare(strict_types=1);

namespace App\Erp;

/** Represent the last local submission for one SKU. A new SKU has no delivery row yet. */
final readonly class LatestDelivery
{
    /** @param array{id:int,state:string}|null $row */
    public function __construct(private string $sku, private ?array $row)
    {
    }

    /**
     * Block imports and stock edits while the publisher or worker may still apply this delivery.
     */
    private function availableVersion(): ?int
    {
        if (DeliveryState::inProgress($this->row['state'] ?? null)) {
            throw CatalogueConflict::pending($this->sku);
        }

        return $this->row['id'] ?? null;
    }

    /**
     * Check availability even on direct submissions. When a preview was supplied, reject changes
     * to either side of the comparison.
     */
    public function checkPreview(?Preview $preview, ?CatalogueEntry $actual): void
    {
        // Even without a preview, a second import must wait for the first to finish.
        $version = $this->availableVersion();
        $preview?->assertCurrent($this->sku, $version, $actual);
    }

    /**
     * Allow corrections only against the latest delivery, and only after the ERP has confirmed
     * it.
     */
    public function assertWritable(int $version): void
    {
        if ($this->availableVersion() !== $version || ($this->row['state'] ?? null) !== DeliveryState::Done->value) {
            throw CatalogueConflict::stale($this->sku);
        }
    }
}
