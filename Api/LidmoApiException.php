<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Api;

/**
 * Error from the Lídmo API. httpStatus 0 means a transport/network failure.
 */
final class LidmoApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $httpStatus,
        public readonly ?string $errorCode,
        public readonly ?string $errorMessage,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            sprintf('Lidmo API error (HTTP %d%s): %s', $httpStatus, null !== $errorCode ? ' '.$errorCode : '', $errorMessage ?? 'no message'),
            $httpStatus,
            $previous
        );
    }
}
