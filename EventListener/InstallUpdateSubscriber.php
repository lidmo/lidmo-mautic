<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\EventListener;

use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use Mautic\PluginBundle\Event\PluginUpdateEvent;
use Mautic\PluginBundle\PluginEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class InstallUpdateSubscriber implements EventSubscriberInterface
{
    private const BUNDLE = 'LidmoWhatsAppBundle';
    private const ALIAS  = 'lidmo_wa_id';

    public function __construct(private readonly FieldModel $fieldModel)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            PluginEvents::ON_PLUGIN_INSTALL => 'onPluginChange',
            PluginEvents::ON_PLUGIN_UPDATE  => 'onPluginChange',
        ];
    }

    public function onPluginChange(PluginInstallEvent|PluginUpdateEvent $event): void
    {
        if (self::BUNDLE !== $event->getPlugin()->getBundle()) {
            return;
        }

        if (null !== $this->fieldModel->getEntityByAlias(self::ALIAS)) {
            return;
        }

        $field = new LeadField();
        $field->setAlias(self::ALIAS);
        $field->setName('Lidmo WhatsApp ID');
        $field->setType('text');
        $field->setObject('lead');
        $field->setGroup('core');
        $field->setIsPublished(true);

        $this->fieldModel->saveEntity($field);
    }
}
