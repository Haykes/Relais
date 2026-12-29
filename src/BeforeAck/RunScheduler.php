<?php

declare(strict_types=1);

namespace App\BeforeAck;

/**
 * Let the web app request an experiment and follow it without starting a worker itself.
 *
 * @phpstan-import-type RunStatus from RunStatusReader
 */
interface RunScheduler
{
    /**
     * Request a run and return the latest status, reusing any pending request.
     *
     * @return RunStatus
     */
    public function schedule(): array;

    /**
     * Read the latest published report without waiting for a running experiment.
     *
     * @return RunStatus
     */
    public function status(): array;
}
