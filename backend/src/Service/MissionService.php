<?php
// src/Service/MissionService.php

namespace App\Service;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Dto\Request\DeclareMissionRequest;
use App\Dto\Request\MissionCreateRequest;
use App\Dto\Request\MissionFilter;
use App\Dto\Request\MissionPatchRequest;
use App\Dto\Request\MissionSubmitRequest;
use App\Entity\FinancialCalculation;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningVersion;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\MissionAssignmentEndReason;
use App\Enum\MissionAssignmentSource;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PublicationScope;
use App\Enum\SchedulePrecision;
use App\Exception\InstrumentistIneligibleException;
use App\Exception\MissionNotDraftException;
use Doctrine\DBAL\LockMode;
use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\Availability\InstrumentistScheduleLock;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Clock\Clock;

class MissionService
{
    private const DEFAULT_TIMEZONE = 'Europe/Brussels';

    /** D-150 — writer of the instrumentist (and affectation history) of a published mission. */
    private readonly MissionAssignmentService $assignments;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MissionEncodingGuard $encodingGuard,
        private readonly AuditService $auditService,
        private readonly NotificationService $notificationService,
        private readonly MissionEncodingWorkflowService $encodingWorkflowService,
        private readonly MissionEligibilityService $eligibilityService,
        private readonly PlanningVersionOperationalScope $operationalScope,
        ?MissionAssignmentService $assignments = null,
        // D-196 — lock + eligibility re-read in the writing transaction; always autowired.
        ?InstrumentistEngagementGuard $engagementGuard = null,
        // D-196 — a declared mission revealing a conflict is signalled (PlanningAlert); always autowired.
        private readonly ?PlanningConflictDetectionService $conflictDetection = null,
    ) {
        // D-150 — always autowired; a plain unit test that omits it still gets the real writer.
        $this->assignments = $assignments ?? new MissionAssignmentService($em);
        $this->engagementGuard = $engagementGuard
            ?? new InstrumentistEngagementGuard($em, $eligibilityService, new InstrumentistScheduleLock($em));
    }

    private readonly InstrumentistEngagementGuard $engagementGuard;

    public function create(MissionCreateRequest $dto, User $creator): Mission
    {
        $site = $this->em->find(Hospital::class, $dto->siteId) ?? throw new NotFoundHttpException('Site not found');
        $surgeon = $this->em->find(User::class, $dto->surgeonUserId) ?? throw new NotFoundHttpException('Surgeon not found');
        $instrumentist = $dto->instrumentistUserId ? $this->em->find(User::class, $dto->instrumentistUserId) : null;

        if ($dto->startAt === null || $dto->endAt === null) {
            throw new UnprocessableEntityHttpException('startAt and endAt are required');
        }
        if ($dto->endAt <= $dto->startAt) {
            throw new UnprocessableEntityHttpException('endAt must be after startAt');
        }

        $mission = new Mission();
        $mission
            ->setSite($site)
            ->setType($dto->type)
            ->setSchedulePrecision($dto->schedulePrecision)
            ->setSurgeon($surgeon)
            ->setCreatedBy($creator)
            ->setStatus(MissionStatus::DRAFT)
            ->setStartAt($dto->startAt)
            ->setEndAt($dto->endAt);

        // D-196 — a DRAFT with an instrumentist is an engagement: before D-196 it was written
        // without any eligibility check. Locked, re-read and written in one transaction.
        $this->engagementGuard->transactional(function () use ($mission, $instrumentist, $creator, $surgeon): void {
            if ($instrumentist !== null) {
                $this->engagementGuard->guard($mission, $instrumentist, EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
                $mission->setInstrumentist($instrumentist);
            }

            $this->em->persist($mission);
            $this->em->flush();

            // H5b (D-132) — who added this mission by hand (no notification: a DRAFT is not communicated).
            $this->auditService->record($mission, $creator, AuditEventType::MISSION_CREATED_MANUALLY, [
                'startAt' => $mission->getStartAt()?->format(\DateTimeInterface::ATOM),
                'endAt' => $mission->getEndAt()?->format(\DateTimeInterface::ATOM),
                'type' => $mission->getType()?->value,
                'surgeonId' => $surgeon->getId(), 'surgeonName' => $surgeon->getDrName(),
                'instrumentistId' => $instrumentist?->getId(),
                'instrumentistName' => $instrumentist !== null ? trim(($instrumentist->getFirstname() ?? '') . ' ' . ($instrumentist->getLastname() ?? '')) : null,
            ]);
            $this->em->flush();
        });

        return $mission;
    }

    // ✅ Lot B3 — mission_declared
    public function declareMission(DeclareMissionRequest $dto, User $currentUser): Mission
    {
        $site = $this->em->find(Hospital::class, $dto->siteId) ?? throw new NotFoundHttpException('Site not found');
        $surgeon = $this->em->find(User::class, $dto->surgeonUserId) ?? throw new NotFoundHttpException('Surgeon not found');

        if ($dto->startAt === null || $dto->endAt === null) {
            throw new UnprocessableEntityHttpException('startAt and endAt are required');
        }
        if ($dto->endAt <= $dto->startAt) {
            throw new UnprocessableEntityHttpException('endAt must be after startAt');
        }

        // declaredComment: optionnel (nullable en DB). On normalise la string vide en null.
        $comment = $dto->comment;
        if ($comment !== null) {
            $comment = trim($comment);
            if ($comment === '') {
                $comment = null;
            }
        }

        $mission = new Mission();
        $mission
            ->setSite($site)
            ->setType($dto->type)
            ->setSchedulePrecision($dto->schedulePrecision)
            ->setSurgeon($surgeon)
            ->setCreatedBy($currentUser)
            ->setStatus(MissionStatus::DECLARED)
            ->setDeclaredAt(new \DateTimeImmutable())
            ->setDeclaredComment($comment)
            ->setStartAt($dto->startAt)
            ->setEndAt($dto->endAt);

        // ⚠️ strict: aucune MissionPublication créée

        // D-196 (B01-3) — always recorded, even when it reveals a conflict: it is activity that
        // really happened, never hidden nor refused. Serialised with her other engagements
        // (schedule lock) so the conflicts it reveals are read against committed data and kept
        // in the audit; the manager sees them again, re-read, when approving.
        $review = $this->engagementGuard->transactional(function () use ($mission, $currentUser): array {
            $this->em->persist($mission);
            // D-196 — written first (same transaction): the audit and the review below need
            // its id (MISSION_DECLARED used to be recorded with a null mission id).
            $this->em->flush();
            $this->engagementGuard->lock($currentUser);
            // D-150 — a declared mission is a real affectation of its declarer, from the start.
            $this->assignments->assign($mission, $currentUser, MissionAssignmentSource::DECLARED, $currentUser);

            $review = $this->eligibilityService->declarationReview($mission, lockedRead: true);

            // ✅ Lot B4 — Audit + Notifications (sans changer la logique métier)
            $this->auditService->missionDeclared($mission, $currentUser, $review['reasons'] !== [] ? ['declarationReview' => $review] : []);

            $this->em->flush();

            return $review;
        });
        // D-196 (B01-3) — recorded AND signalled: a conflict it reveals raises the usual
        // instrumentist-conflict alert for the managers; nothing is cancelled.
        if ($review['conflicts'] !== []) {
            $this->conflictDetection?->syncAlertsForMission($mission);
        }
        // H5b (D-132) — after the flush: the dispatcher needs the mission's id.
        $this->notificationService->missionDeclaredNotifyManagersAdmins($mission);

        return $mission;
    }

    // ✅ Lot B4 — actor explicite (Option A) pour l’audit trail "who"
    public function approveDeclared(Mission $mission, User $actor): Mission
    {
        $this->engagementGuard->transactional(function () use ($mission, $actor): void {
            $this->applyApproveDeclared($mission, $actor);

            $this->em->flush();
        });
        // D-196 (B01-3) — the alert follows the mission's new status (or resolves).
        $this->conflictDetection?->syncAlertsForMission($mission);
        $this->notificationService->missionDeclaredApprovedNotifyInstrumentist($mission);

        return $mission;
    }

    /**
     * approveDeclared()'s mutation and audit only — no flush, no notification. D-182:
     * MissionReplacementService approves a replacement mission inside its own transaction and
     * tells the instrumentist itself (one confirmation, never two emails).
     */
    public function applyApproveDeclared(Mission $mission, User $actor): void
    {
        if ($mission->getStatus() !== MissionStatus::DECLARED) {
            throw new ConflictHttpException('Mission is not DECLARED');
        }

        // D-196 (B01-3) — never blocking: the conflicts are re-read (under her schedule lock when
        // in a transaction) and kept in the approval audit — the manager approved knowingly.
        $locked = $this->em->getConnection()->isTransactionActive() && $mission->getInstrumentist() !== null;
        if ($locked) {
            $this->engagementGuard->lock($mission->getInstrumentist());
        }
        $review = $this->eligibilityService->declarationReview($mission, lockedRead: $locked);

        $mission->setStatus(MissionStatus::ASSIGNED);

        // ✅ Lot B4 — Audit + Notifications
        $this->auditService->missionDeclaredApproved($mission, $actor, $review['reasons'] !== [] ? ['approvedDespite' => $review] : []);
    }

    // ✅ Lot B4 — actor explicite (Option A) pour l’audit trail "who"
    public function rejectDeclared(Mission $mission, User $actor): Mission
    {
        if ($mission->getStatus() !== MissionStatus::DECLARED) {
            throw new ConflictHttpException('Mission is not DECLARED');
        }

        $conn = $this->em->getConnection();
        $conn->beginTransaction();

        try {
            // 🔒 Evite toute concurrence encodage / transition
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);

            // ✅ Lot B5 — purge transactionnelle complète de l’encodage
            $this->purgeDeclaredEncoding($mission);

            $mission->setStatus(MissionStatus::REJECTED);
            // D-150 — statut définitif : l'affectation se ferme, l'instrumentiste reste sur la mission.
            $this->assignments->endOnFinalStatus($mission, MissionAssignmentEndReason::REJECTED, $actor);

            // ✅ Lot B4 — Audit + Notifications
            $this->auditService->missionDeclaredRejected($mission, $actor);

            $this->em->flush();

            // Après DQL, éviter tout état Doctrine stale en mémoire
            $this->em->refresh($mission);

            $conn->commit();
            // H5b (D-132) — after the commit: through the dispatcher.
            $this->notificationService->missionDeclaredRejectedNotifyInstrumentist($mission);

            return $mission;
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    /**
     * Lot B5 — purge transactionnelle de l'encodage d'une mission DECLARED.
     *
     * Supprime toutes les données strictement liées à l'encodage (interventions, matériel, requests, implants)
     * et remet à zéro les heures/services instrumentiste liés à la mission.
     *
     * ⚠️ À exécuter dans une transaction.
     */
    private function purgeDeclaredEncoding(Mission $mission): void
    {
        // 1) Material item requests
        $this->em->createQuery(<<<'DQL'
            DELETE FROM App\Entity\MaterialItemRequest r
             WHERE r.mission = :mission
        DQL)
            ->setParameter('mission', $mission)
            ->execute();

        // 2) Material lines (inclut implants)
        $this->em->createQuery(<<<'DQL'
            DELETE FROM App\Entity\MaterialLine ml
             WHERE ml.mission = :mission
        DQL)
            ->setParameter('mission', $mission)
            ->execute();

        // 3) Implant sub missions
        $this->em->createQuery(<<<'DQL'
            DELETE FROM App\Entity\ImplantSubMission ism
             WHERE ism.mission = :mission
        DQL)
            ->setParameter('mission', $mission)
            ->execute();

        // 4) Interventions
        $this->em->createQuery(<<<'DQL'
            DELETE FROM App\Entity\MissionIntervention i
             WHERE i.mission = :mission
        DQL)
            ->setParameter('mission', $mission)
            ->execute();

        // 5) Réalisé (MissionExecution, Lot 1 — Exécution & Valorisation) : remise à zéro
        $this->em->createQuery(<<<'DQL'
            UPDATE App\Entity\MissionExecution e
               SET e.actualStartAt = NULL,
                   e.actualEndAt = NULL,
                   e.actualDurationMinutes = NULL,
                   e.hoursSource = NULL
             WHERE e.mission = :mission
        DQL)
            ->setParameter('mission', $mission)
            ->execute();
    }

    public function patch(Mission $mission, MissionPatchRequest $dto, User $actor): Mission
    {
        if ($mission->getStatus() !== MissionStatus::DRAFT) {
            throw new ConflictHttpException('Mission not editable');
        }
        $before = [
            'fromSiteId' => $mission->getSite()?->getId(), 'fromType' => $mission->getType()?->value,
            'fromStartAt' => $mission->getStartAt()?->format(\DateTimeInterface::ATOM), 'fromEndAt' => $mission->getEndAt()?->format(\DateTimeInterface::ATOM),
        ];

        if ($dto->siteId !== null) {
            $site = $this->em->find(Hospital::class, $dto->siteId) ?? throw new NotFoundHttpException('Site not found');
            $mission->setSite($site);
        }

        if ($dto->type !== null) {
            try {
                $mission->setType(MissionType::from($dto->type));
            } catch (\ValueError) {
                throw new UnprocessableEntityHttpException('Invalid type');
            }
        }

        if ($dto->schedulePrecision !== null) {
            try {
                $mission->setSchedulePrecision(SchedulePrecision::from($dto->schedulePrecision));
            } catch (\ValueError) {
                throw new UnprocessableEntityHttpException('Invalid schedulePrecision');
            }
        }

        if ($dto->startAt !== null) {
            try {
                $mission->setStartAt(new \DateTimeImmutable($dto->startAt));
            } catch (\Throwable) {
                throw new UnprocessableEntityHttpException('Invalid startAt datetime format');
            }
        }

        if ($dto->endAt !== null) {
            try {
                $mission->setEndAt(new \DateTimeImmutable($dto->endAt));
            } catch (\Throwable) {
                throw new UnprocessableEntityHttpException('Invalid endAt datetime format');
            }
        }

        $startAt = $mission->getStartAt();
        $endAt = $mission->getEndAt();
        if ($startAt !== null && $endAt !== null && $endAt <= $startAt) {
            throw new UnprocessableEntityHttpException('endAt must be after startAt');
        }

        // D-196 (B01-1) — a changed slot (date, times, site) re-runs the full eligibility of the
        // draft's instrumentist (affiliation, active account, absences, engagements), under her
        // schedule lock, in the transaction that writes it.
        $slotChanged = $before['fromSiteId'] !== $mission->getSite()?->getId()
            || $before['fromStartAt'] !== $mission->getStartAt()?->format(\DateTimeInterface::ATOM)
            || $before['fromEndAt'] !== $mission->getEndAt()?->format(\DateTimeInterface::ATOM);

        return $this->engagementGuard->transactional(function () use ($mission, $actor, $before, $slotChanged): Mission {
            if ($slotChanged && $mission->getInstrumentist() !== null) {
                $this->engagementGuard->guard($mission, $mission->getInstrumentist(), EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
            }

            return $this->recordPatch($mission, $actor, $before);
        });
    }

    /** @param array<string, mixed> $before */
    private function recordPatch(Mission $mission, User $actor, array $before): Mission
    {
        // H5b (D-132) — only when something really changed (before → after of the edited facts).
        $after = [
            'toSiteId' => $mission->getSite()?->getId(), 'toType' => $mission->getType()?->value,
            'toStartAt' => $mission->getStartAt()?->format(\DateTimeInterface::ATOM), 'toEndAt' => $mission->getEndAt()?->format(\DateTimeInterface::ATOM),
        ];
        if (array_values($before) !== array_values($after)) {
            $this->auditService->record($mission, $actor, AuditEventType::MISSION_DRAFT_UPDATED, $before + $after);
        }

        $this->em->flush();
        return $mission;
    }

    /**
     * Pre-deploy instrumentist assignment — DRAFT missions only (RC1-C, Cluster C fix).
     *
     * Mirrors patch()'s DRAFT-only guard. Deployed missions (OPEN/ASSIGNED/...) must go
     * through MissionPostDeployService::release()/reassign()/assign() instead — those are
     * the only paths that create an AuditEvent and dispatch MissionLifecycleChangedMessage
     * (D-056). A DRAFT mission is not yet visible to anyone (no publication, no notification
     * recipient), so — consistent with create() and patch() — this method intentionally does
     * not audit or notify.
     */
    public function assignInstrumentistDraft(Mission $mission, ?int $instrumentistId, ?User $actor = null): Mission
    {
        if ($mission->getStatus() !== MissionStatus::DRAFT) {
            throw new MissionNotDraftException('Utilisez /release ou /reassign pour les missions déployées.');
        }
        $previous = $mission->getInstrumentist();

        if ($instrumentistId === null) {
            $mission->setInstrumentist(null);
        } else {
            $instrumentist = $this->em->find(User::class, $instrumentistId)
                ?? throw new NotFoundHttpException('Instrumentiste introuvable.');

            // D-101 — DRAFT assignment is still a real affectation; revalidate the same
            // way as every post-deploy assign/reassign path. D-196 — every reason blocks
            // (as before), now re-read under her schedule lock in the writing transaction.
            return $this->engagementGuard->transactional(function () use ($mission, $instrumentist, $previous, $actor): Mission {
                $eligibility = $this->engagementGuard->evaluateLocked($mission, $instrumentist);
                if (!$eligibility->eligible) {
                    throw new InstrumentistIneligibleException($eligibility->reasons);
                }

                $mission->setInstrumentist($instrumentist);

                return $this->recordDraftInstrumentistChange($mission, $previous, $actor);
            });
        }

        return $this->recordDraftInstrumentistChange($mission, $previous, $actor);
    }

    private function recordDraftInstrumentistChange(Mission $mission, ?User $previous, ?User $actor): Mission
    {
        // H5b (D-132) — the affectation of a DRAFT (no notification, no communication).
        $current = $mission->getInstrumentist();
        if ($actor !== null && $previous?->getId() !== $current?->getId()) {
            $name = static fn (?User $u) => $u !== null ? trim(($u->getFirstname() ?? '') . ' ' . ($u->getLastname() ?? '')) : null;
            $this->auditService->record($mission, $actor, AuditEventType::MISSION_DRAFT_INSTRUMENTIST_CHANGED, [
                'fromInstrumentistId' => $previous?->getId(), 'fromInstrumentistName' => $name($previous),
                'toInstrumentistId' => $current?->getId(), 'toInstrumentistName' => $name($current),
            ]);
        }

        $this->em->flush();

        return $mission;
    }

    /**
     * Lot 7 (D-070) : delegates to MissionEncodingWorkflowService::complete(), the real
     * implementation shared with POST /api/missions/{id}/encoding/complete — this legacy
     * route is kept working for existing frontend callers, never a second business-logic
     * path. `$dto->comment` is now forwarded (was dead code before this fix — the server
     * still recomputes whether material lines exist itself, `$dto->noMaterial` stays
     * unused/informational, never trusted as the source of truth).
     */
    /**
     * D-156 — libellé de salle facultatif. Purement descriptif (aucune règle ne le lit),
     * audité avant/après, jamais exigé. Vide = retiré.
     */
    public function updateRoomLabel(Mission $mission, User $actor, ?string $roomLabel): Mission
    {
        $label = $roomLabel !== null ? trim($roomLabel) : '';
        $label = $label === '' ? null : $label;
        if ($label !== null && mb_strlen($label) > 60) {
            throw new UnprocessableEntityHttpException('Le libellé de salle ne peut pas dépasser 60 caractères.');
        }

        $previous = $mission->getRoomLabel();
        if ($previous !== $label) {
            $mission->setRoomLabel($label);
            $this->auditService->record($mission, $actor, AuditEventType::MISSION_ROOM_LABEL_CHANGED, ['before' => $previous, 'after' => $label]);
            $this->em->flush();
        }

        return $mission;
    }

    public function submit(Mission $mission, MissionSubmitRequest $dto, User $actor): Mission
    {
        return $this->encodingWorkflowService->complete($mission, $actor, $dto->comment);
    }

    /**
     * @return array{items: list<Mission>, total: int, page: int, limit: int}
     */
    public function list(MissionFilter $filter, User $user): array
    {
        $filter->status = $this->normalizeNullableString($filter->status);
        $filter->type = $this->normalizeNullableString($filter->type);
        $filter->periodStart = $this->normalizeNullableString($filter->periodStart);
        $filter->periodEnd = $this->normalizeNullableString($filter->periodEnd);

        if ($filter->eligibleToMe === true && $filter->assignedToMe === true) {
            throw new UnprocessableEntityHttpException('eligibleToMe and assignedToMe cannot be used together');
        }

        $statusList = null;
        if ($filter->status !== null) {
            $statusList = $this->parseMissionStatusesCsv($filter->status);
        }

        if ($filter->eligibleToMe === true) {
            if (!$this->isInstrumentistUser($user)) {
                throw new AccessDeniedHttpException('eligibleToMe is only available for instrumentists');
            }

            if ($statusList !== null) {
                foreach ($statusList as $st) {
                    if ($st !== MissionStatus::OPEN) {
                        throw new UnprocessableEntityHttpException('eligibleToMe requires status=OPEN (or omit status)');
                    }
                }
            }

            if ($filter->periodStart === null) {
                $tz = new \DateTimeZone(self::DEFAULT_TIMEZONE);
                $todayStart = (new \DateTimeImmutable('now', $tz))->setTime(0, 0, 0);
                $filter->periodStart = $todayStart->format('Y-m-d');
            }
        }

        $qb = $this->em->getRepository(Mission::class)->createQueryBuilder('m')
            ->leftJoin('m.site', 's')->addSelect('s')
            ->leftJoin('m.surgeon', 'surgeon')->addSelect('surgeon')
            ->leftJoin('m.instrumentist', 'instr')->addSelect('instr')
            ->distinct();

        // Secondary key on m.id: startAt alone isn't unique (missions sharing the exact
        // same start time are common, especially in tests with fixed fixture dates) — an
        // ORDER BY on a non-unique column alone gives MySQL no tie-breaking guarantee
        // under LIMIT, so a page's contents/order across ties is not stable. Same
        // direction as the primary key keeps the "most recent first"/"soonest first"
        // intent consistent for ties.
        if ($filter->eligibleToMe === true) {
            $qb->orderBy('m.startAt', 'ASC')->addOrderBy('m.id', 'ASC');
        } elseif ($filter->order === 'asc') {
            $qb->orderBy('m.startAt', 'ASC')->addOrderBy('m.id', 'ASC');
        } else {
            $qb->orderBy('m.startAt', 'DESC')->addOrderBy('m.id', 'DESC');
        }

        // D-147 — free-text search. Each whitespace-separated term must match one of the
        // searchable fields (AND across terms, OR across fields), so "dupont clinique"
        // narrows instead of widening. A purely numeric term (optionally `#`-prefixed)
        // also matches the mission id exactly.
        $q = $this->normalizeNullableString($filter->q);
        if ($q !== null) {
            $terms = preg_split('/\s+/u', mb_strtolower($q)) ?: [];
            foreach (array_values(array_filter($terms, static fn (string $t) => $t !== '')) as $i => $term) {
                $param = 'q' . $i;
                $or = $qb->expr()->orX(
                    "LOWER(CONCAT(COALESCE(surgeon.firstname, ''), ' ', COALESCE(surgeon.lastname, ''))) LIKE :{$param}",
                    "LOWER(CONCAT(COALESCE(instr.firstname, ''), ' ', COALESCE(instr.lastname, ''))) LIKE :{$param}",
                    "LOWER(s.name) LIKE :{$param}",
                );
                $digits = ltrim($term, '#');
                if ($digits !== '' && ctype_digit($digits)) {
                    $or->add("m.id = :{$param}Id");
                    $qb->setParameter($param . 'Id', (int) $digits);
                }
                $qb->andWhere($or)->setParameter($param, '%' . addcslashes($term, '%_\\') . '%');
            }
        }

        if ($filter->siteId) {
            $qb->andWhere('s.id = :siteId')->setParameter('siteId', $filter->siteId);
        }

        if ($filter->planningVersionId) {
            $qb->andWhere('m.planningVersion = :planningVersionId')
                ->setParameter('planningVersionId', $filter->planningVersionId);
        }

        if ($filter->planningScopeOf) {
            $scopeVersion = $this->em->find(PlanningVersion::class, $filter->planningScopeOf)
                ?? throw new NotFoundHttpException('Planning version not found');
            $this->operationalScope->restrict($qb, 'm', $scopeVersion);
        }

        if ($filter->eligibleToMe === true) {
            $qb->andWhere('m.status = :openStatus')->setParameter('openStatus', MissionStatus::OPEN);

            // leftJoin so V2 OPEN missions (no MissionPublication rows) are not silently excluded.
            $qb->leftJoin('m.publications', 'p');

            $qb->leftJoin(
                SiteMembership::class,
                'sm',
                'WITH',
                'sm.user = :me AND sm.site = m.site'
            );

            $qb->andWhere(
                $qb->expr()->orX(
                    // V1 TARGETED: mission was specifically targeted at this instrumentist
                    $qb->expr()->andX(
                        'p.scope = :scopeTargeted',
                        'p.targetInstrumentist = :me',
                        'p.declinedAt IS NULL', // D-125 — a declined request is no longer an offer
                        'p.closedAt IS NULL',    // D-177 — nor an accepted / expired / lifted one
                        'sm.id IS NOT NULL'      // D-196 — never on a site she is not affiliated to
                    ),
                    // V1 POOL: site membership required (D-196 — of everyone)
                    $qb->expr()->andX(
                        'p.scope = :scopePool',
                        'sm.id IS NOT NULL'
                    ),
                    // V2 OPEN: no publications at all (same site-membership rule applies)
                    $qb->expr()->andX(
                        'p.id IS NULL',
                        'sm.id IS NOT NULL'
                    )
                )
            );

            $qb->setParameter('me', $user);
            $qb->setParameter('scopeTargeted', PublicationScope::TARGETED);
            $qb->setParameter('scopePool', PublicationScope::POOL);

            // D-151 — same rules as MissionEligibilityService::evaluate() (claim gate): never a
            // mission that has already started, never one whose surgeon refused me on it. The
            // "now" is labelled Europe/Brussels like the stored startAt (D-066), as in
            // MissionStartDueCommand.
            $qb->andWhere('m.startAt > :eligibleNow')
                ->setParameter('eligibleNow', Clock::get()->now()->setTimezone(new \DateTimeZone(self::DEFAULT_TIMEZONE)));
            $qb->andWhere('NOT EXISTS (
                    SELECT refusal.id FROM App\Entity\MissionAssignment refusal
                    WHERE refusal.mission = m AND refusal.instrumentist = :me AND refusal.endReason = :refusedBySurgeon
                )')
                ->setParameter('refusedBySurgeon', MissionAssignmentEndReason::REFUSED_BY_SURGEON);
            // D-152 — never a mission of a surgeon I am incompatible with.
            $qb->andWhere('NOT EXISTS (
                    SELECT incompatibility.id FROM App\Entity\SurgeonInstrumentistIncompatibility incompatibility
                    WHERE incompatibility.surgeon = m.surgeon AND incompatibility.instrumentist = :me AND incompatibility.liftedAt IS NULL
                )');

            // Lot 6 (offers "unread" badge) — programmatic-only filter, see MissionFilter.
            if ($filter->createdAfter !== null) {
                $qb->andWhere('m.createdAt > :createdAfter')->setParameter('createdAfter', $filter->createdAfter);
            }
        } else {
            if ($statusList !== null) {
                if (count($statusList) === 1) {
                    $qb->andWhere('m.status = :status')->setParameter('status', $statusList[0]);
                } else {
                    $qb->andWhere('m.status IN (:statuses)')->setParameter('statuses', $statusList);
                }
            }

            // W10-1: non-managers without an explicit pool or assignment scope cannot run
            // unscoped queries — scope them to their own missions automatically.
            if (!$this->isManagerUser($user) && $filter->assignedToMe !== true) {
                if ($this->isInstrumentistUser($user)) {
                    $qb->andWhere('m.instrumentist = :selfScoped')->setParameter('selfScoped', $user);
                } elseif ($this->isSurgeonUser($user)) {
                    $qb->andWhere('m.surgeon = :selfScoped')->setParameter('selfScoped', $user);
                } else {
                    throw new AccessDeniedHttpException('Insufficient role to list missions');
                }
            }
        }

        if ($filter->type) {
            try {
                $typeEnum = MissionType::from((string) $filter->type);
            } catch (\ValueError) {
                throw new UnprocessableEntityHttpException('Invalid type');
            }
            $qb->andWhere('m.type = :type')->setParameter('type', $typeEnum);
        }

        /**
         * Lot P1B — Range filters from/to (datetime ISO 8601)
         * Règle d'intersection :
         *   m.startAt < to  AND  m.endAt > from
         *
         * - to est traité comme borne EXCLUE (strict <)
         * - from est traité comme borne INCLUSE au sens intersection (strict > sur endAt)
         *
         * IMPORTANT: si from/to ne sont pas fournis, on conserve le comportement legacy
         * (periodStart/periodEnd basé sur m.startAt).
         */
        $useRange = ($filter->fromProvided === true) || ($filter->toProvided === true);

        if ($useRange) {
            if ($filter->toProvided === true && $filter->to !== null) {
                // D-156 lot 1 — bound as a business datetime: m.startAt/endAt are Brussels
                // wall-clock (D-066), so an instant sent with `Z`/an offset must be converted to
                // Brussels before comparison — an untyped binding wrote it with its own offset
                // (1–2 h skew on every day boundary).
                $qb->andWhere('m.startAt < :to')->setParameter('to', $filter->to, BusinessDateTimeImmutableType::NAME);
            }
            if ($filter->fromProvided === true && $filter->from !== null) {
                $qb->andWhere('m.endAt > :from')->setParameter('from', $filter->from, BusinessDateTimeImmutableType::NAME);
            }
        } else {
            // Legacy behaviour unchanged
            if ($filter->periodStart) {
                try {
                    $start = new \DateTimeImmutable($filter->periodStart);
                } catch (\Throwable) {
                    throw new UnprocessableEntityHttpException('Invalid periodStart date');
                }
                $qb->andWhere('m.startAt >= :start')->setParameter('start', $start);
            }

            if ($filter->periodEnd) {
                try {
                    $end = new \DateTimeImmutable($filter->periodEnd);
                } catch (\Throwable) {
                    throw new UnprocessableEntityHttpException('Invalid periodEnd date');
                }
                $qb->andWhere('m.startAt <= :end')->setParameter('end', $end);
            }
        }

        if ($filter->assignedToMe === true) {
            $qb->andWhere('m.instrumentist = :meAssigned')->setParameter('meAssigned', $user);
        }

        // Diagnostic tarifs instrumentistes (2026-08-05) — tuile dashboard "Missions
        // validées sans calcul". Même règle que
        // FinancialStatisticsQueryService::pipeline() (validatedMissionsWithoutCalculation,
        // §17) : statut VALIDATED + aucun FinancialCalculation pour la mission, quelle
        // que soit sa version/son statut (CALCULATED/APPROVED/LOCKED/CANCELLED —
        // l'absence de toute ligne suffit). Les deux implémentations diffèrent
        // (DQL ici, SQL agrégé là-bas pour raisons de performance sur des agrégats),
        // mais expriment la même règle métier — les faire diverger serait un bug futur
        // à éviter : toute modification de l'une doit être reportée sur l'autre.
        if ($filter->validatedWithoutCalculation === true) {
            $qb->andWhere('m.status = :vwcStatus')->setParameter('vwcStatus', MissionStatus::VALIDATED);
            $qb->leftJoin(FinancialCalculation::class, 'vwcFc', 'WITH', 'vwcFc.mission = m')
                ->andWhere('vwcFc.id IS NULL');
        }

        if ($filter->withoutInstrumentist === true) {
            $qb->andWhere('m.instrumentist IS NULL');
        }

        // D-172 — annulées masquées sur demande ; le nombre masqué est servi pour que le compteur
        // dise exactement ce qu'il exclut. Un filtre de statut explicite prime.
        $cancelledExcluded = null;
        if ($filter->excludeCancelled === true && $statusList === null) {
            $cancelledExcluded = (int) (clone $qb)
                ->select('COUNT(DISTINCT m.id)')
                ->resetDQLPart('orderBy')
                ->andWhere('m.status = :cancelledOnly')->setParameter('cancelledOnly', MissionStatus::CANCELLED)
                ->getQuery()->getSingleScalarResult();
            $qb->andWhere('m.status != :excludedCancelled')->setParameter('excludedCancelled', MissionStatus::CANCELLED);
        }

        $page = max(1, (int) ($filter->page ?? 1));
        $limit = max(1, min(100, (int) ($filter->limit ?? 20)));

        $qb->setMaxResults($limit)->setFirstResult(($page - 1) * $limit);

        $paginator = new Paginator($qb, true);

        return [
            'items' => iterator_to_array($paginator->getIterator()),
            'total' => count($paginator),
            'page' => $page,
            'limit' => $limit,
            'cancelledExcluded' => $cancelledExcluded,
        ];
    }

    public function getOr404(int $id): Mission
    {
        $m = $this->em->getRepository(Mission::class)->createQueryBuilder('m')
            ->leftJoin('m.site', 's')->addSelect('s')
            ->leftJoin('m.surgeon', 'surgeon')->addSelect('surgeon')
            ->leftJoin('m.instrumentist', 'instr')->addSelect('instr')
            ->andWhere('m.id = :id')->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        return $m ?? throw new NotFoundHttpException('Mission not found');
    }

    private function isManagerUser(User $user): bool
    {
        return in_array('ROLE_MANAGER', $user->getRoles(), true) || in_array('ROLE_ADMIN', $user->getRoles(), true);
    }

    private function isInstrumentistUser(User $user): bool
    {
        return in_array('ROLE_INSTRUMENTIST', $user->getRoles(), true);
    }

    private function isSurgeonUser(User $user): bool
    {
        return in_array('ROLE_SURGEON', $user->getRoles(), true);
    }

    private function normalizeNullableString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        return $v === '' ? null : $v;
    }

    /**
     * @return list<MissionStatus>
     */
    private function parseMissionStatusesCsv(string $statusCsv): array
    {
        $raw = array_filter(array_map('trim', explode(',', $statusCsv)), static fn ($s) => $s !== '');
        if (count($raw) === 0) {
            return [];
        }

        $out = [];
        foreach ($raw as $token) {
            try {
                $out[] = MissionStatus::from(strtoupper($token));
            } catch (\ValueError) {
                throw new UnprocessableEntityHttpException('Invalid status');
            }
        }

        $unique = [];
        foreach ($out as $st) {
            $unique[$st->value] = $st;
        }

        return array_values($unique);
    }

    public function getOr404ForEncoding(int $id): Mission
    {
        $qb = $this->em->getRepository(Mission::class)->createQueryBuilder('m')
            ->leftJoin('m.site', 's')->addSelect('s')
            ->leftJoin('m.surgeon', 'surgeon')->addSelect('surgeon')
            ->leftJoin('m.instrumentist', 'instr')->addSelect('instr')
            ->leftJoin('m.interventions', 'i')->addSelect('i')
            ->leftJoin('m.materialLines', 'ml')->addSelect('ml')
            ->leftJoin('ml.item', 'item')->addSelect('item')
            ->leftJoin('item.firm', 'firm')->addSelect('firm')
            ->leftJoin('m.materialItemRequests', 'mir')->addSelect('mir')
            ->andWhere('m.id = :id')->setParameter('id', $id);

        $m = $qb->getQuery()->getOneOrNullResult();

        return $m ?? throw new NotFoundHttpException('Mission not found');
    }
}