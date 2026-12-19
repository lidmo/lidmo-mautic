<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Form\Type;

use MauticPlugin\LidmoWhatsAppBundle\Service\TemplateCatalog;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplatePayloadBuilder;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Campaign-action form. Data: ['template' => "name:language", 'params' => [mapping rows]].
 */
class WhatsAppSendType extends AbstractType
{
    public function __construct(private readonly TemplateCatalog $catalog)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = [];
        foreach ($this->catalog->approved() as $template) {
            $choices[sprintf('%s (%s)', $template['name'], $template['language'])] = $template['name'].':'.$template['language'];
        }

        $builder
            ->add('template', ChoiceType::class, ['choices' => $choices])
            ->add('params', CollectionType::class, [
                'entry_type'   => TemplateParamMapType::class,
                'allow_add'    => true,
                'allow_delete' => true,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [new Callback($this->validate(...))],
        ]);
    }

    /**
     * Rejects a mapping whose param count/type per component differs from the template's placeholders.
     *
     * @param array<string, mixed>|null $data
     */
    public function validate(?array $data, ExecutionContextInterface $context): void
    {
        $selected = (string) ($data['template'] ?? '');
        $params   = (array) ($data['params'] ?? []);

        foreach ($this->catalog->approved() as $template) {
            if ($template['name'].':'.$template['language'] !== $selected) {
                continue;
            }
            foreach ((new TemplatePayloadBuilder())->validate($template, $params) as $message) {
                $context->buildViolation($message)->atPath('[params]')->addViolation();
            }

            return;
        }

        $context->buildViolation('Select an approved template.')->atPath('[template]')->addViolation();
    }
}
