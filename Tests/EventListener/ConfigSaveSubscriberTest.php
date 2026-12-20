<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\EventListener;

use Mautic\IntegrationsBundle\Event\ConfigSaveEvent;
use Mautic\IntegrationsBundle\IntegrationEvents;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\ConfigSaveSubscriber;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Service\WebhookManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ConfigSaveSubscriberTest extends TestCase
{
    /** @param array<string, mixed> $keys */
    private function event(string $name, bool $published, array $keys): ConfigSaveEvent
    {
        $config = new Integration();
        $config->setName($name);
        $config->setIsPublished($published);
        $config->setApiKeys($keys);

        return new ConfigSaveEvent($config);
    }

    public function testSubscribesToRealAfterSaveEvent(): void
    {
        self::assertSame(
            [IntegrationEvents::INTEGRATION_CONFIG_AFTER_SAVE => 'onConfigAfterSave'],
            ConfigSaveSubscriber::getSubscribedEvents(),
        );
    }

    public function testEnsureFiresForOurPublishedConfiguredIntegration(): void
    {
        $manager = $this->createMock(WebhookManager::class);
        $manager->expects(self::once())->method('ensure');
        (new ConfigSaveSubscriber($manager, $this->createMock(LoggerInterface::class)))
            ->onConfigAfterSave($this->event(WhatsAppIntegration::NAME, true, ['api_key' => 'k', 'public_base_url' => 'https://m.example.com']));
    }

    /** @return array<string, array{string, bool, array<string, mixed>}> */
    public static function skipCases(): array
    {
        $ok = ['api_key' => 'k', 'public_base_url' => 'https://m.example.com'];

        return [
            'other integration' => ['Other', true, $ok],
            'unpublished'       => [WhatsAppIntegration::NAME, false, $ok],
            'blank api_key'     => [WhatsAppIntegration::NAME, true, ['api_key' => ' ', 'public_base_url' => 'https://m.example.com']],
            'blank public url'  => [WhatsAppIntegration::NAME, true, ['api_key' => 'k', 'public_base_url' => '']],
        ];
    }

    /** @param array<string, mixed> $keys */
    #[DataProvider('skipCases')]
    public function testEnsureDoesNotFire(string $name, bool $published, array $keys): void
    {
        $manager = $this->createMock(WebhookManager::class);
        $manager->expects(self::never())->method('ensure');
        (new ConfigSaveSubscriber($manager, $this->createMock(LoggerInterface::class)))
            ->onConfigAfterSave($this->event($name, $published, $keys));
    }

    public function testEnsureFailureDoesNotBreakSaveAndIsLoggedWithoutSecrets(): void
    {
        $manager = $this->createMock(WebhookManager::class);
        $manager->method('ensure')->willThrowException(new \RuntimeException('boom SECRETVALUE'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            self::callback(static fn (string $m): bool => !str_contains($m, 'SECRETVALUE')),
            self::callback(static fn (array $c): bool => !str_contains(json_encode($c, JSON_THROW_ON_ERROR), 'SECRETVALUE')),
        );

        (new ConfigSaveSubscriber($manager, $logger))
            ->onConfigAfterSave($this->event(WhatsAppIntegration::NAME, true, ['api_key' => 'k', 'public_base_url' => 'https://m.example.com']));
        $this->addToAssertionCount(1);
    }
}
