<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Erp\DeliveryMismatch;
use App\Erp\DeliveryRegistry;
use App\Erp\Pipeline;
use App\Erp\Product;
use App\Erp\ProductImported;
use App\Erp\ProductWriter;
use App\Kafka\Consumer;
use App\Kafka\Record;
use App\Kafka\RecordPublisher;
use App\Kafka\RecordSubscription;
use App\MessageHandler\ProductImportedHandler;
use App\MessageHandler\RejectedRecordHandler;
use App\Messenger\CatalogueDecoder;
use App\Messenger\KafkaTransport;
use App\Messenger\Quarantine;
use App\Messenger\RejectedRecord;
use App\Messenger\RejectionReason;
use App\Tests\RecordFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuarantineTest extends TestCase
{
    /** @return iterable<string,array{?string,RejectionReason}> */
    public static function malformedValues(): iterable
    {
        yield 'null Kafka' => [null, RejectionReason::InvalidJson];
        yield 'empty bytes' => ['', RejectionReason::InvalidJson];
        yield 'binary' => ["\xFF\0", RejectionReason::InvalidJson];
        yield 'incomplete object' => ['{"id":7,', RejectionReason::InvalidJson];
        yield 'list' => ['[{"id":1}]', RejectionReason::InvalidJson];
        yield 'invalid id' => ['{"id":false,"product":{}}', RejectionReason::InvalidProduct];
        yield 'missing stock' => ['{"id":1,"product":{"sku":"A"}}', RejectionReason::InvalidProduct];
    }

    #[DataProvider('malformedValues')]
    public function testTheOriginalBytesAndOffsetSurviveDecoding(?string $value, RejectionReason $reason): void
    {
        $record = new Record($value, 'relais-products', 0, 0, 'A');
        $message = CatalogueDecoder::decode($record);

        self::assertInstanceOf(RejectedRecord::class, $message);
        self::assertSame($reason, $message->reason);
        self::assertSame($record, $message->record);
        self::assertSame($value, $message->record->value);
    }

    public function testNoAcknowledgementIfTheQuarantineCannotSaveTheMessage(): void
    {
        $record = new Record('{', 'relais-products', 0, 1, 'A');
        $subscription = $this->createMock(RecordSubscription::class);
        $subscription->expects(self::once())->method('poll')->willReturn($record);
        $subscription->expects(self::never())->method('commit');
        $transport = new KafkaTransport($this->createStub(RecordPublisher::class), new Consumer($subscription));
        $envelope = iterator_to_array($transport->get())[0];
        $message = $envelope->getMessage();
        self::assertInstanceOf(RejectedRecord::class, $message);
        $quarantine = $this->createMock(Quarantine::class);
        $failure = new \PDOException('Écriture impossible.');
        $quarantine->expects(self::once())->method('store')->with($message)->willThrowException($failure);

        try {
            (new RejectedRecordHandler($quarantine))($message);
            self::fail('Le worker doit recevoir la panne PostgreSQL.');
        } catch (\PDOException $error) {
            self::assertSame($failure, $error);
        }

        $this->expectException(\LogicException::class);
        iterator_to_array($transport->get());
    }

    public function testAMismatchingDeliveryIsQuarantinedWithoutWritingToTheErp(): void
    {
        $message = $this->productMessage();
        $record = RecordFixture::fromPayload($message->payload(), 'relais-products', 0, 42, 'A');
        $quarantine = $this->createMock(Quarantine::class);
        $quarantine->expects(self::once())->method('store')->with(
            new RejectedRecord($record, RejectionReason::RegistryMismatch)
        );

        $handler = $this->handlerWithReadFailure(new DeliveryMismatch(), $quarantine);
        $handler($message, $record);
    }

    public function testAStorageFailureIsNeverClassifiedAsAnInvalidProduct(): void
    {
        $quarantine = $this->createMock(Quarantine::class);
        $quarantine->expects(self::never())->method('store');
        $handler = $this->handlerWithReadFailure(new \PDOException(), $quarantine);
        $message = $this->productMessage();
        $record = RecordFixture::fromPayload($message->payload(), 'relais-products', 0, 42, 'A');

        $this->expectException(\PDOException::class);
        $handler($message, $record);
    }

    private function productMessage(): ProductImported
    {
        return new ProductImported(4, new Product('A', 'Lampe', 'Bureau', '12.30', 5));
    }

    private function handlerWithReadFailure(\Throwable $error, Quarantine $quarantine): ProductImportedHandler
    {
        $registry = $this->createMock(DeliveryRegistry::class);
        $registry->expects(self::once())->method('consume')->with(self::anything(), 42, self::isCallable())
            ->willThrowException($error);
        $erp = $this->createMock(ProductWriter::class);
        $erp->expects(self::never())->method('write');

        return new ProductImportedHandler(new Pipeline($registry, $erp), $quarantine);
    }
}
