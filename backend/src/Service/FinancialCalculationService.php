<?php

namespace App\Service;

use App\Enum\EffectiveDurationSource;
use App\Dto\FinancialCalculationAnomaly;
use App\Dto\MissionFinancialEvaluation;
use App\Dto\RepresentativePolicy;
use App\Entity\FinancialCalculation;
use App\Entity\FinancialCalculationLine;
use App\Entity\MaterialLine;
use App\Entity\Mission;
use App\Entity\MissionIntervention;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\FinancialBeneficiaryType;
use App\Enum\FinancialCalculationStatus;
use App\Enum\FinancialLineSourceType;
use App\Enum\FinancialLineType;
use App\Enum\InstrumentistRateType;
use App\Enum\MaterialBillingStatus;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Exception\FinancialCalculationAnomaliesException;
use App\Exception\FinancialCalculationIneligibleException;
use App\Exception\InstrumentistRateConflictException;
use App\Exception\PricingRuleConflictException;
use App\Entity\WorkedPresence;
use App\Service\Prestation\PrestationEncodingService;
use App\Service\Prestation\PrestationGrouping;
use App\Service\Prestation\PrestationGroupResolver;
use App\Service\Prestation\PresenceAllocator;
use App\Service\Prestation\WorkedPresenceService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * EPIC Exécution & Valorisation, Lot 3 (D-073) — seul point d'entrée métier pour
 * FinancialCalculation. Les contrôleurs ne construisent jamais les lignes eux-mêmes.
 *
 * Déterministe : ne lit jamais now() pour la résolution des tarifs (resolveEffectiveAt()
 * centralise la seule règle de date), ne devine jamais un tarif manquant (§14 — échec
 * global structuré, aucune persistance partielle). Append-only : voir
 * FinancialCalculation/FinancialCalculationLine — ce service ne mute jamais les données
 * financières d'un calcul déjà CALCULATED, seulement son statut/ses métadonnées de
 * workflow (approve/lock/cancel) ou en crée un nouveau (recalculate → SUPERSEDED + une
 * nouvelle ligne, jamais une réécriture).
 */
