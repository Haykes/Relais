<?php

declare(strict_types=1);

namespace App\Kafka;

/** Read one partition record at a time and advance the group only on explicit commit. */
interface RecordSubscription
{
    /**
     * Return null when idle. Another call may already have a record waiting.
     *
     * @phpstan-impure
     */
    public function poll(): ?Record;

    /** Persist the next read position. A failure leaves the current delivery pending. */
    public function commit(Record $record): void;
}
