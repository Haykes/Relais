<?php

declare(strict_types=1);

namespace App\Messenger;

use App\Erp\QueryExecutor;
use App\Kafka\Record;

/**
 * Keep rejected bytes by topic, partition and offset. A replay may refresh a row only if its
 * bytes match.
 *
 * @phpstan-import-type RejectionSummary from QuarantineHistory
 */
final readonly class PostgresQuarantine implements Quarantine, QuarantineHistory
{
    public function __construct(private QueryExecutor $db)
    {
    }

    /**
     * List up to twenty distinct broker positions by last observation. A replay refreshes the
     * existing row.
     */
    public function recent(): array
    {
        // Select only metadata so even a large, malformed record stays out of console memory.
        /** @var list<RejectionSummary> $rows */
        $rows = $this->db->query(<<<'SQL'
            SELECT topic, partition_id, kafka_offset, reason,
                   to_char(last_seen_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS last_seen_at
            FROM kafka_quarantine
            ORDER BY kafka_quarantine.last_seen_at DESC, topic, partition_id, kafka_offset DESC
            LIMIT 20
            SQL)->fetchAll();

        return $rows;
    }

    /**
     * Refresh the timestamp on an exact replay. A conflict with different bytes leaves the row
     * untouched, so the worker must stop before committing.
     */
    public function store(RejectedRecord $rejection): void
    {
        $saved = $this->db->query(<<<'SQL'
            INSERT INTO kafka_quarantine AS saved (topic, partition_id, kafka_offset, record_key, payload, reason)
            VALUES (?, ?, ?, decode(?, 'base64'), decode(?, 'base64'), ?)
            ON CONFLICT (topic, partition_id, kafka_offset) DO UPDATE
                SET last_seen_at = statement_timestamp()
                WHERE saved.record_key IS NOT DISTINCT FROM excluded.record_key
                  AND saved.payload IS NOT DISTINCT FROM excluded.payload
            SQL, $this->parameters($rejection->record, $rejection->reason));

        if ($saved->rowCount() !== 1) {
            throw new \RuntimeException('Cette position Kafka correspond déjà à un autre message en quarantaine.');
        }

        $this->logStored($rejection);
    }

    /**
     * Keep the original key and payload intact when PostgreSQL decodes the parameters into
     * bytea.
     *
     * @return list<int|string|null>
     */
    private function parameters(Record $record, RejectionReason $reason): array
    {
        // Base64 carries NUL bytes and non-UTF-8 data through PDO. Preserve SQL NULL separately
        // from an empty byte string.
        return [
            $record->topic,
            $record->partition,
            $record->offset,
            $record->key === null ? null : base64_encode($record->key),
            $record->value === null ? null : base64_encode($record->value),
            $reason->value,
        ];
    }

    /**
     * Log the position and reason after the write succeeds. Keys and product data stay in
     * storage.
     */
    private function logStored(RejectedRecord $rejection): void
    {
        error_log(json_encode([
            'event' => 'catalogue.quarantined',
            ...$rejection->record->position(),
            'reason' => $rejection->reason->value,
        ], JSON_THROW_ON_ERROR));
    }
}
