<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\DecisionEvent;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use MauticPlugin\LidmoWhatsAppBundle\Event\ReplyEvent;
use MauticPlugin\LidmoWhatsAppBundle\Form\Type\CampaignReplyType;
use MauticPlugin\LidmoWhatsAppBundle\LidmoWhatsAppEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * `whatsapp.reply` campaign decision. Mirrors Mautic's SmsBundle reply decision: the inbound handler
 * dispatches ReplyEvent, this subscriber hands it to the RealTimeExecutioner, which evaluates the decision.
 */
final class CampaignReplySubscriber implements EventSubscriberInterface
{
    public const TYPE = 'whatsapp.reply';

    public function __construct(private readonly RealTimeExecutioner $realTimeExecutioner)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CampaignEvents::CAMPAIGN_ON_BUILD        => ['onCampaignBuild', 0],
            LidmoWhatsAppEvents::ON_CAMPAIGN_REPLY   => ['onCampaignReply', 0],
            LidmoWhatsAppEvents::ON_REPLY            => ['onReply', 0],
        ];
    }

    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        $event->addDecision(self::TYPE, [
            'label'       => 'Replies to WhatsApp',
            'description' => 'Trigger actions when a contact replies to a WhatsApp message.',
            'eventName'   => LidmoWhatsAppEvents::ON_CAMPAIGN_REPLY,
            'formType'    => CampaignReplyType::class,
        ]);
    }

    public function onCampaignReply(DecisionEvent $decisionEvent): void
    {
        $reply   = $decisionEvent->getPassthrough();
        $pattern = (string) ($decisionEvent->getLog()->getEvent()->getProperties()['pattern'] ?? '');

        if (!$reply instanceof ReplyEvent) {
            return;
        }

        if ('' !== $pattern && !fnmatch($pattern, $reply->getMessage(), FNM_CASEFOLD)) {
            return;
        }

        $decisionEvent->setChannel('whatsapp');
        $decisionEvent->setAsApplicable();
    }

    /**
     * @throws \Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogNotProcessedException
     * @throws \Mautic\CampaignBundle\Executioner\Dispatcher\Exception\LogPassedAndFailedException
     * @throws \Mautic\CampaignBundle\Executioner\Exception\CannotProcessEventException
     * @throws \Mautic\CampaignBundle\Executioner\Scheduler\Exception\NotSchedulableException
     */
    public function onReply(ReplyEvent $event): void
    {
        $this->realTimeExecutioner->execute(self::TYPE, $event, 'whatsapp');
    }
}
