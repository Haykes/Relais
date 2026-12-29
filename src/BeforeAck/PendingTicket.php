<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Only a missing ticket permits a manual run. A damaged ticket blocks both entry points. */
final readonly class PendingTicket
{
    private const string CURRENT = '/^[a-f0-9]{16}$/D';
    private const string LEGACY = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:Z|[+-]\d\d:\d\d)$/D';

    public function __construct(public string $path)
    {
    }

    /**
     * The marker can disappear when the supervisor renames it to active.
     * A file that still exists but cannot be read must block the next run.
     *
     * @throws \UnexpectedValueException if the ticket is unreadable or damaged
     * @phpstan-impure
     */
    public function read(): ?string
    {
        // Read one byte beyond the longest valid ticket to reject a truncated prefix.
        $ticket = @file_get_contents($this->path, length: 26);
        if ($ticket === false) {
            clearstatcache(true, $this->path);
            if (!file_exists($this->path)) {
                return null;
            }

            throw new \UnexpectedValueException('Lecture de la demande BeforeAck impossible.');
        }

        if (!preg_match(self::CURRENT, $ticket) && !preg_match(self::LEGACY, $ticket)) {
            throw new \UnexpectedValueException('Le ticket BeforeAck est endommagé.');
        }

        return $ticket;
    }

    /** Legacy timestamps can claim a request but contain characters Kafka forbids in topic names. */
    public static function runId(?string $ticket = null): string
    {
        return $ticket !== null && preg_match(self::CURRENT, $ticket) ? $ticket : bin2hex(random_bytes(8));
    }
}
