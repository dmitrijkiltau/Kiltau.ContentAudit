<?php

declare(strict_types=1);

namespace Neos\Flow\Persistence\Doctrine\Migrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What editors decide in the content audit module
 */
final class Version20261230200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the tables of Kiltau.ContentAudit';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration can only be executed on MySQL or MariaDB.');

        $this->addSql(<<<'SQL'
            CREATE TABLE kiltau_contentaudit_decision (
                content_repository_id VARCHAR(16) NOT NULL,
                node_aggregate_id VARCHAR(64) NOT NULL,
                dimension_hash VARBINARY(32) NOT NULL,
                finding VARCHAR(255) NOT NULL,
                cause_hash VARCHAR(64) NOT NULL,
                user_id VARCHAR(64) NOT NULL,
                decided_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                PRIMARY KEY (content_repository_id, node_aggregate_id, dimension_hash, finding)
            ) DEFAULT CHARACTER SET ascii COLLATE `ascii_bin` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE kiltau_contentaudit_page (
                content_repository_id VARCHAR(16) NOT NULL,
                node_aggregate_id VARCHAR(64) NOT NULL,
                owner_user_id VARCHAR(64) DEFAULT NULL,
                interval_months SMALLINT UNSIGNED DEFAULT NULL,
                PRIMARY KEY (content_repository_id, node_aggregate_id)
            ) DEFAULT CHARACTER SET ascii COLLATE `ascii_bin` ENGINE = InnoDB
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform, 'Migration can only be executed on MySQL or MariaDB.');

        $this->addSql('DROP TABLE kiltau_contentaudit_decision');
        $this->addSql('DROP TABLE kiltau_contentaudit_page');
    }
}
