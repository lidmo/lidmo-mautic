<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * Minimal WhatsApp broadcast message (template reference + parameters).
 */
class WhatsAppMessage
{
    public const TABLE_NAME = 'whatsapp_messages';

    private ?int $id = null;

    private string $name = '';

    private ?string $template = null;

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(WhatsAppMessageRepository::class);

        $builder->addId();

        $builder->createField('name', 'string')
            ->build();

        $builder->createField('template', 'string')
            ->nullable()
            ->build();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function getTemplate(): ?string
    {
        return $this->template;
    }

    public function setTemplate(?string $template): static
    {
        $this->template = $template;

        return $this;
    }
}
