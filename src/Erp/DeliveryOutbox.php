<?php

declare(strict_types=1);

namespace App\Erp;

/** Reserve at most one delivery per publisher call. */
interface DeliveryOutbox
{
    /**
     * Return false when no delivery is ready. If sending throws, release the reservation so a
     * later call can retry with the same delivery ID.
     *
     * @param callable(ProductImported):void $send
     */
    public function publishOne(callable $send): bool;
}
