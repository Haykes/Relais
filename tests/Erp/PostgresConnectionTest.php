<?php

declare(strict_types=1);

namespace App\Tests\Erp;

use App\Erp\PostgresConnection;
use PDO;
use PHPUnit\Framework\TestCase;

final class PostgresConnectionTest extends TestCase
{
    public function testAFailedTransactionCanBeRetriedOnTheSameWorkerConnection(): void
    {
        // SQLite exercises PDO rollback and connection reuse. PostgreSQL locking needs a
        // separate integration test.
        $connection = new PostgresConnection(new PDO('sqlite::memory:'));
        $connection->query('CREATE TABLE deliveries (id INTEGER PRIMARY KEY, state TEXT NOT NULL)');
        $connection->query('INSERT INTO deliveries (id, state) VALUES (?, ?)', [42, 'queued']);
        $failure = new \RuntimeException('Publication interrompue.');

        try {
            $connection->transaction(static function () use ($connection, $failure): never {
                $connection->query('UPDATE deliveries SET state = ? WHERE id = ?', ['sent', 42]);
                throw $failure;
            });
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }

        $state = $connection->query('SELECT state FROM deliveries WHERE id = ?', [42])->fetchColumn();
        self::assertSame('queued', $state);

        $count = $connection->transaction(static function () use ($connection): int {
            return $connection->query('UPDATE deliveries SET state = ? WHERE id = ?', ['sent', 42])->rowCount();
        });
        self::assertSame(1, $count);
        self::assertSame('sent', $connection->query('SELECT state FROM deliveries WHERE id = ?', [42])->fetchColumn());
    }
}
