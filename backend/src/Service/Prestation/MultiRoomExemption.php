<?php

namespace App\Service\Prestation;

use App\Entity\Mission;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Service\Availability\LockedMissionSlot;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;

/**
 * D-196 Révision 3 (2026-12-09) — when may one instrumentist hold two OVERLAPPING missions?
 *
 * Only as a D-156 multi-room prestation, and only inside the D-156 workflow. Meeting the
 * criteria (same instrumentist, same surgeon, same site, same day, BLOC —
 * PrestationGrouping) is necessary but NEVER sufficient on its own:
 *
 *  1. DRAFT GROUP — both missions are DRAFT missions of the SAME planning version: the group
 *     is being identified by the generation / the editor, and deploy() refuses the version as
 *     long as the manager has not confirmed it (MultiRoomConfirmationService, fingerprint).
 *  2. CONFIRMED GROUP — a manager's PlanningMultiRoomConfirmation (MANAGER_CONFIRMED or
 *     EXPLICIT_ASSIGNMENT) lists BOTH missions for THIS instrumentist: the prestation was
 *     explicitly identified and confirmed; it stays one after publication.
 *  3. HISTORICAL — both missions are already over: past prestations are kept as they are
 *     (never re-alerted, never blocking an administrative correction).
 *
 * Anything else is an ordinary schedule conflict: manager assignment, claim, reassignment,
 * direct assignment, schedule change, post-deploy addition… never pick up an implicit
 * exemption. A different surgeon, site or day, or another kind of engagement (absence,
 * accepted pre-assignment through InstrumentistCommitmentSource) is never covered: the
 * criteria fail first.
 *
 * Billing / presence grouping (PrestationGrouping, WorkedPresenceService, statistics) is a
 * different question and is untouched: it groups what was really worked.
 */
class MultiRoomExemption
{
    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * May $candidate keep / take $target although it overlaps $existing? The D-156 criteria
     * must already have been checked by the caller (PrestationGrouping::isMultiRoomSlot()).
     */
    public function allows(Mission|LockedMissionSlot $existing, ?Mission $target, User|int $candidate, \DateTimeImmutable $slotEnd, ?MissionStatus $targetStatus = null, ?int $targetVersionId = null): bool
    {
        $candidateId = $candidate instanceof User ? (int) $candidate->getId() : $candidate;
        [$existingId, $existingStatus, $existingVersion, $existingEnd] = $existing instanceof Mission
            ? [$existing->getId(), $existing->getStatus(), $existing->getPlanningVersion()?->getId(), $existing->getEndAt()]
            : [$existing->id, $existing->status, $existing->planningVersionId, $existing->endAt];
        $targetStatus ??= $target?->getStatus();
        $targetVersionId ??= $target?->getPlanningVersion()?->getId();

        // 3. Historical prestation: both already over.
        $now = Clock::get()->now();
        if ($existingEnd !== null && $existingEnd <= $now && $slotEnd <= $now) {
            return true;
        }

        // 1. A DRAFT group of one version, pending its confirmation (deploy gate). The version
        //    of a generation is not flushed yet: compared as an object then.
        $sameVersion = ($targetVersionId !== null && $existingVersion === $targetVersionId)
            || ($existing instanceof Mission && $target?->getPlanningVersion() !== null
                && $existing->getPlanningVersion() === $target->getPlanningVersion());
        if ($targetStatus === MissionStatus::DRAFT && $existingStatus === MissionStatus::DRAFT && $sameVersion) {
            return true;
        }

        // 2. A group the manager explicitly confirmed, for this very person.
        $targetId = $target?->getId();
        if ($targetId === null || $existingId === null) {
            return false;
        }

        return isset($this->confirmedPartners($targetId)[$candidateId][$existingId]);
    }

    /**
     * The missions confirmed together with $missionId, per instrumentist. One query, only
     * when an overlap actually meets the D-156 criteria (never cached: a confirmation may
     * appear between two writes, and a messenger worker lives longer than a request).
     *
     * @return array<int, array<int, true>>
     */
    public function confirmedPartners(int $missionId): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT instrumentist_id, mission_ids FROM planning_multi_room_confirmation WHERE JSON_CONTAINS(mission_ids, ?)',
            [json_encode($missionId)],
        );
        $partners = [];
        foreach ($rows as $row) {
            foreach (json_decode((string) $row['mission_ids'], true) ?: [] as $id) {
                if ((int) $id !== $missionId) {
                    $partners[(int) $row['instrumentist_id']][(int) $id] = true;
                }
            }
        }

        return $partners;
    }
}
