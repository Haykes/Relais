<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\JsonBody;
use App\Import\ExportRequest;
use App\Import\FileTable;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Convert files to editable rows and back. Neither operation creates a catalogue batch. */
final readonly class ImportController
{
    public function __construct(private FileTable $files)
    {
    }

    /**
     * Read the requested worksheet from the temporary upload and return editable data with
     * mapping hints.
     */
    #[Route('/import', methods: ['POST'])]
    public function open(Request $request): JsonResponse
    {
        $file = $this->uploadedFile($request);
        $table = $this->files->read(
            $file->getPathname(),
            $file->getClientOriginalName(),
            $request->request->getInt('sheet', 0)
        );

        return new JsonResponse($table->toArray());
    }

    /** PHP may leave the file collection empty when the upload exceeds its size limit. */
    private function uploadedFile(Request $request): UploadedFile
    {
        $file = $request->files->get('file');

        return $file instanceof UploadedFile && $file->isValid()
            ? $file
            : throw new \InvalidArgumentException('Fichier absent ou trop lourd. Limite de 5 Mio.');
    }

    /**
     * Build the download from the current grid, including edits made after the original upload.
     */
    #[Route('/export', methods: ['POST'])]
    public function export(Request $request): Response
    {
        $export = ExportRequest::fromArray(JsonBody::fromRequest($request)->values);

        return new Response($this->files->export($export), 200, [
            'Content-Type' => $export->format === 'xlsx'
                ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                : 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="relais.' . $export->format . '"',
        ]);
    }
}
