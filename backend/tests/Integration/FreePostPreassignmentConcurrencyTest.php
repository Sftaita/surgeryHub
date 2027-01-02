<?php

namespace App\Tests\Integration;

use App\Entity\FreePostPreassignment;
use App\Entity\FreeSchedulePost;
use App\Entity\Hospital;
use App\Entity\RecurrenceRule;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\MissionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\ShiftPeriod;
use App\Exception\FreePostConflictException;
use App\Service\AuditService;
use App\Service\Availability\InstrumentistCommitmentReader;
use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\Availability\InstrumentistScheduleLock;
use App\Service\Availability\PreassignmentCommitmentSource;
use App\Service\FreePostPreassignmentService;
use App\Service\FreeSchedulePostService;
use App\Service\MissionEligibilityService;
use App\Service\MissionPostDeployService;
use App\Service\PlanningConflictDetectionService;
use App\Service\ReleasedRoomSlotTakeoverService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * D-194 (lot 04) — réservation, réponse, désistement et libération automatique au même moment, sur deux connexions réelles :
 * chacune a lu la situation avant que l'autre ne l'écrive. La première écrit, la seconde constate le nouvel état.
 */
final class FreePostPreassignmentConcurrencyTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Hospital $site;
    /** @var array<string, User> */
    private array $people = [];
    /** @var list<ReleasedOperatingRoomSlot> */
    private array $slots;
    private FreeSchedulePost $post;
    /** @var list<EntityManagerInterface> */
    private array $others = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->site = (new Hospital())->setName('PreConc ' . bin2hex(random_bytes(3)));
        $this->em->persist($this->site);
        foreach (['manager' => 'ROLE_MANAGER', 'surgeon' => 'ROLE_SURGEON', 'ines' => 'ROLE_INSTRUMENTIST'] as $name => $role) {
            $u = (new User())->setEmail('preconc-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)->setFirstname(ucfirst($name))->setLastname('Conc')->setPassword('x');
            $this->em->persist($u);
            $this->em->persist((new SiteMembership())->setUser($u)->setSite($this->site)->setSiteRole($role === 'ROLE_SURGEON' ? 'SURGEON' : 'INSTRUMENTIST'));
            $this->people[$name] = $u;
        }
        $day = (new \DateTimeImmutable('today'))->modify('+30 days');
        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setInterval(1)->setWeekdays([(int) $day->format('N')])->setAnchorDate($day)->setMonthWeeks([]);
        $this->post = (new FreeSchedulePost())->setTitle('Concurrence')->setSite($this->site)->setType(MissionType::BLOCK)->setPeriod(ShiftPeriod::JOURNEE)
            ->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('18:00'))->setRecurrence($rule)->setStartDate($day)->setEndDate($day->modify('+7 days'))->setCreatedBy($this->people['manager']);
        $this->em->persist($this->post);
        $this->em->flush();
        (new FreeSchedulePostService($this->em, new AuditService($this->em)))->materialize($this->post);
        $this->slots = $this->em->getRepository(ReleasedOperatingRoomSlot::class)->findBy(['freePost' => $this->post], ['occurrenceDate' => 'ASC']);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        foreach ($this->others as $em) {
            $em->getConnection()->close();
        }
        $db = $this->em->getConnection();
        $site = [$this->site->getId()];
        $ids = array_map(static fn (User $u) => $u->getId(), array_values($this->people));
        $db->executeStatement('DELETE p FROM free_post_preassignment p JOIN released_operating_room_slot s ON s.id = p.occurrence_id WHERE s.site_id = ?', $site);
        $db->executeStatement('DELETE FROM released_operating_room_slot WHERE site_id = ?', $site);
        foreach (['audit_event', 'mission_publication', 'mission_assignment'] as $table) {
            $db->executeStatement("DELETE t FROM {$table} t JOIN mission m ON m.id = t.mission_id WHERE m.site_id = ?", $site);
        }
        $db->executeStatement('DELETE FROM mission WHERE site_id = ?', $site);
        $db->executeStatement('DELETE FROM free_schedule_post WHERE site_id = ?', $site);
        $db->executeStatement('DELETE FROM audit_event WHERE actor_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        $db->executeStatement('DELETE FROM site_membership WHERE site_id = ?', $site);
        $db->executeStatement('DELETE FROM user WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        $db->executeStatement('DELETE FROM hospital WHERE id = ?', $site);
        parent::tearDown();
    }

    public function test_reservation_then_a_stale_acceptance(): void
    {
        $id = $this->offer(0);
        [$emA, $emB] = [$this->other(), $this->other()];
        $stale = $emB->find(FreePostPreassignment::class, $id);
        $this->reserve($emA, 0);
        $answer = $this->service($emB)->answer([$stale], true, $this->in($emB, 'ines'));
        self::assertSame([], $answer['done']);
        self::assertSame([['ENDED', 'RESERVED_BEFORE_ANSWER']], $this->rows());
        self::assertSame([['OPEN', null]], $this->missions());
    }

    public function test_acceptance_then_a_stale_reservation_gives_her_the_mission(): void
    {
        $id = $this->offer(0);
        [$emA, $emB] = [$this->other(), $this->other()];
        $emB->find(FreePostPreassignment::class, $id); // B lit PENDING
        $this->service($emA)->answer([$emA->find(FreePostPreassignment::class, $id)], true, $this->in($emA, 'ines'));
        $this->reserve($emB, 0);
        self::assertSame([['CONVERTED', null]], $this->rows());
        self::assertSame([['ASSIGNED', $this->people['ines']->getId()]], $this->missions());
    }

    public function test_withdrawal_and_reservation_at_the_same_time_always_keep_the_reservation(): void
    {
        foreach ([true, false] as $i => $withdrawFirst) {
            $id = $this->offer((int) $i, accept: true);
            [$emA, $emB] = [$this->other(), $this->other()];
            $row = $emA->find(FreePostPreassignment::class, $id);
            if ($withdrawFirst) {
                $emB->find(FreePostPreassignment::class, $id);
                $this->service($emA)->withdraw($row, $this->in($emA, 'ines'));
                $this->reserve($emB, (int) $i);
            } else {
                $this->reserve($emB, (int) $i);
                $this->service($emA)->withdraw($row, $this->in($emA, 'ines'));
            }
        }
        self::assertSame([['ENDED', 'INSTRUMENTIST_WITHDREW'], ['CONVERTED', null]], $this->rows());
        self::assertSame([['OPEN', null], ['OPEN', null]], $this->missions());
        self::assertSame(['CLAIMED', 'CLAIMED'], $this->em->getConnection()->fetchFirstColumn('SELECT status FROM released_operating_room_slot WHERE site_id = ? ORDER BY occurrence_date', [$this->site->getId()]));
    }

    public function test_automatic_release_and_reservation_at_the_same_time(): void
    {
        $this->offer(0, accept: true);
        $this->offer(1, accept: true);
        // La réservation passe d'abord, la veille de l'échéance ; la commande, lancée sur un état périmé, ne libère plus personne.
        Clock::set(new MockClock($this->slots[0]->getOccurrenceDate()->modify('-15 days')->format('Y-m-d') . ' 22:00:00'));
        [$emA, $emB] = [$this->other(), $this->other()];
        $emB->getRepository(FreePostPreassignment::class)->findAll();
        $this->reserve($emA, 0);
        // Le jour de l'échéance de la 2e date, la réservation arrive avant la commande nocturne : personne n'est affecté d'office.
        Clock::set(new MockClock($this->slots[1]->getOccurrenceDate()->modify('-14 days')->format('Y-m-d') . ' 00:05:00'));
        $this->reserve($emA, 1);
        $this->service($emB)->expireDue($emB->find(FreeSchedulePost::class, $this->post->getId()));
        self::assertSame([['CONVERTED', null], ['ENDED', 'RELEASE_DEADLINE']], $this->rows());
        self::assertSame([['ASSIGNED', $this->people['ines']->getId()], ['OPEN', null]], $this->missions());
    }

    public function test_a_stale_withdrawal_never_releases_the_person_who_replaced_her(): void
    {
        $id = $this->offer(0, accept: true);
        $mission = $this->reserve($this->other(), 0);
        $emB = $this->other();
        $row = $emB->find(FreePostPreassignment::class, $id);
        $row->getMission()->getInstrumentist()->getFirstname(); // B la voit encore affectée
        $this->em->getConnection()->executeStatement('UPDATE mission SET instrumentist_id = ? WHERE id = ?', [$this->people['manager']->getId(), $mission]);
        try {
            $this->service($emB)->withdraw($row, $this->in($emB, 'ines'));
            self::fail('Le désistement devait être refusé.');
        } catch (FreePostConflictException) {
        }
        self::assertSame([['ASSIGNED', $this->people['manager']->getId()]], $this->missions());
    }

    public function test_one_live_line_per_date_is_enforced_by_the_database(): void
    {
        $this->offer(0);
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->em->persist(new FreePostPreassignment($this->slots[0], $this->people['ines'], 'x', $this->people['manager'], new \DateTimeImmutable(), new \DateTimeImmutable(), new \DateTimeImmutable()));
        $this->em->flush();
    }

    // ── Aides ────────────────────────────────────────────────────────────────

    private function offer(int $index, bool $accept = false): int
    {
        $em = $this->other();
        $service = $this->service($em);
        $row = $service->offer($em->find(FreeSchedulePost::class, $this->post->getId()), (int) $this->people['ines']->getId(), [(int) $this->slots[$index]->getId()], $this->in($em, 'manager'))['offered'][0];
        if ($accept) {
            self::assertCount(1, $service->answer([$row], true, $this->in($em, 'ines'))['done']);
        }

        return (int) $row->getId();
    }

    private function reserve(EntityManagerInterface $em, int $index): int
    {
        $slot = $em->find(ReleasedOperatingRoomSlot::class, $this->slots[$index]->getId());
        $takeover = new ReleasedRoomSlotTakeoverService($em, $this->postDeploy($em), $this->eligibility($em), self::getContainer()->get(PlanningConflictDetectionService::class), new AuditService($em),
            self::getContainer()->get(MessageBusInterface::class), preassignments: $this->service($em));

        return (int) $takeover->takeOver($slot, $this->in($em, 'surgeon'))->getTakeoverMission()->getId();
    }

    private function service(EntityManagerInterface $em): FreePostPreassignmentService
    {
        $reader = new InstrumentistCommitmentReader($em, [new PreassignmentCommitmentSource($em)]);

        return new FreePostPreassignmentService($em, new InstrumentistEngagementGuard($em, $this->eligibility($em), new InstrumentistScheduleLock($em), $reader), $this->eligibility($em), $this->postDeploy($em),
            new AuditService($em), self::getContainer()->get(MessageBusInterface::class), new NullLogger());
    }

    private function postDeploy(EntityManagerInterface $em): MissionPostDeployService
    {
        return new MissionPostDeployService($em, self::getContainer()->get(MessageBusInterface::class), new AuditService($em), $this->eligibility($em));
    }

    private function eligibility(EntityManagerInterface $em): MissionEligibilityService
    {
        return new MissionEligibilityService($em, new InstrumentistCommitmentReader($em, [new PreassignmentCommitmentSource($em)]));
    }

    private function in(EntityManagerInterface $em, string $who): User
    {
        return $em->find(User::class, $this->people[$who]->getId());
    }

    private function other(): EntityManagerInterface
    {
        return $this->others[] = new EntityManager(DriverManager::getConnection($this->em->getConnection()->getParams()), $this->em->getConfiguration());
    }

    /** @return list<array{0: string, 1: ?string}> par date */
    private function rows(): array
    {
        return array_map('array_values', $this->em->getConnection()->fetchAllAssociative(
            'SELECT p.status, p.end_reason FROM free_post_preassignment p JOIN released_operating_room_slot s ON s.id = p.occurrence_id WHERE s.site_id = ? ORDER BY s.occurrence_date, p.id', [$this->site->getId()]));
    }

    /** @return list<array{0: string, 1: ?int}> par date */
    private function missions(): array
    {
        return array_map(static fn (array $r) => [$r['status'], $r['instrumentist_id'] !== null ? (int) $r['instrumentist_id'] : null], $this->em->getConnection()->fetchAllAssociative(
            'SELECT status, instrumentist_id FROM mission WHERE site_id = ? ORDER BY start_at', [$this->site->getId()]));
    }
}
