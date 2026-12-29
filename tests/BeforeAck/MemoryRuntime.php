<?php

declare(strict_types=1);

namespace App\Tests\BeforeAck;

use App\BeforeAck\BuyLabel;
use App\BeforeAck\CarrierLedger;
use App\BeforeAck\DeliveryProof;
use App\BeforeAck\ExperimentRuntime;
use App\BeforeAck\LabelPurchase;
use App\BeforeAck\Variant;
use App\Tests\RecordFixture;

/** Simulate Kafka and worker PIDs while exercising the real handler and SQLite ledger. */
final class MemoryRuntime implements ExperimentRuntime
{
    /** @var list<string> */
    public array $steps = [];

    public bool $commitDuringInterruption = false;
    public bool $failOnClose = false;
    public bool $prematureSecondPurchase = false;
    public bool $failOnStart = false;
    public bool $reusePid = false;
    public ?string $foreignProofAt = null;

    private readonly CarrierLedger $ledger;
    private readonly BuyLabel $handler;
    private ?int $committed = null;
    private int $pid;

    public function __construct(Variant $variant)
    {
        $this->ledger = new CarrierLedger(':memory:');
        $this->handler = new BuyLabel($this->ledger, $variant);
    }

    public function startCarrier(): void
    {
        if ($this->failOnStart) {
            throw new \RuntimeException('Détail confidentiel du serveur local');
        }

        $this->steps[] = 'carrier';
    }

    public function publish(LabelPurchase $purchase): void
    {
        $this->steps[] = $purchase->parcel;
    }

    public function startWorker(bool $interruptBeforeAck): int
    {
        $this->steps[] = $interruptBeforeAck ? 'start' : 'restart';
        $this->pid = $interruptBeforeAck || $this->reusePid ? 12 : 13;

        return $this->pid;
    }

    public function await(string $step, LabelPurchase $purchase): DeliveryProof
    {
        $this->steps[] = $step;
        $offset = $this->committed ?? 0;
        $record = RecordFixture::fromPayload($purchase->payload(), 'test', 0, $offset, $purchase->parcel);
        ($this->handler)($record);
        if ($step !== 'blocked') {
            $this->committed = $offset + 1;
        }
        // A frame can be internally valid yet come from the wrong worker for this phase.
        $sender = $step === $this->foreignProofAt ? 99 : $this->pid;
        $line = json_encode([
            'pid' => $sender, 'partition' => 0, 'topic' => 'test',
            'offset' => $offset, 'key' => $purchase->parcel, 'payload' => $purchase->payload(),
        ], JSON_THROW_ON_ERROR);

        return DeliveryProof::decode($line, 'test', $sender, $purchase);
    }

    public function interrupt(): void
    {
        $this->steps[] = 'interrupt';
        if ($this->commitDuringInterruption) {
            $this->committed = 1;
        }
    }

    public function finishedNormally(): bool
    {
        return true;
    }

    public function committed(): ?int
    {
        $this->steps[] = 'position';

        return $this->committed;
    }

    /** @return array{calls:int,purchases:int} */
    public function totals(string $parcel): array
    {
        if ($this->prematureSecondPurchase && $parcel === 'P-43') {
            return ['calls' => 0, 'purchases' => 1];
        }

        return $this->ledger->totals($parcel);
    }

    public function close(): void
    {
        $this->steps[] = 'close';
        if ($this->failOnClose) {
            throw new \RuntimeException('Erreur de nettoyage');
        }
    }
}
