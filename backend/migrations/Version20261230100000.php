<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-198 — éditeur de construction du planning. Purement additive, aucune ligne modifiée :
 * - `mission.planning_adjustment` : ce qu'un manager a ajusté sur cette mission pendant la
 *   construction (ajout manuel, ou valeurs initiales d'une occurrence modifiée) ;
 * - `planning_version.removed_occurrences` : occurrences de postes retirées à la main du brouillon.
 *
 * Rollback : le code antérieur ignore les deux colonnes. `down` perd ces repères, jamais une mission.
 */
final class Version20261230100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-198 — mission.planning_adjustment, planning_version.removed_occurrences (additif).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission ADD planning_adjustment JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE planning_version ADD removed_occurrences JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mission DROP planning_adjustment');
        $this->addSql('ALTER TABLE planning_version DROP removed_occurrences');
    }
}
