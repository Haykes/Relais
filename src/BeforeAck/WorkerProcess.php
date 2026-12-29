<?php

declare(strict_types=1);

namespace App\BeforeAck;

use Symfony\Component\Process\Process;

/** Own one child process and verify each reported delivery against the PID we launched. */
final readonly class WorkerProcess implements ExperimentWorker
{
    private Process $process;
    public int $pid;

    public function __construct(
        private CarrierServer $carrier,
        private string $topic,
        string $group,
        Variant $variant,
        bool $interruptBeforeAck,
    ) {
        $command = [
            PHP_BINARY,
            __DIR__ . '/bin/worker.php',
            $topic,
            $group,
            $variant->value,
            $interruptBeforeAck ? 'first' : 'restart',
            (string) $carrier->port(),
        ];
        $this->process = new Process($command, $carrier->directory, $carrier->credentials(), timeout: 55);
        $this->process->start();
        $this->pid = $this->process->getPid() ?? throw new \RuntimeException('Démarrage du worker impossible.');
    }

    /** Locate the requested step on stdout, then validate the purchase and process that produced it. */
    public function await(string $step, LabelPurchase $purchase): DeliveryProof
    {
        return DeliveryProof::decode(
            $this->waitForFrame($step) ?? $this->missingProof($step, $purchase),
            $this->topic,
            $this->pid,
            $purchase,
        );
    }

    /** Match a complete line only. Stop polling if the worker or its carrier disappears. */
    private function waitForFrame(string $step): ?string
    {
        return ProcessOutput::waitFor(
            '/^' . preg_quote(DeliveryProof::FRAME_PREFIX . $step, '/') . ' (.+)\n/m',
            $this->process->getOutput(...),
            fn (): bool => $this->process->isRunning() && $this->carrier->isRunning(),
            // Allow time for Kafka to reassign the partition after the crash.
            timeoutSeconds: 27,
        );
    }

    /** Keep the tail of stderr in the local log and expose only the missing step to the caller. */
    private function missingProof(string $step, LabelPurchase $purchase): never
    {
        fwrite(STDERR, substr($this->process->getErrorOutput(), -2000));
        throw new \RuntimeException(sprintf('Aucune preuve reçue pour %s à l’étape %s.', $purchase->parcel, $step));
    }

    /**
     * Force a crash at the pause point and verify that the process really died from the
     * requested signal.
     */
    public function interrupt(): void
    {
        // A graceful stop would let Messenger acknowledge the message before exiting.
        $this->process->signal(SIGKILL);
        $this->process->wait();
        if (!$this->process->hasBeenSignaled() || $this->process->getTermSignal() !== SIGKILL) {
            throw new \RuntimeException('Coupure avant acquittement non prouvée.');
        }
    }

    /** Wait for the replacement worker to exit after the final parcel. */
    public function finishedNormally(): bool
    {
        return $this->process->wait() === 0;
    }

    /** Stop a child that may still be running after an inconclusive step. */
    public function close(): void
    {
        $this->process->stop(0.25);
    }
}
