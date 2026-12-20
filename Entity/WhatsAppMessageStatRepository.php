<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Entity;

use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<WhatsAppMessageStat>
 */
class WhatsAppMessageStatRepository extends CommonRepository
{
    public function findOneByClientReference(string $clientReference): ?WhatsAppMessageStat
    {
        return $this->findOneBy(['clientReference' => $clientReference]);
    }

    /**
     * Safety net for a lost message.status webhook: moves pending stats sent before
     * $olderThan to stale. Only status=pending rows are touched, so reruns are no-ops.
     *
     * @return int number of rows marked stale
     */
    public function markStalePending(\DateTimeInterface $olderThan): int
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->update(WhatsAppMessageStat::class, 's')
            ->set('s.status', ':stale')
            ->where('s.status = :pending')
            ->andWhere('s.dateSent < :olderThan')
            ->setParameter('stale', WhatsAppMessageStat::STATUS_STALE)
            ->setParameter('pending', WhatsAppMessageStat::STATUS_PENDING)
            ->setParameter('olderThan', $olderThan, 'datetime');

        return (int) $qb->getQuery()->execute();
    }
}
