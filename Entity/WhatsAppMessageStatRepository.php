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
}
