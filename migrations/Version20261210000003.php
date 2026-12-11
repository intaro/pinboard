<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Associate saved timers with their exact request snapshot';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ipm_req_time_details ADD snapshot_generation BIGINT UNSIGNED DEFAULT NULL, ADD snapshot_instance CHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE ipm_timer ADD snapshot_id BIGINT DEFAULT NULL, ADD snapshot_tag_id INT DEFAULT NULL, ADD snapshot_tag_count INT DEFAULT NULL, ADD snapshot_ru_utime FLOAT DEFAULT NULL, ADD snapshot_ru_stime FLOAT DEFAULT NULL, ADD UNIQUE INDEX idx_ipm_timer_snapshot (snapshot_id, timer_id, snapshot_tag_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ipm_timer DROP INDEX idx_ipm_timer_snapshot, DROP snapshot_id, DROP snapshot_tag_id, DROP snapshot_tag_count, DROP snapshot_ru_utime, DROP snapshot_ru_stime');
        $this->addSql('ALTER TABLE ipm_req_time_details DROP snapshot_generation, DROP snapshot_instance');
    }
}
