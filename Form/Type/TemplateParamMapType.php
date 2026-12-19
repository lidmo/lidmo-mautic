<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * One mapping row: which placeholder (component+index), its type, and its value
 * (fixed literal or a {contactfield=alias} token).
 */
class TemplateParamMapType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('component', ChoiceType::class, [
                'choices' => ['body' => 'body', 'header' => 'header', 'button' => 'button'],
            ])
            ->add('type', ChoiceType::class, [
                'choices' => [
                    'text' => 'text', 'image' => 'image', 'video' => 'video',
                    'document' => 'document', 'payload' => 'payload',
                ],
            ])
            ->add('index', IntegerType::class)
            ->add('value', TextType::class, ['constraints' => [new NotBlank()]]);
    }
}
