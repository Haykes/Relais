<?php

declare(strict_types=1);

namespace App\BeforeAck;

use App\Kafka\Record;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/** Observe the experiment worker between handling and acknowledgement on its own Messenger bus. */
final class WorkerProbe implements EventSubscriberInterface
{
    private ?Record $handled = null;

    /** @param resource $output */
    public function __construct(private readonly bool $interruptBeforeAck, private $output)
    {
    }

    /**
     * Observe the handler result before acknowledgement and the next worker tick after it.
     *
     * @return array<class-string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageFailedEvent::class => 'fail',
            WorkerMessageHandledEvent::class => 'beforeAck',
            WorkerRunningEvent::class => 'afterAck',
        ];
    }

    /** Propagate the handler failure so the supervisor cannot mistake it for a successful delivery. */
    public function fail(WorkerMessageFailedEvent $event): never
    {
        throw $event->getThrowable();
    }

    /**
     * The handler has received the HTTP response. Messenger calls the receiver's ack()
     * only after this listener returns, giving the supervisor a precise place to interrupt it.
     */
    public function beforeAck(WorkerMessageHandledEvent $event): void
    {
        $record = $this->record($event);
        if ($this->interruptBeforeAck) {
            $this->block($record);
        }
        $this->handled = $record;
    }

    private function record(WorkerMessageHandledEvent $event): Record
    {
        $record = $event->getEnvelope()->getMessage();
        if (!$record instanceof Record) {
            throw new \UnexpectedValueException('Message inattendu dans le worker de test.');
        }

        return $record;
    }

    /** Wait for the supervisor to verify the ledger and kill this process. A timeout must fail the run. */
    private function block(Record $record): never
    {
        $this->send('blocked', $record);
        sleep(45);
        throw new \RuntimeException('Interruption du worker non reçue.');
    }

    /**
     * The receiver commits synchronously before the worker resumes.
     * Report each handled record once, then stop after the control parcel.
     */
    public function afterAck(WorkerRunningEvent $event): void
    {
        if ($event->isWorkerIdle() || $this->handled === null) {
            return;
        }

        // Clear the pending record before sending so a later event cannot signal it twice.
        $record = $this->handled;
        $this->handled = null;
        if ($record->key === 'P-43') {
            $this->send('second', $record);
            $event->getWorker()->stop();

            return;
        }

        $this->send('replay', $record);
    }

    private function send(string $step, Record $record): void
    {
        fwrite($this->output, DeliveryProof::frame($step, $record));
        // Flush immediately because the first process will never exit normally.
        fflush($this->output);
    }
}
