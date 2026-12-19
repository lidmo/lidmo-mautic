<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Security;

/**
 * Verifies Lidmo BSP relay signatures. Contract (lidmo-bsp internal/application/relay.go):
 *   X-Lidmo-Signature-256: "sha256=" + lowercase hex(HMAC_SHA256(rawBody, signingSecret))
 *   X-Lidmo-Timestamp:     unix seconds (NOT part of the signed bytes; checked for skew only)
 *
 * Fail-closed: any doubt returns false.
 */
final class SignatureVerifier
{
    public const PREFIX         = 'sha256=';
    public const MAX_SKEW_SECS  = 300;

    public function verify(string $rawBody, string $sigHeader, string $tsHeader, string $secret): bool
    {
        if ('' === $secret || !str_starts_with($sigHeader, self::PREFIX)) {
            return false;
        }

        if (1 !== preg_match('/^\d{1,12}$/', $tsHeader)) {
            return false;
        }
        if (abs(time() - (int) $tsHeader) > self::MAX_SKEW_SECS) {
            return false;
        }

        $expected = self::PREFIX.hash_hmac('sha256', $rawBody, $secret);

        return hash_equals($expected, $sigHeader);
    }
}
