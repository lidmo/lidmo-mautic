<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Service;

/**
 * Outcome of sending to one campaign log.
 */
final class SendResult
{
    public const SENT      = 'sent';
    public const SKIPPED   = 'skipped';    // DNC: not sent, not an error to retry
    public const DATA_FAIL = 'data_fail';  // terminal: bad/missing data or 4xx, never retried
    public const TRANSIENT = 'transient';  // reschedule

    private function __construct(
        public readonly string $status,
        public readonly string $reason = '',
    ) {
    }

    public static function sent(): self
    {
        return new self(self::SENT);
    }

    public static function skipped(string $reason): self
    {
        return new self(self::SKIPPED, $reason);
    }

    public static function dataFail(string $reason): self
    {
        return new self(self::DATA_FAIL, $reason);
    }

    public static function transient(string $reason): self
    {
        return new self(self::TRANSIENT, $reason);
    }
}
