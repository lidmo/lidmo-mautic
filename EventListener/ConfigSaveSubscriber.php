<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\EventListener;

use Mautic\IntegrationsBundle\Event\ConfigSaveEvent;
use Mautic\IntegrationsBundle\IntegrationEvents;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Service\WebhookManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reconciles the BSP webhook endpoint after the integration config is saved (published + credentials present).
 */
final class ConfigSaveSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly WebhookManager $webhookManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [IntegrationEvents::INTEGRATION_CONFIG_AFTER_SAVE => 'onConfigAfterSave'];
    }

    public function onConfigAfterSave(ConfigSaveEvent $event): void
    {
        if (WhatsAppIntegration::NAME !== $event->getIntegration()) {
            return;
        }
        $config = $event->getIntegrationConfiguration();
        $keys   = $config->getApiKeys();
        if (!$config->getIsPublished() || '' === trim((string) ($keys['api_key'] ?? '')) || '' === trim((string) ($keys['public_base_url'] ?? ''))) {
            return;
        }

        try {
            $this->webhookManager->ensure();
        } catch (\Throwable $e) {
            // Never break the operator's config save; credentials are already persisted. No config values logged.
            $this->logger->error('Lidmo WhatsApp: webhook registration failed after config save.', ['exception' => $e::class]);
        }
    }
}
