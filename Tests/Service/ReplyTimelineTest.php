<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadEventLogRepository;
use MauticPlugin\LidmoWhatsAppBundle\Service\ReplyTimeline;
use PHPUnit\Framework\TestCase;

final class ReplyTimelineTest extends TestCase
{
    /** @var list<LeadEventLog> */
    private array $store = [];

    private function timeline(): ReplyTimeline
    {
        $repo = $this->createMock(LeadEventLogRepository::class);
        $repo->method('saveEntity')->willReturnCallback(function (LeadEventLog $e): void {
            $this->store[] = $e;
        });
        // emulate findBy() on the criteria the service passes
        $repo->method('findBy')->willReturnCallback(function (array $criteria): array {
            return array_values(array_filter($this->store, static fn (LeadEventLog $e): bool => $e->getLead() === $criteria['lead']
                && $e->getBundle() === $criteria['bundle'] && $e->getObject() === $criteria['object']
                && $e->getAction() === $criteria['action'] && $e->getObjectId() === $criteria['objectId']));
        });

        return new ReplyTimeline($repo);
    }

    public function testLogThenAlreadyLoggedRoundTrip(): void
    {
        $timeline = $this->timeline();
        $lead     = new Lead();

        self::assertFalse($timeline->alreadyLogged($lead, 'wamid.AAA'));

        $timeline->log($lead, 'wamid.AAA', 'oi', null);

        self::assertTrue($timeline->alreadyLogged($lead, 'wamid.AAA'));
        self::assertFalse($timeline->alreadyLogged($lead, 'wamid.BBB'), 'different message');
        self::assertFalse($timeline->alreadyLogged(new Lead(), 'wamid.AAA'), 'different contact');
        self::assertSame(crc32('wamid.AAA') & 0x7FFFFFFF, $this->store[0]->getObjectId());
        self::assertSame('wamid.AAA', $this->store[0]->getProperties()['provider_message_id']);
        self::assertFalse($timeline->alreadyLogged($lead, ''), 'blank id never counts as logged');
    }

    public function testCrcCollisionWithDifferentIdIsNotADuplicate(): void
    {
        $timeline = $this->timeline();
        $lead     = new Lead();
        $timeline->log($lead, 'wamid.AAA', 'oi', null);
        // same objectId bucket, different exact id in properties
        $this->store[0]->setProperties(['provider_message_id' => 'wamid.OTHER']);

        self::assertFalse($timeline->alreadyLogged($lead, 'wamid.AAA'));
    }
}
