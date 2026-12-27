<?php

namespace App\Tests\Integration;

use App\Entity\FreeSchedulePost;
use App\Entity\Hospital;
use App\Entity\RecurrenceRule;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\RoomReservationCancellationRequest;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\FreePostStatus;
use App\Enum\MissionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\ReleasedRoomSlotSource;
use App\Enum\ShiftPeriod;
use App\Exception\FreePostConflictException;
use App\Exception\ReleasedRoomSlotConflictException;
use App\Service\AuditService;
use App\Service\FreePostReservationService;
use App\Service\FreeSchedulePostService;
use App\Service\MissionEligibilityService;
use App\Service\MissionPostDeployService;
use App\Service\PlanningConflictDetectionService;
use App\Service\ReleasedRoomSlotTakeoverService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * D-194 (Batch 03) — concurrence de la réservation ferme sur de VRAIES connexions MySQL distinctes
 * (même technique que RoomTakeoverConcurrencyTest) :
 *
 * 1. Deux chirurgiens chargent la même date AVAILABLE ; le premier réserve et commit ; le second,
 *    avec une entité périmée, reçoit ROOM_SLOT_ALREADY_TAKEN : UNE seule mission.
 * 2. Le verrou bloque réellement : une date verrouillée par une transaction non commitée fait
 *    expirer une réservation concurrente (innodb_lock_wait_timeout), sans mission.
 * 3. Deux demandes d'annulation simultanées (double envoi, deux connexions) : une seule demande.
 * 4. Deux managers décident en même temps (accepter / refuser) : une seule décision.
 * 5. La base refuse qu'une mission porte deux réservations (UNIQUE takeover_mission_id).
 */
final class FreePostReservationConcurrencyTest extends KernelTestCase
{
    private const LOCK_TIMEOUT_SECONDS = 2;

