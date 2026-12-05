<?php

namespace App\Service;

use App\Entity\FinancialCalculation;
use App\Entity\MaterialLine;
use App\Entity\MissionIntervention;
use App\Exception\EncodingConcurrencyException;
use App\Exception\EncodingDeletionException;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-192 — suppression d'une intervention (avec son matériel) ou d'une ligne de matériel de
 * l'encodage, sans jamais toucher à l'historique financier (incident #1151, issue #96).
 *
 * Appelé sous MissionEncodingLock (verrou de la mission, une transaction) : droits, If-Match et
 * état de la mission sont vérifiés par l'appelant. Ici, avant toute écriture :
 *
 *  - dépendances d'encodage non tranchées (demande d'ajout au catalogue, signalement de matériel
 *    manquant, brouillon résolu vers cette intervention) → 409 LINKED_REQUESTS ;
 *  - lignes de calcul financier qui référencent l'élément (ou son matériel), sur TOUS les calculs
 *    de la mission, relues sous verrou (`SELECT … FOR UPDATE` des calculs, ordre d'id) :
 *      · facture firme ou relevé instrumentiste → 409 FINANCIAL_DOCUMENT,
 *      · calcul LOCKED → 409 FINANCIAL_CALCULATION_LOCKED,
 *      · calcul APPROVED non invalidé → 409 FINANCIAL_CALCULATION_ACTIVE (réouverture d'abord),
 *      · calcul CALCULATED non invalidé (provisoire) → invalidé ici (même marque que la
 *        réouverture D-148 : `encodingReopenedAt`, jamais approuvable ni facturable ensuite),
 *      · calcul SUPERSEDED / CANCELLED / invalidé → autorisé ;
 *    snapshot incomplet → 409 FINANCIAL_SNAPSHOT_INCOMPLETE (jamais reconstruit) ;
 *  - facture firme qui reprend directement l'élément → 409 FINANCIAL_DOCUMENT.
 *
 * Puis le matériel de l'intervention et l'intervention sont supprimés dans le même flush ; la base
 * libère (ON DELETE SET NULL) la référence des lignes historiques, dont montants, snapshot et
 * identifiant source restent intacts. Chaque suppression est journalisée (journal d'activité,
 * même transaction) avec le snapshot de l'élément et les lignes financières concernées.
 */
final class EncodingDeletionService
{
    /** Clés de snapshot sans lesquelles une ligne historique perdrait une information à la suppression. */
    private const REQUIRED_SNAPSHOT_KEYS = [
        'FIRM_INTERVENTION_FEE' => ['firmId', 'firmNameSnapshot', 'ruleType', 'pricingRuleId', 'interventionTypeId', 'interventionCodeSnapshot', 'interventionLabelSnapshot', 'representativePolicySnapshot', 'representativePresentSnapshot'],
        'FIRM_MATERIAL_FEE' => ['firmId', 'firmNameSnapshot', 'ruleType', 'pricingRuleId', 'materialItemId', 'materialNameSnapshot', 'materialFirmSnapshot', 'billingStatusSnapshot', 'representativePolicySnapshot', 'representativePresentSnapshot'],
    ];

    public function __construct(private readonly EntityManagerInterface $em) {}

    public function deleteIntervention(MissionIntervention $intervention): void
    {
        $interventionId = (int) $intervention->getId();
        $this->assertUnchanged('mission_intervention', $interventionId, $intervention->getVersion(), EncodingConcurrencyException::SUBJECT_INTERVENTION);
        /** @var MaterialLine[] $lines */
        $lines = $this->em->getRepository(MaterialLine::class)->findBy(['missionIntervention' => $intervention], ['id' => 'ASC']);
        $lineIds = array_map(static fn (MaterialLine $l) => (int) $l->getId(), $lines);
        foreach ($lines as $line) {
            $this->assertUnchanged('material_line', (int) $line->getId(), $line->getVersion(), EncodingConcurrencyException::SUBJECT_INTERVENTION);
        }

        $this->assertNoLinkedRequests($interventionId);
        $financial = $this->inspectFinancialReferences([$interventionId], $lineIds);

        $lineSnapshots = [];
        foreach ($lines as $line) {
            $snapshot = $this->materialSnapshot($line);
            $lineSnapshots[] = $snapshot;
            $line->setDeletionAudit([
                'reason' => 'INTERVENTION_DELETED',
                'deletedWithInterventionId' => $interventionId,
                'materialLine' => $snapshot,
                'financialReferences' => array_values(array_filter($financial['references'], static fn (array $r) => $r['sourceMaterialLineId'] === (int) $line->getId())),
            ]);
        }
        $intervention->setDeletionAudit([
            'reason' => 'INTERVENTION_DELETED',
            'intervention' => $this->interventionSnapshot($intervention),
            'materialLinesDeleted' => $lineSnapshots,
            'financialReferences' => $financial['references'],
            'invalidatedFinancialCalculationIds' => $financial['invalidated'],
        ]);

        foreach ($lines as $line) {
            $this->em->remove($line);
        }
        $this->em->remove($intervention);
        $this->flush();
    }

    public function deleteMaterialLine(MaterialLine $line): void
    {
        $this->removeMaterialLines([$line], 'MATERIAL_LINE_DELETED');
        $this->flush();
    }

    /**
     * Contrôles financiers + journal, puis remove() SANS flush — pour un appelant qui supprime du
     * matériel au sein de sa propre écriture (changement d'option de choix obligatoire, D-108).
     *
     * @param MaterialLine[] $lines
     */
    public function removeMaterialLines(array $lines, string $reason): void
    {
        if ($lines === []) {
            return;
        }
        foreach ($lines as $line) {
            $this->assertUnchanged('material_line', (int) $line->getId(), $line->getVersion(), EncodingConcurrencyException::SUBJECT_MATERIAL_LINE);
        }
        $financial = $this->inspectFinancialReferences([], array_map(static fn (MaterialLine $l) => (int) $l->getId(), $lines));
        foreach ($lines as $line) {
            $line->setDeletionAudit([
                'reason' => $reason,
                'materialLine' => $this->materialSnapshot($line),
                'financialReferences' => array_values(array_filter($financial['references'], static fn (array $r) => $r['sourceMaterialLineId'] === (int) $line->getId())),
                'invalidatedFinancialCalculationIds' => $financial['invalidated'],
            ]);
            $this->em->remove($line);
        }
    }

    private function flush(): void
    {
        try {
            $this->em->flush();
        } catch (ForeignKeyConstraintViolationException $e) {
            // Dépendance que les contrôles ci-dessus ne connaissent pas : la transaction de
            // MissionEncodingLock est annulée en entier — jamais un 500, jamais une suppression partielle.
            throw new EncodingDeletionException(EncodingDeletionException::REFERENCED,
                "Cet élément est encore référencé par d'autres données : rien n'a été supprimé. Contactez un administrateur si le problème persiste.", [], $e);
        }
    }

    /**
     * D-154 sous le verrou : If-Match est comparé à la version lue en début de requête, AVANT le
     * verrou de mission ; Doctrine ne revérifie pas #[ORM\Version] lors d'un DELETE. La version est
     * donc relue ici (lecture courante, FOR UPDATE) : une modification ou une suppression validée
     * entre-temps → 409, jamais la suppression d'un élément modifié, jamais une double suppression.
     */
    private function assertUnchanged(string $table, int $id, int $expectedVersion, string $subject): void
    {
        $current = $this->connection()->fetchOne(sprintf('SELECT version FROM %s WHERE id = ? FOR UPDATE', $table), [$id]);
        if ($current === false || (int) $current !== $expectedVersion) {
            throw EncodingConcurrencyException::modified($subject);
        }
    }

    private function assertNoLinkedRequests(int $interventionId): void
    {
        $c = $this->connection();
        $counts = [
            'materialItemRequests' => (int) $c->fetchOne('SELECT COUNT(*) FROM material_item_request WHERE mission_intervention_id = ?', [$interventionId]),
            'missingMaterialReports' => (int) $c->fetchOne('SELECT COUNT(*) FROM missing_material_report WHERE mission_intervention_id = ?', [$interventionId]),
            'resolvedDrafts' => (int) $c->fetchOne('SELECT COUNT(*) FROM mission_intervention_draft WHERE resolved_mission_intervention_id = ?', [$interventionId]),
        ];
        if (array_sum($counts) === 0) {
            return;
        }

        $parts = array_filter([
            $counts['materialItemRequests'] > 0 ? sprintf("%d demande(s) d'ajout de matériel au catalogue", $counts['materialItemRequests']) : null,
            $counts['missingMaterialReports'] > 0 ? sprintf('%d signalement(s) de matériel manquant', $counts['missingMaterialReports']) : null,
            $counts['resolvedDrafts'] > 0 ? sprintf("%d demande(s) d'intervention résolue(s) vers elle", $counts['resolvedDrafts']) : null,
        ]);
        throw new EncodingDeletionException(EncodingDeletionException::LINKED_REQUESTS,
            sprintf('Cette intervention ne peut pas être supprimée : %s y sont rattaché(e)s. Rien n\'a été supprimé.', implode(', ', $parts)),
            ['linked' => $counts]);
    }

    /**
     * @param int[] $interventionIds
     * @param int[] $lineIds
     * @return array{references: list<array<string,mixed>>, invalidated: list<int>}
     */
    private function inspectFinancialReferences(array $interventionIds, array $lineIds): array
    {
        $c = $this->connection();
        $ids = $interventionIds ?: [0];
        $lids = $lineIds ?: [0];
        $types = [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER];

        $direct = (int) $c->fetchOne('SELECT COUNT(*) FROM firm_invoice_line WHERE mission_intervention_id IN (?) OR material_line_id IN (?)', [$ids, $lids], $types);
        if ($direct > 0) {
            throw new EncodingDeletionException(EncodingDeletionException::FINANCIAL_DOCUMENT,
                'Cet élément figure sur une facture firme : il ne peut plus être supprimé. Rien n\'a été supprimé.', ['firmInvoiceLines' => $direct]);
        }

        $rows = $c->fetchAllAssociative(
            'SELECT l.id, l.financial_calculation_id, l.line_type, l.description_snapshot, l.quantity, l.unit_amount, l.total_amount, l.currency,
                    l.effective_at, l.snapshot, l.mission_intervention_id, l.material_line_id, l.source_mission_intervention_id, l.source_material_line_id,
                    (SELECT COUNT(*) FROM firm_invoice_line fil WHERE fil.financial_calculation_line_id = l.id) AS invoice_lines,
                    (SELECT COUNT(*) FROM instrumentist_statement_line isl WHERE isl.financial_calculation_line_id = l.id) AS statement_lines
             FROM financial_calculation_line l
             WHERE l.mission_intervention_id IN (?) OR l.material_line_id IN (?)
             ORDER BY l.id',
            [$ids, $lids], $types,
        );
        if ($rows === []) {
            return ['references' => [], 'invalidated' => []];
        }

        // Relecture COURANTE sous verrou des calculs concernés : une approbation, un verrouillage ou
        // une facturation concurrents attendent la fin de cette suppression (ou l'inverse).
        $calcIds = array_values(array_unique(array_map(static fn (array $r) => (int) $r['financial_calculation_id'], $rows)));
        sort($calcIds);
        try {
            $calcRows = $c->fetchAllAssociative(
                'SELECT id, version, status, encoding_reopened_at, calculated_at FROM financial_calculation WHERE id IN (?) ORDER BY id FOR UPDATE',
                [$calcIds], [ArrayParameterType::INTEGER],
            );
        } catch (LockWaitTimeoutException $e) {
            throw new EncodingDeletionException(EncodingDeletionException::BUSY,
                'Un calcul financier de cette mission est en cours de modification : rien n\'a été supprimé. Réessayez dans un instant.', [], $e);
        }
        $calcs = [];
        foreach ($calcRows as $calc) {
            $calcs[(int) $calc['id']] = $calc;
        }

        $toInvalidate = [];
        $references = [];
        foreach ($rows as $row) {
            $calc = $calcs[(int) $row['financial_calculation_id']];
            $calcId = (int) $calc['id'];
            $obsolete = $calc['encoding_reopened_at'] !== null;
            if ((int) $row['invoice_lines'] > 0 || (int) $row['statement_lines'] > 0) {
                throw new EncodingDeletionException(EncodingDeletionException::FINANCIAL_DOCUMENT,
                    sprintf('Cet élément figure dans le calcul financier #%d repris sur une facture ou un relevé : il ne peut plus être supprimé. Rien n\'a été supprimé.', $calcId),
                    ['financialCalculationId' => $calcId]);
            }
            match ($calc['status']) {
                'LOCKED' => throw new EncodingDeletionException(EncodingDeletionException::FINANCIAL_CALCULATION_LOCKED,
                    sprintf('Cet élément figure dans le calcul financier #%d, verrouillé : il ne peut plus être supprimé. Rien n\'a été supprimé.', $calcId),
                    ['financialCalculationId' => $calcId]),
                'APPROVED' => $obsolete ? null : throw new EncodingDeletionException(EncodingDeletionException::FINANCIAL_CALCULATION_ACTIVE,
                    sprintf('Cet élément figure dans le calcul financier #%d, approuvé et toujours actif : rouvrez d\'abord l\'encodage pour l\'invalider. Rien n\'a été supprimé.', $calcId),
                    ['financialCalculationId' => $calcId]),
                'CALCULATED' => $obsolete ? null : ($toInvalidate[$calcId] = true),
                default => null, // SUPERSEDED, CANCELLED : historique figé, jamais facturable.
            };

            $snapshot = json_decode((string) $row['snapshot'], true);
            $missing = [];
            foreach (self::REQUIRED_SNAPSHOT_KEYS[$row['line_type']] ?? [] as $key) {
                if (!is_array($snapshot) || !array_key_exists($key, $snapshot)) {
                    $missing[] = $key;
                }
            }
            if ($missing !== []) {
                throw new EncodingDeletionException(EncodingDeletionException::FINANCIAL_SNAPSHOT_INCOMPLETE,
                    sprintf('La ligne financière historique #%d (calcul #%d) ne conserve pas toutes ses informations : la suppression les effacerait. Rien n\'a été supprimé ; contactez un administrateur.', (int) $row['id'], $calcId),
                    ['financialCalculationLineId' => (int) $row['id'], 'missingSnapshotKeys' => $missing]);
            }

            $references[] = [
                'financialCalculationId' => $calcId,
                'financialCalculationVersion' => (int) $calc['version'],
                'financialCalculationStatus' => $calc['status'],
                'financialCalculationObsolete' => $obsolete || isset($toInvalidate[$calcId]),
                'calculatedAt' => $calc['calculated_at'],
                'financialCalculationLineId' => (int) $row['id'],
                'lineType' => $row['line_type'],
                'description' => $row['description_snapshot'],
                'quantity' => $row['quantity'],
                'unitAmount' => $row['unit_amount'],
                'totalAmount' => $row['total_amount'],
                'currency' => $row['currency'],
                'effectiveAt' => $row['effective_at'],
                'sourceMissionInterventionId' => $row['mission_intervention_id'] !== null ? (int) $row['mission_intervention_id'] : null,
                'sourceMaterialLineId' => $row['material_line_id'] !== null ? (int) $row['material_line_id'] : null,
            ];
        }

        // L'identifiant source est la valeur exacte de la référence actuelle : recopié s'il manque
        // encore (ligne écrite par une version antérieure), jamais déduit d'autre chose.
        $c->executeStatement('UPDATE financial_calculation_line SET source_mission_intervention_id = mission_intervention_id
            WHERE mission_intervention_id IN (?) AND source_mission_intervention_id IS NULL', [$ids], [ArrayParameterType::INTEGER]);
        $c->executeStatement('UPDATE financial_calculation_line SET source_material_line_id = material_line_id
            WHERE material_line_id IN (?) AND source_material_line_id IS NULL', [$lids], [ArrayParameterType::INTEGER]);
        $c->executeStatement('UPDATE financial_calculation_line fcl JOIN material_line ml ON ml.id = fcl.material_line_id
            JOIN mission_intervention mi ON mi.id = ml.mission_intervention_id
            SET fcl.source_intervention_type_id = mi.intervention_type_id
            WHERE fcl.material_line_id IN (?) AND fcl.source_intervention_type_id IS NULL', [$lids], [ArrayParameterType::INTEGER]);

        $invalidated = array_map('intval', array_keys($toInvalidate));
        sort($invalidated);
        $now = new \DateTimeImmutable();
        foreach ($invalidated as $calcId) {
            // Calcul provisoire invalidé (D-148) : plus jamais approuvable, verrouillable ni facturable.
            $this->em->find(FinancialCalculation::class, $calcId)?->setEncodingReopenedAt($now);
        }

        return ['references' => $references, 'invalidated' => $invalidated];
    }

    /** @return array<string,mixed> */
    private function interventionSnapshot(MissionIntervention $i): array
    {
        return [
            'id' => $i->getId(),
            'missionId' => $i->getMission()?->getId(),
            'interventionTypeId' => $i->getInterventionType()?->getId(),
            'code' => $i->getCode() ?? $i->getInterventionType()?->getCode(),
            'label' => $i->getLabel() ?? $i->getInterventionType()?->getLabel(),
            'firmId' => $i->getPrimaryFirm()?->getId(),
            'firmName' => $i->getPrimaryFirm()?->getName(),
            'representativePresent' => $i->getRepresentativePresent(),
            'selectedChoiceOptionId' => $i->getSelectedChoiceOption()?->getId(),
            'selectedChoiceOptionLabel' => $i->getSelectedChoiceOption()?->getLabel(),
            'version' => $i->getVersion(),
        ];
    }

    /** @return array<string,mixed> */
    private function materialSnapshot(MaterialLine $l): array
    {
        return [
            'id' => $l->getId(),
            'missionId' => $l->getMission()?->getId(),
            'missionInterventionId' => $l->getMissionIntervention()?->getId(),
            'materialItemId' => $l->getItem()?->getId(),
            'materialItemLabel' => $l->getItem()?->getLabel(),
            'materialItemReference' => $l->getItem()?->getReferenceCode(),
            'firmId' => $l->getItem()?->getFirm()?->getId(),
            'firmName' => $l->getItem()?->getFirm()?->getName(),
            'quantity' => $l->getQuantity(),
            'version' => $l->getVersion(),
        ];
    }

    private function connection(): Connection
    {
        return $this->em->getConnection();
    }
}
