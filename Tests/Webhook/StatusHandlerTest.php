<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Webhook;

use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStat;
use MauticPlugin\LidmoWhatsAppBundle\Entity\WhatsAppMessageStatRepository;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Webhook\StatusHandler;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class StatusHandlerTest extends TestCase
{
    /** @var WhatsAppMessageStatRepository&MockObject */
    private WhatsAppMessageStatRepository $stats;

    /** @var DoNotContact&MockObject */
    private DoNotContact $dnc;

    private StatusHandler $handler;

    /** @var list<string> */
    private array $bounceCodes = ['131026'];

    protected function setUp(): void
    {
        $this->stats = $this->createMock(WhatsAppMessageStatRepository::class);
        $this->dnc   = $this->createMock(DoNotContact::class);
        $factory     = $this->createMock(LidmoClientFactory::class);
        $factory->method('hardBounceCodes')->willReturnCallback(fn (): array => $this->bounceCodes);
        $this->handler = new StatusHandler($this->stats, $this->dnc, $factory, new NullLogger());
    }

    private function stat(string $status): WhatsAppMessageStat
    {
        $stat = new WhatsAppMessageStat();
        $stat->setLead(new Lead());
        $stat->setStatus($status);
        $this->stats->method('findOneByClientReference')->with('ref-1')->willReturn($stat);

        return $stat;
    }

    /** @return array<string, mixed> */
    private function event(string $status, ?string $errorCode = null): array
    {
        $data = ['provider_message_id' => 'wamid.1', 'status' => $status, 'client_reference' => 'ref-1'];
        if (null !== $errorCode) {
            $data['error_code'] = $errorCode;
        }

        return ['id' => 'e1', 'type' => 'message.status', 'data' => $data];
    }

    public function testSupportsOnlyMessageStatus(): void
    {
        self::assertTrue($this->handler->supports('message.status'));
        self::assertFalse($this->handler->supports('message.received'));
    }

    public function testAdvancesStatusMonotonically(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_SENT);

        $this->handler->handle($this->event('delivered'));
        self::assertSame('delivered', $stat->getStatus());

        $this->handler->handle($this->event('sent')); // late, out of order
        self::assertSame('delivered', $stat->getStatus());

        $this->handler->handle($this->event('delivered')); // replay is idempotent
        self::assertSame('delivered', $stat->getStatus());

        $this->handler->handle($this->event('read'));
        self::assertSame('read', $stat->getStatus());

        $this->handler->handle($this->event('delivered'));
        self::assertSame('read', $stat->getStatus());
        self::assertFalse($stat->isFailed());
    }

    public function testFailedHardAddsDncAndMarksFailed(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_SENT);
        $this->dnc->expects(self::once())->method('addDncForContact')
            ->with($stat->getLead(), 'whatsapp', DNC::BOUNCED, self::isType('string'));

        $this->handler->handle($this->event('failed', '131026'));
        self::assertTrue($stat->isFailed());
        self::assertSame('failed', $stat->getStatus());

        // replay: terminal, no second DNC (expects once above)
        $this->handler->handle($this->event('failed', '131026'));
    }

    public function testFailed131021RecordsFailureButDoesNotBounce(): void
    {
        // 131021 (sender/recipient identical) is a sender-config error: record the failure, never DNC.
        $stat = $this->stat(WhatsAppMessageStat::STATUS_SENT);
        $this->dnc->expects(self::never())->method('addDncForContact');

        $this->handler->handle($this->event('failed', '131021'));
        self::assertTrue($stat->isFailed());
        self::assertSame('failed', $stat->getStatus());
    }

    public function testAdminConfiguredCodeAddsDnc(): void
    {
        $this->bounceCodes = ['131021']; // admin opts to treat 131021 as permanent
        $stat              = $this->stat(WhatsAppMessageStat::STATUS_SENT);
        $this->dnc->expects(self::once())->method('addDncForContact')
            ->with($stat->getLead(), 'whatsapp', DNC::BOUNCED, self::isType('string'));

        $this->handler->handle($this->event('failed', '131021'));
        self::assertTrue($stat->isFailed());
    }

    public function testEmptyDefaultAddsNoDncButRecordsFailure(): void
    {
        $this->bounceCodes = []; // opt-in default: no codes configured, so no automatic DNC
        $stat              = $this->stat(WhatsAppMessageStat::STATUS_SENT);
        $this->dnc->expects(self::never())->method('addDncForContact');
        // The failed send is persisted even when no DNC is applied.
        $this->stats->expects(self::once())->method('saveEntity')->with($stat);

        $this->handler->handle($this->event('failed', '131026'));
        self::assertTrue($stat->isFailed());
        self::assertSame('failed', $stat->getStatus());
    }

    public function testFailedTransientMarksFailedWithoutDnc(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_PENDING);
        $this->dnc->expects(self::never())->method('addDncForContact');

        $this->handler->handle($this->event('failed', '131048'));
        self::assertTrue($stat->isFailed());
        self::assertSame('failed', $stat->getStatus());
    }

    public function testFailedDoesNotOverrideDelivered(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_DELIVERED);
        $this->dnc->expects(self::never())->method('addDncForContact');

        $this->handler->handle($this->event('failed', '131026'));
        self::assertSame('delivered', $stat->getStatus());
        self::assertFalse($stat->isFailed());
    }

    public function testFailedIsTerminalAgainstLaterSuccess(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_FAILED);
        $stat->setIsFailed(true);

        $this->handler->handle($this->event('delivered'));
        self::assertSame('failed', $stat->getStatus());
    }

    public function testStaleStatAdvancesOnLateDelivered(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_STALE);

        $this->handler->handle($this->event('delivered'));
        self::assertSame('delivered', $stat->getStatus());
    }

    public function testStaleStatLateHardFailureAddsDnc(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_STALE);
        $this->dnc->expects(self::once())->method('addDncForContact')
            ->with($stat->getLead(), 'whatsapp', DNC::BOUNCED, self::isType('string'));

        $this->handler->handle($this->event('failed', '131026'));
        self::assertSame('failed', $stat->getStatus());
        self::assertTrue($stat->isFailed());
    }

    public function testStaleStatIsNotRegressedByPendingEvent(): void
    {
        $stat = $this->stat(WhatsAppMessageStat::STATUS_STALE);

        $this->handler->handle($this->event('pending'));
        self::assertSame('stale', $stat->getStatus());
    }

    public function testUnknownClientReferenceIsIgnoredNotCreated(): void
    {
        $this->stats->method('findOneByClientReference')->willReturn(null);
        $this->stats->expects(self::never())->method('saveEntity');
        $this->dnc->expects(self::never())->method('addDncForContact');

        $this->handler->handle($this->event('failed', '131026'));
        $this->handler->handle(['type' => 'message.status', 'data' => ['status' => 'sent']]); // no reference at all
    }
}
