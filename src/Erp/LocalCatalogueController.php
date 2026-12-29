<?php

declare(strict_types=1);

namespace App\Erp;

use App\Http\ValidatedInput;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** HTTP endpoint for the standalone demo ERP. */
final readonly class LocalCatalogueController
{
    public function __construct(private LocalCatalogue $store)
    {
    }

    /**
     * The simulator runs outside the Relais kernel. Map invalid requests to HTTP 422 here and
     * let storage failures propagate so the worker can retry.
     */
    public function __invoke(Request $request): JsonResponse
    {
        try {
            return new JsonResponse($this->dispatch($request));
        } catch (JsonException) {
            return new JsonResponse(['error' => 'Données invalides.'], 422);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        }
    }

    /** @return array<mixed> */
    private function dispatch(Request $request): array
    {
        return match ($request->getMethod() . ' ' . $request->getPathInfo()) {
            'GET /health' => ['ok' => true],
            'GET /products' => $this->store->all(),
            'POST /products' => $this->write($request->toArray()),
            'POST /stock' => $this->changeStock($request->toArray()),
            default => throw new InvalidArgumentException('Route inconnue.'),
        };
    }

    /**
     * Apply the worker's versioned product and return the explicit outcome expected by the ERP
     * client.
     *
     * @param array<mixed> $data
     * @return array{result:string}
     */
    private function write(array $data): array
    {
        if (!is_array($data['product'] ?? null) || !is_int($data['version'] ?? null)) {
            throw new InvalidArgumentException('Produit ou version incorrects.');
        }
        $product = ProductFactory::fromArray($data['product']);

        return ['result' => $this->store->apply($product, $data['version'])->value];
    }

    /**
     * Use the editor's validation rules even though this process runs without the Symfony
     * container.
     *
     * @param array<mixed> $data
     * @return array{ok:true}
     */
    private function changeStock(array $data): array
    {
        $change = ValidatedInput::standalone()->stockChangeFromPayload($data);
        $this->store->changeStock($change);

        return ['ok' => true];
    }
}
