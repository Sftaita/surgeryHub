<?php

namespace App\Service;

use App\Service\Prestation\PrestationGrouping;

use App\Dto\EligibilityResult;
use App\Dto\ProposedSlot;
use App\Dto\ScheduleConflictDetail;
use App\Entity\Absence;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\MissionAssignmentEndReason;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Service\Availability\InstrumentistCommitmentReader;
use App\Service\Prestation\PrestationGrouping as Grouping;
use App\Service\Prestation\MultiRoomExemption;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;

/**
 * Single source of truth for mission eligibility decisions (ADR D-057).
 *
 * All eligibility checks MUST go through this service — never duplicate
 * rules in controllers, voters, notification handlers, or anywhere else.
 *
 * Performance contract (D-036): a constant number of DB queries for the batch methods
 * (findEligibleByMission, evaluateAllCandidates), regardless of candidate or mission count —
 * 3 DQL queries plus, since D-151/D-152, one DBAL UNION query for the surgeon's exclusions;
 * never one per candidate or per mission.
 *
 * D-151 / D-152 — three more reasons: REFUSED_FOR_MISSION (the mission's surgeon refused this
 * person's affectation to THIS mission — MissionAssignment.endReason) and
 * SURGEON_INCOMPATIBILITY (an active incompatibility with the mission's surgeon), both on every
 * path (claim, offer, assignment, pool solicitation, manager pickers, planning roster) and
 * blocking under every policy; MISSION_ALREADY_STARTED (claim and pool solicitation only: a
 * started mission is never taken from the pool, while a manager can still assign or correct it).
 *
 * D-196 — one affiliation rule for everyone (B01-5): an instrumentist works on a site only if a
 * manager affiliated her to it (SiteMembership), whatever her employment type — the former
 * FREELANCER exemption is gone from every path. NO_SITE_MEMBERSHIP is reported by every
 * evaluation (claim, offer, assignment, reassignment, pool, pickers, roster) and blocks under
 * every policy; it is not re-applied to an administrative correction of a mission already over
 * (B01-1). Time overlaps are read from InstrumentistCommitmentReader only (B01-4: blocking
 * statuses, global across sites and planning versions, extension point for non-Mission
 * engagements). The $lockedRead variants re-read overlaps with a locking read, for
 * InstrumentistEngagementGuard (after InstrumentistScheduleLock, same transaction).
 */
class MissionEligibilityService
{
    /** D-196 — what the manager may do with a candidate in this context (serializeCandidate()). */
    public const CANDIDATE_ACTION_ASSIGN = 'ASSIGN';
    public const CANDIDATE_ACTION_ADMINISTRATIVE_CORRECTION = 'ASSIGN_ADMINISTRATIVE_CORRECTION';

    /** D-196 — picker groups (serializeCandidate()). */
    public const PICKER_GROUP_AVAILABLE = 'AVAILABLE';
    public const PICKER_GROUP_AFFILIATED_UNAVAILABLE = 'AFFILIATED_UNAVAILABLE';
    public const PICKER_GROUP_NOT_AFFILIATED = 'NOT_AFFILIATED';

    private readonly InstrumentistCommitmentReader $commitments;
    private readonly MultiRoomExemption $multiRoom;

    public function __construct(
        private readonly EntityManagerInterface $em,
        ?InstrumentistCommitmentReader $commitments = null,
        // D-196 Révision 3 — when a D-156 multi-room overlap is allowed; always autowired.
        ?MultiRoomExemption $multiRoom = null,
    ) {
        // Always autowired; a plain unit test that omits it still gets the real reader.
        $this->commitments = $commitments ?? new InstrumentistCommitmentReader($em);
        $this->multiRoom = $multiRoom ?? new MultiRoomExemption($em);
    }

    /**
     * Evaluates whether a single candidate is eligible to claim a mission.
     * Runs up to 3 targeted DB queries (membership, absence, conflict).
     * Used by MissionPostDeployService::claim() — as a fast pre-check, then authoritatively
     * with $lockedRead = true under InstrumentistScheduleLock (D-196).
     */
    public function evaluate(Mission $mission, User $candidate, bool $lockedRead = false): EligibilityResult
    {
        $reasons = [];

        // In-memory checks — no DB queries
        if (!$candidate->isActive()) {
            $reasons[] = EligibilityReason::INACTIVE;
        }
        if ($mission->getStatus() !== MissionStatus::OPEN) {
            $reasons[] = EligibilityReason::INCOMPATIBLE_STATUS;
        }
        if ($mission->getInstrumentist() !== null) {
            $reasons[] = EligibilityReason::ALREADY_ASSIGNED;
        }
        if (self::hasStarted($mission, Clock::get()->now())) {
            $reasons[] = EligibilityReason::MISSION_ALREADY_STARTED;
        }

        $site    = $mission->getSite();
        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();

        if ($site !== null && $this->lacksSiteMembership($candidate, $site)) {
            $reasons[] = EligibilityReason::NO_SITE_MEMBERSHIP;
        }

        if ($startAt !== null && $this->isAbsentOn($candidate, $startAt)) {
            $reasons[] = EligibilityReason::ABSENT;
        }

        if ($startAt !== null && $endAt !== null) {
            array_push($reasons, ...$this->scheduleConflictReasons($candidate, $startAt, $endAt, $mission->getId() ?? 0, $mission, $lockedRead));
        }

        // D-151 / D-152 — refused on this very mission, or incompatible with its surgeon.
        array_push($reasons, ...$this->exclusionReasons($mission, $candidate));

        return new EligibilityResult($candidate, $reasons);
    }

    /**
     * BL-136 — ce qui empêche $candidate de prendre cette offre, tel qu'on le lui dit ; null si rien.
     *
     * @return array{code: string, message: string, resolvable: bool}|null
     */
    public function claimBlock(Mission $mission, User $candidate): ?array
    {
        $reasons = $this->evaluate($mission, $candidate)->reasons;
        if ($reasons === []) {
            return null;
        }
        // Un congé seul peut être levé par la personne ; avec un autre motif, c'est cet autre motif qui bloque.
        $others = array_values(array_filter($reasons, static fn (EligibilityReason $r) => $r !== EligibilityReason::ABSENT));
        $reason = $others[0] ?? EligibilityReason::ABSENT;

        return [
            'code'       => $reason->value,
            'message'    => match ($reason) {
                EligibilityReason::ABSENT            => 'Vous êtes en congé ce jour-là.',
                EligibilityReason::SCHEDULE_CONFLICT => 'Vous êtes déjà occupé(e) à cet horaire.',
                default                              => $reason->label() . '.',
            },
            'resolvable' => $others === [],
        ];
    }

