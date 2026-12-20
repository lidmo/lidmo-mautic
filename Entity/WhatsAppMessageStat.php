<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;

class WhatsAppMessageStat
{
    public const TABLE_NAME = 'whatsapp_message_stats';

    public const STATUS_PENDING   = 'pending';
    public const STATUS_SENT      = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_READ      = 'read';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_STALE     = 'stale';

    private ?string $id = null;

    private ?WhatsAppMessage $message = null;

    private ?Lead $lead = null;

    private ?LeadList $list = null;

    private ?IpAddress $ipAddress = null;

    private ?\DateTimeInterface $dateSent = null;

    private ?string $trackingHash = null;

    private ?string $source = null;

    private ?int $sourceId = null;

    /**
     * @var array<mixed>
     */
    private array $tokens = [];

    /**
     * @var array<mixed>
     */
    private array $details = [];

    private ?bool $isFailed = false;

    private ?string $clientReference = null;

    private string $status = self::STATUS_PENDING;

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(WhatsAppMessageStatRepository::class)
            ->addIndex(['message_id', 'lead_id'], 'stat_whatsapp_search')
            ->addIndex(['tracking_hash'], 'stat_whatsapp_hash_search')
            ->addIndex(['source', 'source_id'], 'stat_whatsapp_source_search')
            ->addIndex(['is_failed'], 'stat_whatsapp_failed_search')
            ->addUniqueConstraint(['client_reference'], 'stat_whatsapp_client_reference');

        $builder->addBigIntIdField();

        $builder->createManyToOne('message', WhatsAppMessage::class)
            ->addJoinColumn('message_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->addLead(true, 'SET NULL');

        $builder->createManyToOne('list', LeadList::class)
            ->addJoinColumn('list_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->addIpAddress(true);

        $builder->createField('dateSent', 'datetime')
            ->columnName('date_sent')
            ->build();

        $builder->createField('isFailed', 'boolean')
            ->columnName('is_failed')
            ->nullable()
            ->build();

        $builder->createField('trackingHash', 'string')
            ->columnName('tracking_hash')
            ->nullable()
            ->build();

        $builder->createField('source', 'string')
            ->nullable()
            ->build();

        $builder->createField('sourceId', 'integer')
            ->columnName('source_id')
            ->nullable()
            ->build();

        $builder->createField('tokens', 'array')
            ->nullable()
            ->build();

        $builder->addField('details', Types::JSON);

        $builder->createField('clientReference', 'string')
            ->columnName('client_reference')
            ->nullable()
            ->build();

        $builder->createField('status', 'string')
            ->columnName('status')
            ->build();
    }

    public function getId(): ?string
    {
        return $this->id;
    }

    public function getMessage(): ?WhatsAppMessage
    {
        return $this->message;
    }

    public function setMessage(?WhatsAppMessage $message): static
    {
        $this->message = $message;

        return $this;
    }

    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function setLead(?Lead $lead): static
    {
        $this->lead = $lead;

        return $this;
    }

    public function getList(): ?LeadList
    {
        return $this->list;
    }

    public function setList(?LeadList $list): static
    {
        $this->list = $list;

        return $this;
    }

    public function getIpAddress(): ?IpAddress
    {
        return $this->ipAddress;
    }

    public function setIpAddress(?IpAddress $ipAddress): static
    {
        $this->ipAddress = $ipAddress;

        return $this;
    }

    public function getDateSent(): ?\DateTimeInterface
    {
        return $this->dateSent;
    }

    public function setDateSent(?\DateTimeInterface $dateSent): static
    {
        $this->dateSent = $dateSent;

        return $this;
    }

    public function getTrackingHash(): ?string
    {
        return $this->trackingHash;
    }

    public function setTrackingHash(?string $trackingHash): static
    {
        $this->trackingHash = $trackingHash;

        return $this;
    }

    public function getSource(): ?string
    {
        return $this->source;
    }

    public function setSource(?string $source): static
    {
        $this->source = $source;

        return $this;
    }

    public function getSourceId(): ?int
    {
        return $this->sourceId;
    }

    public function setSourceId(?int $sourceId): static
    {
        $this->sourceId = $sourceId;

        return $this;
    }

    /**
     * @return array<mixed>
     */
    public function getTokens(): array
    {
        return $this->tokens;
    }

    /**
     * @param array<mixed> $tokens
     */
    public function setTokens(array $tokens): static
    {
        $this->tokens = $tokens;

        return $this;
    }

    public function isFailed(): bool
    {
        return (bool) $this->isFailed;
    }

    public function setIsFailed(?bool $isFailed): static
    {
        $this->isFailed = $isFailed;

        return $this;
    }

    /**
     * @return array<mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }

    /**
     * @param array<mixed> $details
     */
    public function setDetails(array $details): static
    {
        $this->details = $details;

        return $this;
    }

    public function addDetail(string $type, mixed $detail): static
    {
        $this->details[$type][] = $detail;

        return $this;
    }

    public function getClientReference(): ?string
    {
        return $this->clientReference;
    }

    public function setClientReference(?string $clientReference): static
    {
        $this->clientReference = $clientReference;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): static
    {
        $this->status = $status;

        return $this;
    }
}
