<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Form;

use MauticPlugin\LidmoWhatsAppBundle\Form\Type\TemplateParamMapType;
use MauticPlugin\LidmoWhatsAppBundle\Form\Type\WhatsAppSendType;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplateCatalog;
use MauticPlugin\LidmoWhatsAppBundle\Tests\Service\TemplatePayloadBuilderTest;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\Validator\Validation;

final class WhatsAppSendTypeTest extends TestCase
{
    private function form(): FormInterface
    {
        $def                = TemplatePayloadBuilderTest::templateDef();
        $def['placeholders'] = TemplateCatalog::parsePlaceholders($def['components']);

        $catalog = $this->createMock(TemplateCatalog::class);
        $catalog->method('approved')->willReturn([$def]);

        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->addType(new WhatsAppSendType($catalog))
            ->addType(new TemplateParamMapType())
            ->getFormFactory();

        return $factory->create(WhatsAppSendType::class);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function validRows(): array
    {
        return [
            ['component' => 'header', 'type' => 'image', 'index' => 0, 'value' => 'https://cdn.test/a.png'],
            ['component' => 'body', 'type' => 'text', 'index' => 0, 'value' => '{contactfield=firstname}'],
            ['component' => 'body', 'type' => 'text', 'index' => 1, 'value' => 'X'],
            ['component' => 'button', 'type' => 'text', 'index' => 0, 'value' => 'abc'],
        ];
    }

    public function testFormAcceptsMatchingMapping(): void
    {
        $form = $this->form();
        $form->submit(['template' => 'promo:pt_BR', 'params' => self::validRows()]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
    }

    public function testFormRejectsParamCountMismatch(): void
    {
        $rows = self::validRows();
        unset($rows[2]); // body needs 2 params

        $form = $this->form();
        $form->submit(['template' => 'promo:pt_BR', 'params' => array_values($rows)]);

        self::assertFalse($form->isValid());
    }

    public function testFormRejectsWrongMediaType(): void
    {
        $rows        = self::validRows();
        $rows[0]['type'] = 'video'; // header requires image

        $form = $this->form();
        $form->submit(['template' => 'promo:pt_BR', 'params' => $rows]);

        self::assertFalse($form->isValid());
    }

    public function testFormRejectsTextWhereMediaRequired(): void
    {
        $rows            = self::validRows();
        $rows[0]['type'] = 'text';

        $form = $this->form();
        $form->submit(['template' => 'promo:pt_BR', 'params' => $rows]);

        self::assertFalse($form->isValid());
    }
}
