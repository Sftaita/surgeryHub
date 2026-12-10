<?php

namespace App\Service\Availability;

use App\Dto\EligibilityResult;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\MissionType;
use App\Exception\InstrumentistIneligibleException;
use App\Service\MissionEligibilityService;
use App\Service\Prestation\PrestationGrouping;
use App\Service\Prestation\MultiRoomExemption;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;

/**
 * D-196 — the ONE gate before an instrumentist becomes (or stays, on a changed slot) the
 * instrumentist of a mission: published or draft, manager or system.
 *
 * In the caller's transaction, after the business row lock:
 *   1. InstrumentistScheduleLock on the person (serialises every engagement of her);
 *   2. full eligibility re-read under that lock (MissionEligibilityService::
 *      evaluateForReassignment() with a locking read of her overlapping engagements, and the
 *      locking incompatibility read of D-152);
 *   3. the caller writes, then commits — same transaction.
 * A check followed by an independent write is never enough: without 1+2 in the writing
 * transaction, two overlapping missions could be given to her at the same instant.
 *
 * D-196 revision of D-091 (2026-12-08) — a schedule conflict on a FUTURE engagement blocks on
 * every path and under every policy. Two facts of a change — never a policy, never a manager
 * override — are tolerated by guardSlotChange(), signalled (PlanningAlert) and traced (audit):
 *   - ADMINISTRATIVE_CORRECTION: the slot of a mission already over (before and after the
 *     change) is corrected — past activity is recorded as it happened;
 *   - PRE_EXISTING_CONFLICT_NOT_AGGRAVATED: the engagement being changed already overlapped
 *     the same missions (a conflict kept from before D-196) and the change neither adds a
 *     mission to the overlap nor widens it, on the same site and type.
 * A NEW affectation (assign, claim, reassign, relay, generation, deployment, pre-assignment)
 * never gets a tolerance: a kept conflict is never aggravated by a new assignment.
 */
final class InstrumentistEngagementGuard
{
    public const TOLERANCE_ADMINISTRATIVE_CORRECTION = 'ADMINISTRATIVE_CORRECTION';
    public const TOLERANCE_NOT_AGGRAVATED = 'PRE_EXISTING_CONFLICT_NOT_AGGRAVATED';

    private readonly InstrumentistCommitmentReader $commitments;

