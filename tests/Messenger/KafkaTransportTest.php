<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Erp\Product;
use App\Erp\ProductImported;
use App\Kafka\RecordPublisher;
use App\Messenger\KafkaRecordStamp;
use App\Messenger\KafkaTransport;
use App\Messenger\KafkaTransportFactory;
use App\Messenger\RejectedRecord;
use App\Messenger\RejectionReason;
use App\Tests\RecordFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class KafkaTransportTest extends TestCase
{
    private function message(): ProductImported
    {
        return new ProductImported(21, new Product('001', 'Lampe', 'Bureau', '12.30', 0));
    }

    public function testTheTransportFactorySelectsOnlyTheLocalProtocol(): void
    {
        $factory = new KafkaTransportFactory();
        self::assertFalse($factory->supports('sync://', []));
        self::assertTrue($factory->supports('relais-kafka://relais-products', []));
        $this->expectException(\InvalidArgumentException::class);
        $factory->createTransport('relais-kafka://relais-products', [], $this->createStub(SerializerInterface::class));
    }

    /** @return iterable<string, array{string,string}> */
    public static function invalidNames(): iterable
    {
        yield 'topic vide' => ['', 'relais-erp'];
        yield 'topic avec chemin' => ['articles/archive', 'relais-erp'];
        yield 'groupe vide' => ['articles', ''];
        yield 'groupe trop long' => ['articles', str_repeat('a', 121)];
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesFailBeforeConnecting(string $topic, string $group): void
    {
        $factory = new KafkaTransportFactory();

        $this->expectException(\InvalidArgumentException::class);
        $factory->createTransport(
            'relais-kafka://' . $topic,
            ['group_id' => $group],
            $this->createStub(SerializerInterface::class),
        );
    }

    public function testPublisherKeepsExistingKafkaContract(): void
    {
        $message = $this->message();
        $publisher = $this->createMock(RecordPublisher::class);
        $publisher->expects(self::once())->method('publish')->with($message->payload(), '001');
        $transport = new KafkaTransport($publisher, $this->createStub(ReceiverInterface::class));
        $envelope = new Envelope($message);
        self::assertSame($envelope, $transport->send($envelope));
    }

    /** @return iterable<string, array{'ack'|'reject'}> */
    public static function dispositions(): iterable
    {
        yield 'normal' => ['ack'];
        yield 'interruption' => ['reject'];
    }

    /** @param 'ack'|'reject' $disposition */
    #[DataProvider('dispositions')]
    public function testConsumerKeepsOffsetAndOriginalRecord(string $disposition): void
    {
        $message = $this->message();
        $record = RecordFixture::fromPayload($message->payload(), 'relais-products', 0, 37, '001');
        $consumer = $this->createMock(ReceiverInterface::class);
        $consumer->method('get')->willReturn([new Envelope($record)]);
        $consumer->expects(self::once())->method($disposition)->with(self::callback(
            static fn (Envelope $e): bool => $e->getMessage() === $record
        ));
        $consumer->expects(self::never())->method($disposition === 'ack' ? 'reject' : 'ack');
        $transport = new KafkaTransport($this->createStub(RecordPublisher::class), $consumer);
        $envelopes = iterator_to_array($transport->get());
        self::assertCount(1, $envelopes);
        $envelope = $envelopes[0];
        self::assertEquals($message, $envelope->getMessage());
        self::assertSame($record, $envelope->last(KafkaRecordStamp::class)?->record);
        self::assertSame([$record], $envelope->last(HandlerArgumentsStamp::class)?->getAdditionalArguments());
        $transport->{$disposition}($envelope);
    }

    public function testNoCommitWithoutKafkaCoordinates(): void
    {
        $consumer = $this->createMock(ReceiverInterface::class);
        $consumer->expects(self::never())->method('ack');
        $this->expectException(\LogicException::class);
        (new KafkaTransport($this->createStub(RecordPublisher::class), $consumer))->ack(new Envelope($this->message()));
    }

    public function testWrongKafkaKeyIsRoutedToQuarantineWithoutEarlyCommit(): void
    {
        $consumer = $this->createMock(ReceiverInterface::class);
        $consumer->method('get')->willReturn([new Envelope(RecordFixture::fromPayload($this->message()->payload(), 'products', 0, 37, '002'))]);
        $consumer->expects(self::never())->method('ack');
        $transport = new KafkaTransport($this->createStub(RecordPublisher::class), $consumer);
        $envelope = iterator_to_array($transport->get())[0];
        $rejection = $envelope->getMessage();
        self::assertInstanceOf(RejectedRecord::class, $rejection);
        self::assertSame(RejectionReason::InvalidProduct, $rejection->reason);
        self::assertSame($rejection->record, $envelope->last(KafkaRecordStamp::class)?->record);
        self::assertNull($envelope->last(HandlerArgumentsStamp::class));
    }
}
