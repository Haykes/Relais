<?php

declare(strict_types=1);

namespace App\Erp;

/** Fingerprint the ordered products so a renamed file can still be recognised as a retry. */
final readonly class BatchPayload
{
    public string $json;
    public string $fingerprint;

    public function __construct(public ImportBatch $batch)
    {
        $products = array_map(static fn (Product $item): array => $item->toArray(), $batch->products);
        $this->json = json_encode($products, JSON_THROW_ON_ERROR);
        $this->fingerprint = hash('sha256', $this->json);
    }

    /** Reject reuse of a request key for a different selection. */
    public function assertSameContent(string $fingerprint): void
    {
        if ($this->fingerprint !== $fingerprint) {
            throw new \InvalidArgumentException('Cette clé désigne déjà un autre lot.');
        }
    }
}