    /**
     * Missions given an instrumentist by the batch being written (generation, draft editor)
     * and not flushed yet — the database read cannot see them. null outside a batch.
     *
     * @var array<int, Mission>|null
     */
    private ?array $batch = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MissionEligibilityService $eligibility,
        private readonly InstrumentistScheduleLock $lock,
        ?InstrumentistCommitmentReader $commitments = null,
        ?MultiRoomExemption $multiRoom = null,
    ) {
        $this->commitments = $commitments ?? new InstrumentistCommitmentReader($em);
        $this->multiRoom = $multiRoom ?? new MultiRoomExemption($em);
    }

    private readonly MultiRoomExemption $multiRoom;

    /**
     * Opens a batch register (generate(), PlanningDraftService::update()): the lines written by
     * the batch are checked against each other too, not only against the database.
     */
    public function beginBatch(): void
    {
        $this->batch = [];
    }

    public function endBatch(): void
    {
        $this->batch = null;
    }

    /**
     * The batch gives $mission an instrumentist (no-op outside a batch). Its instrumentist is
     * read live at each check: recorded right after the check, before the caller sets it.
     */
    public function recordBatchEngagement(Mission $mission): void
    {
        if ($this->batch !== null) {
            $this->batch[spl_object_id($mission)] = $mission;
        }
    }

    private function overlapsBatch(Mission $mission, User $candidate): bool
    {
        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();
        if ($this->batch === null || $startAt === null || $endAt === null) {
            return false;
        }
        foreach ($this->batch as $other) {
            if ($other === $mission
                || $other->getInstrumentist()?->getId() !== $candidate->getId()
                || !InstrumentistCommitmentReader::isBlockingStatus($other->getStatus())
                || $other->getStartAt() === null || $other->getEndAt() === null
                || !($other->getStartAt() < $endAt && $startAt < $other->getEndAt())) {
                continue;
            }
            // D-156 / D-196 Révision 3 — two lines of the same draft batch: a multi-room group
            // being identified (deploy asks for its confirmation).
            if (!(PrestationGrouping::isMultiRoomSlot($other, $candidate, $mission->getSurgeon(), $mission->getSite(), $mission->getType(), $startAt, $endAt)
                && $this->multiRoom->allows($other, $mission, $candidate, $endAt))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only the lock (no rule): for a path that records an engagement without refusing it —
     * an instrumentist-declared mission (B01-3) — but must still read her other engagements
     * against committed data. Also used to take a whole batch's locks up front, by ascending
     * id (generation, draft editor, deployment), so a batch never deadlocks with another.
     */
    public function lock(User|int ...$instrumentists): void
    {
        $this->lock->acquire(...$instrumentists);
    }

    /**
     * Locks $candidate and returns her eligibility for $mission's slot, read under the lock.
     * Must run inside the writing transaction.
     */
    public function evaluateLocked(Mission $mission, User $candidate, ?int $excludeMissionId = null): EligibilityResult
    {
        $this->lock->acquire($candidate);

        $result = $this->eligibility->evaluateForReassignment($mission, $candidate, $excludeMissionId, lockedRead: true);

        // D-152 — locking read of the incompatibility (serialises with a concurrent creation).
        if (!in_array(EligibilityReason::SURGEON_INCOMPATIBILITY, $result->reasons, true)
            && $mission->getSurgeon() !== null
            && $this->eligibility->isIncompatibleLocked($mission->getSurgeon(), $candidate)) {
            $result = new EligibilityResult($candidate, [...$result->reasons, EligibilityReason::SURGEON_INCOMPATIBILITY], $result->absence, $result->conflictingMission, $result->conflictDetail);
        }

        // D-196 — a line of the same batch, not flushed yet, is an engagement too.
        if (!in_array(EligibilityReason::SCHEDULE_CONFLICT, $result->reasons, true) && $this->overlapsBatch($mission, $candidate)) {
            $result = new EligibilityResult($candidate, [...$result->reasons, EligibilityReason::SCHEDULE_CONFLICT], $result->absence, $result->conflictingMission, $result->conflictDetail);
        }

        return $result;
    }

    /**
     * The slot of an EXISTING engagement changes (date, times, site, type) and its
     * instrumentist stays: guard() plus the two tolerances documented on the class. The
     * mission already carries its new slot; $from* is the slot it had.
     *
     * @return array{tolerance: ?string, conflictingMissionIds: list<int>} what was tolerated
     *         (signalled and traced by the caller), or tolerance null when nothing conflicts
     * @throws InstrumentistIneligibleException
     */
    public function guardSlotChange(
        Mission $mission,
        User $instrumentist,
        EligibilityEnforcementPolicy $policy,
        ?\DateTimeImmutable $fromStartAt,
        ?\DateTimeImmutable $fromEndAt,
        ?int $fromSiteId,
        ?MissionType $fromType,
    ): array {
        $none = ['tolerance' => null, 'conflictingMissionIds' => []];
        $blocking = self::blockingUnder($this->evaluateLocked($mission, $instrumentist), $policy);
        if (!in_array(EligibilityReason::SCHEDULE_CONFLICT, $blocking, true)) {
            if ($blocking !== []) {
                throw new InstrumentistIneligibleException($blocking);
            }

            return $none;
        }

        $tolerance = $this->slotChangeTolerance($mission, $instrumentist, $fromStartAt, $fromEndAt, $fromSiteId, $fromType, $conflicts);
        if ($tolerance === null) {
            throw new InstrumentistIneligibleException($blocking, $this->conflictDetail($mission, $instrumentist));
        }
        $rest = array_values(array_filter($blocking, static fn (EligibilityReason $r) => $r !== EligibilityReason::SCHEDULE_CONFLICT));
        if ($rest !== []) {
            throw new InstrumentistIneligibleException($rest);
        }

        return ['tolerance' => $tolerance, 'conflictingMissionIds' => $conflicts];
    }

    /**
     * @param list<int>|null $conflicts out: the overlapping missions (locked read)
     */
    private function slotChangeTolerance(
        Mission $mission,
        User $instrumentist,
        ?\DateTimeImmutable $fromStartAt,
        ?\DateTimeImmutable $fromEndAt,
        ?int $fromSiteId,
        ?MissionType $fromType,
        ?array &$conflicts,
    ): ?string {
        $conflicts = [];
        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();
        $id      = $instrumentist->getId();
        if ($startAt === null || $endAt === null || $id === null) {
            return null;
        }
        // Another kind of engagement (extension point) or a line of the running batch: never tolerated.
        if (($this->commitments->otherCommitments([$id], $startAt, $endAt, true)[$id] ?? []) !== [] || $this->overlapsBatch($mission, $instrumentist)) {
            return null;
        }

        $slots = [];
        foreach ($this->commitments->lockedOverlappingMissions($id, $startAt, $endAt, [$mission->getId() ?? 0]) as $slot) {
            if (!(PrestationGrouping::isMultiRoomLockedSlot($slot, $mission->getSurgeon(), $mission->getSite(), $mission->getType(), $startAt, $endAt)
                && $this->multiRoom->allows($slot, $mission, $instrumentist, $endAt))) {
                $slots[] = $slot;
                $conflicts[] = $slot->id;
            }
        }
        if ($slots === []) {
            return null;
        }

        $now = Clock::get()->now();
        if ($endAt <= $now && $fromEndAt !== null && $fromEndAt <= $now) {
            return self::TOLERANCE_ADMINISTRATIVE_CORRECTION;
        }

        if ($fromStartAt === null || $fromEndAt === null
            || $fromSiteId !== $mission->getSite()?->getId() || $fromType !== $mission->getType()) {
            return null;
        }
        foreach ($slots as $slot) {
            if ($slot->startAt === null || $slot->endAt === null) {
                return null;
            }
            $oldStart = max($fromStartAt, $slot->startAt);
            $oldEnd   = min($fromEndAt, $slot->endAt);
            $newStart = max($startAt, $slot->startAt);
            $newEnd   = min($endAt, $slot->endAt);
            // A mission the old slot did not overlap, or a wider overlap: aggravated.
            if ($oldStart >= $oldEnd || $newStart < $oldStart || $newEnd > $oldEnd) {
                return null;
            }
        }

        return self::TOLERANCE_NOT_AGGRAVATED;
    }

    /**
     * evaluateLocked() + refusal: throws InstrumentistIneligibleException with only the
     * reasons that block under $policy (D-101).
     */
    public function guard(Mission $mission, User $candidate, EligibilityEnforcementPolicy $policy, ?int $excludeMissionId = null): void
    {
        $blocking = self::blockingUnder($this->evaluateLocked($mission, $candidate, $excludeMissionId), $policy);
        if ($blocking !== []) {
            throw new InstrumentistIneligibleException(
                $blocking,
                in_array(EligibilityReason::SCHEDULE_CONFLICT, $blocking, true) ? $this->conflictDetail($mission, $candidate, $excludeMissionId) : null,
            );
        }
    }

    /**
     * D-196 Révision 3 — the engagement that makes the SCHEDULE_CONFLICT (first overlapping
     * mission not covered by a D-156 group, or a line of the running batch), for an exact
     * refusal message. Read under the lock already held.
     *
     * @return array<string, mixed>|null ScheduleConflictDetail::toArray()
     */
    private function conflictDetail(Mission $mission, User $candidate, ?int $excludeMissionId = null): ?array
    {
        $startAt = $mission->getStartAt();
        $endAt   = $mission->getEndAt();
        $id      = $candidate->getId();
        if ($startAt === null || $endAt === null || $id === null) {
            return null;
        }
        foreach ($this->commitments->lockedOverlappingMissions($id, $startAt, $endAt, [$excludeMissionId ?? $mission->getId() ?? 0]) as $slot) {
            if (PrestationGrouping::isMultiRoomLockedSlot($slot, $mission->getSurgeon(), $mission->getSite(), $mission->getType(), $startAt, $endAt)
                && $this->multiRoom->allows($slot, $mission, $candidate, $endAt)) {
                continue;
            }
            $other = $this->em->find(Mission::class, $slot->id);
            if ($other !== null) {
                return \App\Dto\ScheduleConflictDetail::fromMission($other)->toArray();
            }
        }
        foreach ($this->batch ?? [] as $other) {
            if ($other !== $mission && $other->getInstrumentist()?->getId() === $id
                && $other->getStartAt() !== null && $other->getEndAt() !== null
                && $other->getStartAt() < $endAt && $startAt < $other->getEndAt()) {
                return \App\Dto\ScheduleConflictDetail::fromMission($other)->toArray();
            }
        }

        return null;
    }

    /** @return EligibilityReason[] */
    public static function blockingUnder(EligibilityResult $result, EligibilityEnforcementPolicy $policy): array
    {
        return array_values(array_filter(
            $result->reasons,
            static fn (EligibilityReason $r) => in_array($r, $policy->blockingReasons(), true),
        ));
    }

    /**
     * Runs $write inside a transaction (joins the caller's one when there is one) — for the
     * draft writers that had none (generator, editor, manual creation).
     *
     * @template T
     * @param callable(): T $write
     * @return T
     */
    public function transactional(callable $write): mixed
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            return $write();
        }

        $connection->beginTransaction();
        try {
            $result = $write();
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }
    }
}
