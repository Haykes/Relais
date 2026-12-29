<?php

declare(strict_types=1);

namespace App\Erp;

/** Coordinate the worker's ERP call and local record of its outcome. */
interface DeliveryRegistry
{
    /**
     * Validate replays without repeating a completed write. For a sent delivery, pass the
     * one-based attempt number to the callback and persist its result with the Kafka offset
     * before returning.
     *
     * @param callable(int):DeliveryState $apply
     */
    public function consume(ProductImported $message, int $offset, callable $apply): void;
}
