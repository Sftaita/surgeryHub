<?php

namespace App\Enum;

enum PlanningAlertType: string
{
    case SURGEON_ABSENCE        = 'SURGEON_ABSENCE';
    case INSTRUMENTIST_ABSENCE  = 'INSTRUMENTIST_ABSENCE';
    case SURGEON_CONFLICT       = 'SURGEON_CONFLICT';
    case INSTRUMENTIST_CONFLICT = 'INSTRUMENTIST_CONFLICT';
    case REASSIGNMENT_REQUIRED  = 'REASSIGNMENT_REQUIRED';
    case OCCURRENCE_CANCELLED   = 'OCCURRENCE_CANCELLED';

    /**
     * Lot 6 (D-106) — a currently ASSIGNED mission whose instrumentist has since become
     * inactive. Deliberately alert-only, never auto-corrected: unlike ABSENT (a temporal
     * fact backed by the Absence entity, with a full create/delete/restore lifecycle),
     * "inactive" has no reactivation counterpart in this codebase — releasing the mission
     * automatically would have no symmetric restoration path if the account is reactivated
     * later. The manager decides (reassign or open as available).
     */
    case INSTRUMENTIST_INACTIVE = 'INSTRUMENTIST_INACTIVE';

    /**
     * D-152 — a future mission still ASSIGNED to an instrumentist who has since become
     * incompatible with its surgeon. Never auto-corrected (no silent unassignment), never
     * ignorable: it stays open until the conflict is really gone (reassignment, opening to the
     * pool, cancellation, or explicit lifting of the incompatibility).
     */
    case SURGEON_INCOMPATIBILITY = 'SURGEON_INCOMPATIBILITY';

    /**
     * D-196 (B01-2) — a future engagement (mission still to be worked) of an instrumentist
     * whose affiliation to the mission's site was removed. Never cancelled nor unassigned
     * automatically; any NEW assignment there is refused by the eligibility rule. The manager
     * decides (reassign, open to the pool, or affiliate her again).
     */
    case SITE_AFFILIATION_REMOVED = 'SITE_AFFILIATION_REMOVED';

    /**
     * BL-138 — a future engagement (mission still to be worked, a reserved room included) of a
     * SURGEON whose affiliation to the mission's site was removed. Same circuit as
     * SITE_AFFILIATION_REMOVED: never cancelled, the instrumentist never unassigned; any NEW
     * reservation there is refused. The manager reviews it (keeps it, cancels it, or affiliates the
     * surgeon again). No reassign / open-to-pool action: the surgeon is not the instrumentist.
     */
    case SURGEON_UNAFFILIATED = 'SURGEON_UNAFFILIATED';
}
