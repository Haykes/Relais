<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** The web controller, supervisor and console command share one non-blocking file lock. */
final readonly class RunLock
{
    public function __construct(private string $path)
    {
    }

    /** Probe the kernel lock. Unlike a marker file, it cannot outlive its owner. */
    public function isHeld(): bool
    {
        return $this->tryRun(static fn (): bool => true) === null;
    }

    /**
     * Run the callback under the exclusive lock or return null immediately if another process holds it.
     *
     * @template T
     * @param callable():T $action
     * @return T|null
     */
    public function tryRun(callable $action): mixed
    {
        $lock = $this->open();
        try {
            clearstatcache();

            return flock($lock, LOCK_EX | LOCK_NB) ? $action() : null;
        } finally {
            fclose($lock);
        }
    }

    /**
     * The e flag prevents child processes from inheriting the lock across exec.
     *
     * @return resource
     */
    private function open()
    {
        return fopen($this->path, 'ce') ?: throw new \RuntimeException('Le répertoire du laboratoire est indisponible.');
    }
}
