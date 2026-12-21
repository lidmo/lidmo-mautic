<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Api;

/**
 * An inbound media binary fetched from the BSP media endpoint, with the Content-Type
 * the endpoint reported. Carrying the type lets the caller validate it against an
 * allowlist and set the stored asset's mime without re-sniffing the bytes.
 */
final readonly class DownloadedMedia
{
    public function __construct(
        public string $bytes,
        public string $contentType,
    ) {
    }
}
