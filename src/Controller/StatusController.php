<?php

declare(strict_types=1);

namespace App\Controller;

use App\Erp\ErpHealth;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Keep the web health check independent of ERP availability so the editor stays usable during an
 * outage.
 */
final readonly class StatusController
{
    /** Answer the Docker liveness probe without calling another service. */
    #[Route('/health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    /** Probe the ERP separately for the connection indicator in the editor. */
    #[Route('/status', methods: ['GET'])]
    public function status(ErpHealth $erp): JsonResponse
    {
        return new JsonResponse(['online' => $erp->isOnline()]);
    }
}
