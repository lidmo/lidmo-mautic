<?php

declare(strict_types=1);

namespace MauticPlugin\LidmoWhatsAppBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;

final class Version_1_0_0 extends AbstractMigration
{
    private const MESSAGES = 'whatsapp_messages';
    private const STATS    = 'whatsapp_message_stats';

    protected function isApplicable(Schema $schema): bool
    {
        return !$schema->hasTable($this->concatPrefix(self::STATS));
    }

    protected function up(): void
    {
        $messages = $this->concatPrefix(self::MESSAGES);
        $stats    = $this->concatPrefix(self::STATS);

        $this->addSql("
            CREATE TABLE IF NOT EXISTS `{$messages}` (
                `id` INT UNSIGNED AUTO_INCREMENT NOT NULL,
                `name` VARCHAR(191) NOT NULL,
                `template` VARCHAR(191) DEFAULT NULL,
                PRIMARY KEY(`id`)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        ");

        $this->addSql("
            CREATE TABLE `{$stats}` (
                `id` BIGINT UNSIGNED AUTO_INCREMENT NOT NULL,
                `message_id` INT UNSIGNED DEFAULT NULL,
                `lead_id` BIGINT UNSIGNED DEFAULT NULL,
                `list_id` INT UNSIGNED DEFAULT NULL,
                `ip_id` INT UNSIGNED DEFAULT NULL,
                `date_sent` DATETIME NOT NULL,
                `is_failed` TINYINT(1) DEFAULT NULL,
                `tracking_hash` VARCHAR(191) DEFAULT NULL,
                `source` VARCHAR(191) DEFAULT NULL,
                `source_id` INT DEFAULT NULL,
                `tokens` LONGTEXT DEFAULT NULL COMMENT '(DC2Type:array)',
                `details` JSON NOT NULL,
                `client_reference` VARCHAR(191) DEFAULT NULL,
                `status` VARCHAR(191) NOT NULL,
                PRIMARY KEY(`id`)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        ");

        $this->addSql("CREATE INDEX {$this->concatPrefix('stat_whatsapp_search')} ON `{$stats}` (message_id, lead_id)");
        $this->addSql("CREATE INDEX {$this->concatPrefix('stat_whatsapp_hash_search')} ON `{$stats}` (tracking_hash)");
        $this->addSql("CREATE INDEX {$this->concatPrefix('stat_whatsapp_source_search')} ON `{$stats}` (source, source_id)");
        $this->addSql("CREATE INDEX {$this->concatPrefix('stat_whatsapp_failed_search')} ON `{$stats}` (is_failed)");
        $this->addSql("CREATE UNIQUE INDEX {$this->concatPrefix('stat_whatsapp_client_reference')} ON `{$stats}` (client_reference)");

        $this->addSql($this->generateAlterTableForeignKeyStatement(self::STATS, ['message_id'], self::MESSAGES, ['id'], 'ON DELETE SET NULL'));
        $this->addSql($this->generateAlterTableForeignKeyStatement(self::STATS, ['lead_id'], 'leads', ['id'], 'ON DELETE SET NULL'));
        $this->addSql($this->generateAlterTableForeignKeyStatement(self::STATS, ['list_id'], 'lead_lists', ['id'], 'ON DELETE SET NULL'));
        $this->addSql($this->generateAlterTableForeignKeyStatement(self::STATS, ['ip_id'], 'ip_addresses', ['id'], 'ON DELETE SET NULL'));
    }
}
