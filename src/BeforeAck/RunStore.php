<?php

declare(strict_types=1);

namespace App\BeforeAck;

/**
 * Serialize web and CLI runs on the volume shared by Apache and the experiment supervisor.
 *
 * @phpstan-import-type RunStatus from RunStatusReader
 */
final readonly class RunStore implements RunScheduler, RunExecutor
{
    private const JSON_FORMAT = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT;

    private RunLock $lock;
    private PendingTicket $ticket;
    private ReportReader $reports;
    private RunStatusReader $statusReader;

    /**
     * Give the web process and supervisor a common directory for tickets, reports and the suite
     * lock.
     */
    public function __construct(private string $dir = __DIR__ . '/../../var/beforeack')
    {
        $this->lock = new RunLock($dir . '/.suite.lock');
        $this->ticket = new PendingTicket($dir . '/pending');
        $this->reports = new ReportReader($dir . '/report.json');
        $this->statusReader = new RunStatusReader($dir, $this->lock, $this->reports, $this->ticket);
    }

    /** Refresh supervisor liveness independently of the current experiment. */
    public function heartbeat(): void
    {
        touch($this->dir . '/heartbeat');
    }

    /**
     * Coalesce repeated clicks into one ticket. By the time we reread the status outside the lock,
     * the supervisor may already have moved the request from pending to active.
     *
     * @return RunStatus
     */
    public function schedule(): array
    {
        $this->lock->tryRun(function (): void {
            if ($this->pending() === null) {
                $this->write('pending', PendingTicket::runId());
            }
        });

        return $this->status();
    }

    /** Read the current request without claiming it or waiting for the suite lock. */
    public function pending(): ?string
    {
        return $this->ticket->read();
    }

    /** Only the matching supervisor can mark a pending request as interrupted. */
    public function cancelPending(string $ticket): void
    {
        $this->lock->tryRun(function () use ($ticket): void {
            if ($ticket === $this->pending()) {
                $this->renameFile('pending', 'active');
            }
        });
    }

    /**
     * Hold the lock from the ticket check through report publication. A stale supervisor may
     * wake up after a different request has already run, so compare the ticket again inside the
     * lock.
     */
    public function run(?string $ticket, callable $suite): ?array
    {
        return $this->lock->tryRun(function () use ($ticket, $suite): ?array {
            if ($ticket !== $this->pending()) {
                return null;
            }
            $id = $this->activate($ticket);
            // If the suite throws, retain the active marker and the last complete report.
            $report = $suite($id);
            $this->complete($id, $report);

            return $report;
        });
    }

    /** Create the active marker under the lock after checking the ticket against the current request. */
    private function activate(?string $ticket): string
    {
        $id = PendingTicket::runId($ticket);
        if ($ticket === null) {
            $this->write('active', $id);
        } else {
            $this->renameFile('pending', 'active');
        }

        return $id;
    }

    /**
     * Validate the report against this run before replacing the previous result.
     *
     * @param array<string,mixed> $report
     */
    private function complete(string $id, array $report): void
    {
        // Keep the lock until both publication and marker removal have finished.
        $this->reports->validate($report, $id);
        $this->write('report.json', json_encode($report, self::JSON_FORMAT));

        $this->clearMarkers();
    }

    private function clearMarkers(): void
    {
        // An unlocked active marker signals an interrupted run. Clear it only after publication.
        unlink($this->dir . '/active');
        if (is_file($this->dir . '/error')) {
            unlink($this->dir . '/error');
        }
    }

    /**
     * Read progress without waiting for the experiment to release the lock.
     *
     * @return RunStatus
     */
    public function status(): array
    {
        return $this->statusReader->read();
    }

    /** Rename a complete temporary file on the same volume so readers never see a partial write. */
    private function write(string $name, string $contents): void
    {
        $temp = '.' . $name . '.tmp';
        if (file_put_contents($this->dir . '/' . $temp, $contents) !== strlen($contents)) {
            throw new \RuntimeException('Écriture du laboratoire impossible.');
        }
        $this->renameFile($temp, $name);
    }

    private function renameFile(string $from, string $to): void
    {
        if (!rename($this->dir . '/' . $from, $this->dir . '/' . $to)) {
            throw new \RuntimeException('Renommage du fichier BeforeAck impossible.');
        }
    }
}
