<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * BL-142 (phase B) — écritures d'encodage déjà appliquées, pour ne jamais enregistrer deux fois une saisie renvoyée.
 * Purement additive ; le code antérieur ignore la table. Aucun contenu d'encodage : une empreinte et des identifiants.
 */
final class Version20270102110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'BL-142 phase B — client_operation : écritures d\'encodage déjà appliquées (additif).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE client_operation (id CHAR(36) NOT NULL, user_id INT NOT NULL, mission_id INT NOT NULL, fingerprint CHAR(64) NOT NULL, result_id INT DEFAULT NULL, created_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_client_operation_created (created_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE client_operation');
    }
}
