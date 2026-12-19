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
     * @throws \RuntimeException when the integration is absent or not configured
     */
    public function create(): LidmoClient
    {
        try {
            $integration = $this->integrationsHelper->getIntegration(WhatsAppIntegration::NAME);
            $keys        = $integration->getIntegrationConfiguration()->getApiKeys();
        } catch (IntegrationNotFoundException $e) {
            throw new \RuntimeException('Lidmo WhatsApp integration is not configured.', 0, $e);
        }

        $baseUrl = (string) ($keys['lidmo_base_url'] ?? '');
        $apiKey  = (string) ($keys['api_key'] ?? '');
        if ('' === $baseUrl || '' === $apiKey) {
            throw new \RuntimeException('Lidmo WhatsApp integration is missing the base URL or API key.');
        }

        return new LidmoClient($this->http, $baseUrl, $apiKey);
    }
}
