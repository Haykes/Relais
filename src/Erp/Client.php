<?php

declare(strict_types=1);

namespace App\Erp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Translate ERP responses into domain outcomes and reject ambiguous acknowledgements. */
final readonly class Client implements CatalogueGateway, ErpHealth, ProductWriter
{
    public function __construct(private HttpClientInterface $client)
    {
    }

    /**
     * Send the same delivery version on each attempt. An unknown result is retryable because the
     * ERP may already have applied the write.
     */
    public function write(int $version, Product $product): WriteResult
    {
        $response = $this->post('products', ['product' => $product->toArray(), 'version' => $version]);
        $this->requireOk($response);

        return WriteResult::fromResponse($response->toArray());
    }

    /**
     * Check the status before decoding the body. A partial response may contain valid rows.
     */
    public function products(): array
    {
        $response = $this->client->request('GET', 'products');
        $this->requireOk($response);

        return (new CatalogueResponse($response->getContent()))->bySku();
    }

    /**
     * Probe reachability only. Catalogue reads validate the individual products separately.
     */
    public function isOnline(): bool
    {
        try {
            return $this->confirmed($this->client->request('GET', 'health'));
        } catch (ExceptionInterface|\UnexpectedValueException) {
            return false;
        }
    }

    /** Send the proposed quantity with the version and previous stock seen by the operator. */
    public function changeStock(StockChange $change): void
    {
        $this->confirmStock($this->post('stock', $change->toArray()));
    }

    private function confirmStock(ResponseInterface $response): void
    {
        // A manual edit can change stock without advancing the delivery version. Ask the
        // operator to refresh before retrying.
        if ($response->getStatusCode() === 422) {
            throw new \InvalidArgumentException('Stock invalide ou version modifiée. Actualisez le catalogue.');
        }
        // A 200 response can still carry a rejection in its body.
        if (!$this->confirmed($response)) {
            throw new \UnexpectedValueException('L’ERP n’a pas confirmé le changement de stock.');
        }
    }

    /** @param array<string, mixed> $payload */
    private function post(string $path, array $payload): ResponseInterface
    {
        return $this->client->request('POST', $path, ['json' => $payload]);
    }

    /**
     * Require a literal JSON true for both the health probe and the stock acknowledgement.
     */
    private function confirmed(ResponseInterface $response): bool
    {
        $this->requireOk($response);

        return ($response->toArray()['ok'] ?? null) === true;
    }

    /**
     * The local ERP confirms completed operations with HTTP 200. A 202 leaves the write pending
     * and a 206 may hide part of the catalogue.
     */
    private function requireOk(ResponseInterface $response): void
    {
        if ($response->getStatusCode() === 200) {
            return;
        }

        // Preserve Symfony's HTTP exceptions for redirects and error responses.
        $response->getHeaders(throw: true);
        throw new \UnexpectedValueException('L’ERP n’a pas fourni de réponse définitive.');
    }
}