    /**
     * Single source of truth (D-101) for "can this candidate be assigned/reassigned to
     * this mission's current slot?" — used by every MANAGER-driven assign/reassign/
     * schedule-change/addition path and by the draft writers (generator, planning editor,
     * draft assignment, alert actions), through InstrumentistEngagementGuard (D-196).
     *
     * Reports INACTIVE, NO_SITE_MEMBERSHIP, ABSENT, SCHEDULE_CONFLICT (or the reason of a
     * non-Mission commitment) and the surgeon's exclusions — never INCOMPATIBLE_STATUS/
     * ALREADY_ASSIGNED (claim-specific). The caller's EligibilityEnforcementPolicy decides
     * which of them block.
     *
     * D-196 — NO_SITE_MEMBERSHIP now applies to managers too (amends D-101: a manager could
     * assign anyone anywhere). B01-1: it is NOT applied to a mission already over (endAt in
     * the past): an administrative correction of past activity is never blocked
     * retroactively by today's affiliations. A future schedule change re-runs everything.
     *
     * $excludeMissionId defaults to the mission's own id (a schedule change on mission #42
     * must never conflict against mission #42 itself); callers evaluating a hypothetical
     * *new* slot not yet attached to this mission may pass a different id.
     */
    public function evaluateForReassignment(Mission $mission, User $candidate, ?int $excludeMissionId = null, bool $lockedRead = false): EligibilityResult
    {
        $reasons = [];

        if (!$candidate->isActive()) {
            $reasons[] = EligibilityReason::INACTIVE;
        }

        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();

        $site = $mission->getSite();
        if ($site !== null && !self::isOver($mission, Clock::get()->now()) && $this->lacksSiteMembership($candidate, $site)) {
            $reasons[] = EligibilityReason::NO_SITE_MEMBERSHIP;
        }

        if ($startAt !== null && $this->isAbsentOn($candidate, $startAt)) {
            $reasons[] = EligibilityReason::ABSENT;
        }

        if ($startAt !== null && $endAt !== null) {
            $excludeId = $excludeMissionId ?? ($mission->getId() ?? 0);
            array_push($reasons, ...$this->scheduleConflictReasons($candidate, $startAt, $endAt, $excludeId, $mission, $lockedRead));
        }

        // D-151 / D-152 — never bypassed by a manager assignment, a reassignment or an offer.
        array_push($reasons, ...$this->exclusionReasons($mission, $candidate));

        return new EligibilityResult($candidate, $reasons);
    }

    /**
     * D-196 (B01-3) — what an instrumentist-declared mission reveals: the reasons she could
     * not have been assigned to that slot (conflict, absence…) and the overlapping engagements
     * themselves. NEVER blocking — a declaration records activity that really happened; the
     * manager sees this at approval (MissionDetailDto::$declarationReview, approve-declared
     * audit payload). $lockedRead — re-read under InstrumentistScheduleLock (approval).
     *
     * @return array{reasons: list<string>, conflicts: list<array<string, int|string|null>>}
     */
    public function declarationReview(Mission $mission, bool $lockedRead = false): array
    {
        $instrumentist = $mission->getInstrumentist();
        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();
        if ($instrumentist === null || $startAt === null || $endAt === null) {
            return ['reasons' => [], 'conflicts' => []];
        }

        $reasons = $this->evaluateForReassignment($mission, $instrumentist, null, $lockedRead)->reasons;

        $conflicts = [];
        foreach ($this->commitments->overlappingMissions([$instrumentist], $startAt, $endAt, [$mission->getId() ?? 0]) as $other) {
            if (!$this->isLegitimateMultiRoom($other, $instrumentist, $mission, $startAt, $endAt)) {
                $conflicts[] = ScheduleConflictDetail::fromMission($other)->toArray();
            }
        }

        return [
            'reasons'   => array_values(array_map(static fn (EligibilityReason $r) => $r->value, $reasons)),
            'conflicts' => $conflicts,
        ];
    }

    /** B01-1 — a mission whose end has passed: its corrections are administrative. */
    public static function isOver(Mission $mission, \DateTimeImmutable $now): bool
    {
        $endAt = $mission->getEndAt();

        return $endAt !== null && $endAt <= $now;
    }

    /**
     * D-125 — "can this instrumentist be sent a nominative request (TARGETED publication)
     * for this mission's slot?". The offer only makes sense if its target will be able to
     * accept it: accepting IS the existing claim(), gated by evaluate() — so this checks the
     * same person-level reasons evaluate() does (INACTIVE, NO_SITE_MEMBERSHIP, ABSENT,
     * SCHEDULE_CONFLICT), minus evaluate()'s mission-state reasons (INCOMPATIBLE_STATUS/
     * ALREADY_ASSIGNED — the mission is typically still DRAFT at offer time). Reuses
     * evaluateForReassignment() for INACTIVE/ABSENT/SCHEDULE_CONFLICT — no second
     * implementation of any check.
     */
    public function evaluateForOffer(Mission $mission, User $candidate): EligibilityResult
    {
        // D-196 — evaluateForReassignment() already reports NO_SITE_MEMBERSHIP for everyone.
        return $this->evaluateForReassignment($mission, $candidate);
    }

