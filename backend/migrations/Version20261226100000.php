<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-194 (Batch 03) — réservation ferme d'un poste libre (D-2).
 *
 * Purement additive, aucune ligne existante modifiée :
 * - nouvelle table `room_reservation_cancellation_request` (demande d'annulation motivée, décision
 *   d'un manager), UNIQUE `pending_slot_id` : une seule demande en attente par salle ;
 * - UNIQUE `takeover_mission_id` sur `released_operating_room_slot` : une mission ne porte jamais
 *   deux réservations (garantie en base en plus du verrou de la reprise). Les doublons y sont
 *   impossibles par construction (mission créée sous le verrou de la salle) ; la migration le vérifie
 *   et s'arrête sans rien modifier si ce n'était pas le cas.
 *
 * Rollback : le code antérieur ignore la table et l'index (aucune lecture). `down` supprime la table
 * (donc l'historique des demandes) et l'index.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-194 Batch 03 — room_reservation_cancellation_request + UNIQUE released_operating_room_slot.takeover_mission_id (additif).';
    }

    public function preUp(Schema $schema): void
    {
        $duplicates = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT takeover_mission_id FROM released_operating_room_slot WHERE takeover_mission_id IS NOT NULL GROUP BY takeover_mission_id HAVING COUNT(*) > 1) d'
        );
        $this->abortIf($duplicates > 0, sprintf('%d mission(s) portent plusieurs salles reprises : à examiner avant cette migration (aucune modification faite).', $duplicates));
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE room_reservation_cancellation_request (
                id INT AUTO_INCREMENT NOT NULL,
                slot_id INT NOT NULL,
                mission_id INT DEFAULT NULL,
                requested_by_id INT NOT NULL,
                decided_by_id INT DEFAULT NULL,
                reason LONGTEXT NOT NULL,
                status VARCHAR(16) NOT NULL,
                pending_slot_id INT DEFAULT NULL,
                decided_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                decision_comment LONGTEXT DEFAULT NULL,
                reopen_room TINYINT(1) DEFAULT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                UNIQUE INDEX uniq_room_cancel_pending_slot (pending_slot_id),
                INDEX idx_room_cancel_status_created (status, created_at),
                INDEX IDX_ROOM_CANCEL_SLOT (slot_id),
                INDEX IDX_ROOM_CANCEL_MISSION (mission_id),
                INDEX IDX_ROOM_CANCEL_REQUESTED_BY (requested_by_id),
                INDEX IDX_ROOM_CANCEL_DECIDED_BY (decided_by_id),
                PRIMARY KEY(id),
                CONSTRAINT FK_ROOM_CANCEL_SLOT FOREIGN KEY (slot_id) REFERENCES released_operating_room_slot (id) ON DELETE RESTRICT,
                CONSTRAINT FK_ROOM_CANCEL_MISSION FOREIGN KEY (mission_id) REFERENCES mission (id) ON DELETE SET NULL,
                CONSTRAINT FK_ROOM_CANCEL_REQUESTED_BY FOREIGN KEY (requested_by_id) REFERENCES `user` (id),
                CONSTRAINT FK_ROOM_CANCEL_DECIDED_BY FOREIGN KEY (decided_by_id) REFERENCES `user` (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        // The unique index also serves the FK, so the plain one it replaces can go (created first).
        $this->addSql('CREATE UNIQUE INDEX uniq_slot_takeover_mission ON released_operating_room_slot (takeover_mission_id)');
        $this->addSql('DROP INDEX IDX_RELEASED_SLOT_TAKEOVER_MISSION ON released_operating_room_slot');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IDX_RELEASED_SLOT_TAKEOVER_MISSION ON released_operating_room_slot (takeover_mission_id)');
        $this->addSql('DROP INDEX uniq_slot_takeover_mission ON released_operating_room_slot');
        $this->addSql('DROP TABLE room_reservation_cancellation_request');
    }
}
