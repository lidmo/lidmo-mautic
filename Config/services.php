<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $services->instanceof(MauticPlugin\LidmoWhatsAppBundle\Webhook\WebhookEventHandler::class)
        ->tag('lidmo_whatsapp.webhook_handler');

    $excludes = [
        'Assets',
        'Api',
        'Service/SendResult.php',
    ];

    $services->load('MauticPlugin\\LidmoWhatsAppBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, $excludes)).'}');

    // 'Security' is in Mautic's DEFAULT_EXCLUDES, so the verifier is registered explicitly.
    $services->set(MauticPlugin\LidmoWhatsAppBundle\Security\SignatureVerifier::class);

    $services->load('MauticPlugin\\LidmoWhatsAppBundle\\Entity\\', '../Entity/*Repository.php')
        ->tag(Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG);
};
