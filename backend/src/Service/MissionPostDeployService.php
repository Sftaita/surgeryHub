<?php

namespace App\Service;

use App\Message\OpenMissionPoolMessage;
use App\Notification\MissionCommunicationService;
use App\Notification\MissionCommunicationSpec;
use App\Enum\MissionCommunicationSource;
use App\Enum\MissionCommunicationWithdrawal;
use App\Notification\OpenEpisode;
use App\Enum\OpenEpisodeCause;
use App\Dto\EligibilityResult;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\MissionClaim;
use App\Entity\PlanningVersion;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\IncompatibilityOrigin;
use App\Enum\MissionAssignmentEndReason;
use App\Enum\MissionAssignmentRefusalScope;
use App\Enum\MissionAssignmentSource;
use App\Enum\MissionChangeType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PublicationScope;
use App\Enum\SchedulePrecision;
use App\Exception\AssignmentRefusalException;
use App\Exception\InstrumentistIneligibleException;
use App\Exception\MissionClaimIneligibleException;
use App\Exception\MissionReassignmentException;
use App\Exception\MissionCancellationException;
use App\Message\MissionLifecycleChangedMessage;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\DBAL\LockMode;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\Availability\InstrumentistScheduleLock;
use App\Service\Prestation\MissionEncodingDataGuard;
use App\Service\Prestation\PrestationGroupResolver;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Clock\Clock;

/**
 * Application service for all post-deploy Mission mutations (R-04).
 *
 * Every controller or handler that needs to mutate a deployed Mission status
 * MUST go through this service — never persist directly in a controller (R-09).
 *
 * Invariants enforced here (not in controllers):
 *   - Status guard before mutation (409 if invalid transition)
 *   - AuditEvent created and flushed before dispatch (R-05)
 *   - MissionLifecycleChangedMessage dispatched after every flush (R-07)
 */
class MissionPostDeployService
{
    private const ALREADY_TAKEN = "Cette mission vient d'être prise par une autre personne.";

    /** D-151 — `origin` of a RELEASED lifecycle message caused by the surgeon's refusal. */
    public const ORIGIN_SURGEON_REFUSAL = 'SURGEON_REFUSAL';

    /** D-165 — statuses whose planned schedule a manager may still correct (updateSchedule()). */
    public const RESCHEDULABLE_STATUSES = [MissionStatus::OPEN, MissionStatus::ASSIGNED, MissionStatus::IN_PROGRESS];

    /** D-150 — sole writer of the instrumentist of a published mission and of its affectation history. */
    private readonly MissionAssignmentService $assignments;

    public function __construct(
        private readonly EntityManagerInterface    $em,
        private readonly MessageBusInterface       $bus,
        private readonly AuditService              $audit,
        private readonly MissionEligibilityService $eligibilityService,
        // H4 (D-130) — every mutation that takes a person off a Mission closes what had been
        // communicated to her about it (mission_communication). Optional only so plain unit
        // tests can build the service; always autowired.
        private readonly ?MissionCommunicationService $communications = null,
        ?MissionAssignmentService $assignments = null,
        // D-152 — durable refusal ("refuser et bloquer"); always autowired.
        private readonly ?SurgeonInstrumentistIncompatibilityService $incompatibilities = null,
        // D-177 — closes / reopens room take-over priorities (never an ordinary D-125 request).
        private readonly ?RoomTakeoverPriorityService $priorities = null,
        // D-182 — a manager's cancellation cancels the calculations a reopen left open.
        private readonly ?FinancialCalculationService $financialCalculations = null,
        private readonly ?PrestationGroupResolver $prestationGroups = null,
        // D-182 — the encoding correction a submitted / validated mission's cancellation performs first.
        private readonly ?MissionEncodingWorkflowService $encodingWorkflow = null,
        // D-196 — lock + eligibility re-read in the writing transaction; always autowired.
        ?InstrumentistEngagementGuard $engagementGuard = null,
        // D-196 revision of D-091 — signals a tolerated conflict (PlanningAlert); always autowired.
        private readonly ?PlanningConflictDetectionService $conflictDetection = null,
    ) {
        // Always autowired; a plain unit test that omits it still gets the real writer (built
        // on the same EntityManager), never a shortcut that would skip the history.
        $this->assignments = $assignments ?? new MissionAssignmentService($em);
        $this->engagementGuard = $engagementGuard
            ?? new InstrumentistEngagementGuard($em, $eligibilityService, new InstrumentistScheduleLock($em));
    }

    /** D-196 — the single gate of every affectation written by this service. */
    private readonly InstrumentistEngagementGuard $engagementGuard;

    /**
     * ASSIGNED → OPEN.
     * Releases the current instrumentist back to the pool.
     * Throws 409 if mission is not ASSIGNED.
     *
     * $notify=false skips the individual MissionLifecycleChangedMessage dispatch (status
     * guard, mutation, audit event and flush still happen) — used by batch callers (e.g.
     * Planning V2 Modification mode's apply-modifications, or AbsenceMissionReactionService
     * which dispatches its own consolidated recap message after the loop instead of one
     * MissionLifecycleChangedMessage per mission) that consolidate many mutations into one
     * targeted summary notification instead of one email per action.
     *
     * $reason — free-text audit context (e.g. "Absence instrumentiste enregistrée"). Purely
     * informational, stored in the AuditEvent payload; does not change the transition itself.
     *
     * $causedByAbsenceId — set only by AbsenceMissionReactionService (D-104, Lot 4): the
     * structured (not free-text) id of the Absence that triggered this release, so a later
     * reconciliation can verify "is the mission's most recent AuditEvent still exactly this
     * absence's own reaction?" before ever attempting an automatic restore. previousStatus is
     * always ASSIGNED here (enforced by the guard above) but is still stored explicitly for a
     * uniform payload shape with cancel().
     */
    public function release(Mission $mission, User $actor, bool $notify = true, ?string $reason = null, ?int $causedByAbsenceId = null): void
    {
        // D-150 — under the mission row lock, re-checked against the committed state.
        $payload = $this->assignments->inLockedChange($mission, function () use ($mission, $actor, $reason, $causedByAbsenceId): array {
            if ($mission->getStatus() !== MissionStatus::ASSIGNED) {
                throw new ConflictHttpException('Mission must be ASSIGNED to release');
            }
            // D-156 — never moves already-encoded data to the pool.
            MissionEncodingDataGuard::assertNone($mission, 'remettre au pool');

            $previousStatusEnum = $mission->getStatus();
            $previousStatus     = $previousStatusEnum->value;

            $fromInstrumentist     = $mission->getInstrumentist();
            $fromInstrumentistId   = $fromInstrumentist?->getId();
            $fromInstrumentistName = $fromInstrumentist !== null
                ? $this->displayName($fromInstrumentist)
                : null;

            $mission->setStatus(MissionStatus::OPEN);
            $this->assignments->unassign($mission, MissionAssignmentEndReason::RELEASED, $actor);
            $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);
            $this->priorities?->reopenToPool($mission, $actor); // D-177 — room take-over missions only
            $this->withdrawCommunication($mission, $fromInstrumentist, MissionCommunicationWithdrawal::RELEASED, MissionCommunicationSpec::ROLE_INSTRUMENTIST);

            $payload = [
                'fromInstrumentistId'   => $fromInstrumentistId,
                'fromInstrumentistName' => $fromInstrumentistName,
                'previousStatus'        => $previousStatus,
                'causedByAbsenceId'     => $causedByAbsenceId,
                'reason'                => $reason,
                'actorId'               => $actor->getId(),
                'actorName'             => $this->displayName($actor),
            ];

            $this->audit->record($mission, $actor, AuditEventType::MISSION_RELEASED_TO_POOL, $payload);

            $this->em->flush();  // R-05: flush before dispatch

            return $payload;
        });

