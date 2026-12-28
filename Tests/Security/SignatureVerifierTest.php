<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Security;

use MauticPlugin\LidmoWhatsAppBundle\Security\SignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';
    private const BODY   = '{"id":"evt_1","type":"message.status","data":{}}';
    private const NOW    = 1735000000;

    /** Mirrors lidmo-bsp: hex(HMAC_SHA256("<t>.<body>", secret)). */
    private function mac(string $t, string $body = self::BODY, string $secret = self::SECRET): string
    {
        return hash_hmac('sha256', $t.'.'.$body, $secret);
    }

    private function verify(string $header, string $body = self::BODY, string $secret = self::SECRET): bool
    {
        return (new SignatureVerifier())->verify($body, $header, $secret, self::NOW);
    }

    /** Cross-implementation parity vector shared with the core and the other consumers. */
    public function testCanonicalParityVector(): void
    {
        self::assertTrue((new SignatureVerifier())->verify(
            '{"id":"evt_test_001","type":"message.status"}',
            't=1735000000,v1=1a4ce459486606d12395c6a442cc8023860c93925fc978ba3198edbd93db3476',
            'whsec_test_relay',
            1735000000,
        ));
    }

    public function testFreshSignaturePassesAgainstTheRealClock(): void
    {
        $t = (string) time();
        self::assertTrue((new SignatureVerifier())->verify(self::BODY, "t={$t},v1=".$this->mac($t), self::SECRET));
    }

    public function testTimestampWindow(): void
    {
        foreach ([-301 => false, -300 => true, 0 => true, 300 => true, 301 => false] as $offset => $expected) {
            $t = (string) (self::NOW + $offset);
            self::assertSame($expected, $this->verify("t={$t},v1=".$this->mac($t)), "offset {$offset}");
        }
    }

    public function testTamperedBodyOrWrongSecretFails(): void
    {
        $t = (string) self::NOW;
        self::assertFalse($this->verify("t={$t},v1=".$this->mac($t), self::BODY.' '));
        self::assertFalse($this->verify("t={$t},v1=".$this->mac($t, secret: 'other')));
    }

    public function testEmptySecretFails(): void
    {
        $t = (string) self::NOW;
        self::assertFalse($this->verify("t={$t},v1=".$this->mac($t, secret: ''), secret: ''));
    }

    public function testUnknownKeysAndAsciiSpacesAreTolerated(): void
    {
        $t = (string) self::NOW;
        self::assertTrue($this->verify(" v0=abc , t = {$t} , v1 = ".$this->mac($t).' ,junk'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rejectedHeaders(): iterable
    {
        $t    = (string) self::NOW;
        $body = self::BODY;
        $mac  = hash_hmac('sha256', $t.'.'.$body, self::SECRET);

        yield 'missing header' => [''];
        yield 'missing v1' => ["t={$t}"];
        yield 'missing t' => ["v1={$mac}"];
        yield 'duplicate t' => ["t={$t},t={$t},v1={$mac}"];
        yield 'duplicate v1' => ["t={$t},v1={$mac},v1={$mac}"];
        yield 'empty t' => ["t=,v1={$mac}"];
        yield 'non-numeric t' => ['t=abc,v1='.hash_hmac('sha256', 'abc.'.$body, self::SECRET)];
        yield 'decimal t' => ["t={$t}.5,v1=".hash_hmac('sha256', "{$t}.5.".$body, self::SECRET)];
        yield 'tab is not trimmed' => ["t=\t{$t},v1={$mac}"];
        yield 'trailing newline in t' => ["t={$t}\n,v1=".hash_hmac('sha256', "{$t}\n.".$body, self::SECRET)];
        yield 'uppercase hex' => ["t={$t},v1=".strtoupper($mac)];
        yield 'prefixed v1' => ["t={$t},v1=sha256={$mac}"];
        yield 'legacy body-only scheme' => ['sha256='.hash_hmac('sha256', $body, self::SECRET)];
        yield 'body-only mac as v1' => ["t={$t},v1=".hash_hmac('sha256', $body, self::SECRET)];
        // The signed bytes use t exactly as received, never re-canonicalized through int.
        yield 'leading-zero t with canonical digest' => ["t=0{$t},v1={$mac}"];
    }

    #[DataProvider('rejectedHeaders')]
    public function testRejectedHeader(string $header): void
    {
        self::assertFalse($this->verify($header));
    }
}
