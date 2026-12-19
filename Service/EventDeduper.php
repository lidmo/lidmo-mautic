<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Psr\Cache\CacheItemPoolInterface;

/**
 * Idempotency guard keyed by X-Lidmo-Event-Id (TTL 1 day).
 */
class EventDeduper
{
    private const TTL = 86400;

    public function __construct(private readonly CacheItemPoolInterface $cache)
    {
    }

    /**
     * Returns true if the id was already seen; otherwise marks it seen and returns false.
     */
    public function isDuplicate(string $eventId): bool
    {
        $item = $this->cache->getItem($this->key($eventId));
        if ($item->isHit()) {
            return true;
        }
        $item->set(1)->expiresAfter(self::TTL);
        $this->cache->save($item);

        return false;
    }

    /**
     * Un-marks an id so a BSP retry can be processed after a handler failure.
     */
    public function forget(string $eventId): void
    {
        $this->cache->deleteItem($this->key($eventId));
    }

    private function key(string $eventId): string
    {
        return 'lidmo_wa_evt_'.hash('sha256', $eventId);
    }
}