        if (!$notify) {
            return;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::RELEASED,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * D-151 — ASSIGNED → OPEN: the mission's surgeon refuses the instrumentist who accepted
     * it, within the refusal window (MissionAssignmentRefusalPolicy). Only the affectation is
     * undone — never the mission: it goes back to the pool exactly like a release, and the
     * refused instrumentist can never take it back (EligibilityReason::REFUSED_FOR_MISSION,
     * read from this affectation's end reason on every eligibility path).
     *
     * $assignmentId is the affectation the surgeon saw: refusing it after the mission was
     * given to someone else is ASSIGNMENT_SUPERSEDED, never a refusal of the new person. Under
     * the mission row lock (inLockedChange()), so a double click, a concurrent manager change
     * or a second refusal gets a 409 instead of a second unassignment.
     *
     * The lifecycle message is RELEASED with origin SURGEON_REFUSAL: the instrumentist only
     * ever receives the neutral "affectation not maintained" wording; the managers are told
     * the real origin (ASSIGNMENT_REFUSED_BY_SURGEON); the surgeon gets nothing (he acted).
     */
    public function refuseAssignment(Mission $mission, User $surgeon, int $assignmentId, MissionAssignmentRefusalScope $scope): void
    {
        if ($scope === MissionAssignmentRefusalScope::DURABLE && $this->incompatibilities === null) {
            throw new \LogicException('A durable refusal needs SurgeonInstrumentistIncompatibilityService.');
        }

        $raisedConflicts = [];
        $payload = $this->assignments->inLockedChange($mission, function () use ($mission, $surgeon, $assignmentId, $scope, &$raisedConflicts): array {
            $current = $this->assignments->findCurrent($mission);
            if ($current === null) {
                throw new AssignmentRefusalException(AssignmentRefusalException::ASSIGNMENT_ALREADY_ENDED);
            }
            if ($current->getId() !== $assignmentId) {
                throw new AssignmentRefusalException(AssignmentRefusalException::ASSIGNMENT_SUPERSEDED);
            }

            $blocked = MissionAssignmentRefusalPolicy::blockedReason($mission, $current, Clock::get()->now());
            if ($blocked !== null) {
                throw new AssignmentRefusalException($blocked);
            }

            $previousStatusEnum    = $mission->getStatus();
            $fromInstrumentist     = $mission->getInstrumentist();
            $fromInstrumentistName = $fromInstrumentist !== null ? $this->displayName($fromInstrumentist) : null;

            $mission->setStatus(MissionStatus::OPEN);
            $this->assignments->unassign($mission, MissionAssignmentEndReason::REFUSED_BY_SURGEON, $surgeon);
            $this->priorities?->reopenToPool($mission, $surgeon); // D-177 — room take-over missions only
            $current->recordRefusalScope($scope);
            $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);
            $this->withdrawCommunication($mission, $fromInstrumentist, MissionCommunicationWithdrawal::RELEASED, MissionCommunicationSpec::ROLE_INSTRUMENTIST);

            // D-152 — « Refuser et bloquer pour mes futures missions »: same refusal, plus an
            // active incompatibility (unless one already exists), in the same transaction. Its
            // other future missions with her become conflicts for the managers.
            $incompatibilityId = null;
            if ($scope === MissionAssignmentRefusalScope::DURABLE && $fromInstrumentist !== null) {
                $existing = $this->incompatibilities->findActive($surgeon, $fromInstrumentist);
                if ($existing !== null) {
                    $incompatibilityId = $existing->getId();
                } else {
                    [$incompatibility, $raisedConflicts] = $this->incompatibilities->createInTransaction(
                        $surgeon, $fromInstrumentist, IncompatibilityOrigin::SURGEON_REFUSAL, $surgeon, $current,
                    );
                    $incompatibilityId = $incompatibility->getId();
                }
            }

            $payload = [
                'origin'                => self::ORIGIN_SURGEON_REFUSAL,
                'assignmentId'          => $assignmentId,
                'refusalScope'          => $scope->value,
                'assignmentSource'      => $current->getSource()->value,
                'assignedAt'            => $current->getAssignedAt()->format(\DateTimeInterface::ATOM),
                'fromInstrumentistId'   => $fromInstrumentist?->getId(),
                'fromInstrumentistName' => $fromInstrumentistName,
                'previousStatus'        => $previousStatusEnum->value,
                'incompatibilityId'     => $incompatibilityId,
                'actorId'               => $surgeon->getId(),
                'actorName'             => $this->displayName($surgeon),
            ];

            $this->audit->record($mission, $surgeon, AuditEventType::MISSION_ASSIGNMENT_REFUSED_BY_SURGEON, $payload);

            $this->em->flush();  // R-05: flush before dispatch

            return $payload;
        });

        // D-152 — the managers are told about the other conflicts once the refusal is committed.
        $this->incompatibilities?->notifyConflicts($raisedConflicts);

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::RELEASED,
            actorId:    $surgeon->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * D-151 — the mission's surgeon asks the managers to intervene on its current affectation
     * (refusal window over, mission imminent, affectation not refusable…). Never changes the
     * mission nor the affectation: it is recorded once per affectation and the operational
     * managers are told. Returns false when it had already been requested (idempotent: no
     * second notification).
     */
    public function requestAssignmentReview(Mission $mission, User $surgeon): bool
    {
        $payload = $this->assignments->inLockedChange($mission, function () use ($mission, $surgeon): ?array {
            $current = $this->assignments->findCurrent($mission);
            if ($current === null || !in_array($mission->getStatus(), [MissionStatus::ASSIGNED, MissionStatus::IN_PROGRESS], true)) {
                throw new AssignmentRefusalException(AssignmentRefusalException::REVIEW_NOT_POSSIBLE);
            }
            if ($current->isReviewRequested()) {
                return null;
            }

            $current->requestReview($surgeon, Clock::get()->now());

            $instrumentist = $current->getInstrumentist();
            $payload = [
                'assignmentId'      => $current->getId(),
                'assignmentSource'  => $current->getSource()->value,
                'assignedAt'        => $current->getAssignedAt()->format(\DateTimeInterface::ATOM),
                'instrumentistId'   => $instrumentist->getId(),
                'instrumentistName' => $this->displayName($instrumentist),
                'refusalBlockedReason' => MissionAssignmentRefusalPolicy::blockedReason($mission, $current, Clock::get()->now()),
                'actorId'           => $surgeon->getId(),
                'actorName'         => $this->displayName($surgeon),
            ];

            $this->audit->record($mission, $surgeon, AuditEventType::MISSION_ASSIGNMENT_REVIEW_REQUESTED, $payload);

            $this->em->flush();  // R-05: flush before dispatch

            return $payload;
        });

        if ($payload === null) {
            return false;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::ASSIGNMENT_REVIEW_REQUESTED,
            actorId:    $surgeon->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));

        return true;
    }

    /**
     * ASSIGNED → IN_PROGRESS (D-064).
     * Auto-started by MissionStartDueCommand once startAt has passed — $actor is the
     * system technical user (see Version20260715064809 migration), never a real human,
     * since nothing decided this transition beyond the clock. Throws 409 if mission is
     * not ASSIGNED.
     *
     * $notify defaults to false: this is a silent, non-actionable status flip (purely
     * cosmetic today — it only drives the "En cours" pill on the instrumentist's
     * Aujourd'hui hero card) and not something worth emailing anyone about.
     *
     * Uses the same pessimistic write lock as claim() — MissionStartDueCommand is now
     * run on an automated ~5min schedule (D-064), so two overlapping invocations (a slow
     * previous run still in flight when the next tick fires) could otherwise both read
     * the same mission as ASSIGNED before either commits, producing two MISSION_STARTED
     * audit events for the same mission. The lock forces the second invocation to wait,
     * then re-read the now-committed status and throw ConflictHttpException instead of
     * double-recording — MissionStartDueCommand treats that as "already started by a
     * concurrent run", not a real error.
     */
    public function start(Mission $mission, User $actor, bool $notify = false): void
    {
        $payload = null;

        $this->em->wrapInTransaction(function () use ($mission, $actor, &$payload): void {
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
            // D-124 audit — same stale-read hole as claim(): MissionStartDueCommand loads its
            // whole batch first, so without this refresh a mission started (or cancelled) by a
            // concurrent run/request is re-checked as ASSIGNED and started again — or flipped
            // back from CANCELLED to IN_PROGRESS. Proven by MissionStartDueConcurrencyTest.
            $this->em->refresh($mission);

            if ($mission->getStatus() !== MissionStatus::ASSIGNED) {
                throw new ConflictHttpException('Mission must be ASSIGNED to start');
            }

            $previousStatusEnum = $mission->getStatus();
            $mission->setStatus(MissionStatus::IN_PROGRESS);
            $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);

            $payload = [
                'actorId'   => $actor->getId(),
                'actorName' => $this->displayName($actor),
            ];

            $this->audit->record($mission, $actor, AuditEventType::MISSION_STARTED, $payload);

            $this->em->flush();  // R-05: flush before dispatch
        });

        if (!$notify) {
            return;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::STARTED,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * OPEN|ASSIGNED → CANCELLED.
     * Throws 409 if mission is not OPEN or ASSIGNED.
     *
     * If the mission was ASSIGNED, its instrumentist is cleared as part of the transition
     * (a cancelled mission has no assignee) — this is a deliberate extension beyond the
     * original OPEN-only contract, added for AbsenceMissionReactionService (surgeon absence
     * → cancel, regardless of whether an instrumentist had already been assigned). Because
     * the instrumentist is already null by the time MissionLifecycleChangedMessageHandler
     * reloads the mission, its own "defensive" instrumentist-notification branch stays a
     * no-op here by construction — AbsenceMissionReactionService sends its own dedicated
     * absence email to the removed instrumentist instead, avoiding a duplicate.
     *
     * $notify — see release() doc.
     *
     * DRAFT accepted since D-090 (PlanningDraftRevalidationService) — neutralizing a DRAFT
     * mission whose surgeon is now absent, right before deploy() publishes it, reuses this
     * exact same mutation/audit path rather than a bespoke one. Every existing caller only
     * ever invokes this on OPEN/ASSIGNED (unchanged), so widening the guard is purely additive.
     *
     * $causedByAbsenceId — see release() doc (D-104, Lot 4).
     */
    public function cancel(Mission $mission, User $actor, ?string $reason = null, bool $notify = true, ?int $causedByAbsenceId = null): void
    {
        // D-190 — the instant of the action, taken before the lock and the mutation.
        $requestedAt = Clock::get()->now();
        // D-150 — under the mission row lock, re-checked against the committed state.
        $payload = $this->assignments->inLockedChange($mission, fn (): array => $this->applyCancel($mission, $actor, $reason, $causedByAbsenceId));

        if ($notify) {
            $this->dispatchCancelled($mission, $actor, $payload, $requestedAt);
        }
    }

    /**
     * D-182 — a manager cancels a mission that did not take place (MissionCancellationPolicy):
     * also once its start time has passed (IN_PROGRESS) or its encoding has started
     * (ENCODING_IN_PROGRESS). Whatever was encoded stays archived on the cancelled mission
     * (never deleted, never validated, never billed); the instrumentist is taken off it.
     *
     * $replacement — REPLACED_BY_MISSION: the existing mission kept instead (already locked by
     * MissionReplacementService, same transaction); recorded on the cancelled one.
     * $notify — false for a replacement: MissionReplacementService sends a change of
     * instrumentist instead, never a programme cancellation.
     *
     * @return array<string,mixed> the audit payload
     */
    public function cancelByManager(Mission $mission, User $actor, string $cancellationReason, ?string $reason = null, bool $notify = true, ?Mission $replacement = null, ?string $internalComment = null, bool $correctionConfirmed = false): array
    {
        if (!in_array($cancellationReason, [MissionCancellationPolicy::REASON_PROGRAM_CANCELLED, MissionCancellationPolicy::REASON_REPLACED_BY_MISSION], true)
            || ($cancellationReason === MissionCancellationPolicy::REASON_REPLACED_BY_MISSION) !== ($replacement !== null)) {
            throw new MissionCancellationException(MissionCancellationPolicy::REASON_INVALID, "Motif d'annulation invalide.", ['missionId' => $mission->getId()]);
        }

        $requestedAt = Clock::get()->now(); // D-190 — the instant of the action, before the lock and the mutation
        $payload = $this->assignments->inLockedChange($mission, fn (): array => $this->applyCancel($mission, $actor, $reason, null, [
            'cancellationReason'   => $cancellationReason,
            'replacement'          => $replacement,
            'internalComment'      => self::cleanComment($internalComment),
            'correctionConfirmed'  => $correctionConfirmed,
        ]));

        if ($notify) {
            $this->dispatchCancelled($mission, $actor, $payload, $requestedAt);
        }

        return $payload;
    }

    /**
     * D-182 — the comment historised with the correction that precedes a cancellation (the
     * encoding history shows why it was sent back / reopened).
     *
     * @param array{cancellationReason: string, replacement: ?Mission} $byManager
     */
    private function correctionComment(array $byManager, ?string $reason): string
    {
        $comment = $byManager['cancellationReason'] === MissionCancellationPolicy::REASON_REPLACED_BY_MISSION
            ? sprintf('Annulation de la mission : remplacée par la mission #%d.', (int) $byManager['replacement']?->getId())
            : 'Annulation de la mission : programme annulé.';
        $reason = self::cleanComment($reason);

        return $reason !== null ? $comment . ' ' . $reason : $comment;
    }

    /** D-182 — missions of $mission's multi-room prestation (MissionCancellationPolicy). */
    public function prestationSize(Mission $mission): int
    {
        return $this->prestationGroups !== null ? count($this->prestationGroups->groupOf($mission)) : 1;
    }

    /** @param array<string,mixed> $payload */
    private function dispatchCancelled(Mission $mission, User $actor, array $payload, \DateTimeImmutable $requestedAt): void
    {
        // The manager's internal comment never leaves the audit (no notification carries it).
        unset($payload['internalComment']);

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::CANCELLED,
            actorId:    $actor->getId(),
            payload:    $payload,
            // D-190 — the instant of the action (application clock), captured before the mutation:
            // a request made before the end is never classified administrative by its own duration.
            occurredAt: $requestedAt,
        ));
    }

