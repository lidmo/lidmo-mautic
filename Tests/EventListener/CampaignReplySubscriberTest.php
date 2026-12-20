<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\EventListener;

use Mautic\CampaignBundle\CampaignEvents;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\CampaignBuilderEvent;
use Mautic\CampaignBundle\Event\DecisionEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\DecisionAccessor;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\LeadBundle\Entity\Lead;
use MauticPlugin\LidmoWhatsAppBundle\Event\ReplyEvent;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\CampaignReplySubscriber;
use MauticPlugin\LidmoWhatsAppBundle\Form\Type\CampaignReplyType;
use MauticPlugin\LidmoWhatsAppBundle\LidmoWhatsAppEvents;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

final class CampaignReplySubscriberTest extends TestCase
{
    private MockObject&RealTimeExecutioner $executioner;

    private CampaignReplySubscriber $subscriber;

    protected function setUp(): void
    {
        $this->executioner = $this->createMock(RealTimeExecutioner::class);
        $this->subscriber  = new CampaignReplySubscriber($this->executioner);
    }

    public function testSubscribesToBuildReplyAndDecision(): void
    {
        $events = CampaignReplySubscriber::getSubscribedEvents();

        self::assertArrayHasKey(CampaignEvents::CAMPAIGN_ON_BUILD, $events);
        self::assertArrayHasKey(LidmoWhatsAppEvents::ON_REPLY, $events);
        self::assertArrayHasKey(LidmoWhatsAppEvents::ON_CAMPAIGN_REPLY, $events);
    }

    public function testRegistersWhatsappReplyDecision(): void
    {
        $event = new CampaignBuilderEvent($this->createMock(Translator::class));
        $this->subscriber->onCampaignBuild($event);

        $decisions = $event->getDecisions();
        self::assertArrayHasKey('whatsapp.reply', $decisions);
        self::assertSame(LidmoWhatsAppEvents::ON_CAMPAIGN_REPLY, $decisions['whatsapp.reply']['eventName']);
        self::assertSame(CampaignReplyType::class, $decisions['whatsapp.reply']['formType']);
    }

    public function testReplyEventFiresDecisionThroughRealTimeExecutioner(): void
    {
        $reply = new ReplyEvent(new Lead(), 'oi', null);

        $this->executioner->expects(self::once())->method('execute')->with('whatsapp.reply', $reply, 'whatsapp');

        $this->subscriber->onReply($reply);
    }

    private function decision(string $pattern, string $message): DecisionEvent
    {
        $event = new Event();
        $event->setCampaign(new Campaign());
        $event->setProperties(['pattern' => $pattern]);
        $log = new LeadEventLog();
        $log->setEvent($event);

        $accessor = $this->createMock(DecisionAccessor::class);

        return new DecisionEvent($accessor, $log, new ReplyEvent(new Lead(), $message, null));
    }

    public function testEmptyPatternMatchesAnyReply(): void
    {
        $d = $this->decision('', 'qualquer coisa');
        $this->subscriber->onCampaignReply($d);

        self::assertTrue($d->wasDecisionApplicable());
    }

    public function testWildcardPatternMatchesCaseInsensitively(): void
    {
        $d = $this->decision('sim*', 'SIM, quero');
        $this->subscriber->onCampaignReply($d);

        self::assertTrue($d->wasDecisionApplicable());
    }

    public function testNonMatchingPatternIsNotApplicable(): void
    {
        $d = $this->decision('sim*', 'não');
        $this->subscriber->onCampaignReply($d);

        self::assertFalse($d->wasDecisionApplicable());
    }
}
