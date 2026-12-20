<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;

/**
 * Idempotent lifecycle of the BSP webhook endpoint that delivers replies/status events to Mautic.
 * The endpoint id + signing secret live (encrypted) in the integration's api keys.
 */
class WebhookManager
{
    public const WEBHOOK_PATH = '/whatsapp/lidmo/webhook';
    public const EVENT_TYPES  = ['message.received', 'message.status'];

    public function __construct(
        private readonly LidmoClientFactory $clientFactory,
        private readonly IntegrationsHelper $integrationsHelper,
    ) {
    }

    /**
     * Registers the endpoint when none is stored; otherwise reconciles url/filters on the existing one.
     */
    public function ensure(): void
    {
        $keys = $this->keys();
        $id   = trim((string) ($keys['webhook_endpoint_id'] ?? ''));

        if ('' === $id) {
            $this->register($keys);

            return;
        }

        $patch = ['url' => $this->publicUrl($keys), 'event_types' => self::EVENT_TYPES];
        $asset = $this->assets($keys);
        if (null !== $asset) {
            $patch['asset_external_ids'] = $asset;
        }
        $this->clientFactory->create()->updateWebhook($id, $patch);
    }

    /**
     * Deletes the stored endpoint (if any) and registers a fresh one (secret/domain rotation).
     */
    public function reRegister(): void
    {
        $keys = $this->keys();
        $id   = trim((string) ($keys['webhook_endpoint_id'] ?? ''));

        if ('' !== $id) {
            $this->clientFactory->create()->deleteWebhook($id);
        }
        $this->register($keys);
    }

    /**
     * @param array<string, mixed> $keys
     */
    private function register(array $keys): void
    {
        $created = $this->clientFactory->create()->registerWebhook(
            $this->publicUrl($keys),
            self::EVENT_TYPES,
            $this->assets($keys),
        );

        $id     = trim((string) ($created['id'] ?? ''));
        $secret = trim((string) ($created['signing_secret'] ?? ''));
        if ('' === $id || '' === $secret) {
            throw new \RuntimeException('Lidmo WhatsApp: the BSP returned no webhook endpoint id or signing secret.');
        }

        $configuration = $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME)->getIntegrationConfiguration();
        // setApiKeys replaces the whole array: merge so api_key/base url etc. survive.
        $configuration->setApiKeys(array_merge($configuration->getApiKeys(), [
            'webhook_endpoint_id' => $id,
            'webhook_secret'      => $secret,
        ]));
        $this->integrationsHelper->saveIntegrationConfiguration($configuration);
    }

    /**
     * @return array<string, mixed>
     */
    private function keys(): array
    {
        return $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME)->getIntegrationConfiguration()->getApiKeys();
    }

    /**
     * @param array<string, mixed> $keys
     */
    private function publicUrl(array $keys): string
    {
        $base = rtrim(trim((string) ($keys['public_base_url'] ?? '')), '/');
        if ('' === $base) {
            throw new \RuntimeException('Lidmo WhatsApp: the Mautic public base URL is not configured.');
        }

        return $base.self::WEBHOOK_PATH;
    }

    /**
     * @param array<string, mixed> $keys
     *
     * @return array<int, string>|null
     */
    private function assets(array $keys): ?array
    {
        $from = trim((string) ($keys['asset_from'] ?? ''));

        return '' === $from ? null : [$from];
    }
}
