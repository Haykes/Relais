<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Messenger\Quarantine;
use App\Messenger\RejectedRecord;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/** Persist a malformed record before Messenger can acknowledge its offset. */
#[AsMessageHandler(fromTransport: 'catalogue')]
final readonly class RejectedRecordHandler
{
    public function __construct(private Quarantine $quarantine)
    {
    }

    /** Keep storage failures visible to the receiver so the record can be replayed. */
    public function __invoke(RejectedRecord $rejection): void
    {
        $this->quarantine->store($rejection);
    }
}
