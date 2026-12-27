<?php

namespace App\Enum;

/**
 * Classifies the type of post-deploy mutation carried by MissionLifecycleChangedMessage.
 * Never persisted to the database — used only as a typed discriminator in the message.
 *
 * Batch 15A: enum defined here.
 * Batch 15B: RELEASED, CANCELLED, CLAIMED dispatched by MissionPostDeployService.
 * Batch 15E: RELEASED and CLAIMED handled in MissionLifecycleChangedMessageHandler.
 */
enum MissionChangeType: string
{
    case RELEASED     = 'RELEASED';      // ASSIGNED → OPEN
    case CANCELLED    = 'CANCELLED';     // OPEN → CANCELLED
    case CLAIMED      = 'CLAIMED';       // OPEN → ASSIGNED (instrumentiste)
    case REASSIGNED   = 'REASSIGNED';    // ASSIGNED → ASSIGNED (different instrumentiste)
    case TIME_CHANGED = 'TIME_CHANGED';  // start/end time modification
    case ADDED        = 'ADDED';         // new Mission created post-deploy
    case REMOVED      = 'REMOVED';       // Mission deleted post-deploy (future)
    case UPDATED      = 'UPDATED';       // generic update (fallback)
    case STARTED      = 'STARTED';       // ASSIGNED → IN_PROGRESS (D-064, automated on startAt)

    // D-124 — new OPEN Mission created by a surgeon taking over a released operating room
    // (ReleasedRoomSlotTakeoverService). Handled: contextual offer to the initially planned
    // instrumentist (if eligible) + OPEN_MISSION_AVAILABLE pool fan-out to everyone else.
    case ROOM_TAKEN_OVER = 'ROOM_TAKEN_OVER';

    // Lot 7 (D-070) — encoding workflow. All currently hit the handler's documented
    // "unhandled changeType — forward-compatible skip" default branch: dispatched to
    // prepare the event, no notification wired yet (deliberate — see D-070).
    case ENCODING_STARTED   = 'ENCODING_STARTED';    // IN_PROGRESS/ASSIGNED → ENCODING_IN_PROGRESS
    case ENCODING_COMPLETED = 'ENCODING_COMPLETED';  // ... → SUBMITTED
    case ENCODING_VALIDATED = 'ENCODING_VALIDATED';  // SUBMITTED → VALIDATED
    case ENCODING_REJECTED  = 'ENCODING_REJECTED';   // SUBMITTED → ENCODING_IN_PROGRESS (comment required)
    case ENCODING_TAKEN_OVER = 'ENCODING_TAKEN_OVER'; // D-171 — reprise manager, avant complete + validate
    case ENCODING_REOPENED  = 'ENCODING_REOPENED';   // VALIDATED → ENCODING_IN_PROGRESS (comment optional)

    // D-125 — manager dispatch of a Mission (MissionDispatchService). POOL publication keeps
    // its pre-existing MissionPublishedMessage pipeline; these three are handled by
    // MissionLifecycleChangedMessageHandler.
    case OFFERED            = 'OFFERED';             // DRAFT|OPEN → OPEN + TARGETED request to one instrumentist
    case ASSIGNED_DIRECTLY  = 'ASSIGNED_DIRECTLY';   // DRAFT|OPEN → ASSIGNED, no acceptance required
    case OFFER_DECLINED     = 'OFFER_DECLINED';      // TARGETED request refused, stays OPEN

    // D-151 — the mission's surgeon asks the managers to intervene on the current affectation
    // (refusal window over, mission imminent, or affectation not refusable). No state change.
    case ASSIGNMENT_REVIEW_REQUESTED = 'ASSIGNMENT_REVIEW_REQUESTED';

    // D-177 — the exclusive priority of a room take-over ended (declined, expired, recipient
    // absent, lifted by a manager): the SAME mission is now open to the eligible pool. Handled:
    // pool solicitation (OpenMissionPoolNotifier), the decliner excluded.
    case PRIORITY_ENDED = 'PRIORITY_ENDED';
    // D-194 (Batch 03, D-2) — firm reservation of a free-post date: the surgeon asks a manager to
    // cancel it (managers told), then a manager decides (the surgeon told). The cancellation itself
    // travels as CANCELLED (the instrumentist told by the existing pipeline).
    case ROOM_CANCELLATION_REQUESTED = 'ROOM_CANCELLATION_REQUESTED';
    case ROOM_CANCELLATION_DECIDED = 'ROOM_CANCELLATION_DECIDED';
}
