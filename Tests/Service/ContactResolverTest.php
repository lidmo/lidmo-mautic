<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PluginBundle\Entity\Plugin;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\InstallUpdateSubscriber;
use MauticPlugin\LidmoWhatsAppBundle\Exception\UnknownContactException;
use MauticPlugin\LidmoWhatsAppBundle\Service\ContactResolver;
use MauticPlugin\LidmoWhatsAppBundle\Service\LidmoClientFactory;
use MauticPlugin\LidmoWhatsAppBundle\Service\PhoneResolver;

final class ContactResolverTest extends MauticMysqlTestCase
{
    // Ensuring the lead field runs DDL (implicit commit); a rollback wrapper cannot work, rows are cleaned manually.
    protected $useCleanupRollback = false;

    /** @var list<int> */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();
        $plugin = new Plugin();
        $plugin->setBundle('LidmoWhatsAppBundle');
        $plugin->setName('Lidmo WhatsApp');
        (new InstallUpdateSubscriber(static::getContainer()->get('mautic.lead.model.field')))
            ->onPluginChange(new PluginInstallEvent($plugin, null, null));
    }

    protected function beforeTearDown(): void
    {
        if ([] !== $this->created) {
            $this->connection->executeStatement(
                'DELETE FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE id IN ('.implode(',', $this->created).')'
            );
        }
    }

    private function resolver(bool $createUnknown = true): ContactResolver
    {
        $factory = $this->createMock(LidmoClientFactory::class);
        $factory->method('defaultRegion')->willReturn('BR');
        $factory->method('createUnknownContacts')->willReturn($createUnknown);

        return new ContactResolver(
            $this->connection,
            static::getContainer()->get('mautic.lead.model.lead'),
            new PhoneResolver(),
            $factory,
        );
    }

    /** @param array<string, string|null> $cols */
    private function insertLead(array $cols, string $modified): int
    {
        $this->connection->insert(MAUTIC_TABLE_PREFIX.'leads', $cols + [
            'date_added'    => '2026-01-01 00:00:00',
            'date_modified' => $modified,
            'points'        => 0,
            'is_published'  => 1,
        ]);
        $id            = (int) $this->connection->lastInsertId();
        $this->created[] = $id;

        return $id;
    }

    public function testResolvesByPhoneTieBreakMostRecent(): void
    {
        $older  = $this->insertLead(['mobile' => '(11) 99999-8888'], '2026-02-01 10:00:00');
        $newest = $this->insertLead(['mobile' => '+5511999998888'], '2026-03-01 10:00:00');
        $mid    = $this->insertLead(['mobile' => '11999998888'], '2026-02-15 10:00:00');
        $other  = $this->insertLead(['mobile' => '+5511911112222'], '2026-04-01 10:00:00');

        $lead = $this->resolver()->resolve('5511999998888', null, 'Ana');

        self::assertSame($newest, $lead->getId());
        self::assertNotContains($lead->getId(), [$older, $mid, $other]);
    }

    public function testResolvesBsuidByCustomField(): void
    {
        $this->insertLead(['lidmo_wa_id' => 'US.99999999'], '2026-02-01 10:00:00');
        $match = $this->insertLead(['lidmo_wa_id' => 'US.13491208655302741918'], '2026-02-01 10:00:00');

        $lead = $this->resolver()->resolve('US.13491208655302741918', 'ana_handle', 'Ana');

        self::assertSame($match, $lead->getId());
    }

    public function testCreatesUnknownWhenEnabled(): void
    {
        $lead = $this->resolver(true)->resolve('5511977776666', null, 'Maria Souza');
        $this->created[] = (int) $lead->getId();

        self::assertGreaterThan(0, $lead->getId());
        self::assertSame('Maria', $lead->getFieldValue('firstname'));
        self::assertSame('Souza', $lead->getFieldValue('lastname'));
        self::assertSame('+5511977776666', $lead->getFieldValue('mobile'));

        // second delivery of the same sender resolves the lead just created (no duplicate)
        $again = $this->resolver(true)->resolve('5511977776666', null, 'Maria Souza');
        self::assertSame($lead->getId(), $again->getId());
    }

    public function testRepeatedUnknownResolveCreatesExactlyOneContact(): void
    {
        $before = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX."leads WHERE mobile = '+5511933334444'"
        );

        $a = $this->resolver(true)->resolve('5511933334444', null, 'Dup Test');
        $b = $this->resolver(true)->resolve('5511933334444', null, 'Dup Test');
        $this->created[] = (int) $a->getId();

        self::assertSame($a->getId(), $b->getId());
        $after = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX."leads WHERE mobile = '+5511933334444'"
        );
        self::assertSame($before + 1, $after, 'find-or-create under the sender lock must insert exactly one contact');
    }

    public function testCreatesUnknownBsuidContactWithWaId(): void
    {
        $lead = $this->resolver(true)->resolve('BR.5550001', 'zé', null);
        $this->created[] = (int) $lead->getId();

        self::assertSame('BR.5550001', $lead->getFieldValue('lidmo_wa_id'));
        self::assertEmpty($lead->getFieldValue('mobile'));
    }

    public function testDoesNotCreateWhenDisabled(): void
    {
        $before = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'leads');

        try {
            $this->resolver(false)->resolve('5511966665555', null, 'Nobody');
            self::fail('Expected exception when contact is unknown and creation is disabled');
        } catch (UnknownContactException $e) {
            self::assertStringContainsString('unknown', strtolower($e->getMessage()));
        }

        self::assertSame($before, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'leads'));
    }

    public function testResolvedTypeIsLead(): void
    {
        $id = $this->insertLead(['mobile' => '+5511955554444'], '2026-02-01 10:00:00');

        self::assertInstanceOf(Lead::class, $this->resolver()->resolve('5511955554444', null, null));
        self::assertSame($id, $this->resolver()->resolve('5511955554444', null, null)->getId());
    }

    public function testBrazilInboundWithoutNineMatchesStoredWithNine(): void
    {
        $id = $this->insertLead(['mobile' => '+5511999998888'], '2026-02-01 10:00:00');

        // Meta delivered the wa_id without the mobile 9
        self::assertSame($id, $this->resolver()->resolve('551199998888', null, null)->getId());
    }

    public function testBrazilInboundWithNineMatchesStoredWithoutNine(): void
    {
        $id = $this->insertLead(['mobile' => '1199998888'], '2026-02-01 10:00:00');

        self::assertSame($id, $this->resolver()->resolve('5511999998888', null, null)->getId());
    }

    public function testBrazilWithoutNineUnknownCreatesCanonicalWithNine(): void
    {
        $lead = $this->resolver(true)->resolve('551188887777', null, 'Joao');
        $this->created[] = (int) $lead->getId();

        self::assertSame('+5511988887777', $lead->getFieldValue('mobile'));
    }
}
