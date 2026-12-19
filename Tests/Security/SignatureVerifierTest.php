<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Security;

use MauticPlugin\LidmoWhatsAppBundle\Security\SignatureVerifier;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    private const SECRET = 'whsec_test_secret';
    private const BODY   = '{"id":"evt_1","type":"message.status","data":{}}';

    /** Mirrors lidmo-bsp internal/application/relay.go: "sha256=" + hex(HMAC_SHA256(body, secret)); the timestamp is NOT signed. */
    private function bspSign(string $body, string $secret): string
    {
        return 'sha256='.bin2hex(hash_hmac('sha256', $body, $secret, true));
    }

    public function testValidSignaturePasses(): void
    {
        $ts = (string) time();
        self::assertTrue((new SignatureVerifier())->verify(self::BODY, $this->bspSign(self::BODY, self::SECRET), $ts, self::SECRET));
    }

    public function testTamperedBodyFails(): void
    {
        $sig = $this->bspSign(self::BODY, self::SECRET);
        self::assertFalse((new SignatureVerifier())->verify(self::BODY.' ', $sig, (string) time(), self::SECRET));
    }

    public function testWrongSecretFails(): void
    {
        self::assertFalse((new SignatureVerifier())->verify(self::BODY, $this->bspSign(self::BODY, 'other'), (string) time(), self::SECRET));
    }

    public function testEmptySecretFails(): void
    {
        self::assertFalse((new SignatureVerifier())->verify(self::BODY, $this->bspSign(self::BODY, ''), (string) time(), ''));
    }

    public function testMissingPrefixFails(): void
    {
        $bare = hash_hmac('sha256', self::BODY, self::SECRET);
        self::assertFalse((new SignatureVerifier())->verify(self::BODY, $bare, (string) time(), self::SECRET));
        self::assertFalse((new SignatureVerifier())->verify(self::BODY, '', (string) time(), self::SECRET));
    }

    public function testUppercaseHexFails(): void
    {
        $sig = 'sha256='.strtoupper(hash_hmac('sha256', self::BODY, self::SECRET));
        self::assertFalse((new SignatureVerifier())->verify(self::BODY, $sig, (string) time(), self::SECRET));
    }

    public function testStaleOrFutureTimestampFails(): void
    {
        $sig = $this->bspSign(self::BODY, self::SECRET);
        $v   = new SignatureVerifier();
        self::assertFalse($v->verify(self::BODY, $sig, (string) (time() - 301), self::SECRET));
        self::assertFalse($v->verify(self::BODY, $sig, (string) (time() + 301), self::SECRET));
        self::assertTrue($v->verify(self::BODY, $sig, (string) (time() - 290), self::SECRET));
    }

    public function testMissingOrNonNumericTimestampFails(): void
    {
        $sig = $this->bspSign(self::BODY, self::SECRET);
        $v   = new SignatureVerifier();
        self::assertFalse($v->verify(self::BODY, $sig, '', self::SECRET));
        self::assertFalse($v->verify(self::BODY, $sig, 'abc', self::SECRET));
        self::assertFalse($v->verify(self::BODY, $sig, '12.5', self::SECRET));
    }
}
