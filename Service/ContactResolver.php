<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\LidmoWhatsAppBundle\Exception\RetryableContactResolutionException;
use MauticPlugin\LidmoWhatsAppBundle\Exception\UnknownContactException;

/**
 * Maps an inbound WhatsApp sender to a Mautic contact.
 *
 *  - Phone sender (digits, as WhatsApp sends them): normalised to E.164 and matched against `mobile` then `phone`,
 *    ignoring formatting in the stored value ("(11) 99999-8888" matches "+5511999998888", as does the bare national
 *    number). Several matches: the most recently modified contact wins (ties: highest id).
 *  - BSUID sender (username-only contacts: `from` is "CC.xxxxxxxx", no phone): matched on the `lidmo_wa_id` field.
 *  - No match: a contact is created (name from the WhatsApp profile; `mobile` or `lidmo_wa_id`) unless the
 *    "create unknown contacts" setting is off, in which case UnknownContactException is thrown.
 */
class ContactResolver
{
    private const BSUID_PATTERN = '/^[A-Z]{2}\.[A-Za-z0-9]+$/';

    public function __construct(
        private readonly Connection $connection,
        private readonly LeadModel $leadModel,
        private readonly PhoneResolver $phoneResolver,
        private readonly LidmoClientFactory $factory,
    ) {
    }

    /**
     * @throws UnknownContactException             when no contact matches and creation is disabled
     * @throws RetryableContactResolutionException when the sender lock is not acquired; retry the delivery
     */
    public function resolve(string $from, ?string $username, ?string $name): Lead
    {
        $from    = trim($from);
        $isBsuid = 1 === preg_match(self::BSUID_PATTERN, $from);
        $region  = $this->factory->defaultRegion();
        $digits  = $isBsuid ? '' : ltrim($from, '+');

        // Brazilian wa_ids may arrive with or without the mobile "9" (the BSP relays Meta's `from` verbatim).
        $variants = $isBsuid ? [] : $this->brazilVariants($digits);
        $e164     = null;
        foreach ($variants as $candidate) {
            $e164 = $this->phoneResolver->toE164('+'.$candidate, $region);
            if (null !== $e164) {
                break;
            }
        }

        // Serialize find-or-create per sender so two simultaneous first replies from the same unknown
        // sender cannot each insert a contact; the second waits, then finds the one the first created.
        // A MySQL named lock (GET_LOCK) is used rather than a host-local Symfony lock so the mutex holds
        // ACROSS app servers — all share the one MySQL server. Mautic is MySQL/MariaDB-only. Without the lock
        // nothing is looked up or created: the failure propagates and the delivery is retried.
        // The lock is keyed on the sender's CANONICAL identity (phone -> E.164, BSUID -> id as received),
        // so every spelling of one number — e.g. a Brazilian number with or without the mobile "9" —
        // contends on the same lock and cannot slip past it to create a duplicate.
        $lockName = $this->lockName($isBsuid ? $from : ($e164 ?? ($variants[0] ?? $from)));
        $this->acquireLock($lockName);
        try {
            $id = $isBsuid ? $this->findByBsuid($from) : $this->findByPhone($variants);
            if (null !== $id) {
                $lead = $this->leadModel->getEntity($id);
                if ($lead instanceof Lead) {
                    return $lead;
                }
            }

            if (!$this->factory->createUnknownContacts()) {
                throw new UnknownContactException('Reply from an unknown WhatsApp sender and contact creation is disabled.');
            }
            if (!$isBsuid && null === $e164) {
                throw new UnknownContactException('Reply sender is neither a valid phone number nor a BSUID.');
            }

            return $this->create($isBsuid ? null : $e164, $isBsuid ? $from : null, $name);
        } finally {
            $this->releaseLock($lockName);
        }
    }

    /** MySQL GET_LOCK names are capped at 64 chars; 'lidmo_wa_' (9) + sha1 (40) = 49. */
    private function lockName(string $key): string
    {
        return 'lidmo_wa_'.sha1($key);
    }

