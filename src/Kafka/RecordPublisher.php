<?php

declare(strict_types=1);

namespace App\Kafka;

/** A successful return lets the caller mark the delivery as sent. */
interface RecordPublisher
{
    /**
     * Wait for the broker to confirm this payload and key.
     *
     * @param array<string, mixed> $payload
     * @throws \RuntimeException when the broker has not confirmed the send
     */
    public function publish(array $payload, string $key): void;
}
