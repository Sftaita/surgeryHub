<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-195 — semaines ISO paires / impaires distinctes de l'alternance stricte.
 *
 * Une seule colonne additive, nullable : `surgeon_schedule_post.recurrence_week_pattern`
 * (EVERY_WEEK | ISO_EVEN | ISO_ODD | ALTERNATING). Aucune donnée modifiée : toutes les lignes
 * existantes gardent NULL, c'est-à-dire exactement le comportement historique (intervalle 1 =
 * chaque semaine, intervalle ≥ 2 = alternance depuis la date de référence).
 *
 * La classification des postes construits avec les anciens modèles « Semaines paires /
 * impaires » est une étape séparée, explicite et vérifiable :
 * `app:recurrence:classify-week-pattern` (vérification sans --apply, --apply --post=<id>,
 * --revert --post=<id>).
 *
 * Rollback : code seul, sans `down` — le code antérieur ignore la colonne. `down` (si
 * indispensable) supprime la colonne : les postes classés retombent dans l'interprétation
 * historique de leur intervalle et de leur date de référence (voir D-195 pour la date de
 * référence de compatibilité écrite par la classification) — exécuter d'abord
 * `--revert` sur les postes classés pour retrouver exactement l'état antérieur.
 */
final class Version20261207100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-195 — surgeon_schedule_post.recurrence_week_pattern (ISO paires / impaires, alternance), nullable, aucune donnée modifiée.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE surgeon_schedule_post ADD recurrence_week_pattern VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE surgeon_schedule_post DROP recurrence_week_pattern');
    }
}
