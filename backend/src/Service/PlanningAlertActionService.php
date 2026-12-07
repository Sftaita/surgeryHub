<?php

namespace App\Service;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningAlert;
use App\Entity\User;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\MissionAssignmentEndReason;
use App\Enum\MissionAssignmentSource;
use App\Enum\MissionStatus;
use App\Enum\OpenEpisodeCause;
use App\Message\OpenMissionPoolMessage;
use App\Notification\OpenEpisode;
use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\Availability\InstrumentistScheduleLock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The two manager-facing mutating actions hinted at by PlanningAlert.actions
 * (canReassign/canOpenAsAvailable) in Batch 4 — this is where they actually become real.
 *
 * Both actions follow the same shape: validate the alert is still active and the mission
 * is still mutable, mutate the Mission, then resolve the alert (never delete it). Every
 * mutation is paired with an AuditEvent — there is no silent mission change anywhere in
 * this class.
 */
class PlanningAlertActionService
{
    /** A mission past this point is someone else's responsibility now — never auto-changed. */
    private const LOCKED_MISSION_STATUSES = [
        MissionStatus::SUBMITTED,
        MissionStatus::VALIDATED,
        MissionStatus::CLOSED,
    ];

    /** D-150 — writer of the instrumentist (and affectation history) of a published mission. */
    private readonly MissionAssignmentService $assignments;

    public function __construct(
        private readonly EntityManagerInterface    $em,
        private readonly PlanningAlertService      $alertService,
        private readonly MissionPostDeployService  $missionPostDeployService,
        private readonly PlanningConflictDetectionService $conflictDetection,
        private readonly MessageBusInterface $bus,
        ?MissionAssignmentService $assignments = null,
        // D-152 — optional only so plain unit tests can build the service; always autowired.
        ?MissionEligibilityService $eligibility = null,
        // D-177 — a room take-over mission reopened here stays reachable (active POOL).
        private readonly ?RoomTakeoverPriorityService $priorities = null,
        // D-181 — changing the instrumentist of a published mission; always autowired.
        private readonly ?MissionReassignmentService $reassignments = null,
        // D-196 — lock + eligibility re-read in the writing transaction; always autowired.
        ?InstrumentistEngagementGuard $engagementGuard = null,
    ) {
        // D-150 — always autowired; a plain unit test that omits it still gets the real writer.
        $this->assignments = $assignments ?? new MissionAssignmentService($em);
        $eligibilityService = $eligibility ?? new MissionEligibilityService($em);
        $this->eligibility = $eligibilityService;
        $this->engagementGuard = $engagementGuard
            ?? new InstrumentistEngagementGuard($em, $eligibilityService, new InstrumentistScheduleLock($em));
    }

    private readonly InstrumentistEngagementGuard $engagementGuard;

    private readonly MissionEligibilityService $eligibility;

