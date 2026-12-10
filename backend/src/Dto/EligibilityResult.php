<?php

namespace App\Dto;

use App\Entity\Absence;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;

final readonly class EligibilityResult
{
    public bool $eligible;

    /**
     * D-102 (Lot 2) — $absence/$conflictingMission are optional, display-only detail:
     * the specific Absence/Mission row that produced ABSENT/SCHEDULE_CONFLICT, so a
     * candidate-list UI can render "Absente — 01/08 → 16/08" instead of just a bare
     * reason code. Populated only by evaluateAllCandidates()/evaluateRoster() (display
     * methods); always null from evaluate()/evaluateForReassignment() (mutation-time
     * gates, which only need the boolean/reason, never the entity). Never a second
     * eligibility computation — same reasons array either way.
     *
     * D-165 — $conflictDetail: set instead of $conflictingMission when the conflict comes
     * from a line proposed in the planning editor (not persisted, no Mission to point at).
     *
     * D-196 — $affiliated: whether the candidate is affiliated (SiteMembership) to the slot's
     * site — the FACT, independent of whether NO_SITE_MEMBERSHIP is reported (it is not for a
     * mission already over, B01-1). Set by the picker lists (evaluateAllCandidates(),
     * evaluateRoster() with a site); null when unknown or when the slot has no site.
     *
     * @param EligibilityReason[] $reasons
     */
    public function __construct(
        public User $candidate,
        public array $reasons,
        public ?Absence $absence = null,
        public ?Mission $conflictingMission = null,
        public ?ScheduleConflictDetail $conflictDetail = null,
        public ?bool $affiliated = null,
        // D-196 (2026-12-09) — the slot is already over (endAt passed): a correction of it is
        // administrative (B01-1). Set by the picker lists; null when unknown.
        public ?bool $slotOver = null,
    ) {
        $this->eligible = empty($reasons);
    }

    /**
     * D-102 — contextualized selectability: whether this candidate is selectable in the
     * given policy's context (since the D-196 revision of D-091 every policy blocks
     * SCHEDULE_CONFLICT; a reason that no policy blocks — none today — would leave the
     * candidate selectable although $eligible is false). Never recomputed frontend-side — the single
     * EligibilityEnforcementPolicy::blockingReasons() contract, reused verbatim.
     */
    public function selectableUnder(EligibilityEnforcementPolicy $policy): bool
    {
        foreach ($this->reasons as $reason) {
            if (in_array($reason, $policy->blockingReasons(), true)) {
                return false;
            }
        }
        return true;
    }
}
