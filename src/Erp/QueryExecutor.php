<?php

declare(strict_types=1);

namespace App\Erp;

use PDOStatement;

/** Run individual statements on the application's existing database connection. */
interface QueryExecutor
{
    /**
     * Bind the values in placeholder order and return the executed statement for fetching or
     * counting affected rows.
     *
     * @param list<int|string|null> $values
     */
    public function query(string $sql, array $values = []): PDOStatement;
}
