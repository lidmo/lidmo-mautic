<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Tests\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PluginBundle\Entity\Plugin;
use Mautic\PluginBundle\Event\PluginInstallEvent;
use MauticPlugin\LidmoWhatsAppBundle\EventListener\InstallUpdateSubscriber;
use MauticPlugin\LidmoWhatsAppBundle\Exception\RetryableContactResolutionException;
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

    private function resolver(bool $createUnknown = true, ?Connection $connection = null, ?LeadModel $leadModel = null): ContactResolver
    {
        $factory = $this->createMock(LidmoClientFactory::class);
        $factory->method('defaultRegion')->willReturn('BR');
        $factory->method('createUnknownContacts')->willReturn($createUnknown);

        return new ContactResolver(
            $connection ?? $this->connection,
            $leadModel ?? static::getContainer()->get('mautic.lead.model.lead'),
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

    /** @return iterable<string, array{mixed}> */
    public static function lockNotAcquiredResults(): iterable
    {
        yield 'timeout (int)' => [0];
        yield 'timeout (string)' => ['0'];
        yield 'server error (NULL)' => [null];
        yield 'no row' => [false];
    }

    /** @dataProvider lockNotAcquiredResults */
    #[\PHPUnit\Framework\Attributes\DataProvider('lockNotAcquiredResults')]
    public function testLockNotAcquiredThrowsRetryableAndCreatesNothing(mixed $result): void
    {
        $connection = $this->createMock(Connection::class);
        // The GET_LOCK read is the only query allowed: no lookup, and no release of a lock never held.
        $connection->expects(self::once())->method('fetchOne')->with(self::stringContains('GET_LOCK'))->willReturn($result);
        $connection->expects(self::never())->method('executeQuery');

        $leadModel = $this->createMock(LeadModel::class);
        $leadModel->expects(self::never())->method('setFieldValues');
        $leadModel->expects(self::never())->method('saveEntity');

        $this->expectException(RetryableContactResolutionException::class);
        $this->resolver(true, $connection, $leadModel)->resolve('5511922221111', null, 'Locked Out');
    }

    public function testLockQueryFailureThrowsRetryableAndCreatesNothing(): void
    {
        $failure    = new \RuntimeException('server has gone away');
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willThrowException($failure);

        $leadModel = $this->createMock(LeadModel::class);
        $leadModel->expects(self::never())->method('saveEntity');

        try {
            $this->resolver(true, $connection, $leadModel)->resolve('5511922221111', null, null);
            self::fail('Expected a retryable exception when GET_LOCK cannot be run');
        } catch (RetryableContactResolutionException $e) {
            self::assertSame($failure, $e->getPrevious());
        }
    }

    /** @return iterable<string, array{int|string}> */
    public static function lockAcquiredResults(): iterable
    {
        yield 'int' => [1];
        yield 'string' => ['1'];
    }

    /** @dataProvider lockAcquiredResults */
    #[\PHPUnit\Framework\Attributes\DataProvider('lockAcquiredResults')]
    public function testLockAcquiredProceedsToCreateAndReleases(int|string $result): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(
            static fn (string $sql): mixed => str_contains($sql, 'GET_LOCK') ? $result : false
        );
        $connection->expects(self::once())->method('executeQuery')->with(self::stringContains('RELEASE_LOCK'));

        $leadModel = $this->createMock(LeadModel::class);
        $leadModel->expects(self::once())->method('saveEntity');

        $lead = $this->resolver(true, $connection, $leadModel)->resolve('5511922221111', null, 'Winner');

        self::assertTrue($lead->isNewlyCreated());
    }

    public function testContendedSenderIsRetriedAndCreatesExactlyOneContact(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('GET_LOCK requires MySQL/MariaDB.');
        }

        $from      = '5511944443333';
        $canonical = (new PhoneResolver())->toE164('+'.$from, 'BR');
        self::assertNotNull($canonical);
        $lock  = 'lidmo_wa_'.sha1($canonical); // lock is keyed on the canonical E.164, not the raw spelling
        $count = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX."leads WHERE mobile = '+5511944443333'"
        );
        $before = $count();

        // Separate server sessions: GET_LOCK is re-entrant within a single one.
        $holder = DriverManager::getConnection($this->connection->getParams());
        $waiter = DriverManager::getConnection($this->connection->getParams());
        $retry  = DriverManager::getConnection($this->connection->getParams());

        try {
            self::assertSame(1, (int) $holder->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]));

            try {
                $this->resolver(true, $waiter)->resolve($from, null, 'Contended');
                self::fail('Expected a retryable exception while another session holds the sender lock');
            } catch (RetryableContactResolutionException) {
                self::assertSame($before, $count(), 'no contact may be created without the lock');
            }

            $holder->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);

            $lead            = $this->resolver(true, $retry)->resolve($from, null, 'Contended');
            $this->created[] = (int) $lead->getId();

            self::assertSame($before + 1, $count());
        } finally {
            $holder->close();
            $waiter->close();
            $retry->close();
        }
    }

    public function testConcurrentFirstReplyAcrossSpellingsSharesLockAndCreatesOneContact(): void
    {
        if (!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            self::markTestSkipped('GET_LOCK requires MySQL/MariaDB.');
        }

        // The same Brazilian sender reaching its first reply in two spellings: with the mobile "9" and
        // without it. Both must contend on ONE lock (keyed on the canonical E.164) or they could each
        // create a contact.
        $with9     = '5511977775555';
        $without9  = '551177775555';
        $canonical = (new PhoneResolver())->toE164('+'.$with9, 'BR');
        self::assertNotNull($canonical);
        self::assertSame($canonical, (new PhoneResolver())->toE164('+'.$without9, 'BR'), 'both spellings canonicalise to one number');

        $lock  = 'lidmo_wa_'.sha1($canonical);
        $count = fn (): int => (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'leads WHERE mobile = ?',
            [$canonical]
        );
        $before = $count();

        $holder = DriverManager::getConnection($this->connection->getParams());
        $waiter = DriverManager::getConnection($this->connection->getParams());
        $retry  = DriverManager::getConnection($this->connection->getParams());

        try {
            // Hold the canonical lock, then let the OTHER spelling arrive: it must block on the same lock.
            self::assertSame(1, (int) $holder->fetchOne('SELECT GET_LOCK(?, 0)', [$lock]));

            try {
                $this->resolver(true, $waiter)->resolve($without9, null, 'Cross Spelling');
                self::fail('Expected contention: the other spelling must share the canonical lock');
            } catch (RetryableContactResolutionException) {
                self::assertSame($before, $count(), 'no contact may be created while the canonical lock is held');
            }

            $holder->fetchOne('SELECT RELEASE_LOCK(?)', [$lock]);

            $lead            = $this->resolver(true, $retry)->resolve($with9, null, 'Cross Spelling');
            $this->created[] = (int) $lead->getId();

            self::assertSame($before + 1, $count(), 'after release, exactly one contact exists for the sender');
        } finally {
            $holder->close();
            $waiter->close();
            $retry->close();
        }
    }
}
