<?php

declare(strict_types=1);

namespace App\Erp;

/** Local delivery states shared by the publisher, worker and editor. */
enum DeliveryState: string
{
    case Queued = 'queued';
    case Sent = 'sent';
    case Failed = 'failed';
    case Obsolete = 'obsolete';
    case Done = 'done';

    /** Queued and sent deliveries can still change the ERP, so they block another edit. */
    public static function inProgress(?string $state): bool
    {
        return $state === self::Queued->value || $state === self::Sent->value;
    }

    /**
     * The initial request counts toward the three attempts allowed before a manual retry.
     */
    public static function afterFailure(int $attempt): self
    {
        return $attempt < 3 ? self::Queued : self::Failed;
    }

    /**
     * Explain an unconfirmed ERP write in the batch history, including a scheduled retry.
     */
    public function fault(): ?string
    {
        return match ($this) {
            self::Queued, self::Failed => 'L’ERP n’a pas confirmé la mise à jour.',
            default => null,
        };
    }
}
