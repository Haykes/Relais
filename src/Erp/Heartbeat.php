<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Signal activity from the worker or publisher. Implementations may coalesce frequent ticks.
 */
interface Heartbeat
{
    /**
     * Signal that a service is alive, including when its queue is empty.
     *
     * @param 'publisher'|'worker' $service
     */
    public function tick(string $service): void;
}
