<?php

declare(strict_types=1);

namespace App\Erp;

/** Persist a service's last known activity for the catalogue status view. */
interface HeartbeatStore
{
    /**
     * Update the last time the catalogue saw this service.
     *
     * @param 'publisher'|'worker' $service
     */
    public function heartbeat(string $service): void;
}
