<?php

declare(strict_types=1);

namespace App\Erp;

/** Reserve and publish one delivery at a time under a PostgreSQL row lock. */
final readonly class PostgresDeliveryOutbox implements DeliveryOutbox
{
    public function __construct(private TransactionalConnection $db)
    {
    }

    /**
     * A broker acknowledgement can precede a failed database commit. A later publisher may send
     * the same delivery again.
     */
    public function publishOne(callable $send): bool
    {
        return $this->db->transaction(function () use ($send): bool {
            $delivery = $this->reserveNext();
            if ($delivery === false) {
                return false;
            }

            // If the broker fails to confirm, rollback releases the row without marking it sent.
            $product = ProductFactory::fromJson($delivery['product'], $delivery['sku']);
            $send(new ProductImported($delivery['id'], $product));
            $this->markSent($delivery['id']);

            return true;
        });
    }

    /**
     * SKIP LOCKED lets other publishers take different rows. Reclaim a sent delivery after 30
     * minutes without a worker outcome, keeping its ID so the ERP can recognize a replay.
     *
     * @return array{id:int,sku:string,product:string}|false
     */
    private function reserveNext(): array|false
    {
        /** @var array{id:int,sku:string,product:string}|false $delivery */
        $delivery = $this->db->query(<<<'SQL'
            SELECT id, sku, product
            FROM deliveries
            WHERE (state = 'queued' AND ready_at <= now())
               OR (state = 'sent' AND published_at < now() - interval '30 minutes')
            ORDER BY id
            LIMIT 1
            FOR UPDATE SKIP LOCKED
            SQL)->fetch();

        return $delivery;
    }

    private function markSent(int $id): void
    {
        $this->db->query(<<<'SQL'
            UPDATE deliveries SET state = 'sent', published_at = statement_timestamp() WHERE id = ?
            SQL, [$id]);
    }
}
