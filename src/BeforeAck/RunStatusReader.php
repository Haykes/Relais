<?php

declare(strict_types=1);

namespace App\BeforeAck;

/**
 * Read progress from the shared volume without blocking the web request on a running suite.
 *
 * @phpstan-type RunStatus array{busy:bool,since:?string,online:bool,error:?string,report:array<array-key,mixed>|null}
 */
final readonly class RunStatusReader
{
    private const HEARTBEAT_TTL_SECONDS = 10;

    public function __construct(
        private string $dir,
        private RunLock $lock,
        private ReportReader $reports,
        private PendingTicket $ticket,
    ) {
    }

    /**
     * Discard cached file metadata before checking markers that another process can rename.
     *
     * @return RunStatus
     */
    public function read(): array
    {
        clearstatcache();

        try {
            $request = $this->currentRequest();
        } catch (\UnexpectedValueException $error) {
            // Keep the last complete report visible but disable scheduling until the ticket is repaired.
            return [
                ...$this->status(null),
                'online' => false,
                'error' => $error->getMessage(),
            ];
        }

        return $this->status($request);
    }

    /** @return RunStatus */
    private function status(?string $request): array
    {
        return [
            'busy' => $request !== null,
            'since' => $this->requestedAt($request),
            'online' => $this->isOnline(),
            ...$this->lastResult($request),
        ];
    }

    /**
     * Keep the previous report visible while a new suite is running.
     *
     * @return array{error:?string,report:array<array-key,mixed>|null}
     */
    private function lastResult(?string $request): array
    {
        try {
            return [
                'error' => $request === null ? $this->interruptionError() : null,
                'report' => $this->reports->read(),
            ];
        } catch (\JsonException|\UnexpectedValueException) {
            return ['error' => 'Le dernier rapport est illisible. Relancez le test.', 'report' => null];
        }
    }

    /** The supervisor may have renamed the ticket since the marker was selected. */
    private function requestedAt(?string $marker): ?string
    {
        $since = $marker === null ? false : @filemtime($marker);

        return $since === false ? null : gmdate(DATE_ATOM, $since);
    }

    /** Treat a stale heartbeat as offline even when a pending ticket is still present. */
    private function isOnline(): bool
    {
        $heartbeat = @filemtime($this->dir . '/heartbeat');

        return $heartbeat !== false && time() - $heartbeat < self::HEARTBEAT_TTL_SECONDS;
    }

    /** Identify the file whose modification time dates the current request. */
    private function currentRequest(): ?string
    {
        // After a crash the kernel releases the lock, but the active marker remains.
        return match (true) {
            $this->ticket->read() !== null => $this->ticket->path,
            $this->hasActiveMarker() && $this->lock->isHeld() => $this->dir . '/active',
            default => null,
        };
    }

    private function hasActiveMarker(): bool
    {
        return is_file($this->dir . '/active');
    }

    private function interruptionError(): ?string
    {
        // Earlier supervisors wrote a separate error file.
        if ($this->hasActiveMarker() || is_file($this->dir . '/error')) {
            return 'Essai interrompu. Consultez le journal du service beforeack.';
        }

        return null;
    }
}
