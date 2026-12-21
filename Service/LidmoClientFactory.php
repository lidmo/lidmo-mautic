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
     * Whether an inbound reply from an unknown sender creates a new contact. Default OFF (opt-in):
     * never saved, saved blank, or any non-affirmative value means OFF. Only an explicit affirmative
     * value ('1', 'true', 'yes', 'on') enables it.
     */
    public function createUnknownContacts(): bool
    {
        $value = $this->savedKeys()['create_unknown_contacts'] ?? null;
        if (!is_scalar($value)) {
            return false;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Case-insensitive opt-out keywords: an inbound reply whose text equals one of these adds WhatsApp
     * DNC (UNSUBSCRIBED) for the contact, independent of any campaign. Comma-separated; default empty.
     *
     * @return list<string>
     */
    public function optOutKeywords(): array
    {
        $raw = trim((string) ($this->savedKeys()['optout_keywords'] ?? ''));
        if ('' === $raw) {
            return [];
        }

        $tokens = array_map(static fn (string $t): string => mb_strtolower(trim($t)), explode(',', $raw));

        return array_values(array_unique(array_filter($tokens, static fn (string $t): bool => '' !== $t)));
    }

    /**
     * Meta (WhatsApp Cloud API) error codes that are treated as permanent and trigger WhatsApp DNC
     * (BOUNCED). Parsed from a comma/space-separated admin field; digit tokens only. Default {131026}
     * when unset/blank; an explicitly saved empty value disables automatic DNC entirely. 131021
     * (sender/recipient identical) is deliberately NOT in the default — it is a sender-config error.
     *
     * @return list<string>
     */
    public function hardBounceCodes(): array
    {
        $raw = strtolower(trim((string) ($this->savedKeys()['hard_bounce_codes'] ?? '')));

        // Blank or absent keeps the default, so merely saving the config never silently disables
        // DNC; the literal "none" disables automatic DNC entirely.
        if ('' === $raw) {
            return ['131026'];
        }
        if ('none' === $raw) {
            return [];
        }

        $tokens = preg_split('/[\s,]+/', $raw) ?: [];

        return array_values(array_filter($tokens, static fn (string $t): bool => 1 === preg_match('/^\d+$/', $t)));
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
