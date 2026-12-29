<?php

declare(strict_types=1);

namespace App\BeforeAck;

/**
 * Accumulate observations for one variant. Keep partial evidence available if a worker fails.
 *
 * @phpstan-type CaseReport array{
 *     id:string, label:string, status:string, detail:string, topic:string, group:string, partition:int,
 *     offset:?int, replayedOffset:?int, committedOffset:?int, finalOffset:?int,
 *     crashConfirmed:bool, firstPid:?int, restartPid:?int,
 *     calls:int, purchases:int, secondCalls:int, secondPurchases:int,
 *     events:list<array{step:string,label:string}>
 * }
 */
final class CaseProgress
{
    private Verdict $verdict = Verdict::Inconclusive;
    private string $detail = 'Scénario incomplet.';

    public ?int $firstPid = null;
    public ?int $restartPid = null;
    public bool $crashConfirmed = false;
    public ?int $offset = null;
    public ?int $replayedOffset = null;
    public ?int $committedOffset = null;
    public ?int $finalOffset = null;

    /** @var array{calls:int,purchases:int,secondCalls:int,secondPurchases:int} */
    public array $totals = ['calls' => 0, 'purchases' => 0, 'secondCalls' => 0, 'secondPurchases' => 0];

    /** @var list<array{step:string,label:string}> */
    private array $events = [];

    public function __construct(private readonly Variant $variant, private readonly string $runId)
    {
    }

    /** Before the crash, only P-42 should have one recorded call and one charge. */
    public function assertPurchase(): void
    {
        if ($this->totals['purchases'] !== 1 || !$this->onlyFirstParcelCalled(1)) {
            throw new UnconfirmedStep('Premier achat non confirmé par le transporteur.');
        }
    }

    /** Confirm redelivery independently of whether the carrier billed the retry. */
    public function assertReplay(DeliveryProof $proof): void
    {
        if (!$this->sameMessageReplayed($proof) || !$this->onlyFirstParcelCalled(2)) {
            throw new UnconfirmedStep('Relecture et progression du groupe non prouvées.');
        }
    }

    /** P-43 must start at the exact position committed after the replay. */
    public function assertSecondParcel(DeliveryProof $proof): void
    {
        if ($proof->offset !== $this->committedOffset) {
            throw new UnconfirmedStep('Position inattendue pour le second colis.');
        }
    }

    /** A different worker must consume the original offset and commit the next one. */
    private function sameMessageReplayed(DeliveryProof $proof): bool
    {
        return $this->firstPid !== $proof->pid
            && $this->offset === $proof->offset
            && $this->committedOffset === $proof->offset + 1;
    }

    /** Any activity for P-43 before the supervisor publishes it would invalidate the control purchase. */
    private function onlyFirstParcelCalled(int $calls): bool
    {
        return $this->totals['calls'] === $calls
            && $this->totals['secondCalls'] === 0
            && $this->totals['secondPurchases'] === 0;
    }

    /** Only the original process may signal the pause. All subsequent signals belong to the replacement. */
    public function verifyWorker(string $step, int $pid): void
    {
        if ($pid !== ($step === 'blocked' ? $this->firstPid : $this->restartPid)) {
            throw new UnconfirmedStep('Le processus observé ne correspond pas au worker attendu.');
        }
    }

    /** Append an observation in execution order so the timeline reflects the actual run. */
    public function event(string $step, string $label): void
    {
        $this->events[] = ['step' => $step, 'label' => $label];
    }

    /** Retain the timeline and explain which step prevented a verdict. */
    public function fail(string $message): void
    {
        $this->verdict = Verdict::Inconclusive;
        $this->detail = $message;
        $this->event('error', $message);
    }

    /** Compute the verdict from recorded evidence once both parcels have been checked. */
    public function conclude(): void
    {
        // Use the same decision rule here and when reading a saved report.
        $this->verdict = Verdict::evaluate($this->report());
        $this->detail = $this->verdict->detail();
    }

    /**
     * Snapshot the observations even if a failure left some offsets unknown.
     *
     * @return CaseReport
     */
    public function report(): array
    {
        return [
            ...$this->variant->identity($this->runId),
            'status' => $this->verdict->value,
            'detail' => $this->detail,
            'offset' => $this->offset,
            'replayedOffset' => $this->replayedOffset,
            'committedOffset' => $this->committedOffset,
            'finalOffset' => $this->finalOffset,
            'crashConfirmed' => $this->crashConfirmed,
            'firstPid' => $this->firstPid,
            'restartPid' => $this->restartPid,
            ...$this->totals,
            'events' => $this->events,
        ];
    }
}
