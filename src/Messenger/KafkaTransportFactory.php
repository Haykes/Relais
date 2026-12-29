<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Kafka\ClientFactory;
use App\Kafka\Consumer;
use App\Kafka\Publisher;
use App\Kafka\Subscription;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Messenger\Transport\TransportFactoryInterface;

/**
 * Build the catalogue transport from its Messenger DSN. BeforeAck creates an independent bus and
 * group for each experiment.
 *
 * @implements TransportFactoryInterface<KafkaTransport>
 */
final readonly class KafkaTransportFactory implements TransportFactoryInterface
{
    private const PREFIX = 'relais-kafka://';

    public function __construct(private ClientFactory $clients = new ClientFactory())
    {
    }

    /**
     * Leave other Messenger transports to their own factories.
     *
     * @param array<string,mixed> $options
     */
    public function supports(string $dsn, array $options): bool
    {
        return str_starts_with($dsn, self::PREFIX);
    }

    /**
     * Wire both ends to the same topic. The catalogue defines its own JSON representation on the
     * wire.
     *
     * @param array<string,mixed> $options
     */
    public function createTransport(string $dsn, array $options, SerializerInterface $serializer): KafkaTransport
    {
        $group = $this->group($dsn, $options);
        $topic = substr($dsn, strlen(self::PREFIX));

        return new KafkaTransport(
            new Publisher($topic, $this->clients),
            new Consumer(new Subscription($topic, $group, $this->clients)),
        );
    }

    /**
     * Reject an incomplete DSN before opening a client. A fallback group could read a different
     * history.
     *
     * @param array<string,mixed> $options
     */
    private function group(string $dsn, array $options): string
    {
        $group = $options['group_id'] ?? null;
        if (!$this->supports($dsn, $options) || !is_string($group)) {
            throw new \InvalidArgumentException('Transport Kafka ou groupe de consommateurs invalide.');
        }

        return $group;
    }
}
