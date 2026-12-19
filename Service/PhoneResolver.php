<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Mautic\LeadBundle\Entity\Lead;

/**
 * Resolves the WhatsApp recipient for a contact: `mobile`, falling back to `phone`, as E.164.
 *
 * BSUID rule: a value shaped like a Meta business-scoped user id (two uppercase letters, a dot,
 * then alphanumerics, e.g. "US.13491208655302741918") is returned unchanged. A real phone number
 * never contains a letter-dot-prefix, so the shape check cannot shadow a phone.
 */
class PhoneResolver
{
    private const BSUID_PATTERN = '/^[A-Z]{2}\.[A-Za-z0-9]+$/';

    public function resolve(Lead $lead, string $defaultRegion): ?string
    {
        foreach (['mobile', 'phone'] as $alias) {
            $raw = trim((string) $lead->getFieldValue($alias));
            if ('' === $raw) {
                continue;
            }
            if (1 === preg_match(self::BSUID_PATTERN, $raw)) {
                return $raw;
            }
            $e164 = $this->toE164($raw, $defaultRegion);
            if (null !== $e164) {
                return $e164;
            }
        }

        return null;
    }

    private function toE164(string $raw, string $region): ?string
    {
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse($raw, strtoupper($region));
        } catch (NumberParseException) {
            return null;
        }

        return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
    }
}
