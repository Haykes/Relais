<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Kafka\Consumer;
use App\Kafka\GroupPosition;
use App\Kafka\Publisher;
use App\Kafka\Subscription;
use App\Tests\RecordFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;

final class KafkaClientTest extends TestCase
{
    public function testTheProducerRejectsInvalidJsonBeforeConnecting(): void
    {
        $publisher = new Publisher('relais-products');

        $this->expectException(\JsonException::class);
        $publisher->publish(['sku' => "\xff"], '001');
    }

    public function testNoCommitWithoutASubscription(): void
    {
        $consumer = new Consumer(new Subscription('relais-products', 'relais-erp'));
        $record = RecordFixture::fromPayload(['id' => 1], 'relais-products', 0, 0, '001');

        $this->expectException(\LogicException::class);
        $consumer->ack(new Envelope($record));
    }

    public function testNoRejectionWithoutAPendingDelivery(): void
    {
        $consumer = new Consumer(new Subscription('relais-products', 'relais-erp'));
        $record = RecordFixture::fromPayload(['id' => 1], 'relais-products', 0, 5, '001');

        $this->expectException(\LogicException::class);
        $consumer->reject(new Envelope($record));
    }

    public function testAnInvalidGroupCannotBeObserved(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new GroupPosition('beforeack', 'groupe invalide');
    }
}
