<?php

declare(strict_types=1);

namespace App\Erp;

/** Only the worker sends complete products. Retries reuse the original delivery version. */
interface ProductWriter
{
    /**
     * Return the confirmed outcome. Throw on an ambiguous response so the worker can retry
     * safely.
     */
    public function write(int $version, Product $product): WriteResult;
}
