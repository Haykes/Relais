<?php

declare(strict_types=1);

namespace App\Http;

use App\Erp\StockChange;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/** Apply the same version and stock constraints to both HTTP entry points before any write. */
final readonly class ValidatedInput
{
    public function __construct(private ValidatorInterface $validator)
    {
    }

    /**
     * The ERP simulator runs outside the Symfony container and needs the same attribute mapping.
     */
    public static function standalone(): self
    {
        return new self(Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator());
    }

    /** Read the browser request strictly. Explicit null values are invalid here. */
    public function stockChange(Request $request): StockChange
    {
        return $this->validatedChange(JsonBody::fromRequest($request));
    }

    /**
     * Adapt the ERP client payload to the same input contract used by the browser.
     *
     * @param array<mixed> $data
     */
    public function stockChangeFromPayload(array $data): StockChange
    {
        // The ERP client sends null for an unknown previous stock. Remove only nulls so zero
        // survives and missing required fields still fail validation.
        $values = array_filter($data, static fn (mixed $value): bool => $value !== null);

        return $this->validatedChange(new JsonBody($values));
    }

    /** Reject missing or non-positive batch numbers before looking up a delivery. */
    public function retry(Request $request): RetryBatch
    {
        $body = JsonBody::fromRequest($request);

        return $this->validated(new RetryBatch($body->integer('batch')));
    }

    /** Keep the proposed stock separate from the previous quantity used for conflict detection. */
    private function validatedChange(JsonBody $body): StockChange
    {
        return $this->validated(new StockChange(
            sku: $body->reference(),
            stock: $body->integer('stock'),
            version: $body->integer('version'),
            previous: $body->optionalInteger('previous'),
        ));
    }

    /**
     * Return the original typed DTO or report the first business rule violation to the editor.
     * JsonBody has already checked the wire types.
     *
     * @template T of object
     * @param T $dto
     * @return T
     */
    private function validated(object $dto): object
    {
        foreach ($this->validator->validate($dto) as $error) {
            throw new \InvalidArgumentException((string) $error->getMessage());
        }

        return $dto;
    }
}
