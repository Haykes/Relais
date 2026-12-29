<?php

declare(strict_types=1);

namespace App\Erp;

use PDO;
use PDOStatement;

/** Shared PostgreSQL access for catalogue commands, the outbox and the read model. */
final readonly class PostgresConnection implements TransactionalConnection
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * Execute a prepared statement on the connection that owns the current transaction.
     *
     * @param list<int|string|null> $values
     */
    public function query(string $sql, array $values = []): PDOStatement
    {
        $statement = $this->db->prepare($sql);
        $statement->execute($values);

        return $statement;
    }

    /**
     * A new SKU has no row to lock. Use a transaction-scoped advisory lock so all editor
     * commands serialize even when they insert the first delivery.
     *
     * @template T
     * @param callable():T $action
     * @return T
     */
    public function withCatalogueLock(callable $action): mixed
    {
        return $this->transaction(function () use ($action): mixed {
            $this->db->exec("SET LOCAL lock_timeout = '10s'");
            $this->db->exec('SELECT pg_advisory_xact_lock(8765, 1)');

            return $action();
        });
    }

    /**
     * Return the callback result only after commit. Roll back any open transaction on failure so
     * a long-running worker can reuse the connection.
     *
     * @template T
     * @param callable():T $action
     * @return T
     */
    public function transaction(callable $action): mixed
    {
        $this->db->beginTransaction();

        try {
            $result = $action();
            $this->db->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
