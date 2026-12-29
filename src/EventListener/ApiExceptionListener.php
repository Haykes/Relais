<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Erp\CatalogueConflict;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Return JSON errors before Symfony renders its default HTML error page. */
#[AsEventListener(priority: 10)]
final class ApiExceptionListener
{
    /** Preserve HTTP semantics while keeping diagnostic details on the server. */
    public function __invoke(ExceptionEvent $event): void
    {
        $error = $event->getThrowable();
        [$code, $message] = $this->publicError($error);
        if ($code >= 500) {
            $this->logFailure($error);
        }

        // The router supplies the Allow header on a 405 response.
        $headers = $error instanceof HttpExceptionInterface ? $error->getHeaders() : [];
        $event->setResponse(new JsonResponse(['error' => $message], $code, $headers));
    }

    /**
     * A stale preview can be refreshed after a conflict. Invalid input needs a correction in the
     * editor.
     *
     * @return array{int, string}
     */
    private function publicError(\Throwable $error): array
    {
        return match (true) {
            $error instanceof CatalogueConflict => [409, $error->getMessage()],
            $error instanceof \InvalidArgumentException => [422, $error->getMessage()],
            $error instanceof \JsonException, $error instanceof BadRequestException => [422, 'Données invalides.'],
            $error instanceof HttpExceptionInterface => [$error->getStatusCode(), 'Adresse ou méthode incorrecte.'],
            default => [503, 'Service indisponible. Vérifiez les journaux Docker de Relais.'],
        };
    }

    /** Give the operator a source location without disclosing exception text. */
    private function logFailure(\Throwable $error): void
    {
        // SQL exceptions may include catalogue data.
        error_log(sprintf('Relais %s dans %s ligne %d', $error::class, basename($error->getFile()), $error->getLine()));
    }
}
