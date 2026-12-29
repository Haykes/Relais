<?php

declare(strict_types=1);

namespace App\Erp;

/** Serialize catalogue changes, including imports for SKUs that have no row to lock yet. */
interface BatchRepository
{
    /**
     * Return the original batch ID on a replay. For a new request, pass the latest delivery per
     * SKU to the validator under the catalogue lock before inserting any rows.
     *
     * @param callable(array<array-key, array{id:int, state:string}>):void $verify
     */
    public function submit(ImportBatch $batch, callable $verify): int;

    /**
     * Run the stock update only if the requested version is still the latest completed delivery
     * and no newer delivery exists.
     *
     * @param callable():void $write
     */
    public function onCurrentVersion(string $sku, int $version, callable $write): void;

    /**
     * Requeue eligible failures and count superseded deliveries separately.
     *
     * @return array{count:int, obsolete:int}
     */
    public function retry(int $batch): array;
}
