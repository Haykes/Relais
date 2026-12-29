<?php

declare(strict_types=1);

namespace App\Erp;

/** Check availability without catalogue read access or permission to write. */
interface ErpHealth
{
    /** Probe the ERP independently of the web server and without downloading the product list. */
    public function isOnline(): bool;
}