    /** @return array{mission: Mission, alert: PlanningAlert} */
    public function reassign(PlanningAlert $alert, int $instrumentistId, ?User $actor, ?string $note): array
    {
        $this->assertAlertActive($alert);
        $mission = $alert->getMission();
        $this->assertMissionMutable($mission);

        $instrumentist = $this->em->find(User::class, $instrumentistId);
        if ($instrumentist === null) {
            throw new NotFoundHttpException('Instrumentiste introuvable.');
        }

        $this->assertEligible($mission, $instrumentist);


        if ($this->reassignments !== null && $actor !== null && $mission->getInstrumentist() !== null
            && in_array($mission->getStatus(), MissionReassignmentPolicy::REASSIGNABLE_STATUSES, true)) {
            // D-181 — a published mission changing hands (ASSIGNED, or already started): the same
            // operation as « Changer d'instrumentiste » — status kept, encoded data protected,
            // audit, and the three people concerned told. The access decision is the caller's
            // (PlanningVoter::PLANNING_MANAGE). The alert note stays internal (audit only).
            $this->reassignments->reassign($actor, [[
                'missionId'       => $mission->getId(),
                'instrumentistId' => $instrumentistId,
            ]], $note, static fn (): bool => true, throwOnFailure: true);
        } elseif (in_array($mission->getStatus(), [MissionStatus::OPEN, MissionStatus::ASSIGNED], true)) {
            // Post-deploy: delegate to MissionPostDeployService so R-04/R-05/R-07 are enforced
            // (audit event + flush before dispatch + MissionLifecycleChangedMessage).
            if ($actor === null) {
                throw new \LogicException('Actor must not be null for post-deploy mission mutation');
            }
            $this->missionPostDeployService->assign($mission, $actor, $instrumentistId);
        } elseif ($mission->getStatus() === MissionStatus::DRAFT) {
            // DRAFT — pre-deploy setup: only the instrumentist changes. D-156 lot 1 — the status
            // used to be flipped to ASSIGNED here, which published the mission silently (no
            // publication, no audit, no notification, D-056 bypassed) while its draft version
            // was not deployed. A DRAFT stays DRAFT; deploy() or the dispatch publish it.
            // D-196 — a DRAFT is an engagement too: locked, re-read and written in one transaction.
            $this->engagementGuard->transactional(function () use ($mission, $instrumentist): void {
                $this->guardLocked($mission, $instrumentist);
                $mission->setInstrumentist($instrumentist);
                $this->em->flush();
            });
        } else {
            // D-150 — the other non-locked statuses (DECLARED, IN_PROGRESS, ENCODING_IN_PROGRESS,
            // CANCELLED, REJECTED) keep their existing behaviour, but the mission is published:
            // its affectation history follows, under the mission lock.
            $this->assignments->inLockedChange($mission, function () use ($mission, $instrumentist, $actor): void {
                $this->guardLocked($mission, $instrumentist); // D-196
                $this->assignments->assign($mission, $instrumentist, MissionAssignmentSource::MANAGER_ASSIGNMENT, $actor);
                $mission->setStatus(MissionStatus::ASSIGNED);
                $this->em->flush();
            });
        }

        $resolvedNote = $note ?? sprintf('Réassigné à %s.', $instrumentist->getEmail());
        $this->alertService->resolve($alert, $actor, $resolvedNote);

        // H5b (D-132) — the former direct in-app PLANNING_ALERT_REASSIGNED_AWAY / _TO rows are
        // gone: post-deploy, MissionPostDeployService::assign() already tells both instrumentists
        // through the dispatcher (lifecycle, traced, no duplicate); on a DRAFT, nobody is told
        // (a DRAFT is never communicated — D-127).

        return ['mission' => $mission, 'alert' => $alert];
    }

    /** @return array{mission: Mission, alert: PlanningAlert} */
    public function openAsAvailable(PlanningAlert $alert, ?User $actor, ?string $note): array
    {
        $this->assertAlertActive($alert);
        $mission = $alert->getMission();
        $this->assertMissionMutable($mission);
        $alreadyOpen = $mission->getStatus() === MissionStatus::OPEN && $mission->getInstrumentist() === null;

        if ($mission->getStatus() === MissionStatus::ASSIGNED) {
            // Post-deploy: delegate so audit + flush + MissionLifecycleChangedMessage are emitted.
            if ($actor === null) {
                throw new \LogicException('Actor must not be null for post-deploy mission mutation');
            }
            $this->missionPostDeployService->release($mission, $actor);
        } elseif ($mission->getStatus() === MissionStatus::DRAFT) {
            // DRAFT — pre-deploy setup: the slot is simply left without instrumentist, still
            // DRAFT (D-156 lot 1, same reason as reassign() above): it is deployed as OPEN.
            $mission->setInstrumentist(null);
        } elseif ($mission->getStatus() !== MissionStatus::OPEN) {
            // D-150 — same as reassign(): published non-locked statuses keep their behaviour,
            // the affectation history follows, under the mission lock.
            $this->assignments->inLockedChange($mission, function () use ($mission, $actor): void {
                $this->assignments->unassign($mission, MissionAssignmentEndReason::RELEASED, $actor);
                $mission->setStatus(MissionStatus::OPEN);
                $this->priorities?->reopenToPool($mission, $actor); // D-177 — room take-over missions only
                $this->em->flush();
            });
        }
        // OPEN → already in the target state; no mutation needed.
        // ASSIGNED → the RELEASED lifecycle message solicits the pool (OpenMissionPoolNotifier).

        $resolvedNote = $note ?? 'Mission ouverte au pool des missions disponibles.';
        $this->alertService->resolve($alert, $actor, $resolvedNote);

        // H3 (D-129) — « ouvrir au pool » on a mission that was already OPEN (e.g. left out of
        // the pool at deployment) used to change nothing: nobody was told. The manager's
        // explicit decision now solicits the eligible pool, through the single entry point,
        // after the alert resolution is flushed. Idempotent: an alert is resolved once.
        if ($alreadyOpen && $mission->getId() !== null) {
            $this->bus->dispatch(OpenMissionPoolMessage::of([OpenEpisode::forTransition(
                $mission->getId(), OpenEpisodeCause::OPENED_FROM_ALERT, new \DateTimeImmutable(), actorId: $actor?->getId(),
            )]));
        }

        return ['mission' => $mission, 'alert' => $alert];
    }

