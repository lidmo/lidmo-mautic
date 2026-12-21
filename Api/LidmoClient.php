<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Api;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Thin transport over the Lídmo BSP API. Not auto-registered: built per integration config.
 */
class LidmoClient
{
    private const TIMEOUT = 10.0;

    /** Hard cap on an inbound media body (32 MiB) — above WhatsApp's own media limits, below anything that would OOM. */
    public const DEFAULT_MAX_MEDIA_BYTES = 33554432;

    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $http,
        string $baseUrl,
        private readonly string $apiKey,
        private readonly int $maxMediaBytes = self::DEFAULT_MAX_MEDIA_BYTES,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return string the echoed client_reference
     */
    public function sendMessage(array $payload): string
    {
        $body = $this->request('POST', '/v1/messages', ['json' => $payload], [202]);

        $ref = $body['client_reference'] ?? ($payload['client_reference'] ?? null);

        return (string) $ref;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTemplates(?string $assetId = null): array
    {
        $options = null !== $assetId ? ['query' => ['asset_id' => $assetId]] : [];
        $body    = $this->request('GET', '/v1/templates', $options, [200]);

        return $body['data'] ?? [];
    }

    /**
     * @param array<int, string>      $eventTypes
     * @param array<int, string>|null $assetExternalIds
     *
     * @return array<string, mixed> includes id and signing_secret
     */
    public function registerWebhook(string $url, array $eventTypes, ?array $assetExternalIds): array
    {
        $json = ['url' => $url, 'event_types' => $eventTypes];
        if (null !== $assetExternalIds) {
            $json['asset_external_ids'] = $assetExternalIds;
        }

        return $this->request('POST', '/v1/webhook-endpoints', ['json' => $json], [200, 201]);
    }

    /**
     * @param array<string, mixed> $patch
     */
    public function updateWebhook(string $id, array $patch): void
    {
        $this->request('PATCH', '/v1/webhook-endpoints/'.rawurlencode($id), ['json' => $patch], [200, 202, 204]);
    }

    public function deleteWebhook(string $id): void
    {
        $this->request('DELETE', '/v1/webhook-endpoints/'.rawurlencode($id), [], [200, 202, 204]);
    }

    /**
     * Fetch an inbound media binary. The relay sends `media_url` as a path relative to the
     * BSP (see lidmo-bsp relay.go mediaRelayURL); it is resolved against the configured base
     * URL. An absolute URL is accepted only when its host matches the base URL host, so the
     * API key is never sent to a third-party host. Redirects are NOT followed (max_redirects 0):
     * a 3xx would otherwise carry the bearer token to the redirect target.
     */
    public function downloadMedia(string $mediaUrl): DownloadedMedia
    {
        $response = $this->sendMedia($this->resolveMediaUrl($mediaUrl));
        $this->assertStatus($response, [200]);

        // Stream into a buffer with a hard cap, cancelling the transfer the moment it is exceeded,
        // so an oversized (or hostile) body can never be fully buffered into memory.
        $bytes = '';
        try {
            foreach ($this->http->stream($response) as $chunk) {
                $bytes .= $chunk->getContent();
                if (strlen($bytes) > $this->maxMediaBytes) {
                    $response->cancel();

                    throw new MediaTooLargeException($this->maxMediaBytes);
                }
            }
        } catch (TransportExceptionInterface $e) {
            throw new LidmoApiException(0, null, $e->getMessage(), $e);
        }

        return new DownloadedMedia($bytes, $this->contentType($response));
    }

    /**
     * Resolve a relay `media_url` to an absolute URL on the BSP host, rejecting any other host.
     */
    private function resolveMediaUrl(string $mediaUrl): string
    {
        $mediaUrl = trim($mediaUrl);
        if ('' === $mediaUrl) {
            throw new LidmoApiException(0, 'invalid_media_url', 'Empty media URL.');
        }

        if (1 !== preg_match('#^[a-z][a-z0-9+.-]*://#i', $mediaUrl)) {
            return $this->baseUrl.'/'.ltrim($mediaUrl, '/');
        }

        // An absolute URL must match the BSP origin exactly — scheme, host AND port — so the bearer
        // is never sent cleartext (https→http downgrade) nor to another service on the same host.
        $base = parse_url($this->baseUrl);
        $url  = parse_url($mediaUrl);
        if (!is_array($url) || !isset($url['host'])) {
            throw new LidmoApiException(0, 'untrusted_media_host', 'Unparseable media URL.');
        }
        $sameScheme = 0 === strcasecmp((string) ($base['scheme'] ?? ''), (string) ($url['scheme'] ?? ''));
        $sameHost   = 0 === strcasecmp((string) ($base['host'] ?? ''), (string) $url['host']);
        $samePort   = ($base['port'] ?? null) === ($url['port'] ?? null);
        if (!$sameScheme || !$sameHost || !$samePort) {
            throw new LidmoApiException(0, 'untrusted_media_host', 'Refusing to send credentials to a media origin other than the configured BSP.');
        }

        return $mediaUrl;
    }

    private function sendMedia(string $url): ResponseInterface
    {
        try {
            $response = $this->http->request('GET', $url, [
                'headers'       => ['Authorization' => 'Bearer '.$this->apiKey],
                'timeout'       => self::TIMEOUT,
                'max_redirects' => 0,
            ]);
            $response->getStatusCode(); // forces the request; surfaces transport errors

            return $response;
        } catch (TransportExceptionInterface $e) {
            throw new LidmoApiException(0, null, $e->getMessage(), $e);
        }
    }

    private function contentType(ResponseInterface $response): string
    {
        try {
            $headers = $response->getHeaders(false);
        } catch (TransportExceptionInterface) {
            return '';
        }

        return isset($headers['content-type'][0]) ? (string) $headers['content-type'][0] : '';
    }

    public function isSuspended(LidmoApiException $e): bool
    {
        return 402 === $e->httpStatus;
    }

    /**
     * Terminal client error: 4xx except 408 and 429 (which are transient).
     */
    public function isClientError(LidmoApiException $e): bool
    {
        return $e->httpStatus >= 400 && $e->httpStatus < 500
            && !in_array($e->httpStatus, [408, 429], true);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<int, int>      $okStatuses
     *
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $options, array $okStatuses): array
    {
        $response = $this->send($method, $this->baseUrl.$path, $options);
        $this->assertStatus($response, $okStatuses);

        try {
            $content = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new LidmoApiException(0, null, $e->getMessage(), $e);
        }

        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function send(string $method, string $url, array $options): ResponseInterface
    {
        $options['headers'] = array_merge($options['headers'] ?? [], [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept'        => 'application/json',
        ]);
        $options['timeout'] = self::TIMEOUT;

        try {
            $response = $this->http->request($method, $url, $options);
            $response->getStatusCode(); // forces the request; surfaces transport errors

            return $response;
        } catch (TransportExceptionInterface $e) {
            throw new LidmoApiException(0, null, $e->getMessage(), $e);
        }
    }

    /**
     * @param array<int, int> $okStatuses
     */
    private function assertStatus(ResponseInterface $response, array $okStatuses): void
    {
        $status = $response->getStatusCode();
        if (in_array($status, $okStatuses, true)) {
            return;
        }

        $code = $message = null;
        try {
            $decoded = json_decode($response->getContent(false), true);
        } catch (TransportExceptionInterface) {
            $decoded = null;
        }
        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $code    = isset($decoded['error']['code']) ? (string) $decoded['error']['code'] : null;
            $message = isset($decoded['error']['message']) ? (string) $decoded['error']['message'] : null;
        }

        throw new LidmoApiException($status, $code, $message);
    }
}
