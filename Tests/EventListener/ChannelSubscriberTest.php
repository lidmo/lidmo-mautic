<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\EventListener;

use Mautic\ChannelBundle\ChannelEvents;
use Mautic\ChannelBundle\Event\ChannelEvent;
use Mautic\ChannelBundle\Model\MessageModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\ReportBundle\Model\ReportModel;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\ChannelSubscriber;
use PHPUnit\Framework\TestCase;

final class ChannelSubscriberTest extends TestCase
{
    public function testSubscribesToAddChannel(): void
    {
        $events = ChannelSubscriber::getSubscribedEvents();

        self::assertSame(['onAddChannel', 90], $events[ChannelEvents::ADD_CHANNEL]);
    }

    public function testRegistersWhatsappChannel(): void
    {
        $event = new ChannelEvent();

        (new ChannelSubscriber())->onAddChannel($event);

        $configs = $event->getChannelConfigs();
        self::assertArrayHasKey('whatsapp', $configs);
        self::assertSame('lidmo_whatsapp.send_template', $configs['whatsapp'][MessageModel::CHANNEL_FEATURE]['campaignAction']);
        self::assertSame('whatsapp_message_stats', $configs['whatsapp'][ReportModel::CHANNEL_FEATURE]['table']);
        self::assertArrayHasKey(LeadModel::CHANNEL_FEATURE, $configs['whatsapp']);
    }
}
