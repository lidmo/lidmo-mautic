<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Integration\Support;

use Mautic\IntegrationsBundle\Integration\DefaultConfigFormTrait;
use Mautic\IntegrationsBundle\Integration\Interfaces\ConfigFormAuthInterface;
use Mautic\IntegrationsBundle\Integration\Interfaces\ConfigFormInterface;
use MauticPlugin\LidmoWhatsAppBundle\Form\Type\ConfigAuthType;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;

final class ConfigSupport extends WhatsAppIntegration implements ConfigFormInterface, ConfigFormAuthInterface
{
    use DefaultConfigFormTrait;

    public function getAuthConfigFormName(): string
    {
        return ConfigAuthType::class;
    }
}
