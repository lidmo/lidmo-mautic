<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Controller;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Security\SignatureVerifier;
use MauticPlugin\LidmoWhatsAppBundle\Service\EventDeduper;
use MauticPlugin\LidmoWhatsAppBundle\Webhook\WebhookEventHandler;
use Psr\Log\LoggerInterface;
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
        private readonly LoggerInterface $logger,
        #[AutowireIterator('lidmo_whatsapp.webhook_handler')]
        private readonly iterable $handlers,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        // A disabled (unpublished) integration must do nothing: ack 200 so the BSP stops retrying,
        // but never verify, parse, dedup or dispatch. Checked before the signature so a disabled
        // integration is inert regardless of what is signed; a published one still 401s a bad signature.
        $config = $this->integrationConfiguration();
        if (null === $config || !$config->getIsPublished()) {
            return new JsonResponse(['status' => 'disabled'], Response::HTTP_OK);
        }

        $rawBody = $request->getContent();
        $secret  = trim((string) ($config->getApiKeys()['webhook_secret'] ?? ''));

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

        // Dedup key MUST come from signed content: the X-Lidmo-Event-Id header is not covered by the HMAC,
        // so an attacker could vary it to replay a captured body. Use the signed envelope id, else a hash of the signed body.
        $eventId = isset($payload['id']) && is_string($payload['id']) && '' !== trim($payload['id'])
            ? 'id:'.trim($payload['id'])
            : 'body:'.hash('sha256', $rawBody);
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
            $this->logger->error('Lidmo WhatsApp webhook handler failed', ['exception_class' => $e::class, 'message' => $e->getMessage(), 'event_type' => $payload['type']]);
            // Let the BSP retry: un-mark the id, then fail without leaking details.
            $this->deduper->forget($eventId);

            return new JsonResponse(['error' => 'handler_failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        return new JsonResponse(['status' => 'ok'], Response::HTTP_OK);
    }

    private function integrationConfiguration(): ?Integration
    {
        try {
            return $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME)->getIntegrationConfiguration();
        } catch (IntegrationNotFoundException) {
            return null;
        }
    }
}
