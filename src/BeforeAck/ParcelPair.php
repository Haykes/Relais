<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Two parcels share one order. The second catches a key that deduplicates the entire order. */
final readonly class ParcelPair
{
    public LabelPurchase $first;
    public LabelPurchase $second;

    public function __construct()
    {
        $this->first = new LabelPurchase('C-180', 'P-42', 'initial');
        $this->second = new LabelPurchase('C-180', 'P-43', 'initial');
    }

    /**
     * Read each parcel separately so an extra label on one cannot hide a missing label on the other.
     *
     * @return array{calls:int,purchases:int,secondCalls:int,secondPurchases:int}
     */
    public function totals(CarrierAudit $carrier): array
    {
        $first = $carrier->totals($this->first->parcel);
        $second = $carrier->totals($this->second->parcel);

        return $first + ['secondCalls' => $second['calls'], 'secondPurchases' => $second['purchases']];
    }
}
