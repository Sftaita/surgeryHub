<?php

namespace App\Tests\Architecture;

use Doctrine\ORM\Mapping\Column;
use PHPUnit\Framework\TestCase;

/**
 * D-066 guardrail — no PHPStan/Psalm is configured in this project (checked: neither
 * appears in composer.json), so this is a plain PHPUnit reflection test instead of a
 * static-analysis rule. It enforces the convention from D-065/D-066: any
 * DateTimeImmutable entity column that could ever hold a client-submitted,
 * offset-bearing wall-clock moment (as opposed to a date-only value or a
 * system-generated `now()` timestamp) must use
 * `App\Doctrine\Type\BusinessDateTimeImmutableType` (`business_datetime_immutable`),
 * never the plain `datetime_immutable` — see that type's docblock for why.
 *
 * How it works: reflect every entity under src/Entity, find every property typed
 * DateTimeImmutable, and require each one to be EITHER on business_datetime_immutable
 * OR explicitly listed in SAFE_ALLOWLIST below with a one-line reason. `createdAt`/
 * `updatedAt` (the TimestampableTrait convention — always `new \DateTimeImmutable()`,
 * never client input) are exempted by name, not by allowlist entry, since they follow
 * a project-wide, structurally-guaranteed-safe pattern rather than a per-column decision.
 *
 * The point: adding a NEW DateTimeImmutable column to ANY entity, without a conscious
 * decision recorded either as the correct Doctrine type or as an allowlist entry with a
 * reason, fails this test immediately instead of silently repeating the D-065 bug class.
 */
final class BusinessDateTimeColumnConventionTest extends TestCase
{
    private const BUSINESS_TYPE = 'business_datetime_immutable';

