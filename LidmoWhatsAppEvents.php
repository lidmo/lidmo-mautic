<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle;

/**
 * Events dispatched by the Lidmo WhatsApp bundle. Extensible: later tasks add more constants.
 */
final class LidmoWhatsAppEvents
{
    /**
     * Batch handler for the `lidmo_whatsapp.send_template` campaign action.
     *
     * The event name is passed as `batchEventName`; the listener receives
     * a \Mautic\CampaignBundle\Event\PendingEvent.
     */
    public const ON_CAMPAIGN_TRIGGER_BATCH_ACTION = 'lidmo_whatsapp.on_campaign_trigger_batch_action';

    /**
     * Dispatched with a {@see Event\ReplyEvent} for every inbound WhatsApp reply (after contact resolution).
     */
    public const ON_REPLY = 'lidmo_whatsapp.on_reply';

    /**
     * Decision handler for the `whatsapp.reply` campaign decision; receives a
     * \Mautic\CampaignBundle\Event\DecisionEvent whose passthrough is the ReplyEvent.
     */
    public const ON_CAMPAIGN_REPLY = 'lidmo_whatsapp.on_campaign_reply';
}
