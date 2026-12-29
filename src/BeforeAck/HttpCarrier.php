<?php

declare(strict_types=1);

namespace App\BeforeAck;

use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/** Send the idempotency key in a header so both variants post the same JSON body. */
final readonly class HttpCarrier implements Carrier
{
    public function __construct(private HttpClientInterface $client)
    {
    }

    /**
     * Send the purchase key separately from the request body. A replay must return the original
     * label number.
     */
    public function buy(LabelPurchase $purchase, string $key): int
    {
        $response = $this->client->request('POST', '/labels', [
            'headers' => ['Idempotency-Key' => $key],
            'json' => $purchase->payload(),
        ]);

        return $this->confirmedLabel($response);
    }

    /** Only HTTP 200 confirms the purchase. A 202 can include a label number while work is still pending. */
    private function confirmedLabel(ResponseInterface $response): int
    {
        if ($response->getStatusCode() !== 200) {
            $response->getHeaders(throw: true);
            throw new \UnexpectedValueException('Le transporteur n’a pas confirmé l’achat.');
        }

        return $this->labelNumber($response->toArray()['label'] ?? null);
    }

    private function labelNumber(mixed $number): int
    {
        if (!is_int($number) || $number <= 0) {
            throw new \UnexpectedValueException('Le transporteur n’a pas confirmé le numéro de l’étiquette.');
        }

        return $number;
    }
}