    /**
     * D-151 / D-152 — why this candidate is excluded from this very mission by its surgeon:
     * REFUSED_FOR_MISSION (her affectation to it was refused) and/or SURGEON_INCOMPATIBILITY
     * (an active incompatibility with its surgeon). One query. The incompatibility is read by
     * surgeon, so it applies to a mission not persisted yet too (new planning line, post-deploy
     * addition); a refusal only exists on a persisted mission (D-150).
     *
     * @return EligibilityReason[]
     */
    public function exclusionReasons(Mission $mission, User $candidate): array
    {
        $surgeonId = $mission->getSurgeon()?->getId();
        if ($candidate->getId() === null || ($mission->getId() === null && $surgeonId === null)) {
            return [];
        }

        $reasons = $this->em->getConnection()->fetchFirstColumn(
            "SELECT 'REFUSED_FOR_MISSION' FROM mission_assignment
              WHERE mission_id = ? AND instrumentist_id = ? AND end_reason = ?
             UNION ALL
             SELECT 'SURGEON_INCOMPATIBILITY' FROM surgeon_instrumentist_incompatibility
              WHERE surgeon_id = ? AND instrumentist_id = ? AND lifted_at IS NULL",
            [$mission->getId() ?? 0, $candidate->getId(), MissionAssignmentEndReason::REFUSED_BY_SURGEON->value, $surgeonId ?? 0, $candidate->getId()],
            [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return array_values(array_unique(array_map(static fn ($r) => EligibilityReason::from((string) $r), $reasons), SORT_REGULAR));
    }

    /** D-152 — an active incompatibility between this surgeon and this instrumentist. */
    public function isIncompatible(User $surgeon, User $instrumentist): bool
    {
        if ($surgeon->getId() === null || $instrumentist->getId() === null) {
            return false;
        }

        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM surgeon_instrumentist_incompatibility WHERE surgeon_id = ? AND instrumentist_id = ? AND lifted_at IS NULL',
            [$surgeon->getId(), $instrumentist->getId()],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }

    /**
     * D-152 — every active incompatible pair of these surgeons, in one query, as
     * "surgeonId-instrumentistId" keys (the table's active_pair_key). For bulk readers that
     * must not query per line (planning V2 preview, recurring posts list).
     *
     * @param int[] $surgeonIds
     * @return array<string, true>
     */
    public function activeIncompatiblePairs(array $surgeonIds): array
    {
        $surgeonIds = array_values(array_unique(array_map('intval', array_filter($surgeonIds))));
        if ($surgeonIds === []) {
            return [];
        }

        $keys = $this->em->getConnection()->fetchFirstColumn(
            'SELECT CONCAT(surgeon_id, \'-\', instrumentist_id) FROM surgeon_instrumentist_incompatibility
              WHERE lifted_at IS NULL AND surgeon_id IN (?)',
            [$surgeonIds],
            [ArrayParameterType::INTEGER],
        );

        return array_fill_keys(array_map('strval', $keys), true);
    }

    /**
     * D-152 — same question as isIncompatible(), as a LOCKING read (FOR SHARE) on the
     * (surgeon, instrumentist) index range, for callers inside a transaction that are about to
     * affect this instrumentist (claim, assignments). A concurrent creation of the
     * incompatibility either commits first (seen here → refused) or waits for this transaction
     * (and then finds the new affectation as a conflict to raise): never a silent overlap.
     *
     * D-196 (portée des verrous) — l'index de la paire est imposé : le verrou ne couvre que la
     * paire (chirurgien, instrumentiste), quel que soit le plan que choisiraient les statistiques.
     */
    public function isIncompatibleLocked(User $surgeon, User $instrumentist): bool
    {
        if ($surgeon->getId() === null || $instrumentist->getId() === null) {
            return false;
        }

        return (bool) $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM surgeon_instrumentist_incompatibility FORCE INDEX (idx_sii_pair) WHERE surgeon_id = ? AND instrumentist_id = ? AND lifted_at IS NULL FOR SHARE',
            [$surgeon->getId(), $instrumentist->getId()],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }

    /**
     * D-151 / D-152 — one query for any number of persisted missions:
     * missionId → userId → EligibilityReason[] (refused on that mission, incompatible with its surgeon).
     *
     * @param Mission[] $missions
     * @return array<int, array<int, EligibilityReason[]>>
     */
    private function exclusionsByMission(array $missions): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (Mission $m) => $m->getId(), $missions))));
        if ($ids === []) {
            return [];
        }

        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT a.mission_id AS mission_id, a.instrumentist_id AS user_id, 'REFUSED_FOR_MISSION' AS reason
               FROM mission_assignment a
              WHERE a.mission_id IN (?) AND a.end_reason = ?
             UNION ALL
             SELECT m.id, i.instrumentist_id, 'SURGEON_INCOMPATIBILITY'
               FROM surgeon_instrumentist_incompatibility i
               JOIN mission m ON m.surgeon_id = i.surgeon_id
              WHERE m.id IN (?) AND i.lifted_at IS NULL",
            [$ids, MissionAssignmentEndReason::REFUSED_BY_SURGEON->value, $ids],
            [ArrayParameterType::INTEGER, ParameterType::STRING, ArrayParameterType::INTEGER],
        );

        $exclusions = [];
        foreach ($rows as $row) {
            $exclusions[(int) $row['mission_id']][(int) $row['user_id']][] = EligibilityReason::from((string) $row['reason']);
        }

        return $exclusions;
    }

    /**
     * D-152 — instrumentists actively incompatible with $surgeon: userId → true. One query.
     *
     * @return array<int, true>
     */
    private function incompatibleInstrumentistsOf(User $surgeon): array
    {
        if ($surgeon->getId() === null) {
            return [];
        }

        $ids = $this->em->getConnection()->fetchFirstColumn(
            'SELECT instrumentist_id FROM surgeon_instrumentist_incompatibility WHERE surgeon_id = ? AND lifted_at IS NULL',
            [$surgeon->getId()],
            [ParameterType::INTEGER],
        );

        return array_fill_keys(array_map('intval', $ids), true);
    }

    /** D-151 — a mission whose start time has passed can no longer be claimed from the pool. */
    public static function hasStarted(Mission $mission, \DateTimeImmutable $now): bool
    {
        $startAt = $mission->getStartAt();

        return $startAt !== null && $startAt <= $now;
    }

    /**
     * D-196 (B01-5) — THE affiliation rule: has a manager affiliated this person to this site?
     * Same answer for every employment type (no FREELANCER exemption any more). Never creates
     * anything. Also used by SurgeonSchedulePostService (default instrumentist of a post) and
     * PlanningDraftRevalidationService (deploy).
     */
    public function hasSiteMembership(User $candidate, Hospital $site): bool
    {
        return !$this->lacksSiteMembership($candidate, $site);
    }

    /** Q1 — site membership. */
    private function lacksSiteMembership(User $candidate, Hospital $site): bool
    {
        if ($candidate->getId() === null || $site->getId() === null) {
            return true;
        }

        $count = (int) $this->em->createQuery(
            'SELECT COUNT(sm.id) FROM App\Entity\SiteMembership sm
             WHERE sm.user = :user AND sm.site = :site'
        )
            ->setParameter('user', $candidate)
            ->setParameter('site', $site)
            ->getSingleScalarResult();

        return $count === 0;
    }

    /** Q2 — approved absence covering the given day. */
    private function isAbsentOn(User $candidate, \DateTimeImmutable $startAt): bool
    {
        $day = new \DateTimeImmutable($startAt->format('Y-m-d'));
        $count = (int) $this->em->createQuery(
            'SELECT COUNT(a.id) FROM App\Entity\Absence a
             WHERE a.user = :user
               AND a.dateStart <= :day AND a.dateEnd >= :day'
        )
            ->setParameter('user', $candidate)
            ->setParameter('day', $day)
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * BUG A (2026-09-09) — same query as isAbsentOn(), but returning the actual Absence row
     * instead of a boolean, so a caller building a structured error response (which day
     * exactly, which absence id) never has to re-derive or duplicate this matching rule.
     * Absence periods for one user are not expected to overlap in practice; if they somehow
     * do, the earliest (lowest id) is returned — an arbitrary but stable and harmless choice,
     * since it only feeds a UI message, never a business decision.
     */
    public function findBlockingAbsence(User $candidate, \DateTimeImmutable $startAt): ?Absence
    {
        $day = new \DateTimeImmutable($startAt->format('Y-m-d'));

        return $this->em->createQuery(
            'SELECT a FROM App\Entity\Absence a
             WHERE a.user = :user
               AND a.dateStart <= :day AND a.dateEnd >= :day
             ORDER BY a.id ASC'
        )
            ->setParameter('user', $candidate)
            ->setParameter('day', $day)
            ->setMaxResults(1)
            ->getOneOrNullResult();
    }

    /**
     * Q3 — overlapping engagements of $candidate (D-196, InstrumentistCommitmentReader): her
     * missions with a blocking status (cross-site, cross-PlanningVersion by construction —
     * scoped by person only; half-open overlap A.startAt < B.endAt AND A.endAt > B.startAt)
     * → SCHEDULE_CONFLICT, plus any non-Mission commitment → the reason its source declares.
     *
     * D-156 — a multi-room overlap (BLOC, same surgeon, same site, same local date as $target
     * — PrestationGrouping::isMultiRoomSlot()) is not a conflict ONLY inside the D-156
     * workflow (D-196 Révision 3, MultiRoomExemption): a DRAFT group awaiting its
     * confirmation, a group the manager confirmed, or a past prestation. Every other overlap
     * (other surgeon, other site, consultation, unconfirmed group…) stays a conflict.
     *
     * $lockedRead — locking read of the latest committed rows (caller holds
     * InstrumentistScheduleLock in its transaction).
     *
     * @return EligibilityReason[]
     */
    private function scheduleConflictReasons(User $candidate, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, int $excludeMissionId, ?Mission $target = null, bool $lockedRead = false): array
    {
        $reasons = [];
        if ($lockedRead && $candidate->getId() !== null) {
            foreach ($this->commitments->lockedOverlappingMissions((int) $candidate->getId(), $startAt, $endAt, [$excludeMissionId]) as $slot) {
                if (!($target !== null && Grouping::isMultiRoomLockedSlot($slot, $target->getSurgeon(), $target->getSite(), $target->getType(), $startAt, $endAt)
                    && $this->multiRoom->allows($slot, $target, $candidate, $endAt))) {
                    $reasons[] = EligibilityReason::SCHEDULE_CONFLICT;
                    break;
                }
            }
        } else {
            foreach ($this->commitments->overlappingMissions([$candidate], $startAt, $endAt, [$excludeMissionId]) as $existing) {
                if (!$this->isLegitimateMultiRoom($existing, $candidate, $target, $startAt, $endAt)) {
                    $reasons[] = EligibilityReason::SCHEDULE_CONFLICT;
                    break;
                }
            }
        }

        foreach ($this->commitments->otherCommitments([(int) $candidate->getId()], $startAt, $endAt, $lockedRead)[(int) $candidate->getId()] ?? [] as $commitment) {
            $reasons[] = $commitment->reason;
        }

        return array_values(array_unique($reasons, SORT_REGULAR));
    }

    /**
     * D-156 / D-196 Révision 3 — the D-156 criteria (same instrumentist, surgeon, site, day,
     * BLOC) AND the D-156 workflow (a DRAFT group of one version awaiting its confirmation, a
     * group the manager confirmed, or a past prestation) — MultiRoomExemption. The criteria
     * alone never exempt an overlap.
     */
    private function isLegitimateMultiRoom(Mission $existing, User $candidate, ?Mission $target, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt): bool
    {
        return $target !== null
            && PrestationGrouping::isMultiRoomSlot($existing, $candidate, $target->getSurgeon(), $target->getSite(), $target->getType(), $startAt, $endAt)
            && $this->multiRoom->allows($existing, $target, $candidate, $endAt);
    }

    /**
     * H3 (D-129) — eligible candidates PER MISSION for pool solicitation: exactly the people
     * who could take THAT mission (missionId → User[]), never a per-site union. This is the
     * only candidate list OpenMissionPoolNotifier may use — the former per-site findEligible()
     * (which let a person receive missions she was in conflict with) is gone.
     *
     * Same rules as evaluate() / claim()'s gate (D-057, D-196): active ROLE_INSTRUMENTIST
     * affiliated to the mission's site (no employment-type exemption), not absent that day, no
     * overlapping blocking engagement (InstrumentistCommitmentReader). A mission that is not OPEN, or already has an instrumentist, has no candidates
     * (mission-level ALREADY_ASSIGNED / INCOMPATIBLE_STATUS — never solicit for it).
     *
     * Exactly 3 DB queries whatever the number of missions and candidates (D-036): no N+1.
     *
     * @param  Mission[] $missions
     * @return array<int, User[]>  missionId → eligible User[] (every input mission id is a key)
     */
    public function findEligibleByMission(array $missions): array
    {
        $now    = Clock::get()->now();
        $result = [];
        $openMissions = [];
        foreach ($missions as $m) {
            if ($m->getId() === null) {
                continue;
            }
            $result[$m->getId()] = [];
            // D-151 — a started mission is never offered to the pool any more.
            if ($m->getStatus() === MissionStatus::OPEN && $m->getInstrumentist() === null && !self::hasStarted($m, $now)) {
                $openMissions[] = $m;
            }
        }
        if (empty($openMissions)) {
            return $result;
        }

        // Collect unique sites from the open missions
        $siteById = [];
        foreach ($openMissions as $m) {
            $site = $m->getSite();
            if ($site !== null && $site->getId() !== null) {
                $siteById[$site->getId()] = $site;
            }
        }
        if (empty($siteById)) {
            return $result;
        }

        // Q1 — every active ROLE_INSTRUMENTIST affiliated to one of the relevant sites
        // (D-196: the same rule for everyone — no FREELANCER exemption any more).
        $rows = $this->em->createQuery(
            'SELECT u AS user, IDENTITY(sm.site) AS siteId
             FROM App\Entity\User u
             JOIN App\Entity\SiteMembership sm WITH sm.user = u AND sm.site IN (:sites)
             WHERE u.active = true AND u.roles LIKE :role'
        )
            ->setParameter('sites', array_values($siteById))
            ->setParameter('role', '%ROLE_INSTRUMENTIST%')
            ->getResult();

        if (empty($rows)) {
            return $result;
        }

        $candidateById = []; // userId → User
        $usersBySiteId = []; // siteId → [userId => true, ...] (set — avoids duplicates)

        foreach ($rows as $row) {
            /** @var User $user */
            $user   = $row['user'];
            $userId = $user->getId();
            $candidateById[$userId] = $user;
            if ($row['siteId'] !== null) {
                $usersBySiteId[(int) $row['siteId']][$userId] = true;
            }
        }

        $candidates = array_values($candidateById);

        // Compute period bounds for batch queries
        $minDate    = null;
        $maxDate    = null;
        $minStartAt = null;
        $maxEndAt   = null;

        foreach ($openMissions as $m) {
            $startAt = $m->getStartAt();
            $endAt   = $m->getEndAt();
            if ($startAt === null || $endAt === null) {
                continue;
            }
            $day = new \DateTimeImmutable($startAt->format('Y-m-d'));
            if ($minDate === null || $day < $minDate) {
                $minDate = $day;
            }
            if ($maxDate === null || $day > $maxDate) {
                $maxDate = $day;
            }
            if ($minStartAt === null || $startAt < $minStartAt) {
                $minStartAt = $startAt;
            }
            if ($maxEndAt === null || $endAt > $maxEndAt) {
                $maxEndAt = $endAt;
            }
        }

        // Q2 — absences for all candidates covering any part of the period
        $absencesByUser = [];
        if ($minDate !== null && $maxDate !== null) {
            /** @var Absence[] $absences */
            $absences = $this->em->createQuery(
                'SELECT a FROM App\Entity\Absence a
                 WHERE a.user IN (:users)
                   AND a.dateStart <= :maxDate AND a.dateEnd >= :minDate'
            )
                ->setParameter('users', $candidates)
                ->setParameter('minDate', $minDate)
                ->setParameter('maxDate', $maxDate)
                ->getResult();

            foreach ($absences as $absence) {
                $uid = $absence->getUser()?->getId();
                if ($uid !== null) {
                    $absencesByUser[$uid][] = $absence;
                }
            }
        }

        // Q3 — blocking engagements of all candidates in the period (D-196, single source)
        $conflictsByUser = [];
        $commitmentsByUser = [];
        if ($minStartAt !== null && $maxEndAt !== null) {
            foreach ($this->commitments->overlappingMissions($candidates, $minStartAt, $maxEndAt) as $conflict) {
                $uid = $conflict->getInstrumentist()?->getId();
                if ($uid !== null) {
                    $conflictsByUser[$uid][] = $conflict;
                }
            }
            $commitmentsByUser = $this->commitments->otherCommitments(array_keys($candidateById), $minStartAt, $maxEndAt);
        }

        // Q4 (D-151 / D-152) — people refused on each mission, or incompatible with its surgeon.
        $exclusions = $this->exclusionsByMission($openMissions);

        // Per-mission PHP evaluation over the preloaded data — no further query.
        foreach ($openMissions as $mission) {
            $siteId = $mission->getSite()?->getId();
            if ($siteId === null) {
                continue;
            }
            foreach (array_keys($usersBySiteId[$siteId] ?? []) as $userId) {
                if (isset($exclusions[(int) $mission->getId()][$userId])) {
                    continue;
                }
                $candidate = $candidateById[$userId];
                if ($this->isEligibleForMission($candidate, $mission, $absencesByUser, $conflictsByUser, $commitmentsByUser)) {
                    $result[$mission->getId()][] = $candidate;
                }
            }
        }

        return $result;
    }

    /**
     * Evaluates the candidates of a single mission — the mission-scoped candidate LIST used
     * by manager-facing pickers (D-102, Lot 2). Uses exactly 3 DB queries (D-036), plus the
     * exclusions query. Designed for the manager endpoint.
     *
     * D-196 — the list is every ACTIVE instrumentist plus every (even inactive) member of the
     * site: a non-affiliated person is listed greyed with NO_SITE_MEMBERSHIP (blocking under
     * every policy) instead of silently missing — whatever her employment type (before D-196 a
     * non-affiliated freelancer could take the mission herself but was invisible here).
     * Reports INACTIVE, NO_SITE_MEMBERSHIP, ABSENT, SCHEDULE_CONFLICT and the surgeon's
     * exclusions. Does not report ALREADY_ASSIGNED or INCOMPATIBLE_STATUS — those are
     * mission-level concerns the caller can surface independently.
     *
     * @return EligibilityResult[]
     */
    public function evaluateAllCandidates(Mission $mission): array
    {
        $site = $mission->getSite();
        if ($site === null) {
            return [];
        }

        // Q1 — ROLE_INSTRUMENTIST: active ones, plus members of the site even inactive (Lot 2),
        // with their membership of the site (D-196).
        $rows = $this->em->createQuery(
            'SELECT u AS user, sm.id AS membershipId FROM App\Entity\User u
             LEFT JOIN App\Entity\SiteMembership sm WITH sm.user = u AND sm.site = :site
             WHERE u.roles LIKE :role AND (u.active = true OR sm.id IS NOT NULL)'
        )
            ->setParameter('site', $site)
            ->setParameter('role', '%ROLE_INSTRUMENTIST%')
            ->getResult();

        if (empty($rows)) {
            return [];
        }

        /** @var User[] $candidates */
        $candidates = [];
        $memberIds  = [];
        foreach ($rows as $row) {
            /** @var User $u */
            $u = $row['user'];
            $candidates[$u->getId()] = $u;
            if ($row['membershipId'] !== null) {
                $memberIds[$u->getId()] = true;
            }
        }
        $candidates = array_values($candidates);

        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();

        // Q2 — absences on the mission date
        $absencesByUser = [];
        if ($startAt !== null) {
            $day = new \DateTimeImmutable($startAt->format('Y-m-d'));
            /** @var Absence[] $absences */
            $absences = $this->em->createQuery(
                'SELECT a FROM App\Entity\Absence a
                 WHERE a.user IN (:users)
                   AND a.dateStart <= :day AND a.dateEnd >= :day'
            )
                ->setParameter('users', $candidates)
                ->setParameter('day', $day)
                ->getResult();

            foreach ($absences as $absence) {
                $uid = $absence->getUser()?->getId();
                if ($uid !== null) {
                    $absencesByUser[$uid][] = $absence;
                }
            }
        }

        // Q3 — overlapping blocking engagements (D-196, single source)
        $conflictsByUser   = [];
        $commitmentsByUser = [];
        if ($startAt !== null && $endAt !== null) {
            foreach ($this->commitments->overlappingMissions($candidates, $startAt, $endAt, [$mission->getId() ?? 0]) as $conflict) {
                $uid = $conflict->getInstrumentist()?->getId();
                if ($uid !== null) {
                    $conflictsByUser[$uid][] = $conflict;
                }
            }
            $commitmentsByUser = $this->commitments->otherCommitments(array_map(static fn (User $u) => (int) $u->getId(), $candidates), $startAt, $endAt);
        }
        $missionOver = self::isOver($mission, Clock::get()->now());

        $missionDay = $startAt !== null
            ? new \DateTimeImmutable($startAt->format('Y-m-d'))
            : null;

        // Q4 (D-151 / D-152) — people refused on this mission, or incompatible with its surgeon.
        $exclusions = $mission->getId() !== null
            ? ($this->exclusionsByMission([$mission])[(int) $mission->getId()] ?? [])
            : array_map(static fn () => [EligibilityReason::SURGEON_INCOMPATIBILITY],
                $mission->getSurgeon() !== null ? $this->incompatibleInstrumentistsOf($mission->getSurgeon()) : []);

        $results = [];
        foreach ($candidates as $candidate) {
            $uid     = $candidate->getId();
            $reasons = [];
            $matchedAbsence  = null;
            $matchedConflict = null;

            if (!$candidate->isActive()) {
                $reasons[] = EligibilityReason::INACTIVE;
            }
            if (!$missionOver && !isset($memberIds[$uid])) {
                $reasons[] = EligibilityReason::NO_SITE_MEMBERSHIP;
            }
            array_push($reasons, ...($exclusions[$uid] ?? []));

            if ($missionDay !== null) {
                foreach ($absencesByUser[$uid] ?? [] as $absence) {
                    if ($absence->getDateStart() <= $missionDay && $absence->getDateEnd() >= $missionDay) {
                        $reasons[] = EligibilityReason::ABSENT;
                        $matchedAbsence = $absence;
                        break;
                    }
                }
            }

            if ($startAt !== null && $endAt !== null) {
                foreach ($conflictsByUser[$uid] ?? [] as $conflict) {
                    if ($conflict->getStartAt() < $endAt && $conflict->getEndAt() > $startAt
                        && !$this->isLegitimateMultiRoom($conflict, $candidate, $mission, $startAt, $endAt)) {
                        $reasons[] = EligibilityReason::SCHEDULE_CONFLICT;
                        $matchedConflict = $conflict;
                        break;
                    }
                }
                foreach ($commitmentsByUser[$uid] ?? [] as $commitment) {
                    $reasons[] = $commitment->reason;
                }
            }

            $results[] = new EligibilityResult($candidate, array_values(array_unique($reasons, SORT_REGULAR)), $matchedAbsence, $matchedConflict, null, isset($memberIds[$uid]), $missionOver);
        }

        return $results;
    }

    /**
     * D-102 (Lot 2) — evaluates the FULL active-instrumentist roster (not site-scoped —
     * matches the existing, historically unscoped `GET /api/instrumentists` picker used
     * by the Preview Editor and Mode Modification) against a HYPOTHETICAL slot that may
     * not have a persisted Mission yet (a new preview line, a bulk-assign target, a
     * Mode Modification "add mission" draft). Reports INACTIVE (roster is
     * already active-only, so structurally never fires — kept for interface symmetry
     * with evaluateAllCandidates()/EligibilityReason completeness), NO_SITE_MEMBERSHIP
     * (D-196: for everyone, blocking under every policy),
     * ABSENT, SCHEDULE_CONFLICT. 4 DB queries (roster, membership, absence, conflict) —
     * the same batch-query discipline as findEligibleByMission()/evaluateAllCandidates() (D-036),
     * one more query than those because this method is not pre-scoped to a single site
     * by its JOIN the way evaluateAllCandidates() is.
     *
     * $excludeMissionId — the mission being edited, if any (so it never conflicts
     * against its own current slot). Null for a genuinely new line/mission.
     *
     * D-165 — $proposals: the editor's other unsaved lines of that day. An edited existing
     * mission is evaluated at its PROPOSED slot/instrumentist (its persisted row no longer
     * counts; a cancelled one no longer counts at all), and a new line with an instrumentist
     * counts like a mission. Same half-open overlap rule [start, end) as everywhere
     * (A.start < B.end AND B.start < A.end): 07:45–14:00 and 14:00–18:00 never conflict. A
     * conflict with a persisted mission is reported first (it is real); otherwise the
     * proposed line is reported with source PROPOSED. At most 3 more queries (names, statuses).
     *
     * @param ProposedSlot[] $proposals
     * @return EligibilityResult[]
     */
    public function evaluateRoster(
        ?Hospital $site,
        \DateTimeImmutable $startAt,
        \DateTimeImmutable $endAt,
        ?int $excludeMissionId = null,
        // D-152 — the slot's surgeon, when known: his incompatible instrumentists are reported
        // (SURGEON_INCOMPATIBILITY, blocking) — one more query.
        ?User $surgeon = null,
        array $proposals = [],
        ?MissionType $slotType = null,
        // D-196 Révision 3 — a new line of a DRAFT editor (generation / reopened draft): its
        // multi-room group is being identified (deploy asks for the confirmation). False in
        // Mode Modification, where only a confirmed group exempts an overlap.
        bool $draftLine = false,
    ): array {
        // D-156 — the mission being edited (if any) gives the slot its surgeon, site and type,
        // otherwise the request does (a line not saved yet), so a legitimate multi-room overlap
        // — saved or only proposed by the editor — is not reported as a conflict for that slot.
        $context = $excludeMissionId !== null ? $this->em->find(Mission::class, $excludeMissionId) : null;
        // D-198 — the requested surgeon and site win: the construction editor may be changing them.
        $slotSurgeon = $surgeon ?? $context?->getSurgeon();
        $slotSite = $site ?? $context?->getSite();
        $slotType = $context?->getType() ?? $slotType;

        // Q1 — full active ROLE_INSTRUMENTIST roster (matches GET /api/instrumentists?active=true).
        /** @var User[] $candidates */
        $candidates = $this->em->createQuery(
            'SELECT u FROM App\Entity\User u
             WHERE u.active = true AND u.roles LIKE :role'
        )
            ->setParameter('role', '%ROLE_INSTRUMENTIST%')
            ->getResult();

        if (empty($candidates)) {
            return [];
        }

        // Q2 — site membership of every candidate when a site is given (D-196: no
        // employment-type exemption).
        $membershipUserIds = [];
        if ($site !== null) {
            $rows = $this->em->createQuery(
                'SELECT IDENTITY(sm.user) AS userId FROM App\Entity\SiteMembership sm
                 WHERE sm.user IN (:users) AND sm.site = :site'
            )
                ->setParameter('users', $candidates)
                ->setParameter('site', $site)
                ->getResult();
            foreach ($rows as $row) {
                $membershipUserIds[(int) $row['userId']] = true;
            }
        }

        $day = new \DateTimeImmutable($startAt->format('Y-m-d'));

        // Q3 — absences covering that day
        /** @var Absence[] $absences */
        $absences = $this->em->createQuery(
            'SELECT a FROM App\Entity\Absence a
             WHERE a.user IN (:users) AND a.dateStart <= :day AND a.dateEnd >= :day'
        )
            ->setParameter('users', $candidates)
            ->setParameter('day', $day)
            ->getResult();
        $absencesByUser = [];
        foreach ($absences as $absence) {
            $uid = $absence->getUser()?->getId();
            if ($uid !== null) {
                $absencesByUser[$uid][] = $absence;
            }
        }

        // Q4 — overlapping active missions (D-165: minus those the editor is re-proposing)
        $overriddenIds = array_values(array_unique(array_filter(
            array_map(static fn (ProposedSlot $p) => $p->missionId, $proposals),
            static fn (?int $id) => $id !== null,
        )));
        // D-196 — InstrumentistCommitmentReader, single source of the blocking engagements.
        $conflicts = $this->commitments->overlappingMissions($candidates, $startAt, $endAt, [$excludeMissionId ?? 0, ...$overriddenIds]);
        $commitmentsByUser = $this->commitments->otherCommitments(array_map(static fn (User $u) => (int) $u->getId(), $candidates), $startAt, $endAt);
        $conflictsByUser = [];
        foreach ($conflicts as $conflict) {
            $uid = $conflict->getInstrumentist()?->getId();
            if ($uid !== null) {
                $conflictsByUser[$uid][] = $conflict;
            }
        }

        // D-196 Révision 3 — the editor's own lines form a multi-room group only in a DRAFT.
        $proposalsMayGroup = $context !== null ? $context->getStatus() === MissionStatus::DRAFT : $draftLine;
        $proposedConflictsByUser = $this->proposedConflicts($proposals, $startAt, $endAt, $excludeMissionId, $proposalsMayGroup ? $slotSurgeon : null, $slotSite, $slotType);

        $incompatible = $surgeon !== null ? $this->incompatibleInstrumentistsOf($surgeon) : [];

        $results = [];
        foreach ($candidates as $candidate) {
            $uid     = $candidate->getId();
            $reasons = [];
            $matchedAbsence  = null;
            $matchedConflict = null;

            if ($site !== null && !isset($membershipUserIds[$uid])) {
                $reasons[] = EligibilityReason::NO_SITE_MEMBERSHIP;
            }

            if (isset($incompatible[$uid])) {
                $reasons[] = EligibilityReason::SURGEON_INCOMPATIBILITY;
            }

            foreach ($absencesByUser[$uid] ?? [] as $absence) {
                if ($absence->getDateStart() <= $day && $absence->getDateEnd() >= $day) {
                    $reasons[] = EligibilityReason::ABSENT;
                    $matchedAbsence = $absence;
                    break;
                }
            }

            foreach ($conflictsByUser[$uid] ?? [] as $conflict) {
                if ($conflict->getStartAt() < $endAt && $conflict->getEndAt() > $startAt
                    && !(PrestationGrouping::isMultiRoomSlot($conflict, $candidate, $slotSurgeon, $slotSite, $slotType, $startAt, $endAt)
                        && $this->rosterMultiRoomAllowed($conflict, $context, $candidate, $endAt, $draftLine))) {
                    $reasons[] = EligibilityReason::SCHEDULE_CONFLICT;
                    $matchedConflict = $conflict;
                    break;
                }
            }

            $proposedConflict = null;
            if ($matchedConflict === null && isset($proposedConflictsByUser[$uid])) {
                $reasons[] = EligibilityReason::SCHEDULE_CONFLICT;
                $proposedConflict = $proposedConflictsByUser[$uid];
            }
            foreach ($commitmentsByUser[$uid] ?? [] as $commitment) {
                $reasons[] = $commitment->reason;
            }

            $results[] = new EligibilityResult($candidate, array_values(array_unique($reasons, SORT_REGULAR)), $matchedAbsence, $matchedConflict, $proposedConflict, $site !== null ? isset($membershipUserIds[$uid]) : null, $endAt <= Clock::get()->now());
        }

        return $results;
    }

    /** D-196 Révision 3 — roster flavour of isLegitimateMultiRoom() (slot possibly not a mission yet). */
    private function rosterMultiRoomAllowed(Mission $existing, ?Mission $context, User $candidate, \DateTimeImmutable $endAt, bool $draftLine): bool
    {
        if ($context !== null) {
            return $this->multiRoom->allows($existing, $context, $candidate, $endAt);
        }

        return $this->multiRoom->allows($existing, null, $candidate, $endAt, $draftLine ? MissionStatus::DRAFT : null, $draftLine ? $existing->getPlanningVersion()?->getId() : null);
    }

    /**
     * D-165 — the first proposed line overlapping [$startAt, $endAt) per instrumentist,
     * resolved to a displayable detail (surgeon/site names: one query each, only if needed).
     *
     * @param ProposedSlot[] $proposals
     * @return array<int, ScheduleConflictDetail>
     */
    private function proposedConflicts(
        array $proposals,
        \DateTimeImmutable $startAt,
        \DateTimeImmutable $endAt,
        ?int $excludeMissionId,
        ?User $slotSurgeon = null,
        ?Hospital $slotSite = null,
        ?MissionType $slotType = null,
    ): array {
        /** @var array<int, ProposedSlot> $byUser */
        $byUser = [];
        foreach ($proposals as $p) {
            if ($p->cancelled || $p->instrumentistId === null || isset($byUser[$p->instrumentistId])
                || ($p->missionId !== null && $p->missionId === $excludeMissionId)) {
                continue;
            }
            // D-156 — a simultaneous BLOC room of the same surgeon on the same site (same day:
            // the proposals are the editor's lines of the slot's day) is one multi-room
            // prestation, never a conflict — same rule as PrestationGrouping::isMultiRoomSlot().
            if ($slotType === MissionType::BLOCK && $p->missionType === MissionType::BLOCK
                && $slotSurgeon !== null && $p->surgeonId === $slotSurgeon->getId()
                && $slotSite !== null && $p->siteId === $slotSite->getId()) {
                continue;
            }
            if ($p->startAt < $endAt && $startAt < $p->endAt) {
                $byUser[$p->instrumentistId] = $p;
            }
        }
        if ($byUser === []) {
            return [];
        }

        $names = function (string $sql, array $ids): array {
            $ids = array_values(array_unique(array_filter($ids)));
            if ($ids === []) {
                return [];
            }
            $rows = $this->em->getConnection()->fetchAllKeyValue($sql, [$ids], [ArrayParameterType::INTEGER]);

            return array_map(static fn ($n) => trim((string) $n), $rows);
        };
        $surgeons = $names("SELECT id, CONCAT(COALESCE(firstname, ''), ' ', COALESCE(lastname, '')) FROM user WHERE id IN (?)",
            array_map(static fn (ProposedSlot $p) => $p->surgeonId, $byUser));
        $sites = $names('SELECT id, name FROM hospital WHERE id IN (?)',
            array_map(static fn (ProposedSlot $p) => $p->siteId, $byUser));

        $missionStatuses = [];
        $missionIds = array_values(array_filter(array_map(static fn (ProposedSlot $p) => $p->missionId, $byUser)));
        if ($missionIds !== []) {
            $missionStatuses = $this->em->getConnection()->fetchAllKeyValue(
                'SELECT id, status FROM mission WHERE id IN (?)', [$missionIds], [ArrayParameterType::INTEGER],
            );
        }

        return array_map(static fn (ProposedSlot $p) => new ScheduleConflictDetail(
            $p->missionId,
            $p->missionId !== null ? ($missionStatuses[$p->missionId] ?? null) : null,
            $p->siteId !== null ? (($sites[$p->siteId] ?? '') ?: null) : null,
            $p->surgeonId !== null ? (($surgeons[$p->surgeonId] ?? '') ?: null) : null,
            $p->startAt,
            $p->endAt,
            ScheduleConflictDetail::SOURCE_PROPOSED,
        ), $byUser);
    }

    /**
     * D-102 (Lot 2) — single, canonical candidate serialization for every manager-facing
     * instrumentist picker (`GET /api/missions/{id}/eligible-instrumentists`,
     * `GET /api/planning/alerts/{id}/eligible-instrumentists`, the Preview Editor roster
     * endpoint). `eligible` is the raw, policy-agnostic fact (empty reasons); `selectable`
     * is contextualized under `$policy` (D-101's `EligibilityEnforcementPolicy` — the
     * SAME enum, never a frontend-side reimplementation of which reasons block where).
     * `reasons` always lists everything found, even when non-blocking under this policy,
     * so a UI can still show an informational badge.
     *
     * D-196 (picker UX, 2026-12-08) — `affiliated` (the membership fact, null when unknown or
     * no site) and `pickerGroup`, the group the picker shows the candidate in, decided here
     * and never recomputed by the frontend:
     *   - AVAILABLE — affiliated (or no site) and selectable under $policy;
     *   - AFFILIATED_UNAVAILABLE — affiliated (or no site) but not selectable (greyed, reasons);
     *   - NOT_AFFILIATED — not affiliated to the site: hidden by default, not selectable —
     *     except for the ADMINISTRATIVE CORRECTION of a slot already over (B01-1, 2026-12-09):
     *     the server accepts a non-affiliated person on a past mission really performed, so
     *     the picker may offer her, flagged as exceptional.
     * `allowedActions` (2026-12-09) — what the manager may do with this candidate here:
     * ['ASSIGN'], ['ASSIGN_ADMINISTRATIVE_CORRECTION'] (past slot, not affiliated) or []. The
     * frontend shows and enables strictly from it; a future slot never gets the correction.
     */
    public function serializeCandidate(EligibilityResult $result, EligibilityEnforcementPolicy $policy): array
    {
        $candidate = $result->candidate;
        $name      = trim(($candidate->getFirstname() ?? '') . ' ' . ($candidate->getLastname() ?? ''));

        $unavailability = null;
        if ($result->absence !== null) {
            $unavailability = [
                'type'      => 'ABSENCE',
                'dateStart' => $result->absence->getDateStart()->format('Y-m-d'),
                'dateEnd'   => $result->absence->getDateEnd()->format('Y-m-d'),
            ];
        }

        // D-165 — who the conflict is with (surgeon, times, status) and whether it is a saved
        // mission or a line still being proposed in the editor; missionId/siteName/startAt/
        // endAt keep their former meaning.
        $conflict = ($result->conflictDetail
            ?? ($result->conflictingMission !== null ? ScheduleConflictDetail::fromMission($result->conflictingMission) : null)
        )?->toArray();

        $selectable = $result->selectableUnder($policy);
        $allowedActions = [];
        if ($result->affiliated === false) {
            $pickerGroup = self::PICKER_GROUP_NOT_AFFILIATED;
            // Only the administrative correction of a slot already over (B01-1); never a future one.
            $selectable = $selectable && $result->slotOver === true;
            if ($selectable) {
                $allowedActions[] = self::CANDIDATE_ACTION_ADMINISTRATIVE_CORRECTION;
            }
        } else {
            $pickerGroup = $selectable ? self::PICKER_GROUP_AVAILABLE : self::PICKER_GROUP_AFFILIATED_UNAVAILABLE;
            if ($selectable) {
                $allowedActions[] = self::CANDIDATE_ACTION_ASSIGN;
            }
        }

        return [
            'id'             => $candidate->getId(),
            'name'           => $name !== '' ? $name : $candidate->getEmail(),
            'email'          => $candidate->getEmail(),
            'eligible'       => $result->eligible,
            'selectable'     => $selectable,
            'affiliated'     => $result->affiliated,
            'pickerGroup'    => $pickerGroup,
            'allowedActions' => $allowedActions,
            'reasons'        => array_map(static fn (EligibilityReason $r) => $r->value, $result->reasons),
            'unavailability' => $unavailability,
            'conflict'       => $conflict,
        ];
    }

    private function isEligibleForMission(
        User    $candidate,
        Mission $mission,
        array   $absencesByUser,
        array   $conflictsByUser,
        array   $commitmentsByUser = [],
    ): bool {
        $userId  = $candidate->getId();
        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();

        if ($startAt === null || $endAt === null) {
            return false;
        }

        $missionDay = new \DateTimeImmutable($startAt->format('Y-m-d'));

        foreach ($absencesByUser[$userId] ?? [] as $absence) {
            if ($absence->getDateStart() <= $missionDay && $absence->getDateEnd() >= $missionDay) {
                return false;
            }
        }

        foreach ($conflictsByUser[$userId] ?? [] as $conflict) {
            if ($conflict->getStartAt() < $endAt && $conflict->getEndAt() > $startAt
                && !$this->isLegitimateMultiRoom($conflict, $candidate, $mission, $startAt, $endAt)) {
                return false;
            }
        }

        foreach ($commitmentsByUser[$userId] ?? [] as $commitment) {
            if ($commitment->overlaps($startAt, $endAt)) {
                return false;
            }
        }

        return true;
    }
}
