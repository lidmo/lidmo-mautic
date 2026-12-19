<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * APPROVED Meta templates from GET /v1/templates, cached briefly, each annotated with its
 * parsed placeholder slots (see parsePlaceholders()).
 */
class TemplateCatalog
{
    public const CACHE_KEY = 'lidmo_whatsapp_templates';
    public const CACHE_TTL = 300;

    public function __construct(
        private readonly LidmoClientFactory $clientFactory,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>> each template def plus a `placeholders` slot list
     */
    public function approved(): array
    {
        $all = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item): array {
            $item->expiresAfter(self::CACHE_TTL);

            return $this->clientFactory->create()->listTemplates();
        });

        $approved = [];
        foreach ($all as $template) {
            if ('APPROVED' !== ($template['status'] ?? null)) {
                continue;
            }
            $template['placeholders'] = self::parsePlaceholders($template['components'] ?? []);
            $approved[]               = $template;
        }

        return $approved;
    }

    /**
     * Slots the sender must fill. Each: component (body|header|button), type (text|image|video|
     * document|payload), index (0-based; body = {{n}} position, button = button index),
     * optional (bool).
     *
     * @param array<int, array<string, mixed>> $components
     *
     * @return array<int, array{component: string, type: string, index: int, optional: bool}>
     */
    public static function parsePlaceholders(array $components): array
    {
        $slots = [];
        foreach ($components as $component) {
            $type = strtoupper((string) ($component['type'] ?? ''));

            if ('BODY' === $type || ('HEADER' === $type && 'TEXT' === strtoupper((string) ($component['format'] ?? 'TEXT')))) {
                $name  = 'BODY' === $type ? 'body' : 'header';
                $count = self::countPlaceholders((string) ($component['text'] ?? ''));
                for ($i = 0; $i < $count; ++$i) {
                    $slots[] = ['component' => $name, 'type' => 'text', 'index' => $i, 'optional' => false];
                }
            } elseif ('HEADER' === $type) {
                $slots[] = [
                    'component' => 'header',
                    'type'      => strtolower((string) $component['format']),
                    'index'     => 0,
                    'optional'  => false,
                ];
            } elseif ('BUTTONS' === $type) {
                foreach (array_values($component['buttons'] ?? []) as $i => $button) {
                    $btype = strtoupper((string) ($button['type'] ?? ''));
                    if ('URL' === $btype && self::countPlaceholders((string) ($button['url'] ?? '')) > 0) {
                        $slots[] = ['component' => 'button', 'type' => 'text', 'index' => $i, 'optional' => false];
                    } elseif ('QUICK_REPLY' === $btype) {
                        $slots[] = ['component' => 'button', 'type' => 'payload', 'index' => $i, 'optional' => true];
                    }
                }
            }
        }

        return $slots;
    }

    private static function countPlaceholders(string $text): int
    {
        if (0 === preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $text, $m)) {
            return 0;
        }

        return max(array_map('intval', $m[1]));
    }
}
