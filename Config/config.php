<?php

declare(strict_types=1);

return [
    'name'        => 'Lidmo WhatsApp',
    'description' => 'Native WhatsApp channel for Mautic via the Lidmo BSP API',
    'version'     => '0.1.0',
    'author'      => 'Lidmo',
    'routes'      => [
        // 'public' routes sit outside the /s/ and /api firewall paths (PUBLIC_ACCESS); auth is the HMAC signature.
        'public' => [
            'lidmo_whatsapp_webhook' => [
                'path'       => '/whatsapp/lidmo/webhook',
                'controller' => MauticPlugin\LidmoWhatsAppBundle\Controller\WebhookController::class,
                'method'     => 'POST',
            ],
        ],
    ],
];
