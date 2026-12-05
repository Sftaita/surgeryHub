<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * D-192 — supprimer une intervention ou un matériel mal encodé sans jamais toucher à l'historique
 * financier (incident #1151, issue #96).
 *
 * 1. Trois colonnes additives, sans clé étrangère : `source_mission_intervention_id` et
 *    `source_material_line_id` — l'identifiant d'origine, conservé quand la référence de
 *    navigation est libérée — et `source_intervention_type_id` (lignes de matériel : type de
 *    l'intervention de rattachement, pour les statistiques par intervention).
 * 2. Recopie des valeurs ACTUELLES de la référence (valeurs exactes, jamais reconstruites depuis
 *    le catalogue) dans ces colonnes, pour toutes les lignes existantes.
 * 3. Les deux clés étrangères `fk_fcl_mission_intervention` / `fk_fcl_material_line` passent de
 *    NO ACTION à ON DELETE SET NULL (colonnes déjà nullables) : la suppression d'une intervention
 *    ou d'un matériel libère la référence d'une ligne historique au lieu d'échouer (MySQL 1451).
 *
 * Aucune ligne supprimée, aucun montant ni snapshot réécrit. Les règles d'interdiction
 * (calcul verrouillé, facture, relevé, calcul approuvé actif) sont appliquées par
 * EncodingDeletionService avant toute suppression.
 *
 * Rollback recommandé : code seul (`deploy/deploy.sh rollback <sha>`), SANS exécuter down — le
 * code précédent ignore ces colonnes (nullables) et ses lectures des lignes financières sont déjà
 * protégées contre une référence nulle ; le schéma reste celui-ci.
 * down (seulement si indispensable) : les clés étrangères repassent en NO ACTION — compatible
 * avec des références devenues NULL (NULL ne viole aucune contrainte) — et les colonnes source
 * sont supprimées : on perd alors l'identifiant d'origine des lignes dont la source a été
 * supprimée (montants, libellés et snapshot restent intacts). Exporter ces colonnes avant.
 */
final class Version20261204150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'D-192 — financial_calculation_line : identifiants source conservés + références intervention / matériel ON DELETE SET NULL.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_calculation_line ADD source_mission_intervention_id INT DEFAULT NULL, ADD source_material_line_id INT DEFAULT NULL, ADD source_intervention_type_id INT DEFAULT NULL');
        $this->addSql('UPDATE financial_calculation_line SET source_mission_intervention_id = mission_intervention_id WHERE mission_intervention_id IS NOT NULL');
        $this->addSql('UPDATE financial_calculation_line SET source_material_line_id = material_line_id WHERE material_line_id IS NOT NULL');
        $this->addSql('UPDATE financial_calculation_line fcl JOIN material_line ml ON ml.id = fcl.material_line_id JOIN mission_intervention mi ON mi.id = ml.mission_intervention_id
            SET fcl.source_intervention_type_id = mi.intervention_type_id');
        $this->addSql('ALTER TABLE financial_calculation_line DROP FOREIGN KEY fk_fcl_mission_intervention');
        $this->addSql('ALTER TABLE financial_calculation_line DROP FOREIGN KEY fk_fcl_material_line');
        $this->addSql('ALTER TABLE financial_calculation_line ADD CONSTRAINT fk_fcl_mission_intervention FOREIGN KEY (mission_intervention_id) REFERENCES mission_intervention (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE financial_calculation_line ADD CONSTRAINT fk_fcl_material_line FOREIGN KEY (material_line_id) REFERENCES material_line (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE financial_calculation_line DROP FOREIGN KEY fk_fcl_mission_intervention');
        $this->addSql('ALTER TABLE financial_calculation_line DROP FOREIGN KEY fk_fcl_material_line');
        $this->addSql('ALTER TABLE financial_calculation_line ADD CONSTRAINT fk_fcl_mission_intervention FOREIGN KEY (mission_intervention_id) REFERENCES mission_intervention (id)');
        $this->addSql('ALTER TABLE financial_calculation_line ADD CONSTRAINT fk_fcl_material_line FOREIGN KEY (material_line_id) REFERENCES material_line (id)');
        $this->addSql('ALTER TABLE financial_calculation_line DROP source_mission_intervention_id, DROP source_material_line_id, DROP source_intervention_type_id');
    }
}
