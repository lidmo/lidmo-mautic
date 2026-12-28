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

    public function testUnknownContactCreationDefaultsToNoOnFirstSave(): void
    {
        $form = $this->factory->create(ConfigAuthType::class, []);
        $form->submit(['create_unknown_contacts' => '']);

        self::assertSame('0', $form->get('create_unknown_contacts')->getData());
    }

    public function testUnknownContactCreationRendersNoAsLeadingChoice(): void
    {
        $form = $this->factory->create(ConfigAuthType::class, []);
        $choices = $form->createView()['create_unknown_contacts']->vars['choices'];

        self::assertSame('0', $choices[0]->value);
        self::assertSame('No', $choices[0]->label);
    }

    public function testExplicitYesForUnknownContactCreationRoundTrips(): void
    {
        $form = $this->factory->create(ConfigAuthType::class, []);
        $form->submit(['create_unknown_contacts' => '1']);

        self::assertSame('1', $form->get('create_unknown_contacts')->getData());
    }
}
