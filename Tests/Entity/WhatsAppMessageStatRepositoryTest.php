<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Entity;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStat;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStatRepository;

final class WhatsAppMessageStatRepositoryTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    public function testFindsStatByClientReference(): void
    {
        $stat = new WhatsAppMessageStat();
        $stat->setClientReference('lidmo-mautic:log_1');
        $stat->setDateSent(new \DateTime());

        $this->em->persist($stat);
        $this->em->flush();
        $this->em->clear();

        /** @var WhatsAppMessageStatRepository $repository */
        $repository = $this->em->getRepository(WhatsAppMessageStat::class);

        $found = $repository->findOneByClientReference('lidmo-mautic:log_1');

        self::assertNotNull($found);
        self::assertSame('lidmo-mautic:log_1', $found->getClientReference());
        self::assertSame('pending', $found->getStatus());
        self::assertNull($repository->findOneByClientReference('lidmo-mautic:log_2'));
    }

    public function testStatusDefaultsToPending(): void
    {
        self::assertSame('pending', (new WhatsAppMessageStat())->getStatus());
    }
}