    /**
     * "ClassName::property" => reason it is safe to stay on the plain datetime_immutable
     * type. Every entry here was verified in the D-065 audit (2026-07-15) to never
     * receive a client-submitted offset-bearing value — only a date-only value (no
     * time-of-day, so no offset to mislabel) or a server-generated `new
     * \DateTimeImmutable()` "now" stamp (always genuinely UTC, no mislabeling possible).
     *
     * Re-verify the reason still holds before adding an entry — do not add an entry
     * just to silence a failing test.
     */
    private const SAFE_ALLOWLIST = [
        'App\Entity\FirmBillingLineEvent::occurredAt' => 'server-generated (new \DateTimeImmutable() at the moment of the fact, D-134), never client-submitted',
        'App\Entity\ReleasedOperatingRoomSlot::claimedAt' => 'server-generated (new \DateTimeImmutable() at take-over, D-124), never client-submitted',
        'App\Entity\MedVueAccountLink::linkedAt' => 'server-generated (new \DateTimeImmutable() when the link is stored, D-140), never client- or MedVue-submitted',
        'App\Entity\MedVueAccountLink::revokedAt' => 'server-generated (new \DateTimeImmutable() at revocation, D-140), never client-submitted',
        'App\Entity\MissionCommunication::communicatedAt' => 'server-generated (new \DateTimeImmutable() when a delivery is proven, D-130), never client-submitted',
        'App\Entity\MissionCommunication::withdrawnAt' => 'server-generated (new \DateTimeImmutable() at withdrawal, D-130), never client-submitted',
        'App\Entity\GeneratedDocument::createdAt' => 'server-generated (new \DateTimeImmutable() in the constructor, H5a), never client-submitted',
        'App\Entity\NotificationDispatch::createdAt' => 'server-generated (new \DateTimeImmutable() in the constructor, D-128), never client-submitted',
        'App\Entity\ActivityEvent::occurredAt' => 'server-generated absolute instant, stored as UTC DATETIME(6) by its own utc_datetime_micro_immutable type (D-126) — deliberately not a business wall clock',
        // Always date-only (Y-m-d), no time-of-day component is ever read or written —
        // an offset has nothing to attach to.
        'App\Entity\Absence::dateStart' => 'date-only (Y-m-d), never formatted with a time/offset component',
        'App\Entity\Absence::dateEnd' => 'date-only (Y-m-d), never formatted with a time/offset component',
        'App\Entity\WorkedPresence::serviceDate' => 'date-only (Y-m-d local service date of the prestation, D-156), never formatted with a time/offset component',
        'App\Entity\Mission::scheduleOccurrenceDate' => 'date-only (Y-m-d date of the recurring post occurrence, D-156), never formatted with a time/offset component',
        'App\Entity\PlanningMultiRoomConfirmation::serviceDate' => 'date-only (Y-m-d local date of the confirmed group, D-156), never formatted with a time/offset component',
        'App\Entity\PlanningMultiRoomConfirmation::confirmedAt' => 'server-generated (new \DateTimeImmutable() in the constructor, D-156), never client-submitted',
        'App\Entity\FirmInvoice::periodStart' => 'date-only (Y-m-d)',
        'App\Entity\FirmInvoice::periodEnd' => 'date-only (Y-m-d)',
        'App\Entity\PlanningDeployment::periodFrom' => 'date-only (Y-m-d)',
        'App\Entity\PlanningDeployment::periodTo' => 'date-only (Y-m-d)',
        'App\Entity\PlanningOccurrenceException::occurrenceDate' => 'date-only (Y-m-d)',
        'App\Entity\ReleasedOperatingRoomSlot::occurrenceDate' => 'date-only (Y-m-d) — Lot D, jamais un instant client à décalage horaire',
        'App\Entity\ReleasedOperatingRoomSlot::startTime' => 'time-of-day only (H:i), snapshoté depuis ShiftPeriodConfig à la création — Lot D',
        'App\Entity\ReleasedOperatingRoomSlot::endTime' => 'time-of-day only (H:i), snapshoté depuis ShiftPeriodConfig à la création — Lot D',
        'App\Entity\PlanningOccurrenceException::overrideDate' => 'date-only (Y-m-d)',
        'App\Entity\PlanningOccurrenceException::overrideStartTime' => 'time-of-day only (H:i), no date/offset component',
        'App\Entity\PlanningOccurrenceException::overrideEndTime' => 'time-of-day only (H:i), no date/offset component',
        'App\Entity\PlanningVersion::periodStart' => 'date-only (Y-m-d)',
        'App\Entity\PlanningVersion::periodEnd' => 'date-only (Y-m-d)',
        'App\Entity\PricingRule::validFrom' => 'date-only (Y-m-d) — Lot 1, jamais un instant client à décalage horaire',
        'App\Entity\PricingRule::validTo' => 'date-only (Y-m-d) — Lot 1, jamais un instant client à décalage horaire',
        'App\Entity\InstrumentistRate::validFrom' => 'date-only (Y-m-d) — Lot 2 (D-072), même convention que PricingRule',
        'App\Entity\InstrumentistRate::validTo' => 'date-only (Y-m-d) — Lot 2 (D-072), même convention que PricingRule',
        'App\Entity\RecurrenceRule::anchorDate' => 'date-only (Y-m-d)',
        'App\Entity\ShiftPeriodConfig::startTime' => 'time-of-day only (H:i)',
        'App\Entity\ShiftPeriodConfig::endTime' => 'time-of-day only (H:i)',
        'App\Entity\SurgeonSchedulePost::startDate' => 'date-only (Y-m-d)',
        'App\Entity\SurgeonSchedulePost::endDate' => 'date-only (Y-m-d)',
        // D-194 — free recurring posts.
        'App\Entity\FreeSchedulePost::startDate' => 'date-only (Y-m-d), parsed with !Y-m-d (D-194)',
        'App\Entity\FreeSchedulePost::endDate' => 'date-only (Y-m-d), parsed with !Y-m-d (D-194)',
        'App\Entity\FreeSchedulePost::startTime' => 'time-of-day only (H:i), validated HH:MM, never an offset-bearing instant (D-194)',
        'App\Entity\FreeSchedulePost::endTime' => 'time-of-day only (H:i), validated HH:MM, never an offset-bearing instant (D-194)',
        'App\Entity\FreeSchedulePost::createdAt' => 'set from new \DateTimeImmutable() in the constructor (D-194), never client input',
        'App\Entity\FreeSchedulePost::updatedAt' => 'server-generated (constructor, then Clock::now() on each change, D-194), never client input',
        'App\Entity\FreePostPreassignment::offeredAt' => 'server-generated (Clock::now(), D-194), never client input',
        'App\Entity\FreePostPreassignment::respondBy' => 'server-computed deadline (offeredAt + 7 days, capped by releaseOn, D-194), never client input',
        'App\Entity\FreePostPreassignment::releaseOn' => 'date-only, computed from the occurrence date (D-194)',
        'App\Entity\FreePostPreassignment::respondedAt' => 'server-generated (Clock::now(), D-194), never client input',
        'App\Entity\FreePostPreassignment::endedAt' => 'server-generated (Clock::now(), D-194), never client input',
        'App\Entity\ReleasedOperatingRoomSlot::withdrawnAt' => 'server-generated (Clock::now() when a free-post date is withdrawn, D-194), never client input',
        'App\Entity\WeeklyTemplate::startTime' => 'time-of-day only (H:i)',
        'App\Entity\WeeklyTemplate::endTime' => 'time-of-day only (H:i)',

        // Always `new \DateTimeImmutable()` (a genuine server "now") or a relative
        // modifier of it (e.g. "+48 hours") — never parsed from client-submitted input,
        // so the container's UTC label is truthful, not mislabeled.
        'App\Entity\Mission::submittedAt' => 'set from new \DateTimeImmutable() at submit time, never client input',
        'App\Entity\Mission::encodingLockedAt' => 'set from new \DateTimeImmutable(), never client input',
        'App\Entity\Mission::invoiceGeneratedAt' => 'set from new \DateTimeImmutable(), never client input',
        'App\Entity\Mission::declaredAt' => 'set from new \DateTimeImmutable() at declare time, never client input',
        'App\Entity\Mission::encodingStartedAt' => 'set from new \DateTimeImmutable() at encoding/start time (Lot 7, D-070), never client input',
        'App\Entity\Mission::executedWithoutInstrumentistAt' => 'D-155 — set from Clock::get()->now() by MissionPostDeployService::declareExecutedWithoutInstrumentist(), never client input',
        'App\Entity\Mission::encodingValidatedWithoutHoursAt' => 'D-171 — set from Clock::get()->now() by MissionEncodingWorkflowService::completeAndValidate(), never client input',
        'App\Entity\ReleasedOperatingRoomSlot::createdAt' => 'set from new \DateTimeImmutable() in the constructor (Lot D), never client input — not TimestampableTrait since no updatedAt is needed on an immutable, never-updated row',
        'App\Entity\FirmInvoice::generatedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\FirmInvoice::sentAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\FirmInvoice::paidAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\InstrumentistStatement::sentAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\InstrumentistStatement::paidAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\InstrumentistStatementLine::missionDateSnapshot' => 'date-only digits copied from Mission.startAt, never reformatted with an offset',
        'App\Entity\MissionClaim::claimedAt' => 'set from new \DateTimeImmutable() in the constructor',
        'App\Entity\MissionAssignment::assignedAt' => 'D-150 — instant of the affectation, set from new \DateTimeImmutable() by MissionAssignmentService (or the deploy INSERT…SELECT)',
        'App\Entity\MissionAssignment::endedAt' => 'D-150 — instant the affectation ended, set from new \DateTimeImmutable() by MissionAssignmentService',
        'App\Entity\MissionAssignment::reviewRequestedAt' => 'D-151 — instant the surgeon asked for a manager intervention, set from new \DateTimeImmutable()',
        'App\Entity\SurgeonInstrumentistIncompatibility::createdAt' => 'D-152 — instant of creation, from the Symfony clock',
        'App\Entity\SurgeonInstrumentistIncompatibility::liftedAt' => 'D-152 — instant it was lifted, from the Symfony clock',
        'App\Entity\MissionPublication::publishedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\MissionPublication::expiresAt' => 'D-177 — publishedAt + 48 h, server clock only',
        'App\Entity\MissionPublication::closedAt' => 'D-177 — server clock at the end of a priority/request',
        'App\Entity\MissionPublication::declinedAt' => 'set from new \DateTimeImmutable() at decline time (D-125), never client-submitted',
        'App\Entity\NotificationEvent::sentAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\NotificationEvent::failedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\NotificationEvent::seenAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\PlanningAlert::detectedAt' => 'set from new \DateTimeImmutable() in the constructor',
        'App\Entity\PlanningAlert::resolvedAt' => 'set from new \DateTimeImmutable() in resolve()',
        'App\Entity\PlanningDeployment::deployedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\PlanningDeployment::startedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\PlanningDeployment::completedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\PlanningOccurrenceException::createdAt' => 'not covered by TimestampableTrait on this entity; set from new \DateTimeImmutable()',
        'App\Entity\PlanningVersion::generatedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\PlanningVersion::deployedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\PlanningVersion::archivedAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\SiteGroup::createdAt' => 'not covered by TimestampableTrait on this entity; set from new \DateTimeImmutable()',
        'App\Entity\SurgeonSchedulePost::createdAt' => 'not covered by TimestampableTrait on this entity; set from new \DateTimeImmutable()',
        'App\Entity\User::invitationExpiresAt' => "set from new \\DateTimeImmutable('+N hours'), relative to server now, never client input",
        'App\Entity\User::invitationLastSentAt' => 'set from new \DateTimeImmutable()',
        'App\Entity\User::instrumentistOnboardingCompletedAt' => 'set from new \DateTimeImmutable() in MeController::completeOnboarding(), never client input',
        'App\Entity\User::offersLastSeenAt' => 'set from new \DateTimeImmutable() in MeController::markOffersSeen(), never client input',
        'App\Entity\UserAuditEvent::createdAt' => 'set from new \DateTimeImmutable() in the constructor',
        'App\Entity\Absence::createdAt' => 'not covered by TimestampableTrait on this entity; set from new \DateTimeImmutable()',

        // Task 11 — InterventionTypeMergeService (référentiel canonique, fusion explicite manager).
        'App\Entity\InterventionType::mergedAt' => 'set from new \DateTimeImmutable() in InterventionTypeMergeService::merge(), never client input',

        // Exécution & Valorisation, Lot 3 (D-073) — FinancialCalculation/Line.
        'App\Entity\FinancialCalculation::effectiveAt' => 'date-only (date_immutable, Y-m-d) — FinancialCalculationService::resolveEffectiveAt(), jamais un instant client à décalage horaire',
        'App\Entity\FinancialCalculation::calculatedAt' => 'set from new \DateTimeImmutable() in FinancialCalculationService, never client input',
        'App\Entity\FinancialCalculation::approvedAt' => 'set from new \DateTimeImmutable() in FinancialCalculationService::approve(), never client input',
        'App\Entity\FinancialCalculation::lockedAt' => 'set from new \DateTimeImmutable() in FinancialCalculationService::lock(), never client input',
        'App\Entity\FinancialCalculation::cancelledAt' => 'set from new \DateTimeImmutable() in FinancialCalculationService::cancel(), never client input',
        'App\Entity\FinancialCalculation::supersededAt' => 'set from new \DateTimeImmutable() in FinancialCalculationService::recalculate(), never client input',
        'App\Entity\FinancialCalculation::encodingReopenedAt' => 'D-153 — set from new \DateTimeImmutable() in MissionEncodingWorkflowService::reopen(), never client input',
        'App\Entity\FinancialCalculationLine::effectiveAt' => 'date-only (date_immutable, Y-m-d) — copied from the owning FinancialCalculation.effectiveAt, never a client instant',
        'App\Entity\FinancialCalculationLine::createdAt' => 'set from new \DateTimeImmutable() in the constructor, never client input',

        // Exécution & Valorisation, Lot 4 (D-074) — FirmInvoiceLine/InstrumentistStatementLine.
        'App\Entity\FirmInvoiceLine::createdAt' => 'set from new \DateTimeImmutable() in the constructor, never client input; nullable only for pre-Lot-4 legacy rows never backfilled',
        'App\Entity\InstrumentistStatementLine::createdAt' => 'set from new \DateTimeImmutable() in the constructor, never client input; nullable only for pre-Lot-4 legacy rows never backfilled',

        // Exécution & Valorisation, Lot 5 (D-075) — Payment.
        'App\Entity\Payment::paidAt' => 'date-only (date_immutable, Y-m-d) — may be client-submitted (a manager enters a past payment date) but never carries a time-of-day/offset component, so there is nothing to mislabel',
        'App\Entity\Payment::recordedAt' => 'set from new \DateTimeImmutable() in DocumentPaymentService::recordPayment(), never client input',
        'App\Entity\Payment::createdAt' => 'set from new \DateTimeImmutable() in the constructor, never client input',

        // Rappel d'encodage D+1, D-083.
        'App\Entity\Mission::encodingReminderSentAt' => 'set from the cron command\'s own "now" (SendEncodingRemindersCommand::now(), Europe/Brussels-computed) inside EncodingReminderService::processMission(), never client input',

        // Escalade J-14 des Missions OPEN, D-110. Only ever set from new \DateTimeImmutable()
        // inside MissionPostDeployService::markUncoveredEscalationSent() (cron-triggered) or
        // reset to null by resetEscalationIfLeavingOpen() — never hydrated from client input.
        'App\Entity\Mission::uncoveredEscalationSentAt' => 'set from new \DateTimeImmutable() in MissionPostDeployService::markUncoveredEscalationSent(), never client input',

        // Historique des notifications sortantes, D-084 — every timestamp on both entities
        // is set from new \DateTimeImmutable() inside OutboundNotificationService, never
        // hydrated from a client-submitted value (the API is read-only, admin history only).
        'App\Entity\OutboundNotification::createdAt' => 'set from new \DateTimeImmutable() in OutboundNotification::initializeCreatedAt() (PrePersist), never client input',
        'App\Entity\OutboundNotification::queuedAt' => 'set from new \DateTimeImmutable() in OutboundNotificationService::recordEmailQueued(), never client input',
        'App\Entity\OutboundNotification::sentAt' => 'set from new \DateTimeImmutable() in OutboundNotificationService (recordPushSend()/recordEmailAttempt()), never client input',
        'App\Entity\OutboundNotification::failedAt' => 'set from new \DateTimeImmutable() in OutboundNotificationService (recordPushSend()/recordEmailAttempt()), never client input',
        'App\Entity\OutboundNotificationAttempt::startedAt' => 'set from new \DateTimeImmutable() in OutboundNotificationAttempt::initializeCreatedAt() (PrePersist) or explicitly by OutboundNotificationService, never client input',
        'App\Entity\OutboundNotificationAttempt::finishedAt' => 'set from new \DateTimeImmutable() in OutboundNotificationService, never client input',
        'App\Entity\OutboundNotificationAttempt::createdAt' => 'set from new \DateTimeImmutable() in OutboundNotificationAttempt::initializeCreatedAt() (PrePersist), never client input',

        // Lot 5 (D-099) — SurgeonMissionRequestService::accept()/reject().
        'App\Entity\RoomReservationCancellationRequest::createdAt' => 'Clock::now() passed to the constructor by FreePostReservationService (D-194, D-2), never client input',
        'App\Entity\RoomReservationCancellationRequest::decidedAt' => 'server-generated (Clock::now() when a manager decides, FreePostReservationService), never client input',
        'App\Entity\SurgeonMissionRequest::reviewedAt' => 'set from new \DateTimeImmutable() in SurgeonMissionRequestService::accept()/reject(), never client input',

        // Lot 6 (D-100) — EncodingAnomalyReportService::resolve().
        'App\Entity\EncodingAnomalyReport::resolvedAt' => 'set from new \DateTimeImmutable() in EncodingAnomalyReportService::resolve(), never client input',

        // Correctif workflow Demandes Catalogue, D-113 — MaterialItemRequestService::ignore()
        // et MissionInterventionDraftService::ignore() posent decidedAt uniquement via
        // new \DateTimeImmutable() au moment de la décision manager, jamais depuis une
        // entrée client.
        'App\Entity\MaterialItemRequest::decidedAt' => 'set from new \DateTimeImmutable() in MaterialItemRequestService::ignore(), never client input',
        'App\Entity\InterventionTypeRequest::decidedAt' => 'set from new \DateTimeImmutable() in MissionInterventionDraftService::ignore(), never client input',

        // Communication des absences chirurgiens, Lot A (D-114) — SurgeonAbsenceCommunication
        // (parent, immuable) et SurgeonAbsenceCommunicationDelivery (un envoi réel par
        // destinataire — statut/dates de livraison vivent ici, jamais sur le parent).
        'App\Entity\SurgeonAbsenceCommunication::absenceDateStartSnapshot' => 'date-only (date_immutable, Y-m-d) — copied from the owning Absence.dateStart, never a client instant',
        'App\Entity\SurgeonAbsenceCommunication::absenceDateEndSnapshot' => 'date-only (date_immutable, Y-m-d) — copied from the owning Absence.dateEnd, never a client instant',
        'App\Entity\SurgeonAbsenceCommunicationDelivery::scheduledAt' => 'Lot B — set from new \DateTimeImmutable() in the scheduling service, never client input',
        'App\Entity\SurgeonAbsenceCommunicationDelivery::sentAt' => 'set from new \DateTimeImmutable() in AbsenceCommunicationJournalService::recordDeliverySuccess(), called only after SendTemplatedEmailMessageHandler confirms $mailer->send() did not throw — never client input',
        'App\Entity\SurgeonAbsenceCommunicationDelivery::cancelledAt' => 'Lot B — set from new \DateTimeImmutable() when a scheduled communication is cancelled, never client input',
        'App\Entity\SurgeonAbsenceCommunicationDelivery::dispatchClaimedAt' => 'set from new \DateTimeImmutable() in AbsenceCommunicationJournalService::claimScheduledBlockManagementDelivery(), never client input',

        // D-091 follow-up — MissionConflictWaiver. missionLow/HighStartAt/EndAt (the
        // actual snapshot of Mission.startAt/endAt) ARE on business_datetime_immutable —
        // only these two purely-administrative timestamps are plain, since both are always
        // new \DateTimeImmutable() server-generated ("now"), never client input.
        'App\Entity\MissionConflictWaiver::authorizedAt' => 'set from new \DateTimeImmutable() in MissionConflictWaiverService::authorize(), never client input',
        'App\Entity\MissionConflictWaiver::invalidatedAt' => 'set from new \DateTimeImmutable() in MissionConflictWaiver::invalidate(), never client input',
        // D-175 — fiabilisation Web Push : horodatages techniques, tous produits par le serveur.
        'App\Entity\PushDelivery::acceptedAt' => 'server-generated (new \DateTimeImmutable() when the push provider accepts the send, PushDeliveryTracker), never client input',
        'App\Entity\PushDelivery::receivedAt' => 'server time of the receipt, or a client epoch (no offset) clamped server-side between acceptedAt and now (PushReceiptService)',
        'App\Entity\PushDelivery::displayRequestedAt' => 'same as receivedAt: server time or clamped client epoch (PushReceiptService)',
        'App\Entity\PushDelivery::displayFailedAt' => 'same as receivedAt: server time or clamped client epoch (PushReceiptService)',
        'App\Entity\PushDelivery::openedAt' => 'same as receivedAt: server time or clamped client epoch (PushReceiptService)',
        'App\Entity\PushEndpointInvalidation::invalidatedAt' => 'server-generated (new \DateTimeImmutable() at 404/410 or renewal, PushDeliveryTracker), never client input',
        'App\Entity\PushEndpointInvalidation::renewalRequestedAt' => 'server-generated (new \DateTimeImmutable() in PushSubscriptionSyncService), never client input',
        'App\Entity\PushSubscription::lastSyncedAt' => 'server-generated (new \DateTimeImmutable() in PushSubscriptionSyncService), never client input',
        'App\Entity\PushSubscription::receiptsCapableAt' => 'server-generated (new \DateTimeImmutable() in PushSubscriptionSyncService), never client input',
        'App\Entity\PushSubscription::lastAcceptedAt' => 'server-generated (PushDeliveryTracker::recordAccepted), never client input',
        'App\Entity\PushSubscription::lastReceiptAt' => 'derived server-side from push_delivery.received_at (PushDeliveryTracker::refreshReliability)',
        'App\Entity\PushSubscription::firstUnacknowledgedAt' => 'derived server-side from push_delivery.accepted_at (PushDeliveryTracker::refreshReliability)',
        'App\Entity\PushSubscription::suspectedAt' => 'server-generated (PushDeliveryTracker::refreshReliability), never client input',
        'App\Entity\PushSubscription::renewalRequestedAt' => 'server-generated (new \DateTimeImmutable() in PushSubscriptionSyncService), never client input',
        // D-199 — compteurs de connexion : écrits et relus en UTC par AuthThrottleStore, jamais saisis.
        'App\Entity\AuthThrottle::lastAttemptAt' => 'server-generated in UTC (AuthThrottleStore), never client input',
        'App\Entity\AuthThrottle::blockedUntil' => 'server-generated in UTC (AuthThrottleStore), never client input',
    ];

