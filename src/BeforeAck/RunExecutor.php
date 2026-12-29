<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Let the console claim a ticket and publish the result while holding the experiment lock. */
interface RunExecutor
{
    /**
     * Claim a matching ticket, or run manually when no web request is pending.
     * Return null if the lock is busy or the ticket changed before the command acquired it.
     *
     * @template T of array<string,mixed>
     * @param callable(string):T $suite
     * @return T|null
     */
    public function run(?string $ticket, callable $suite): ?array;
}
