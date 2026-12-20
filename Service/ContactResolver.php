<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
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
     * @throws UnknownContactException when no contact matches and creation is disabled
     */
    public function resolve(string $from, ?string $username, ?string $name): Lead
    {
        $from    = trim($from);
        $isBsuid = 1 === preg_match(self::BSUID_PATTERN, $from);
        $e164    = $isBsuid ? null : $this->phoneResolver->toE164('+'.ltrim($from, '+'), $this->factory->defaultRegion());

        $id = $isBsuid ? $this->findByBsuid($from) : (null === $e164 ? null : $this->findByPhone($e164));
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
    }

    private function findByBsuid(string $bsuid): ?int
    {
        $id = $this->connection->fetchOne(
            'SELECT id FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE lidmo_wa_id = :b ORDER BY COALESCE(date_modified, date_added) DESC, id DESC LIMIT 1',
            ['b' => $bsuid]
        );

        return false === $id ? null : (int) $id;
    }

    private function findByPhone(string $e164): ?int
    {
        $util   = \libphonenumber\PhoneNumberUtil::getInstance();
        $number = $util->parse($e164, null);
        $full   = ltrim($e164, '+');
        $local  = $util->getNationalSignificantNumber($number);

        foreach (['mobile', 'phone'] as $column) {
            $stripped = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(l.$column, ' ', ''), '-', ''), '(', ''), ')', ''), '.', '')";
            $id       = $this->connection->fetchOne(
                'SELECT l.id FROM '.MAUTIC_TABLE_PREFIX.'leads l WHERE '.
                "TRIM(LEADING '+' FROM $stripped) IN (:full, :local) ".
                'ORDER BY COALESCE(l.date_modified, l.date_added) DESC, l.id DESC LIMIT 1',
                ['full' => $full, 'local' => $local]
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
