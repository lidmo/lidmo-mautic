<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoApiException;
use MauticPlugin\LidmoWhatsAppBundle\Api\LidmoClient;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStat;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStatRepository;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\CampaignSendSubscriber;
use MauticPlugin\LidmoWhatsAppBundle\LidmoWhatsAppEvents;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\MessageSender;
use MauticPlugin\LidmoWhatsAppBundle\Service\PhoneResolver;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplateCatalog;
use MauticPlugin\LidmoWhatsAppBundle\Service\TemplatePayloadBuilder;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CampaignSendSubscriberTest extends TestCase
{
    private MockObject&LidmoClient $client;

    private MockObject&LidmoClientFactory $factory;

    private MockObject&WhatsAppMessageStatRepository $stats;

    private MockObject&DoNotContact $dnc;

    private CampaignSendSubscriber $subscriber;

    private string $assetFrom = '';

    /** @var array<int, WhatsAppMessageStat> */
    private array $saved = [];

    protected function setUp(): void
    {
        $this->client = $this->createMock(LidmoClient::class);
        $this->client->method('isSuspended')->willReturnCallback(static fn (LidmoApiException $e): bool => 402 === $e->httpStatus);
        $this->client->method('isClientError')->willReturnCallback(
            static fn (LidmoApiException $e): bool => $e->httpStatus >= 400 && $e->httpStatus < 500 && !in_array($e->httpStatus, [408, 429], true)
        );

        $factory = $this->factory = $this->createMock(LidmoClientFactory::class);
        $factory->method('create')->willReturn($this->client);
        $factory->method('defaultRegion')->willReturn('BR');
        $factory->method('assetFrom')->willReturnCallback(fn (): string => $this->assetFrom);

        $catalog = $this->createMock(TemplateCatalog::class);
        $catalog->method('approved')->willReturn([[
            'name'       => 'hello',
            'language'   => 'pt_BR',
            'status'     => 'APPROVED',
            'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}']],
        ]]);

        $this->saved = [];
        $this->stats = $this->createMock(WhatsAppMessageStatRepository::class);
        $this->stats->method('saveEntity')->willReturnCallback(function (WhatsAppMessageStat $stat): void {
            $this->saved[] = $stat;
        });

        $this->dnc = $this->createMock(DoNotContact::class);
        $this->dnc->method('isContactable')->willReturn(DNC::IS_CONTACTABLE);

        $sender = new MessageSender(new PhoneResolver(), new TemplatePayloadBuilder(), $this->stats, $this->dnc, new NullLogger());

        $this->subscriber = new CampaignSendSubscriber($catalog, $factory, $sender);
    }

    private function lead(int $id, ?string $mobile = '11987654321', ?string $firstname = 'Ana'): Lead
    {
        $fields = [];
        foreach (['mobile' => $mobile, 'firstname' => $firstname] as $alias => $value) {
            if (null !== $value) {
                $fields[$alias] = ['value' => $value, 'alias' => $alias, 'type' => 'text'];
            }
        }
        $lead = new Lead();
        $lead->setId($id);
        $lead->setFields(['core' => $fields]);

        return $lead;
    }

    private function log(int $logId, Lead $lead): LeadEventLog
    {
        $log = new class() extends LeadEventLog {
            public int $fakeId = 0;

            public function getId(): int
            {
                return $this->fakeId;
            }
        };
        $log->fakeId = $logId;
        $log->setLead($lead);

        return $log;
    }

    /**
     * @param array<int, LeadEventLog> $logs
     */
    private function pending(array $logs): PendingEvent
    {
        $event    = new Event();
        $campaign = new class() extends Campaign {
            public function getId(): int
            {
                return 1;
            }
        };
        $event->setCampaign($campaign);
        $event->setType('lidmo_whatsapp.send_template');
        $event->setProperties([
            'template' => 'hello:pt_BR',
            'params'   => [['component' => 'body', 'type' => 'text', 'index' => 0, 'value' => '{contactfield=firstname}']],
        ]);

        $collection = new ArrayCollection();
        foreach ($logs as $log) {
            $collection->set($log->getId(), $log);
        }

        return new PendingEvent(new ActionAccessor([]), $event, $collection);
    }

    public function testSubscribedEvents(): void
    {
        $events = CampaignSendSubscriber::getSubscribedEvents();
        self::assertArrayHasKey(LidmoWhatsAppEvents::ON_CAMPAIGN_TRIGGER_BATCH_ACTION, $events);
        self::assertSame('lidmo_whatsapp.on_campaign_trigger_batch_action', LidmoWhatsAppEvents::ON_CAMPAIGN_TRIGGER_BATCH_ACTION);
    }

    public function testBatchSendPassesOn202AndPersistsPendingStat(): void
    {
        $lead    = $this->lead(10);
        $log     = $this->log(77, $lead);
        $payload = null;
        $this->client->expects(self::once())->method('sendMessage')->willReturnCallback(
            function (array $p) use (&$payload): string {
                $payload = $p;

                return $p['client_reference'];
            }
        );

        $pending = $this->pending([$log]);
        $this->subscriber->onCampaignTriggerBatchAction($pending);

        self::assertCount(1, $pending->getSuccessful());
        self::assertCount(0, $pending->getFailures());
        self::assertSame('whatsapp', $log->getChannel());
        self::assertSame('whatsapp', $payload['channel']);
        self::assertSame('+5511987654321', $payload['to']);
        self::assertSame('template', $payload['type']);
        self::assertSame('hello', $payload['template']['name']);
        self::assertSame('pt_BR', $payload['template']['language']);
        self::assertSame([['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Ana']]]], $payload['template']['components']);

        self::assertCount(1, $this->saved);
        self::assertSame('lidmo-mautic:log_77', $this->saved[0]->getClientReference());
        self::assertSame(WhatsAppMessageStat::STATUS_PENDING, $this->saved[0]->getStatus());
        self::assertSame($lead, $this->saved[0]->getLead());
        self::assertNull($this->saved[0]->getMessage());
        self::assertNotNull($this->saved[0]->getDateSent());
    }

    public function testPayloadCarriesConfiguredFromOnlyWhenNonEmpty(): void
    {
        $payloads = [];
        $this->client->method('sendMessage')->willReturnCallback(function (array $p) use (&$payloads): string {
            $payloads[] = $p;

            return $p['client_reference'];
        });

        $this->assetFrom = '+5511999990000';
        $this->subscriber->onCampaignTriggerBatchAction($this->pending([$this->log(1, $this->lead(10))]));
        $this->assetFrom = '';
        $this->subscriber->onCampaignTriggerBatchAction($this->pending([$this->log(2, $this->lead(11))]));

        self::assertSame('+5511999990000', $payloads[0]['from']);
        self::assertArrayNotHasKey('from', $payloads[1]);
    }

    public function testTerminal4xxPassesWithErrorNoRetry(): void
    {
        $this->client->method('sendMessage')->willThrowException(new LidmoApiException(422, 'invalid', 'bad template'));

        $log     = $this->log(1, $this->lead(10));
        $pending = $this->pending([$log]);
        $this->subscriber->onCampaignTriggerBatchAction($pending);

        self::assertCount(0, $pending->getFailures());
        self::assertCount(1, $pending->getSuccessful());
        self::assertSame(1, $log->getMetadata()['failed']);
        self::assertStringContainsString('bad template', $log->getMetadata()['reason']);
        self::assertCount(0, $this->saved);
    }

    public function testSuspended402PassesWithError(): void
    {
        $this->client->method('sendMessage')->willThrowException(new LidmoApiException(402, 'suspended', 'account suspended'));

        $log     = $this->log(1, $this->lead(10));
        $pending = $this->pending([$log]);
        $this->subscriber->onCampaignTriggerBatchAction($pending);

        self::assertCount(0, $pending->getFailures());
        self::assertCount(1, $pending->getSuccessful());
        self::assertSame(1, $log->getMetadata()['failed']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function transientStatuses(): array
    {
        return ['500' => [500], '503' => [503], '408' => [408], '429' => [429], 'transport' => [0]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('transientStatuses')]
    public function testTransientFailsForReschedule(int $status = 503): void
    {
        $this->client->method('sendMessage')->willThrowException(new LidmoApiException($status, null, 'unavailable'));

        $log     = $this->log(1, $this->lead(10));
        $pending = $this->pending([$log]);
        $this->subscriber->onCampaignTriggerBatchAction($pending);

        self::assertCount(1, $pending->getFailures());
        self::assertCount(0, $pending->getSuccessful());
        self::assertInstanceOf(\DateInterval::class, $log->getRescheduleInterval());
        self::assertSame(15, $log->getRescheduleInterval()->i);
        self::assertCount(0, $this->saved);
    }

    public function testClientReferenceIsPerLeadEventLog(): void
    {
        $refs = [];
        $this->client->method('sendMessage')->willReturnCallback(
            function (array $p) use (&$refs): string {
                $refs[] = $p['client_reference'];

                return $p['client_reference'];
            }
        );

        $leadA = $this->lead(10);
        $leadB = $this->lead(11);
        $this->subscriber->onCampaignTriggerBatchAction($this->pending([$this->log(100, $leadA), $this->log(101, $leadB)]));
        self::assertSame(['lidmo-mautic:log_100', 'lidmo-mautic:log_101'], $refs);

        // Retry of the SAME log (new PendingEvent, same log id) -> identical reference.
        $refs = [];
        $this->subscriber->onCampaignTriggerBatchAction($this->pending([$this->log(100, $leadA)]));
        self::assertSame(['lidmo-mautic:log_100'], $refs);
    }

    public function testContactMissingMappedFieldPassesWithError(): void
    {
        $this->client->expects(self::never())->method('sendMessage');

        $log     = $this->log(1, $this->lead(10, '11987654321', null));
        $pending = $this->pending([$log]);
        $this->subscriber->onCampaignTriggerBatchAction($pending);

        self::assertCount(0, $pending->getFailures());
        self::assertCount(1, $pending->getSuccessful());
        self::assertSame(1, $log->getMetadata()['failed']);
        self::assertCount(0, $this->saved);
    }

    public function testNoPhonePassesWithError(): void
    {
        $this->client->expects(self::never())->method('sendMessage');

        $log     = $this->log(1, $this->lead(10, null));
        $pending = $this->pending([$log]);
        $this->subscriber->onCampaignTriggerBatchAction($pending);

        self::assertSame('no phone', $log->getMetadata()['reason']);
        self::assertCount(1, $pending->getSuccessful());
    }

    public function testDncContactIsSkippedWithoutSending(): void
    {
        $dnc = $this->createMock(DoNotContact::class);
        $dnc->method('isContactable')->willReturn(DNC::UNSUBSCRIBED);
        $factory = $this->createMock(LidmoClientFactory::class);
        $factory->method('create')->willReturn($this->client);
        $factory->method('defaultRegion')->willReturn('BR');
        $catalog = $this->createMock(TemplateCatalog::class);
        $catalog->method('approved')->willReturn([['name' => 'hello', 'language' => 'pt_BR', 'status' => 'APPROVED', 'components' => [['type' => 'BODY', 'text' => 'Oi {{1}}']]]]);
        $subscriber = new CampaignSendSubscriber($catalog, $factory, new MessageSender(new PhoneResolver(), new TemplatePayloadBuilder(), $this->stats, $dnc, new NullLogger()));

        $this->client->expects(self::never())->method('sendMessage');
        $log     = $this->log(1, $this->lead(10));
        $pending = $this->pending([$log]);
        $subscriber->onCampaignTriggerBatchAction($pending);

        self::assertCount(1, $pending->getSuccessful());
        self::assertSame('do not contact', $log->getMetadata()['reason']);
    }
}
