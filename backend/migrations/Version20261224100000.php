<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-194 (Batch 02) — postes libres récurrents, sans chirurgien.
 *
 * Purement additive, aucune ligne existante modifiée :
 * - nouvelle table `free_schedule_post` ;
 * - `released_operating_room_slot` (« Salles disponibles ») :
 *   - `source` VARCHAR(24) NOT NULL DEFAULT 'ABSENCE_RELEASE' : toutes les lignes existantes sont
 *     des salles libérées par absence, ce que la valeur par défaut leur donne ;
 *   - `free_post_id` (FK RESTRICT, nullable), `withdrawn_at`, `withdrawn_reason` (nullables) ;
 *   - `post_id` devient nullable (NULL pour une occurrence de poste libre ; aucune ligne existante
 *     n'a NULL) ;
 *   - UNIQUE `(free_post_id, occurrence_date)` : identité d'une occurrence de poste libre,
 *     matérialisation idempotente.
 *
 * Rollback (D-187) : le code antérieur à D-194 ne sait pas lire une ligne `post_id` NULL (propriété
 * `int` non nullable) ni le statut WITHDRAWN. Tant qu'aucune occurrence de poste libre n'a été
 * écrite, le code antérieur reste compatible (il ignore les nouvelles colonnes). Dès la première
 * écriture, un repli exige la release compatible préparée avec ce lot (voir D-194). `down` supprime
 * les occurrences de postes libres puis les colonnes et la table : il efface donc ces données.
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-194 — free_schedule_post + released_operating_room_slot.source / free_post_id / withdrawn_*, post_id nullable (additif).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE free_schedule_post (
                id INT AUTO_INCREMENT NOT NULL,
                site_id INT NOT NULL,
                created_by_id INT NOT NULL,
                title VARCHAR(120) NOT NULL,
                type VARCHAR(20) NOT NULL,
                period VARCHAR(12) NOT NULL,
                start_time TIME NOT NULL COMMENT '(DC2Type:time_immutable)',
                end_time TIME NOT NULL COMMENT '(DC2Type:time_immutable)',
                start_date DATE NOT NULL COMMENT '(DC2Type:date_immutable)',
                end_date DATE DEFAULT NULL COMMENT '(DC2Type:date_immutable)',
                status VARCHAR(16) NOT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                recurrence_frequency VARCHAR(10) NOT NULL,
                recurrence_interval SMALLINT NOT NULL,
                recurrence_weekdays JSON NOT NULL,
                recurrence_anchor_date DATE NOT NULL COMMENT '(DC2Type:date_immutable)',
                recurrence_month_weeks JSON NOT NULL,
                recurrence_week_pattern VARCHAR(16) DEFAULT NULL,
                INDEX idx_free_post_site_status (site_id, status),
                INDEX IDX_FREE_POST_CREATED_BY (created_by_id),
                PRIMARY KEY(id),
                CONSTRAINT FK_FREE_POST_SITE FOREIGN KEY (site_id) REFERENCES hospital (id),
                CONSTRAINT FK_FREE_POST_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES `user` (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);

        $this->addSql("ALTER TABLE released_operating_room_slot ADD source VARCHAR(24) DEFAULT 'ABSENCE_RELEASE' NOT NULL, ADD free_post_id INT DEFAULT NULL, ADD withdrawn_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', ADD withdrawn_reason VARCHAR(32) DEFAULT NULL, MODIFY post_id INT DEFAULT NULL");
        $this->addSql('ALTER TABLE released_operating_room_slot ADD CONSTRAINT FK_SLOT_FREE_POST FOREIGN KEY (free_post_id) REFERENCES free_schedule_post (id) ON DELETE RESTRICT');
        $this->addSql('CREATE UNIQUE INDEX uniq_slot_free_post_date ON released_operating_room_slot (free_post_id, occurrence_date)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM released_operating_room_slot WHERE source = 'FREE_POST'");
        $this->addSql('ALTER TABLE released_operating_room_slot DROP FOREIGN KEY FK_SLOT_FREE_POST');
        $this->addSql('DROP INDEX uniq_slot_free_post_date ON released_operating_room_slot');
        $this->addSql('ALTER TABLE released_operating_room_slot DROP source, DROP free_post_id, DROP withdrawn_at, DROP withdrawn_reason, MODIFY post_id INT NOT NULL');
        $this->addSql('DROP TABLE free_schedule_post');
    }
}
