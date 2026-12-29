<?php

declare(strict_types=1);

namespace App\Tests\Messenger;

use App\Kafka\ConsumerFactory;
use App\Kafka\ProducerFactory;
use App\Kafka\Publisher;
use App\Kafka\Subscription;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\Producer;
use RdKafka\ProducerTopic;
use RdKafka\TopicPartition;

final class NativeClientsTest extends TestCase
{
    /** An idle poll and a successful one must share a single group subscription. */
    public function testTheCommitPointsToTheRecordAfterTheOneReceived(): void
    {
        $client = $this->createMock(KafkaConsumer::class);
        $client->expects(self::once())->method('subscribe')->with(['produits']);
        $timeout = new Message();
        $timeout->err = RD_KAFKA_RESP_ERR__TIMED_OUT;
        $client->expects(self::exactly(2))->method('consume')->willReturn($timeout, $this->message());
        $client->expects(self::once())->method('commit')->with(self::callback(
            static function (mixed $positions): bool {
                self::assertIsArray($positions);
                self::assertCount(1, $positions);
                $next = $positions[0];
                self::assertInstanceOf(TopicPartition::class, $next);
                self::assertSame('produits', $next->getTopic());
                self::assertSame(2, $next->getPartition());
                self::assertSame(8, $next->getOffset());

                return true;
            }
        ));
        $factory = $this->createMock(ConsumerFactory::class);
        $factory->expects(self::once())->method('consumer')->with('erp')->willReturn($client);
        $subscription = new Subscription('produits', 'erp', $factory);

        self::assertNull($subscription->poll());
        $record = $subscription->poll();
        self::assertNotNull($record);
        self::assertSame(['topic' => 'produits', 'partition' => 2, 'offset' => 7], $record->position());
        $subscription->commit($record);
    }

    #[TestWith(['inconnu', 2, 7])]
    #[TestWith(['produits', -1, 7])]
    #[TestWith(['produits', 2, -1])]
    public function testInvalidCoordinatesPreventDeliveryAndCommit(string $topic, int $partition, int $offset): void
    {
        $client = $this->createMock(KafkaConsumer::class);
        $client->expects(self::never())->method('commit');
        $client->expects(self::once())->method('consume')->willReturn($this->message($topic, $partition, $offset));
        $factory = $this->createStub(ConsumerFactory::class);
        $factory->method('consumer')->willReturn($client);

        $this->expectException(\UnexpectedValueException::class);
        (new Subscription('produits', 'erp', $factory))->poll();
    }

    /** The local queue can drain even if the broker reports a delivery failure. */
    public function testBrokerFailureCannotBeMistakenForAnEmptyProducerQueue(): void
    {
        $factory = $this->createMock(ProducerFactory::class);
        $factory->expects(self::once())->method('producer')->willReturnCallback(function (callable $onDelivery): Producer {
            $producer = $this->createMock(Producer::class);
            $topic = $this->createMock(ProducerTopic::class);
            $topic->expects(self::once())->method('produce')->with(0, 0, '{"id":7}', '001');
            $producer->expects(self::once())->method('newTopic')->with('produits')->willReturn($topic);
            $producer->expects(self::once())->method('flush')->willReturnCallback(static function () use ($producer, $onDelivery): int {
                $failed = new Message();
                $failed->err = RD_KAFKA_RESP_ERR__TIMED_OUT;
                $onDelivery($producer, $failed);

                return RD_KAFKA_RESP_ERR_NO_ERROR;
            });

            return $producer;
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Publication Kafka non confirmée.');
        (new Publisher('produits', $factory))->publish(['id' => 7], '001');
    }

    /** A missing callback must never inherit the previous delivery result. */
    public function testEachPublicationNeedsItsOwnConfirmation(): void
    {
        $factory = $this->createMock(ProducerFactory::class);
        $factory->expects(self::once())->method('producer')->willReturnCallback(function (callable $onDelivery): Producer {
            $producer = $this->createMock(Producer::class);
            $topic = $this->createMock(ProducerTopic::class);
            $topic->expects(self::exactly(2))->method('produce');
            $producer->expects(self::exactly(2))->method('newTopic')->willReturn($topic);

            // Only the first product gets a delivery report.
            $flushes = self::exactly(2);
            $producer->expects($flushes)->method('flush')->willReturnCallback(
                function () use ($flushes, $producer, $onDelivery): int {
                    if ($flushes->numberOfInvocations() === 1) {
                        $onDelivery($producer, $this->message());
                    }

                    return RD_KAFKA_RESP_ERR_NO_ERROR;
                }
            );

            return $producer;
        });

        $publisher = new Publisher('produits', $factory);
        $publisher->publish(['id' => 7], '001');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Aucun accusé de livraison.');
        $publisher->publish(['id' => 8], '002');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testOnlyTheNewProducerCanConfirmARetry(bool $retryConfirmed): void
    {
        $first = $this->createMock(Producer::class);
        $first->expects(self::once())->method('newTopic')->willReturn($this->createStub(ProducerTopic::class));
        $first->expects(self::once())->method('flush')->willReturn(RD_KAFKA_RESP_ERR__TIMED_OUT);

        $factory = $this->createMock(ProducerFactory::class);
        $clients = self::exactly(2);
        $factory->expects($clients)->method('producer')->willReturnCallback(
            function (callable $onDelivery) use ($clients, $first, $retryConfirmed): Producer {
                if ($clients->numberOfInvocations() === 1) {
                    return $first;
                }

                return $this->retryProducer($first, $onDelivery, $retryConfirmed);
            }
        );
        $publisher = new Publisher('produits', $factory);

        try {
            $publisher->publish(['id' => 7], '001');
            self::fail('Le délai dépassé devait interrompre la livraison.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Publication Kafka non confirmée.', $error->getMessage());
        }

        if (!$retryConfirmed) {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Aucun accusé de livraison.');
        }
        $publisher->publish(['id' => 7], '001');
    }

    private function retryProducer(Producer $first, callable $onDelivery, bool $confirmed): Producer
    {
        $retry = $this->createMock(Producer::class);
        $topic = $this->createMock(ProducerTopic::class);
        $topic->expects(self::once())->method('produce')->with(0, 0, '{"id":7}', '001');
        $retry->expects(self::once())->method('newTopic')->with('produits')->willReturn($topic);
        $retry->expects(self::once())->method('flush')->willReturnCallback(
            function () use ($first, $retry, $onDelivery, $confirmed): int {
                // A late success from the timed-out producer can arrive during the next flush.
                $onDelivery($first, $this->message());
                if ($confirmed) {
                    $onDelivery($retry, $this->message());
                }

                return RD_KAFKA_RESP_ERR_NO_ERROR;
            }
        );

        return $retry;
    }

    private function message(string $topic = 'produits', int $partition = 2, int $offset = 7): Message
    {
        $message = new Message();
        $message->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $message->topic_name = $topic;
        $message->partition = $partition;
        $message->offset = $offset;
        $message->key = '001';
        $message->payload = '{"id":7}';

        return $message;
    }
}
