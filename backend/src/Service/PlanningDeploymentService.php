<?php

namespace App\Service;

use App\Service\Availability\InstrumentistScheduleLock;
use App\Activity\Recorder\PlanningActivityRecorder;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningDeployment;
use App\Entity\PlanningVersion;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\PlanningDeploymentStatus;
use App\Enum\PlanningVersionStatus;
use App\Exception\MultiRoomConfirmationRequiredException;
use App\Exception\PlanningDraftConflictException;
use App\Exception\PlanningVersionNotDraftException;
use App\Message\PlanningDeployPdfsMessage;
use App\Service\Prestation\MultiRoomConfirmationService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

class PlanningDeploymentService
{
    /** D-150 — opens the affectations of the missions this deploy publishes as ASSIGNED. */
    private readonly MissionAssignmentService $assignments;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly PlanningDraftRevalidationService $draftRevalidation,
        private readonly PlanningActivityRecorder $activity,
        private readonly MultiRoomConfirmationService $multiRoom,
        ?MissionAssignmentService $assignments = null,
        // D-196 — always autowired; a plain unit test that omits it still gets the real lock.
        ?InstrumentistScheduleLock $scheduleLock = null,
    ) {
        // Always autowired; a plain unit test that omits it still gets the real writer.
        $this->assignments = $assignments ?? new MissionAssignmentService($em);
        $this->scheduleLock = $scheduleLock ?? new InstrumentistScheduleLock($em);
    }

    private readonly InstrumentistScheduleLock $scheduleLock;

    private function assertDraft(PlanningVersion $version): void
    {
        if ($version->getStatus() !== PlanningVersionStatus::DRAFT) {
            throw new PlanningVersionNotDraftException('Ce planning est déjà publié : rien n\'a été renvoyé. Rechargez la page pour voir la version en cours.');
        }
    }

    /**
     * Deploy a PlanningVersion — only fast DB operations run synchronously:
     *  1. Archive the currently ACTIVE version (if any)
     *  2. Activate the target version (DRAFT → ACTIVE)
     *  3. Publish missions in two separate bulk UPDATEs:
     *       a. DRAFT + instrumentist IS NOT NULL  → ASSIGNED
     *       b. DRAFT + instrumentist IS NULL + id IN selectedUncoveredIds → OPEN
     *       c. DRAFT + instrumentist IS NULL + not selected → stays DRAFT
     *  4. Record PlanningDeployment (status = PENDING)
     *  5. Flush
     *  6. Dispatch PlanningDeployPdfsMessage for async PDF/email/notification work
     *
     * The HTTP request returns immediately after step 5.
     * All heavy work (PDFs, emails, notifications) runs in the Messenger worker.
     *
     * @param array<int> $selectedUncoveredMissionIds IDs of uncovered missions the manager chose to publish as pool
     * @return array{deploymentId: ?int, missionCount: int, openPoolCount: int}
     */
    public function deploy(
        string $from,
        string $to,
        ?int $siteId,
        User $deployedBy,
        ?int $versionId = null,
        array $selectedUncoveredMissionIds = [],
    ): array {
        $fromDate = new \DateTimeImmutable($from);
        $toDate   = new \DateTimeImmutable($to);

        // ── 1. Resolve the target PlanningVersion ─────────────────────────────
        $version = null;
        if ($versionId !== null) {
            $version = $this->em->find(PlanningVersion::class, $versionId);
        }

        // D-090: revalidate every DRAFT mission against CURRENT absence data before
        // publishing anything — a draft was only ever validated against absences as they
        // stood at generate() time; nothing re-checked it since. Read-only first: if any
        // instrumentist is now absent, abort the ENTIRE deploy (nothing below has mutated
        // yet) rather than publish a plan the manager never actually reviewed. Only once
        // confirmed conflict-free do we apply the (safe, already-established) surgeon-
        // absence neutralization and continue with the normal archive/activate/publish flow.
        if ($version !== null) {
            $this->assertDraft($version);
            $revalidation = $this->draftRevalidation->revalidate($version);
            if (!empty($revalidation['blockingConflicts'])) {
                throw new PlanningDraftConflictException($revalidation['blockingConflicts']);
            }
            // D-156 — multi-room assignments proposed by the posts must be confirmed (or
            // reorganised) by the manager first: checked here, server-side, never only in UI.
            $unconfirmed = $this->multiRoom->unconfirmedGroups($version);
            if ($unconfirmed !== []) {
                throw new MultiRoomConfirmationRequiredException(MultiRoomConfirmationService::describe($unconfirmed));
            }
            if (!empty($revalidation['neutralized'])) {
                $this->draftRevalidation->neutralize($revalidation['neutralized'], $deployedBy);
            }
        }
        $neutralizedCount  = isset($revalidation) ? count($revalidation['neutralized'] ?? []) : 0;
        $archivedVersionId = null;
        $assignedCount     = null;

        // D-196 — steps 2 to 4 are ONE transaction, opened before anything is activated: the
        // instrumentists of the version's DRAFT missions are locked (ascending id) and the
        // blocking checks re-run under those locks — an engagement taken concurrently since the
        // revalidation above (claim, assignment elsewhere…) is seen, and the deploy refused,
        // before the version is activated or any mission published.
        if ($version !== null) {
            $this->em->getConnection()->beginTransaction();
            try {
                // Double click, second manager: the version is published once. A second deploy would send
                // every planning again, and bring an archived version back. Version first, then the
                // instrumentists: same order as PlanningDraftService.
                $this->em->lock($version, LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($version);
                $this->assertDraft($version);
                $this->scheduleLock->acquire(...array_map('intval', $this->em->getConnection()->fetchFirstColumn(
                    'SELECT DISTINCT instrumentist_id FROM mission WHERE planning_version_id = ? AND status = ? AND instrumentist_id IS NOT NULL',
                    [$version->getId(), MissionStatus::DRAFT->value],
                )));
                $locked = $this->draftRevalidation->revalidate($version);
                if (!empty($locked['blockingConflicts'])) {
                    throw new PlanningDraftConflictException($locked['blockingConflicts']);
                }
            } catch (\Throwable $e) {
                if ($this->em->getConnection()->isTransactionActive()) {
                    $this->em->getConnection()->rollBack();
                }
                throw $e;
            }
        }

        // ── 2. Archive the current ACTIVE version (if any) ───────────────────
        if ($version !== null) {
          try {
            $previousActive = $this->findActiveVersion($version->getSite()?->getId(), $fromDate, $toDate, $version->getSiteGroup()?->getId());
            if ($previousActive !== null && $previousActive->getId() !== $version->getId()) {
                $previousActive->setStatus(PlanningVersionStatus::ARCHIVED);
                $previousActive->setArchivedAt(new \DateTimeImmutable());
                $archivedVersionId = $previousActive->getId();
            }

            // ── 3. Activate the target version ────────────────────────────────
            $version->setStatus(PlanningVersionStatus::ACTIVE);
            $version->setDeployedAt(new \DateTimeImmutable());

            // Flush now, before the bulk-update/clear block below. Doctrine ORM 3.x's
            // EntityManager::clear() takes no arguments and always clears the ENTIRE
            // identity map — the `Mission::class` argument passed to it further down is
            // silently ignored. Without this flush, $version's ACTIVE status would be
            // detached and lost before ever reaching the database (found via Batch 9's
            // functional deploy test; a real EntityManager — not a mock — is what
            // surfaces this kind of bug. Affects V1 and V2 equally; this service is
            // reused unchanged by both, see docs/planning-v2-architecture-freeze.md §D).
            $this->em->flush();
          } catch (\Throwable $e) {
            if ($this->em->getConnection()->isTransactionActive()) {
                $this->em->getConnection()->rollBack();
            }
            throw $e;
          }
        }

        // ── 4. Publish missions — two targeted bulk UPDATEs ──────────────────
        $openMissionIds = [];
        if ($version !== null) {
            // D-150 — publishing and opening the affectations of the published missions commit
            // together: a mission is never ASSIGNED without its MissionAssignment.
            // D-196 — the transaction opened before step 2 (locks held since).
            $publication = $this->em->getConnection();
            try {
                // 4a. Pre-assigned missions (instrumentist already set) → ASSIGNED.
                //     These instrumentists own their mission immediately; no pool claim needed.
                $assignedCount = (int) $this->em->createQuery(
                    'UPDATE App\Entity\Mission m SET m.status = :assigned
                     WHERE m.planningVersion = :v AND m.status = :draft AND m.instrumentist IS NOT NULL'
                )
                    ->setParameter('assigned', MissionStatus::ASSIGNED)
                    ->setParameter('v',        $version)
                    ->setParameter('draft',    MissionStatus::DRAFT)
                    ->execute();

                // 4a'. D-150 — their affectations start now (source PLANNING_DEPLOYMENT).
                $this->assignments->openForDeployedVersion((int) $version->getId(), $deployedBy);

                // 4b. V2 rule (Batch 15A): ALL uncovered DRAFT missions → OPEN automatically.
                //     No manual selection required — the manager already reviewed assignments
                //     in the Preview Editor. Every DRAFT without an instrumentist goes to pool.
                //     $selectedUncoveredMissionIds is intentionally ignored for V2 path.
                $poolCount = (int) $this->em->createQuery(
                    'UPDATE App\Entity\Mission m SET m.status = :open
                     WHERE m.planningVersion = :v AND m.status = :draft AND m.instrumentist IS NULL'
                )
                    ->setParameter('open',  MissionStatus::OPEN)
                    ->setParameter('v',     $version)
                    ->setParameter('draft', MissionStatus::DRAFT)
                    ->execute();

                $publication->commit();
            } catch (\Throwable $e) {
                if ($publication->isTransactionActive()) {
                    $publication->rollBack();
                }
                throw $e;
            }

            $this->em->clear(Mission::class);
            $missionCount = $assignedCount + $poolCount;

            // 4c. Capture the IDs of newly-opened missions so the async handler can
            //     fan out OPEN_MISSION_AVAILABLE notifications to eligible instrumentists.
            //     Must run after em->clear() because the bulk UPDATE bypassed Doctrine's map.
            if ($poolCount > 0) {
                $rows = $this->em->createQuery(
                    'SELECT m.id FROM App\Entity\Mission m
                     WHERE m.planningVersion = :v AND m.status = :open'
                )
                    ->setParameter('v',    $version)
                    ->setParameter('open', MissionStatus::OPEN)
                    ->getResult();
                $openMissionIds = array_column($rows, 'id');
            }
        } else {
            // Legacy fallback: no versionId — bulk UPDATE by date range.
            // All missions in the period that are DRAFT become OPEN (old behaviour preserved).
            $dql = 'UPDATE App\Entity\Mission m SET m.status = :open
                    WHERE m.startAt >= :from AND m.startAt <= :to AND m.status = :draft';

            if ($siteId !== null) {
                $dql .= ' AND m.site = :siteId';
            }

            $q = $this->em->createQuery($dql)
                ->setParameter('open',  MissionStatus::OPEN)
                ->setParameter('from',  $fromDate->setTime(0, 0, 0))
                ->setParameter('to',    $toDate->setTime(23, 59, 59))
                ->setParameter('draft', MissionStatus::DRAFT);

            if ($siteId !== null) {
                $site = $this->em->find(Hospital::class, $siteId);
                if ($site !== null) {
                    $q->setParameter('siteId', $site);
                }
            }

            $missionCount = (int) $q->execute();
            $poolCount    = $missionCount; // legacy: all published as "open"
            $this->em->clear(Mission::class);
            $openMissionIds = $selectedUncoveredMissionIds; // V1: carry manager-selected IDs
        }

        // ── 5. Record the deployment (PENDING — worker will update to DONE/FAILED) ──
        $deployment = new PlanningDeployment();
        $deployment->setPeriodFrom($fromDate);
        $deployment->setPeriodTo($toDate);
        $deployment->setStatus(PlanningDeploymentStatus::PENDING);

        // After em->clear(), $deployedBy may be detached from the identity map.
        // getReference() returns a managed proxy without hitting the DB.
        $deployment->setDeployedBy(
            $this->em->getReference(User::class, $deployedBy->getId())
        );

        if ($siteId !== null) {
            $site = $this->em->find(Hospital::class, $siteId);
            $deployment->setSite($site ?? null);
        }

        $this->em->persist($deployment);

        // H1 (D-126) — the PlanningDeployment row and its PLANNING_DEPLOYED journal entry
        // commit together. (The earlier steps of deploy() keep their pre-existing,
        // non-atomic sequence of flushes/bulk UPDATEs — unchanged by H1.)
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->flush();
            $this->activity->deployed($version, (int) $deployment->getId(), [
                'periodFrom'        => $fromDate->format('Y-m-d'),
                'periodTo'          => $toDate->format('Y-m-d'),
                'siteId'            => $siteId,
                'missionCount'      => $missionCount,
                'assignedCount'     => $assignedCount,
                'openPoolCount'     => $poolCount,
                'archivedVersionId' => $archivedVersionId,
                'neutralizedCount'  => $neutralizedCount,
            ], $deployment->getDeployedBy());
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        // ── 6. Dispatch async PDF + email + notifications ─────────────────────
        // flush() above populates $deployment->getId() via Doctrine's identity map.
        // V2 path: openUncoveredIds carries the IDs fetched in step 4c — non-empty when any
        //   missions were auto-published to pool.  Enables OPEN_MISSION_AVAILABLE fan-out.
        // V1 legacy path: openUncoveredIds carries the manager-selected IDs as before.
        $this->bus->dispatch(new PlanningDeployPdfsMessage(
            from:              $from,
            to:                $to,
            siteId:            $siteId,
            deployedById:      $deployedBy->getId(),
            deploymentId:      $deployment->getId(),
            openUncoveredIds:  $openMissionIds,
        ));

        return [
            'deploymentId'  => $deployment->getId(),
            'missionCount'  => $missionCount,
            'openPoolCount' => $poolCount,
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * D-156 lot 1 — the ACTIVE version a deploy replaces is the one of the SAME target: same
     * site, or same site group, or (legacy) the global scope. `v.site IS NULL` alone matched
     * any group's or the global version: deploying group A could archive group B's ACTIVE
     * month, whose missions then stayed live but could no longer be opened in Modification
     * mode.
     */
    private function findActiveVersion(?int $siteId, \DateTimeImmutable $from, \DateTimeImmutable $to, ?int $siteGroupId = null): ?PlanningVersion
    {
        $qb = $this->em->createQueryBuilder()
            ->select('v')
            ->from(PlanningVersion::class, 'v')
            ->where('v.status = :active')
            ->andWhere('v.periodStart <= :to')
            ->andWhere('v.periodEnd >= :from')
            ->setParameter('active', PlanningVersionStatus::ACTIVE)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setMaxResults(1);

        if ($siteId !== null) {
            $qb->andWhere('v.site = :siteId')->setParameter('siteId', $siteId);

            return $qb->getQuery()->getOneOrNullResult();
        }

        $qb->andWhere('v.site IS NULL');
        if ($siteGroupId !== null) {
            // Same group first; otherwise a legacy global version (no site, no group) that
            // this group deploy supersedes — never another group's version.
            $sameGroup = (clone $qb)->andWhere('v.siteGroup = :siteGroupId')->setParameter('siteGroupId', $siteGroupId)
                ->getQuery()->getOneOrNullResult();
            if ($sameGroup !== null) {
                return $sameGroup;
            }
        }

        return $qb->andWhere('v.siteGroup IS NULL')->getQuery()->getOneOrNullResult();
    }
}
