<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds a LidmoClient from the saved (decrypted) integration credentials.
 * LidmoClient itself is not autowired (scalar ctor args), so everything goes through here.
 */
class LidmoClientFactory
{
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly IntegrationsHelper $integrationsHelper,
    ) {
    }

    /**
     * Default phone region (ISO 3166-1 alpha-2) used to normalise local-format numbers; 'BR' when unset.
     */
    public function defaultRegion(): string
    {
        $region = strtoupper(trim((string) ($this->savedKeys()['default_region'] ?? '')));

        return '' === $region ? 'BR' : $region;
    }

    /**
     * Configured sender asset ("from"); '' when unset (BSP then resolves the tenant's single asset).
     */
    public function assetFrom(): string
    {
        return trim((string) ($this->savedKeys()['asset_from'] ?? ''));
    }

    /**
     * Whether an inbound reply from an unknown sender creates a new contact. Default ON: never saved, or saved
     * blank (''), means ON. Only an explicit off value ('0', 'false', 'no', 'off', or boolean false) disables it.
     */
    public function createUnknownContacts(): bool
    {
        $value = $this->savedKeys()['create_unknown_contacts'] ?? null;
        if (null === $value || false === $value) {
            return null === $value;
        }

        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * Whether inbound media is downloaded and stored as a Mautic asset. Default ON (absent or blank
     * means ON); only an explicit off value ('0', 'false', 'no', 'off', or boolean false) disables it.
     * When off, a reply's text and campaign decision are still processed; only the media is skipped.
     */
    public function storeInboundMedia(): bool
    {
        $value = $this->savedKeys()['store_inbound_media'] ?? null;
        if (null === $value || false === $value) {
            return null === $value;
        }

        return !in_array(strtolower(trim((string) $value)), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * @return array<string, mixed>
     */
    private function savedKeys(): array
    {
        try {
            return $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME)->getIntegrationConfiguration()->getApiKeys();
        } catch (IntegrationNotFoundException) {
            return [];
        }
    }

    /**
     * Whether the integration exists and is published (enabled). A disabled integration must not
     * send outbound messages or process inbound events.
     */
    public function isEnabled(): bool
    {
        try {
            return $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME)->getIntegrationConfiguration()->getIsPublished();
        } catch (IntegrationNotFoundException) {
            return false;
        }
    }

    /**
     * @throws \RuntimeException when the integration is absent, disabled, or not configured
     */
    public function create(): LidmoClient
    {
        try {
            $integration = $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME);
            $config      = $integration->getIntegrationConfiguration();
        } catch (IntegrationNotFoundException $e) {
            throw new \RuntimeException('Lidmo WhatsApp integration is not configured.', 0, $e);
        }

        if (!$config->getIsPublished()) {
            throw new \RuntimeException('Lidmo WhatsApp integration is disabled.');
        }

        $keys    = $config->getApiKeys();
        $baseUrl = (string) ($keys['lidmo_base_url'] ?? '');
        $apiKey  = (string) ($keys['api_key'] ?? '');
        if ('' === $baseUrl || '' === $apiKey) {
            throw new \RuntimeException('Lidmo WhatsApp integration is missing the base URL or API key.');
        }

        return new LidmoClient($this->http, $baseUrl, $apiKey);
    }
}
