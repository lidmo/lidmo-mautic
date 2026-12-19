<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Integration;

use Mautic\IntegrationsBundle\Integration\BasicIntegration;
use Mautic\IntegrationsBundle\Integration\Interfaces\BasicInterface;

class WhatsAppIntegration extends BasicIntegration implements BasicInterface
{
    public const NAME = 'Lidmo WhatsApp';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return 'Lidmo WhatsApp';
    }

    public function getIcon(): string
    {
        return 'plugins/LidmoWhatsAppBundle/Assets/img/whatsapp.svg';
    }
}
