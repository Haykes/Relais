<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * Store batches in PostgreSQL. The caller must hold the catalogue lock from the request key
 * lookup through insertion.
 */
final readonly class BatchStorage
{
    public function __construct(private QueryExecutor $db)
    {
    }

    /**
     * Insert the batch and all its deliveries in one statement. WITH ORDINALITY keeps delivery
     * IDs in grid order.
     */
    public function insert(BatchPayload $payload): int
    {
        // If a single product violates a constraint, PostgreSQL rolls back the batch as well.
        $id = $this->db->query(<<<'SQL'
            WITH created AS (
                INSERT INTO batches (request_key, fingerprint, filename)
                VALUES (?, ?, ?)
                RETURNING id
            ), queued AS (
                INSERT INTO deliveries (batch, sku, product)
                SELECT created.id, item->>'sku', item
                FROM created
                CROSS JOIN jsonb_array_elements(CAST(? AS jsonb)) WITH ORDINALITY AS items(item, line)
                ORDER BY line
            )
            SELECT id FROM created
            SQL, [$payload->batch->key, $payload->fingerprint, $payload->batch->filename, $payload->json])->fetchColumn();

        if (!is_int($id) || $id < 1) {
            throw new \RuntimeException('Identifiant du lot introuvable.');
        }

        return $id;
    }

    /**
     * Return null for a new key. A client retrying after a lost HTTP response gets its original
     * batch ID only if the contents still match.
     */
    public function existingBatchId(BatchPayload $payload): ?int
    {
        /** @var array{id:int,fingerprint:string}|false $existing */
        $existing = $this->db->query('SELECT id, fingerprint FROM batches WHERE request_key = ?', [$payload->batch->key])->fetch();
        if ($existing === false) {
            return null;
        }
        $payload->assertSameContent($existing['fingerprint']);

        return $existing['id'];
    }
}
