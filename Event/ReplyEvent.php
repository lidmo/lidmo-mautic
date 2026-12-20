<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Event;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * An inbound WhatsApp reply from a resolved contact. Also the decision passthrough for `whatsapp.reply`.
 */
final class ReplyEvent extends Event
{
    public function __construct(
        private readonly Lead $contact,
        private readonly string $message,
        private readonly ?Asset $media,
    ) {
    }

    public function getContact(): Lead
    {
        return $this->contact;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getMedia(): ?Asset
    {
        return $this->media;
    }
}