    /** Exempt by name, not by allowlist entry — the project-wide TimestampableTrait convention. */
    private const TIMESTAMPABLE_TRAIT_PROPERTIES = ['createdAt', 'updatedAt'];

    public function test_every_datetime_immutable_entity_column_is_either_business_typed_or_explicitly_allowlisted(): void
    {
        $violations = [];
        $staleAllowlistEntries = self::SAFE_ALLOWLIST;

        foreach ($this->entityClasses() as $class) {
            $rc = new \ReflectionClass($class);
            $usesTimestampableTrait = in_array('App\Entity\Traits\TimestampableTrait', $rc->getTraitNames(), true);

            foreach ($rc->getProperties() as $property) {
                $type = $property->getType();
                if ($type === null || $type->getName() !== \DateTimeImmutable::class) {
                    continue;
                }

                $columnAttrs = $property->getAttributes(Column::class);
                if ($columnAttrs === []) {
                    continue; // not a mapped column (e.g. a plain in-memory property)
                }

                $name = $property->getName();

                if ($usesTimestampableTrait && in_array($name, self::TIMESTAMPABLE_TRAIT_PROPERTIES, true)) {
                    continue;
                }

                $args = $columnAttrs[0]->getArguments();
                $columnType = $args['type'] ?? 'datetime_immutable'; // Doctrine's own default when omitted

                if ($columnType === self::BUSINESS_TYPE) {
                    continue;
                }

                $key = $class . '::' . $name;
                unset($staleAllowlistEntries[$key]);

                if (array_key_exists($key, self::SAFE_ALLOWLIST)) {
                    continue;
                }

                $violations[] = $key;
            }
        }

        self::assertSame(
            [],
            $violations,
            "New DateTimeImmutable column(s) found that are neither on business_datetime_immutable " .
            "nor in this test's SAFE_ALLOWLIST: " . implode(', ', $violations) . ". " .
            "Make a conscious decision: if this column can ever receive a client-submitted, " .
            "offset-bearing wall-clock value, use App\\Doctrine\\Type\\BusinessDateTimeImmutableType " .
            "(see D-066). If it is always date-only or always server-generated (new " .
            "\\DateTimeImmutable()), add it to SAFE_ALLOWLIST above with a one-line reason.",
        );

        self::assertSame(
            [],
            array_keys($staleAllowlistEntries),
            'Stale SAFE_ALLOWLIST entries (property no longer exists, or its exact type/name changed) — ' .
            'remove or update: ' . implode(', ', array_keys($staleAllowlistEntries)),
        );
    }

    public function test_mission_start_and_end_at_use_the_business_type(): void
    {
        // Concrete regression lock for the one column this whole fix was about — a
        // narrower, more specific companion to the general scan above.
        $rc = new \ReflectionClass(\App\Entity\Mission::class);

        foreach (['startAt', 'endAt'] as $name) {
            $property = $rc->getProperty($name);
            $args = $property->getAttributes(Column::class)[0]->getArguments();

            self::assertSame(
                self::BUSINESS_TYPE,
                $args['type'] ?? null,
                "Mission::{$name} must stay on business_datetime_immutable (D-066).",
            );
        }
    }

    /** @return list<class-string> */
    private function entityClasses(): array
    {
        $dir = __DIR__ . '/../../src/Entity';
        $files = glob($dir . '/*.php');
        self::assertNotEmpty($files, 'No entity files found — check the path.');

        $classes = [];
        foreach ($files as $file) {
            $basename = basename($file, '.php');
            $fqcn = 'App\\Entity\\' . $basename;
            if (class_exists($fqcn)) {
                $classes[] = $fqcn;
            }
        }

        return $classes;
    }
}
