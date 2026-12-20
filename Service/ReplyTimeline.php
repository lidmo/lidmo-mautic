<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadEventLogRepository;

/**
 * Contact timeline entry (lead_event_log) for an inbound WhatsApp reply, doubling as the replay marker:
 * a reply whose provider message id is already logged for the contact is not processed again.
 */
class ReplyTimeline
{
    public const BUNDLE = 'lidmoWhatsApp';
    public const OBJECT = 'reply';
    public const ACTION = 'received';

    public function __construct(private readonly LeadEventLogRepository $logs)
    {
    }

    public function alreadyLogged(Lead $lead, string $providerMessageId): bool
    {
        if ('' === $providerMessageId) {
            return false;
        }

        $rows = $this->logs->findBy([
            'lead'     => $lead,
            'bundle'   => self::BUNDLE,
            'object'   => self::OBJECT,
            'action'   => self::ACTION,
            'objectId' => $this->objectId($providerMessageId),
        ]);
        foreach ($rows as $row) {
            if (($row->getProperties()['provider_message_id'] ?? null) === $providerMessageId) {
                return true;
            }
        }

        return false;
    }

    public function log(Lead $lead, string $providerMessageId, string $text, ?Asset $media): void
    {
        $entry = new LeadEventLog();
        $entry->setLead($lead);
        $entry->setBundle(self::BUNDLE);
        $entry->setObject(self::OBJECT);
        $entry->setAction(self::ACTION);
        $entry->setObjectId($this->objectId($providerMessageId));
        $entry->setDateAdded(new \DateTime());
        $entry->setProperties([
            'provider_message_id' => $providerMessageId,
            'text'                => $text,
            'asset_id'            => $media?->getId(),
        ]);

        $this->logs->saveEntity($entry);
    }

    /**
     * object_id is an INT column: a stable positive 31-bit hash narrows the lookup; the exact id is checked in properties.
     */
    private function objectId(string $providerMessageId): int
    {
        return crc32($providerMessageId) & 0x7FFFFFFF;
    }
}
