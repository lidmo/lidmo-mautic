<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Security;

/**
 * Verifies Lidmo BSP relay signatures. Contract (lidmo-bsp internal/application/relay.go):
 *   X-Lidmo-Signature: t=<unix seconds>,v1=<lowercase hex(HMAC_SHA256("<t>.<rawBody>", signingSecret))>
 *
 * There is deliberately no body-only fallback (anti-downgrade).
 *
 * Fail-closed: any doubt returns false.
 */
final class SignatureVerifier
{
    public const MAX_SKEW_SECS = 300;

    public function verify(string $rawBody, string $sigHeader, string $secret, ?int $now = null): bool
    {
        if ('' === $secret) {
            return false;
        }

        $fields = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$key, $value] = explode('=', $part, 2) + [1 => ''];
            $key           = trim($key, ' ');
            if ('t' !== $key && 'v1' !== $key) {
                continue;
            }
            if (isset($fields[$key])) {
                return false;
            }
            $fields[$key] = trim($value, ' ');
        }

        if (!isset($fields['t'], $fields['v1']) || 1 !== preg_match('/\A\d{1,12}\z/', $fields['t'])) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $fields['t']) > self::MAX_SKEW_SECS) {
            return false;
        }

        // Sign over t exactly as received: re-formatting it via int would accept bytes the sender never signed.
        $expected = hash_hmac('sha256', $fields['t'].'.'.$rawBody, $secret);

        return hash_equals($expected, $fields['v1']);
    }
}
