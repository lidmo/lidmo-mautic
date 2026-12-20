<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use MauticPlugin\LidmoWhatsAppBundle\Service\EventDeduper;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class EventDeduperTest extends TestCase
{
    public function testFirstCallNotSeenSecondSeen(): void
    {
        $d = new EventDeduper(new ArrayAdapter());
        self::assertFalse($d->isDuplicate('id:a'));
        self::assertTrue($d->isDuplicate('id:a'));
        self::assertFalse($d->isDuplicate('id:b'));
    }

    public function testForgetRemovesMark(): void
    {
        $d = new EventDeduper(new ArrayAdapter());
        $d->isDuplicate('id:a');
        $d->forget('id:a');
        self::assertFalse($d->isDuplicate('id:a'));
    }
}
