<?php

namespace App\Service;

use App\Entity\Absence;
use App\Entity\Mission;
use App\Entity\PlanningAlert;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\PlanningAlertStatus;
use App\Enum\PlanningAlertType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Shared alert idempotency/resolution logic used by both AbsenceImpactService and
 * PlanningOccurrenceExceptionService, so "don't create a duplicate" and "resolve, never
 * silently delete" are implemented exactly once.
 *
 * An alert is never auto-resolved by deleting the row — resolution always sets status +
 * resolvedAt + resolutionNote, preserving full history.
 */
class PlanningAlertService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {}

    /**
     * Returns the existing OPEN/ACKNOWLEDGED alert for this (mission, type) combination, if
     * one already exists — the anti-duplicate guard.
     *
     * Deliberately does NOT key on `absence`: a single Mission can be covered by more than
     * one Absence row for the same person (e.g. a continuous range plus an isolated day that
     * falls inside it) and must still only ever raise one alert. `$absence` is kept as a
     * parameter purely so callers can attribute/snapshot the triggering row on first creation.
     */
    public function findActiveAlert(Mission $mission, PlanningAlertType $type, ?Absence $absence): ?PlanningAlert
    {
        return $this->em->createQueryBuilder()
            ->select('a')
            ->from(PlanningAlert::class, 'a')
            ->where('a.mission = :mission')
            ->andWhere('a.type = :type')
            ->andWhere('a.status IN (:openStatuses)')
            ->setParameter('mission', $mission)
            ->setParameter('type', $type)
            ->setParameter('openStatuses', [PlanningAlertStatus::OPEN, PlanningAlertStatus::ACKNOWLEDGED])
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Idempotent creation: if an active alert already covers this exact situation, returns it
     * unchanged (created=false). Otherwise persists a new PlanningAlert (created=true).
     *
     * @return array{alert: PlanningAlert, created: bool}
     */
    public function createIfNotDuplicate(Mission $mission, PlanningAlertType $type, ?Absence $absence, array $snapshot): array
    {
        $existing = $this->findActiveAlert($mission, $type, $absence);
        if ($existing !== null) {
            return ['alert' => $existing, 'created' => false];
        }

        $alert = new PlanningAlert();
        $alert->setMission($mission);
        $alert->setType($type);
        $alert->setAbsence($absence);
        $alert->setSnapshotJson($snapshot);
        $this->em->persist($alert);

        return ['alert' => $alert, 'created' => true];
    }

    /**
     * D-167 — every alert (any status, oldest first) of one conflicting pair: the alert
     * holder $anchor (the lower-id mission), the other mission and the person, as carried by
     * snapshotJson since D-091. One anchor can hold several pairs (one per conflict).
     *
     * @return PlanningAlert[]
     */
    public function findConflictAlertsForPair(Mission $anchor, PlanningAlertType $type, int $conflictingMissionId, int $personId): array
    {
        /** @var PlanningAlert[] $alerts */
        $alerts = $this->em->createQueryBuilder()
            ->select('a')
            ->from(PlanningAlert::class, 'a')
            ->where('a.mission = :mission')
            ->andWhere('a.type = :type')
            ->setParameter('mission', $anchor)
            ->setParameter('type', $type)
            ->orderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return array_values(array_filter($alerts, static function (PlanningAlert $alert) use ($conflictingMissionId, $personId): bool {
            $snapshot = $alert->getSnapshotJson();
            return (int) ($snapshot['conflictingMissionId'] ?? 0) === $conflictingMissionId
                && (int) ($snapshot['personId'] ?? 0) === $personId;
        }));
    }

    /**
     * D-167 — every OPEN/ACKNOWLEDGED SURGEON_CONFLICT/INSTRUMENTIST_CONFLICT alert in which
     * one of these missions takes part, whichever side: as the alert holder (mission_id) or
     * as the conflicting mission recorded in its snapshot. The second side lives in JSON, so
     * it is matched in SQL (MySQL JSON_EXTRACT), restricted to active conflict alerts by the
     * status index — never by scanning the history.
     *
     * @param int[] $missionIds
     * @return PlanningAlert[]
     */
    public function findActiveConflictAlertsInvolving(array $missionIds): array
    {
        $missionIds = array_values(array_unique(array_map('intval', $missionIds)));
        if ($missionIds === []) {
            return [];
        }

        $ids = $this->em->getConnection()->fetchFirstColumn(
            "SELECT id FROM planning_alert
              WHERE status IN (:statuses) AND type IN (:types)
                AND (mission_id IN (:missionIds)
                     OR CAST(JSON_UNQUOTE(JSON_EXTRACT(snapshot_json, '$.conflictingMissionId')) AS UNSIGNED) IN (:missionIds))
              ORDER BY id",
            [
                'statuses'   => [PlanningAlertStatus::OPEN->value, PlanningAlertStatus::ACKNOWLEDGED->value],
                'types'      => [PlanningAlertType::SURGEON_CONFLICT->value, PlanningAlertType::INSTRUMENTIST_CONFLICT->value],
                'missionIds' => $missionIds,
            ],
            [
                'statuses'   => ArrayParameterType::STRING,
                'types'      => ArrayParameterType::STRING,
                'missionIds' => ArrayParameterType::INTEGER,
            ],
        );

        if ($ids === []) {
            return [];
        }

        return $this->em->getRepository(PlanningAlert::class)->findBy(['id' => array_map('intval', $ids)], ['id' => 'ASC']);
    }

    /** @return PlanningAlert[] all OPEN/ACKNOWLEDGED alerts currently tied to this absence. */
    public function findActiveAlertsForAbsence(Absence $absence): array
    {
        return $this->em->createQueryBuilder()
            ->select('a')
            ->from(PlanningAlert::class, 'a')
            ->where('a.absence = :absence')
            ->andWhere('a.status IN (:openStatuses)')
            ->setParameter('absence', $absence)
            ->setParameter('openStatuses', [PlanningAlertStatus::OPEN, PlanningAlertStatus::ACKNOWLEDGED])
            ->getQuery()
            ->getResult();
    }

    /**
     * Resolves (never deletes) every active alert tied to this absence — used when the
     * absence is deleted or no longer overlaps any mission.
     *
     * @return PlanningAlert[] the alerts that were resolved
     */
    public function resolveAllForAbsence(Absence $absence, string $note, ?User $by = null): array
    {
        $alerts = $this->findActiveAlertsForAbsence($absence);
        foreach ($alerts as $alert) {
            $alert->resolve($by, $note);
        }
        return $alerts;
    }

    // ── Manager-facing transitions (Batch 4) ─────────────────────────────────
    //
    // Same-state re-application is idempotent (returns changed=false, alert untouched —
    // the FIRST resolution/ignore wins and its resolvedBy/note/resolvedAt are preserved).
    // Crossing between the two terminal states (RESOLVED <-> IGNORED) is rejected as a
    // genuine conflict (409) — that is a deliberate decision, not a repeat of the same one.

    /** @return bool true if the alert's status actually changed */
    public function acknowledge(PlanningAlert $alert, User $by): bool
    {
        return match ($alert->getStatus()) {
            PlanningAlertStatus::OPEN => $this->mutate($alert, fn () => $alert->acknowledge($by)),
            PlanningAlertStatus::ACKNOWLEDGED => false,
            PlanningAlertStatus::RESOLVED, PlanningAlertStatus::IGNORED => throw new ConflictHttpException(sprintf(
                "Impossible d'acquitter une alerte déjà %s.", $alert->getStatus()->value
            )),
        };
    }

    /** @return bool true if the alert's status actually changed */
    public function resolve(PlanningAlert $alert, ?User $by, string $note): bool
    {
        // D-152 — an incompatibility conflict is closed by its effective resolution only.
        if ($alert->isOpenOrAcknowledged() && $this->isUnresolvedIncompatibilityConflict($alert)) {
            throw new ConflictHttpException("Ce conflit d'incompatibilité est toujours actif : réaffectez la mission, ouvrez-la au pool ou levez l'incompatibilité.");
        }

        return match ($alert->getStatus()) {
            PlanningAlertStatus::OPEN, PlanningAlertStatus::ACKNOWLEDGED => $this->mutate($alert, fn () => $alert->resolve($by, $note)),
            PlanningAlertStatus::RESOLVED => false,
            PlanningAlertStatus::IGNORED => throw new ConflictHttpException("Impossible de résoudre une alerte déjà ignorée."),
        };
    }

    /** @return bool true if the alert's status actually changed */
    public function ignore(PlanningAlert $alert, User $by, string $note): bool
    {
        // D-152 — an active incompatibility is never ignored: no « maintenir l'affectation ».
        if ($alert->getType() === PlanningAlertType::SURGEON_INCOMPATIBILITY) {
            throw new ConflictHttpException("Un conflit d'incompatibilité ne peut pas être ignoré : réaffectez la mission, ouvrez-la au pool ou levez l'incompatibilité.");
        }

        return match ($alert->getStatus()) {
            PlanningAlertStatus::OPEN, PlanningAlertStatus::ACKNOWLEDGED => $this->mutate($alert, fn () => $alert->ignore($by, $note)),
            PlanningAlertStatus::IGNORED => false,
            PlanningAlertStatus::RESOLVED => throw new ConflictHttpException("Impossible d'ignorer une alerte déjà résolue."),
        };
    }

    /**
     * D-152 — the mission still holds the incompatible instrumentist and the incompatibility is
     * still active: nothing has really been resolved yet.
     */
    public function isUnresolvedIncompatibilityConflict(PlanningAlert $alert): bool
    {
        if ($alert->getType() !== PlanningAlertType::SURGEON_INCOMPATIBILITY) {
            return false;
        }

        $mission       = $alert->getMission();
        $instrumentist = $mission->getInstrumentist();
        $surgeon       = $mission->getSurgeon();
        if ($instrumentist === null || $surgeon === null
            || !in_array($mission->getStatus(), [MissionStatus::ASSIGNED, MissionStatus::IN_PROGRESS], true)) {
            return false;
        }

        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM surgeon_instrumentist_incompatibility WHERE surgeon_id = ? AND instrumentist_id = ? AND lifted_at IS NULL',
            [$surgeon->getId(), $instrumentist->getId()],
        );
    }

    private function mutate(PlanningAlert $alert, callable $mutator): bool
    {
        $mutator();
        return true;
    }

    // ── Search (Batch 4) ──────────────────────────────────────────────────────

    /**
     * @param array{status?: PlanningAlertStatus, type?: PlanningAlertType, siteId?: int,
     *              surgeonId?: int, instrumentistId?: int, missionStatus?: MissionStatus,
     *              from?: \DateTimeImmutable, to?: \DateTimeImmutable} $filters
     * @return array{items: PlanningAlert[], total: int}
     */
    public function search(array $filters, int $page, int $limit): array
    {
        $apply = function (QueryBuilder $qb) use ($filters): QueryBuilder {
            $qb->join('a.mission', 'm');

            if (isset($filters['status'])) {
                $qb->andWhere('a.status = :status')->setParameter('status', $filters['status']);
            }
            if (isset($filters['type'])) {
                $qb->andWhere('a.type = :type')->setParameter('type', $filters['type']);
            }
            if (isset($filters['siteId'])) {
                $qb->andWhere('m.site = :siteId')->setParameter('siteId', $filters['siteId']);
            }
            if (isset($filters['surgeonId'])) {
                $qb->andWhere('m.surgeon = :surgeonId')->setParameter('surgeonId', $filters['surgeonId']);
            }
            if (isset($filters['instrumentistId'])) {
                $qb->andWhere('m.instrumentist = :instrumentistId')->setParameter('instrumentistId', $filters['instrumentistId']);
            }
            if (isset($filters['missionStatus'])) {
                $qb->andWhere('m.status = :missionStatus')->setParameter('missionStatus', $filters['missionStatus']);
            }
            if (isset($filters['from'])) {
                $qb->andWhere('m.startAt >= :from')->setParameter('from', $filters['from']);
            }
            if (isset($filters['to'])) {
                $qb->andWhere('m.startAt <= :to')->setParameter('to', $filters['to']);
            }

            return $qb;
        };

        $total = (int) $apply(
            $this->em->createQueryBuilder()->select('COUNT(a.id)')->from(PlanningAlert::class, 'a')
        )->getQuery()->getSingleScalarResult();

        $items = $apply(
            $this->em->createQueryBuilder()->select('a', 'm')->from(PlanningAlert::class, 'a')
                ->orderBy('a.detectedAt', 'DESC')
                ->setFirstResult(($page - 1) * $limit)
                ->setMaxResults($limit)
        )->getQuery()->getResult();

        return ['items' => $items, 'total' => $total];
    }

    // ── Serialization & action-flag recommendations (Batch 4) ───────────────

    public function serialize(PlanningAlert $alert): array
    {
        $mission = $alert->getMission();
        $absence = $alert->getAbsence();
        $resolvedBy = $alert->getResolvedBy();

        return [
            'id'             => $alert->getId(),
            'type'           => $alert->getType()->value,
            'status'         => $alert->getStatus()->value,
            'detectedAt'     => $alert->getDetectedAt()->format(\DateTimeInterface::ATOM),
            'resolvedAt'     => $alert->getResolvedAt()?->format(\DateTimeInterface::ATOM),
            'resolvedBy'     => $resolvedBy !== null ? $this->serializeUserRef($resolvedBy) : null,
            'resolutionNote' => $alert->getResolutionNote(),
            'mission'        => $this->serializeMission($mission),
            'absence'        => $absence !== null ? [
                'id'        => $absence->getId(),
                'dateStart' => $absence->getDateStart()->format('Y-m-d'),
                'dateEnd'   => $absence->getDateEnd()->format('Y-m-d'),
                'reason'    => $absence->getReason(),
            ] : null,
            'conflict' => $this->serializeConflict($alert),
            // D-158 — snapshot value (MISSION_STARTED | ACTIVITY_ENCODED | null): why the absent
            // surgeon's mission was left for the manager instead of being cancelled automatically.
            'autoActionBlockedReason' => $alert->getSnapshotJson()['autoActionBlockedReason'] ?? null,
            // D-158 — other absences covering the same problem (one alert, every reference kept).
            'relatedAbsenceIds' => array_map('intval', $alert->getSnapshotJson()['relatedAbsenceIds'] ?? []),
            'actions' => $this->computeActionFlags($alert),
        ];
    }

    /**
     * SURGEON_CONFLICT/INSTRUMENTIST_CONFLICT carry the conflicting mission's site/schedule
     * in snapshotJson (D-091) — never re-derived from a live query at read time, since the
     * conflicting mission may since have been resolved/changed and the alert should still
     * show what was true when it was detected.
     */
    private function serializeConflict(PlanningAlert $alert): ?array
    {
        if (!in_array($alert->getType(), [PlanningAlertType::SURGEON_CONFLICT, PlanningAlertType::INSTRUMENTIST_CONFLICT], true)) {
            return null;
        }

        $snapshot = $alert->getSnapshotJson();
        if (!isset($snapshot['conflictingMissionId'])) {
            return null;
        }

        return [
            'personName'           => $snapshot['personName']           ?? null,
            'missionSiteName'      => $snapshot['missionSiteName']      ?? null,
            'missionStartAt'       => $snapshot['missionStartAt']       ?? null,
            'missionEndAt'         => $snapshot['missionEndAt']         ?? null,
            'conflictingMissionId' => $snapshot['conflictingMissionId'],
            'conflictingSiteName'  => $snapshot['conflictingSiteName']  ?? null,
            'conflictingStartAt'   => $snapshot['conflictingStartAt']   ?? null,
            'conflictingEndAt'     => $snapshot['conflictingEndAt']     ?? null,
            'crossSite'            => $snapshot['crossSite']            ?? null,
        ];
    }

    private function serializeMission(Mission $mission): array
    {
        $site           = $mission->getSite();
        $surgeon        = $mission->getSurgeon();
        $instrumentist  = $mission->getInstrumentist();

        return [
            'id'             => $mission->getId(),
            'status'         => $mission->getStatus()->value,
            'startAt'        => $mission->getStartAt()->format(\DateTimeInterface::ATOM),
            'endAt'          => $mission->getEndAt()->format(\DateTimeInterface::ATOM),
            'site'           => $site !== null ? ['id' => $site->getId(), 'name' => $site->getName()] : null,
            'surgeon'        => $surgeon !== null ? $this->serializeUserRef($surgeon) : null,
            'instrumentist'  => $instrumentist !== null ? $this->serializeUserRef($instrumentist) : null,
        ];
    }

    /** Stable {id, email, name} shape — matches the convention already used by absences and eligible-instrumentists. */
    private function serializeUserRef(User $user): array
    {
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));
        return [
            'id'    => $user->getId(),
            'email' => $user->getEmail(),
            'name'  => $name !== '' ? $name : $user->getEmail(),
        ];
    }

    /**
     * Advisory flags only — no endpoint mutates a Mission yet (reassign/open-as-available
     * actions are a future batch). These describe what WOULD make sense given the alert's
     * current type/status and the mission's current status.
     *
     * @return array{canAcknowledge: bool, canResolve: bool, canIgnore: bool, canReassign: bool, canOpenAsAvailable: bool, recommendedAction: string}
     */
    public function computeActionFlags(PlanningAlert $alert): array
    {
        $status = $alert->getStatus();
        $active = $status === PlanningAlertStatus::OPEN || $status === PlanningAlertStatus::ACKNOWLEDGED;

        $mission        = $alert->getMission();
        $missionMutable = in_array($mission->getStatus(), [MissionStatus::DRAFT, MissionStatus::OPEN, MissionStatus::ASSIGNED], true);

        // INSTRUMENTIST_CONFLICT reuses the existing reassign/open-as-available actions —
        // freeing the anchor mission's instrumentist resolves the conflict without any new
        // mutation endpoint. SURGEON_CONFLICT deliberately gets neither: there is no
        // reassign-the-surgeon action, and inventing an automatic one is explicitly out of
        // scope (D-091) — a surgeon conflict is always a manual REVIEW decision.
        $canReassign = $active && $missionMutable && in_array($alert->getType(), [
            PlanningAlertType::REASSIGNMENT_REQUIRED,
            PlanningAlertType::INSTRUMENTIST_ABSENCE,
            PlanningAlertType::INSTRUMENTIST_CONFLICT,
            PlanningAlertType::INSTRUMENTIST_INACTIVE,
            PlanningAlertType::SITE_AFFILIATION_REMOVED,
            PlanningAlertType::SURGEON_INCOMPATIBILITY,
        ], true);

        $canOpenAsAvailable = $active && $missionMutable
            && $mission->getStatus() === MissionStatus::ASSIGNED
            && in_array($alert->getType(), [
                PlanningAlertType::REASSIGNMENT_REQUIRED,
                PlanningAlertType::INSTRUMENTIST_ABSENCE,
                PlanningAlertType::SURGEON_ABSENCE,
                PlanningAlertType::INSTRUMENTIST_CONFLICT,
                PlanningAlertType::INSTRUMENTIST_INACTIVE,
                PlanningAlertType::SITE_AFFILIATION_REMOVED,
                PlanningAlertType::SURGEON_INCOMPATIBILITY,
            ], true);

        // D-152 — resolved only by an effective action (reassign, open to the pool, lifting
        // the incompatibility), never ignored.
        $incompatibility = $alert->getType() === PlanningAlertType::SURGEON_INCOMPATIBILITY;

        return [
            'canAcknowledge'     => $status === PlanningAlertStatus::OPEN,
            'canResolve'         => $active && !$incompatibility,
            'canIgnore'          => $active && !$incompatibility,
            'canReassign'        => $canReassign,
            'canOpenAsAvailable' => $canOpenAsAvailable,
            'recommendedAction'  => $this->recommendAction($alert, $active),
        ];
    }

    private function recommendAction(PlanningAlert $alert, bool $active): string
    {
        if (!$active) {
            return 'NONE';
        }

        return match ($alert->getType()) {
            PlanningAlertType::REASSIGNMENT_REQUIRED,
            PlanningAlertType::INSTRUMENTIST_CONFLICT,
            PlanningAlertType::INSTRUMENTIST_INACTIVE,
            PlanningAlertType::SITE_AFFILIATION_REMOVED,
            PlanningAlertType::SURGEON_INCOMPATIBILITY => 'REASSIGN',
            PlanningAlertType::INSTRUMENTIST_ABSENCE => $alert->getMission()->getStatus() === MissionStatus::OPEN ? 'NONE' : 'REVIEW',
            PlanningAlertType::SURGEON_ABSENCE,
            PlanningAlertType::OCCURRENCE_CANCELLED,
            PlanningAlertType::SURGEON_CONFLICT,
            // BL-138 — keep, cancel, or affiliate the surgeon again: a manual decision.
            PlanningAlertType::SURGEON_UNAFFILIATED => 'REVIEW',
        };
    }
}
