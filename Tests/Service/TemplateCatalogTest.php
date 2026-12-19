<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplateCatalog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class TemplateCatalogTest extends TestCase
{
    public function testApprovedFiltersParsesAndCaches(): void
    {
        $client = $this->createMock(LidmoClient::class);
        $client->expects(self::once())->method('listTemplates')->willReturn([
            TemplatePayloadBuilderTest::templateDef(),
            ['name' => 'pending', 'language' => 'pt_BR', 'status' => 'PENDING', 'components' => []],
        ]);
        $factory = $this->createMock(LidmoClientFactory::class);
        $factory->method('create')->willReturn($client);

        $catalog = new TemplateCatalog($factory, new ArrayAdapter());
        $result  = $catalog->approved();
        $catalog->approved(); // served from cache

        self::assertCount(1, $result);
        self::assertSame('promo', $result[0]['name']);
        self::assertCount(4, $result[0]['placeholders']); // header image + 2 body + url button
    }
}
