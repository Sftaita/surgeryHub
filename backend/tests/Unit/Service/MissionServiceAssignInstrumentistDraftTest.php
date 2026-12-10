<?php

namespace App\Tests\Unit\Service;

use App\Entity\Mission;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Exception\MissionNotDraftException;
use App\Service\AuditService;
use App\Service\MissionEligibilityService;
use App\Service\MissionEncodingGuard;
use App\Service\MissionEncodingWorkflowService;
use App\Service\MissionService;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * RC1-C, Cluster C fix: MissionService::assignInstrumentistDraft() is the DRAFT-only
 * pre-deploy assignment path, now that the controller no longer mutates Mission directly.
 */
final class MissionServiceAssignInstrumentistDraftTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private MissionService                     $service;

    private static int $nextId = 1;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        // D-196 — mutations run inside their transaction (InstrumentistScheduleLock / guard).
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('isTransactionActive')->willReturn(true);
        $this->em->method('getConnection')->willReturn($connection);

        $this->service = new MissionService(
            $this->em,
            new MissionEncodingGuard(), // final, stateless — not exercised by assignInstrumentistDraft()
            $this->createMock(AuditService::class),
            $this->createMock(NotificationService::class),
            new MissionEncodingWorkflowService( // final — not exercised by assignInstrumentistDraft()
                $this->em,
                new MissionEncodingGuard(),
                $this->createMock(AuditService::class),
                $this->createMock(MessageBusInterface::class),
                new \App\Service\EncodingCompletenessService(),
                \App\Tests\Support\CatalogueRequestServiceFactory::contentCompleteness($this->em),
                $this->createMock(\App\Service\Prestation\PrestationGroupResolver::class), // D-156 — aucune prestation multi-salles ici
            ),
            new MissionEligibilityService($this->em),
            new \App\Service\PlanningVersionOperationalScope($this->em), // not exercised by assignInstrumentistDraft()
        );
    }

    private function setId(object $entity, int $id): void
    {
        $ref = new \ReflectionProperty($entity, 'id');
        $ref->setAccessible(true);
        $ref->setValue($entity, $id);
    }

    private function makeMission(MissionStatus $status): Mission
    {
        $m = new Mission();
        $m->setStatus($status);
        $this->setId($m, self::$nextId++);
        return $m;
    }

    private function makeInstrumentist(): User
    {
        $u = new User();
        $u->setEmail('instr' . self::$nextId . '@test.com');
        $this->setId($u, self::$nextId++);
        return $u;
    }

    public function test_assigns_instrumentist_on_draft_mission(): void
    {
        $mission       = $this->makeMission(MissionStatus::DRAFT);
        $instrumentist = $this->makeInstrumentist();

        $this->em->method('find')->willReturn($instrumentist);
        $this->em->expects($this->once())->method('flush');

        $result = $this->service->assignInstrumentistDraft($mission, $instrumentist->getId());

        $this->assertSame($instrumentist, $result->getInstrumentist());
        $this->assertSame(MissionStatus::DRAFT, $result->getStatus(), 'DRAFT assignment must not change status');
    }

    public function test_clears_instrumentist_when_id_is_null(): void
    {
        $instrumentist = $this->makeInstrumentist();
        $mission       = $this->makeMission(MissionStatus::DRAFT);
        $mission->setInstrumentist($instrumentist);

        $this->em->expects($this->once())->method('flush');

        $result = $this->service->assignInstrumentistDraft($mission, null);

        $this->assertNull($result->getInstrumentist());
    }

    public function test_throws_not_draft_exception_when_mission_is_open(): void
    {
        $mission = $this->makeMission(MissionStatus::OPEN);

        $this->em->expects($this->never())->method('flush');
        $this->expectException(MissionNotDraftException::class);

        $this->service->assignInstrumentistDraft($mission, 1);
    }

    public function test_throws_not_draft_exception_when_mission_is_assigned(): void
    {
        $mission = $this->makeMission(MissionStatus::ASSIGNED);

        $this->expectException(MissionNotDraftException::class);

        $this->service->assignInstrumentistDraft($mission, 1);
    }

    public function test_not_draft_exception_maps_to_409(): void
    {
        $mission = $this->makeMission(MissionStatus::CANCELLED);

        try {
            $this->service->assignInstrumentistDraft($mission, 1);
            $this->fail('Expected MissionNotDraftException');
        } catch (MissionNotDraftException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
    }

    public function test_throws_not_found_when_instrumentist_does_not_exist(): void
    {
        $mission = $this->makeMission(MissionStatus::DRAFT);

        $this->em->method('find')->willReturn(null);
        $this->em->expects($this->never())->method('flush');

        $this->expectException(NotFoundHttpException::class);

        $this->service->assignInstrumentistDraft($mission, 9999);
    }

    /**
     * D-101 regression — cas Sophie Collette : une affectation DRAFT vers un
     * instrumentiste absent sur le créneau de la mission doit être refusée, jamais
     * persistée silencieusement.
     */
    public function test_throws_ineligible_exception_when_instrumentist_is_absent_on_mission_date(): void
    {
        $mission = $this->makeMission(MissionStatus::DRAFT);
        $mission->setStartAt(new \DateTimeImmutable('2026-08-14 08:00:00'));
        $mission->setEndAt(new \DateTimeImmutable('2026-08-14 18:00:00'));

        $instrumentist = $this->makeInstrumentist();

        $this->em->method('find')->willReturn($instrumentist);
        $this->em->method('createQuery')->willReturnCallback(function (string $dql) {
            $q = $this->createMock(\Doctrine\ORM\Query::class);
            $q->method('setParameter')->willReturnSelf();
            // Absence query (Q2 of evaluateForReassignment): candidate is absent.
            $q->method('getSingleScalarResult')->willReturn(
                str_contains($dql, 'App\Entity\Absence a') ? 1 : 0,
            );
            return $q;
        });
        $this->em->expects($this->never())->method('flush');

        $this->expectException(\App\Exception\InstrumentistIneligibleException::class);

        $this->service->assignInstrumentistDraft($mission, $instrumentist->getId());
    }
}
