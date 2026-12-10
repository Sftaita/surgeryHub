<?php

namespace App\Tests\Unit\Service;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningAlert;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningAlertStatus;
use App\Enum\PlanningAlertType;
use App\Enum\SchedulePrecision;
use App\Service\MissionPostDeployService;
use App\Service\PlanningAlertActionService;
use App\Service\PlanningAlertService;
use App\Service\PlanningConflictDetectionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

class PlanningAlertActionServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject  $em;
    private PlanningAlertService&MockObject    $alertService;
    private MissionPostDeployService&MockObject $deployService;
    private PlanningConflictDetectionService&MockObject $conflictDetection;
    private \Symfony\Component\Messenger\MessageBusInterface&MockObject $bus;
    /** @var list<object> */
    private array $busMessages = [];

    /** Toggle which eligibility check fails for the "instrumentist" query results. */
    private bool $affiliated   = true;
    private bool $absent       = false;
    private bool $conflicting  = false;
    private array $foundUsers  = [];
    private array $candidateRows = [];

    private static int $idSeq = 0;

    protected function setUp(): void
    {
        $this->em                  = $this->createMock(EntityManagerInterface::class);
        // D-196 — mutations run inside their transaction (InstrumentistScheduleLock / guard).
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $this->em->method('getConnection')->willReturn($connection);
        $this->alertService        = $this->createMock(PlanningAlertService::class);
        $this->deployService       = $this->createMock(MissionPostDeployService::class);
        $this->conflictDetection   = $this->createMock(PlanningConflictDetectionService::class);
        $this->busMessages         = [];
        $this->bus                 = $this->createMock(\Symfony\Component\Messenger\MessageBusInterface::class);
        $this->bus->method('dispatch')->willReturnCallback(function (object $m): \Symfony\Component\Messenger\Envelope {
            $this->busMessages[] = $m;

            return new \Symfony\Component\Messenger\Envelope($m);
        });
        $this->affiliated    = true;
        $this->absent        = false;
        $this->conflicting   = false;
        $this->foundUsers    = [];
        $this->candidateRows = [];

        $this->alertService->method('resolve')->willReturn(true);

        $this->em->method('find')->willReturnCallback(function (string $class, $id) {
            return $this->foundUsers[$id] ?? null;
        });

        // Delegated to PlanningConflictDetectionService (D-091) — a non-null return means
        // "conflicting", regardless of which Mission instance is returned.
        $this->conflictDetection->method('findConflict')
            ->willReturnCallback(fn () => $this->conflicting ? $this->makeConflictingMissionStub() : null);

        $this->em->method('createQuery')
            ->willReturnCallback(function (string $dql): Query {
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();

                if (str_contains($dql, 'SiteMembership sm')) {
                    $q->method('getSingleScalarResult')->willReturnCallback(fn () => $this->affiliated ? 1 : 0);
                } elseif (str_contains($dql, 'Absence a')) {
                    $q->method('getSingleScalarResult')->willReturnCallback(fn () => $this->absent ? 1 : 0);
                } elseif (str_contains($dql, 'JOIN u.siteMemberships sm')) {
                    $q->method('getResult')->willReturnCallback(fn () => $this->candidateRows);
                } elseif (str_contains($dql, 'FROM App\Entity\Mission m')) {
                    // D-196 — the instrumentist's blocking engagements (InstrumentistCommitmentReader).
                    $q->method('getResult')->willReturnCallback(fn () => $this->conflicting ? [$this->makeConflictingMissionStub()] : []);
                }

                return $q;
            });
    }

    private ?Mission $conflictingMissionStub = null;

    /** A stand-in "other" mission — its identity is irrelevant to these tests, only presence/absence of a conflict is. */
    private function makeConflictingMissionStub(): Mission
    {
        return $this->conflictingMissionStub ??= $this->makeMission($this->makeSite(), MissionStatus::ASSIGNED);
    }

    private function makeService(): PlanningAlertActionService
    {
        return new PlanningAlertActionService($this->em, $this->alertService, $this->deployService, $this->conflictDetection, $this->bus);
    }

    private function makeUser(string $email, bool $active = true, array $roles = ['ROLE_INSTRUMENTIST']): User
    {
        $u = new User();
        $u->setEmail($email);
        $u->setRoles($roles);
        $u->setActive($active);
        $rp = new \ReflectionProperty(User::class, 'id');
        $rp->setValue($u, ++self::$idSeq);
        return $u;
    }

    private function makeSite(): Hospital
    {
        $h = new Hospital();
        $h->setName('Alpha');
        $rp = new \ReflectionProperty(Hospital::class, 'id');
        $rp->setValue($h, ++self::$idSeq);
        return $h;
    }

    private function makeMission(Hospital $site, MissionStatus $status, ?User $instrumentist = null): Mission
    {
        $surgeon = $this->makeUser('surgeon@test.com', true, ['ROLE_SURGEON']);
        $m = new Mission();
        $m->setStatus($status);
        $m->setType(MissionType::BLOCK);
        $m->setSurgeon($surgeon);
        $m->setInstrumentist($instrumentist);
        $m->setSite($site);
        // D-196 — a FUTURE mission: affiliation is not re-applied to a mission already over (B01-1).
        $m->setStartAt(new \DateTimeImmutable('2030-02-04 08:00:00'));
        $m->setEndAt(new \DateTimeImmutable('2030-02-04 13:00:00'));
        $m->setCreatedBy($surgeon);
        $m->setSchedulePrecision(SchedulePrecision::EXACT);
        $rp = new \ReflectionProperty(Mission::class, 'id');
        $rp->setValue($m, ++self::$idSeq);
        return $m;
    }

    private function makeAlert(Mission $mission, PlanningAlertStatus $status = PlanningAlertStatus::OPEN): PlanningAlert
    {
        $alert = new PlanningAlert();
        $alert->setType(PlanningAlertType::REASSIGNMENT_REQUIRED);
        $alert->setMission($mission);
        $rp = new \ReflectionProperty(PlanningAlert::class, 'status');
        $rp->setValue($alert, $status);
        return $alert;
    }

    // ── Reassign: success ─────────────────────────────────────────────────────

    public function test_reassign_delegates_to_deploy_service_for_open_mission(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $newInst = $this->makeUser('new-inst@test.com');
        $actor   = $this->makeUser('manager@test.com', true, ['ROLE_MANAGER']);
        $this->foundUsers[$newInst->getId()] = $newInst;

        $this->deployService->expects($this->once())->method('assign')
            ->with($mission, $actor, $newInst->getId());

        $this->alertService->expects($this->once())->method('resolve')
            ->with($alert, $this->anything(), $this->isType('string'));

        $result = $this->makeService()->reassign($alert, $newInst->getId(), $actor, null);

        $this->assertSame($mission, $result['mission']);
    }

    public function test_reassign_delegates_to_deploy_service_for_assigned_mission(): void
    {
        $site    = $this->makeSite();
        $oldInst = $this->makeUser('old-inst@test.com');
        $mission = $this->makeMission($site, MissionStatus::ASSIGNED, $oldInst);
        $alert   = $this->makeAlert($mission);
        $newInst = $this->makeUser('new-inst@test.com');
        $actor   = $this->makeUser('manager@test.com', true, ['ROLE_MANAGER']);
        $this->foundUsers[$newInst->getId()] = $newInst;

        $this->deployService->expects($this->once())->method('assign')
            ->with($mission, $actor, $newInst->getId());

        $this->makeService()->reassign($alert, $newInst->getId(), $actor, 'note');
    }

    public function test_reassign_does_not_dispatch_the_original_alert_raised_notification_again(): void
    {
        // H5b (D-132): reassign sends no ad-hoc in-app any more (the assignment itself is
        // notified by the mission lifecycle); resolving the alert must never re-trigger the
        // original PlanningAlertRaisedMessage fan-out either.
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $newInst = $this->makeUser('new-inst@test.com');
        $actor   = $this->makeUser('manager@test.com', true, ['ROLE_MANAGER']);
        $this->foundUsers[$newInst->getId()] = $newInst;

        $this->makeService()->reassign($alert, $newInst->getId(), $actor, null);

        self::assertSame([], array_filter($this->busMessages, static fn (object $m) => $m instanceof \App\Message\PlanningAlertRaisedMessage));
    }

    public function test_reassign_uses_provided_note(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $newInst = $this->makeUser('new-inst@test.com');
        $actor   = $this->makeUser('manager@test.com', true, ['ROLE_MANAGER']);
        $this->foundUsers[$newInst->getId()] = $newInst;

        $this->alertService->expects($this->once())->method('resolve')
            ->with($alert, $this->anything(), 'Trouvé un remplaçant.');

        $this->makeService()->reassign($alert, $newInst->getId(), $actor, 'Trouvé un remplaçant.');
    }

    public function test_reassign_direct_mutation_for_draft_mission(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::DRAFT);
        $alert   = $this->makeAlert($mission);
        $newInst = $this->makeUser('new-inst@test.com');
        $this->foundUsers[$newInst->getId()] = $newInst;

        // DRAFT missions skip MissionPostDeployService (pre-deploy setup).
        $this->deployService->expects($this->never())->method('assign');

        $this->makeService()->reassign($alert, $newInst->getId(), null, null);

        $this->assertSame($newInst, $mission->getInstrumentist());
        // D-156 lot 1 — a DRAFT is never published by an alert action (deploy publishes it).
        $this->assertSame(MissionStatus::DRAFT, $mission->getStatus());
    }

    public function test_open_as_available_keeps_a_draft_mission_draft(): void
    {
        $mission = $this->makeMission($this->makeSite(), MissionStatus::DRAFT, $this->makeUser('old-inst@test.com'));
        $alert   = $this->makeAlert($mission);

        $this->deployService->expects($this->never())->method('release');

        $this->makeService()->openAsAvailable($alert, null, null);

        $this->assertNull($mission->getInstrumentist());
        $this->assertSame(MissionStatus::DRAFT, $mission->getStatus());
    }

    // ── Reassign: rejections ──────────────────────────────────────────────────

    public function test_reassign_rejects_unknown_instrumentist(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);

        $this->expectException(NotFoundHttpException::class);
        $this->makeService()->reassign($alert, 999999, null, null);
    }

    public function test_reassign_rejects_inactive_instrumentist(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $inactive = $this->makeUser('inactive@test.com', false);
        $this->foundUsers[$inactive->getId()] = $inactive;

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->makeService()->reassign($alert, $inactive->getId(), null, null);
    }

    public function test_reassign_rejects_non_affiliated_instrumentist(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $other   = $this->makeUser('elsewhere@test.com');
        $this->foundUsers[$other->getId()] = $other;
        $this->affiliated = false;

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->makeService()->reassign($alert, $other->getId(), null, null);
    }

    public function test_reassign_rejects_absent_instrumentist(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $absentUser = $this->makeUser('absent@test.com');
        $this->foundUsers[$absentUser->getId()] = $absentUser;
        $this->absent = true;

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->makeService()->reassign($alert, $absentUser->getId(), null, null);
    }

    public function test_reassign_rejects_conflicting_instrumentist(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $busyUser = $this->makeUser('busy@test.com');
        $this->foundUsers[$busyUser->getId()] = $busyUser;
        $this->conflicting = true;

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->makeService()->reassign($alert, $busyUser->getId(), null, null);
    }

    public function test_reassign_rejects_non_instrumentist_role(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $notInst = $this->makeUser('notinst@test.com', true, ['ROLE_SURGEON']);
        $this->foundUsers[$notInst->getId()] = $notInst;

        $this->expectException(UnprocessableEntityHttpException::class);
        $this->makeService()->reassign($alert, $notInst->getId(), null, null);
    }

    #[DataProvider('lockedStatusesProvider')]
    public function test_reassign_rejects_locked_mission_status(MissionStatus $status): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, $status);
        $alert   = $this->makeAlert($mission);
        $newInst = $this->makeUser('new-inst@test.com');
        $this->foundUsers[$newInst->getId()] = $newInst;

        $this->expectException(ConflictHttpException::class);
        $this->makeService()->reassign($alert, $newInst->getId(), null, null);
    }

    public static function lockedStatusesProvider(): array
    {
        return [
            'SUBMITTED' => [MissionStatus::SUBMITTED],
            'VALIDATED' => [MissionStatus::VALIDATED],
            'CLOSED'    => [MissionStatus::CLOSED],
        ];
    }

    public function test_reassign_rejects_when_alert_not_active(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission, PlanningAlertStatus::RESOLVED);
        $newInst = $this->makeUser('new-inst@test.com');
        $this->foundUsers[$newInst->getId()] = $newInst;

        $this->expectException(ConflictHttpException::class);
        $this->makeService()->reassign($alert, $newInst->getId(), null, null);
    }

    // ── Open as available ─────────────────────────────────────────────────────

    public function test_open_as_available_delegates_to_deploy_service_for_assigned_mission(): void
    {
        $site  = $this->makeSite();
        $inst  = $this->makeUser('inst@test.com');
        $mission = $this->makeMission($site, MissionStatus::ASSIGNED, $inst);
        $alert = $this->makeAlert($mission);
        $actor = $this->makeUser('manager@test.com', true, ['ROLE_MANAGER']);

        $this->deployService->expects($this->once())->method('release')
            ->with($mission, $actor);

        $this->alertService->expects($this->once())->method('resolve')
            ->with($alert, $this->anything(), $this->isType('string'));

        $this->makeService()->openAsAvailable($alert, $actor, null);

        self::assertSame([], $this->busMessages, 'the RELEASED lifecycle message solicits the pool — never twice');
    }

    /** H3 (D-129) — an already-OPEN mission: the explicit « ouvrir au pool » now solicits the pool. */
    public function test_open_as_available_on_an_already_open_mission_solicits_the_pool(): void
    {
        $mission = $this->makeMission($this->makeSite(), MissionStatus::OPEN);
        $alert   = $this->makeAlert($mission);
        $actor   = $this->makeUser('manager@test.com', true, ['ROLE_MANAGER']);
        $this->deployService->expects($this->never())->method('release');

        $this->makeService()->openAsAvailable($alert, $actor, null);

        self::assertCount(1, $this->busMessages);
        $message = $this->busMessages[0];
        self::assertInstanceOf(\App\Message\OpenMissionPoolMessage::class, $message);
        $episode = $message->toEpisodes()[0];
        self::assertSame($mission->getId(), $episode->missionId);
        self::assertSame(\App\Enum\OpenEpisodeCause::OPENED_FROM_ALERT, $episode->cause);
        self::assertSame($actor->getId(), $episode->actorId);
    }

    #[DataProvider('lockedStatusesProvider')]
    public function test_open_as_available_rejects_locked_mission_status(MissionStatus $status): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, $status);
        $alert   = $this->makeAlert($mission);

        $this->expectException(ConflictHttpException::class);
        $this->makeService()->openAsAvailable($alert, null, null);
    }

    public function test_open_as_available_rejects_when_alert_not_active(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission($site, MissionStatus::ASSIGNED);
        $alert   = $this->makeAlert($mission, PlanningAlertStatus::IGNORED);

        $this->expectException(ConflictHttpException::class);
        $this->makeService()->openAsAvailable($alert, null, null);
    }

    // D-102 (Lot 2): findEligibleInstrumentists() removed — PlanningAlertController's
    // eligible-instrumentists endpoint now uses the canonical
    // MissionEligibilityService::evaluateAllCandidates() (see MissionEligibilityServiceTest).
}
