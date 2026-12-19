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

    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $http,
        string $baseUrl,
        private readonly string $apiKey,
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

    public function downloadMedia(string $mediaUrl): string
    {
        $response = $this->send('GET', $mediaUrl, []);
        $this->assertStatus($response, [200]);

        try {
            return $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new LidmoApiException(0, null, $e->getMessage(), $e);
        }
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