    /**
     * cancel()'s mutation, run under the mission lock; returns the audit/lifecycle payload.
     *
     * @param array{cancellationReason: string, replacement: ?Mission, internalComment: ?string, correctionConfirmed: bool}|null $byManager
     *        D-182 — a manager's cancellation (MissionCancellationPolicy) instead of the
     *        automatic callers' narrower rule (absence reaction, room release, planning edits)
     */
    private function applyCancel(Mission $mission, User $actor, ?string $reason, ?int $causedByAbsenceId, ?array $byManager = null): array
    {
        $archivedEncoding = null;
        $encodingCorrection = null;
        if ($byManager !== null) {
            $blocked = MissionCancellationPolicy::blockedReason($mission, $this->prestationSize($mission));
            if ($blocked !== null) {
                throw new MissionCancellationException($blocked['code'], $blocked['message'], ['missionId' => $mission->getId(), 'status' => $mission->getStatus()->value]);
            }
            // A submitted / validated encoding is first corrected explicitly (sent back to
            // correction, reopened), in this same transaction, once the manager confirmed it.
            $correction = MissionCancellationPolicy::correction($mission);
            if ($correction !== null) {
                if (!$byManager['correctionConfirmed'] || $this->encodingWorkflow === null) {
                    throw new MissionCancellationException(MissionCancellationPolicy::CORRECTION_REQUIRED, $correction['message'], [
                        'missionId' => $mission->getId(), 'status' => $mission->getStatus()->value, 'correction' => $correction['action'],
                    ]);
                }
                $encodingCorrection = $this->encodingWorkflow->applyCorrectionBeforeCancellation($mission, $actor, $this->correctionComment($byManager, $reason));
            }
            // Archived as is, for traceability only: a CANCELLED mission is never validated
            // nor billed (billing reads VALIDATED missions only).
            $archivedEncoding = MissionEncodingDataGuard::hasEncodingData($mission) ? MissionEncodingDataGuard::facts($mission) : null;
            $this->financialCalculations?->cancelOpenCalculationsOfCancelledMission($mission, $actor);
        } else {
            if (!in_array($mission->getStatus(), [MissionStatus::DRAFT, MissionStatus::OPEN, MissionStatus::ASSIGNED], true)) {
                throw new ConflictHttpException('Mission must be DRAFT, OPEN or ASSIGNED to cancel');
            }
            // D-156 — a cancelled mission would hide already-encoded work from validation/billing.
            MissionEncodingDataGuard::assertNone($mission, 'annuler');
        }

        $previousStatusEnum = $mission->getStatus();
        $previousStatus     = $previousStatusEnum->value;

        $fromInstrumentist     = $mission->getInstrumentist();
        $fromInstrumentistId   = $fromInstrumentist?->getId();
        $fromInstrumentistName = $fromInstrumentist !== null
            ? $this->displayName($fromInstrumentist)
            : null;

        // H2 (D-128) — snapshot taken BEFORE the mutation: cancel() clears the instrumentist
        // FK, so the async handler must find in the message everything it needs to tell the
        // previously assigned person what happened (who, which surgeon, where, when, why).
        $surgeon = $mission->getSurgeon();
        $snapshot = [
            'surgeonId'   => $surgeon?->getId(),
            'surgeonName' => $surgeon !== null ? $this->displayName($surgeon) : null,
            'siteId'      => $mission->getSite()?->getId(),
            'startAt'     => $mission->getStartAt()?->format(\DateTimeInterface::ATOM),
            'endAt'       => $mission->getEndAt()?->format(\DateTimeInterface::ATOM),
        ];

        $mission->setStatus(MissionStatus::CANCELLED);
        // A DRAFT has no affectation yet (D-150): unassign() then only clears the field.
        $this->assignments->unassign($mission, MissionAssignmentEndReason::CANCELLED, $actor);
        $this->priorities?->closeActiveRequests($mission, $actor); // D-177 — a pending priority: MISSION_CLOSED
        $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);
        $this->withdrawCommunication($mission, $fromInstrumentist, MissionCommunicationWithdrawal::CANCELLED, MissionCommunicationSpec::ROLE_INSTRUMENTIST);
        $this->withdrawCommunication($mission, $surgeon, MissionCommunicationWithdrawal::CANCELLED, MissionCommunicationSpec::ROLE_SURGEON);

        $payload = [
            'reason'                => $reason,
            'fromInstrumentistId'   => $fromInstrumentistId,
            'fromInstrumentistName' => $fromInstrumentistName,
            'previousStatus'        => $previousStatus,
            'causedByAbsenceId'     => $causedByAbsenceId,
            'actorId'               => $actor->getId(),
            'actorName'             => $this->displayName($actor),
        ] + $snapshot;

        if ($byManager !== null) {
            $replacement = $byManager['replacement'];
            // D-182 — the duplicate keeps a reference to the mission kept in its place.
            $mission->setReplacedBy($replacement);
            $payload += [
                'cancellationReason'   => $byManager['cancellationReason'],
                'replacementMissionId' => $replacement?->getId(),
                'archivedEncoding'     => $archivedEncoding,
                'internalComment'      => $byManager['internalComment'],
                'encodingCorrection'   => $encodingCorrection !== null ? [
                    'action'                          => $encodingCorrection['action'],
                    'fromStatus'                      => $encodingCorrection['fromStatus'],
                    'obsoleteFinancialCalculationIds' => $encodingCorrection['obsoleteFinancialCalculationIds'] ?? [],
                ] : null,
            ];
        }

        $this->audit->record($mission, $actor, AuditEventType::MISSION_CANCELLED_POST_DEPLOY, $payload);

        $this->em->flush();  // R-05: flush before dispatch

