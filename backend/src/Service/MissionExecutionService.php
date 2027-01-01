<?php

namespace App\Service;

use App\Dto\EffectiveDuration;
use App\Entity\Mission;
use App\Entity\MissionExecution;
use App\Entity\MissionExecutionDispute;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\DisputeReasonCode;
use App\Enum\DisputeStatus;
use App\Enum\EffectiveDurationSource;
use App\Enum\HoursSource;
use App\Exception\EncodingConcurrencyException;
use App\Exception\PrestationConflictException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Lot 1 (Exécution & Valorisation) — point d'entrée métier unique pour le RÉALISÉ
 * d'une mission (§8 du lot). Remplace les méthodes service/dispute qui vivaient dans
 * InstrumentistServiceManager — le reste de ce manager (gestion administrative des
 * instrumentistes : création, tarifs, sites, planning) est hors périmètre de ce lot et
 * n'est pas touché.
 *
 * Ne contient aucune logique financière : ni montant, ni tarif, ni statut financier.
 * resolveEffectiveDuration() est le seul point d'extension prévu pour le futur moteur
 * FinancialCalculation (§11 du lot) — un simple calcul de durée, jamais un calcul de coût.
 */
final class MissionExecutionService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditService $audit,
        // D-171 — optional only so plain unit tests can build the service; always autowired.
        private readonly ?MissionEncodingLock $encodingLock = null,
    ) {}

    /**
     * §3.1 — résolution centralisée et testable de la durée effective : horaires réels
     * si connus, sinon durée explicite déclarée, sinon repli sur le planifié
     * (Mission.startAt/endAt). Ne crée jamais de MissionExecution (lecture seule) — une
     * mission sans exécution déclarée retourne simplement la durée planifiée.
     */
    public function resolveEffectiveDuration(Mission $mission): EffectiveDuration
    {
        return self::resolveDuration($mission);
    }

    /**
     * Forme statique de resolveEffectiveDuration() — pure fonction de Mission/MissionExecution
     * (aucune dépendance) — pour les appelants sans conteneur (Voter, MissionActionsService via
     * MissionHoursReminderPolicy) : une seule définition de "heures réelles connues".
     */
    public static function resolveDuration(Mission $mission): EffectiveDuration
    {
        $execution = $mission->getExecution();

        // D-156 — mission liée à une présence partagée (prestation multi-salles) : sa durée
        // effective est SA PART IMPUTÉE de la présence (écrite par WorkedPresenceService),
        // jamais la présence entière — la somme des parts du groupe = la présence réelle.
        // Présence encore incomplète : aucune part, repli planifié explicitement étiqueté
        // (que la valorisation refuse — MISSING_ACTUAL_HOURS, D-144).
        if ($execution !== null && $execution->getPresence() !== null) {
            if ($execution->getActualDurationMinutes() !== null) {
                return new EffectiveDuration($execution->getActualDurationMinutes(), EffectiveDurationSource::PRESENCE_SHARE);
            }
            $execution = null;
        }

        if ($execution !== null) {
            $start = $execution->getActualStartAt();
            $end   = $execution->getActualEndAt();

            if ($start !== null && $end !== null) {
                // D-146 bis — heures prestées = fin − début, aucune pause déduite
                // (mission_execution.break_minutes n'a plus d'effet, voir docs/decisions.md).
                $minutes = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
                return new EffectiveDuration(max(0, $minutes), EffectiveDurationSource::ACTUAL_TIMES);
            }

            if ($execution->getActualDurationMinutes() !== null) {
                return new EffectiveDuration($execution->getActualDurationMinutes(), EffectiveDurationSource::ACTUAL_EXPLICIT);
            }
        }

        $plannedStart = $mission->getStartAt();
        $plannedEnd   = $mission->getEndAt();
        $plannedMinutes = ($plannedStart !== null && $plannedEnd !== null)
            ? max(0, (int) round(($plannedEnd->getTimestamp() - $plannedStart->getTimestamp()) / 60))
            : 0;

        return new EffectiveDuration($plannedMinutes, EffectiveDurationSource::PLANNED);
    }

    /** Lecture seule — ne crée jamais de MissionExecution (voir findOrCreateExecution()). */
    public function getExecution(Mission $mission): ?MissionExecution
    {
        return $mission->getExecution();
    }

    /**
     * Création paresseuse : seules les écritures (updateActuals(), openDispute()) créent
     * une MissionExecution — une simple consultation n'en persiste jamais une vide.
     */
    public function findOrCreateExecution(Mission $mission, User $actor): MissionExecution
    {
        $execution = $mission->getExecution();
        if ($execution !== null) {
            return $execution;
        }

        $execution = new MissionExecution();
        $execution->setMission($mission);

        $this->em->persist($execution);
        // Synchronise le graphe en mémoire — Doctrine ne le fait pas automatiquement
        // depuis le seul FK côté propriétaire (même correction que Lot 7, addComment()).
        $mission->setExecution($execution);

        $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTION_CREATED);
        $this->em->flush();

        return $execution;
    }

    /**
     * §3.2 — règle de cohérence unique : si actualStartAt ET actualEndAt sont connus
     * (dans l'état résultant, pas seulement dans cette requête), la durée est TOUJOURS
     * dérivée des deux horaires (fin − début, aucune pause déduite — D-146 bis) — jamais deux sources de
     * vérité. Une durée explicite fournie dans la même requête qui contredirait cette
     * dérivation est un 422, jamais une acceptation silencieuse (§3.2 : "ne pas accepter
     * silencieusement des valeurs contradictoires").
     *
     * D-143 — encodage progressif : un horaire seul (typiquement le début, saisi le matin
     * au bloc) est désormais accepté comme BROUILLON. Il ne décrit aucune durée (la durée
     * enregistrée n'est pas touchée) et ne suffit jamais à soumettre l'encodage
     * (EncodingCompletenessService). Les horaires planifiés ne sont jamais copiés ici.
     *
     * Idempotent : appeler deux fois avec les mêmes valeurs ne produit qu'un seul
     * AuditEvent (aucun changement détecté au deuxième appel → aucun événement).
     */
    public function updateActuals(
        Mission $mission,
        User $actor,
        ?\DateTimeImmutable $actualStartAt,
        ?\DateTimeImmutable $actualEndAt,
        ?int $actualDurationMinutes,
        ?HoursSource $hoursSource,
        ?string $expectedVersion = null,
    ): MissionExecution {
        // D-156 — une mission liée à une présence partagée n'a jamais ses propres heures :
        // elles se corrigent sur la prestation (WorkedPresenceService), une seule fois.
        if ($mission->getExecution()?->getPresence() !== null) {
            throw new PrestationConflictException(
                PrestationConflictException::PRESTATION_REQUIRES_COMMON_HOURS,
                'Les heures de cette mission sont les heures communes de sa prestation multi-salles : corrigez-les sur la prestation.',
                ['missionId' => $mission->getId(), 'presenceId' => $mission->getExecution()->getPresence()->getId()],
            );
        }

        $write = fn (): MissionExecution => $this->writeActuals($mission, $actor, $actualStartAt, $actualEndAt, $actualDurationMinutes, $hoursSource);
        if ($this->encodingLock === null) {
            return $write();
        }

        // D-171 — sous le verrou de la mission (jamais d'heures écrites sur un encodage validé
        // entre-temps) ; heures déclarées après une validation sans heures : elles doivent
        // encore manquer en base (jamais deux déclarations concurrentes).
        $pending = MissionEncodingCorrectionPolicy::hoursPendingAfterValidation($mission);
        $verify = function () use ($mission, $pending, $expectedVersion): void {
            if ($pending) {
                $this->encodingLock->assertHoursStillMissing($mission);
            }
            if ($expectedVersion !== null) {
                $this->assertHoursVersion($mission, $expectedVersion);
            }
        };

        return $this->encodingLock->run($mission, $write, $verify);
    }

    /**
     * BL-142 — version des heures : une empreinte de leur valeur, « 0 » tant que rien n'est déclaré. Renvoyée en If-Match,
     * elle évite qu'une saisie faite sur un autre appareil soit écrasée en silence.
     */
    public static function hoursVersion(?MissionExecution $execution): string
    {
        $values = [
            $execution?->getActualStartAt()?->getTimestamp(),
            $execution?->getActualEndAt()?->getTimestamp(),
            $execution?->getActualDurationMinutes(),
        ];

        return array_filter($values, static fn (?int $v) => $v !== null) === [] ? '0' : substr(hash('sha256', json_encode($values, \JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** Sous le verrou de la mission : les heures réellement enregistrées, jamais celles lues au début de la requête. */
    private function assertHoursVersion(Mission $mission, string $expected): void
    {
        $execution = $mission->getExecution();
        if ($execution !== null) {
            $this->em->refresh($execution);
        } elseif ($this->em->getConnection()->fetchOne('SELECT 1 FROM mission_execution WHERE mission_id = ? AND (actual_start_at IS NOT NULL OR actual_end_at IS NOT NULL OR actual_duration_minutes IS NOT NULL)', [$mission->getId()]) !== false) {
            throw EncodingConcurrencyException::modified(EncodingConcurrencyException::SUBJECT_HOURS);
        }
        if (!hash_equals(self::hoursVersion($execution), $expected)) {
            throw EncodingConcurrencyException::modified(EncodingConcurrencyException::SUBJECT_HOURS);
        }
    }

    private function writeActuals(
        Mission $mission,
        User $actor,
        ?\DateTimeImmutable $actualStartAt,
        ?\DateTimeImmutable $actualEndAt,
        ?int $actualDurationMinutes,
        ?HoursSource $hoursSource,
    ): MissionExecution {
        $execution = $this->findOrCreateExecution($mission, $actor);

        // D-153 — the values before this call, for the before/after of the audit trail.
        $previousStart    = $execution->getActualStartAt();
        $previousEnd      = $execution->getActualEndAt();
        $previousDuration = $execution->getActualDurationMinutes();
        $previousSource   = $execution->getHoursSource();

        $resultStart = $actualStartAt ?? $execution->getActualStartAt();
        $resultEnd   = $actualEndAt ?? $execution->getActualEndAt();
        $explicitDurationThisCall = $actualDurationMinutes !== null;
        $resultDuration = $actualDurationMinutes ?? $execution->getActualDurationMinutes();

        if ($resultStart !== null && $resultEnd !== null) {
            if ($resultEnd <= $resultStart) {
                throw new UnprocessableEntityHttpException("L'heure de fin doit être postérieure à l'heure de début.");
            }

            $derivedMinutes = (int) round(($resultEnd->getTimestamp() - $resultStart->getTimestamp()) / 60);

            if ($explicitDurationThisCall && $actualDurationMinutes !== $derivedMinutes) {
                throw new UnprocessableEntityHttpException(sprintf(
                    'actualDurationMinutes (%d) est incohérent avec la durée calculée depuis actualStartAt/actualEndAt (%d).',
                    $actualDurationMinutes,
                    $derivedMinutes,
                ));
            }

            $resultDuration = $derivedMinutes;
        }

        $durationChanged = $execution->getActualDurationMinutes() !== $resultDuration;
        $startChanged     = $execution->getActualStartAt()?->getTimestamp() !== $resultStart?->getTimestamp();
        $endChanged       = $execution->getActualEndAt()?->getTimestamp() !== $resultEnd?->getTimestamp();
        $sourceChanged    = $hoursSource !== null && $execution->getHoursSource() !== $hoursSource;
        $anythingChanged  = $durationChanged || $startChanged || $endChanged || $sourceChanged;

        $execution->setActualStartAt($resultStart);
        $execution->setActualEndAt($resultEnd);
        $execution->setActualDurationMinutes($resultDuration);
        if ($hoursSource !== null) {
            $execution->setHoursSource($hoursSource);
        }

        if ($anythingChanged) {
            // D-153 — before/after of every hours field, whoever corrects them (instrumentist,
            // manager): the correction history reads it as is, never recomputed.
            $beforeAfter = [
                'previousActualStartAt'         => $previousStart?->format(\DateTimeInterface::ATOM),
                'actualStartAt'                 => $resultStart?->format(\DateTimeInterface::ATOM),
                'previousActualEndAt'           => $previousEnd?->format(\DateTimeInterface::ATOM),
                'actualEndAt'                   => $resultEnd?->format(\DateTimeInterface::ATOM),
                'previousActualDurationMinutes' => $previousDuration,
                'previousHoursSource'           => $previousSource?->value,
            ];
            if ($durationChanged) {
                $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTION_DURATION_CHANGED, [
                    'actualDurationMinutes' => $resultDuration,
                    'effectiveDurationSource' => ($resultStart !== null && $resultEnd !== null)
                        ? EffectiveDurationSource::ACTUAL_TIMES->value
                        : EffectiveDurationSource::ACTUAL_EXPLICIT->value,
                    'hoursSource' => $execution->getHoursSource()?->value,
                ] + $beforeAfter);
            } else {
                $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTION_UPDATED, [
                    'hoursSource' => $hoursSource?->value,
                    'actualDurationMinutes' => $resultDuration,
                ] + $beforeAfter);
            }
            $this->em->flush();
        }

        return $execution;
    }

    /** §6 — même mécanique que ServiceHoursDispute : une seule contestation OPEN à la fois. */
    public function openDispute(Mission $mission, MissionExecution $execution, User $surgeon, DisputeReasonCode $reasonCode, ?string $comment): MissionExecutionDispute
    {
        $existingOpen = $this->em->getRepository(MissionExecutionDispute::class)->findOneBy([
            'missionExecution' => $execution,
            'status' => DisputeStatus::OPEN,
        ]);
        if ($existingOpen !== null) {
            throw new BadRequestHttpException('An open dispute already exists for this execution');
        }

        $dispute = new MissionExecutionDispute();
        $dispute
            ->setMission($mission)
            ->setMissionExecution($execution)
            ->setRaisedBy($surgeon)
            ->setReasonCode($reasonCode)
            ->setComment($comment);

        $this->em->persist($dispute);
        $execution->getDisputes()->add($dispute);

        $this->audit->record($mission, $surgeon, AuditEventType::MISSION_EXECUTION_DISPUTE_OPENED, [
            'reasonCode' => $reasonCode->value,
        ]);
        $this->em->flush();

        return $dispute;
    }

    /** §6 — le manager traite (statut) et/ou commente la résolution. Workflow inchangé. */
    public function updateDispute(MissionExecutionDispute $dispute, User $actor, ?DisputeStatus $status, ?string $resolutionComment): MissionExecutionDispute
    {
        if ($status !== null) {
            $dispute->setStatus($status);
        }
        if ($resolutionComment !== null) {
            $dispute->setResolutionComment($resolutionComment);
        }

        $mission = $dispute->getMission();

        if ($status === DisputeStatus::RESOLVED) {
            $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTION_DISPUTE_RESOLVED, [
                'disputeId' => $dispute->getId(),
                'resolutionComment' => $resolutionComment,
            ]);
        } elseif ($status === DisputeStatus::REJECTED) {
            $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTION_DISPUTE_REJECTED, [
                'disputeId' => $dispute->getId(),
                'resolutionComment' => $resolutionComment,
            ]);
        }

        $this->em->flush();

        return $dispute;
    }

    /** @return array{items: MissionExecutionDispute[], total: int, page: int, limit: int} */
    public function listDisputes(?string $status, int $page = 1, int $limit = 20): array
    {
        $qb = $this->em->getRepository(MissionExecutionDispute::class)
            ->createQueryBuilder('d')
            ->leftJoin('d.mission', 'm')->addSelect('m')
            ->leftJoin('d.missionExecution', 'e')->addSelect('e')
            ->orderBy('d.id', 'DESC');

        if ($status !== null) {
            $qb->andWhere('d.status = :status')->setParameter('status', $status);
        }

        $qb->setMaxResults($limit)->setFirstResult(($page - 1) * $limit);

        $paginator = new Paginator($qb);

        return [
            'items' => iterator_to_array($paginator->getIterator()),
            'total' => count($paginator),
            'page' => $page,
            'limit' => $limit,
        ];
    }

    public function getExecutionOr404(int $id): MissionExecution
    {
        return $this->em->find(MissionExecution::class, $id) ?? throw new NotFoundHttpException('Execution not found');
    }

    public function getDisputeOr404(int $id): MissionExecutionDispute
    {
        return $this->em->find(MissionExecutionDispute::class, $id) ?? throw new NotFoundHttpException('Dispute not found');
    }
}
