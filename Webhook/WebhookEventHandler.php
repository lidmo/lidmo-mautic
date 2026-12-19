<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Webhook;

/**
 * Handles one or more relay event types (e.g. message.status, message.received).
 * Implementers are auto-tagged `lidmo_whatsapp.webhook_handler` (see Config/services.php).
 */
interface WebhookEventHandler
{
    public function supports(string $eventType): bool;

    /**
     * @param array<string, mixed> $payload the decoded, signature-verified relay envelope
     */
    public function handle(array $payload): void;
}
