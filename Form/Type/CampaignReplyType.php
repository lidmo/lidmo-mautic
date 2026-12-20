<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Form\Type;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * @extends AbstractType<array<mixed>>
 */
final class CampaignReplyType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('pattern', TextType::class, [
            'label'      => 'Reply pattern (wildcards allowed, e.g. sim*; empty = any reply)',
            'label_attr' => ['class' => 'form-label'],
            'attr'       => ['class' => 'form-control'],
            'required'   => false,
        ]);
    }
}
