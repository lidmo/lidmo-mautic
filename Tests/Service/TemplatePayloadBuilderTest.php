<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplatePayloadBuilder;
use PHPUnit\Framework\TestCase;

final class TemplatePayloadBuilderTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    public static function templateDef(): array
    {
        return [
            'name'       => 'promo',
            'language'   => 'pt_BR',
            'status'     => 'APPROVED',
            'components' => [
                ['type' => 'HEADER', 'format' => 'IMAGE'],
                ['type' => 'BODY', 'text' => 'Oi {{1}}, seu cupom {{2}} vale muito.'],
                ['type' => 'BUTTONS', 'buttons' => [
                    ['type' => 'URL', 'text' => 'Ver', 'url' => 'https://x.test/{{1}}'],
                ]],
            ],
        ];
    }

    public function testBuildMapsBodyHeaderMediaAndButtonParams(): void
    {
        $lead = new Lead();
        $lead->setFields(['core' => [
            'firstname' => ['value' => 'Ana', 'alias' => 'firstname'],
            'photo'     => ['value' => 'https://cdn.test/ana.png', 'alias' => 'photo'],
            'slug'      => ['value' => 'ana-1', 'alias' => 'slug'],
        ]]);

        $mapping = [
            ['component' => 'header', 'type' => 'image', 'index' => 0, 'value' => '{contactfield=photo}'],
            ['component' => 'body', 'type' => 'text', 'index' => 0, 'value' => '{contactfield=firstname}'],
            ['component' => 'body', 'type' => 'text', 'index' => 1, 'value' => 'BEMVINDO10'],
            ['component' => 'button', 'type' => 'text', 'index' => 0, 'value' => '{contactfield=slug}'],
        ];

        $components = (new TemplatePayloadBuilder())->build(self::templateDef(), $mapping, $lead);

        self::assertSame([
            ['type' => 'header', 'parameters' => [
                ['type' => 'image', 'image' => ['link' => 'https://cdn.test/ana.png']],
            ]],
            ['type' => 'body', 'parameters' => [
                ['type' => 'text', 'text' => 'Ana'],
                ['type' => 'text', 'text' => 'BEMVINDO10'],
            ]],
            ['type' => 'button', 'sub_type' => 'url', 'index' => '0', 'parameters' => [
                ['type' => 'text', 'text' => 'ana-1'],
            ]],
        ], $components);
    }

    public function testBuildMapsTextHeaderAndQuickReplyPayload(): void
    {
        $def = [
            'name' => 'qr', 'language' => 'pt_BR', 'status' => 'APPROVED',
            'components' => [
                ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Ola {{1}}'],
                ['type' => 'BODY', 'text' => 'Sem params'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Sim']]],
            ],
        ];
        $mapping = [
            ['component' => 'header', 'type' => 'text', 'index' => 0, 'value' => 'Cliente'],
            ['component' => 'button', 'type' => 'payload', 'index' => 0, 'value' => 'YES'],
        ];

        $components = (new TemplatePayloadBuilder())->build($def, $mapping, new Lead());

        self::assertSame([
            ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => 'Cliente']]],
            ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0', 'parameters' => [
                ['type' => 'payload', 'payload' => 'YES'],
            ]],
        ], $components);
    }

    public function testBuildRejectsMismatchedMapping(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new TemplatePayloadBuilder())->build(self::templateDef(), [
            ['component' => 'body', 'type' => 'text', 'index' => 0, 'value' => 'x'],
        ], new Lead());
    }
}
