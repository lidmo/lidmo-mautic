<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Api;

use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoApiException;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Api\MediaTooLargeException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class LidmoClientTest extends TestCase
{
    /** @var array<int, array{method: string, url: string, headers: array<int, string>, body: string, options: array<string, mixed>}> */
    private array $requests = [];

    private function client(MockResponse ...$responses): LidmoClient
    {
        $this->requests = [];
        $queue          = $responses;
        $http           = new MockHttpClient(function (string $method, string $url, array $options) use (&$queue) {
            $this->requests[] = [
                'method'  => $method,
                'url'     => $url,
                'headers' => $options['headers'] ?? [],
                'body'    => (string) ($options['body'] ?? ''),
                'options' => $options,
            ];

            return array_shift($queue);
        });

        return new LidmoClient($http, 'https://api.example.test', 'secret-key');
    }

    private function json(int $status, array $body): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), [
            'http_code'        => $status,
            'response_headers' => ['content-type: application/json'],
        ]);
    }

    public function testSendMessageReturnsClientReferenceOn202(): void
    {
        $client = $this->client($this->json(202, ['client_reference' => 'ref-1', 'status' => 'queued']));

        $ref = $client->sendMessage(['to' => '5511999999999', 'client_reference' => 'ref-1']);

        $this->assertSame('ref-1', $ref);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('https://api.example.test/v1/messages', $this->requests[0]['url']);
        $this->assertContains('Authorization: Bearer secret-key', $this->requests[0]['headers']);
        $this->assertStringContainsString('"client_reference":"ref-1"', $this->requests[0]['body']);
    }

    public function testSendMessageFallsBackToPayloadReference(): void
    {
        $client = $this->client($this->json(202, ['status' => 'queued']));

        $this->assertSame('mine', $client->sendMessage(['client_reference' => 'mine']));
    }

    public function testSendMessageParsesNestedErrorEnvelope(): void
    {
        $client = $this->client($this->json(422, ['error' => ['code' => 'x', 'message' => 'y'], 'request_id' => 'r']));

        try {
            $client->sendMessage(['client_reference' => 'a']);
            $this->fail('Expected LidmoApiException');
        } catch (LidmoApiException $e) {
            $this->assertSame(422, $e->httpStatus);
            $this->assertSame('x', $e->errorCode);
            $this->assertSame('y', $e->errorMessage);
        }
    }

    public function testUnexpectedErrorBodyLeavesCodeAndMessageNull(): void
    {
        $client = $this->client(new MockResponse('<html>bad gateway</html>', ['http_code' => 502]));

        try {
            $client->sendMessage(['client_reference' => 'a']);
            $this->fail('Expected LidmoApiException');
        } catch (LidmoApiException $e) {
            $this->assertSame(502, $e->httpStatus);
            $this->assertNull($e->errorCode);
            $this->assertNull($e->errorMessage);
        }
    }

    public function testNon202SuccessIsAnError(): void
    {
        $client = $this->client($this->json(200, ['client_reference' => 'a']));

        $this->expectException(LidmoApiException::class);
        $client->sendMessage(['client_reference' => 'a']);
    }

    public function testErrorTaxonomy(): void
    {
        $client = $this->client();
        $make   = static fn (int $s): LidmoApiException => new LidmoApiException($s, null, null);

        $this->assertTrue($client->isSuspended($make(402)));
        $this->assertFalse($client->isSuspended($make(400)));
        $this->assertTrue($client->isClientError($make(402)));

        foreach ([400, 404, 422] as $s) {
            $this->assertTrue($client->isClientError($make($s)), (string) $s);
            $this->assertFalse($client->isSuspended($make($s)), (string) $s);
        }
        foreach ([500, 429, 408, 0] as $s) {
            $this->assertFalse($client->isClientError($make($s)), (string) $s);
            $this->assertFalse($client->isSuspended($make($s)), (string) $s);
        }
    }

    public function testTransportErrorIsTransient(): void
    {
        $http   = new MockHttpClient(static fn () => new MockResponse('', ['error' => 'connection refused']));
        $client = new LidmoClient($http, 'https://api.example.test', 'k');

        try {
            $client->sendMessage(['client_reference' => 'a']);
            $this->fail('Expected LidmoApiException');
        } catch (LidmoApiException $e) {
            $this->assertSame(0, $e->httpStatus);
            $this->assertFalse($client->isClientError($e));
            $this->assertFalse($client->isSuspended($e));
        }
    }

    public function testListTemplatesReturnsDataArray(): void
    {
        $client = $this->client($this->json(200, ['data' => [['name' => 't1'], ['name' => 't2']]]));

        $this->assertSame([['name' => 't1'], ['name' => 't2']], $client->listTemplates('asset-9'));
        $this->assertSame('GET', $this->requests[0]['method']);
        $this->assertStringContainsString('/v1/templates', $this->requests[0]['url']);
        $this->assertStringContainsString('asset_id=asset-9', $this->requests[0]['url']);
    }

    public function testRegisterWebhookReturnsIdAndSecret(): void
    {
        $client = $this->client($this->json(201, ['id' => 'wh1', 'signing_secret' => 'sek']));

        $res = $client->registerWebhook('https://m.test/hook', ['message.status'], ['a1']);

        $this->assertSame('wh1', $res['id']);
        $this->assertSame('sek', $res['signing_secret']);
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertStringEndsWith('/v1/webhook-endpoints', $this->requests[0]['url']);
        $this->assertStringContainsString('"asset_external_ids":["a1"]', $this->requests[0]['body']);
    }

    public function testUpdateAndDeleteWebhook(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 204]), new MockResponse('', ['http_code' => 204]));

        $client->updateWebhook('wh1', ['url' => 'https://m.test/new']);
        $client->deleteWebhook('wh1');

        $this->assertSame('PATCH', $this->requests[0]['method']);
        $this->assertStringEndsWith('/v1/webhook-endpoints/wh1', $this->requests[0]['url']);
        $this->assertSame('DELETE', $this->requests[1]['method']);
        $this->assertStringEndsWith('/v1/webhook-endpoints/wh1', $this->requests[1]['url']);
    }

    public function testDownloadMediaResolvesRelativePathAgainstBaseWithAuth(): void
    {
        $client = $this->client(new MockResponse("\x89PNGdata", [
            'http_code'        => 200,
            'response_headers' => ['content-type: image/png'],
        ]));

        // The relay sends media_url as a relative path; it must be joined to the base URL.
        $media = $client->downloadMedia('/v1/media/m1?asset=a1');

        $this->assertSame("\x89PNGdata", $media->bytes);
        $this->assertSame('image/png', $media->contentType);
        $this->assertSame('https://api.example.test/v1/media/m1?asset=a1', $this->requests[0]['url']);
        $this->assertContains('Authorization: Bearer secret-key', $this->requests[0]['headers']);
    }

    public function testDownloadMediaAcceptsAbsoluteUrlOnBaseHost(): void
    {
        $client = $this->client(new MockResponse('ok', [
            'http_code'        => 200,
            'response_headers' => ['content-type: application/pdf'],
        ]));

        $media = $client->downloadMedia('https://api.example.test/v1/media/m2');

        $this->assertSame('ok', $media->bytes);
        $this->assertSame('application/pdf', $media->contentType);
    }

    public function testDownloadMediaDoesNotFollowRedirects(): void
    {
        $client = $this->client(new MockResponse('', ['http_code' => 200]));

        $client->downloadMedia('/v1/media/m1');

        $this->assertSame(0, $this->requests[0]['options']['max_redirects'] ?? null);
    }

    public function testDownloadMediaRejectsForeignHostWithoutSendingToken(): void
    {
        $client = $this->client(new MockResponse('secret-leak', ['http_code' => 200]));

        try {
            $client->downloadMedia('https://evil.example.com/v1/media/m1');
            $this->fail('Expected LidmoApiException');
        } catch (LidmoApiException $e) {
            $this->assertSame('untrusted_media_host', $e->errorCode);
        }

        // The bearer token must never have been sent anywhere.
        $this->assertSame([], $this->requests, 'no request should be issued to a foreign media host');
    }

    public function testDownloadMediaRejectsSchemeDowngradeAndPortChangeOnSameHost(): void
    {
        foreach (['http://api.example.test/v1/media/m1', 'https://api.example.test:9999/v1/media/m1'] as $url) {
            $client = $this->client(new MockResponse('leak', ['http_code' => 200]));
            try {
                $client->downloadMedia($url);
                $this->fail('Expected LidmoApiException for '.$url);
            } catch (LidmoApiException $e) {
                $this->assertSame('untrusted_media_host', $e->errorCode, $url);
            }
            $this->assertSame([], $this->requests, 'no request/token for '.$url);
        }
    }

    public function testDownloadMediaTreatsRedirectResponseAsError(): void
    {
        // With redirects disabled, a 3xx is returned (not followed); downloadMedia must reject it
        // rather than return the redirect body, so the token never reaches the Location host.
        $client = $this->client(new MockResponse('', [
            'http_code'        => 302,
            'response_headers' => ['location: https://cdn.example.net/signed'],
        ]));

        $this->expectException(LidmoApiException::class);
        $client->downloadMedia('/v1/media/m1');
    }

    public function testDownloadMediaAbortsWhenBodyExceedsCap(): void
    {
        $http = new MockHttpClient(static fn (): MockResponse => new MockResponse(
            str_repeat('A', 100),
            ['http_code' => 200, 'response_headers' => ['content-type: image/png']]
        ));
        // Cap of 8 bytes against a 100-byte body: the stream must be cut short.
        $client = new LidmoClient($http, 'https://api.example.test', 'k', 8);

        $this->expectException(MediaTooLargeException::class);
        $client->downloadMedia('/v1/media/big');
    }
}
