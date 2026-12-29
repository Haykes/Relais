<?php

declare(strict_types=1);

namespace App\Controller;

use App\Erp\CatalogueCommands;
use App\Erp\CatalogueView;
use App\Erp\ImportBatchFactory;
use App\Http\JsonBody;
use App\Http\ValidatedInput;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Expose the catalogue snapshot and the three explicit writes available in the editor. */
final readonly class CatalogueController
{
    public function __construct(private CatalogueCommands $writer, private ValidatedInput $input)
    {
    }

    /** Read the latest projection without starting a delivery or retry. */
    #[Route('/overview', methods: ['GET'])]
    public function overview(CatalogueView $overview): JsonResponse
    {
        return new JsonResponse($overview->build());
    }

    /**
     * Validate the batch structure and products here. The writer checks for conflicts under the
     * catalogue lock.
     */
    #[Route('/batches', methods: ['POST'])]
    public function submit(Request $request): JsonResponse
    {
        $batch = ImportBatchFactory::fromArray(JsonBody::fromRequest($request)->values);

        return new JsonResponse($this->writer->submit($batch));
    }

    /** Use the stored batch ID so the browser cannot replace a product during a retry. */
    #[Route('/retry', methods: ['POST'])]
    public function retry(Request $request): JsonResponse
    {
        $retry = $this->input->retry($request);

        return new JsonResponse($this->writer->retry($retry->batch));
    }

    /** Simulate an external ERP change against the version the operator actually saw. */
    #[Route('/drift', methods: ['POST'])]
    public function changeStock(Request $request): JsonResponse
    {
        $change = $this->input->stockChange($request);

        return new JsonResponse($this->writer->changeStock($change));
    }
}