final class FinancialCalculationService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PricingRuleResolver $pricingRuleResolver,
        private readonly InstrumentistRateResolver $instrumentistRateResolver,
        private readonly MissionExecutionService $missionExecutionService,
        private readonly RepresentativePolicyResolver $representativePolicyResolver,
        private readonly RequiredChoiceGroupResolver $choiceGroupResolver,
        private readonly AuditService $audit,
        private readonly ?InstrumentistRateStalenessService $tariffStaleness = null,
        ?PrestationGroupResolver $prestationGroups = null,
    ) {
        $this->prestationGroups = $prestationGroups ?? new PrestationGroupResolver($em);
    }

    private readonly PrestationGroupResolver $prestationGroups;

    /**
     * §9 du lot — la seule règle de date, centralisée : horaires réels si connus,
     * sinon planifié. Jamais now() implicitement.
     */
    public function resolveEffectiveAt(Mission $mission): \DateTimeImmutable
    {
        $execution = $mission->getExecution();
        // D-156 — mission liée à une présence partagée : le début réel est celui de la présence.
        if ($execution?->getPresence()?->getActualStartAt() !== null) {
            return $execution->getPresence()->getActualStartAt();
        }
        if ($execution?->getActualStartAt() !== null) {
            return $execution->getActualStartAt();
        }

        return $mission->getStartAt();
    }

    /** Premier calcul d'une mission — refuse s'il en existe déjà un actif (voir recalculate()). */
    public function calculate(Mission $mission, User $actor): FinancialCalculation
    {
        $result = null;
        $anomalies = null;

        $this->em->wrapInTransaction(function () use (&$result, &$anomalies, $mission, $actor): void {
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
            $this->assertEligible($mission);

            if ($this->findActiveCalculation($mission) !== null) {
                throw new FinancialCalculationIneligibleException(
                    'A calculation already exists for this mission — use recalculate() to produce a new version.',
                );
            }

            $calculation = $this->buildAndPersist($mission, $actor, version: $this->nextVersion($mission), anomaliesOut: $anomalies);
            if ($calculation === null) {
                return; // anomalies déjà auditées par buildAndPersist ; transaction validée quand même.
            }

            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_CREATED, $this->summaryPayload($calculation));
            $this->em->flush();

            $result = $calculation;
        });

        if ($anomalies !== null) {
            throw new FinancialCalculationAnomaliesException($anomalies);
        }

        return $result;
    }

    /**
     * §18 — recalcul explicite tant qu'aucun engagement externe n'existe. L'ancien
     * calcul passe SUPERSEDED (jamais muté, jamais supprimé) ; le nouveau devient
     * CALCULATED. Refuse si le calcul actif est LOCKED (§19).
     */
    public function recalculate(Mission $mission, User $actor): FinancialCalculation
    {
        $result = null;
        $anomalies = null;

        $this->em->wrapInTransaction(function () use (&$result, &$anomalies, $mission, $actor): void {
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
            $this->assertEligible($mission);

            $current = $this->findActiveCalculation($mission);
            if ($current === null) {
                throw new FinancialCalculationIneligibleException('No existing calculation to recalculate — use calculate() instead.');
            }
            // Revue PR #1 — relecture verrouillante de l'état COURANT (SELECT … FOR UPDATE) :
            // une génération de facture validée pendant l'attente du verrou a pu passer ce
            // calcul LOCKED ; l'instantané REPEATABLE READ le montrerait encore APPROVED et
            // le recalcul l'écraserait en SUPERSEDED (facture émise sur un calcul remplacé).
            $current = $this->em->createQueryBuilder()
                ->select('c')->from(FinancialCalculation::class, 'c')
                ->where('c.id = :id')->setParameter('id', $current->getId())
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)
                ->getOneOrNullResult();
            if (!in_array($current?->getStatus(), [FinancialCalculationStatus::CALCULATED, FinancialCalculationStatus::APPROVED, FinancialCalculationStatus::LOCKED], true)) {
                throw new FinancialCalculationIneligibleException('This mission\'s calculation changed concurrently — reload and retry.');
            }
            if ($current->getStatus() === FinancialCalculationStatus::LOCKED) {
                throw new FinancialCalculationIneligibleException('This mission\'s calculation is LOCKED and can no longer be recalculated.');
            }

            $new = $this->buildAndPersist($mission, $actor, version: $this->nextVersion($mission), anomaliesOut: $anomalies);
            if ($new === null) {
                return; // anomalies déjà auditées par buildAndPersist ; l'ancien calcul reste actif, inchangé.
            }

            $current->setStatus(FinancialCalculationStatus::SUPERSEDED);
            $current->setSupersededAt(new \DateTimeImmutable());
            $current->setSupersededByCalculation($new);

            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_SUPERSEDED, [
                'financialCalculationId' => $current->getId(),
                'version' => $current->getVersion(),
                'supersededByCalculationId' => $new->getId(),
            ]);
            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_RECALCULATED, $this->summaryPayload($new) + [
                'previousCalculationId' => $current->getId(),
            ]);
            $this->em->flush();

            $result = $new;
        });

        if ($anomalies !== null) {
            throw new FinancialCalculationAnomaliesException($anomalies);
        }

        return $result;
    }

    public function approve(FinancialCalculation $calculation, User $actor): FinancialCalculation
    {
        if ($calculation->getStatus() !== FinancialCalculationStatus::CALCULATED) {
            throw new FinancialCalculationIneligibleException('Only a CALCULATED calculation can be approved.');
        }
        $this->assertNotObsolete($calculation);
        $this->assertTariffStillApplicable($calculation);

        return $this->em->wrapInTransaction(function () use ($calculation, $actor): FinancialCalculation {
            // D-192 — décision sur l'état COURANT du calcul, sous verrou (jamais sur une lecture
            // périmée : une suppression d'encodage peut l'avoir invalidé entre-temps).
            $this->assertCurrentStateUnderLock($calculation, FinancialCalculationStatus::CALCULATED);
            // D-156 — a calculation valued on a shared presence is approved only if that presence
            // did not change since (checked under the presence's lock, in the same transaction).
            if ($this->hasSharedPresenceLine($calculation)) {
                $this->assertSharedPresenceStillCurrent($calculation);
            }

            return $this->doApprove($calculation, $actor);
        });
    }

    private function doApprove(FinancialCalculation $calculation, User $actor): FinancialCalculation
    {
        $calculation->setStatus(FinancialCalculationStatus::APPROVED);
        $calculation->setApprovedAt(new \DateTimeImmutable());
        $calculation->setApprovedBy($actor);

        $this->audit->record($calculation->getMission(), $actor, AuditEventType::FINANCIAL_CALCULATION_APPROVED, $this->summaryPayload($calculation));
        $this->em->flush();

        return $calculation;
    }

    private function hasSharedPresenceLine(FinancialCalculation $calculation): bool
    {
        foreach ($calculation->getLines() as $line) {
            if (isset($line->getSnapshot()['presenceId'])) {
                return true;
            }
        }

        return false;
    }

    /** §19 — un calcul LOCKED ne peut plus être superseded ; voir aussi MissionEncodingWorkflowService::reopen(). */
    public function lock(FinancialCalculation $calculation, User $actor): FinancialCalculation
    {
        if ($calculation->getStatus() !== FinancialCalculationStatus::APPROVED) {
            throw new FinancialCalculationIneligibleException('Only an APPROVED calculation can be locked.');
        }
        $this->assertNotObsolete($calculation);
        $this->assertTariffStillApplicable($calculation);

        return $this->em->wrapInTransaction(function () use ($calculation, $actor): FinancialCalculation {
            $this->assertCurrentStateUnderLock($calculation, FinancialCalculationStatus::APPROVED); // D-192

            $calculation->setStatus(FinancialCalculationStatus::LOCKED);
            $calculation->setLockedAt(new \DateTimeImmutable());

            $this->audit->record($calculation->getMission(), $actor, AuditEventType::FINANCIAL_CALCULATION_LOCKED, $this->summaryPayload($calculation));
            $this->em->flush();

            return $calculation;
        });
    }

    /** Annulation explicite, jamais un remplacement — voir recalculate() pour ce cas. Jamais sur un calcul LOCKED. */
    public function cancel(FinancialCalculation $calculation, User $actor, ?string $reason = null): FinancialCalculation
    {
        if (!in_array($calculation->getStatus(), [FinancialCalculationStatus::CALCULATED, FinancialCalculationStatus::APPROVED], true)) {
            throw new FinancialCalculationIneligibleException('Only a CALCULATED or APPROVED (not LOCKED) calculation can be cancelled.');
        }

        $calculation->setStatus(FinancialCalculationStatus::CANCELLED);
        $calculation->setCancelledAt(new \DateTimeImmutable());
        $calculation->setCancelledBy($actor);

        $this->audit->record($calculation->getMission(), $actor, AuditEventType::FINANCIAL_CALCULATION_CANCELLED, $this->summaryPayload($calculation) + [
            'reason' => $reason,
        ]);
        $this->em->flush();

        return $calculation;
    }

    /**
     * D-182 — a mission cancelled by a manager did not take place: the calculations a reopen
     * left CALCULATED / APPROVED (obsolete) are cancelled, each one audited, so that no
     * statistic, worklist or rate check ever reads them again. A LOCKED calculation never
     * reaches here (MissionCancellationPolicy refuses a billed mission).
     */
    public function cancelOpenCalculationsOfCancelledMission(Mission $mission, User $actor): int
    {
        $count = 0;
        foreach ($mission->getFinancialCalculations() as $calculation) {
            if (in_array($calculation->getStatus(), [FinancialCalculationStatus::CALCULATED, FinancialCalculationStatus::APPROVED], true)) {
                $this->cancel($calculation, $actor, 'Mission annulée : aucune prestation à facturer.');
                ++$count;
            }
        }

        return $count;
    }

    public const OBSOLETE_MESSAGE = "Ce calcul est obsolète : l'encodage de la mission a été rouvert depuis. Recalculez-le après revalidation de l'encodage.";

    /** D-153 — un calcul rendu obsolète par une réouverture n'avance plus dans le workflow. */
    /**
     * D-192 — relecture COURANTE (SELECT … FOR UPDATE) du statut et de l'invalidation : une
     * suppression d'encodage (EncodingDeletionService, qui verrouille les mêmes lignes) ou une
     * réouverture validée après la lecture de l'entité est vue ici — l'approbation / le
     * verrouillage d'un calcul invalidé entre-temps sont refusés, jamais rendus facturables.
     */
    private function assertCurrentStateUnderLock(FinancialCalculation $calculation, FinancialCalculationStatus $expected): void
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT status, encoding_reopened_at FROM financial_calculation WHERE id = ? FOR UPDATE',
            [$calculation->getId()],
        );
        if (!is_array($row) || $row['status'] !== $expected->value) {
            throw new FinancialCalculationIneligibleException("Ce calcul a été modifié entre-temps : rechargez-le avant de recommencer.");
        }
        if ($row['encoding_reopened_at'] !== null) {
            throw new FinancialCalculationIneligibleException(self::OBSOLETE_MESSAGE);
        }
    }

    private function assertNotObsolete(FinancialCalculation $calculation): void
    {
        if ($calculation->isObsolete()) {
            throw new FinancialCalculationIneligibleException(self::OBSOLETE_MESSAGE);
        }
    }

    /**
     * D-172 — un calcul dont le tarif instrumentiste applicable a changé depuis (date d'effet
     * modifiée) n'est jamais approuvé ni verrouillé avec l'ancien montant : recalculer d'abord.
     */
    private function assertTariffStillApplicable(FinancialCalculation $calculation): void
    {
        $reason = $this->tariffStaleness?->staleReasonOfCalculation($calculation);
        if ($reason !== null) {
            throw new FinancialCalculationIneligibleException($reason);
        }
    }

    /**
     * §20 — exposée pour les consommateurs API/UI qui doivent savoir si une réouverture
     * est possible avant de l'offrir. MissionEncodingWorkflowService::reopen() applique
     * le même contrôle par une requête directe (pas de dépendance à ce service complet
     * pour un seul contrôle — voir son docblock) ; garder les deux synchronisés si la
     * requête évolue.
     */
    public function hasLockedCalculation(Mission $mission): bool
    {
        return $this->em->getRepository(FinancialCalculation::class)->findOneBy([
            'mission' => $mission,
            'status' => FinancialCalculationStatus::LOCKED,
        ]) !== null;
    }

    // ── Construction du calcul ───────────────────────────────────────────────

    private function assertEligible(Mission $mission): void
    {
        if ($mission->getStatus() !== MissionStatus::VALIDATED) {
            throw new FinancialCalculationIneligibleException('Mission must be VALIDATED to be financially calculated.');
        }
        // D-155 — sans instrumentiste, seule une activité déclarée exécutée sans instrumentiste
        // est valorisable (lignes firme uniquement : evaluate() ne produit la ligne
        // instrumentiste que si une instrumentiste est affectée). Une mission classique reste
        // refusée comme avant.
        if (!$mission->hasEncodableActivity()) {
            throw new FinancialCalculationIneligibleException('Mission has no assigned instrumentist.');
        }
    }

    /** Le calcul principal actif (D-171 : jamais un calcul complémentaire instrumentiste). */
    public function findActiveCalculation(Mission $mission): ?FinancialCalculation
    {
        return $this->em->getRepository(FinancialCalculation::class)->findOneBy(
            ['mission' => $mission, 'supplementOf' => null, 'status' => self::ACTIVE_STATUSES],
            ['version' => 'DESC'],
        );
    }

    private const ACTIVE_STATUSES = [
        FinancialCalculationStatus::CALCULATED,
        FinancialCalculationStatus::APPROVED,
        FinancialCalculationStatus::LOCKED,
    ];

    /** D-171 — le calcul complémentaire instrumentiste actif d'un calcul principal, s'il existe. */
    public function findActiveSupplement(FinancialCalculation $main): ?FinancialCalculation
    {
        return $this->em->getRepository(FinancialCalculation::class)->findOneBy(
            ['supplementOf' => $main, 'status' => self::ACTIVE_STATUSES],
            ['version' => 'DESC'],
        );
    }

    /**
     * D-171 — pourquoi la prestation instrumentiste ne peut PAS être valorisée maintenant par un
     * calcul complémentaire (null = possible). Seule règle de l'endpoint, du service et de
     * l'indicateur servi au tiroir. Le complément n'existe que pour un calcul principal VERROUILLÉ
     * (facture émise) calculé sans heures : sinon, un simple recalcul suffit.
     */
    public function instrumentistSupplementBlockedReason(Mission $mission): ?string
    {
        if ($mission->getStatus() !== MissionStatus::VALIDATED || $mission->getInstrumentist() === null || $mission->isExecutedWithoutInstrumentist()) {
            return "Aucune prestation d'instrumentiste à valoriser pour cette mission.";
        }
        $main = $this->findActiveCalculation($mission);
        if ($main === null || !$main->isInstrumentistHoursPending()) {
            return "Le calcul de la mission comprend déjà la prestation de l'instrumentiste (ou n'existe pas encore).";
        }
        if ($main->getStatus() !== FinancialCalculationStatus::LOCKED) {
            return "Le calcul n'est pas verrouillé : recalculez-le pour y ajouter la prestation de l'instrumentiste.";
        }
        if ($this->findActiveSupplement($main) !== null) {
            return "La prestation de l'instrumentiste a déjà été calculée.";
        }
        if (MissionExecutionService::resolveDuration($mission)->source === EffectiveDurationSource::PLANNED) {
            return "Les heures prestées de l'instrumentiste ne sont pas encore déclarées.";
        }

        return null;
    }

    /**
     * D-171 — calcul complémentaire : la seule prestation instrumentiste, une fois ses heures
     * déclarées, d'une mission dont le calcul principal (sans heures) est verrouillé par une
     * facture firme. Mêmes contrôles que calculate() (verrou de la mission, tarif instrumentiste,
     * durée valide, échec global structuré) ; les lignes firme ne sont jamais recalculées.
     */
    public function calculateInstrumentistSupplement(Mission $mission, User $actor): FinancialCalculation
    {
        $result = null;
        $anomalies = null;

        $this->em->wrapInTransaction(function () use (&$result, &$anomalies, $mission, $actor): void {
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
            $this->assertEligible($mission);
            $blocked = $this->instrumentistSupplementBlockedReason($mission);
            if ($blocked !== null) {
                throw new FinancialCalculationIneligibleException($blocked);
            }
            $main = $this->findActiveCalculation($mission);

            $supplement = $this->buildAndPersist($mission, $actor, version: $this->nextVersion($mission), anomaliesOut: $anomalies, supplementOf: $main);
            if ($supplement === null) {
                return;
            }

            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_CREATED, $this->summaryPayload($supplement));
            $this->em->flush();
            $result = $supplement;
        });

        if ($anomalies !== null) {
            throw new FinancialCalculationAnomaliesException($anomalies);
        }

        return $result;
    }

    /** D-171 — nouvelle version d'un calcul complémentaire non verrouillé (l'ancien passe SUPERSEDED). */
    public function recalculateInstrumentistSupplement(FinancialCalculation $current, User $actor): FinancialCalculation
    {
        $mission = $current->getMission();
        $result = null;
        $anomalies = null;

        $this->em->wrapInTransaction(function () use (&$result, &$anomalies, $mission, $actor, $current): void {
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
            $this->assertEligible($mission);
            $current = $this->em->createQueryBuilder()
                ->select('c')->from(FinancialCalculation::class, 'c')
                ->where('c.id = :id')->setParameter('id', $current->getId())
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true)
                ->getOneOrNullResult();
            if (!in_array($current?->getStatus(), [FinancialCalculationStatus::CALCULATED, FinancialCalculationStatus::APPROVED], true)) {
                throw new FinancialCalculationIneligibleException('Ce complément est verrouillé ou a changé entre-temps : il ne peut plus être recalculé.');
            }

            $new = $this->buildAndPersist($mission, $actor, version: $this->nextVersion($mission), anomaliesOut: $anomalies, supplementOf: $current->getSupplementOf());
            if ($new === null) {
                return;
            }
            $current->setStatus(FinancialCalculationStatus::SUPERSEDED);
            $current->setSupersededAt(new \DateTimeImmutable());
            $current->setSupersededByCalculation($new);
            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_SUPERSEDED, [
                'financialCalculationId' => $current->getId(),
                'version' => $current->getVersion(),
                'supersededByCalculationId' => $new->getId(),
            ]);
            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_RECALCULATED, $this->summaryPayload($new) + [
                'previousCalculationId' => $current->getId(),
            ]);
            $this->em->flush();
            $result = $new;
        });

        if ($anomalies !== null) {
            throw new FinancialCalculationAnomaliesException($anomalies);
        }

        return $result;
    }

    private function nextVersion(Mission $mission): int
    {
        return 1 + (int) $this->em->createQueryBuilder()
            ->select('COALESCE(MAX(c.version), 0)')->from(FinancialCalculation::class, 'c')
            ->where('c.mission = :mission')->setParameter('mission', $mission)
            ->getQuery()->getSingleScalarResult();
    }

    /**
     * Évaluation en LECTURE SEULE de la mission avec la configuration et l'encodage
     * actuels : résout tous les tarifs et collecte TOUTES les anomalies (jamais un échec au
     * premier élément), sans rien persister ni auditer, sans verrou. C'est exactement ce
     * que buildAndPersist() persiste : il n'existe qu'un seul chemin de résolution.
     * Consommée en lecture par les explications d'anomalies (D-141) pour dire si une cause
     * existe encore et ce qu'un recalcul produirait — jamais pour afficher un montant validé.
     */
    public function evaluate(Mission $mission, bool $instrumentistOnly = false): MissionFinancialEvaluation
    {
        $effectiveAt = $this->resolveEffectiveAt($mission);

        /** @var FinancialCalculationAnomaly[] $anomalies */
        $anomalies = [];
        $lineSpecs = [];
        $outcomes = [];
        $hoursPending = false;

        // D-171 — calcul complémentaire : la seule prestation instrumentiste.
        foreach ($instrumentistOnly ? [] : $mission->getInterventions() as $intervention) {
            $before = count($anomalies);
            $spec = $this->resolveFirmInterventionLine($intervention, $effectiveAt, $anomalies);
            if ($spec !== null) {
                $lineSpecs[] = $spec;
            }
            $outcomes['MISSION_INTERVENTION:' . $intervention->getId()] = $this->outcome($spec, array_slice($anomalies, $before),
                $intervention->getPrimaryFirm() === null && $intervention->isWithoutFirm() ? MissionFinancialEvaluation::WITHOUT_FIRM : MissionFinancialEvaluation::FEE_NOT_APPLICABLE);
        }

        foreach ($instrumentistOnly ? [] : $mission->getMaterialLines() as $materialLine) {
            $before = count($anomalies);
            $spec = $this->resolveFirmMaterialLine($materialLine, $effectiveAt, $anomalies);
            if ($spec !== null) {
                $lineSpecs[] = $spec;
            }
            $outcomes['MATERIAL_LINE:' . $materialLine->getId()] = $this->outcome($spec, array_slice($anomalies, $before), MissionFinancialEvaluation::MATERIAL_NOT_BILLABLE);
        }

        $instrumentist = $mission->getInstrumentist();
        if ($instrumentist !== null) {
            if ($mission->getType() === MissionType::CONSULTATION) {
                $spec = $this->resolveInstrumentistConsultationLine($instrumentist, $effectiveAt, $anomalies);
            } else {
                $spec = $this->resolveInstrumentistHourlyLine($mission, $instrumentist, $effectiveAt, $anomalies, $hoursPending);
            }
            if ($spec !== null) {
                $lineSpecs[] = $spec;
            }
        }

        return new MissionFinancialEvaluation($effectiveAt, $lineSpecs, $anomalies, $outcomes, $hoursPending);
    }

    /**
     * Issue d'un élément : une ligne, une anomalie, ou — sans ligne ni anomalie — la seule
     * exclusion métier possible de ce type d'élément (feeApplicable=false pour une
     * intervention, NOT_BILLABLE pour un matériel).
     *
     * @param FinancialCalculationAnomaly[] $own
     */
    private function outcome(?array $spec, array $own, string $exclusionKind): array
    {
        if ($own !== []) {
            return ['kind' => MissionFinancialEvaluation::ANOMALY, 'rule' => null, 'unitAmount' => null, 'totalAmount' => null, 'currency' => null, 'adjustmentReason' => null,
                'anomalyCodes' => array_values(array_map(static fn (FinancialCalculationAnomaly $a) => $a->code, $own))];
        }
        if ($spec === null) {
            return ['kind' => $exclusionKind, 'rule' => null, 'unitAmount' => null, 'totalAmount' => null, 'currency' => null, 'adjustmentReason' => null, 'anomalyCodes' => []];
        }

        return [
            'kind' => MissionFinancialEvaluation::LINE,
            'rule' => PricingRuleResolver::snapshotRules([$spec['pricingRule']])[0],
            'unitAmount' => $spec['unitAmount'],
            'totalAmount' => $spec['totalAmount'],
            'currency' => $spec['currency'],
            'adjustmentReason' => $spec['snapshot']['adjustmentReasonSnapshot'] ?? null,
            'anomalyCodes' => [],
        ];
    }

    /**
     * Persiste l'évaluation : soit un calcul complet, soit rien du tout (§14 du lot — une
     * seule anomalie bloque tout le calcul, aucun montant partiel n'est jamais enregistré).
     * Ne lève jamais d'exception elle-même : EntityManager::wrapInTransaction()
     * ferme l'EntityManager dans son bloc finally dès qu'une exception le traverse (voir
     * EntityManager::wrapInTransaction()), ce qui rendrait tout audit ultérieur
     * impossible sur ce même EntityManager. calculate()/recalculate() restent donc dans
     * leur transaction pour committer l'audit d'échec, puis lèvent
     * FinancialCalculationAnomaliesException APRÈS la fin de wrapInTransaction (transaction
     * déjà validée, EntityManager toujours ouvert).
     *
     * @param FinancialCalculationAnomaly[]|null $anomaliesOut renseigné uniquement en cas d'échec
     */
    private function buildAndPersist(Mission $mission, User $actor, int $version, ?array &$anomaliesOut, ?FinancialCalculation $supplementOf = null): ?FinancialCalculation
    {
        $evaluation = $this->evaluate($mission, $supplementOf !== null);
        $effectiveAt = $evaluation->effectiveAt;
        $anomalies = $evaluation->anomalies;
        $lineSpecs = $evaluation->lineSpecs;

        if (count($anomalies) > 0) {
            $anomaliesOut = $anomalies;

            $this->audit->record($mission, $actor, AuditEventType::FINANCIAL_CALCULATION_FAILED, [
                'version' => $version,
                'effectiveAt' => $effectiveAt->format('Y-m-d'),
                'anomalies' => array_map(static fn (FinancialCalculationAnomaly $a) => $a->toArray(), $anomalies),
            ]);
            $this->em->flush();

            return null;
        }

        $calculation = new FinancialCalculation();
        $calculation->setMission($mission);
        $calculation->setVersion($version);
        $calculation->setStatus(FinancialCalculationStatus::CALCULATED);
        $calculation->setEffectiveAt($effectiveAt);
        $calculation->setCalculatedAt(new \DateTimeImmutable());
        $calculation->setCalculatedBy($actor);
        $calculation->setInstrumentistHoursPending($evaluation->instrumentistHoursPending);
        $calculation->setSupplementOf($supplementOf);

        foreach ($lineSpecs as $spec) {
            $line = $this->hydrateLine($spec);
            $calculation->addLine($line);
            $this->em->persist($line);
        }

        $this->em->persist($calculation);
        $this->em->flush();

        return $calculation;
    }

    /**
     * Refonte Catalogue/Prestations (D-092) — §19/§21 : brut résolu normalement via
     * PricingRuleResolver (inchangé), puis politique délégué appliquée en AJUSTEMENT
     * post-résolution (jamais une source alternative de montant). Voir
     * RepresentativePolicyResolver pour la portée exacte de l'exception à D-067.
     *
     * @param FinancialCalculationAnomaly[] &$anomalies
     */
    private function resolveFirmInterventionLine(MissionIntervention $intervention, \DateTimeImmutable $effectiveAt, array &$anomalies): ?array
    {
        $firm = $intervention->getPrimaryFirm();
        $interventionType = $intervention->getInterventionType();

        // D-178 — « Aucune firme » explicitement enregistré : aucune prestation de firme, donc
        // aucune ligne firme et aucune anomalie (son matériel garde sa propre firme). Une firme
        // simplement absente reste l'anomalie MISSING_PRIMARY_FIRM.
        if ($firm === null && $intervention->isWithoutFirm()) {
            return null;
        }
        if ($firm === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_PRIMARY_FIRM',
                sprintf('Intervention #%d has no primary firm.', $intervention->getId()),
                ['missionInterventionId' => $intervention->getId()],
            );
            return null;
        }
        if ($interventionType === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_INTERVENTION_TYPE',
                sprintf('Intervention #%d has no InterventionType (legacy pre-Lot5 row).', $intervention->getId()),
                ['missionInterventionId' => $intervention->getId()],
            );
            return null;
        }

        $policy = $this->representativePolicyResolver->resolve($firm, $interventionType);
        $representativePresent = $intervention->getRepresentativePresent();

        if ($policy->representativePresenceRelevant && $representativePresent === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_REPRESENTATIVE_PRESENCE_ANSWER',
                sprintf('Representative presence must be answered for intervention #%d (firm=%d) before any calculation.', $intervention->getId(), $firm->getId()),
                ['missionInterventionId' => $intervention->getId(), 'firmId' => $firm->getId(), 'interventionTypeId' => $interventionType->getId()],
            );
            return null;
        }

        if (!$policy->feeApplicable) {
            // Décision commerciale explicite (FirmServiceOffering.feeApplicable=false) —
            // aucun forfait n'est attendu pour cette prestation : état valide, aucune
            // ligne, aucune anomalie. Ne JAMAIS confondre avec un tarif manquant.
            return null;
        }

        // Tarification firme conditionnée à un choix obligatoire — défense en
        // profondeur : InterventionService bloque déjà un encodage sans réponse quand le
        // groupe est opérationnel (même principe que MISSING_REPRESENTATIVE_PRESENCE_
        // ANSWER ci-dessus), mais un intervalle entre configuration manager et calcul
        // financier reste possible (ex. groupe activé après l'encodage) — jamais un
        // calcul silencieux avec le mauvais forfait dans ce cas.
        $choicePolicy = $this->choiceGroupResolver->resolve($firm, $interventionType);
        $selectedChoiceOption = $intervention->getSelectedChoiceOption();
        if ($choicePolicy->required && $selectedChoiceOption === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_REQUIRED_CHOICE_ANSWER',
                sprintf('Une réponse est requise pour l\'intervention #%d (firm=%d) avant tout calcul : "%s".', $intervention->getId(), $firm->getId(), $choicePolicy->question ?? ''),
                ['missionInterventionId' => $intervention->getId(), 'firmId' => $firm->getId(), 'interventionTypeId' => $interventionType->getId()],
            );
            return null;
        }

        try {
            $rule = $this->pricingRuleResolver->resolveInterventionFee($firm, $interventionType, $effectiveAt, $selectedChoiceOption);
        } catch (PricingRuleConflictException $conflict) {
            // D-138 — tarifs contradictoires : jamais un choix arbitraire, une anomalie.
            $anomalies[] = new FinancialCalculationAnomaly(
                'CONFLICTING_FIRM_INTERVENTION_RATE',
                $conflict->getMessage(),
                ['missionInterventionId' => $intervention->getId(), 'firmId' => $firm->getId(), 'interventionTypeId' => $interventionType->getId(),
                    'choiceOptionId' => $selectedChoiceOption?->getId(), 'conflictingRules' => $conflict->rulesSnapshot()],
            );
            return null;
        }
        if ($rule === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_FIRM_INTERVENTION_RATE',
                sprintf('No active INTERVENTION_FEE PricingRule for firm=%d, interventionType=%d at %s.', $firm->getId(), $interventionType->getId(), $effectiveAt->format('Y-m-d')),
                // D-141 — contexte explicatif audité : un forfait était attendu (feeApplicable),
                // la prestation était-elle configurée, et quelles règles existaient pour cette
                // cible hors de la date (période de validité, règle désactivée).
                ['missionInterventionId' => $intervention->getId(), 'firmId' => $firm->getId(), 'interventionTypeId' => $interventionType->getId(),
                    'choiceOptionId' => $selectedChoiceOption?->getId(), 'feeApplicable' => true, 'offeringConfigured' => $policy->offeringConfigured,
                    'targetRules' => PricingRuleResolver::snapshotRules($this->pricingRuleResolver->interventionFeeRulesFor($firm, $interventionType, $selectedChoiceOption))],
            );
            return null;
        }

        $unitAmount = $rule->getUnitPrice();
        $grossAmount = $this->roundMoney((float) $unitAmount);

        $suppressed = $policy->representativePresenceRelevant
            && $representativePresent === true
            && $policy->representativeSuppressesInterventionFee;

        [$adjustmentAmount, $totalAmount, $adjustmentReason] = $this->applyAdjustment($grossAmount, $suppressed, sprintf(
            'Le forfait de cette prestation est neutralisé en présence du délégué %s.', $firm->getName(),
        ));

        $warnings = $this->staleRepresentativeAnswerWarning($policy, $representativePresent);

        return [
            'beneficiaryType' => FinancialBeneficiaryType::FIRM,
            'beneficiaryFirm' => $firm,
            'beneficiaryInstrumentist' => null,
            'lineType' => FinancialLineType::FIRM_INTERVENTION_FEE,
            'sourceType' => FinancialLineSourceType::MISSION_INTERVENTION,
            'missionIntervention' => $intervention,
            'materialLine' => null,
            'pricingRule' => $rule,
            'instrumentistRate' => null,
            'descriptionSnapshot' => sprintf('[%s] %s', $intervention->getCode(), $intervention->getLabel()),
            'quantity' => '1.0000',
            'durationMinutes' => null,
            'unitAmount' => $unitAmount,
            'grossAmount' => $grossAmount,
            'adjustmentAmount' => $adjustmentAmount,
            'totalAmount' => $totalAmount,
            'currency' => $rule->getCurrency(),
            'effectiveAt' => $effectiveAt,
            'warnings' => $warnings,
            'snapshot' => [
                'pricingRuleId' => $rule->getId(),
                'ruleType' => $rule->getRuleType()->value,
                'validFrom' => $rule->getValidFrom()?->format('Y-m-d'),
                'validTo' => $rule->getValidTo()?->format('Y-m-d'),
                'firmId' => $firm->getId(),
                'firmNameSnapshot' => $firm->getName(),
                'interventionTypeId' => $interventionType->getId(),
                'interventionCodeSnapshot' => $intervention->getCode(),
                'interventionLabelSnapshot' => $intervention->getLabel(),
                'representativePresentSnapshot' => $representativePresent,
                'representativePolicySnapshot' => $this->policySnapshot($policy),
                'adjustmentReasonSnapshot' => $adjustmentReason,
                'choiceOptionIdSnapshot' => $selectedChoiceOption?->getId(),
                'choiceOptionLabelSnapshot' => $selectedChoiceOption?->getLabel(),
                'choiceQuestionSnapshot' => $selectedChoiceOption !== null ? $choicePolicy->question : null,
            ],
        ];
    }

    /**
     * Refonte Catalogue/Prestations (D-092) — §19 : la neutralisation d'un matériel
     * n'est possible que si sa firme EST la firme principale de l'intervention à
     * laquelle il est rattaché. Un matériel d'une autre firme dans la même intervention
     * garde son calcul normal (aucune contamination inter-firme, §20).
     *
     * @param FinancialCalculationAnomaly[] &$anomalies
     */
    private function resolveFirmMaterialLine(MaterialLine $materialLine, \DateTimeImmutable $effectiveAt, array &$anomalies): ?array
    {
        $item = $materialLine->getItem();
        $firm = $item->getFirm();

        if ($item->getBillingStatus() === MaterialBillingStatus::NOT_BILLABLE) {
            // Décision commerciale explicite — état valide, aucune ligne, aucune anomalie.
            return null;
        }

        try {
            $rule = $this->pricingRuleResolver->resolveMaterialFee($item, $effectiveAt);
        } catch (PricingRuleConflictException $conflict) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'CONFLICTING_FIRM_MATERIAL_RATE',
                $conflict->getMessage(),
                ['materialLineId' => $materialLine->getId(), 'materialItemId' => $item->getId(), 'firmId' => $firm->getId(),
                    'conflictingRules' => $conflict->rulesSnapshot()],
            );
            return null;
        }
        if ($rule === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_FIRM_MATERIAL_RATE',
                sprintf('No active MATERIAL_FEE PricingRule for materialItem=%d at %s.', $item->getId(), $effectiveAt->format('Y-m-d')),
                ['materialLineId' => $materialLine->getId(), 'materialItemId' => $item->getId(), 'firmId' => $firm->getId(),
                    'missionInterventionId' => $materialLine->getMissionIntervention()?->getId(),
                    'billingStatus' => $item->getBillingStatus()->value,
                    'targetRules' => PricingRuleResolver::snapshotRules($this->pricingRuleResolver->materialFeeRulesFor($item))],
            );
            return null;
        }

        $quantity = $materialLine->getQuantity();
        $unitAmount = $rule->getUnitPrice();
        $grossAmount = $this->roundMoney((float) $quantity * (float) $unitAmount);

        $suppressed = false;
        $representativePresent = null;
        $policy = null;
        $adjustmentReason = null;

        $intervention = $materialLine->getMissionIntervention();
        if ($intervention !== null) {
            $primaryFirm = $intervention->getPrimaryFirm();
            $interventionType = $intervention->getInterventionType();
            if ($primaryFirm !== null && $interventionType !== null && $primaryFirm->getId() === $firm->getId()) {
                $policy = $this->representativePolicyResolver->resolve($primaryFirm, $interventionType);
                $representativePresent = $intervention->getRepresentativePresent();
                $suppressed = $policy->representativePresenceRelevant
                    && $representativePresent === true
                    && $policy->representativeSuppressesOwnMaterialFees;
            }
        }

        $reasonIfSuppressed = sprintf('Le matériel facturable %s (%s) n\'est pas facturé en présence du délégué %s.', $item->getLabel(), $firm->getName(), $firm->getName());
        [$adjustmentAmount, $totalAmount, $adjustmentReason] = $this->applyAdjustment($grossAmount, $suppressed, $reasonIfSuppressed);

        $warnings = $policy !== null ? $this->staleRepresentativeAnswerWarning($policy, $representativePresent) : [];

        return [
            'beneficiaryType' => FinancialBeneficiaryType::FIRM,
            'beneficiaryFirm' => $firm,
            'beneficiaryInstrumentist' => null,
            'lineType' => FinancialLineType::FIRM_MATERIAL_FEE,
            'sourceType' => FinancialLineSourceType::MATERIAL_LINE,
            'missionIntervention' => null,
            'materialLine' => $materialLine,
            'pricingRule' => $rule,
            'instrumentistRate' => null,
            'descriptionSnapshot' => sprintf('%s — %s (Réf: %s)', $item->getLabel(), $firm->getName(), $item->getReferenceCode() ?? '—'),
            'quantity' => $quantity,
            'durationMinutes' => null,
            'unitAmount' => $unitAmount,
            'grossAmount' => $grossAmount,
            'adjustmentAmount' => $adjustmentAmount,
            'totalAmount' => $totalAmount,
            'currency' => $rule->getCurrency(),
            'effectiveAt' => $effectiveAt,
            'warnings' => $warnings,
            'snapshot' => [
                'pricingRuleId' => $rule->getId(),
                'ruleType' => $rule->getRuleType()->value,
                'validFrom' => $rule->getValidFrom()?->format('Y-m-d'),
                'validTo' => $rule->getValidTo()?->format('Y-m-d'),
                'firmId' => $firm->getId(),
                'firmNameSnapshot' => $firm->getName(),
                'materialItemId' => $item->getId(),
                'materialNameSnapshot' => $item->getLabel(),
                'materialFirmSnapshot' => $firm->getName(),
                'billingStatusSnapshot' => $item->getBillingStatus()->value,
                'representativePresentSnapshot' => $representativePresent,
                'representativePolicySnapshot' => $policy !== null ? $this->policySnapshot($policy) : null,
                'adjustmentReasonSnapshot' => $adjustmentReason,
            ],
        ];
    }

    /**
     * Point d'arrondi unique pour l'ajustement — jamais recalculé ailleurs. Retourne
     * [adjustmentAmount, totalAmount, adjustmentReasonSnapshot|null].
     *
     * @return array{0: string, 1: string, 2: ?string}
     */
    private function applyAdjustment(string $grossAmount, bool $suppressed, string $reasonIfSuppressed): array
    {
        if (!$suppressed) {
            return ['0.00', $grossAmount, null];
        }

        return [$this->roundMoney(-(float) $grossAmount), '0.00', $reasonIfSuppressed];
    }

    /** @return array{representativePresenceRelevant: bool, representativeSuppressesInterventionFee: bool, representativeSuppressesOwnMaterialFees: bool, feeApplicable: bool} */
    private function policySnapshot(RepresentativePolicy $policy): array
    {
        return [
            'representativePresenceRelevant' => $policy->representativePresenceRelevant,
            'representativeSuppressesInterventionFee' => $policy->representativeSuppressesInterventionFee,
            'representativeSuppressesOwnMaterialFees' => $policy->representativeSuppressesOwnMaterialFees,
            'feeApplicable' => $policy->feeApplicable,
        ];
    }

    /**
     * Avertissement non bloquant : une réponse "délégué présent" a été enregistrée alors
     * que la politique actuelle ne la considère plus pertinente (ex. FirmServiceOffering
     * modifiée après l'encodage). N'empêche jamais le calcul — informe seulement.
     *
     * @return array<int, array{code: string, message: string}>
     */
    private function staleRepresentativeAnswerWarning(RepresentativePolicy $policy, ?bool $representativePresent): array
    {
        if ($policy->representativePresenceRelevant || $representativePresent !== true) {
            return [];
        }

        return [[
            'code' => 'STALE_REPRESENTATIVE_PRESENCE_ANSWER',
            'message' => 'Le délégué a été signalé présent mais cette politique n\'affecte plus (ou jamais) la facturation de cette prestation.',
        ]];
    }

    /**
     * §11/§10 du lot — durée exclusivement issue de MissionExecutionService::
     * resolveEffectiveDuration(), jamais dupliquée. Politique d'arrondi : heures
     * arrondies à 4 décimales, montant total arrondi à 2 décimales — une seule fois,
     * jamais un arrondi en cascade.
     *
     * @param FinancialCalculationAnomaly[] &$anomalies
     */
    private function resolveInstrumentistHourlyLine(Mission $mission, User $instrumentist, \DateTimeImmutable $effectiveAt, array &$anomalies, bool &$hoursPending): ?array
    {
        $duration = $this->missionExecutionService->resolveEffectiveDuration($mission);

        // D-143 (intégration) — une prestation n'est JAMAIS valorisée sur les seuls horaires
        // planifiés : aucune durée n'est fabriquée. D-171 — l'absence d'heures ne bloque plus la
        // facturation firme : la prestation horaire n'est simplement pas valorisée, le calcul
        // est marqué « heures instrumentiste en attente » (recalcul, ou calcul complémentaire
        // si la facture firme a déjà verrouillé ce calcul, une fois les heures déclarées).
        if ($duration->source === EffectiveDurationSource::PLANNED) {
            $hoursPending = true;
            return null;
        }

        // D-156 — prestation regroupée multi-salles : la présence réelle unique est valorisée
        // UNE fois, puis ventilée entre les missions (heures ET centimes) — jamais deux fois.
        if ($duration->source === EffectiveDurationSource::PRESENCE_SHARE) {
            return $this->resolveSharedPresenceHourlyLine($mission, $instrumentist, $effectiveAt, $duration->minutes, $anomalies);
        }

        // D-156 — anciennes heures propres de plusieurs missions d'une même prestation (saisies
        // avant le regroupement) : leur somme compterait deux fois des heures simultanées.
        $siblingsWithOwnHours = $this->siblingsWithOwnHours($mission);
        if ($siblingsWithOwnHours !== []) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'OVERLAPPING_HOURS_IN_PRESTATION',
                sprintf('Mission #%d and simultaneous mission(s) #%s of the same multi-room prestation each carry their own actual hours: declare the shared presence once before valuing.', $mission->getId(), implode(', #', $siblingsWithOwnHours)),
                ['missionId' => $mission->getId(), 'siblingMissionIds' => $siblingsWithOwnHours],
            );
            return null;
        }

        if ($duration->minutes <= 0) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'INVALID_EFFECTIVE_DURATION',
                sprintf('Effective duration is zero or negative for mission #%d.', $mission->getId()),
                ['missionId' => $mission->getId(), 'minutes' => $duration->minutes],
            );
            return null;
        }

        try {
            $rate = $this->instrumentistRateResolver->resolve($instrumentist, InstrumentistRateType::HOURLY_RATE, $effectiveAt);
        } catch (InstrumentistRateConflictException $conflict) {
            $anomalies[] = $this->instrumentistRateConflictAnomaly($instrumentist, InstrumentistRateType::HOURLY_RATE, $conflict);
            return null;
        }
        if ($rate === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_INSTRUMENTIST_RATE',
                sprintf('No active HOURLY_RATE InstrumentistRate for instrumentist=%d at %s.', $instrumentist->getId(), $effectiveAt->format('Y-m-d')),
                ['instrumentistId' => $instrumentist->getId(), 'rateType' => InstrumentistRateType::HOURLY_RATE->value],
            );
            return null;
        }

        $hours = round($duration->minutes / 60, 4);
        $unitAmount = $rate->getAmount();
        $totalAmount = $this->roundMoney($hours * (float) $unitAmount);

        return [
            'beneficiaryType' => FinancialBeneficiaryType::INSTRUMENTIST,
            'beneficiaryFirm' => null,
            'beneficiaryInstrumentist' => $instrumentist,
            'lineType' => FinancialLineType::INSTRUMENTIST_HOURLY,
            'sourceType' => FinancialLineSourceType::MISSION_EXECUTION,
            'missionIntervention' => null,
            'materialLine' => null,
            'pricingRule' => null,
            'instrumentistRate' => $rate,
            'descriptionSnapshot' => sprintf('Prestation horaire — %s', $this->displayName($instrumentist)),
            'quantity' => number_format($hours, 4, '.', ''),
            'durationMinutes' => $duration->minutes,
            'unitAmount' => $unitAmount,
            'totalAmount' => $totalAmount,
            'currency' => $rate->getCurrency(),
            'effectiveAt' => $effectiveAt,
            'snapshot' => [
                'instrumentistRateId' => $rate->getId(),
                'rateType' => $rate->getRateType()->value,
                'validFrom' => $rate->getValidFrom()->format('Y-m-d'),
                'validTo' => $rate->getValidTo()?->format('Y-m-d'),
                'instrumentistId' => $instrumentist->getId(),
                'instrumentistNameSnapshot' => $this->displayName($instrumentist),
                'durationMinutes' => $duration->minutes,
                'effectiveDurationSource' => $duration->source->value,
            ],
        ];
    }

    /**
     * D-156 — ligne horaire d'une mission liée à une présence partagée.
     *
     * - la part enregistrée doit être celle que la présence ACTUELLE produit (sinon
     *   SHARED_PRESENCE_STALE : jamais valoriser une ventilation obsolète) ;
     * - le montant de la présence entière est calculé UNE fois (durée totale × tarif,
     *   arrondi au centime) puis réparti au centime près entre les missions (plus grand
     *   reste) : la somme des lignes du groupe vaut exactement ce montant, sans écart ;
     * - une mission sœur dont le calcul est déjà approuvé/verrouillé sur une autre révision
     *   de la présence bloque (SHARED_PRESENCE_SETTLED) : aucune donnée arrêtée n'est
     *   contredite en silence, la régularisation reste explicite.
     *
     * @param FinancialCalculationAnomaly[] &$anomalies
     */
    private function resolveSharedPresenceHourlyLine(Mission $mission, User $instrumentist, \DateTimeImmutable $effectiveAt, int $storedShare, array &$anomalies): ?array
    {
        $presence = $mission->getExecution()->getPresence();
        $members = $presence->getMissions();
        $shares = WorkedPresenceService::sharesFor($presence, $members);
        $missionId = (int) $mission->getId();

        if ($shares === null || !array_key_exists($missionId, $shares) || $shares[$missionId] !== $storedShare) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'SHARED_PRESENCE_STALE',
                sprintf('The imputed share of mission #%d no longer matches its shared presence #%d: the presence must be saved again before valuing.', $missionId, $presence->getId()),
                ['missionId' => $missionId, 'presenceId' => $presence->getId(), 'storedMinutes' => $storedShare, 'expectedMinutes' => $shares[$missionId] ?? null],
            );
            return null;
        }

        // Part nulle (mission entièrement couverte par ses sœurs mieux classées, ou présence
        // plus courte que prévu) : rien à valoriser ici, la présence est intégralement payée
        // sur les autres missions (voir leur snapshot imputedMinutesByMission). Aucune ligne
        // de 0 minute n'est créée (chk_fcl_duration_minutes_positive).
        if ($storedShare === 0) {
            return null;
        }

        $settled = $this->settledSiblingLines($mission, $members);
        foreach ($settled as $line) {
            if ((int) ($line->getSnapshot()['presenceRevision'] ?? -1) !== $presence->getRevision()) {
                $anomalies[] = new FinancialCalculationAnomaly(
                    'SHARED_PRESENCE_SETTLED',
                    sprintf('A simultaneous mission (#%d) of the same prestation is already approved or locked on another version of the shared presence #%d: regularise it explicitly first.', $line->getFinancialCalculation()->getMission()->getId(), $presence->getId()),
                    ['missionId' => $missionId, 'presenceId' => $presence->getId(), 'settledMissionId' => $line->getFinancialCalculation()->getMission()->getId()],
                );
                return null;
            }
        }

        try {
            $rate = $this->instrumentistRateResolver->resolve($instrumentist, InstrumentistRateType::HOURLY_RATE, $effectiveAt);
        } catch (InstrumentistRateConflictException $conflict) {
            $anomalies[] = $this->instrumentistRateConflictAnomaly($instrumentist, InstrumentistRateType::HOURLY_RATE, $conflict);
            return null;
        }
        if ($rate === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_INSTRUMENTIST_RATE',
                sprintf('No active HOURLY_RATE InstrumentistRate for instrumentist=%d at %s.', $instrumentist->getId(), $effectiveAt->format('Y-m-d')),
                ['instrumentistId' => $instrumentist->getId(), 'rateType' => InstrumentistRateType::HOURLY_RATE->value],
            );
            return null;
        }

        $totalMinutes = (int) $presence->getTotalMinutes();
        // Same rounding as a single hourly line (hours to 4 decimals × rate, to the cent),
        // applied ONCE to the whole presence.
        $presenceTotalCents = (int) round((float) $this->roundMoney(round($totalMinutes / 60, 4) * (float) $rate->getAmount()) * 100);
        $order = PresenceAllocator::rankOrder(PrestationGrouping::allocationMembers($members));
        $cents = PresenceAllocator::allocateCents($presenceTotalCents, $shares, $order);
        $hours = round($storedShare / 60, 4);
        $memberIds = PrestationGrouping::ids($members);

        return [
            'beneficiaryType' => FinancialBeneficiaryType::INSTRUMENTIST,
            'beneficiaryFirm' => null,
            'beneficiaryInstrumentist' => $instrumentist,
            'lineType' => FinancialLineType::INSTRUMENTIST_HOURLY,
            'sourceType' => FinancialLineSourceType::MISSION_EXECUTION,
            'missionIntervention' => null,
            'materialLine' => null,
            'pricingRule' => null,
            'instrumentistRate' => $rate,
            'descriptionSnapshot' => sprintf('Prestation horaire (part multi-salles) — %s', $this->displayName($instrumentist)),
            'quantity' => number_format($hours, 4, '.', ''),
            'durationMinutes' => $storedShare,
            'unitAmount' => $rate->getAmount(),
            'totalAmount' => number_format($cents[$missionId] / 100, 2, '.', ''),
            'currency' => $rate->getCurrency(),
            'effectiveAt' => $effectiveAt,
            'snapshot' => [
                'instrumentistRateId' => $rate->getId(),
                'rateType' => $rate->getRateType()->value,
                'validFrom' => $rate->getValidFrom()->format('Y-m-d'),
                'validTo' => $rate->getValidTo()?->format('Y-m-d'),
                'instrumentistId' => $instrumentist->getId(),
                'instrumentistNameSnapshot' => $this->displayName($instrumentist),
                'durationMinutes' => $storedShare,
                'effectiveDurationSource' => EffectiveDurationSource::PRESENCE_SHARE->value,
                'presenceId' => $presence->getId(),
                'presenceRevision' => $presence->getRevision(),
                'presenceActualStartAt' => $presence->getActualStartAt()?->format(\DateTimeInterface::ATOM),
                'presenceActualEndAt' => $presence->getActualEndAt()?->format(\DateTimeInterface::ATOM),
                'presenceTotalMinutes' => $totalMinutes,
                'presenceTotalAmount' => number_format($presenceTotalCents / 100, 2, '.', ''),
                'prestationMissionIds' => $memberIds,
                'imputedMinutesByMission' => $shares,
                'imputedAmountByMission' => array_map(static fn (int $c) => number_format($c / 100, 2, '.', ''), $cents),
                'allocationRule' => PresenceAllocator::RULE,
            ],
        ];
    }

    /**
     * Lignes horaires approuvées/verrouillées des missions sœurs d'une présence.
     *
     * @param list<Mission> $members
     * @return FinancialCalculationLine[]
     */
    private function settledSiblingLines(Mission $mission, array $members): array
    {
        $siblings = array_values(array_filter($members, static fn (Mission $m) => $m->getId() !== $mission->getId()));
        if ($siblings === []) {
            return [];
        }

        return $this->em->createQueryBuilder()
            ->select('l', 'c')
            ->from(FinancialCalculationLine::class, 'l')
            ->join('l.financialCalculation', 'c')
            ->andWhere('c.mission IN (:siblings)')
            ->andWhere('c.status IN (:settled)')
            ->andWhere('l.lineType = :hourly')
            ->setParameter('siblings', $siblings)
            ->setParameter('settled', [FinancialCalculationStatus::APPROVED, FinancialCalculationStatus::LOCKED])
            ->setParameter('hourly', FinancialLineType::INSTRUMENTIST_HOURLY)
            ->getQuery()
            ->getResult();
    }

    /**
     * D-156 — ids des missions de la même prestation dynamique qui portent, comme $mission,
     * leurs propres heures réelles (aucune présence partagée) : situation historique où une
     * même heure simultanée serait comptée deux fois.
     *
     * @return list<int>
     */
    private function siblingsWithOwnHours(Mission $mission): array
    {
        if (!PrestationEncodingService::hasOwnHours($mission)) {
            return [];
        }
        $ids = [];
        foreach ($this->prestationGroups->groupOf($mission) as $sibling) {
            if ($sibling->getId() !== $mission->getId() && PrestationEncodingService::hasOwnHours($sibling)) {
                $ids[] = (int) $sibling->getId();
            }
        }

        return $ids;
    }

    /**
     * D-156 — une ligne horaire calculée sur une présence partagée n'est approuvable que si
     * la présence n'a pas changé depuis (même révision) : sinon le calcul doit être refait.
     * La présence est verrouillée pour sérialiser l'approbation avec une correction d'heures.
     */
    private function assertSharedPresenceStillCurrent(FinancialCalculation $calculation): void
    {
        foreach ($calculation->getLines() as $line) {
            $snapshot = $line->getSnapshot();
            if ($line->getLineType() !== FinancialLineType::INSTRUMENTIST_HOURLY || !isset($snapshot['presenceId'])) {
                continue;
            }
            $presence = $this->em->find(WorkedPresence::class, (int) $snapshot['presenceId'], LockMode::PESSIMISTIC_WRITE);
            if ($presence === null || $presence->getRevision() !== (int) $snapshot['presenceRevision']) {
                throw new FinancialCalculationIneligibleException('The shared presence of this multi-room prestation changed since this calculation: recalculate it before approving.');
            }
        }
    }

    /** @param FinancialCalculationAnomaly[] &$anomalies */
    private function resolveInstrumentistConsultationLine(User $instrumentist, \DateTimeImmutable $effectiveAt, array &$anomalies): ?array
    {
        try {
            $rate = $this->instrumentistRateResolver->resolve($instrumentist, InstrumentistRateType::CONSULTATION_FEE, $effectiveAt);
        } catch (InstrumentistRateConflictException $conflict) {
            $anomalies[] = $this->instrumentistRateConflictAnomaly($instrumentist, InstrumentistRateType::CONSULTATION_FEE, $conflict);
            return null;
        }
        if ($rate === null) {
            $anomalies[] = new FinancialCalculationAnomaly(
                'MISSING_INSTRUMENTIST_RATE',
                sprintf('No active CONSULTATION_FEE InstrumentistRate for instrumentist=%d at %s.', $instrumentist->getId(), $effectiveAt->format('Y-m-d')),
                ['instrumentistId' => $instrumentist->getId(), 'rateType' => InstrumentistRateType::CONSULTATION_FEE->value],
            );
            return null;
        }

        $unitAmount = $rate->getAmount();
        $totalAmount = $this->roundMoney((float) $unitAmount);

        return [
            'beneficiaryType' => FinancialBeneficiaryType::INSTRUMENTIST,
            'beneficiaryFirm' => null,
            'beneficiaryInstrumentist' => $instrumentist,
            'lineType' => FinancialLineType::INSTRUMENTIST_CONSULTATION_FEE,
            'sourceType' => FinancialLineSourceType::MISSION_EXECUTION,
            'missionIntervention' => null,
            'materialLine' => null,
            'pricingRule' => null,
            'instrumentistRate' => $rate,
            'descriptionSnapshot' => sprintf('Consultation — %s', $this->displayName($instrumentist)),
            'quantity' => '1.0000',
            'durationMinutes' => null,
            'unitAmount' => $unitAmount,
            'totalAmount' => $totalAmount,
            'currency' => $rate->getCurrency(),
            'effectiveAt' => $effectiveAt,
            'snapshot' => [
                'instrumentistRateId' => $rate->getId(),
                'rateType' => $rate->getRateType()->value,
                'validFrom' => $rate->getValidFrom()->format('Y-m-d'),
                'validTo' => $rate->getValidTo()?->format('Y-m-d'),
                'instrumentistId' => $instrumentist->getId(),
                'instrumentistNameSnapshot' => $this->displayName($instrumentist),
            ],
        ];
    }

    /** @param array<string, mixed> $spec */
    private function hydrateLine(array $spec): FinancialCalculationLine
    {
        $line = new FinancialCalculationLine();
        $line->setBeneficiaryType($spec['beneficiaryType']);
        $line->setBeneficiaryFirm($spec['beneficiaryFirm']);
        $line->setBeneficiaryInstrumentist($spec['beneficiaryInstrumentist']);
        $line->setLineType($spec['lineType']);
        $line->setSourceType($spec['sourceType']);
        $line->setMissionIntervention($spec['missionIntervention']);
        $line->setMaterialLine($spec['materialLine']);
        $line->setPricingRule($spec['pricingRule']);
        $line->setInstrumentistRate($spec['instrumentistRate']);
        $line->setDescriptionSnapshot($spec['descriptionSnapshot']);
        $line->setQuantity($spec['quantity']);
        $line->setDurationMinutes($spec['durationMinutes']);
        $line->setUnitAmount($spec['unitAmount']);
        $line->setGrossAmount($spec['grossAmount'] ?? $spec['totalAmount']);
        $line->setAdjustmentAmount($spec['adjustmentAmount'] ?? '0.00');
        $line->setTotalAmount($spec['totalAmount']);
        $line->setCurrency($spec['currency']);
        $line->setEffectiveAt($spec['effectiveAt']);
        $line->setSnapshot($spec['snapshot']);
        $line->setWarnings($spec['warnings'] ?? []);
        return $line;
    }

    /** §11 — politique d'arrondi unique : 2 décimales, une seule fois, jamais en cascade. */
    private function roundMoney(float $amount): string
    {
        return number_format(round($amount, 2), 2, '.', '');
    }

    private function displayName(User $user): string
    {
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));
        return $name !== '' ? $name : $user->getEmail();
    }

    /** §25 du lot — contenu minimal de chaque événement FINANCIAL_CALCULATION_*. */
    private function instrumentistRateConflictAnomaly(User $instrumentist, InstrumentistRateType $rateType, InstrumentistRateConflictException $conflict): FinancialCalculationAnomaly
    {
        return new FinancialCalculationAnomaly(
            'CONFLICTING_INSTRUMENTIST_RATE',
            $conflict->getMessage(),
            ['instrumentistId' => $instrumentist->getId(), 'rateType' => $rateType->value, 'conflictingRules' => $conflict->ratesSnapshot()],
        );
    }

    private function summaryPayload(FinancialCalculation $calculation): array
    {
        return [
            'financialCalculationId' => $calculation->getId(),
            'version' => $calculation->getVersion(),
            'status' => $calculation->getStatus()->value,
            'effectiveAt' => $calculation->getEffectiveAt()?->format('Y-m-d'),
            'totalsByCurrency' => $calculation->totalsByCurrency(),
            'instrumentistHoursPending' => $calculation->isInstrumentistHoursPending(),
            'supplementOfCalculationId' => $calculation->getSupplementOf()?->getId(),
        ];
    }
}
