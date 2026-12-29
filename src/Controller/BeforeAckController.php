<?php

declare(strict_types=1);

namespace App\Controller;

use App\BeforeAck\RunScheduler;
use App\Http\JsonBody;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Expose the experiment as an asynchronous job. The supervisor owns the worker processes. */
final readonly class BeforeAckController
{
    public function __construct(private RunScheduler $store)
    {
    }

    /** Poll the current state without scheduling another run. */
    #[Route('/beforeack', methods: ['GET'])]
    public function status(): JsonResponse
    {
        return new JsonResponse($this->store->status());
    }

    /** Require a JSON object even though the experiment has no user-supplied parameters. */
    #[Route('/beforeack', methods: ['POST'])]
    public function schedule(Request $request): JsonResponse
    {
        JsonBody::fromRequest($request);

        return new JsonResponse($this->store->schedule());
    }
}
