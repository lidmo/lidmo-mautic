<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\PendingEvent;
use MauticPlugin\LidmoWhatsAppBundle\Form\Type\WhatsAppSendType;
use MauticPlugin\LidmoWhatsAppBundle\LidmoWhatsAppEvents;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\MessageSender;
use MauticPlugin\LidmoWhatsAppBundle\Service\SendResult;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplateCatalog;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class CampaignSendSubscriber implements EventSubscriberInterface
{
    public const ACTION_KEY       = 'lidmo_whatsapp.send_template';
    public const RESCHEDULE_AFTER = 'PT15M';

    public function __construct(
        private readonly TemplateCatalog $catalog,
        private readonly LidmoClientFactory $clientFactory,
        private readonly MessageSender $sender,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            CampaignEvents::CAMPAIGN_ON_BUILD                         => ['onCampaignBuild', 0],
            LidmoWhatsAppEvents::ON_CAMPAIGN_TRIGGER_BATCH_ACTION => ['onCampaignTriggerBatchAction', 0],
        ];
    }

    public function onCampaignBuild(CampaignBuilderEvent $event): void
    {
        $event->addAction(self::ACTION_KEY, [
            'label'          => 'Send WhatsApp template',
            'description'    => 'Send an approved WhatsApp template through Lidmo.',
            'batchEventName' => LidmoWhatsAppEvents::ON_CAMPAIGN_TRIGGER_BATCH_ACTION,
            'formType'       => WhatsAppSendType::class,
            'channel'        => 'whatsapp',
        ]);
    }

    public function onCampaignTriggerBatchAction(PendingEvent $event): void
    {
        $properties = $event->getEvent()->getProperties();
        $selected   = (string) ($properties['template'] ?? '');
        $mapping    = (array) ($properties['params'] ?? []);

        $templateDef = null;
        foreach ($this->catalog->approved() as $template) {
            if ($template['name'].':'.$template['language'] === $selected) {
                $templateDef = $template;
                break;
            }
        }
        if (null === $templateDef) {
            $event->passAllWithError('WhatsApp template not found or no longer approved.');

            return;
        }

        try {
            $client = $this->clientFactory->create();
        } catch (\RuntimeException $e) {
            $event->passAllWithError($e->getMessage());

            return;
        }
        $region = $this->clientFactory->defaultRegion();
        $from   = $this->clientFactory->assetFrom();

        $event->setChannel('whatsapp');

        foreach ($event->getPending() as $log) {
            $result = $this->sender->send($client, $templateDef, $mapping, $region, $log, $from);

            match ($result->status) {
                SendResult::SENT      => $event->pass($log),
                SendResult::SKIPPED,
                SendResult::DATA_FAIL => $event->passWithError($log, $result->reason),
                default               => $event->fail($log, $result->reason, new \DateInterval(self::RESCHEDULE_AFTER)),
            };
        }
    }
}
