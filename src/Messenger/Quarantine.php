<?php

declare(strict_types=1);

namespace App\Messenger;

/** Durable storage for catalogue records that cannot be applied. */
interface Quarantine
{
    /**
     * Return only when it is safe to commit the Kafka offset. Propagate storage errors to the
     * worker.
     */
    public function store(RejectedRecord $rejection): void;
}