    // D-102 (Lot 2): findEligibleInstrumentists() removed — was a third, independent
    // duplicate of the eligible-candidates-list logic (silently pre-filtered ineligible
    // candidates, unlike MissionEligibilityService::evaluateAllCandidates()).
    // PlanningAlertController::eligibleInstrumentists() now calls the canonical service
    // directly. isAbsentDuring()/hasConflict() below remain — still used by
    // assertEligible() at mutation time (reassign()).

    // ── Guards ────────────────────────────────────────────────────────────────

    private function assertAlertActive(PlanningAlert $alert): void
    {
        if (!$alert->isOpenOrAcknowledged()) {
            throw new ConflictHttpException(sprintf(
                "Cette action nécessite une alerte active (OPEN/ACKNOWLEDGED) — statut actuel : %s.",
                $alert->getStatus()->value,
            ));
        }
    }

    private function assertMissionMutable(Mission $mission): void
    {
        if (in_array($mission->getStatus(), self::LOCKED_MISSION_STATUSES, true)) {
            throw new ConflictHttpException(sprintf(
                "Impossible de modifier une mission %s.",
                $mission->getStatus()->value,
            ));
        }
    }

    /**
     * D-196 — no parallel engine any more: the rules are MissionEligibilityService's
     * (evaluateForReassignment(), STRICT_ASSIGNMENT — affiliation for everyone, absence,
     * engagements on every site, surgeon exclusions), only the 422 messages are this
     * endpoint's. Fast pre-check; the write paths re-check under the instrumentist's lock.
     */
    private function assertEligible(Mission $mission, User $instrumentist): void
    {
        if (!in_array('ROLE_INSTRUMENTIST', $instrumentist->getRoles(), true)) {
            throw new UnprocessableEntityHttpException("L'utilisateur sélectionné n'est pas instrumentiste.");
        }

        $this->refuse(InstrumentistEngagementGuard::blockingUnder(
            $this->eligibility->evaluateForReassignment($mission, $instrumentist),
            EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        ));
    }

    /** D-196 — under the instrumentist's lock, in the writing transaction. */
    private function guardLocked(Mission $mission, User $instrumentist): void
    {
        $this->refuse(InstrumentistEngagementGuard::blockingUnder(
            $this->engagementGuard->evaluateLocked($mission, $instrumentist),
            EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        ));
    }

    /** @param EligibilityReason[] $blocking */
    private function refuse(array $blocking): void
    {
        if ($blocking === []) {
            return;
        }

        throw new UnprocessableEntityHttpException(match ($blocking[0]) {
            EligibilityReason::INACTIVE                => "L'instrumentiste sélectionné est inactif.",
            EligibilityReason::NO_SITE_MEMBERSHIP      => "L'instrumentiste n'est pas affilié au site de cette mission.",
            EligibilityReason::ABSENT                  => "L'instrumentiste est absent durant cette mission.",
            EligibilityReason::SCHEDULE_CONFLICT       => "L'instrumentiste a déjà une mission en conflit sur ce créneau.",
            EligibilityReason::SURGEON_INCOMPATIBILITY => "Cet instrumentiste est incompatible avec le chirurgien de cette mission.",
            EligibilityReason::REFUSED_FOR_MISSION     => "Le chirurgien a refusé cette affectation pour cette mission.",
            default                                    => sprintf("L'instrumentiste n'est pas disponible pour cette mission (%s).", $blocking[0]->label()),
        });
    }
}