    /**
     * GET_LOCK yields 1 when acquired, 0 on timeout and NULL on error; drivers return it as int or string.
     *
     * @throws RetryableContactResolutionException unless the lock was acquired
     */
    private function acquireLock(string $name): void
    {
        try {
            $result = $this->connection->fetchOne('SELECT GET_LOCK(?, 10)', [$name]);
        } catch (\Throwable $e) {
            throw new RetryableContactResolutionException('Could not request the contact resolution lock.', 0, $e);
        }

        if (1 !== $result && '1' !== $result) {
            throw new RetryableContactResolutionException('Contact resolution lock not acquired.');
        }
    }

    private function releaseLock(string $name): void
    {
        try {
            $this->connection->executeQuery('SELECT RELEASE_LOCK(?)', [$name]);
        } catch (\Throwable) {
            // ignore — the lock expires with the session anyway
        }
    }

    private function findByBsuid(string $bsuid): ?int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE lidmo_wa_id = :b ORDER BY COALESCE(date_modified, date_added) DESC, id DESC LIMIT 1',
            ['b' => $bsuid]
        );

        return false === $id ? null : (int) $id;
    }

    /**
     * Digit strings that denote the same sender: the number as received plus, for Brazil (55), the with-9 and
     * without-9 mobile forms. Other countries yield only the number as received.
     *
     * @return list<string>
     */
    private function brazilVariants(string $digits): array
    {
        $variants = [$digits];
        if (1 === preg_match('/^55(\d{2})(\d+)$/', $digits, $m)) {
            [, $ddd, $rest] = $m;
            if (8 === strlen($rest) && 1 === preg_match('/^[6-9]/', $rest)) {
                array_unshift($variants, '55'.$ddd.'9'.$rest); // missing 9 -> canonical with-9 first
            } elseif (9 === strlen($rest) && '9' === $rest[0]) {
                $variants[] = '55'.$ddd.substr($rest, 1);
            }
        }

        return array_values(array_unique($variants));
    }

    /**
     * @param list<string> $variants digit strings (no +) of the same sender
     */
    private function findByPhone(array $variants): ?int
    {
        $util  = \libphonenumber\PhoneNumberUtil::getInstance();
        $wants = [];
        foreach ($variants as $digits) {
            $wants[] = $digits;
            try {
                $wants[] = $util->getNationalSignificantNumber($util->parse('+'.$digits, null));
            } catch (\libphonenumber\NumberParseException) {
            }
        }
        $wants = array_values(array_unique(array_filter($wants, static fn (string $w): bool => '' !== $w)));
        if ([] === $wants) {
            return null;
        }

        foreach (['mobile', 'phone'] as $column) {
            $stripped = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(l.$column, ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
            $id       = $this->connection->fetchOne(
                'SELECT l.id FROM '.MAUTIC_TABLE_PREFIX.'leads l WHERE '.
                "TRIM(LEADING '+' FROM $stripped) IN (:wants) ".
                'ORDER BY COALESCE(l.date_modified, l.date_added) DESC, l.id DESC LIMIT 1',
                ['wants' => $wants],
                ['wants' => \Doctrine\DBAL\ArrayParameterType::STRING]
            );
            if (false !== $id) {
                return (int) $id;
            }
        }

        return null;
    }

    private function create(?string $e164, ?string $bsuid, ?string $name): Lead
    {
        $fields = [];
        $name   = trim((string) $name);
        if ('' !== $name) {
            $parts               = preg_split('/\s+/', $name, 2) ?: [$name];
            $fields['firstname'] = $parts[0];
            if (isset($parts[1])) {
                $fields['lastname'] = $parts[1];
            }
        }
        if (null !== $e164) {
            $fields['mobile'] = $e164;
        }
        if (null !== $bsuid) {
            $fields['lidmo_wa_id'] = $bsuid;
        }

        $lead = new Lead();
        $lead->setNewlyCreated(true);
        $this->leadModel->setFieldValues($lead, $fields, false);
        $this->leadModel->saveEntity($lead);

        return $lead;
    }
}
