<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\WebhookManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class WebhookManagerTest extends TestCase
{
    private const URL = 'https://mautic.example.com/whatsapp/lidmo/webhook';

    private LidmoClient&MockObject $client;
    private IntegrationsHelper&MockObject $helper;
    private Integration $config;

    /** @param array<string, mixed> $keys */
    private function manager(array $keys): WebhookManager
    {
        $this->config = new Integration();
        $this->config->setApiKeys($keys);
        $integration = $this->createMock(WhatsAppIntegration::class);
        $integration->method('getIntegrationConfiguration')->willReturn($this->config);
        $this->helper = $this->createMock(IntegrationsHelper::class);
        $this->helper->method('getIntegration')->willReturn($integration);
        $this->client = $this->createMock(LidmoClient::class);
        $factory      = $this->createMock(LidmoClientFactory::class);
        $factory->method('create')->willReturn($this->client);

        return new WebhookManager($factory, $this->helper);
    }

    public function testEnsureRegistersWhenAbsentAndStoresSecret(): void
    {
        $manager = $this->manager([
            'lidmo_base_url'  => 'https://bsp.example.com',
            'api_key'         => 'k',
            'public_base_url' => 'https://mautic.example.com/',
            'asset_from'      => '5511999990000',
        ]);
        $this->client->expects(self::once())->method('registerWebhook')
            ->with(self::URL, ['message.received', 'message.status'], ['5511999990000'])
            ->willReturn(['id' => 'we_1', 'signing_secret' => 'sec_1']);
        $this->client->expects(self::never())->method('updateWebhook');
        $this->helper->expects(self::once())->method('saveIntegrationConfiguration')->with($this->config);

        $manager->ensure();

        $keys = $this->config->getApiKeys();
        self::assertSame('we_1', $keys['webhook_endpoint_id']);
        self::assertSame('sec_1', $keys['webhook_secret']);
        self::assertSame('k', $keys['api_key']);
        self::assertSame('https://bsp.example.com', $keys['lidmo_base_url']);
    }

    public function testEnsurePatchesWhenPresentNoDuplicate(): void
    {
        $manager = $this->manager([
            'public_base_url'     => 'https://mautic.example.com',
            'webhook_endpoint_id' => 'we_9',
            'webhook_secret'      => 'old',
        ]);
        $this->client->expects(self::never())->method('registerWebhook');
        $this->client->expects(self::once())->method('updateWebhook')
            ->with('we_9', ['url' => self::URL, 'event_types' => ['message.received', 'message.status']]);
        $this->helper->expects(self::never())->method('saveIntegrationConfiguration');

        $manager->ensure();

        self::assertSame('old', $this->config->getApiKeys()['webhook_secret']);
    }

    public function testReRegisterDeletesOldThenCreates(): void
    {
        $manager = $this->manager([
            'public_base_url'     => 'https://mautic.example.com',
            'webhook_endpoint_id' => 'we_old',
            'webhook_secret'      => 'old',
            'api_key'             => 'k',
        ]);
        $order = [];
        $this->client->expects(self::once())->method('deleteWebhook')->with('we_old')
            ->willReturnCallback(static function () use (&$order): void { $order[] = 'delete'; });
        $this->client->expects(self::once())->method('registerWebhook')
            ->with(self::URL, ['message.received', 'message.status'], null)
            ->willReturnCallback(static function () use (&$order): array {
                $order[] = 'register';

                return ['id' => 'we_new', 'signing_secret' => 'sec_new'];
            });

        $manager->reRegister();

        self::assertSame(['delete', 'register'], $order);
        $keys = $this->config->getApiKeys();
        self::assertSame('we_new', $keys['webhook_endpoint_id']);
        self::assertSame('sec_new', $keys['webhook_secret']);
        self::assertSame('k', $keys['api_key']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function emptyResponses(): array
    {
        return [
            'empty response' => [[]],
            'missing secret' => [['id' => 'we_1']],
            'missing id'     => [['signing_secret' => 's']],
            'blank id'       => [['id' => '', 'signing_secret' => 's']],
        ];
    }

    /** @param array<string, mixed> $response */
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyResponses')]
    public function testRegisterRejectsEmptyIdOrSecretAndStoresNothing(array $response): void
    {
        $manager = $this->manager(['public_base_url' => 'https://mautic.example.com']);
        $this->client->method('registerWebhook')->willReturn($response);
        $this->helper->expects(self::never())->method('saveIntegrationConfiguration');

        $this->expectException(\RuntimeException::class);
        try {
            $manager->ensure();
        } finally {
            self::assertArrayNotHasKey('webhook_endpoint_id', $this->config->getApiKeys());
        }
    }
}
