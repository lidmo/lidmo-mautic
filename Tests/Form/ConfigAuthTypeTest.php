<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Form;

use MauticPlugin\LidmoWhatsAppBundle\Form\Type\ConfigAuthType;
use Symfony\Component\Form\Test\TypeTestCase;

final class ConfigAuthTypeTest extends TypeTestCase
{
    public function testSavedNonDefaultRegionSurvivesReload(): void
    {
        $form = $this->factory->create(ConfigAuthType::class, ['default_region' => 'PT']);

        self::assertSame('PT', $form->get('default_region')->getData());
        self::assertSame('PT', $form->createView()['default_region']->vars['value']);
    }

    public function testBlankRegionStaysBlankSoFactoryFallsBackToBr(): void
    {
        $form = $this->factory->create(ConfigAuthType::class, []);

        self::assertNull($form->get('default_region')->getData());
    }
}
