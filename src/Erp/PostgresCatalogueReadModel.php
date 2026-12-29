<?php

declare(strict_types=1);

namespace App\Erp;

use PDO;

/**
 * Read delivery history, expected products and service activity without calling the ERP.
 *
 * @phpstan-import-type BatchSummary from CatalogueReadModel
 */
final readonly class PostgresCatalogueReadModel implements CatalogueReadModel
{
    public function __construct(private QueryExecutor $db)
    {
    }

    /** Use the database clock for both the last heartbeat and the 18-second cutoff. */
    public function serviceStatus(): array
    {
        /** @var array<string, bool> $status */
        $status = $this->db->query(<<<'SQL'
            SELECT service, seen_at > now() - interval '18 seconds' AS online
            FROM heartbeats
            SQL)->fetchAll(PDO::FETCH_KEY_PAIR);

        return $status;
    }

    /**
     * Build history counters from complete batches, including deliveries still waiting for the
     * worker.
     */
    public function recentBatches(): array
    {
        // Limit whole batches before joining deliveries so the counters include every row.
        /** @var list<BatchSummary> $batches */
        $batches = $this->db->query(<<<'SQL'
            WITH recent_batches AS (
                SELECT id, filename, created_at
                FROM batches
                ORDER BY id DESC
                LIMIT 50
            )
            SELECT b.id, b.filename, b.created_at,
                   count(*) AS total,
                   count(*) FILTER (WHERE d.state = 'done') AS done,
                   count(*) FILTER (WHERE d.state = 'obsolete') AS obsolete,
                   count(*) FILTER (WHERE d.state = 'failed') AS failed,
                   count(*) FILTER (WHERE d.state IN ('queued', 'sent')) AS pending,
                   max(d.fault) AS fault,
                   max(d.kafka_offset) AS last_offset
            FROM recent_batches b
            JOIN deliveries d ON d.batch = b.id
            GROUP BY b.id, b.filename, b.created_at
            ORDER BY b.id DESC
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        return $batches;
    }

    /**
     * The query starts on first iteration. DISTINCT ON keeps the highest delivery ID per SKU.
     */
    public function latestProducts(): iterable
    {
        // Products remain visible even after their batch leaves the history window.
        $rows = $this->db->query(<<<'SQL'
            SELECT DISTINCT ON (sku) id, sku, product, batch, state
            FROM deliveries
            ORDER BY sku, id DESC
            SQL);

        /** @var array{id:int,sku:string,product:string,batch:int,state:string} $row */
        foreach ($rows as $row) {
            yield [
                'version' => $row['id'],
                'batch' => $row['batch'],
                'state' => $row['state'],
                'expected' => ProductFactory::fromJson($row['product'], $row['sku']),
            ];
        }
    }
}