        return $payload;
    }

    /**
     * CANCELLED → ASSIGNED|OPEN (D-104, Lot 4).
     *
     * Narrow, purpose-built transition — CANCELLED is otherwise terminal everywhere else in
     * this codebase (see cancel()'s guard and every other transition's guard, none of which
     * accept CANCELLED as a source status). Exists solely for
     * AbsenceImpactReconciliationService::reconcileForDeletion()/reconcileForUpdate(), which
     * is exclusively responsible for deciding WHEN it is safe to call this (the caller must
     * already have verified: this mission's most recent AuditEvent is exactly the
     * absence-driven MISSION_CANCELLED_POST_DEPLOY caused by the absence now being deleted/
     * shrunk — i.e. nothing else has touched this mission since). This method itself only
     * enforces the mechanical status guard and, when $instrumentistId is given, eligibility
     * (STRICT_ASSIGNMENT — ABSENT/SCHEDULE_CONFLICT/INACTIVE per D-101) — it has no opinion
     * on absence causality.
     *
     * $instrumentistId — the previously-assigned instrumentist to re-validate and restore.
     * Pass null to restore straight to OPEN (no previous instrumentist, or the caller has
     * already determined the previous one is no longer eligible).
     */
    public function restoreAfterCancellation(
        Mission $mission,
        User $actor,
        ?int $instrumentistId,
        int $causedByAbsenceId,
        bool $notify = false,
    ): void {
        // D-150 — under the mission row lock, re-checked against the committed state.
        [$payload, $restoredStatus] = $this->assignments->inLockedChange($mission, function () use ($mission, $actor, $instrumentistId, $causedByAbsenceId): array {
            if ($mission->getStatus() !== MissionStatus::CANCELLED) {
                throw new ConflictHttpException('Mission must be CANCELLED to restore');
            }

            $newInstrumentist = null;
            if ($instrumentistId !== null) {
                $newInstrumentist = $this->em->find(User::class, $instrumentistId);
                if ($newInstrumentist === null) {
                    throw new NotFoundHttpException('Instrumentist not found');
                }
                $this->guardEligibility($mission, $newInstrumentist, EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
            }

            $restoredStatus = $newInstrumentist !== null ? MissionStatus::ASSIGNED : MissionStatus::OPEN;

            $previousStatusEnum = $mission->getStatus();
            $mission->setStatus($restoredStatus);
            if ($newInstrumentist !== null) {
                $this->assignments->assign($mission, $newInstrumentist, MissionAssignmentSource::RESTORED_AFTER_ABSENCE, $actor);
            } else {
                $this->assignments->unassign($mission, MissionAssignmentEndReason::CANCELLED, $actor);
                $this->priorities?->reopenToPool($mission, $actor); // D-177 — room take-over missions only
            }
            $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);

            $payload = [
                'previousStatus'         => MissionStatus::CANCELLED->value,
                'restoredStatus'         => $restoredStatus->value,
                'restoredInstrumentistId' => $newInstrumentist?->getId(),
                'causedByAbsenceId'      => $causedByAbsenceId,
                'actorId'                => $actor->getId(),
                'actorName'              => $this->displayName($actor),
            ];

            $this->audit->record($mission, $actor, AuditEventType::MISSION_RESTORED_AFTER_SURGEON_ABSENCE, $payload);

            $this->em->flush();  // R-05: flush before dispatch

            return [$payload, $restoredStatus];
        });

        // H3 (D-129) — a mission restored as OPEN is a real opening: its pool is solicited
        // through OpenMissionPoolNotifier, independently of $notify (which only governs the
        // person-addressed lifecycle notifications, handled by PlanningRestoredAfterAbsence).
        if ($restoredStatus === MissionStatus::OPEN) {
            $this->bus->dispatch(OpenMissionPoolMessage::of([
                OpenEpisode::forTransition((int) $mission->getId(), OpenEpisodeCause::RESTORED_AFTER_ABSENCE, new \DateTimeImmutable(), actorId: $actor->getId()),
            ]));
        }

        if (!$notify) {
            return;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: $restoredStatus === MissionStatus::ASSIGNED ? MissionChangeType::REASSIGNED : MissionChangeType::RELEASED,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * OPEN → ASSIGNED.
     * Instrumentist claims a pool mission. Uses pessimistic write lock to prevent
     * double-claim race conditions. Throws 409 on state or eligibility conflict.
     */
    public function claim(Mission $mission, User $actor): void
    {
        // BL-134 — fast answer with the real reason; re-read under the lock below.
        if ($mission->getInstrumentist() !== null) {
            throw new ConflictHttpException(self::ALREADY_TAKEN);
        }

        // Pre-lock eligibility gate — fast, friendly failure (with the blocking absence) before
        // acquiring any lock. NOT authoritative (D-196): claim's transaction re-reads every
        // rule under InstrumentistScheduleLock below.
        $eligibility = $this->eligibilityService->evaluate($mission, $actor);
        if (!$eligibility->eligible) {
            // BUG A (2026-09-09) — when ABSENT is (one of) the reason(s), resolve which
            // Absence row is actually blocking so the structured error carries enough for
            // the frontend to offer "Retirer mon absence pour ce jour" without a second
            // round trip. Never re-derives the ABSENT rule itself — same query
            // evaluate() already used, just also returning the row.
            $blockingAbsence = in_array(EligibilityReason::ABSENT, $eligibility->reasons, true) && $mission->getStartAt() !== null
                ? $this->eligibilityService->findBlockingAbsence($actor, $mission->getStartAt())
                : null;

            throw new MissionClaimIneligibleException($eligibility->reasons, $mission->getStartAt(), $blockingAbsence);
        }

        $assignment = null;
        try {
            $this->em->wrapInTransaction(function () use ($mission, $actor, &$assignment): void {
                $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
                // D-124 audit — lock() alone does NOT reload an already-managed entity. A
                // concurrent request that loaded this Mission (OPEN) before the winner
                // committed would otherwise re-check a stale in-memory OPEN/NULL here and
                // silently overwrite the winner's assignment (mission_claim has no unique
                // constraint since Version20260212093000). Proven by
                // RoomTakeoverConcurrencyTest::test_two_instrumentists_racing_to_claim_the_new_mission_only_one_wins.
                $this->em->refresh($mission);

                if ($mission->getInstrumentist() !== null) {
                    throw new ConflictHttpException(self::ALREADY_TAKEN);
                }

                if ($mission->getStatus() !== MissionStatus::OPEN) {
                    throw new ConflictHttpException("Cette mission n'est plus proposée.");
                }

                // D-177 — exclusivity re-read from the database under the lock (the voter read
                // the publications before it): an active room take-over priority reserves the
                // mission for its recipient alone, whatever the pool rules would allow.
                $reservedFor = $this->activePriorityTargets($mission);
                if ($reservedFor !== [] && !in_array($actor->getId(), $reservedFor, true)) {
                    throw new ConflictHttpException('Cette mission est réservée en priorité à une autre personne.');
                }

                // D-152 — locking read of the (surgeon, instrumentist) incompatibility range:
                // a block created concurrently is either seen here or waits for this claim and
                // then raises it as a conflict — never a silent incompatible affectation.
                if ($mission->getSurgeon() !== null && $this->eligibilityService->isIncompatibleLocked($mission->getSurgeon(), $actor)) {
                    throw new MissionClaimIneligibleException([EligibilityReason::SURGEON_INCOMPATIBILITY], $mission->getStartAt());
                }

                // D-196 — the AUTHORITATIVE gate: her schedule locked, then the full claim
                // rules re-read under that lock (overlaps by locking read), in this very
                // transaction. The pre-check above is only a fast, friendly failure: two
                // claims of overlapping missions by the same person now run one after the
                // other and the second sees the first.
                $this->engagementGuard->lock($actor);
                $locked = $this->eligibilityService->evaluate($mission, $actor, lockedRead: true);
                if (!$locked->eligible) {
                    throw new MissionClaimIneligibleException($locked->reasons, $mission->getStartAt());
                }

                // D-059 (architecture freeze): MissionClaim is an append-only historical
                // record and must never again be consulted for a business decision — a
                // mission that was claimed and later released legitimately keeps its old
                // MissionClaim row(s) forever, and that history must not block a future
                // claim. The Mission's own current state — status OPEN (checked above) +
                // instrumentist NULL (checked above), both read inside this same
                // pessimistic lock — is the exclusive source of truth for whether this
                // mission is claimable right now. (A `findOneBy(['mission' => $mission])`
                // existence guard used to sit here; removed 2026-09-09, see docs/decisions.md.)
                $claim = new MissionClaim();
                $claim
                    ->setMission($mission)
                    ->setInstrumentist($actor)
                    ->setClaimedAt(new \DateTimeImmutable());

                $previousStatusEnum = $mission->getStatus();
                $assignment = $this->assignments->assign($mission, $actor, $this->claimSource($mission, $actor), $actor);
                $mission->setStatus(MissionStatus::ASSIGNED);
                $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);

                $this->em->persist($claim);

                $instrumentistName = $this->displayName($actor);
                $payload = [
                    'instrumentistId'   => $actor->getId(),
                    'instrumentistName' => $instrumentistName,
                    'actorId'           => $actor->getId(),
                    'actorName'         => $instrumentistName,
                ];

                $this->audit->record($mission, $actor, AuditEventType::MISSION_CLAIMED_FROM_POOL, $payload);
                // D-177 — her room take-over priority, if any, is answered: ACCEPTED.
                $this->priorities?->closeActiveRequests($mission, $actor);

                $this->em->flush();  // R-05: flush before dispatch
            });
        } catch (UniqueConstraintViolationException) {
            throw new ConflictHttpException(self::ALREADY_TAKEN);
        }

        // H4 (D-130) — she took it herself (pool, or accepting a nominative request): the
        // mission is part of her planning by her own action, no delivery proof needed.
        $this->communications?->activate($mission, $actor, MissionCommunicationSpec::ROLE_INSTRUMENTIST, MissionCommunicationSource::CLAIM);

        // Dispatch after transaction commits — R-07
        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::CLAIMED,
            actorId:    $actor->getId(),
            payload:    [
                'instrumentistId'   => $actor->getId(),
                'instrumentistName' => $this->displayName($actor),
                // D-151 — the surgeon's notification reads this affectation's refusal deadline.
                'assignmentId'      => $assignment?->getId(),
            ],
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * OPEN|ASSIGNED → ASSIGNED (manager-triggered assignment, e.g. via a PlanningAlert action).
     * Assigns a specific instrumentist; transitions OPEN→ASSIGNED when needed.
     * Throws 409 if the mission is not in a mutable post-deploy state, 404 if target not found.
     *
     * $causedByAbsenceId / $reassignedFromMissionId — CAS B (D-118): set only by
     * AbsenceMissionReactionService when this assignment is the automatic reassignment of an
     * instrumentist just freed from a surgeon-absence-cancelled mission. Same structured,
     * never-free-text convention as release()/cancel()'s own $causedByAbsenceId (D-104) —
     * lets a later audit (or AbsenceImpactReconciliationService) reconstruct "mission A
     * cancelled by absence N, freed instrumentist X, X reassigned to mission B by that same
     * absence N" purely from AuditEvent.payload on A and B, without a new AuditEventType.
     * Both default to null and are omitted from the payload comparison every other caller
     * relies on — purely additive, no existing behavior changes.
     */
    public function assign(
        Mission $mission,
        User $actor,
        int $newInstrumentistId,
        bool $notify = true,
        EligibilityEnforcementPolicy $policy = EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        ?int $causedByAbsenceId = null,
        ?int $reassignedFromMissionId = null,
        array $auditContext = [],
        MissionAssignmentSource $source = MissionAssignmentSource::MANAGER_ASSIGNMENT,
    ): void {
        // D-150 — under the mission row lock, re-checked against the committed state.
        $payload = $this->assignments->inLockedChange(
            $mission,
            fn (): array => $this->applyAssign($mission, $actor, $newInstrumentistId, $policy, $causedByAbsenceId, $reassignedFromMissionId, $auditContext, $source),
        );

        if (!$notify) {
            return;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::REASSIGNED,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /** assign()'s mutation, run under the mission lock; returns the audit/lifecycle payload. */
    private function applyAssign(
        Mission $mission,
        User $actor,
        int $newInstrumentistId,
        EligibilityEnforcementPolicy $policy,
        ?int $causedByAbsenceId,
        ?int $reassignedFromMissionId,
        array $auditContext = [],
        MissionAssignmentSource $source = MissionAssignmentSource::MANAGER_ASSIGNMENT,
    ): array {
        if (!in_array($mission->getStatus(), [MissionStatus::OPEN, MissionStatus::ASSIGNED], true)) {
            throw new ConflictHttpException('Mission must be OPEN or ASSIGNED to assign');
        }
        // D-156 — replacing a current instrumentist never carries her encoded data along.
        if ($mission->getInstrumentist() !== null && $mission->getInstrumentist()->getId() !== $newInstrumentistId) {
            MissionEncodingDataGuard::assertNone($mission, 'réaffecter');
        }

        $newInstrumentist = $this->em->find(User::class, $newInstrumentistId);
        if ($newInstrumentist === null) {
            throw new NotFoundHttpException('Instrumentist not found');
        }

        $this->guardEligibility($mission, $newInstrumentist, $policy);

        $fromInstrumentist     = $mission->getInstrumentist();
        $fromInstrumentistId   = $fromInstrumentist?->getId();
        $fromInstrumentistName = $fromInstrumentist !== null
            ? $this->displayName($fromInstrumentist)
            : null;

        $previousStatusEnum = $mission->getStatus();
        $this->assignments->assign($mission, $newInstrumentist, $source, $actor);
        if ($mission->getStatus() === MissionStatus::OPEN) {
            $mission->setStatus(MissionStatus::ASSIGNED);
        }
        $this->resetEscalationIfLeavingOpen($mission, $previousStatusEnum);
        if ($fromInstrumentist !== null && $fromInstrumentist->getId() !== $newInstrumentist->getId()) {
            $this->withdrawCommunication($mission, $fromInstrumentist, MissionCommunicationWithdrawal::REASSIGNED, MissionCommunicationSpec::ROLE_INSTRUMENTIST);
        }

        $payload = [
            'fromInstrumentistId'      => $fromInstrumentistId,
            'fromInstrumentistName'    => $fromInstrumentistName,
            'toInstrumentistId'        => $newInstrumentistId,
            'toInstrumentistName'      => $this->displayName($newInstrumentist),
            'causedByAbsenceId'        => $causedByAbsenceId,
            'reassignedFromMissionId'  => $reassignedFromMissionId,
            'actorId'                  => $actor->getId(),
            'actorName'                => $this->displayName($actor),
        ];

        $this->audit->record($mission, $actor, AuditEventType::MISSION_REASSIGNED_POST_DEPLOY, $payload + $this->administrativeCorrectionTrace($mission, $newInstrumentist) + $auditContext);
        // D-177 — a pending room take-over priority is answered by this assignment (ACCEPTED
        // if it went to its recipient, SUPERSEDED otherwise).
        $this->priorities?->closeActiveRequests($mission, $actor);

        $this->em->flush();  // R-05: flush before dispatch

        return $payload;
    }

    /**
     * ASSIGNED|IN_PROGRESS|ENCODING_IN_PROGRESS → same status (new instrumentist).
     * Manager reassigns a mission from one instrumentist to another.
     * Throws 409 if the mission cannot change hands (MissionReassignmentPolicy::blockedReason():
     * SUBMITTED / VALIDATED / CLOSED, shared presence, no instrumentist), 404 if target
     * instrumentist not found.
     *
     * D-181 — neither the date nor a passed start time (automatic IN_PROGRESS, D-064) blocks
     * it: only encoded data does (D-156 guard below — use relay() then).
     *
     * $expectedInstrumentistId — D-181: the instrumentist the manager saw on screen. Compared
     * under the mission lock: a mission changed meanwhile by someone else is never silently
     * overwritten (409 REASSIGNMENT_ASSIGNMENT_CHANGED).
     * $internalComment — D-181: manager's internal note, kept in the audit only (never in a
     * notification, never in the lifecycle payload).
     *
     * $notify — see release() doc.
     *
     * @return array<string,mixed> the audit/lifecycle payload
     */
    public function reassign(
        Mission $mission,
        User $actor,
        int $newInstrumentistId,
        bool $notify = true,
        EligibilityEnforcementPolicy $policy = EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        bool $confirmEncodingData = false,
        ?string $encodingDataReason = null,
        ?int $expectedInstrumentistId = null,
        ?string $internalComment = null,
        array $auditContext = [],
    ): array {
        // D-150 — under the mission row lock, re-checked against the committed state.
        $payload = $this->assignments->inLockedChange(
            $mission,
            fn (): array => $this->applyReassign($mission, $actor, $newInstrumentistId, $policy, $confirmEncodingData, $encodingDataReason, $expectedInstrumentistId, $internalComment, $auditContext),
        );

        if ($notify) {
            $this->bus->dispatch(new MissionLifecycleChangedMessage(
                missionId:  $mission->getId(),
                changeType: MissionChangeType::REASSIGNED,
                actorId:    $actor->getId(),
                payload:    $payload,
                occurredAt: new \DateTimeImmutable(),
            ));
        }

        return $payload;
    }

    /** reassign()'s mutation, run under the mission lock; returns the audit/lifecycle payload. */
    private function applyReassign(
        Mission $mission,
        User $actor,
        int $newInstrumentistId,
        EligibilityEnforcementPolicy $policy,
        bool $confirmEncodingData,
        ?string $encodingDataReason,
        ?int $expectedInstrumentistId = null,
        ?string $internalComment = null,
        array $auditContext = [],
    ): array
    {
        $this->guardReassignable($mission, $expectedInstrumentistId, $newInstrumentistId);

        // D-156 — controlled correction: interventions/material may stay on the mission only
        // after an explicit, motivated confirmation (audited); hours never follow a mission.
        $encodingFacts = MissionEncodingDataGuard::facts($mission);
        $carriesContent = $encodingFacts['interventionCount'] > 0 || $encodingFacts['materialLineCount'] > 0 || $encodingFacts['interventionRequestCount'] > 0;
        $encodingDataReason = $encodingDataReason !== null ? trim($encodingDataReason) : null;
        if ($confirmEncodingData && $carriesContent && ($encodingDataReason === null || $encodingDataReason === '')) {
            throw new UnprocessableEntityHttpException('Un motif est obligatoire pour réaffecter une mission qui porte déjà des interventions ou du matériel.');
        }
        MissionEncodingDataGuard::assertNone($mission, 'réaffecter', $confirmEncodingData);

        $newInstrumentist = $this->em->find(User::class, $newInstrumentistId);
        if ($newInstrumentist === null) {
            throw new NotFoundHttpException('Instrumentist not found');
        }

        $this->guardEligibility($mission, $newInstrumentist, $policy);

        $fromInstrumentist     = $mission->getInstrumentist();
        $fromInstrumentistId   = $fromInstrumentist?->getId();
        $fromInstrumentistName = $fromInstrumentist !== null
            ? $this->displayName($fromInstrumentist)
            : null;

        $this->assignments->assign($mission, $newInstrumentist, MissionAssignmentSource::MANAGER_ASSIGNMENT, $actor);
        // Status stays ASSIGNED
        if ($fromInstrumentist !== null && $fromInstrumentist->getId() !== $newInstrumentist->getId()) {
            $this->withdrawCommunication($mission, $fromInstrumentist, MissionCommunicationWithdrawal::REASSIGNED, MissionCommunicationSpec::ROLE_INSTRUMENTIST);
        }

        $payload = [
            'fromInstrumentistId'   => $fromInstrumentistId,
            'fromInstrumentistName' => $fromInstrumentistName,
            'toInstrumentistId'     => $newInstrumentistId,
            'toInstrumentistName'   => $this->displayName($newInstrumentist),
            'actorId'               => $actor->getId(),
            'actorName'             => $this->displayName($actor),
        ];

        // D-181 — the internal comment lives in the audit only (history), never in the payload
        // handed to notifications.
        $this->audit->record($mission, $actor, AuditEventType::MISSION_REASSIGNED_POST_DEPLOY, $payload + array_filter([
            'missionStatus'   => $mission->getStatus()->value,
            'internalComment' => self::cleanComment($internalComment),
        ], static fn ($v) => $v !== null) + $this->administrativeCorrectionTrace($mission, $newInstrumentist) + $auditContext);
        // D-177 — a pending room take-over priority is answered by this assignment (ACCEPTED
        // if it went to its recipient, SUPERSEDED otherwise).
        $this->priorities?->closeActiveRequests($mission, $actor);
        if ($confirmEncodingData && $carriesContent) {
            $this->audit->record($mission, $actor, AuditEventType::MISSION_REASSIGNED_WITH_ENCODING_DATA, $payload + [
                'reason' => $encodingDataReason,
                'interventionCount' => $encodingFacts['interventionCount'],
                'materialLineCount' => $encodingFacts['materialLineCount'],
                'interventionRequestCount' => $encodingFacts['interventionRequestCount'],
            ]);
        }

        $this->em->flush();  // R-05: flush before dispatch

        return $payload;
    }

    /**
     * D-181 — relay ("relais") of a started mission: its first instrumentist stops at $relayAt
     * and another one continues. Never overwrites nor transfers what the first one encoded:
     *
     *   - the ORIGINAL mission keeps its instrumentist, status, execution, hours, interventions
     *     and material; only its planned end becomes $relayAt (so the slot is never counted
     *     twice in planned hours, statistics, coverage or billing);
     *   - a RELAY mission (Mission::relayOf = original) covers [$relayAt, previous end) with the
     *     replacement: same site, surgeon, type, room label and planning version, ASSIGNED
     *     (app:missions:start-due starts it when due). Not linked to the recurring post: it is
     *     not an occurrence of it (SurgeonSchedulePost untouched).
     *
     * Eligibility of the replacement is checked on the relay window only, under the original's
     * lock; MISSION_RELAYED is audited on both missions before any dispatch. Notifications are
     * the caller's (MissionReassignmentService) — no lifecycle message is dispatched here.
     *
     * @return array{payload: array<string,mixed>, relayMission: Mission}
     */
    public function relay(
        Mission $mission,
        User $actor,
        int $newInstrumentistId,
        \DateTimeImmutable $relayAt,
        ?int $expectedInstrumentistId = null,
        ?string $internalComment = null,
    ): array {
        return $this->assignments->inLockedChange($mission, function () use ($mission, $actor, $newInstrumentistId, $relayAt, $expectedInstrumentistId, $internalComment): array {
            $this->guardReassignable($mission, $expectedInstrumentistId, $newInstrumentistId, relay: true);
            if (MissionReassignmentPolicy::relayWindow($mission) === null) {
                throw new MissionReassignmentException(MissionReassignmentPolicy::MODE_NOT_AVAILABLE, "Le relais n'est pas possible sur cette mission (horaire prévu incomplet).", ['missionId' => $mission->getId()]);
            }
            $relayAt = $relayAt->setTimezone($mission->getStartAt()->getTimezone());
            if (!MissionReassignmentPolicy::isValidRelayTime($mission, $relayAt)) {
                throw new MissionReassignmentException(MissionReassignmentPolicy::RELAY_TIME_INVALID, sprintf(
                    "L'heure du relais doit se situer strictement entre le début (%s) et la fin prévue (%s) de la mission.",
                    $mission->getStartAt()->format('H:i'), $mission->getEndAt()->format('H:i'),
                ), ['missionId' => $mission->getId(), 'startAt' => $mission->getStartAt()->format(\DateTimeInterface::ATOM), 'endAt' => $mission->getEndAt()->format(\DateTimeInterface::ATOM)]);
            }

            $newInstrumentist = $this->em->find(User::class, $newInstrumentistId);
            if ($newInstrumentist === null) {
                throw new NotFoundHttpException('Instrumentist not found');
            }
            $fromInstrumentist = $mission->getInstrumentist();
            $previousEndAt = $mission->getEndAt();

            $relayMission = (new Mission())
                ->setPlanningVersion($mission->getPlanningVersion())
                ->setSite($mission->getSite())
                ->setType($mission->getType())
                ->setSchedulePrecision(SchedulePrecision::EXACT)
                ->setSurgeon($mission->getSurgeon())
                ->setCreatedBy($actor)
                ->setStartAt($relayAt)
                ->setEndAt($previousEndAt)
                ->setRoomLabel($mission->getRoomLabel())
                ->setRelayOf($mission);

            // The replacement is checked on the relay window only (never on the part already
            // worked by the first instrumentist).
            $this->guardEligibility($relayMission, $newInstrumentist, EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);

            $mission->setEndAt($relayAt);
            $this->assignments->assign($relayMission, $newInstrumentist, MissionAssignmentSource::MANAGER_ASSIGNMENT, $actor);
            $relayMission->setStatus(MissionStatus::ASSIGNED);
            $this->em->persist($relayMission);
            $this->em->flush(); // the relay mission's id is part of both audit payloads

            $payload = [
                'mode'                  => MissionReassignmentPolicy::MODE_RELAY,
                'originalMissionId'     => $mission->getId(),
                'relayMissionId'        => $relayMission->getId(),
                'relayAt'               => $relayAt->format(\DateTimeInterface::ATOM),
                'previousEndAt'         => $previousEndAt->format(\DateTimeInterface::ATOM),
                'fromInstrumentistId'   => $fromInstrumentist?->getId(),
                'fromInstrumentistName' => $fromInstrumentist !== null ? $this->displayName($fromInstrumentist) : null,
                'toInstrumentistId'     => $newInstrumentist->getId(),
                'toInstrumentistName'   => $this->displayName($newInstrumentist),
                'actorId'               => $actor->getId(),
                'actorName'             => $this->displayName($actor),
            ];
            $comment = array_filter(['internalComment' => self::cleanComment($internalComment)], static fn ($v) => $v !== null);
            $this->audit->record($mission, $actor, AuditEventType::MISSION_RELAYED, $payload + ['role' => 'ORIGINAL', 'missionStatus' => $mission->getStatus()->value] + $comment);
            $this->audit->record($relayMission, $actor, AuditEventType::MISSION_RELAYED, $payload + ['role' => 'RELAY'] + $comment);

            $this->em->flush(); // R-05: flush before dispatch (by the caller)

            return ['payload' => $payload, 'relayMission' => $relayMission];
        });
    }

    /**
     * D-181 — under the mission lock: the mission may change hands (policy), still has the
     * instrumentist the manager saw, and the change is a real one.
     */
    private function guardReassignable(Mission $mission, ?int $expectedInstrumentistId, int $newInstrumentistId, bool $relay = false): void
    {
        $blocked = MissionReassignmentPolicy::blockedReason($mission);
        // A direct reassignment of a mission sharing common hours keeps its D-156 answer
        // (MISSION_HAS_ENCODING_DATA, not confirmable: detach first), raised just after.
        if ($blocked !== null && ($relay || $blocked['code'] !== MissionReassignmentPolicy::SHARED_PRESENCE)) {
            throw new MissionReassignmentException($blocked['code'], $blocked['message'], ['missionId' => $mission->getId(), 'status' => $mission->getStatus()->value]);
        }
        $current = $mission->getInstrumentist()?->getId();
        if ($expectedInstrumentistId !== null && $current !== $expectedInstrumentistId) {
            throw new MissionReassignmentException(MissionReassignmentPolicy::ASSIGNMENT_CHANGED,
                "L'affectation de cette mission vient d'être modifiée par quelqu'un d'autre. Rechargez la mission avant de la réaffecter.",
                ['missionId' => $mission->getId(), 'currentInstrumentistId' => $current]);
        }
        if ($current === $newInstrumentistId) {
            throw new MissionReassignmentException(MissionReassignmentPolicy::NO_CHANGE,
                "Cette personne est déjà affectée à la mission : aucune modification.", ['missionId' => $mission->getId()]);
        }
    }

    /** D-181 — a manager's internal comment, trimmed and bounded (audit only, never notified). */
    public static function cleanComment(?string $comment): ?string
    {
        $comment = $comment !== null ? trim($comment) : '';

        return $comment !== '' ? mb_substr($comment, 0, 1000) : null;
    }

    /**
     * Post-deploy schedule change: startAt/endAt/site/type. Any ASSIGNED/OPEN mission
     * (never DRAFT/CANCELLED/REJECTED — those go through other flows). Used by Planning V2
     * Modification mode; the individual PATCH /api/missions/{id} endpoint stays DRAFT-only
     * for its existing purpose, unrelated to this new post-deploy path.
     *
     * D-165 — an IN_PROGRESS mission keeps a correctable PLANNED schedule (the surgeon
     * finishes at 14:00 instead of 18:00): only its times on the same day, never its site,
     * type or date, and never a start moved after now (it has started). Status and
     * instrumentist are untouched; anything else is refused explicitly (409).
     *
     * $notify — see release() doc.
     */
    public function updateSchedule(
        Mission $mission,
        User $actor,
        ?\DateTimeImmutable $startAt,
        ?\DateTimeImmutable $endAt,
        ?Hospital $site,
        ?MissionType $type,
        bool $notify = true,
        EligibilityEnforcementPolicy $policy = EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        array $auditContext = [],
    ): void {
        if (!in_array($mission->getStatus(), self::RESCHEDULABLE_STATUSES, true)) {
            throw new ConflictHttpException('Mission must be OPEN, ASSIGNED or IN_PROGRESS to change its schedule');
        }
        if ($mission->getStatus() === MissionStatus::IN_PROGRESS) {
            $this->guardInProgressReschedule($mission, $startAt, $endAt, $site, $type);
        }
        $effectiveStart = $startAt ?? $mission->getStartAt();
        $effectiveEnd   = $endAt ?? $mission->getEndAt();
        if ($effectiveStart !== null && $effectiveEnd !== null && $effectiveEnd <= $effectiveStart) {
            throw new ConflictHttpException(sprintf(
                'Mission #%d : l\'heure de fin (%s) doit être après l\'heure de début (%s).',
                $mission->getId(), $effectiveEnd->format('H:i'), $effectiveStart->format('H:i'),
            ));
        }
        // D-156 — the planned times drive how shared real hours are imputed: never moved
        // silently once hours are recorded (interventions/material are unaffected by a time change).
        MissionEncodingDataGuard::assertNone($mission, "modifier l'horaire de", contentConfirmed: true);

        $fromStartAt = $mission->getStartAt();
        $fromEndAt   = $mission->getEndAt();
        $fromSite    = $mission->getSite();
        $fromType    = $mission->getType();

        // D-196 — B01-1: a future schedule change re-runs the full eligibility (affiliation,
        // active account, absences, engagements) of the current instrumentist, under her
        // schedule lock, in the transaction that writes it (joins the caller's one).
        // Revision of D-091 (2026-12-08): a schedule conflict blocks under every policy; only an
        // administrative correction of a past mission, or a pre-existing conflict this change
        // does not aggravate, is tolerated — traced below and signalled (PlanningAlert).
        $payload = $this->engagementGuard->transactional(function () use ($mission, $actor, $startAt, $endAt, $site, $type, $policy, $fromStartAt, $fromEndAt, $fromSite, $fromType, $auditContext): array {
            if ($startAt !== null) {
                $mission->setStartAt($startAt);
            }
            if ($endAt !== null) {
                $mission->setEndAt($endAt);
            }
            if ($site !== null) {
                $mission->setSite($site);
            }
            if ($type !== null) {
                $mission->setType($type);
            }

            // D-101 — a schedule/site change can introduce a new incompatibility (the
            // instrumentist wasn't absent/conflicted for the OLD slot but is for the NEW one).
            // Revalidate the current instrumentist (if any) against the mission's now-updated
            // fields; revert before throwing so nothing incompatible is ever left staged.
            $currentInstrumentist = $mission->getInstrumentist();
            $tolerated = ['tolerance' => null, 'conflictingMissionIds' => []];
            if ($currentInstrumentist !== null) {
                try {
                    if (!$this->em->getConnection()->isTransactionActive()) {
                        throw new \LogicException('updateSchedule() must guard inside the writing transaction (D-196).');
                    }
                    $tolerated = $this->engagementGuard->guardSlotChange($mission, $currentInstrumentist, $policy, $fromStartAt, $fromEndAt, $fromSite?->getId(), $fromType);
                } catch (InstrumentistIneligibleException $e) {
                    $mission->setStartAt($fromStartAt);
                    $mission->setEndAt($fromEndAt);
                    $mission->setSite($fromSite);
                    $mission->setType($fromType);
                    throw $e;
                }
            }

            $payload = [
                'fromStartAt' => $fromStartAt?->format(\DateTimeInterface::ATOM),
                'fromEndAt'   => $fromEndAt?->format(\DateTimeInterface::ATOM),
                'toStartAt'   => $mission->getStartAt()?->format(\DateTimeInterface::ATOM),
                'toEndAt'     => $mission->getEndAt()?->format(\DateTimeInterface::ATOM),
                'fromSiteId'  => $fromSite?->getId(),
                'toSiteId'    => $mission->getSite()?->getId(),
                'fromType'    => $fromType?->value,
                'toType'      => $mission->getType()?->value,
                'actorId'     => $actor->getId(),
                'actorName'   => $this->displayName($actor),
            ];
            if ($tolerated['tolerance'] !== null) {
                // D-196 — traced: the change was accepted although it overlaps these missions.
                $payload['toleratedConflict'] = $tolerated;
            }

            $this->audit->record($mission, $actor, AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY, $payload + $auditContext);

            $this->em->flush();  // R-05: flush before dispatch

            return $payload;
        });

        // D-196 — a tolerated conflict is signalled to the managers (never cancelled).
        if (isset($payload['toleratedConflict'])) {
            $this->conflictDetection?->syncAlertsForMission($mission);
        }

        if (!$notify) {
            return;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::TIME_CHANGED,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * D-197 (BL-123) — corrects ONE published occurrence of a recurring post that the D-195 ISO
     * parity placed on the wrong week. Exactly one of two corrections, never both at once:
     *
     *   - MOVE: same post, same instrumentist, same times — the mission goes to the right week of
     *     its post (updateSchedule(): D-196 guard on the instrumentist's new slot, audited);
     *   - RELINK: same date and times — the mission is the occurrence of the complementary post
     *     of the same surgeon (e.g. the Monday pair "one week each"), so it takes that post's
     *     instrumentist (reassign() / assign() of an OPEN mission, STRICT eligibility).
     *
     * The mission keeps its id and its whole history; its post occurrence link
     * (schedulePost / scheduleOccurrenceDate, D-156) follows. Nothing is notified: the people
     * concerned receive ONE recap of the whole correction (RotationCorrectionNotifier). Every
     * audit record carries $auditContext (reference, before/after link). Must run inside the
     * caller's transaction (all corrections commit together or not at all).
     *
     * @param array<string, mixed> $auditContext
     */
    public function correctRecurringOccurrence(
        Mission $mission,
        User $actor,
        SurgeonSchedulePost $post,
        \DateTimeImmutable $occurrenceDate,
        \DateTimeImmutable $startAt,
        \DateTimeImmutable $endAt,
        ?int $instrumentistId,
        array $auditContext,
    ): void {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('correctRecurringOccurrence() must run inside the caller\'s transaction (D-197).');
        }
        $now = Clock::get()->now();
        if (!in_array($mission->getStatus(), [MissionStatus::OPEN, MissionStatus::ASSIGNED], true)) {
            throw new ConflictHttpException(sprintf('Mission #%d : statut %s, seule une mission ouverte ou assignée à venir est corrigée.', $mission->getId(), $mission->getStatus()->value));
        }
        if ($mission->getStartAt() === null || $mission->getStartAt() <= $now || $startAt <= $now) {
            throw new ConflictHttpException(sprintf('Mission #%d : une mission commencée ou passée n\'est jamais corrigée.', $mission->getId()));
        }
        if ($post->getSurgeon()?->getId() !== $mission->getSurgeon()?->getId() || $post->getSite()?->getId() !== $mission->getSite()?->getId()) {
            throw new ConflictHttpException(sprintf('Mission #%d : le poste #%d n\'a ni le même chirurgien ni le même site.', $mission->getId(), $post->getId()));
        }

        $moves      = $startAt != $mission->getStartAt() || $endAt != $mission->getEndAt();
        $current    = $mission->getInstrumentist()?->getId();
        $reassigns  = $instrumentistId !== $current;
        if ($moves && $reassigns) {
            throw new ConflictHttpException(sprintf('Mission #%d : déplacement et changement d\'instrumentiste à la fois — situation à arbitrer par un manager.', $mission->getId()));
        }
        if ($reassigns && $instrumentistId === null) {
            throw new ConflictHttpException(sprintf('Mission #%d : la correction ne retire jamais une instrumentiste.', $mission->getId()));
        }

        if ($reassigns) {
            if ($mission->getStatus() === MissionStatus::OPEN && $current === null) {
                $this->assign($mission, $actor, $instrumentistId, notify: false, policy: EligibilityEnforcementPolicy::STRICT_ASSIGNMENT, auditContext: $auditContext);
            } else {
                $this->reassign($mission, $actor, $instrumentistId, notify: false, policy: EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
                    expectedInstrumentistId: $current, auditContext: $auditContext);
            }
        }

        $mission->linkToScheduleOccurrence($post, $occurrenceDate);

        if ($moves) {
            $this->updateSchedule($mission, $actor, $startAt, $endAt, null, null, notify: false, policy: EligibilityEnforcementPolicy::STRICT_ASSIGNMENT, auditContext: $auditContext);
        } else {
            $this->em->flush();
        }
    }

    /**
     * Creates a new Mission directly against an already-deployed PlanningVersion (Planning V2
     * Modification mode "add a mission" action) — distinct from MissionService::create(),
     * which always creates a DRAFT unlinked to any version for the pre-deploy authoring flow.
     * Status is ASSIGNED if an instrumentist is given, OPEN otherwise (never DRAFT — this
     * mission is immediately live in an active/published version).
     *
     * $notify — see release() doc.
     *
     * $planningVersion nullable since D-124: a room take-over (ReleasedRoomSlotTakeoverService)
     * reuses the absent surgeon's cancelled Mission's version when one exists, but a room
     * released BEFORE its planning was generated (D-103) has no version to attach to — the
     * Mission is then live without one, exactly like a manually published ad hoc Mission
     * (MissionService::publish()). Every pre-existing caller still passes a version.
     */
    public function createPostDeploy(
        ?PlanningVersion $planningVersion,
        User $actor,
        Hospital $site,
        User $surgeon,
        ?User $instrumentist,
        MissionType $type,
        \DateTimeImmutable $startAt,
        \DateTimeImmutable $endAt,
        bool $notify = true,
        EligibilityEnforcementPolicy $policy = EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
    ): Mission {
        if ($endAt <= $startAt) {
            throw new ConflictHttpException('endAt must be after startAt');
        }

        $mission = new Mission();
        $mission
            ->setPlanningVersion($planningVersion)
            ->setSite($site)
            ->setType($type)
            ->setSchedulePrecision(SchedulePrecision::EXACT)
            ->setSurgeon($surgeon)
            ->setCreatedBy($actor)
            ->setStartAt($startAt)
            ->setEndAt($endAt);

        $payload = [
            'surgeonId'         => $surgeon->getId(),
            'surgeonName'       => $this->displayName($surgeon),
            'instrumentistId'   => $instrumentist?->getId(),
            'instrumentistName' => $instrumentist !== null ? $this->displayName($instrumentist) : null,
            'actorId'           => $actor->getId(),
            'actorName'         => $this->displayName($actor),
        ];

        // D-196 — lock + eligibility + write + flush in one transaction (joins the caller's).
        $this->engagementGuard->transactional(function () use ($mission, $instrumentist, $policy, $actor, $payload): void {
            // D-101 — "ajout post-deploy" is still a real affectation.
            if ($instrumentist !== null) {
                $this->guardEligibility($mission, $instrumentist, $policy);
                $this->assignments->assign($mission, $instrumentist, MissionAssignmentSource::POST_DEPLOY_ADDITION, $actor);
            }
            $mission->setStatus($instrumentist !== null ? MissionStatus::ASSIGNED : MissionStatus::OPEN);

            $this->em->persist($mission);

            $this->audit->record($mission, $actor, AuditEventType::MISSION_ADDED_POST_DEPLOY, $payload);

            $this->em->flush();  // R-05: flush before dispatch
        });

        if (!$notify) {
            return $mission;
        }

        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::ADDED,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));

        return $mission;
    }

    /**
     * D-125 — DRAFT|OPEN(unassigned) → ASSIGNED: "Attribuer directement". The manager and
     * the instrumentist already agreed outside SurgicalHub (phone, WhatsApp, at the OR…), so
     * no acceptance step exists: the Mission is covered immediately. Distinct from assign()
     * (post-deploy reassignment of an existing OPEN/ASSIGNED slot, audited as
     * MISSION_REASSIGNED_POST_DEPLOY) so the audit trail always tells "direct assignment, no
     * acceptance required" apart from a reassignment or a pool claim — and so the
     * notification is a confirmation (MISSION_ASSIGNED_DIRECTLY), never a request.
     *
     * Same pessimistic-lock + refresh discipline as claim(): an OPEN mission may be claimed
     * concurrently from the pool (or by the target of a pending TARGETED request); whichever
     * commits first wins, the other gets a 409 — never a silent overwrite. Eligibility is the
     * canonical STRICT_ASSIGNMENT gate (guardEligibility(), D-101).
     */
    public function assignDirectly(Mission $mission, User $actor, int $instrumentistId): void
    {
        $instrumentist = $this->em->find(User::class, $instrumentistId);
        if ($instrumentist === null) {
            throw new NotFoundHttpException('Instrumentist not found');
        }

        $payload = [];

        $this->em->wrapInTransaction(function () use ($mission, $actor, $instrumentist, &$payload): void {
            if ($mission->getId() !== null) {
                $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($mission);
            }

            $previousStatus = $mission->getStatus();
            $assignable = $previousStatus === MissionStatus::DRAFT
                || ($previousStatus === MissionStatus::OPEN && $mission->getInstrumentist() === null);
            if (!$assignable) {
                throw new ConflictHttpException('Mission must be DRAFT, or OPEN without instrumentist, to be assigned directly');
            }

            $this->guardEligibility($mission, $instrumentist, EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);

            // A DRAFT becomes a published, covered mission right here: its affectation starts now.
            $this->assignments->assign($mission, $instrumentist, MissionAssignmentSource::DIRECT_ASSIGNMENT, $actor);
            $mission->setStatus(MissionStatus::ASSIGNED);
            $this->resetEscalationIfLeavingOpen($mission, $previousStatus);

            $payload = [
                'assignmentMode'     => 'DIRECT',
                'requiresAcceptance' => false,
                'fromStatus'         => $previousStatus->value,
                'instrumentistId'    => $instrumentist->getId(),
                'instrumentistName'  => $this->displayName($instrumentist),
                'actorId'            => $actor->getId(),
                'actorName'          => $this->displayName($actor),
            ];

            $this->audit->record($mission, $actor, AuditEventType::MISSION_ASSIGNED_DIRECTLY, $payload + $this->administrativeCorrectionTrace($mission, $instrumentist));
            $this->priorities?->closeActiveRequests($mission, $actor); // D-177

            $this->em->flush(); // R-05: flush before dispatch
        });

        // Dispatch after transaction commits — R-07
        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId:  $mission->getId(),
            changeType: MissionChangeType::ASSIGNED_DIRECTLY,
            actorId:    $actor->getId(),
            payload:    $payload,
            occurredAt: new \DateTimeImmutable(),
        ));
    }

    /**
     * D-110 (J-14) — marks the current OPEN episode's escalation as sent. Never changes
     * Mission status. Same pessimistic-lock convention as claim()/start(): re-validates
     * "still OPEN AND not yet escalated" AFTER acquiring the lock, so two overlapping
     * command runs (cron + a manual trigger) racing on the same Mission can't both send
     * the escalation — the second one's re-check finds the marker already set and returns
     * false without mutating or auditing anything.
     *
     * Returns true only when THIS call actually won the race and persisted the marker —
     * the caller must only dispatch the notification message when this returns true, and
     * only after this method returns (i.e. after the transaction has committed).
     */
    public function markUncoveredEscalationSent(Mission $mission, User $actor): bool
    {
        $marked = false;

        $this->em->wrapInTransaction(function () use ($mission, $actor, &$marked): void {
            $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
            // D-124 audit — same stale-read hole as claim(): CheckUncoveredEscalationsCommand
            // loads its candidates first, so without this refresh a marker set (or a mission
            // covered) by a concurrent run/request is re-checked as "OPEN, not escalated" and
            // escalated again. Proven by CheckUncoveredEscalationsConcurrencyTest.
            $this->em->refresh($mission);

            if ($mission->getStatus() !== MissionStatus::OPEN || $mission->getUncoveredEscalationSentAt() !== null) {
                return;
            }

            $mission->setUncoveredEscalationSentAt(new \DateTimeImmutable());

            $surgeon = $mission->getSurgeon();
            $site    = $mission->getSite();
            $payload = [
                'startAt'          => $mission->getStartAt()?->format(\DateTimeInterface::ATOM),
                'siteId'           => $site?->getId(),
                'siteName'         => $site?->getName(),
                'surgeonId'        => $surgeon?->getId(),
                'surgeonName'      => $surgeon !== null ? $this->displayName($surgeon) : null,
                'daysUntilMission' => $mission->getStartAt() !== null
                    ? (int) (new \DateTimeImmutable())->diff($mission->getStartAt())->days
                    : null,
                'actorId'          => $actor->getId(),
                'actorName'        => $this->displayName($actor),
            ];

            $this->audit->record($mission, $actor, AuditEventType::MISSION_UNCOVERED_ESCALATION_SENT, $payload);

            $this->em->flush(); // R-05: flush before dispatch

            $marked = true;
        });

        return $marked;
    }

    /**
     * D-101 — single canonical eligibility gate for every assign/reassign/schedule-change/
     * add-mission mutation in this service. `evaluateForReassignment()` always computes
     * every applicable reason (single source of truth, never duplicated); the caller's
     * `$policy` decides which of those reasons actually block the mutation here — never a
     * free-form reasons list invented per call site.
     *
     * D-196 — delegated to InstrumentistEngagementGuard: in the mutation's transaction (every
     * caller runs it inside inLockedChange() or its own transaction), the instrumentist is
     * locked (InstrumentistScheduleLock) and her engagements are re-read under that lock
     * before the write — never a pre-check followed by an independent write.
     */
    /**
     * D-196 (B01-1, 2026-12-09) — an affectation of a NON-affiliated person is only ever accepted
     * as the administrative correction of a mission already over (the guard refuses it on any
     * future slot). It is traced as such in the audit, never silent.
     *
     * @return array<string, mixed>
     */
    private function administrativeCorrectionTrace(Mission $mission, User $instrumentist): array
    {
        $site = $mission->getSite();
        if ($site === null || !MissionEligibilityService::isOver($mission, Clock::get()->now())
            || $this->eligibilityService->hasSiteMembership($instrumentist, $site)) {
            return [];
        }

        return ['administrativeCorrection' => ['kind' => 'PAST_MISSION_NOT_AFFILIATED', 'siteId' => $site->getId()]];
    }

    private function guardEligibility(Mission $mission, User $candidate, EligibilityEnforcementPolicy $policy): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) {
            throw new \LogicException('guardEligibility() must run inside the writing transaction (D-196).');
        }

        $this->engagementGuard->guard($mission, $candidate, $policy);
    }

    /**
     * D-177 — instrumentists holding an active room take-over priority on this mission, read
     * from the database (never the possibly stale in-memory collection).
     *
     * @return list<int>
     */
    private function activePriorityTargets(Mission $mission): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT target_instrumentist_id FROM mission_publication
              WHERE mission_id = ? AND scope = ? AND expires_at IS NOT NULL
                AND declined_at IS NULL AND closed_at IS NULL AND target_instrumentist_id IS NOT NULL',
            [$mission->getId(), PublicationScope::TARGETED->value],
        ));
    }

    /**
     * D-150 — a claim is the acceptance of a nominative offer when an active TARGETED
     * publication addressed to this instrumentist exists (D-125), otherwise a pool claim.
     * Read inside claim()'s lock, from the publications the voter already granted on.
     */
    private function claimSource(Mission $mission, User $instrumentist): MissionAssignmentSource
    {
        foreach ($mission->getPublications() as $publication) {
            if ($publication->isActive()
                && $publication->getScope() === PublicationScope::TARGETED
                && $publication->getTargetInstrumentist()?->getId() === $instrumentist->getId()) {
                return MissionAssignmentSource::OFFER_ACCEPTED;
            }
        }

        return MissionAssignmentSource::POOL_CLAIM;
    }

    /**
     * D-155 — OPEN (commencée, jamais couverte) → ENCODING_IN_PROGRESS : l'activité a réellement
     * eu lieu sans instrumentiste. Le chirurgien de la mission (ou un manager) l'encode ensuite
     * comme une instrumentiste le ferait, sans heures. La mission quitte immédiatement le pool
     * (plus OPEN : ni claim, ni offre, ni affectation). Sous le verrou de la mission, la règle
     * (ExecutedWithoutInstrumentistPolicy) relue contre l'état validé : un claim concurrent
     * l'emporte ou perd, jamais les deux.
     */
    public function declareExecutedWithoutInstrumentist(Mission $mission, User $actor): void
    {
        $this->assignments->inLockedChange($mission, function () use ($mission, $actor): void {
            $now = Clock::get()->now();
            $blocked = ExecutedWithoutInstrumentistPolicy::declarationBlockedReason($mission, $now);
            if ($blocked !== null) {
                throw new ConflictHttpException($blocked);
            }

            $previous = $mission->getStatus();
            $mission->setStatus(MissionStatus::ENCODING_IN_PROGRESS);
            $mission->setEncodingStartedAt($now);
            $mission->setExecutedWithoutInstrumentist($now, $actor);
            $this->resetEscalationIfLeavingOpen($mission, $previous);

            $surgeon = $mission->getSurgeon();
            $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_DECLARED, [
                'previousStatus' => $previous->value,
                'newStatus'      => $mission->getStatus()->value,
                'actorId'        => $actor->getId(),
                'actorName'      => $this->displayName($actor),
                'declaredAs'     => ExecutedWithoutInstrumentistPolicy::isManager($actor) ? 'MANAGER' : 'SURGEON',
                'surgeonId'      => $surgeon?->getId(),
                'surgeonName'    => $surgeon !== null ? $this->displayName($surgeon) : null,
            ]);
            $this->em->flush();
        });
    }

    /**
     * D-155 — correction auditée d'une déclaration erronée (manager, motif obligatoire) :
     * ENCODING_IN_PROGRESS → OPEN, le fait est effacé. Jamais une fois l'encodage soumis,
     * validé ou verrouillé (le renvoyer d'abord en correction). Les interventions et le
     * matériel déjà encodés sont conservés et repris dans l'audit (rien n'est supprimé en
     * silence) ; la mission commencée reste non prenable depuis le pool (D-151).
     */
    public function cancelExecutedWithoutInstrumentistDeclaration(Mission $mission, User $actor, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new UnprocessableEntityHttpException("Indiquez le motif de l'annulation de la déclaration.");
        }

        $this->assignments->inLockedChange($mission, function () use ($mission, $actor, $reason): void {
            $blocked = ExecutedWithoutInstrumentistPolicy::cancellationBlockedReason($mission);
            if ($blocked !== null) {
                throw new ConflictHttpException($blocked);
            }

            $declaredAt = $mission->getExecutedWithoutInstrumentistAt();
            $declaredBy = $mission->getExecutedWithoutInstrumentistBy();
            $previous = $mission->getStatus();
            $mission->setStatus(MissionStatus::OPEN);
            $mission->setExecutedWithoutInstrumentist(null, null);

            $this->audit->record($mission, $actor, AuditEventType::MISSION_EXECUTED_WITHOUT_INSTRUMENTIST_CANCELLED, [
                'previousStatus'      => $previous->value,
                'newStatus'           => $mission->getStatus()->value,
                'reason'              => $reason,
                'actorId'             => $actor->getId(),
                'actorName'           => $this->displayName($actor),
                'declaredAt'          => $declaredAt?->format(\DateTimeInterface::ATOM),
                'declaredById'        => $declaredBy?->getId(),
                'declaredByName'      => $declaredBy !== null ? $this->displayName($declaredBy) : null,
                'interventionCount'   => $mission->getInterventions()->count(),
                'materialLineCount'   => $mission->getMaterialLines()->count(),
            ]);
            $this->em->flush();
        });
    }

    /**
     * D-110 (J-14) — single centralized rule: whenever a Mission truly leaves OPEN (to
     * ASSIGNED or CANCELLED), its uncovered-escalation marker must reset to NULL so a later,
     * genuinely new episode of non-coverage can trigger a fresh escalation instead of being
     * silently suppressed by a marker left over from a previous, already-resolved episode.
     * Called from every status-mutating method in this service (the sole place Mission
     * status is ever written in production, per the D-110 audit) rather than duplicated
     * per-call-site, so a future new transition can't silently forget it. A no-op whenever
     * the previous status wasn't OPEN, or the new status still is (defensive — no current
     * caller hits that case, but the guard costs nothing).
     */
    private function resetEscalationIfLeavingOpen(Mission $mission, MissionStatus $previousStatus): void
    {
        if ($previousStatus === MissionStatus::OPEN && $mission->getStatus() !== MissionStatus::OPEN) {
            $mission->setUncoveredEscalationSentAt(null);
        }
    }

    /** H4 (D-130) — persisted by the caller's own flush, in the same transaction as the mutation. */
    private function withdrawCommunication(Mission $mission, ?User $person, MissionCommunicationWithdrawal $reason, string $role): void
    {
        if ($person !== null && $mission->getId() !== null) {
            $this->communications?->withdraw($mission, $person, $reason, $role);
        }
    }

    /**
     * D-165 — what may change on an IN_PROGRESS mission: its planned times on the same day.
     * Its start, already passed, can only be corrected to another past instant.
     */
    private function guardInProgressReschedule(Mission $mission, ?\DateTimeImmutable $startAt, ?\DateTimeImmutable $endAt, ?Hospital $site, ?MissionType $type): void
    {
        $refuse = static fn (string $what) => new ConflictHttpException(sprintf(
            'Mission #%d en cours : %s. Seuls ses horaires prévus du jour peuvent être corrigés.',
            $mission->getId(), $what,
        ));

        if ($site !== null && $site->getId() !== $mission->getSite()?->getId()) {
            throw $refuse('son site ne peut plus être modifié');
        }
        if ($type !== null && $type !== $mission->getType()) {
            throw $refuse('son type ne peut plus être modifié');
        }
        $day = $mission->getStartAt()?->format('Y-m-d');
        foreach ([$startAt, $endAt] as $instant) {
            if ($instant !== null && $day !== null && $instant->format('Y-m-d') !== $day) {
                throw $refuse('sa date ne peut plus être modifiée');
            }
        }
        if ($startAt !== null && $startAt != $mission->getStartAt() && $startAt > Clock::get()->now()) {
            throw $refuse(sprintf('elle a commencé, son début ne peut pas être reporté à %s', $startAt->format('H:i')));
        }
    }

    private function displayName(User $user): string
    {
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));
        return $name !== '' ? $name : ($user->getEmail() ?? '');
    }
}
