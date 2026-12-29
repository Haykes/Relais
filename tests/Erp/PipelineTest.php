<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\DeliveryOutbox;
use App\Erp\DeliveryPublisher;
use App\Erp\DeliveryRegistry;
use App\Erp\DeliveryState;
use App\Erp\Pipeline;
use App\Erp\Product;
use App\Erp\ProductImported;
use App\Erp\ProductWriter;
use App\Erp\WriteResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class PipelineTest extends TestCase
{
    private function message(): ProductImported
    {
        return new ProductImported(21, new Product('001', 'Lampe', 'Bureau', '12.30', 0));
    }

    public function testTheOutboxDispatchesTheActualDomainMessage(): void
    {
        $message = $this->message();
        $outbox = $this->createMock(DeliveryOutbox::class);
        $outbox->expects(self::once())->method('publishOne')->willReturnCallback(static function (callable $send) use ($message): bool {
            $send($message);

            return true;
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->with(self::identicalTo($message))->willReturn(new Envelope($message));
        self::assertTrue((new DeliveryPublisher($outbox, $bus))->publishOne());
    }

    public function testAnEmptyOutboxDoesNotSendAnyMessage(): void
    {
        $outbox = $this->createStub(DeliveryOutbox::class);
        $outbox->method('publishOne')->willReturn(false);
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');

        self::assertFalse((new DeliveryPublisher($outbox, $bus))->publishOne());
    }

    public function testARejectedPublicationPropagatesToTheTransaction(): void
    {
        $message = $this->message();
        $outbox = $this->createStub(DeliveryOutbox::class);
        $outbox->method('publishOne')->willReturnCallback(static function (callable $send) use ($message): bool {
            $send($message);

            return true;
        });
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willThrowException(new \RuntimeException('Kafka indisponible'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Kafka indisponible');
        (new DeliveryPublisher($outbox, $bus))->publishOne();
    }

    /** @return iterable<string, array{int,?WriteResult,DeliveryState}> */
    public static function outcomes(): iterable
    {
        yield 'applied' => [1, WriteResult::Applied, DeliveryState::Done];
        yield 'replayed' => [2, WriteResult::Duplicate, DeliveryState::Done];
        yield 'superseded' => [1, WriteResult::Obsolete, DeliveryState::Obsolete];
        yield 'retry planned' => [2, null, DeliveryState::Queued];
        yield 'retry limit' => [3, null, DeliveryState::Failed];
    }

    #[DataProvider('outcomes')]
    public function testAResultIsRecordedForTheExactDelivery(int $attempt, ?WriteResult $result, DeliveryState $expected): void
    {
        $message = $this->message();
        $registry = $this->createMock(DeliveryRegistry::class);
        $registry->expects(self::once())->method('consume')->with($message, 17, self::isCallable())
            ->willReturnCallback(static function (ProductImported $event, int $offset, callable $apply) use ($attempt, $expected): void {
                self::assertSame($expected, $apply($attempt));
            });
        $gateway = $this->createMock(ProductWriter::class);
        $write = $gateway->expects(self::once())->method('write')->with($message->deliveryId, $message->product);
        if ($result !== null) {
            $write->willReturn($result);
        } else {
            $write->willThrowException(new \UnexpectedValueException('ERP indisponible.'));
        }
        (new Pipeline($registry, $gateway))->consume($message, 17);
    }
}
