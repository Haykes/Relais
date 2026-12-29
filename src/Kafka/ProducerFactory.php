<?php

declare(strict_types=1);

namespace App\Kafka;

use RdKafka\Message;
use RdKafka\Producer;

/** Bind delivery reports to the publisher when creating the native producer. */
interface ProducerFactory
{
    /** Validate the destination topic even if no record is ready for publication. */
    public function validateName(string $name): void;

    /**
     * Deliver the result of each send to the callback registered for this producer.
     *
     * @param callable(Producer, Message):void $onDelivery
     */
    public function producer(callable $onDelivery): Producer;
}
