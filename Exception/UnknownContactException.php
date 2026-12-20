<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Exception;

/**
 * An inbound sender matches no contact and creating unknown contacts is disabled.
 */
final class UnknownContactException extends \RuntimeException
{
}
