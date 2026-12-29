<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Kafka\Record;

/** Pass a rejected record to the local quarantine handler without sending it back to Kafka. */
final readonly class RejectedRecord
{
    public function __construct(public Record $record, public RejectionReason $reason)
    {
    }
}
