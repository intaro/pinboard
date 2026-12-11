<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create Pinba virtual tables for atomic MCP request and timer snapshots';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE mcp_request (id INT NOT NULL DEFAULT 0, hostname VARCHAR(64), req_count INT, server_name VARCHAR(64), script_name VARCHAR(128), doc_size FLOAT, mem_peak_usage FLOAT, req_time FLOAT, ru_utime FLOAT, ru_stime FLOAT, timers_cnt INT, status INT, memory_footprint FLOAT, `schema` VARCHAR(16), tags_cnt INT, tags VARCHAR(1024), `timestamp` INT, generation BIGINT UNSIGNED, instance CHAR(32), PRIMARY KEY (id)) ENGINE=PINBA DEFAULT CHARSET=latin1 COMMENT='request'");
        $this->addSql("CREATE TABLE mcp_timertag (timer_id INT NOT NULL, tag_id INT NOT NULL, value VARCHAR(64), request_id BIGINT UNSIGNED, generation BIGINT UNSIGNED, server_name VARCHAR(64), hostname VARCHAR(64), `timestamp` INT, timer_value FLOAT, hit_count INT, tag_name VARCHAR(255), instance CHAR(32), ru_utime FLOAT, ru_stime FLOAT, tag_count INT, KEY (timer_id)) ENGINE=PINBA DEFAULT CHARSET=latin1 COMMENT='timertag'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE mcp_timertag');
        $this->addSql('DROP TABLE mcp_request');
    }
}
