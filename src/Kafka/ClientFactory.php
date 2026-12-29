<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\Conf;
use RdKafka\KafkaConsumer;
use RdKafka\Message;
use RdKafka\Producer;

/** Share delivery settings between the catalogue worker and the BeforeAck experiment. */
final readonly class ClientFactory implements ConsumerFactory, ProducerFactory
{
    private string $brokers;

    public function __construct(?string $brokers = null)
    {
        $this->brokers = $brokers ?? (getenv('KAFKA_BROKERS') ?: 'kafka:9092');
    }

    /**
     * Check topic and group names at configuration time, even when the first broker connection
     * is deferred.
     */
    public function validateName(string $name): void
    {
        if (!preg_match('/^[a-z0-9-]{1,120}$/D', $name)) {
            throw new \InvalidArgumentException('Nom Kafka incorrect.');
        }
    }

    /**
     * Start each native client with a fresh configuration. Producer callbacks belong to one
     * client only.
     *
     * @param array<string,string> $settings
     */
    private function config(array $settings): Conf
    {
        $config = new Conf();
        $config->set('bootstrap.servers', $this->brokers);
        $config->set('socket.timeout.ms', '5000');
        $config->set('allow.auto.create.topics', 'true');
        foreach ($settings as $key => $value) {
            $config->set($key, $value);
        }

        return $config;
    }

    /** Creating the client is safe for an observer. Only subscribe() joins the consumer group. */
    public function consumer(string $group): KafkaConsumer
    {
        return new KafkaConsumer($this->config([
            'group.id' => $group,
            // Polling must never advance the group before the handler has saved its result.
            'enable.auto.commit' => 'false',
            'enable.auto.offset.store' => 'false',
            'auto.offset.reset' => 'earliest',
            'session.timeout.ms' => '6500',
            'heartbeat.interval.ms' => '1500',
            'max.poll.interval.ms' => '60000',
        ]));
    }

    /**
     * Report the outcome of each send to the publisher that owns this client.
     *
     * @param callable(Producer, Message):void $onDelivery
     */
    public function producer(callable $onDelivery): Producer
    {
        $config = $this->config([
            // Idempotence covers retries within this producer session. Across restarts the ERP
            // checks the delivery version.
            'enable.idempotence' => 'true',
            'message.timeout.ms' => '10000',
            'linger.ms' => '0',
        ]);
        $config->setDrMsgCb($onDelivery);

        return new Producer($config);
    }
}
