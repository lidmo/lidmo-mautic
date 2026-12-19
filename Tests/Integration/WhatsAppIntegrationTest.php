<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Integration;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;

final class WhatsAppIntegrationTest extends MauticMysqlTestCase
{
    public function testIntegrationRegistersAndEncryptsCredentials(): void
    {
        /** @var IntegrationsHelper $helper */
        $helper = static::getContainer()->get(IntegrationsHelper::class);

        $configuration = new Integration();
        $configuration->setName(WhatsAppIntegration::NAME);
        $configuration->setIsPublished(true);
        $configuration->setApiKeys(['api_key' => 'k', 'lidmo_base_url' => 'https://api.example.test']);
        $this->em->persist($configuration);
        $this->em->flush();

        $helper->saveIntegrationConfiguration($configuration);
        $this->em->clear();

        // Raw stored value must not be plaintext.
        $prefix = static::getContainer()->getParameter('mautic.db_table_prefix');
        $raw    = $this->connection->fetchOne(
            sprintf('SELECT api_keys FROM %splugin_integration_settings WHERE name = ?', $prefix),
            [WhatsAppIntegration::NAME]
        );
        self::assertIsString($raw);
        self::assertStringNotContainsString('"k"', $raw);
        self::assertStringNotContainsString('api.example.test', $raw);

        // Fresh helper lookup decrypts.
        $integration = $helper->getIntegration(WhatsAppIntegration::NAME);
        self::assertSame('k', $integration->getIntegrationConfiguration()->getApiKeys()['api_key']);
    }
}
