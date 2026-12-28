<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Exception;

/**
 * Resolving the sender's contact failed transiently (the per-sender lock was not acquired). The reply must be
 * retried: it is neither dropped nor treated as coming from an unknown contact.
 */
final class RetryableContactResolutionException extends \RuntimeException
{
}
