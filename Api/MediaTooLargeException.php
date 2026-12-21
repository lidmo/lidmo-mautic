<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Api;

/**
 * Raised when an inbound media download exceeds the configured byte cap. The transfer is
 * cancelled mid-stream so the whole body is never buffered; the caller treats it like any
 * other media failure (the text reply and the campaign decision still go through).
 */
final class MediaTooLargeException extends \RuntimeException
{
    public function __construct(int $maxBytes)
    {
        parent::__construct(sprintf('Inbound media exceeds the %d-byte limit.', $maxBytes));
    }
}
