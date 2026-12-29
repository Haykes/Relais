<?php

declare(strict_types=1);

namespace App\Erp;

/**
 * A pending delivery requires a wait. A stale preview requires a fresh comparison. Both return
 * HTTP 409.
 */
final class CatalogueConflict extends \RuntimeException
{
    /** Ask the editor to wait until the current delivery has a known outcome. */
    public static function pending(string $sku): self
    {
        return new self("Un envoi est déjà en cours pour la référence $sku. Attendez la fin du traitement.");
    }

    /** Require a fresh preview before the editor can confirm an update to this SKU. */
    public static function stale(string $sku): self
    {
        return new self("La référence $sku a changé. Actualisez le catalogue et vérifiez les nouvelles valeurs.");
    }
}
