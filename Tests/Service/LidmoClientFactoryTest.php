<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class LidmoClientFactoryTest extends TestCase
{
    /** @param array<string, mixed> $keys */
    private function factory(array $keys, bool $published = true): LidmoClientFactory
    {
        $config = $this->createMock(Integration::class);
        $config->method('getApiKeys')->willReturn($keys);
        $config->method('getIsPublished')->willReturn($published);
        $integration = $this->createMock(WhatsAppIntegration::class);
        $integration->method('getIntegrationConfiguration')->willReturn($config);
        $helper = $this->createMock(IntegrationsHelper::class);
        $helper->method('getIntegration')->willReturn($integration);

        return new LidmoClientFactory($this->createMock(HttpClientInterface::class), $helper);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function cases(): array
    {
        return [
            'absent (never saved) is OFF' => [[], false],
            'blank is OFF'                => [['create_unknown_contacts' => ''], false],
            'boolean false is OFF'        => [['create_unknown_contacts' => false], false],
            'no value is OFF'             => [['create_unknown_contacts' => '0'], false],
            'arbitrary value is OFF'      => [['create_unknown_contacts' => 'maybe'], false],
            '1 is ON'                     => [['create_unknown_contacts' => '1'], true],
            'yes is ON'                   => [['create_unknown_contacts' => 'yes'], true],
            'true is ON'                  => [['create_unknown_contacts' => 'true'], true],
        ];
    }

    /** @param array<string, mixed> $keys */
    #[DataProvider('cases')]
    public function testCreateUnknownContactsDefaultsOff(array $keys, bool $expected): void
    {
        self::assertSame($expected, $this->factory($keys)->createUnknownContacts());
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function optOutCases(): array
    {
        return [
            'absent is empty'   => [[], []],
            'blank is empty'    => [['optout_keywords' => ''], []],
            'single'            => [['optout_keywords' => 'STOP'], ['stop']],
            'comma list lower'  => [['optout_keywords' => 'STOP, Sair, parar'], ['stop', 'sair', 'parar']],
            'dedup + trim'      => [['optout_keywords' => 'stop, stop ,  '], ['stop']],
        ];
    }

    /**
     * @param array<string, mixed> $keys
     * @param list<string>         $expected
     */
    #[DataProvider('optOutCases')]
    public function testOptOutKeywordsParsing(array $keys, array $expected): void
    {
        self::assertSame($expected, $this->factory($keys)->optOutKeywords());
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function storeMediaCases(): array
    {
        return [
            'absent is ON'         => [[], true],
            'blank is ON'          => [['store_inbound_media' => ''], true],
            '1 is ON'              => [['store_inbound_media' => '1'], true],
            '0 is OFF'             => [['store_inbound_media' => '0'], false],
            'false string is OFF'  => [['store_inbound_media' => 'false'], false],
            'boolean false is OFF' => [['store_inbound_media' => false], false],
        ];
    }

    /** @param array<string, mixed> $keys */
    #[DataProvider('storeMediaCases')]
    public function testStoreInboundMediaDefaultsOn(array $keys, bool $expected): void
    {
        self::assertSame($expected, $this->factory($keys)->storeInboundMedia());
    }

    /** @return array<string, array{array<string, mixed>, list<string>}> */
    public static function bounceCodeCases(): array
    {
        return [
            // Opt-in: no code configured means no automatic DNC.
            'absent is empty (opt-in)'  => [[], []],
            'blank is empty (opt-in)'   => [['hard_bounce_codes' => ''], []],
            'single code'              => [['hard_bounce_codes' => '131026'], ['131026']],
            'comma list'               => [['hard_bounce_codes' => '131026,131021'], ['131026', '131021']],
            'space list'               => [['hard_bounce_codes' => '131026 131050'], ['131026', '131050']],
            'non-digit tokens dropped' => [['hard_bounce_codes' => 'abc, 131050'], ['131050']],
            // Redundant with the empty default; kept for back-compat with configs that saved "none".
            'none disables'            => [['hard_bounce_codes' => 'none'], []],
            'NONE case-insensitive'    => [['hard_bounce_codes' => 'NONE'], []],
        ];
    }

    /**
     * @param array<string, mixed> $keys
     * @param list<string>         $expected
     */
    #[DataProvider('bounceCodeCases')]
    public function testHardBounceCodesParsing(array $keys, array $expected): void
    {
        self::assertSame($expected, $this->factory($keys)->hardBounceCodes());
    }

    public function testIsEnabledReflectsPublishedState(): void
    {
        self::assertTrue($this->factory([], published: true)->isEnabled());
        self::assertFalse($this->factory([], published: false)->isEnabled());
    }

    public function testCreateThrowsWhenIntegrationDisabled(): void
    {
        $factory = $this->factory(
            ['lidmo_base_url' => 'https://api.example.test', 'api_key' => 'k'],
            published: false,
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('disabled');
        $factory->create();
    }

    public function testCreateBuildsClientWhenPublished(): void
    {
        $factory = $this->factory(
            ['lidmo_base_url' => 'https://api.example.test', 'api_key' => 'k'],
            published: true,
        );

        self::assertInstanceOf(\MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient::class, $factory->create());
    }
}
