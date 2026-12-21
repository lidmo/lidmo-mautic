<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\EventListener;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\PluginBundle\Entity\Plugin;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use Mautic\PluginBundle\Event\PluginUpdateEvent;
use Mautic\PluginBundle\PluginEvents;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\InstallUpdateSubscriber;

final class InstallUpdateSubscriberTest extends MauticMysqlTestCase
{
    // Creating a lead field runs DDL (ALTER TABLE), which implicitly commits; a rollback wrapper cannot work.
    protected $useCleanupRollback = false;

    private function plugin(string $bundle): Plugin
    {
        $plugin = new Plugin();
        $plugin->setBundle($bundle);
        $plugin->setName('Lidmo WhatsApp');

        return $plugin;
    }

    private function subscriber(): InstallUpdateSubscriber
    {
        return new InstallUpdateSubscriber(static::getContainer()->get('mautic.lead.model.field'));
    }

    private function countFields(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'lead_fields WHERE alias = ?',
            ['lidmo_wa_id']
        );
    }

    public function testSubscribesToInstallAndUpdate(): void
    {
        $events = InstallUpdateSubscriber::getSubscribedEvents();

        self::assertArrayHasKey(PluginEvents::ON_PLUGIN_INSTALL, $events);
        self::assertArrayHasKey(PluginEvents::ON_PLUGIN_UPDATE, $events);
    }

    public function testInstallCreatesFieldIdempotently(): void
    {
        $subscriber = $this->subscriber();
        $event      = new PluginInstallEvent($this->plugin('LidmoWhatsAppBundle'), null, null);

        $subscriber->onPluginChange($event);
        $subscriber->onPluginChange($event);

        /** @var FieldModel $model */
        $model = static::getContainer()->get('mautic.lead.model.field');
        $field = $model->getEntityByAlias('lidmo_wa_id');
        self::assertInstanceOf(LeadField::class, $field);
        self::assertSame('text', $field->getType());
        self::assertSame('lead', $field->getObject());
        self::assertSame(1, $this->countFields());
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [MAUTIC_TABLE_PREFIX.'leads', 'lidmo_wa_id']
        ));
    }

    public function testUpdateEventAlsoEnsuresField(): void
    {
        // metadata is `array` (non-nullable) on Mautic 7.0.0 and `?array` on 7.3 — pass [] so the
        // event constructs on both; the subscriber ignores metadata when ensuring the lead field.
        $this->subscriber()->onPluginChange(new PluginUpdateEvent($this->plugin('LidmoWhatsAppBundle'), '0.0.1', [], null));

        self::assertSame(1, $this->countFields());
    }

    public function testIgnoresOtherPlugins(): void
    {
        $this->subscriber()->onPluginChange(new PluginInstallEvent($this->plugin('OtherBundle'), null, null));

        self::assertSame(0, $this->countFields());
    }
}
