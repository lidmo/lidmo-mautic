<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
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
        // Opt-in: comma-separated Meta error codes that mark the contact as bounced (WhatsApp DNC).
        // Blank means no automatic suppression. Example: 131026 (undeliverable recipient).
        $builder->add('hard_bounce_codes', TextType::class, [
            'label'      => 'Hard-bounce error codes (WhatsApp DNC)',
            'label_attr' => ['class' => 'form-label'],
            'attr'       => ['class' => 'form-control', 'placeholder' => 'e.g. 131026'],
            'required'   => false,
            // Symfony-core 'help' (not Mautic's 'tooltip' form extension) so the hint is
            // admin-visible at runtime AND the type builds in the isolated TypeTestCase.
            'help'       => 'Optional. Blank = no automatic Do-Not-Contact suppression. Enter WhatsApp error codes (e.g. 131026) to suppress contacts on those failures.',
        ]);
        // Opt-in: default OFF (LidmoClientFactory::createUnknownContacts); a blank submit stays OFF.
        $builder->add('create_unknown_contacts', ChoiceType::class, [
            'label'       => 'Create a contact when a reply comes from an unknown sender',
            'label_attr'  => ['class' => 'form-label'],
            'attr'        => ['class' => 'form-control'],
            'choices'     => ['No' => '0', 'Yes' => '1'],
            'placeholder' => false,
            'empty_data'  => '0',
            'required'    => false,
        ]);
        // Comma-separated, case-insensitive keywords. A reply equal to one adds WhatsApp DNC
        // (UNSUBSCRIBED) for the contact, even outside a campaign. Blank = no keyword opt-out.
        $builder->add('optout_keywords', TextType::class, $text('Opt-out keywords (comma-separated)') + ['attr' => ['class' => 'form-control', 'placeholder' => 'STOP, SAIR, PARAR']]);
        // Absent/never-saved means ON (LidmoClientFactory::storeInboundMedia); empty_data keeps a blank submit ON.
        $builder->add('store_inbound_media', ChoiceType::class, [
            'label'       => 'Download and store media from inbound replies',
            'label_attr'  => ['class' => 'form-label'],
            'attr'        => ['class' => 'form-control'],
            'choices'     => ['Yes' => '1', 'No' => '0'],
            'placeholder' => false,
            'empty_data'  => '1',
            'required'    => false,
        ]);
        $builder->add('public_base_url', TextType::class, $text('Mautic public base URL'));
        $builder->add('webhook_endpoint_id', TextType::class, ['required' => false, 'attr' => ['class' => 'hide'], 'label' => false]);
        $builder->add('webhook_secret', TextType::class, ['required' => false, 'attr' => ['class' => 'hide'], 'label' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefined(['integration']);
    }
}
