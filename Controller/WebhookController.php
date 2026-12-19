<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Controller;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Security\SignatureVerifier;
use MauticPlugin\LidmoWhatsAppBundle\Service\EventDeduper;
use MauticPlugin\LidmoWhatsAppBundle\Webhook\WebhookEventHandler;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public inbound endpoint for Lidmo BSP relay events.
 * Order is security-critical: secret -> verify signature on RAW body -> only then parse -> dedup -> dispatch.
 * Unknown (valid, signed) event types are acked with 200 so the BSP does not retry them.
 */
final class WebhookController
{
    /**
     * @param iterable<WebhookEventHandler> $handlers
     */
    public function __construct(
        private readonly IntegrationsHelper $integrationsHelper,
        private readonly SignatureVerifier $verifier,
        private readonly EventDeduper $deduper,
        #[AutowireIterator('lidmo_whatsapp.webhook_handler')]
        private readonly iterable $handlers,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $rawBody = $request->getContent();
        $secret  = $this->signingSecret();

        if ('' === $secret || !$this->verifier->verify(
            $rawBody,
            (string) $request->headers->get('X-Lidmo-Signature-256', ''),
            (string) $request->headers->get('X-Lidmo-Timestamp', ''),
            $secret,
        )) {
            return new JsonResponse(['error' => 'unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        try {
            $payload = json_decode($rawBody, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
        }
        if (!is_array($payload) || !isset($payload['type']) || !is_string($payload['type'])) {
            return new JsonResponse(['error' => 'invalid_payload'], Response::HTTP_BAD_REQUEST);
        }

        $eventId = trim((string) $request->headers->get('X-Lidmo-Event-Id', ''));
        if ('' === $eventId) {
            return new JsonResponse(['error' => 'missing_event_id'], Response::HTTP_BAD_REQUEST);
        }
        if ($this->deduper->isDuplicate($eventId)) {
            return new JsonResponse(['status' => 'duplicate'], Response::HTTP_OK);
        }

        try {
            foreach ($this->handlers as $handler) {
                if ($handler->supports($payload['type'])) {
                    $handler->handle($payload);
                    break;
                }
            }
        } catch (\Throwable $e) {
            // Let the BSP retry: un-mark the id, then fail without leaking details.
            $this->deduper->forget($eventId);

            return new JsonResponse(['error' => 'handler_failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['status' => 'ok'], Response::HTTP_OK);
    }

    private function signingSecret(): string
    {
        try {
            $keys = $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME)->getIntegrationConfiguration()->getApiKeys();
        } catch (IntegrationNotFoundException) {
            return '';
        }

        return trim((string) ($keys['webhook_secret'] ?? ''));
    }
}
