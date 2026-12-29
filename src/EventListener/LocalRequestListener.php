<?php

declare(strict_types=1);

namespace App\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * Check the destination host and browser origin metadata in addition to the loopback-only Docker
 * binding.
 */
#[AsEventListener(priority: 200)]
final class LocalRequestListener
{
    /** Reject cross-site browser requests before the controller reads any uploaded data. */
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$this->isLocal($request)) {
            $event->setResponse(new JsonResponse(['error' => 'Accès local uniquement.'], 403));

            return;
        }
        // An ordinary cross-site HTML form cannot supply this custom header.
        if ($request->isMethod('POST') && $request->headers->get('X-Relais') !== '1') {
            $event->setResponse(new JsonResponse(['error' => 'Requête refusée.'], 403));
        }
    }

    /** Command-line clients may omit Sec-Fetch-Site. The host check still applies. */
    private function isLocal(Request $request): bool
    {
        return in_array($request->getHost(), ['127.0.0.1', 'localhost', '[::1]'], true)
            && in_array($request->headers->get('Sec-Fetch-Site'), [null, 'same-origin', 'none'], true);
    }
}
