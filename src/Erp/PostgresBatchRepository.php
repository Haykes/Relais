<?php

declare(strict_types=1);

namespace App\Erp;

/** Serialize editor commands and commit each new batch with its outbox entries. */
final readonly class PostgresBatchRepository implements BatchRepository
{
    private BatchStorage $storage;

    public function __construct(private PostgresConnection $db)
    {
        // The transaction and both inserts must share the same database connection.
        $this->storage = new BatchStorage($db);
    }

    /**
     * Recognize a repeated submission or verify all rows before storing the batch and its
     * deliveries in one transaction.
     */
    public function submit(ImportBatch $batch, callable $verify): int
    {
        // Serialize before taking the catalogue lock to shorten the wait for other editors.
        $payload = new BatchPayload($batch);

        return $this->db->withCatalogueLock(function () use ($payload, $verify): int {
            // The original submission may already have changed the stock. Recognize a replay
            // before checking the preview against current values.
            $existingId = $this->storage->existingBatchId($payload);
            if ($existingId !== null) {
                return $existingId;
            }

            $verify($this->latestBySku($payload->batch->skus()));

            return $this->storage->insert($payload);
        });
    }

    /** Hold the catalogue lock across the version check and the stock correction. */
    public function onCurrentVersion(string $sku, int $version, callable $write): void
    {
        $this->db->withCatalogueLock(function () use ($sku, $version, $write): void {
            $this->latestDelivery($sku)->assertWritable($version);
            $write();
        });
    }

    /** Requeue only failed deliveries that still describe the latest import for their SKU. */
    public function retry(int $batch): array
    {
        return $this->db->withCatalogueLock(function () use ($batch): array {
            // Both updates target failed rows. Retire superseded deliveries first so an old
            // retry cannot restore stock from an earlier import.
            $obsolete = $this->markObsolete($batch);
            $queued = $this->requeueFailures($batch);

            return ['count' => $queued, 'obsolete' => $obsolete];
        });
    }

    private function latestDelivery(string $sku): LatestDelivery
    {
        $latest = $this->latestBySku([$sku]);

        return new LatestDelivery($sku, $latest[$sku] ?? null);
    }

    /**
     * A later submission supersedes an earlier failure even if its own delivery is still
     * pending.
     */
    private function markObsolete(int $batch): int
    {
        return $this->db->query(<<<'SQL'
            UPDATE deliveries AS failed
            SET state = 'obsolete', fault = NULL
            WHERE failed.batch = ? AND failed.state = 'failed'
              AND EXISTS (
                  SELECT 1 FROM deliveries AS newer
                  WHERE newer.sku = failed.sku AND newer.id > failed.id
              )
            SQL, [$batch])->rowCount();
    }

    /**
     * Reset the attempt budget for a manual retry. Reuse the delivery ID in case the ERP applied
     * the previous write but lost the response.
     */
    private function requeueFailures(int $batch): int
    {
        return $this->db->query(<<<'SQL'
            UPDATE deliveries
            SET state = 'queued', ready_at = now(), attempts = 0, published_at = NULL, fault = NULL
            WHERE batch = ? AND state = 'failed'
            SQL, [$batch])->rowCount();
    }

    /**
     * Select the highest delivery ID for each SKU even when it failed. Filtering by success
     * would hide newer submissions.
     *
     * @param list<string> $skus
     * @return array<array-key, array{id:int,state:string}>
     */
    private function latestBySku(array $skus): array
    {
        /** @var list<array{sku:string,id:int,state:string}> $rows */
        $rows = $this->db->query(<<<'SQL'
            SELECT DISTINCT ON (sku) sku, id, state
            FROM deliveries
            WHERE sku IN (SELECT jsonb_array_elements_text(CAST(? AS jsonb)))
            ORDER BY sku, id DESC
            SQL, [json_encode($skus, JSON_THROW_ON_ERROR)])->fetchAll();

        return array_column($rows, null, 'sku');
    }
}
