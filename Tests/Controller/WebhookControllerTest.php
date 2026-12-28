<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\LidmoWhatsAppBundle\Controller\WebhookController;
use MauticPlugin\LidmoWhatsAppBundle\Integration\WhatsAppIntegration;
use MauticPlugin\LidmoWhatsAppBundle\Security\SignatureVerifier;
use MauticPlugin\LidmoWhatsAppBundle\Service\EventDeduper;
use MauticPlugin\LidmoWhatsAppBundle\Webhook\WebhookEventHandler;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class WebhookControllerTest extends MauticMysqlTestCase
{
    private const SECRET = 'whsec_functional';
    private const PATH   = '/whatsapp/lidmo/webhook';

    /** @var list<array<string, mixed>> */
    private array $handled = [];

    private bool $failOnce = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->handled = [];
        $this->failOnce = false;
    }

    private function configure(?string $secret, bool $published = true): void
    {
        $helper = static::getContainer()->get(IntegrationsHelper::class);
        $c      = new Integration();
        $c->setName(WhatsAppIntegration::NAME);
        $c->setIsPublished($published);
        $keys = ['api_key' => 'k', 'lidmo_base_url' => 'https://api.example.test'];
        if (null !== $secret) {
            $keys['webhook_secret'] = $secret;
        }
        $c->setApiKeys($keys);
        $this->em->persist($c);
        $this->em->flush();
        $helper->saveIntegrationConfiguration($c);
        $this->em->clear();

        $spy = new class($this->handled, $this->failOnce) implements WebhookEventHandler {
            /** @param list<array<string, mixed>> $log */
            public function __construct(private array &$log, private bool &$failOnce)
            {
            }

            public function supports(string $eventType): bool
            {
                return 'message.status' === $eventType;
            }

            public function handle(array $payload): void
            {
                if ($this->failOnce) {
                    $this->failOnce = false;
                    throw new \RuntimeException('boom');
                }
                $this->log[] = $payload;
            }
        };
        static::getContainer()->set(WebhookController::class, new WebhookController(
            $helper,
            new SignatureVerifier(),
            new EventDeduper(new ArrayAdapter()),
            new NullLogger(),
            [$spy],
        ));
    }

    private function post(string $body, ?string $sig, string $eventId = 'evt_1', string $contentType = 'application/json'): void
    {
        $server = ['CONTENT_TYPE' => $contentType, 'HTTP_X_LIDMO_EVENT_ID' => $eventId];
        if (null !== $sig) {
            $server['HTTP_X_LIDMO_SIGNATURE'] = $sig;
        }
        $this->client->request('POST', self::PATH, [], [], $server, $body);
    }

    private function sign(string $body): string
    {
        $t = (string) time();

        return "t={$t},v1=".hash_hmac('sha256', $t.'.'.$body, self::SECRET);
    }

    public function testUnsignedIs401AndNoHandler(): void
    {
        $this->configure(self::SECRET);
        $this->post('{"id":"evt_1","type":"message.status"}', null);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testBadSignatureIs401AndNoHandler(): void
    {
        $this->configure(self::SECRET);
        $this->post('{"id":"evt_1","type":"message.status"}', 't='.time().',v1='.str_repeat('0', 64));
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testMissingSecretFailsClosed(): void
    {
        $this->configure(null);
        $body = '{"id":"evt_1","type":"message.status"}';
        $this->post($body, $this->sign($body));
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testMalformedJsonAfterValidSignatureIs400(): void
    {
        $this->configure(self::SECRET);
        $body = '{not json';
        // text/plain bypasses FOSRest's BodyListener (which 400s malformed application/json itself) so our own check is exercised.
        $this->post($body, $this->sign($body), 'evt_1', 'text/plain');
        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testDisabledIntegrationAcksAndDoesNotDispatch(): void
    {
        $this->configure(self::SECRET, published: false);
        $body = '{"id":"evt_1","type":"message.status","data":{"status":"delivered"}}';

        // Even a correctly signed event must be inert while the integration is unpublished.
        $this->post($body, $this->sign($body));

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled, 'a disabled integration must not dispatch to any handler');
    }

    public function testValidStatusEventInvokesHandlerOnceAndReplayIsIdempotent(): void
    {
        $this->configure(self::SECRET);
        $body = '{"id":"evt_1","type":"message.status","data":{"status":"delivered"}}';

        $this->post($body, $this->sign($body));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->handled);
        self::assertSame('delivered', $this->handled[0]['data']['status']);

        $this->post($body, $this->sign($body));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->handled, 'replayed event id must not re-invoke the handler');
    }

    public function testUnknownEventTypeIsAcked(): void
    {
        $this->configure(self::SECRET);
        $body = '{"id":"evt_2","type":"quality.alert","data":{}}';
        $this->post($body, $this->sign($body), 'evt_2');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testSameSignedBodyWithDifferentEventIdHeaderIsDuplicate(): void
    {
        $this->configure(self::SECRET);
        $body = '{"id":"evt_9","type":"message.status","data":{"status":"read"}}';
        $sig  = $this->sign($body);

        $this->post($body, $sig, 'hdr_a');
        $this->post($body, $sig, 'hdr_b');
        $this->post($body, $sig, 'hdr_c');

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->handled, 'attacker-controlled header must not bypass dedup');
    }

    public function testBodyWithoutIdDedupsOnBodyHash(): void
    {
        $this->configure(self::SECRET);
        $body = '{"type":"message.status","data":{"status":"read"}}';
        $this->post($body, $this->sign($body), 'h1');
        $this->post($body, $this->sign($body), 'h2');
        self::assertCount(1, $this->handled);
    }

    public function testLegacyBodyOnlySignatureIs401(): void
    {
        $this->configure(self::SECRET);
        $body = '{"id":"evt_1","type":"message.status"}';
        $this->client->request('POST', self::PATH, [], [], [
            'CONTENT_TYPE'               => 'application/json',
            'HTTP_X_LIDMO_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET),
            'HTTP_X_LIDMO_TIMESTAMP'     => (string) time(),
        ], $body);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);
    }

    public function testDedupFollowsBodyIdNotEventIdHeader(): void
    {
        $this->configure(self::SECRET);
        $first  = '{"id":"evt_a","type":"message.status","data":{}}';
        $second = '{"id":"evt_b","type":"message.status","data":{}}';

        $this->post($first, $this->sign($first), 'hdr_same');
        $this->post($first, $this->sign($first), 'hdr_other');
        self::assertCount(1, $this->handled, 'same body id is a duplicate whatever the header says');

        $this->post($second, $this->sign($second), 'hdr_same');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame(['evt_a', 'evt_b'], array_column($this->handled, 'id'), 'a new body id is processed even with a reused header');
    }

    public function testHandlerFailureReturns500AndRetryReinvokes(): void
    {
        $this->configure(self::SECRET);
        $this->failOnce = true;
        $body           = '{"id":"evt_r","type":"message.status","data":{}}';

        $this->post($body, $this->sign($body));
        self::assertSame(500, $this->client->getResponse()->getStatusCode());
        self::assertSame([], $this->handled);

        $this->post($body, $this->sign($body));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $this->handled, 'retry of a failed event must re-invoke the handler');
    }
}
