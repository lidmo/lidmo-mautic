<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Credential fields stored (encrypted) in the integration's api_keys.
 * webhook_endpoint_id / webhook_secret are written programmatically by a later task.
 *
 * @extends AbstractType<array<mixed>>
 */
final class ConfigAuthType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = static fn (string $label): array => [
            'label'      => $label,
            'label_attr' => ['class' => 'form-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
        ];

        $builder->add('lidmo_base_url', TextType::class, $text('Lidmo API base URL'));
        $builder->add('api_key', PasswordType::class, $text('API key') + ['always_empty' => false]);
        $builder->add('asset_from', TextType::class, $text('Asset "from" (WhatsApp number / sender id)'));
        $builder->add('default_region', TextType::class, $text('Default phone region (ISO country code, e.g. BR)') + ['attr' => ['class' => 'form-control', 'placeholder' => 'BR']]);
        $builder->add('public_base_url', TextType::class, $text('Mautic public base URL'));
        $builder->add('webhook_endpoint_id', TextType::class, ['required' => false, 'attr' => ['class' => 'hide'], 'label' => false]);
        $builder->add('webhook_secret', TextType::class, ['required' => false, 'attr' => ['class' => 'hide'], 'label' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefined(['integration']);
    }
}
