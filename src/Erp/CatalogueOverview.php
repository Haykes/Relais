<?php

declare(strict_types=1);

namespace App\Erp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/** Compare the local delivery snapshot with the ERP values available at refresh time. */
final readonly class CatalogueOverview implements CatalogueView
{
    public function __construct(private CatalogueReadModel $catalogue, private CatalogueReader $erp)
    {
    }

    /**
     * Read local versions before contacting the ERP. A concurrent import can then invalidate the
     * preview at submission, even when both versions have the same stock.
     */
    public function build(): array
    {
        // The PostgreSQL query runs on iteration. Discard page indexes so repeated keys cannot
        // overwrite earlier rows.
        $snapshot = iterator_to_array($this->catalogue->latestProducts(), false);
        $comparison = new CatalogueComparison($this->erpProducts());

        return [
            'batches' => $this->catalogue->recentBatches(),
            'items' => array_map($comparison->compare(...), $snapshot),
            'online' => $comparison->isOnline(),
            'services' => $this->catalogue->serviceStatus(),
        ];
    }

    /**
     * Return null if the catalogue cannot be trusted. An empty list means the ERP confirmed that
     * no products exist.
     *
     * @return array<array-key, CatalogueEntry>|null
     */
    private function erpProducts(): ?array
    {
        try {
            return $this->erp->products();
        } catch (ExceptionInterface|\UnexpectedValueException) {
            return null;
        }
    }
}
