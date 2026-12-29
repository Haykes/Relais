<?php

declare(strict_types=1);

namespace App\Erp;

/** The publisher and worker lock individual deliveries without taking the catalogue lock. */
interface TransactionalConnection extends QueryExecutor
{
    /**
     * Run the callback on this connection, commit before returning its result and roll back on
     * failure.
     *
     * @template T
     * @param callable():T $action
     * @return T
     */
    public function transaction(callable $action): mixed;
}
