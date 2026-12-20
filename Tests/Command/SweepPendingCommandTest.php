<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Command;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStat;

final class SweepPendingCommandTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    public function testMarksOldPendingAsStaleLeavesRecentUntouched(): void
    {
        $oldPending  = $this->createStat('old-pending', WhatsAppMessageStat::STATUS_PENDING, '-48 hours');
        $newPending  = $this->createStat('new-pending', WhatsAppMessageStat::STATUS_PENDING, '-1 hour');
        $oldDelivered = $this->createStat('old-delivered', WhatsAppMessageStat::STATUS_DELIVERED, '-48 hours');
        $this->em->flush();
        $this->em->clear();

        $first = $this->testSymfonyCommand('lidmo:whatsapp:sweep-pending');
        self::assertSame(0, $first->getStatusCode());
        self::assertStringContainsString('1', $first->getDisplay());

        self::assertSame('stale', $this->statusOf($oldPending));
        self::assertSame('pending', $this->statusOf($newPending));
        self::assertSame('delivered', $this->statusOf($oldDelivered));

        // Idempotent: nothing left to mark.
        $second = $this->testSymfonyCommand('lidmo:whatsapp:sweep-pending');
        self::assertSame(0, $second->getStatusCode());
        self::assertStringContainsString('Marked 0', $second->getDisplay());
        self::assertSame('stale', $this->statusOf($oldPending));
    }

    public function testHoursOptionOverridesDefault(): void
    {
        $stat = $this->createStat('mid-pending', WhatsAppMessageStat::STATUS_PENDING, '-2 hours');
        $this->em->flush();
        $this->em->clear();

        $this->testSymfonyCommand('lidmo:whatsapp:sweep-pending', ['--hours' => '1']);

        self::assertSame('stale', $this->statusOf($stat));
    }

    private function createStat(string $reference, string $status, string $age): string
    {
        $stat = new WhatsAppMessageStat();
        $stat->setClientReference($reference);
        $stat->setStatus($status);
        $stat->setDateSent(new \DateTime($age));
        $this->em->persist($stat);

        return $reference;
    }

    private function statusOf(string $reference): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT status FROM '.MAUTIC_TABLE_PREFIX.WhatsAppMessageStat::TABLE_NAME.' WHERE client_reference = ?',
            [$reference]
        );
    }
}
