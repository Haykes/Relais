<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Read access for the supervisor to verify charges independently of the worker. */
interface CarrierAudit
{
    /**
     * Count accepted calls separately from the labels billed for this parcel.
     *
     * @return array{calls:int,purchases:int}
     */
    public function totals(string $parcel): array;
}
