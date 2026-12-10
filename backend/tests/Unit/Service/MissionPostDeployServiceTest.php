<?php

namespace App\Tests\Unit\Service;

use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Clock;
use App\Dto\EligibilityResult;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\MissionChangeType;
use App\Enum\MissionStatus;
use App\Message\MissionLifecycleChangedMessage;
use App\Service\AuditService;
use App\Service\MissionEligibilityService;
use App\Service\MissionPostDeployService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class MissionPostDeployServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject    $em;
    private MessageBusInterface&MockObject       $bus;
    private AuditService&MockObject              $audit;
    private MissionEligibilityService&MockObject $eligibilityService;
    private MissionPostDeployService             $service;

    protected function setUp(): void
    {
        $this->em                 = $this->createMock(EntityManagerInterface::class);
        // D-196 — mutations run inside their transaction (InstrumentistScheduleLock / guard).
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $this->em->method('getConnection')->willReturn($connection);
        $this->bus                = $this->createMock(MessageBusInterface::class);
        $this->audit              = $this->createMock(AuditService::class);
        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);

        $this->bus->method('dispatch')->willReturnCallback(
            fn (object $msg) => new Envelope($msg),
        );

        // Default: any evaluate() call returns eligible
        $this->eligibilityService->method('evaluate')
            ->willReturnCallback(fn (Mission $m, User $u) => new EligibilityResult($u, []));

        // D-101 — assign()/reassign()/updateSchedule() now revalidate via
        // evaluateForReassignment(); default eligible, same as evaluate() above.
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturnCallback(fn (Mission $m, User $u, ?int $excludeId = null) => new EligibilityResult($u, []));

        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private static int $nextId = 1;

    private function setId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setAccessible(true);
        $ref->setValue($entity, $id);
    }

    private function makeActor(string $firstname = 'Manager', string $lastname = 'Test'): User
    {
        $u = new User();
        $u->setEmail('manager@test.com');
        $u->setFirstname($firstname);
        $u->setLastname($lastname);
        $this->setId($u, self::$nextId++);
        return $u;
    }

    private function makeInstrumentist(string $firstname = 'Ole', string $lastname = 'Salve'): User
    {
        $u = new User();
        $u->setEmail('instrumentist@test.com');
        $u->setFirstname($firstname);
        $u->setLastname($lastname);
        $this->setId($u, self::$nextId++);
        return $u;
    }

    private function makeMission(MissionStatus $status, ?User $instrumentist = null): Mission
    {
        $m = new Mission();
        $m->setStatus($status);
        if ($instrumentist !== null) {
            $m->setInstrumentist($instrumentist);
        }
        $this->setId($m, self::$nextId++);
        return $m;
    }

    // ── restoreAfterCancellation() — H3 (D-129) ───────────────────────────────

    public function test_restore_as_open_solicits_the_pool_through_the_single_entry_point(): void
    {
        $mission = $this->makeMission(MissionStatus::CANCELLED);
        $actor   = $this->makeActor();
        $sent    = [];
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->bus->method('dispatch')->willReturnCallback(function (object $m) use (&$sent) { $sent[] = $m; return new Envelope($m); });
        $service = new MissionPostDeployService($this->em, $this->bus, $this->audit, $this->eligibilityService);

        $service->restoreAfterCancellation($mission, $actor, null, causedByAbsenceId: 42);

        self::assertSame(MissionStatus::OPEN, $mission->getStatus());
        $pool = array_values(array_filter($sent, static fn ($m) => $m instanceof \App\Message\OpenMissionPoolMessage));
        self::assertCount(1, $pool, 'even with notify=false: a real opening always reaches the pool');
        $episode = $pool[0]->toEpisodes()[0];
        self::assertSame($mission->getId(), $episode->missionId);
        self::assertSame(\App\Enum\OpenEpisodeCause::RESTORED_AFTER_ABSENCE, $episode->cause);
    }

    public function test_restore_as_assigned_never_solicits_the_pool(): void
    {
        $mission = $this->makeMission(MissionStatus::CANCELLED);
        $instr   = $this->makeInstrumentist();
        $this->em->method('find')->willReturn($instr);
        $sent    = [];
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->bus->method('dispatch')->willReturnCallback(function (object $m) use (&$sent) { $sent[] = $m; return new Envelope($m); });
        $service = new MissionPostDeployService($this->em, $this->bus, $this->audit, $this->eligibilityService);

        $service->restoreAfterCancellation($mission, $this->makeActor(), $instr->getId(), causedByAbsenceId: 42);

        self::assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
        self::assertSame([], array_filter($sent, static fn ($m) => $m instanceof \App\Message\OpenMissionPoolMessage));
    }

    // ── release() ─────────────────────────────────────────────────────────────

    public function test_release_transitions_status_to_open(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->expects($this->once())->method('flush');

        $this->service->release($mission, $actor);

        $this->assertSame(MissionStatus::OPEN, $mission->getStatus());
    }

    public function test_release_clears_instrumentist_reference(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->method('flush');

        $this->service->release($mission, $actor);

        $this->assertNull($mission->getInstrumentist());
    }

    public function test_release_creates_audit_event_with_instrumentist_snapshot(): void
    {
        $instrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor('Jean', 'Manager');

        $this->em->method('flush');

        $this->audit
            ->expects($this->once())
            ->method('record')
            ->with(
                $this->identicalTo($mission),
                $this->identicalTo($actor),
                AuditEventType::MISSION_RELEASED_TO_POOL,
                $this->callback(function (array $payload): bool {
                    return $payload['fromInstrumentistName'] === 'Ole Salve'
                        && $payload['actorName'] === 'Jean Manager';
                }),
            );

        $this->service->release($mission, $actor);
    }

    public function test_release_flushes_before_dispatch(): void
    {
        $callOrder     = [];
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->expects($this->once())->method('flush')
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'flush';
            });

        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$callOrder): Envelope {
                $callOrder[] = 'dispatch';
                return new Envelope($msg);
            });

        $this->service->release($mission, $actor);

        $this->assertSame(['flush', 'dispatch'], $callOrder, 'R-05: flush must happen before dispatch');
    }

    public function test_release_dispatches_lifecycle_message_with_released_change_type(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->method('flush');

        $dispatched = null;
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$dispatched): Envelope {
                $dispatched = $msg;
                return new Envelope($msg);
            });

        $this->service->release($mission, $actor);

        $this->assertInstanceOf(MissionLifecycleChangedMessage::class, $dispatched);
        $this->assertSame(MissionChangeType::RELEASED, $dispatched->changeType);
    }

    public function test_release_on_non_assigned_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Mission must be ASSIGNED to release');

        $this->service->release($mission, $actor);
    }

    // ── cancel() ──────────────────────────────────────────────────────────────

    public function test_cancel_transitions_status_to_cancelled(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        $this->em->expects($this->once())->method('flush');

        $this->service->cancel($mission, $actor);

        $this->assertSame(MissionStatus::CANCELLED, $mission->getStatus());
    }

    public function test_cancel_creates_audit_event_with_reason(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        $this->em->method('flush');

        $this->audit
            ->expects($this->once())
            ->method('record')
            ->with(
                $this->identicalTo($mission),
                $this->identicalTo($actor),
                AuditEventType::MISSION_CANCELLED_POST_DEPLOY,
                $this->callback(fn (array $p): bool => $p['reason'] === 'Chirurgien absent'),
            );

        $this->service->cancel($mission, $actor, 'Chirurgien absent');
    }

    public function test_cancel_creates_audit_event_with_null_reason_when_omitted(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        $this->em->method('flush');

        $this->audit
            ->expects($this->once())
            ->method('record')
            ->with(
                $this->anything(),
                $this->anything(),
                $this->anything(),
                $this->callback(fn (array $p): bool => array_key_exists('reason', $p) && $p['reason'] === null),
            );

        $this->service->cancel($mission, $actor, null);
    }

    public function test_cancel_dispatches_lifecycle_message_with_cancelled_change_type(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        $this->em->method('flush');

        $dispatched = null;
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$dispatched): Envelope {
                $dispatched = $msg;
                return new Envelope($msg);
            });

        $this->service->cancel($mission, $actor);

        $this->assertInstanceOf(MissionLifecycleChangedMessage::class, $dispatched);
        $this->assertSame(MissionChangeType::CANCELLED, $dispatched->changeType);
    }

    /**
     * D-090: DRAFT is now accepted (PlanningDraftRevalidationService neutralizes a DRAFT
     * mission whose surgeon is absent, right before deploy() publishes it) — see
     * test_cancel_on_submitted_mission_throws_conflict below for the guard's remaining edge.
     */
    public function test_cancel_on_draft_mission_transitions_to_cancelled(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::DRAFT, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->expects($this->once())->method('flush');

        $this->service->cancel($mission, $actor, 'Chirurgien absent — revalidation au déploiement');

        $this->assertSame(MissionStatus::CANCELLED, $mission->getStatus());
        $this->assertNull($mission->getInstrumentist(), 'A cancelled mission must have no assignee.');
    }

    /**
     * REGRESSION guard: cancel() originally only accepted OPEN, then ASSIGNED
     * (AbsenceMissionReactionService — surgeon absence cancels a mission that may already
     * have an instrumentist), then DRAFT (D-090, above). Non-cancellable statuses
     * (SUBMITTED/VALIDATED/CLOSED/IN_PROGRESS/CANCELLED/REJECTED/DECLARED) must still be
     * rejected — only DRAFT, OPEN and ASSIGNED are in the allowlist.
     */
    public function test_cancel_on_submitted_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::SUBMITTED);
        $actor   = $this->makeActor();

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Mission must be DRAFT, OPEN or ASSIGNED to cancel');

        $this->service->cancel($mission, $actor);
    }
    public function test_cancel_on_assigned_mission_transitions_to_cancelled_and_clears_instrumentist(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->expects($this->once())->method('flush');

        $this->service->cancel($mission, $actor, 'Absence chirurgien');

        $this->assertSame(MissionStatus::CANCELLED, $mission->getStatus());
        $this->assertNull($mission->getInstrumentist(), 'A cancelled mission must have no assignee.');
    }

    public function test_cancel_on_assigned_mission_audits_the_removed_instrumentist(): void
    {
        $instrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->method('flush');

        $this->audit
            ->expects($this->once())
            ->method('record')
            ->with(
                $this->identicalTo($mission),
                $this->identicalTo($actor),
                AuditEventType::MISSION_CANCELLED_POST_DEPLOY,
                $this->callback(fn (array $p): bool =>
                    $p['fromInstrumentistId'] === $instrumentist->getId()
                    && $p['fromInstrumentistName'] === 'Ole Salve'
                ),
            );

        $this->service->cancel($mission, $actor, 'Absence chirurgien');
    }

    public function test_cancel_flushes_before_dispatch(): void
    {
        $callOrder = [];
        $mission   = $this->makeMission(MissionStatus::OPEN);
        $actor     = $this->makeActor();

        $this->em->expects($this->once())->method('flush')
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'flush';
            });

        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$callOrder): Envelope {
                $callOrder[] = 'dispatch';
                return new Envelope($msg);
            });

        $this->service->cancel($mission, $actor);

        $this->assertSame(['flush', 'dispatch'], $callOrder, 'R-05: flush must happen before dispatch');
    }

    // ── reassign() ────────────────────────────────────────────────────────────

    public function test_reassign_updates_instrumentist(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Jean', 'Martin');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $this->service->reassign($mission, $actor, 99);

        $this->assertSame($toInstrumentist, $mission->getInstrumentist());
    }

    public function test_reassign_status_stays_assigned(): void
    {
        $fromInstrumentist = $this->makeInstrumentist();
        $toInstrumentist   = $this->makeInstrumentist('Jean', 'Martin');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $this->service->reassign($mission, $actor, 99);

        $this->assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
    }

    public function test_reassign_creates_audit_event_with_from_and_to_snapshots(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Jean', 'Martin');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $this->audit
            ->expects($this->once())
            ->method('record')
            ->with(
                $this->anything(),
                $this->anything(),
                AuditEventType::MISSION_REASSIGNED_POST_DEPLOY,
                $this->callback(function (array $p): bool {
                    return $p['fromInstrumentistName'] === 'Ole Salve'
                        && $p['toInstrumentistName'] === 'Jean Martin';
                }),
            );

        $this->service->reassign($mission, $actor, 99);
    }

    public function test_reassign_on_non_assigned_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        // D-181 — explicit, coded refusal (still a 409 ConflictHttpException).
        try {
            $this->service->reassign($mission, $actor, 99);
            $this->fail('Expected a conflict');
        } catch (\App\Exception\MissionReassignmentException $e) {
            $this->assertInstanceOf(ConflictHttpException::class, $e);
            $this->assertSame(\App\Service\MissionReassignmentPolicy::NOT_REASSIGNABLE, $e->getErrorCode());
        }
    }

    /** D-101 — reassign() must never place an ineligible instrumentist on a mission. */
    public function test_reassign_throws_ineligible_exception_and_does_not_mutate(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Sophie', 'Collette');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('find')->willReturn($toInstrumentist);
        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($toInstrumentist, [EligibilityReason::ABSENT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        try {
            $this->service->reassign($mission, $actor, 99);
            $this->fail('Expected InstrumentistIneligibleException');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            $this->assertSame([EligibilityReason::ABSENT], $e->getReasons());
        }

        $this->assertSame($fromInstrumentist, $mission->getInstrumentist(), 'instrumentist must be unchanged');
    }

    /**
     * D-196 Révision 1 (2026-12-08, revises D-091/D-052) — PLANNING_MODIFICATION now blocks
     * SCHEDULE_CONFLICT too: a future double-booking is refused on every path.
     */
    public function test_reassign_with_planning_modification_policy_blocks_schedule_conflict(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Perrine', 'Pineux');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('find')->willReturn($toInstrumentist);
        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($toInstrumentist, [EligibilityReason::SCHEDULE_CONFLICT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        try {
            $this->service->reassign($mission, $actor, 99, policy: EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
            $this->fail('Expected InstrumentistIneligibleException');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            $this->assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }

        $this->assertSame($fromInstrumentist, $mission->getInstrumentist(), 'instrumentist must be unchanged');
    }

    /**
     * D-101 — PLANNING_MODIFICATION policy still blocks ABSENT: no legitimate scenario
     * exists for a manager to consciously override someone's declared absence, unlike a
     * schedule conflict.
     */
    public function test_reassign_with_planning_modification_policy_still_blocks_absent(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Sophie', 'Collette');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('find')->willReturn($toInstrumentist);
        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($toInstrumentist, [EligibilityReason::ABSENT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        try {
            $this->service->reassign($mission, $actor, 99, policy: EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
            $this->fail('Expected InstrumentistIneligibleException');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            $this->assertSame([EligibilityReason::ABSENT], $e->getReasons());
        }

        $this->assertSame($fromInstrumentist, $mission->getInstrumentist(), 'instrumentist must be unchanged');
    }

    /** D-101 — PLANNING_MODIFICATION policy still blocks INACTIVE (deactivated account). */
    public function test_reassign_with_planning_modification_policy_still_blocks_inactive(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Marc', 'Petit');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('find')->willReturn($toInstrumentist);
        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($toInstrumentist, [EligibilityReason::INACTIVE]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        $this->expectException(\App\Exception\InstrumentistIneligibleException::class);

        $this->service->reassign($mission, $actor, 99, policy: EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
    }

    public function test_reassign_dispatches_lifecycle_message_with_reassigned_change_type(): void
    {
        $fromInstrumentist = $this->makeInstrumentist();
        $toInstrumentist   = $this->makeInstrumentist('Jean', 'Martin');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $dispatched = null;
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$dispatched): Envelope {
                $dispatched = $msg;
                return new Envelope($msg);
            });

        $this->service->reassign($mission, $actor, 99);

        $this->assertInstanceOf(MissionLifecycleChangedMessage::class, $dispatched);
        $this->assertSame(MissionChangeType::REASSIGNED, $dispatched->changeType);
    }

    // ── assign() — alert-triggered manager assignment ─────────────────────────

    public function test_assign_on_open_mission_transitions_to_assigned(): void
    {
        $toInstrumentist = $this->makeInstrumentist('Jean', 'Martin');
        $mission         = $this->makeMission(MissionStatus::OPEN);
        $actor           = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $this->service->assign($mission, $actor, 99);

        $this->assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
        $this->assertSame($toInstrumentist, $mission->getInstrumentist());
    }

    public function test_assign_on_assigned_mission_keeps_assigned_status(): void
    {
        $fromInstrumentist = $this->makeInstrumentist('Ole', 'Salve');
        $toInstrumentist   = $this->makeInstrumentist('Jean', 'Martin');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $this->service->assign($mission, $actor, 99);

        $this->assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
        $this->assertSame($toInstrumentist, $mission->getInstrumentist());
    }

    public function test_assign_creates_audit_event_with_reassigned_type(): void
    {
        $toInstrumentist = $this->makeInstrumentist('Jean', 'Martin');
        $mission         = $this->makeMission(MissionStatus::OPEN);
        $actor           = $this->makeActor('Alice', 'Manager');

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $this->audit->expects($this->once())->method('record')
            ->with(
                $this->identicalTo($mission),
                $this->identicalTo($actor),
                AuditEventType::MISSION_REASSIGNED_POST_DEPLOY,
                $this->callback(fn (array $p): bool =>
                    $p['toInstrumentistName'] === 'Jean Martin'
                    && $p['actorName'] === 'Alice Manager'
                ),
            );

        $this->service->assign($mission, $actor, 99);
    }

    public function test_assign_flushes_before_dispatch(): void
    {
        $callOrder       = [];
        $toInstrumentist = $this->makeInstrumentist();
        $mission         = $this->makeMission(MissionStatus::OPEN);
        $actor           = $this->makeActor();

        $this->em->expects($this->once())->method('flush')
            ->willReturnCallback(static function () use (&$callOrder): void {
                $callOrder[] = 'flush';
            });

        $this->em->method('find')->willReturn($toInstrumentist);

        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$callOrder): Envelope {
                $callOrder[] = 'dispatch';
                return new Envelope($msg);
            });

        $this->service->assign($mission, $actor, 99);

        $this->assertSame(['flush', 'dispatch'], $callOrder, 'R-05: flush must happen before dispatch');
    }

    public function test_assign_dispatches_lifecycle_message_with_reassigned_change_type(): void
    {
        $toInstrumentist = $this->makeInstrumentist();
        $mission         = $this->makeMission(MissionStatus::OPEN);
        $actor           = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);

        $dispatched = null;
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$dispatched): Envelope {
                $dispatched = $msg;
                return new Envelope($msg);
            });

        $this->service->assign($mission, $actor, 99);

        $this->assertInstanceOf(MissionLifecycleChangedMessage::class, $dispatched);
        $this->assertSame(MissionChangeType::REASSIGNED, $dispatched->changeType);
    }

    public function test_assign_on_non_mutable_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::CANCELLED);
        $actor   = $this->makeActor();

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Mission must be OPEN or ASSIGNED to assign');

        $this->service->assign($mission, $actor, 99);
    }

    /** D-101 — assign() must never place an ineligible instrumentist on a mission. */
    public function test_assign_throws_ineligible_exception_and_does_not_mutate(): void
    {
        $candidate = $this->makeInstrumentist('Sophie', 'Collette');
        $mission   = $this->makeMission(MissionStatus::OPEN);
        $actor     = $this->makeActor();

        $this->em->method('find')->willReturn($candidate);
        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($candidate, [EligibilityReason::SCHEDULE_CONFLICT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        try {
            $this->service->assign($mission, $actor, 99);
            $this->fail('Expected InstrumentistIneligibleException');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            $this->assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }

        $this->assertNull($mission->getInstrumentist(), 'instrumentist must be unchanged');
        $this->assertSame(MissionStatus::OPEN, $mission->getStatus());
    }

    // ── claim() ───────────────────────────────────────────────────────────────

    public function test_claim_succeeds_when_eligible(): void
    {
        $actor   = $this->makeInstrumentist();
        $mission = $this->makeMission(MissionStatus::OPEN);

        $this->eligibilityService->method('evaluate')
            ->willReturn(new EligibilityResult($actor, []));

        $this->em->method('wrapInTransaction')
            ->willReturnCallback(function (callable $fn): void {
                $fn();
            });
        $this->em->method('lock');
        $this->em->method('getRepository')
            ->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));
        $this->em->method('persist');
        $this->em->method('flush');

        // Must not throw
        $this->service->claim($mission, $actor);

        $this->assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
        $this->assertSame($actor, $mission->getInstrumentist());
    }

    public function test_claim_throws_conflict_when_ineligible_absent(): void
    {
        $actor   = $this->makeInstrumentist();
        $mission = $this->makeMission(MissionStatus::OPEN);

        // Re-create mock to override setUp() default (which returns eligible)
        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluate')
            ->willReturn(new EligibilityResult($actor, [EligibilityReason::ABSENT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Not eligible to claim this mission');

        $this->service->claim($mission, $actor);
    }

    public function test_claim_throws_conflict_when_no_site_membership(): void
    {
        $actor   = $this->makeInstrumentist();
        $mission = $this->makeMission(MissionStatus::OPEN);

        // Re-create mock to override setUp() default (which returns eligible)
        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluate')
            ->willReturn(new EligibilityResult($actor, [EligibilityReason::NO_SITE_MEMBERSHIP]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Not eligible to claim this mission');

        $this->service->claim($mission, $actor);
    }

    public function test_claim_checks_eligibility_before_acquiring_lock(): void
    {
        $actor   = $this->makeInstrumentist();
        $mission = $this->makeMission(MissionStatus::OPEN);

        $callOrder = [];

        $this->eligibilityService->method('evaluate')
            ->willReturnCallback(function () use (&$callOrder, $actor): EligibilityResult {
                $callOrder[] = 'evaluate';
                return new EligibilityResult($actor, []);
            });

        $this->em->method('wrapInTransaction')
            ->willReturnCallback(function (callable $fn) use (&$callOrder): void {
                $callOrder[] = 'lock';
                $fn();
            });
        $this->em->method('lock');
        $this->em->method('getRepository')
            ->willReturn($this->createMock(\Doctrine\ORM\EntityRepository::class));
        $this->em->method('persist');
        $this->em->method('flush');

        $this->service->claim($mission, $actor);

        // D-196 — a fast pre-check before any lock, then the AUTHORITATIVE check re-read under
        // the instrumentist's schedule lock, inside the claim's transaction.
        $this->assertSame(['evaluate', 'lock', 'evaluate'], $callOrder,
            'Eligibility is pre-checked before the lock and re-checked under it, in the transaction.'
        );
    }

    // ── notify=false (Planning V2 Modification mode batch apply) ────────────────

    public function test_release_with_notify_false_skips_dispatch_but_still_mutates_and_audits(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $actor         = $this->makeActor();

        $this->em->expects($this->once())->method('flush');
        $this->audit->expects($this->once())->method('record');
        $this->bus->expects($this->never())->method('dispatch');

        $this->service->release($mission, $actor, notify: false);

        $this->assertSame(MissionStatus::OPEN, $mission->getStatus());
    }

    public function test_cancel_with_notify_false_skips_dispatch_but_still_mutates(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $actor   = $this->makeActor();

        $this->em->method('flush');
        $this->bus->expects($this->never())->method('dispatch');

        $this->service->cancel($mission, $actor, notify: false);

        $this->assertSame(MissionStatus::CANCELLED, $mission->getStatus());
    }

    public function test_reassign_with_notify_false_skips_dispatch_but_still_mutates(): void
    {
        $fromInstrumentist = $this->makeInstrumentist();
        $toInstrumentist   = $this->makeInstrumentist('Jean', 'Martin');
        $mission           = $this->makeMission(MissionStatus::ASSIGNED, $fromInstrumentist);
        $actor             = $this->makeActor();

        $this->em->method('flush');
        $this->em->method('find')->willReturn($toInstrumentist);
        $this->bus->expects($this->never())->method('dispatch');

        $this->service->reassign($mission, $actor, 99, notify: false);

        $this->assertSame($toInstrumentist, $mission->getInstrumentist());
    }

    // ── updateSchedule() ──────────────────────────────────────────────────────

    public function test_update_schedule_changes_start_and_end_time(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED, $this->makeInstrumentist());
        $mission->setStartAt(new \DateTimeImmutable('2026-09-15 08:00:00'));
        $mission->setEndAt(new \DateTimeImmutable('2026-09-15 09:00:00'));
        $actor = $this->makeActor();

        $this->em->method('flush');

        $newStart = new \DateTimeImmutable('2026-09-15 10:00:00');
        $newEnd   = new \DateTimeImmutable('2026-09-15 11:00:00');
        $this->service->updateSchedule($mission, $actor, $newStart, $newEnd, null, null);

        $this->assertEquals($newStart, $mission->getStartAt());
        $this->assertEquals($newEnd, $mission->getEndAt());
    }

    public function test_update_schedule_creates_time_changed_audit_event(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $mission->setStartAt(new \DateTimeImmutable('2026-09-15 08:00:00'));
        $mission->setEndAt(new \DateTimeImmutable('2026-09-15 09:00:00'));
        $actor = $this->makeActor();

        $this->em->method('flush');

        $this->audit->expects($this->once())->method('record')
            ->with($this->anything(), $this->anything(), AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY, $this->anything());

        $this->service->updateSchedule(
            $mission, $actor,
            new \DateTimeImmutable('2026-09-15 10:00:00'),
            new \DateTimeImmutable('2026-09-15 11:00:00'),
            null, null,
        );
    }

    public function test_update_schedule_with_notify_false_skips_dispatch(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $mission->setStartAt(new \DateTimeImmutable('2026-09-15 08:00:00'));
        // D-165 — end after the new 10:00 start (an end before the start is now refused).
        $mission->setEndAt(new \DateTimeImmutable('2026-09-15 12:00:00'));
        $actor = $this->makeActor();

        $this->em->method('flush');
        $this->bus->expects($this->never())->method('dispatch');

        $this->service->updateSchedule(
            $mission, $actor,
            new \DateTimeImmutable('2026-09-15 10:00:00'),
            null, null, null,
            notify: false,
        );
    }

    /**
     * D-101 — a schedule change can introduce a NEW incompatibility for the currently
     * assigned instrumentist (they weren't absent/conflicted for the old slot, but are
     * for the new one). Must revert, never persist the change.
     */
    public function test_update_schedule_throws_ineligible_exception_and_reverts_when_new_slot_conflicts(): void
    {
        $instrumentist = $this->makeInstrumentist('Sophie', 'Collette');
        $mission       = $this->makeMission(MissionStatus::ASSIGNED, $instrumentist);
        $originalStart = new \DateTimeImmutable('2026-09-15 08:00:00');
        $originalEnd   = new \DateTimeImmutable('2026-09-15 09:00:00');
        $mission->setStartAt($originalStart);
        $mission->setEndAt($originalEnd);
        $originalSite = new \App\Entity\Hospital();
        $originalSite->setName('Delta');
        $this->setId($originalSite, 900);
        $mission->setSite($originalSite);
        $mission->setType(\App\Enum\MissionType::BLOCK);
        $actor = $this->makeActor();

        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($instrumentist, [EligibilityReason::ABSENT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        $newStart = new \DateTimeImmutable('2026-09-15 10:00:00');
        $newEnd   = new \DateTimeImmutable('2026-09-15 11:00:00');

        try {
            $this->service->updateSchedule($mission, $actor, $newStart, $newEnd, null, null);
            $this->fail('Expected InstrumentistIneligibleException');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            $this->assertSame([EligibilityReason::ABSENT], $e->getReasons());
        }

        $this->assertEquals($originalStart, $mission->getStartAt(), 'startAt must be reverted');
        $this->assertEquals($originalEnd, $mission->getEndAt(), 'endAt must be reverted');
    }

    public function test_update_schedule_on_cancelled_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::CANCELLED);
        $actor   = $this->makeActor();

        $this->expectException(ConflictHttpException::class);

        $this->service->updateSchedule($mission, $actor, new \DateTimeImmutable(), null, null, null);
    }

    // ── updateSchedule() — D-165 : mission En cours, fin avant début ─────────────

    /** Cas réel 23/10/2026 : Schiepers démarré à 07:45, termine à 14:00 au lieu de 18:00. */
    public function test_update_schedule_shortens_an_in_progress_mission_keeping_status_and_instrumentist(): void
    {
        Clock::set(new MockClock('2026-10-23 10:00:00', 'Europe/Brussels'));
        try {
            $francoise = $this->makeInstrumentist('Françoise', 'Detrembleur');
            $mission   = $this->makeMission(MissionStatus::IN_PROGRESS, $francoise);
            $mission->setStartAt(new \DateTimeImmutable('2026-10-23 07:45:00', new \DateTimeZone('Europe/Brussels')));
            $mission->setEndAt(new \DateTimeImmutable('2026-10-23 18:00:00', new \DateTimeZone('Europe/Brussels')));
            $this->em->method('flush');
            $this->audit->expects($this->once())->method('record')
                ->with($mission, $this->anything(), AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY, $this->callback(
                    fn (array $p) => str_starts_with($p['fromEndAt'], '2026-10-23T18:00') && str_starts_with($p['toEndAt'], '2026-10-23T14:00'),
                ));

            $this->service->updateSchedule($mission, $this->makeActor(), null,
                new \DateTimeImmutable('2026-10-23 14:00:00', new \DateTimeZone('Europe/Brussels')), null, null, notify: false);

            $this->assertSame('14:00', $mission->getEndAt()->format('H:i'));
            $this->assertSame(MissionStatus::IN_PROGRESS, $mission->getStatus());
            $this->assertSame($francoise, $mission->getInstrumentist());
        } finally {
            Clock::set(new NativeClock());
        }
    }

    /** @return iterable<string, array{0: ?string, 1: ?string, 2: bool, 3: bool, 4: string}> */
    public static function inProgressRefusals(): iterable
    {
        yield 'date change'           => ['2026-10-24 07:45:00', '2026-10-24 14:00:00', false, false, 'sa date'];
        yield 'start moved after now' => ['2026-10-23 11:00:00', null, false, false, 'son début ne peut pas être reporté'];
        yield 'site change'           => [null, '2026-10-23 14:00:00', true, false, 'son site'];
        yield 'type change'           => [null, '2026-10-23 14:00:00', false, true, 'son type'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inProgressRefusals')]
    public function test_update_schedule_refuses_anything_but_same_day_times_on_an_in_progress_mission(?string $start, ?string $end, bool $otherSite, bool $otherType, string $expected): void
    {
        Clock::set(new MockClock('2026-10-23 10:00:00', 'Europe/Brussels'));
        try {
            $tz      = new \DateTimeZone('Europe/Brussels');
            $mission = $this->makeMission(MissionStatus::IN_PROGRESS, $this->makeInstrumentist());
            $mission->setStartAt(new \DateTimeImmutable('2026-10-23 07:45:00', $tz));
            $mission->setEndAt(new \DateTimeImmutable('2026-10-23 18:00:00', $tz));
            $site = new \App\Entity\Hospital();
            $this->setId($site, 801);
            $mission->setSite($site);
            $mission->setType(\App\Enum\MissionType::BLOCK);
            $other = new \App\Entity\Hospital();
            $this->setId($other, 802);
            $this->em->expects($this->never())->method('flush');

            try {
                $this->service->updateSchedule($mission, $this->makeActor(),
                    $start !== null ? new \DateTimeImmutable($start, $tz) : null,
                    $end !== null ? new \DateTimeImmutable($end, $tz) : null,
                    $otherSite ? $other : null,
                    $otherType ? \App\Enum\MissionType::CONSULTATION : null,
                    notify: false);
                $this->fail('Expected a 409');
            } catch (ConflictHttpException $e) {
                $this->assertStringContainsString('en cours', $e->getMessage());
                $this->assertStringContainsString($expected, $e->getMessage());
            }
            $this->assertSame('18:00', $mission->getEndAt()->format('H:i'), 'nothing staged');
        } finally {
            Clock::set(new NativeClock());
        }
    }

    public function test_update_schedule_refuses_an_end_before_or_at_the_start(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED, $this->makeInstrumentist());
        $mission->setStartAt(new \DateTimeImmutable('2026-10-23 07:45:00'));
        $mission->setEndAt(new \DateTimeImmutable('2026-10-23 18:00:00'));
        $this->em->expects($this->never())->method('flush');

        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage("l'heure de fin (07:45) doit être après l'heure de début (07:45)");

        $this->service->updateSchedule($mission, $this->makeActor(), null, new \DateTimeImmutable('2026-10-23 07:45:00'), null, null);
    }

    // ── createPostDeploy() ────────────────────────────────────────────────────

    public function test_create_post_deploy_with_instrumentist_is_assigned(): void
    {
        $site          = new \App\Entity\Hospital();
        $site->setName('Delta');
        $this->setId($site, 500);
        $surgeon       = $this->makeActor('Dr', 'Surgeon');
        $instrumentist = $this->makeInstrumentist();
        $actor         = $this->makeActor('Manager', 'Actor');
        $version       = new \App\Entity\PlanningVersion();
        $this->setId($version, 700);

        // Mimic Doctrine assigning the auto-increment PK on persist (unit test, no real EM).
        // D-150 — two persists: the instrumentist's affectation, then the Mission itself.
        $persisted = [];
        $this->em->expects($this->exactly(2))->method('persist')
            ->willReturnCallback(function (object $m) use (&$persisted): void {
                $persisted[] = $m;
                $this->setId($m, self::$nextId++);
            });
        $this->em->method('flush');

        $mission = $this->service->createPostDeploy(
            $version, $actor, $site, $surgeon, $instrumentist,
            \App\Enum\MissionType::BLOCK,
            new \DateTimeImmutable('2026-09-20 08:00:00'),
            new \DateTimeImmutable('2026-09-20 13:00:00'),
        );

        $this->assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
        $this->assertSame($instrumentist, $mission->getInstrumentist());
        $this->assertSame($version, $mission->getPlanningVersion());

        $assignments = array_values(array_filter($persisted, static fn (object $o) => $o instanceof \App\Entity\MissionAssignment));
        $this->assertCount(1, $assignments);
        $this->assertSame($mission, $assignments[0]->getMission());
        $this->assertSame(\App\Enum\MissionAssignmentSource::POST_DEPLOY_ADDITION, $assignments[0]->getSource());
    }

    /** D-101 — an "ajout post-deploy" mission must never be created ASSIGNED to an ineligible candidate. */
    public function test_create_post_deploy_throws_ineligible_exception_and_does_not_persist(): void
    {
        $site          = new \App\Entity\Hospital();
        $site->setName('Delta');
        $this->setId($site, 502);
        $surgeon       = $this->makeActor('Dr', 'Surgeon');
        $instrumentist = $this->makeInstrumentist('Sophie', 'Collette');
        $actor         = $this->makeActor('Manager', 'Actor');
        $version       = new \App\Entity\PlanningVersion();
        $this->setId($version, 701);

        $this->em->expects($this->never())->method('persist');
        $this->em->expects($this->never())->method('flush');

        $this->eligibilityService = $this->createMock(MissionEligibilityService::class);
        $this->eligibilityService->method('evaluateForReassignment')
            ->willReturn(new EligibilityResult($instrumentist, [EligibilityReason::ABSENT]));
        $this->service = new MissionPostDeployService(
            $this->em, $this->bus, $this->audit, $this->eligibilityService,
        );

        $this->expectException(\App\Exception\InstrumentistIneligibleException::class);

        $this->service->createPostDeploy(
            $version, $actor, $site, $surgeon, $instrumentist,
            \App\Enum\MissionType::BLOCK,
            new \DateTimeImmutable('2026-09-20 08:00:00'),
            new \DateTimeImmutable('2026-09-20 13:00:00'),
        );
    }

    public function test_create_post_deploy_without_instrumentist_is_open(): void
    {
        $site    = new \App\Entity\Hospital();
        $site->setName('Delta');
        $this->setId($site, 501);
        $surgeon = $this->makeActor('Dr', 'Surgeon');
        $actor   = $this->makeActor('Manager', 'Actor');
        $version = new \App\Entity\PlanningVersion();
        $this->setId($version, 701);

        $this->em->method('persist')->willReturnCallback(fn (object $m) => $this->setId($m, self::$nextId++));
        $this->em->method('flush');

        $mission = $this->service->createPostDeploy(
            $version, $actor, $site, $surgeon, null,
            \App\Enum\MissionType::CONSULTATION,
            new \DateTimeImmutable('2026-09-20 08:00:00'),
            new \DateTimeImmutable('2026-09-20 13:00:00'),
        );

        $this->assertSame(MissionStatus::OPEN, $mission->getStatus());
    }

    public function test_create_post_deploy_writes_added_audit_event(): void
    {
        $site    = new \App\Entity\Hospital();
        $site->setName('Delta');
        $surgeon = $this->makeActor('Dr', 'Surgeon');
        $actor   = $this->makeActor('Manager', 'Actor');
        $version = new \App\Entity\PlanningVersion();

        $this->em->method('persist')->willReturnCallback(fn (object $m) => $this->setId($m, self::$nextId++));
        $this->em->method('flush');

        $this->audit->expects($this->once())->method('record')
            ->with($this->anything(), $this->anything(), AuditEventType::MISSION_ADDED_POST_DEPLOY, $this->anything());

        $this->service->createPostDeploy(
            $version, $actor, $site, $surgeon, null,
            \App\Enum\MissionType::BLOCK,
            new \DateTimeImmutable('2026-09-20 08:00:00'),
            new \DateTimeImmutable('2026-09-20 13:00:00'),
        );
    }

    // ── start() — D-064, ASSIGNED → IN_PROGRESS (system-triggered) ─────────────

    /**
     * start() now wraps its body in $em->wrapInTransaction() + $em->lock() (same
     * pattern as claim(), added to protect against two overlapping automated
     * app:missions:start-due cron runs) — the mock must actually invoke the closure,
     * exactly like the existing claim() tests below.
     */
    private function mockTransactionalLock(): void
    {
        $this->em->method('wrapInTransaction')
            ->willReturnCallback(function (callable $fn) {
                return $fn();
            });
        $this->em->method('lock');
    }

    public function test_start_transitions_status_to_in_progress(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED, $this->makeInstrumentist());
        $systemActor = $this->makeActor('Système', '');

        $this->mockTransactionalLock();
        $this->em->expects($this->once())->method('flush');

        $this->service->start($mission, $systemActor);

        $this->assertSame(MissionStatus::IN_PROGRESS, $mission->getStatus());
    }

    public function test_start_creates_mission_started_audit_event(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED, $this->makeInstrumentist());
        $systemActor = $this->makeActor('Système', '');

        $this->mockTransactionalLock();
        $this->em->method('flush');

        $this->audit->expects($this->once())->method('record')
            ->with(
                $this->identicalTo($mission),
                $this->identicalTo($systemActor),
                AuditEventType::MISSION_STARTED,
                $this->callback(fn (array $p): bool => $p['actorId'] === $systemActor->getId()),
            );

        $this->service->start($mission, $systemActor);
    }

    public function test_start_defaults_to_notify_false_and_skips_dispatch(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED, $this->makeInstrumentist());
        $systemActor = $this->makeActor('Système', '');

        $this->mockTransactionalLock();
        $this->em->method('flush');
        $this->bus->expects($this->never())->method('dispatch');

        $this->service->start($mission, $systemActor);

        $this->assertSame(MissionStatus::IN_PROGRESS, $mission->getStatus());
    }

    public function test_start_with_notify_true_dispatches_started_change_type(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED, $this->makeInstrumentist());
        $systemActor = $this->makeActor('Système', '');

        $this->mockTransactionalLock();
        $this->em->method('flush');

        $dispatched = null;
        $this->bus->expects($this->once())->method('dispatch')
            ->willReturnCallback(static function (object $msg) use (&$dispatched): Envelope {
                $dispatched = $msg;
                return new Envelope($msg);
            });

        $this->service->start($mission, $systemActor, notify: true);

        $this->assertInstanceOf(MissionLifecycleChangedMessage::class, $dispatched);
        $this->assertSame(MissionChangeType::STARTED, $dispatched->changeType);
    }

    public function test_start_on_non_assigned_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);
        $systemActor = $this->makeActor('Système', '');

        $this->mockTransactionalLock();
        $this->expectException(ConflictHttpException::class);
        $this->expectExceptionMessage('Mission must be ASSIGNED to start');

        $this->service->start($mission, $systemActor);
    }

    public function test_start_on_already_in_progress_mission_throws_conflict(): void
    {
        $mission = $this->makeMission(MissionStatus::IN_PROGRESS);
        $systemActor = $this->makeActor('Système', '');

        $this->mockTransactionalLock();
        $this->expectException(ConflictHttpException::class);

        $this->service->start($mission, $systemActor);
    }

    public function test_create_post_deploy_rejects_end_before_start(): void
    {
        $site    = new \App\Entity\Hospital();
        $surgeon = $this->makeActor('Dr', 'Surgeon');
        $actor   = $this->makeActor('Manager', 'Actor');
        $version = new \App\Entity\PlanningVersion();

        $this->expectException(ConflictHttpException::class);

        $this->service->createPostDeploy(
            $version, $actor, $site, $surgeon, null,
            \App\Enum\MissionType::BLOCK,
            new \DateTimeImmutable('2026-09-20 13:00:00'),
            new \DateTimeImmutable('2026-09-20 08:00:00'),
        );
    }
}