    private EntityManagerInterface $em;
    /** @var array{users: list<int>, sites: list<int>} */
    private array $created = ['users' => [], 'sites' => []];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->em->clear();
        $conn = $this->em->getConnection();
        foreach ($this->created['sites'] as $siteId) {
            $conn->executeStatement('DELETE r FROM room_reservation_cancellation_request r JOIN released_operating_room_slot s ON s.id = r.slot_id WHERE s.site_id = ?', [$siteId]);
            $conn->executeStatement('UPDATE released_operating_room_slot SET takeover_mission_id = NULL WHERE site_id = ?', [$siteId]);
        }
        foreach ($this->created['users'] as $uid) {
            foreach ($conn->fetchFirstColumn('SELECT id FROM mission WHERE surgeon_id = ? OR instrumentist_id = ?', [$uid, $uid]) as $mid) {
                foreach (['notification_event', 'audit_event', 'mission_claim', 'mission_publication', 'mission_assignment'] as $table) {
                    $conn->executeStatement("DELETE FROM {$table} WHERE mission_id = ?", [$mid]);
                }
                $conn->executeStatement('DELETE FROM mission WHERE id = ?', [$mid]);
            }
        }
        foreach ($this->created['sites'] as $siteId) {
            $conn->executeStatement('DELETE FROM released_operating_room_slot WHERE site_id = ?', [$siteId]);
            $conn->executeStatement('DELETE FROM free_schedule_post WHERE site_id = ?', [$siteId]);
        }
        foreach ($this->created['users'] as $uid) {
            $conn->executeStatement('DELETE FROM audit_event WHERE actor_id = ?', [$uid]);
            $conn->executeStatement('DELETE FROM site_membership WHERE user_id = ?', [$uid]);
            $conn->executeStatement('DELETE FROM user WHERE id = ?', [$uid]);
        }
        foreach ($this->created['sites'] as $siteId) {
            $conn->executeStatement('DELETE FROM hospital WHERE id = ?', [$siteId]);
        }
        parent::tearDown();
    }

    public function test_two_surgeons_racing_for_the_same_date_create_exactly_one_mission(): void
    {
        [$site, $slot] = $this->freePostDate();
        $bruno = $this->surgeon($site, 'Bruno');
        $claire = $this->surgeon($site, 'Claire');

        $emA = $this->freshEntityManager();
        $emB = $this->freshEntityManager();
        $slotA = $emA->find(ReleasedOperatingRoomSlot::class, $slot->getId());
        $slotB = $emB->find(ReleasedOperatingRoomSlot::class, $slot->getId()); // read before A commits: stale AVAILABLE

        $this->takeoverFor($emA)->takeOver($slotA, $emA->find(User::class, $bruno->getId()));

        try {
            $this->takeoverFor($emB)->takeOver($slotB, $emB->find(User::class, $claire->getId()));
            self::fail('The second surgeon must lose the race.');
        } catch (ReleasedRoomSlotConflictException $e) {
            self::assertSame(ReleasedRoomSlotConflictException::ALREADY_TAKEN, $e->getErrorCode());
        }

        self::assertSame(1, $this->missionCount($site));
        self::assertSame((string) $bruno->getId(), (string) $this->em->getConnection()->fetchOne('SELECT claimed_by_id FROM released_operating_room_slot WHERE id = ?', [$slot->getId()]));
        $emA->getConnection()->close();
        $emB->getConnection()->close();
    }

    public function test_a_reservation_waits_on_the_lock_and_never_reads_past_it(): void
    {
        [$site, $slot] = $this->freePostDate();
        $bruno = $this->surgeon($site, 'Bruno');

        $holder = $this->freshEntityManager();
        $holder->getConnection()->beginTransaction();
        $holder->lock($holder->find(ReleasedOperatingRoomSlot::class, $slot->getId()), LockMode::PESSIMISTIC_WRITE);

        $contender = $this->freshEntityManager();
        $contender->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT_SECONDS);
        try {
            $this->takeoverFor($contender)->takeOver($contender->find(ReleasedOperatingRoomSlot::class, $slot->getId()), $contender->find(User::class, $bruno->getId()));
            self::fail('The reservation must wait on the lock held by the other transaction.');
        } catch (\Doctrine\DBAL\Exception\LockWaitTimeoutException) {
            self::assertTrue(true);
        } finally {
            $holder->getConnection()->rollBack();
        }

        self::assertSame(0, $this->missionCount($site));
        self::assertSame('AVAILABLE', $this->em->getConnection()->fetchOne('SELECT status FROM released_operating_room_slot WHERE id = ?', [$slot->getId()]));
    }

    public function test_concurrent_cancellation_requests_and_decisions_produce_one_request_and_one_decision(): void
    {
        [$site, $slot] = $this->freePostDate();
        $bruno = $this->surgeon($site, 'Bruno');
        $this->takeoverFor($this->em)->takeOver($slot, $bruno);

        // Two submissions of the request from two connections (stale reads on both).
        $emA = $this->freshEntityManager();
        $emB = $this->freshEntityManager();
        $slotA = $emA->find(ReleasedOperatingRoomSlot::class, $slot->getId());
        $slotB = $emB->find(ReleasedOperatingRoomSlot::class, $slot->getId());
        $this->reservationFor($emA)->requestCancellation($slotA, $emA->find(User::class, $bruno->getId()), 'Congrès');
        try {
            $this->reservationFor($emB)->requestCancellation($slotB, $emB->find(User::class, $bruno->getId()), 'Congrès (bis)');
            self::fail('Only one pending request per room.');
        } catch (FreePostConflictException $e) {
            self::assertSame(FreePostConflictException::CANCELLATION_PENDING, $e->getErrorCode());
        }
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM room_reservation_cancellation_request WHERE slot_id = ?', [$slot->getId()]));
        $requestId = (int) $this->em->getConnection()->fetchOne('SELECT id FROM room_reservation_cancellation_request WHERE slot_id = ?', [$slot->getId()]);

        // Two managers decide at the same time, each with a stale PENDING copy.
        $m1 = $this->user('ROLE_MANAGER', 'Manon');
        $m2 = $this->user('ROLE_MANAGER', 'Marc');
        $emC = $this->freshEntityManager();
        $emD = $this->freshEntityManager();
        $reqC = $emC->find(RoomReservationCancellationRequest::class, $requestId);
        $reqD = $emD->find(RoomReservationCancellationRequest::class, $requestId);
        $this->reservationFor($emC)->accept($reqC, $emC->find(User::class, $m1->getId()), true, null);
        try {
            $this->reservationFor($emD)->refuse($reqD, $emD->find(User::class, $m2->getId()), 'Trop tard');
            self::fail('Only one decision per request.');
        } catch (FreePostConflictException $e) {
            self::assertSame(FreePostConflictException::CANCELLATION_DECIDED, $e->getErrorCode());
        }
        $row = $this->em->getConnection()->fetchAssociative('SELECT status, decided_by_id, pending_slot_id FROM room_reservation_cancellation_request WHERE id = ?', [$requestId]);
        self::assertSame('ACCEPTED', $row['status']);
        self::assertSame((string) $m1->getId(), (string) $row['decided_by_id']);
        self::assertNull($row['pending_slot_id']);
        self::assertSame('CANCELLED', $this->em->getConnection()->fetchOne('SELECT status FROM mission WHERE surgeon_id = ?', [$bruno->getId()]));
        self::assertSame('AVAILABLE', $this->em->getConnection()->fetchOne('SELECT status FROM released_operating_room_slot WHERE id = ?', [$slot->getId()]));
        foreach ([$emA, $emB, $emC, $emD] as $em) {
            $em->getConnection()->close();
        }
    }

    public function test_the_database_refuses_one_mission_carrying_two_reservations(): void
    {
        [$site, $slot] = $this->freePostDate();
        $bruno = $this->surgeon($site, 'Bruno');
        $this->takeoverFor($this->em)->takeOver($slot, $bruno);
        $missionId = (int) $this->em->getConnection()->fetchOne('SELECT takeover_mission_id FROM released_operating_room_slot WHERE id = ?', [$slot->getId()]);
        $other = (int) $this->em->getConnection()->fetchOne('SELECT id FROM released_operating_room_slot WHERE free_post_id = ? AND id <> ? LIMIT 1', [$slot->getFreePost()->getId(), $slot->getId()]);

        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->em->getConnection()->executeStatement('UPDATE released_operating_room_slot SET takeover_mission_id = ? WHERE id = ?', [$missionId, $other]);
    }

    // ── Wiring on independent connections ────────────────────────────────────

    private function freshEntityManager(): EntityManagerInterface
    {
        return new \Doctrine\ORM\EntityManager(
            \Doctrine\DBAL\DriverManager::getConnection($this->em->getConnection()->getParams()),
            $this->em->getConfiguration(),
        );
    }

    private function postDeployFor(EntityManagerInterface $em): MissionPostDeployService
    {
        return new MissionPostDeployService($em, self::getContainer()->get(MessageBusInterface::class), new AuditService($em), new MissionEligibilityService($em));
    }

    private function takeoverFor(EntityManagerInterface $em): ReleasedRoomSlotTakeoverService
    {
        return new ReleasedRoomSlotTakeoverService(
            $em,
            $this->postDeployFor($em),
            new MissionEligibilityService($em),
            self::getContainer()->get(PlanningConflictDetectionService::class),
            new AuditService($em),
            self::getContainer()->get(MessageBusInterface::class),
        );
    }

    private function reservationFor(EntityManagerInterface $em): FreePostReservationService
    {
        $granted = new class implements AuthorizationCheckerInterface {
            public function isGranted(mixed $attribute, mixed $subject = null): bool
            {
                return true;
            }
        };

        return new FreePostReservationService(
            $em,
            $this->postDeployFor($em),
            new FreeSchedulePostService($em, new AuditService($em)),
            new AuditService($em),
            self::getContainer()->get(MessageBusInterface::class),
            $granted,
            new NullLogger(),
        );
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    /** @return array{0: Hospital, 1: ReleasedOperatingRoomSlot} a free post with two future dates */
    private function freePostDate(): array
    {
        $site = (new Hospital())->setName('D194Conc ' . bin2hex(random_bytes(3)));
        $this->em->persist($site);
        $this->em->flush();
        $this->created['sites'][] = (int) $site->getId();
        $manager = $this->user('ROLE_MANAGER', 'Creator');
        $day = (new \DateTimeImmutable('today'))->modify('+4 days');

        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setInterval(1)
            ->setWeekdays([(int) $day->format('N')])->setAnchorDate($day)->setMonthWeeks([]);
        $post = (new FreeSchedulePost())->setTitle('Concurrence')->setSite($site)->setType(MissionType::BLOCK)->setPeriod(ShiftPeriod::MATIN)
            ->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('13:00'))
            ->setRecurrence($rule)->setStartDate($day)->setEndDate($day->modify('+7 days'))->setCreatedBy($manager);
        $this->em->persist($post);
        $this->em->flush();
        (new FreeSchedulePostService($this->em, new AuditService($this->em)))->materialize($post);

        $slot = $this->em->getRepository(ReleasedOperatingRoomSlot::class)->findOneBy(['freePost' => $post, 'occurrenceDate' => $day]);
        self::assertNotNull($slot);
        self::assertSame(ReleasedRoomSlotSource::FREE_POST, $slot->getSource());
        self::assertSame(FreePostStatus::ACTIVE, $post->getStatus());

        return [$site, $slot];
    }

    private function surgeon(Hospital $site, string $firstname): User
    {
        $u = $this->user('ROLE_SURGEON', $firstname);
        $sm = (new SiteMembership())->setUser($u)->setSite($site)->setSiteRole('SURGEON');
        $this->em->persist($sm);
        $this->em->flush();

        return $u;
    }

    private function user(string $role, string $firstname): User
    {
        $u = (new User())->setEmail('d194conc-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)
            ->setFirstname($firstname)->setLastname('Conc')->setPassword('x');
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = (int) $u->getId();

        return $u;
    }

    private function missionCount(Hospital $site): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM mission WHERE site_id = ?', [$site->getId()]);
    }
}
