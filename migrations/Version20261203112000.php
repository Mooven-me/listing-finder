<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203112000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add dedicated 24-hour LeBonCoin cron columns on cron_task and upgrade default 30-minute intervals to 6 hours (360 minutes).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cron_task ADD leboncoin_last_run_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE cron_task ADD leboncoin_next_run_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE cron_task ADD leboncoin_run_count INT DEFAULT 0 NOT NULL');

        $this->addSql("UPDATE cron_task ct SET leboncoin_last_run_at = COALESCE(ct.last_run_at, ct.created_at), leboncoin_next_run_at = COALESCE(ct.last_run_at, ct.created_at) + INTERVAL '24 hours', leboncoin_run_count = 1 FROM search_request sr WHERE ct.search_request_id = sr.id AND jsonb_exists(sr.enabled_providers::jsonb, 'leboncoin')");
        $this->addSql("UPDATE cron_task SET interval_minutes = 360, next_run_at = COALESCE(last_run_at, created_at) + INTERVAL '6 hours' WHERE interval_minutes = 30");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE cron_task DROP leboncoin_last_run_at');
        $this->addSql('ALTER TABLE cron_task DROP leboncoin_next_run_at');
        $this->addSql('ALTER TABLE cron_task DROP leboncoin_run_count');
    }
}
