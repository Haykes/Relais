<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Kafka\Consumer;
use App\Kafka\Record;
use App\Kafka\RecordPublisher;
use App\Kafka\RecordSubscription;
use App\Messenger\KafkaTransport;
use App\Messenger\RejectedRecord;
use App\Messenger\RejectionReason;
use App\Tests\RecordFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;

final class ConsumerTest extends TestCase
{
    private function record(int $offset = 7): Record
    {
        return RecordFixture::fromPayload(['id' => 1], 'relais-products', 0, $offset, '001');
    }

    public function testAnIdlePollDoesNotBlockTheNextDelivery(): void
    {
        $record = $this->record();
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::exactly(3))->method('poll')->willReturn(null, $record, null);
        $subscription->expects(self::once())->method('commit')->with(self::identicalTo($record));

        $consumer = new Consumer($subscription);
        self::assertSame([], $consumer->get());
        self::assertSame($record, $consumer->get()[0]->getMessage());
        $consumer->ack(new Envelope($record));
        self::assertSame([], $consumer->get());
    }

    public function testAnOldAcknowledgementCannotAdvanceAnotherDelivery(): void
    {
        $first = $this->record();
        $next = $this->record(8);
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::exactly(2))->method('poll')->willReturn($first, $next);
        $subscription->expects(self::once())->method('commit')->with(self::identicalTo($first));

        $consumer = new Consumer($subscription);
        $previous = $consumer->get()[0];
        $consumer->ack($previous);
        self::assertSame($next, $consumer->get()[0]->getMessage());

        $this->expectException(\LogicException::class);
        $consumer->ack($previous);
    }

    public function testFailedCommitBlocksTheNextPoll(): void
    {
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::once())->method('poll')->willReturn($this->record());
        $subscription->expects(self::once())->method('commit')->willThrowException(new \RuntimeException('Kafka indisponible'));
        $consumer = new Consumer($subscription);

        try {
            $consumer->ack($consumer->get()[0]);
            self::fail('Le commit a échoué et le worker doit le savoir.');
        } catch (\RuntimeException $error) {
            self::assertSame('Kafka indisponible', $error->getMessage());
        }

        $this->expectException(\LogicException::class);
        $consumer->get();
    }

    public function testRejectKeepsTheFailedRecordPendingUntilTheWorkerStops(): void
    {
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::once())->method('poll')->willReturn($this->record());
        $subscription->expects(self::never())->method('commit');
        $consumer = new Consumer($subscription);

        $delivery = $consumer->get()[0];
        try {
            $consumer->reject($delivery);
        } catch (\RuntimeException $error) {
            self::assertSame('Traitement interrompu sans confirmation Kafka.', $error->getMessage());
        }

        $this->expectException(\LogicException::class);
        $consumer->get();
    }

    public function testACopyOfTheRecordCannotRejectTheActualDelivery(): void
    {
        $record = $this->record();
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::once())->method('poll')->willReturn($record);
        $subscription->expects(self::never())->method('commit');
        $consumer = new Consumer($subscription);
        $consumer->get();

        $this->expectException(\LogicException::class);
        $consumer->reject(new Envelope(clone $record));
    }

    public function testMalformedProductCannotBeSkippedByTheNextPoll(): void
    {
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::once())->method('poll')->willReturn($this->record());
        $subscription->expects(self::never())->method('commit');
        $transport = new KafkaTransport($this->createStub(RecordPublisher::class), new Consumer($subscription));

        $message = iterator_to_array($transport->get())[0]->getMessage();
        self::assertInstanceOf(RejectedRecord::class, $message);
        self::assertSame(RejectionReason::InvalidProduct, $message->reason);

        // The receiver must wait for the quarantine write before polling another offset.
        $this->expectException(\LogicException::class);
        iterator_to_array($transport->get());
    }
}
