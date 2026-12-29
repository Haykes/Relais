<?php

declare(strict_types=1);

namespace App\Erp;

/** Lock only the delivery being processed while the worker calls the ERP. */
final readonly class PostgresDeliveryRegistry implements DeliveryRegistry
{
    public function __construct(private TransactionalConnection $db)
    {
    }

    /**
     * Record the attempt, outcome and Kafka offset together. A replay without an open attempt
     * skips the ERP call and preserves the original outcome.
     */
    public function consume(ProductImported $message, int $offset, callable $apply): void
    {
        $this->db->transaction(function () use ($message, $offset, $apply): void {
            // Kafka may deliver before the publisher commits. Wait for its row lock and verify
            // the payload even on a completed delivery.
            $delivery = $this->lockedRow($message->deliveryId);
            $message->assertMatches(ProductFactory::fromJson($delivery['product'], $delivery['sku']));
            $attempt = $delivery['attempt'];
            if ($attempt === null) {
                return;
            }

            $this->recordOutcome($message->deliveryId, $apply($attempt), $attempt, $offset);
        });
    }

    /**
     * Keep every state visible so a replay remains distinguishable from an unknown ID. Only a
     * sent delivery opens a new attempt.
     *
     * @return array{sku:string,product:string,attempt:?int}
     */
    private function lockedRow(int $id): array
    {
        /** @var array{sku:string,product:string,attempt:?int}|false $delivery */
        $delivery = $this->db->query(<<<'SQL'
            SELECT sku, product, CASE WHEN state = 'sent' THEN attempts + 1 END AS attempt
            FROM deliveries
            WHERE id = ?
            FOR UPDATE
            SQL, [$id])->fetch();

        if ($delivery === false) {
            throw new DeliveryMismatch('Livraison absente du registre.');
        }

        return $delivery;
    }

    /**
     * PostgreSQL fixes now() at transaction start. Use the update timestamp to leave five full
     * seconds before the next attempt, even after a slow ERP call.
     */
    private function recordOutcome(int $id, DeliveryState $state, int $attempt, int $offset): void
    {
        $this->db->query(<<<'SQL'
            UPDATE deliveries
            SET state = ?, attempts = ?, ready_at = statement_timestamp() + interval '5 seconds',
                fault = ?, kafka_offset = ?, processed_at = statement_timestamp()
            WHERE id = ?
            SQL, [$state->value, $attempt, $state->fault(), $offset, $id]);
    }
}
