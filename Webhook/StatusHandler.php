<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Webhook;

use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStat;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStatRepository;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use Psr\Log\LoggerInterface;

/**
 * Applies `message.status` relay events to the delivery stat (idempotent state machine).
 *
 * Envelope shape (lidmo-bsp internal/application/relay.go statusData): payload['data'] =
 * {provider_message_id, status, client_reference?, error_code?, error_title?, recipient_id?, timestamp}.
 *
 * Rules:
 *  - ranking pending(0) < sent(1) < delivered(2) < read(3); only forward moves are applied, never regress.
 *  - `failed` applies only from pending/stale/sent. delivered/read are positive evidence and are never overwritten,
 *    and once failed the stat is terminal (a later success does not resurrect it).
 *  - a failure is always recorded on the stat; a configured permanent error code (opt-in, default none)
 *    additionally adds WhatsApp DNC (BOUNCED). Every other code (rate limits, spam, pair limits,
 *    re-engagement window, 131021 sender/recipient identical, ...) only marks the stat failed.
 *  - unknown/absent client_reference => ignored (never fabricate rows).
 *
 * Idempotency: forward-only ranking + terminal failed make replays no-ops; the DNC is added before the
 * stat is persisted and Mautic's addDncForContact is itself a no-op when the same reason is present, so a
 * retry after a partial failure cannot double-apply.
 *
 * Timeline entry: not added here; the stat row already drives the channel's timeline/report.
 */
final class StatusHandler implements WebhookEventHandler
{
    public const EVENT_TYPE = 'message.status';

    public const CHANNEL = 'whatsapp';

    private const RANK = [
        WhatsAppMessageStat::STATUS_PENDING   => 0,
        WhatsAppMessageStat::STATUS_STALE     => 0, // pending that waited too long (swept after 24h)
        WhatsAppMessageStat::STATUS_SENT      => 1,
        WhatsAppMessageStat::STATUS_DELIVERED => 2,
        WhatsAppMessageStat::STATUS_READ      => 3,
    ];

    public function __construct(
        private readonly WhatsAppMessageStatRepository $stats,
        private readonly DoNotContact $doNotContact,
        private readonly LidmoClientFactory $clientFactory,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function supports(string $eventType): bool
    {
        return self::EVENT_TYPE === $eventType;
    }

    public function handle(array $payload): void
    {
        $data      = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $reference = $data['client_reference'] ?? null;
        $status    = $data['status'] ?? null;
        if (!is_string($reference) || '' === $reference || !is_string($status)) {
            return;
        }

        $stat = $this->stats->findOneByClientReference($reference);
        if (null === $stat) {
            return;
        }

        $current = $stat->getStatus();

        if (WhatsAppMessageStat::STATUS_FAILED === $status) {
            $this->applyFailure($stat, $current, isset($data['error_code']) ? (string) $data['error_code'] : '');

            return;
        }

        if (!isset(self::RANK[$status]) || !isset(self::RANK[$current]) || self::RANK[$status] <= self::RANK[$current]) {
            return; // unknown status, terminal failed, replay or regression
        }

        $stat->setStatus($status);
        $this->stats->saveEntity($stat);
    }

    private function applyFailure(WhatsAppMessageStat $stat, string $current, string $errorCode): void
    {
        if (!in_array($current, [WhatsAppMessageStat::STATUS_PENDING, WhatsAppMessageStat::STATUS_STALE, WhatsAppMessageStat::STATUS_SENT], true)) {
            return; // already failed (replay) or already delivered/read
        }

        // A delivery failure is always recorded on the stat. Suppression (DNC) is reserved for the
        // admin-configured set of permanent error codes (opt-in, empty by default); a failure code outside
        // that set — e.g. 131021 sender/recipient identical, a sender-config error — never bounces
        // the contact.
        $lead = $stat->getLead();
        if (null !== $lead && '' !== $errorCode && in_array($errorCode, $this->clientFactory->hardBounceCodes(), true)) {
            $this->doNotContact->addDncForContact($lead, self::CHANNEL, DNC::BOUNCED, 'WhatsApp delivery failed (error '.$errorCode.')');
            $this->logger->info('Lidmo WhatsApp hard bounce, DNC added', ['error_code' => $errorCode]);
        }

        $stat->setStatus(WhatsAppMessageStat::STATUS_FAILED);
        $stat->setIsFailed(true);
        $this->stats->saveEntity($stat);
    }
}
