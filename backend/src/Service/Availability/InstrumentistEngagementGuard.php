<?php

namespace App\Service\Availability;

use App\Dto\EligibilityResult;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Exception\InstrumentistIneligibleException;
use App\Service\MissionEligibilityService;
use Doctrine\ORM\EntityManagerInterface;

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
 */
final class InstrumentistEngagementGuard
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MissionEligibilityService $eligibility,
        private readonly InstrumentistScheduleLock $lock,
    ) {}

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

        return $result;
    }

    /**
     * evaluateLocked() + refusal: throws InstrumentistIneligibleException with only the
     * reasons that block under $policy (D-101).
     */
    public function guard(Mission $mission, User $candidate, EligibilityEnforcementPolicy $policy, ?int $excludeMissionId = null): void
    {
        $blocking = self::blockingUnder($this->evaluateLocked($mission, $candidate, $excludeMissionId), $policy);
        if ($blocking !== []) {
            throw new InstrumentistIneligibleException($blocking);
        }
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
