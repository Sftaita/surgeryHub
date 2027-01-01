<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-199 (BL-005) — compteurs de tentatives de connexion. Purement additive ; le code antérieur ignore la table.
 * Aucune adresse e-mail ni IP : seulement des empreintes (HMAC), supprimées après 24 h sans tentative.
 */
final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-199 — auth_throttle : compteurs de tentatives de connexion (additif).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE auth_throttle (bucket VARCHAR(80) NOT NULL, attempts INT NOT NULL, last_attempt_at DATETIME NOT NULL COMMENT \'(DC2Type:datetime_immutable)\', blocked_until DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', INDEX idx_auth_throttle_last_attempt (last_attempt_at), PRIMARY KEY(bucket)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE auth_throttle');
    }
}
