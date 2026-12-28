<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Webhook;

use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Tracker\ContactTracker;
use MauticPlugin\LidmoWhatsAppBundle\Api\DownloadedMedia;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Event\ReplyEvent;
use MauticPlugin\LidmoWhatsAppBundle\Exception\RetryableContactResolutionException;
use MauticPlugin\LidmoWhatsAppBundle\Exception\UnknownContactException;
use MauticPlugin\LidmoWhatsAppBundle\LidmoWhatsAppEvents;
use MauticPlugin\LidmoWhatsAppBundle\Service\ContactResolver;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\ReplyTimeline;
use MauticPlugin\LidmoWhatsAppBundle\Webhook\ReplyHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class ReplyHandlerTest extends TestCase
{
    private MockObject&ContactResolver $resolver;

    private MockObject&LidmoClient $client;

    private MockObject&AssetModel $assets;

    private MockObject&EventDispatcherInterface $dispatcher;

    private MockObject&ContactTracker $tracker;

    private MockObject&ReplyTimeline $timeline;

    private MockObject&DoNotContact $dnc;

    private ReplyHandler $handler;

    private Lead $lead;

    private string $uploadDir;

    private bool $storeMedia = true;

    /** @var list<string> */
    private array $optOut = [];

    protected function setUp(): void
    {
        $this->lead = new Lead();
        $this->lead->setId(42);

        $this->resolver = $this->createMock(ContactResolver::class);
        $this->client   = $this->createMock(LidmoClient::class);
        $factory        = $this->createMock(LidmoClientFactory::class);
        $factory->method('create')->willReturn($this->client);
        $factory->method('storeInboundMedia')->willReturnCallback(fn (): bool => $this->storeMedia);
        $factory->method('optOutKeywords')->willReturnCallback(fn (): array => $this->optOut);
        $this->assets     = $this->createMock(AssetModel::class);
        $this->dispatcher = $this->createMock(EventDispatcherInterface::class);
        $this->tracker    = $this->createMock(ContactTracker::class);
        $this->timeline   = $this->createMock(ReplyTimeline::class);
        $this->dnc        = $this->createMock(DoNotContact::class);

        $this->uploadDir = sys_get_temp_dir().'/lidmo-reply-'.bin2hex(random_bytes(4));
        mkdir($this->uploadDir);
        $params = $this->createMock(CoreParametersHelper::class);
        $params->method('get')->with('upload_dir')->willReturn($this->uploadDir);

        $this->handler = new ReplyHandler(
            $this->resolver,
            $factory,
            $this->assets,
            $params,
            $this->dispatcher,
            $this->tracker,
            $this->timeline,
            $this->dnc,
            new NullLogger(),
        );
    }

    protected function tearDown(): void
    {
        foreach (glob($this->uploadDir.'/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->uploadDir);
    }

    /** @return array<string, mixed> */
    private function envelope(array $data): array
    {
        return ['id' => 'evt-1', 'type' => 'message.received', 'data' => $data + [
            'provider_message_id' => 'wamid.AAA',
            'from'                => '5511999998888',
            'username'            => 'ana',
            'contact_name'        => 'Ana',
        ]];
    }

    public function testRetryableResolutionFailurePropagatesSoTheDeliveryIsRetried(): void
    {
        $this->resolver->method('resolve')->willThrowException(new RetryableContactResolutionException('lock busy'));
        $this->dispatcher->expects(self::never())->method('dispatch');
        $this->timeline->expects(self::never())->method('log');

        $this->expectException(RetryableContactResolutionException::class);
        $this->handler->handle($this->envelope([]));
    }

    public function testSupportsOnlyMessageReceived(): void
    {
        self::assertTrue($this->handler->supports('message.received'));
        self::assertFalse($this->handler->supports('message.status'));
    }

    public function testReplyFiresWhatsappReplyDecision(): void
    {
        $this->resolver->expects(self::once())->method('resolve')
            ->with('5511999998888', 'ana', 'Ana')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->with($this->lead, 'wamid.AAA')->willReturn(false);
        $this->tracker->expects(self::once())->method('setSystemContact')->with($this->lead);

        $dispatched = null;
        $this->dispatcher->expects(self::once())->method('dispatch')
            ->willReturnCallback(function (object $event, string $name) use (&$dispatched): object {
                $dispatched = [$event, $name];

                return $event;
            });
        $this->timeline->expects(self::once())->method('log')
            ->with($this->lead, 'wamid.AAA', 'Quero saber mais', null);

        $this->handler->handle($this->envelope(['text' => 'Quero saber mais']));

        self::assertNotNull($dispatched);
        [$event, $name] = $dispatched;
        self::assertSame(LidmoWhatsAppEvents::ON_REPLY, $name);
        self::assertInstanceOf(ReplyEvent::class, $event);
        self::assertSame($this->lead, $event->getContact());
        self::assertSame('Quero saber mais', $event->getMessage());
        self::assertNull($event->getMedia());
    }

    public function testReplyDownloadsAndStoresMedia(): void
    {
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(false);
        $this->client->expects(self::once())->method('downloadMedia')
            ->with('/v1/media/m1?asset=a1')
            // 1x1 transparent PNG
            ->willReturn(new DownloadedMedia(
                (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='),
                'image/png',
            ));

        $saved = null;
        $fileExisted = false;
        $size = 0;
        $this->assets->expects(self::once())->method('saveEntity')
            ->willReturnCallback(function (Asset $asset) use (&$saved, &$fileExisted, &$size): void {
                $saved   = $asset;
                $stored      = (string) $asset->getAbsolutePath();
                $fileExisted = is_file($stored) && str_starts_with($stored, $this->uploadDir.'/');
                $size        = $fileExisted ? (int) filesize($stored) : 0;
            });

        $dispatched = null;
        $this->dispatcher->method('dispatch')->willReturnCallback(function (object $e) use (&$dispatched): object {
            $dispatched = $e;

            return $e;
        });
        $this->timeline->expects(self::once())->method('log')
            ->with($this->lead, 'wamid.AAA', 'olha', self::isInstanceOf(Asset::class));

        $this->handler->handle($this->envelope(['text' => 'olha', 'type' => 'image', 'media_url' => '/v1/media/m1?asset=a1']));

        self::assertInstanceOf(Asset::class, $saved);
        self::assertSame('local', $saved->getStorageLocation());
        self::assertFalse($saved->isPublished(), 'inbound customer media must not be publicly downloadable');
        self::assertSame($saved, $dispatched->getMedia());
        self::assertSame($this->uploadDir, (new \ReflectionProperty(Asset::class, 'uploadDir'))->getValue($saved));
        self::assertTrue($fileExisted, 'downloaded bytes must be moved into the upload dir before the asset is persisted');
        self::assertGreaterThan(0, $size);
    }

    public function testMediaDownloadFailureStillDeliversTextReply(): void
    {
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(false);
        $this->client->method('downloadMedia')->willThrowException(new \RuntimeException('boom'));
        $this->assets->expects(self::never())->method('saveEntity');
        $this->dispatcher->expects(self::once())->method('dispatch');

        $this->handler->handle($this->envelope(['text' => 'oi', 'media_url' => '/v1/media/m1?asset=a1']));
    }

    public function testMediaStorageDisabledSkipsDownloadButDeliversReply(): void
    {
        $this->storeMedia = false;
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(false);
        $this->client->expects(self::never())->method('downloadMedia');
        $this->assets->expects(self::never())->method('saveEntity');
        $this->dispatcher->expects(self::once())->method('dispatch');
        $this->timeline->expects(self::once())->method('log')
            ->with($this->lead, 'wamid.AAA', 'oi', null);

        $this->handler->handle($this->envelope(['text' => 'oi', 'type' => 'image', 'media_url' => '/v1/media/m1?asset=a1']));
    }

    public function testDisallowedMediaTypeIsNotStoredButReplyDelivered(): void
    {
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(false);
        $this->client->expects(self::once())->method('downloadMedia')
            ->willReturn(new DownloadedMedia('<html>nope</html>', 'text/html'));
        $this->assets->expects(self::never())->method('saveEntity');
        $this->dispatcher->expects(self::once())->method('dispatch');
        $this->timeline->expects(self::once())->method('log')
            ->with($this->lead, 'wamid.AAA', 'oi', null);

        $this->handler->handle($this->envelope(['text' => 'oi', 'type' => 'document', 'media_url' => '/v1/media/m1?asset=a1']));
    }

    public function testReplayOfAlreadyLoggedMessageIsNoOp(): void
    {
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(true);
        $this->client->expects(self::never())->method('downloadMedia');
        $this->dispatcher->expects(self::never())->method('dispatch');
        $this->timeline->expects(self::never())->method('log');

        $this->handler->handle($this->envelope(['text' => 'oi', 'media_url' => '/v1/media/m1?asset=a1']));
    }

    public function testOptOutKeywordAddsWhatsappDnc(): void
    {
        $this->optOut = ['stop', 'sair'];
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(false);
        $this->dnc->expects(self::once())->method('addDncForContact')
            ->with($this->lead, 'whatsapp', DNC::UNSUBSCRIBED, self::isType('string'));
        $this->dispatcher->expects(self::once())->method('dispatch');
        $this->timeline->expects(self::once())->method('log');

        // Case-insensitive match against the configured keyword.
        $this->handler->handle($this->envelope(['text' => 'STOP']));
    }

    public function testNonKeywordReplyDoesNotOptOut(): void
    {
        $this->optOut = ['stop'];
        $this->resolver->method('resolve')->willReturn($this->lead);
        $this->timeline->method('alreadyLogged')->willReturn(false);
        $this->dnc->expects(self::never())->method('addDncForContact');

        $this->handler->handle($this->envelope(['text' => 'quero comprar']));
    }

    public function testUnknownContactWithCreationDisabledIsIgnored(): void
    {
        $this->resolver->method('resolve')->willThrowException(new UnknownContactException('unknown'));
        $this->dispatcher->expects(self::never())->method('dispatch');

        $this->handler->handle($this->envelope(['text' => 'oi']));
    }

    public function testMalformedPayloadIsIgnored(): void
    {
        $this->resolver->expects(self::never())->method('resolve');
        $this->handler->handle(['id' => 'e', 'type' => 'message.received', 'data' => ['text' => 'no sender']]);
        // top-level (non-nested) fields must NOT be read
        $this->handler->handle(['id' => 'e', 'type' => 'message.received', 'from' => '5511999998888', 'text' => 'x']);
    }
}
