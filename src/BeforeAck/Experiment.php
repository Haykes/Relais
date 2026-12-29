<?php

declare(strict_types=1);

namespace App\BeforeAck;

/**
 * Follow one purchase through a worker crash and replay, then send a second parcel on the same
 * order.
 *
 * @phpstan-import-type CaseReport from CaseProgress
 */
final readonly class Experiment
{
    private ExperimentRuntime $runtime;
    private ParcelPair $parcels;
    private CaseProgress $progress;

    /**
     * Derive a fresh topic and group from this run and variant. The test runtime can supply
     * the same observations in memory without starting any external processes.
     */
    public function __construct(
        string $runId,
        public Variant $variant,
        ?ExperimentRuntime $runtime = null,
    ) {
        $identity = $variant->identity($runId);
        $this->runtime = $runtime ?? new ExperimentProcesses($identity['topic'], $identity['group'], $variant);
        $this->parcels = new ParcelPair();
        $this->progress = new CaseProgress($variant, $runId);
    }

    /** Advance one phase. The suite decides whether this variant can proceed to the next one. */
    public function run(Phase $phase): void
    {
        match ($phase) {
            Phase::Start => $this->start(),
            Phase::Interrupt => $this->interrupt(),
            Phase::Finish => $this->finish(),
        };
    }

    /** Publish the first request before launching the worker that will pause before acknowledgement. */
    private function start(): void
    {
        $this->runtime->startCarrier();
        $this->runtime->publish($this->parcels->first);
        $this->progress->event('publish', 'Une demande publiée pour P-42.');
        $this->progress->firstPid = $this->runtime->startWorker(interruptBeforeAck: true);
    }

    /**
     * The first worker pauses inside a Messenger listener after the HTTP response.
     * Kill it while the group still has no committed offset, then start its replacement.
     */
    private function interrupt(): void
    {
        $this->verifyPurchase();
        // Check both sides of the interruption to catch a late commit.
        $this->verifyUncommitted();
        $this->runtime->interrupt();
        $this->verifyUncommitted();
        $this->progress->crashConfirmed = true;
        $this->progress->event('crash', 'Worker interrompu avant acquittement, position du groupe inchangée.');
        $this->progress->restartPid = $this->runtime->startWorker(interruptBeforeAck: false);
    }

    /** Confirm both a replay of P-42 and a distinct purchase on the same order. */
    private function finish(): void
    {
        $this->verifyReplay();
        $this->verifySecondParcel();

        $this->progress->conclude();
    }

    /** Use the carrier ledger to corroborate the worker signal before killing the process. */
    private function verifyPurchase(): void
    {
        $this->progress->offset = $this->awaitProof('blocked', $this->parcels->first)->offset;
        $this->readLedger();
        $this->progress->assertPurchase();
        $this->progress->event('purchase', 'Achat confirmé par le transporteur avant la coupure.');
    }

    /**
     * Both variants must call the carrier twice for P-42.
     * The verdict depends on how many labels those calls bought.
     */
    private function verifyReplay(): void
    {
        $proof = $this->awaitProof('replay', $this->parcels->first);
        $this->progress->replayedOffset = $proof->offset;
        $this->progress->committedOffset = $this->runtime->committed();
        $this->readLedger();
        $this->progress->assertReplay($proof);
        $this->progress->event('replay', sprintf('Même message relu à l’offset %d par le remplaçant.', $proof->offset));
    }

    /** A key scoped to the entire order would also suppress the legitimate purchase for P-43. */
    private function verifySecondParcel(): void
    {
        // Publish only after replay so P-43 cannot have been in flight during the crash.
        $this->runtime->publish($this->parcels->second);
        $second = $this->awaitProof('second', $this->parcels->second);
        // The second signal follows a synchronous commit, so the broker position is already observable.
        $this->progress->finalOffset = $this->runtime->committed();
        $this->readLedger();
        $this->progress->assertSecondParcel($second);
        $this->verifyShutdown();
        $this->progress->event('second', 'P-43 traité séparément sur la même commande.');
    }

    /** The last stdout frame can precede a failure. Require a clean exit from Messenger as well. */
    private function verifyShutdown(): void
    {
        if (!$this->runtime->finishedNormally()) {
            throw new UnconfirmedStep('Fin du traitement de P-43 non confirmée.');
        }
    }

    /**
     * Check that the process reporting this step was launched for the corresponding phase.
     *
     * @param 'blocked'|'replay'|'second' $step
     */
    private function awaitProof(string $step, LabelPurchase $purchase): DeliveryProof
    {
        $proof = $this->runtime->await($step, $purchase);
        $this->progress->verifyWorker($step, $proof->pid);

        return $proof;
    }

    /** Keep the counts for diagnosis even if the next assertion fails. */
    private function readLedger(): void
    {
        $this->progress->totals = $this->parcels->totals($this->runtime);
    }

    /** Each variant has a fresh group, so even a committed offset of zero would be unexpected. */
    private function verifyUncommitted(): void
    {
        if ($this->runtime->committed() !== null) {
            throw new UnconfirmedStep('Panne non reproduite. La position a déjà été confirmée.');
        }
    }

    /** Retain the measurements already gathered when a phase cannot be confirmed. */
    public function fail(string $message): void
    {
        $this->progress->fail($message);
    }

    /**
     * Expose the observations and the verdict even after a failed run.
     *
     * @return CaseReport
     */
    public function report(): array
    {
        return $this->progress->report();
    }

    /** Release the processes for this variant without disturbing the other experiment. */
    public function close(): void
    {
        $this->runtime->close();
    }
}
