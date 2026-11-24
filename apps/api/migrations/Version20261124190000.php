<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261124190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Expose live Booking occupancy as a read-only relation for Catalog filtering';
    }

    public function up(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql(<<<'SQL'
            CREATE VIEW public.booking_active_occupancy AS
            SELECT event_id, count(*) AS used
            FROM public.booking_registration
            WHERE status IN ('held', 'confirmed')
            GROUP BY event_id
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->prepareDdl();
        $this->addSql('DROP VIEW IF EXISTS public.booking_active_occupancy');
    }

    private function prepareDdl(): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL required.');
        $this->addSql("SET LOCAL lock_timeout = '3s'");
        $this->addSql("SET LOCAL statement_timeout = '10s'");
    }
}
