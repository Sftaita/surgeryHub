<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-194 (lot 04) — préaffectations, délai de libération par poste libre (J-14 par défaut) et annonce des postes libres
 * par site (activée par défaut). Purement additive.
 */
final class Version20270102120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-194 lot 04 — préaffectations sur les postes libres (additif).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE free_post_preassignment (id INT AUTO_INCREMENT NOT NULL, occurrence_id INT NOT NULL, instrumentist_id INT NOT NULL, offered_by_id INT NOT NULL, ended_by_id INT DEFAULT NULL, mission_id INT DEFAULT NULL, offer_ref VARCHAR(36) NOT NULL, offered_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', respond_by DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', release_on DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', status VARCHAR(16) NOT NULL, live_occurrence_id INT DEFAULT NULL, responded_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', ended_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', end_reason VARCHAR(32) DEFAULT NULL, INDEX idx_preassignment_occurrence (occurrence_id), INDEX idx_preassignment_offered_by (offered_by_id), INDEX idx_preassignment_ended_by (ended_by_id), INDEX idx_preassignment_person_status (instrumentist_id, status), INDEX idx_preassignment_status_release (status, release_on), UNIQUE INDEX uniq_preassignment_live_occurrence (live_occurrence_id), UNIQUE INDEX uniq_preassignment_mission (mission_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE free_post_preassignment ADD CONSTRAINT fk_preassignment_occurrence FOREIGN KEY (occurrence_id) REFERENCES released_operating_room_slot (id) ON DELETE RESTRICT, ADD CONSTRAINT fk_preassignment_instrumentist FOREIGN KEY (instrumentist_id) REFERENCES user (id) ON DELETE RESTRICT, ADD CONSTRAINT fk_preassignment_offered_by FOREIGN KEY (offered_by_id) REFERENCES user (id) ON DELETE RESTRICT, ADD CONSTRAINT fk_preassignment_ended_by FOREIGN KEY (ended_by_id) REFERENCES user (id) ON DELETE SET NULL, ADD CONSTRAINT fk_preassignment_mission FOREIGN KEY (mission_id) REFERENCES mission (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE free_schedule_post ADD release_lead_days SMALLINT DEFAULT 14 NOT NULL');
        $this->addSql('ALTER TABLE absence_communication_site_config ADD announce_free_posts TINYINT(1) DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE free_post_preassignment');
        $this->addSql('ALTER TABLE free_schedule_post DROP release_lead_days');
        $this->addSql('ALTER TABLE absence_communication_site_config DROP announce_free_posts');
    }
}
