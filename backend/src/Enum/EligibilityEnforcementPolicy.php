<?php

namespace App\Enum;

/**
 * D-101 — named eligibility enforcement policies. `MissionEligibilityService::
 * evaluateForReassignment()` always computes every applicable reason (single source of
 * truth, unchanged); the POLICY decides which of those reasons actually blocks the
 * mutation in a given caller's context. Deliberately a fixed, reviewed set of named
 * policies — never a free-form reasons array passed by each call site, which would let
 * every caller invent its own ad-hoc rule.
 */
enum EligibilityEnforcementPolicy: string
{
    /**
     * Direct manager actions: `assign()`, `reassign()`, `updateSchedule()`,
     * `createPostDeploy()` called outside Mode Modification, `assignInstrumentistDraft()`,
     * generation (`PlanningGeneratorServiceV2::generate()`). Every reason blocks — this is
     * what closes the real Sophie Collette incident.
     */
    case STRICT_ASSIGNMENT = 'STRICT_ASSIGNMENT';

    /**
     * `PlanningModificationService::apply()` (Mode Modification / planning vivant,
     * `POST /api/planning/versions/{id}/apply-modifications`).
     *
     * D-196 (revision of D-091/D-052, 2026-12-08) — a schedule conflict on a FUTURE engagement
     * now blocks here too: there is no longer any path that creates or moves a future
     * engagement of an instrumentist onto an occupied slot. The policy keeps its own name
     * (API compatibility of the `policy` query parameter, traceability of the callers) but
     * blocks exactly what STRICT_ASSIGNMENT blocks. The only tolerances left are not policies
     * but facts of the change itself, decided by InstrumentistEngagementGuard::guardSlotChange():
     * an administrative correction of a mission already over, and a pre-existing conflict that
     * a change of the same engagement does not aggravate — both signalled (PlanningAlert) and
     * traced (audit), never cancelled.
     */
    case PLANNING_MODIFICATION = 'PLANNING_MODIFICATION';

    /** @return EligibilityReason[] */
    public function blockingReasons(): array
    {
        return match ($this) {
            self::STRICT_ASSIGNMENT => [
                // D-196 (B01-5) — affiliation to the mission's site is required of everyone.
                EligibilityReason::NO_SITE_MEMBERSHIP,
                EligibilityReason::ABSENT,
                EligibilityReason::SCHEDULE_CONFLICT,
                EligibilityReason::INACTIVE,
                // D-151 — a surgeon's refusal of this person for this mission is never bypassed.
                EligibilityReason::REFUSED_FOR_MISSION,
                // D-152 — nor an active incompatibility with the surgeon (no silent exception).
                EligibilityReason::SURGEON_INCOMPATIBILITY,
            ],
            self::PLANNING_MODIFICATION => [
                // D-196 — never waived, not even in Mode Modification (amends D-102).
                EligibilityReason::NO_SITE_MEMBERSHIP,
                EligibilityReason::ABSENT,
                // D-196 revision of D-091 (2026-12-08) — a future schedule conflict blocks here too.
                EligibilityReason::SCHEDULE_CONFLICT,
                EligibilityReason::INACTIVE,
                EligibilityReason::REFUSED_FOR_MISSION,
                EligibilityReason::SURGEON_INCOMPATIBILITY,
            ],
        };
    }
}
