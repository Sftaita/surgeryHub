<?php

namespace App\Tests\Integration;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningVersion;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\EligibilityReason;
use App\Enum\EmploymentType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningVersionStatus;
use App\Enum\SchedulePrecision;
use App\Exception\InstrumentistIneligibleException;
use App\Exception\MissionClaimIneligibleException;
use App\Service\AuditService;
use App\Service\MissionEligibilityService;
use App\Service\MissionPostDeployService;
use App\Service\PlanningDeploymentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * D-196 — the same instrumentist engaged concurrently, on two REAL MySQL connections
 * (same technique as RoomTakeoverConcurrencyTest / IncompatibilityConcurrencyTest).
 *
 * Before D-196 each path only locked its own mission row and checked her schedule outside any
 * lock: two overlapping missions (here on two different sites) could both be given to her.
 * Now every path takes InstrumentistScheduleLock in its writing transaction and re-reads her
 * engagements under it:
 *   1. while a transaction engaging her is open, any other engagement of her WAITS (here: the
 *      lock wait times out → explicit 409), it never slips through;
 *   2. once the first commits, the second — even with entities loaded before that commit
 *      (the real HTTP race window) — sees the new engagement and is refused.
 */
final class InstrumentistScheduleConcurrencyTest extends KernelTestCase
{
    private const LOCK_TIMEOUT_SECONDS = 2;

    private EntityManagerInterface $em;
    /** @var array{users: int[], sites: int[], versions: int[]} */
    private array $created = ['users' => [], 'sites' => [], 'versions' => []];
    /** @var EntityManagerInterface[] */
    private array $connections = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $em) {
            if ($em->getConnection()->isTransactionActive()) {
                $em->getConnection()->rollBack();
            }
            $em->getConnection()->close();
        }
        $this->em->clear();
        $conn = $this->em->getConnection();
        if ($conn->isTransactionActive()) {
            $conn->rollBack();
        }
        $users = implode(',', $this->created['users'] ?: [0]);
        $sites = implode(',', $this->created['sites'] ?: [0]);
        $missions = implode(',', array_map('intval', $conn->fetchFirstColumn(
            "SELECT id FROM mission WHERE surgeon_id IN ($users) OR instrumentist_id IN ($users) OR site_id IN ($sites)",
        )) ?: [0]);
        foreach ([
            "DELETE FROM notification_event WHERE mission_id IN ($missions) OR user_id IN ($users)",
            "DELETE FROM planning_alert WHERE mission_id IN ($missions)",
            "DELETE FROM audit_event WHERE mission_id IN ($missions) OR actor_id IN ($users)",
            "DELETE FROM mission_claim WHERE mission_id IN ($missions)",
            "DELETE FROM mission_publication WHERE mission_id IN ($missions)",
            "DELETE FROM mission_assignment WHERE mission_id IN ($missions)",
            "DELETE FROM mission WHERE id IN ($missions)",
            "DELETE FROM planning_deployment WHERE deployed_by_id IN ($users)",
            'DELETE FROM planning_version WHERE id IN (' . implode(',', $this->created['versions'] ?: [0]) . ')',
            "DELETE FROM site_membership WHERE user_id IN ($users)",
            "DELETE FROM activity_event WHERE actor_id IN ($users)",
            "DELETE FROM `user` WHERE id IN ($users)",
            "DELETE FROM hospital WHERE id IN ($sites)",
        ] as $sql) {
            try {
                $conn->executeStatement($sql);
            } catch (\Throwable) {
                // best effort: a table absent from this schema version is simply skipped
            }
        }
        parent::tearDown();
    }

    // ── Wiring ───────────────────────────────────────────────────────────────

    private function connection(): EntityManagerInterface
    {
        $em = new \Doctrine\ORM\EntityManager(
            \Doctrine\DBAL\DriverManager::getConnection($this->em->getConnection()->getParams()),
            $this->em->getConfiguration(),
        );
        $em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT_SECONDS);
        $this->connections[] = $em;

        return $em;
    }

    private function postDeploy(EntityManagerInterface $em): MissionPostDeployService
    {
        return new MissionPostDeployService($em, self::getContainer()->get(MessageBusInterface::class), new AuditService($em), new MissionEligibilityService($em));
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role, Hospital ...$sites): User
    {
        $u = new User();
        $u->setEmail('d196conc-' . bin2hex(random_bytes(4)) . '@surgicalhub.test');
        $u->setRoles([$role]);
        $u->setActive(true);
        $u->setFirstname('D196');
        $u->setLastname($role);
        $u->setEmploymentType($role === 'ROLE_INSTRUMENTIST' ? EmploymentType::FREELANCER : null);
        $this->em->persist($u);
        foreach ($sites as $site) {
            $m = new SiteMembership();
            $m->setUser($u)->setSite($site)->setSiteRole('INSTRUMENTIST');
            $this->em->persist($m);
        }
        $this->em->flush();
        $this->created['users'][] = $u->getId();

        return $u;
    }

    private function site(): Hospital
    {
        $h = new Hospital();
        $h->setName('D196 ' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->created['sites'][] = $h->getId();

        return $h;
    }

    private function mission(Hospital $site, MissionStatus $status, string $day, string $from, string $to, ?User $instrumentist = null, ?PlanningVersion $version = null): Mission
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $surgeon = $this->user('ROLE_SURGEON');
        $m = new Mission();
        $m->setSite($site)->setSurgeon($surgeon)->setCreatedBy($surgeon)->setType(MissionType::BLOCK)
            ->setSchedulePrecision(SchedulePrecision::EXACT)->setStatus($status)->setInstrumentist($instrumentist)
            ->setStartAt(new \DateTimeImmutable("$day $from", $tz))->setEndAt(new \DateTimeImmutable("$day $to", $tz))
            ->setPlanningVersion($version);
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    private function day(): string
    {
        return (new \DateTimeImmutable('+20 days'))->format('Y-m-d');
    }

    private function statusOf(int $missionId): array
    {
        return $this->em->getConnection()->fetchAssociative('SELECT status, instrumentist_id FROM mission WHERE id = ?', [$missionId]);
    }

    /** Opens a transaction on a new connection and leaves the claim of $mission by $who in it (locks held). */
    private function holdClaim(Mission $mission, User $who): EntityManagerInterface
    {
        $em = $this->connection();
        $em->getConnection()->beginTransaction();
        $this->postDeploy($em)->claim($em->find(Mission::class, $mission->getId()), $em->find(User::class, $who->getId()));

        return $em;
    }

    // ── 1. claim / claim — two sites, same instrumentist ─────────────────────

    public function test_two_overlapping_claims_by_the_same_instrumentist_on_two_sites_only_one_wins(): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $a = $this->mission($siteA, MissionStatus::OPEN, $this->day(), '08:00', '13:00');
        $b = $this->mission($siteB, MissionStatus::OPEN, $this->day(), '11:00', '16:00');

        // The loser loads everything BEFORE the winner commits (the real HTTP race window).
        $loser = $this->connection();
        $staleB = $loser->find(Mission::class, $b->getId());
        $staleX = $loser->find(User::class, $x->getId());

        $winner = $this->holdClaim($a, $x);

        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->claim($waiting->find(Mission::class, $b->getId()), $waiting->find(User::class, $x->getId()));
            self::fail('A concurrent engagement of the same person must wait for the first one.');
        } catch (ConflictHttpException $e) {
            self::assertStringContainsString('en cours de modification', $e->getMessage(), 'lock wait timed out → explicit 409');
        }

        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->claim($staleB, $staleX);
            self::fail('Once the first claim is committed, the overlapping one must be refused.');
        } catch (MissionClaimIneligibleException $e) {
            self::assertContains(EligibilityReason::SCHEDULE_CONFLICT, $e->getReasons());
        }

        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => (string) $x->getId()], array_map('strval', $this->statusOf($a->getId())));
        self::assertSame('OPEN', $this->statusOf($b->getId())['status']);
        self::assertNull($this->statusOf($b->getId())['instrumentist_id']);
    }

    // ── 2. claim / manager assignment ────────────────────────────────────────

    public function test_a_manager_assignment_waits_for_a_concurrent_claim_then_is_refused(): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $manager = $this->user('ROLE_MANAGER');
        $a = $this->mission($siteA, MissionStatus::OPEN, $this->day(), '08:00', '13:00');
        $b = $this->mission($siteB, MissionStatus::OPEN, $this->day(), '12:00', '15:00');

        $loser = $this->connection();
        $staleB = $loser->find(Mission::class, $b->getId());
        $staleManager = $loser->find(User::class, $manager->getId());

        $winner = $this->holdClaim($a, $x);
        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->assign($waiting->find(Mission::class, $b->getId()), $waiting->find(User::class, $manager->getId()), $x->getId());
            self::fail('The assignment must wait for the claim in progress.');
        } catch (ConflictHttpException) {
        }
        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->assign($staleB, $staleManager, $x->getId());
            self::fail('The assignment must see the committed claim.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertNull($this->statusOf($b->getId())['instrumentist_id']);
    }

    // ── 3. assignment / reassignment ─────────────────────────────────────────

    public function test_a_reassignment_waits_for_a_concurrent_assignment_then_is_refused(): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $y = $this->user('ROLE_INSTRUMENTIST', $siteB);
        $manager = $this->user('ROLE_MANAGER');
        $a = $this->mission($siteA, MissionStatus::OPEN, $this->day(), '08:00', '13:00');
        $b = $this->mission($siteB, MissionStatus::ASSIGNED, $this->day(), '09:00', '12:00', $y);

        $loser = $this->connection();
        $staleB = $loser->find(Mission::class, $b->getId());
        $staleManager = $loser->find(User::class, $manager->getId());

        $winner = $this->connection();
        $winner->getConnection()->beginTransaction();
        $this->postDeploy($winner)->assign($winner->find(Mission::class, $a->getId()), $winner->find(User::class, $manager->getId()), $x->getId());

        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->reassign($waiting->find(Mission::class, $b->getId()), $waiting->find(User::class, $manager->getId()), $x->getId());
            self::fail('The reassignment must wait for the assignment in progress.');
        } catch (ConflictHttpException) {
        }
        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->reassign($staleB, $staleManager, $x->getId());
            self::fail('The reassignment must see the committed assignment.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertSame((string) $y->getId(), (string) $this->statusOf($b->getId())['instrumentist_id'], 'her mission stays with Y');
    }

    // ── 4. deployment / engagement in progress ───────────────────────────────

    public function test_a_deployment_waits_for_an_engagement_in_progress_of_its_instrumentists_and_activates_nothing(): void
    {
        $site = $this->site();
        $x = $this->user('ROLE_INSTRUMENTIST', $site);
        $manager = $this->user('ROLE_MANAGER');

        $start = new \DateTimeImmutable('first day of next month');
        $version = new PlanningVersion();
        $version->setSite($site)->setPeriodStart($start)->setPeriodEnd($start->modify('last day of this month'))
            ->setGeneratedBy($manager)->setStatus(PlanningVersionStatus::DRAFT)->setVersionNumber(1);
        $this->em->persist($version);
        $this->em->flush();
        $this->created['versions'][] = $version->getId();
        $draft = $this->mission($site, MissionStatus::DRAFT, $start->modify('+2 days')->format('Y-m-d'), '08:00', '13:00', $x, $version);
        $open = $this->mission($site, MissionStatus::OPEN, $start->modify('+9 days')->format('Y-m-d'), '08:00', '13:00');

        $holder = $this->holdClaim($open, $x); // her schedule is being changed elsewhere

        $this->em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT_SECONDS);
        try {
            self::getContainer()->get(PlanningDeploymentService::class)->deploy(
                $version->getPeriodStart()->format('Y-m-d'), $version->getPeriodEnd()->format('Y-m-d'),
                $site->getId(), $manager, $version->getId(),
            );
            self::fail('The deployment must wait for the engagement in progress of its instrumentist.');
        } catch (ConflictHttpException) {
        }
        self::assertSame('DRAFT', $this->em->getConnection()->fetchOne('SELECT status FROM planning_version WHERE id = ?', [$version->getId()]), 'nothing activated');
        self::assertSame('DRAFT', $this->statusOf($draft->getId())['status'], 'nothing published');

        $holder->getConnection()->commit();
        $this->em->clear();

        $result = self::getContainer()->get(PlanningDeploymentService::class)->deploy(
            $version->getPeriodStart()->format('Y-m-d'), $version->getPeriodEnd()->format('Y-m-d'),
            $site->getId(), $this->em->find(User::class, $manager->getId()), $version->getId(),
        );
        self::assertSame(1, $result['missionCount']);
        self::assertSame('ASSIGNED', $this->statusOf($draft->getId())['status']);
    }

    // ── 6. schedule change / claim (D-196 revision of D-091) ─────────────────

    public function test_a_claim_waits_for_a_schedule_change_in_progress_then_is_refused(): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $manager = $this->user('ROLE_MANAGER');
        $a = $this->mission($siteA, MissionStatus::ASSIGNED, $this->day(), '08:00', '10:00', $x);
        $b = $this->mission($siteB, MissionStatus::OPEN, $this->day(), '11:00', '13:00');
        $tz = new \DateTimeZone('Europe/Brussels');

        $loser = $this->connection();
        $staleB = $loser->find(Mission::class, $b->getId());
        $staleX = $loser->find(User::class, $x->getId());

        // Winner: extends A to 12:00 (over B's slot), not committed yet.
        $winner = $this->connection();
        $winner->getConnection()->beginTransaction();
        $this->postDeploy($winner)->updateSchedule(
            $winner->find(Mission::class, $a->getId()), $winner->find(User::class, $manager->getId()),
            null, new \DateTimeImmutable($this->day() . ' 12:00', $tz), null, null, false,
        );

        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->claim($waiting->find(Mission::class, $b->getId()), $waiting->find(User::class, $x->getId()));
            self::fail('The claim must wait for the schedule change in progress.');
        } catch (ConflictHttpException $e) {
            self::assertStringContainsString('en cours de modification', $e->getMessage());
        }
        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->claim($staleB, $staleX);
            self::fail('The claim must see the committed schedule change.');
        } catch (MissionClaimIneligibleException $e) {
            self::assertContains(EligibilityReason::SCHEDULE_CONFLICT, $e->getReasons());
        }
        self::assertSame('OPEN', $this->statusOf($b->getId())['status']);
    }

    public function test_a_schedule_change_waits_for_a_concurrent_claim_then_is_refused(): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $manager = $this->user('ROLE_MANAGER');
        $a = $this->mission($siteA, MissionStatus::ASSIGNED, $this->day(), '08:00', '10:00', $x);
        $b = $this->mission($siteB, MissionStatus::OPEN, $this->day(), '11:00', '13:00');
        $tz = new \DateTimeZone('Europe/Brussels');

        $loser = $this->connection();
        $staleA = $loser->find(Mission::class, $a->getId());
        $staleManager = $loser->find(User::class, $manager->getId());

        $winner = $this->holdClaim($b, $x);
        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->updateSchedule(
                $waiting->find(Mission::class, $a->getId()), $waiting->find(User::class, $manager->getId()),
                null, new \DateTimeImmutable($this->day() . ' 12:00', $tz), null, null, false,
            );
            self::fail('The schedule change must wait for the claim in progress.');
        } catch (ConflictHttpException) {
        }
        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->updateSchedule($staleA, $staleManager, null, new \DateTimeImmutable($this->day() . ' 12:00', $tz), null, null, false);
            self::fail('The schedule change must see the committed claim.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertSame('10:00', substr((string) $this->em->getConnection()->fetchOne('SELECT end_at FROM mission WHERE id = ?', [$a->getId()]), 11, 5), 'A keeps its slot');
    }

    // ── 7. schedule change / manager assignment ──────────────────────────────

    public function test_a_manager_assignment_waits_for_a_schedule_change_in_progress_then_is_refused(): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $manager = $this->user('ROLE_MANAGER');
        $a = $this->mission($siteA, MissionStatus::ASSIGNED, $this->day(), '08:00', '10:00', $x);
        $b = $this->mission($siteB, MissionStatus::OPEN, $this->day(), '11:00', '13:00');
        $tz = new \DateTimeZone('Europe/Brussels');

        $loser = $this->connection();
        $staleB = $loser->find(Mission::class, $b->getId());
        $staleManager = $loser->find(User::class, $manager->getId());

        $winner = $this->connection();
        $winner->getConnection()->beginTransaction();
        $this->postDeploy($winner)->updateSchedule(
            $winner->find(Mission::class, $a->getId()), $winner->find(User::class, $manager->getId()),
            null, new \DateTimeImmutable($this->day() . ' 12:00', $tz), null, null, false,
        );

        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->assign($waiting->find(Mission::class, $b->getId()), $waiting->find(User::class, $manager->getId()), $x->getId());
            self::fail('The assignment must wait for the schedule change in progress.');
        } catch (ConflictHttpException) {
        }
        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->assign($staleB, $staleManager, $x->getId());
            self::fail('The assignment must see the committed schedule change.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertNull($this->statusOf($b->getId())['instrumentist_id']);
    }

    // ── 8. deterministic lock order: crossed batches wait, never deadlock ────

    public function test_two_transactions_locking_the_same_instrumentists_in_reverse_order_wait_instead_of_deadlocking(): void
    {
        $site = $this->site();
        $x = $this->user('ROLE_INSTRUMENTIST', $site);
        $y = $this->user('ROLE_INSTRUMENTIST', $site);

        $first = $this->connection();
        $first->getConnection()->beginTransaction();
        (new \App\Service\Availability\InstrumentistScheduleLock($first))->acquire($y->getId(), $x->getId());

        $second = $this->connection();
        $second->getConnection()->beginTransaction();
        $started = microtime(true);
        try {
            (new \App\Service\Availability\InstrumentistScheduleLock($second))->acquire($x->getId(), $y->getId());
            self::fail('The second batch must wait for the first one.');
        } catch (ConflictHttpException $e) {
            // A lock WAIT (timeout), not a deadlock: both acquire by ascending id in one statement.
            self::assertGreaterThanOrEqual(self::LOCK_TIMEOUT_SECONDS - 0.5, microtime(true) - $started);
        }
        $first->getConnection()->commit();
        $second->getConnection()->rollBack();

        $third = $this->connection();
        $third->getConnection()->beginTransaction();
        (new \App\Service\Availability\InstrumentistScheduleLock($third))->acquire($x->getId(), $y->getId());
        $third->getConnection()->commit();
        self::assertTrue(true, 'free again once the first batch committed');
    }

    // ── 9. a real deadlock in a multi-person batch (absence reaction / Mode Modification) ──

    /**
     * A batch transaction that engages a SECOND instrumentist on its way (reactions to an
     * absence, Mode Modification lines) can cross another transaction locking the same two
     * people in the reverse order. InnoDB breaks the cycle by rolling the lighter one back. Here
     * the batch (few rows) is the victim against a heavier concurrent transaction in another
     * PHP process: it must get an explicit 409, leave no partial write, dispatch nothing, and
     * succeed when simply run again.
     */
    public function test_a_deadlocked_multi_person_batch_is_rolled_back_whole_answers_409_dispatches_nothing_and_succeeds_on_retry(): void
    {
        $site = $this->site();
        $x = $this->user('ROLE_INSTRUMENTIST', $site);
        $y = $this->user('ROLE_INSTRUMENTIST', $site);
        $manager = $this->user('ROLE_MANAGER');
        $a = $this->mission($site, MissionStatus::OPEN, $this->day(), '08:00', '12:00');
        $b = $this->mission($site, MissionStatus::OPEN, $this->day(), '13:00', '17:00');

        $conn = $this->em->getConnection();
        $conn->executeStatement('CREATE TABLE IF NOT EXISTS d196_deadlock_ballast (id INT AUTO_INCREMENT PRIMARY KEY, v INT NOT NULL)');
        $dir = sys_get_temp_dir() . '/d196dl-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $p = $conn->getParams();
        $child = $dir . '/child.php';
        file_put_contents($child, <<<'PHP'
<?php
[$self, $dsn, $user, $pass, $x, $y, $dir] = $argv;
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 20');
$pdo->beginTransaction();
$pdo->query("SELECT id FROM `user` WHERE id = $y FOR UPDATE")->fetchAll();
$pdo->exec('INSERT INTO d196_deadlock_ballast (v) VALUES ' . implode(',', array_fill(0, 3000, '(1)')));
touch("$dir/ready");
while (!file_exists("$dir/go")) { usleep(20000); }
usleep(400000);
try {
    $pdo->query("SELECT id FROM `user` WHERE id = $x FOR UPDATE")->fetchAll();
    $pdo->commit();
    file_put_contents("$dir/result", 'committed');
} catch (Throwable $e) {
    file_put_contents("$dir/result", 'failed: ' . $e->getMessage());
}
PHP);
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s', $p['host'] ?? '127.0.0.1', $p['port'] ?? 3306, $p['dbname']);
        $proc = proc_open([PHP_BINARY, $child, $dsn, (string) ($p['user'] ?? 'root'), (string) ($p['password'] ?? ''), (string) $x->getId(), (string) $y->getId(), $dir], [], $pipes);
        self::assertIsResource($proc);
        for ($i = 0; $i < 500 && !file_exists("$dir/ready"); $i++) {
            usleep(20000);
        }
        self::assertFileExists("$dir/ready", 'the concurrent transaction holds Y');

        /** @var \Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $batch = function (EntityManagerInterface $em) use ($a, $b, $x, $y, $manager, $dir): void {
            $service = $this->postDeploy($em);
            $em->getConnection()->beginTransaction();
            try {
                // 1st person: X (locked, mission A written)…
                $service->assign($em->find(Mission::class, $a->getId()), $em->find(User::class, $manager->getId()), $x->getId(), notify: false);
                @touch("$dir/go");
                // …then a 2nd person on the way: Y, held by the other transaction which now wants X.
                $service->assign($em->find(Mission::class, $b->getId()), $em->find(User::class, $manager->getId()), $y->getId(), notify: false);
                $em->getConnection()->commit();
            } catch (\Throwable $e) {
                if ($em->getConnection()->isTransactionActive()) {
                    $em->getConnection()->rollBack();
                }
                throw $e;
            }
        };

        $victim = $this->connection();
        $victim->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 20');
        try {
            $batch($victim);
            self::fail('The lighter transaction of the cycle must be chosen as the deadlock victim.');
        } catch (ConflictHttpException $e) {
            self::assertStringContainsString('en cours de modification', $e->getMessage(), 'an explicit, retryable 409');
        }

        for ($i = 0; $i < 500 && !file_exists("$dir/result"); $i++) {
            usleep(20000);
        }
        proc_close($proc);
        self::assertSame('committed', @file_get_contents("$dir/result"), 'the other transaction went through');

        // Nothing partial: mission A's assignment (done before the deadlock) is gone too.
        foreach ([$a, $b] as $m) {
            self::assertSame(['status' => 'OPEN', 'instrumentist_id' => null], $this->statusOf($m->getId()));
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM mission_assignment WHERE mission_id = ?', [$m->getId()]));
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM audit_event WHERE mission_id = ?', [$m->getId()]));
            self::assertSame(0, (int) $conn->fetchOne('SELECT COUNT(*) FROM notification_event WHERE mission_id = ?', [$m->getId()]));
        }
        self::assertSame([], $transport->getSent(), 'no message dispatched for a rolled-back batch');

        // A clean retry of the same batch succeeds.
        $batch($this->connection());
        self::assertSame((string) $x->getId(), (string) $this->statusOf($a->getId())['instrumentist_id']);
        self::assertSame((string) $y->getId(), (string) $this->statusOf($b->getId())['instrumentist_id']);
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM mission_assignment WHERE mission_id = ? AND ended_at IS NULL', [$a->getId()]));

        $conn->executeStatement('DROP TABLE IF EXISTS d196_deadlock_ballast');
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);
    }

    // ── 10. D-156 multi-room confirmation and a concurrent engagement ────────

    /**
     * D-196 Révision 3 — a DRAFT multi-room group confirmed by the manager is deployed under
     * the instrumentist's lock: an engagement of hers being written elsewhere makes the deploy
     * wait (409, nothing activated); once it is committed, the overlap with another surgeon's
     * mission is a real conflict and the deploy is refused; a clean group deploys.
     */
    public function test_a_confirmed_multi_room_group_deploys_under_lock_and_never_covers_a_concurrent_other_engagement(): void
    {
        [$site, $otherSite] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $site, $otherSite);
        $manager = $this->user('ROLE_MANAGER');
        $start = new \DateTimeImmutable('first day of next month');
        $version = new PlanningVersion();
        $version->setSite($site)->setPeriodStart($start)->setPeriodEnd($start->modify('last day of this month'))
            ->setGeneratedBy($manager)->setStatus(PlanningVersionStatus::DRAFT)->setVersionNumber(1);
        $this->em->persist($version);
        $this->em->flush();
        $this->created['versions'][] = $version->getId();

        $day = $start->modify('+2 days')->format('Y-m-d');
        $tz = new \DateTimeZone('Europe/Brussels');
        $surgeon = $this->user('ROLE_SURGEON');
        $room = function (string $from, string $to) use ($site, $surgeon, $x, $version, $day, $tz): Mission {
            $m = new Mission();
            $m->setSite($site)->setSurgeon($surgeon)->setCreatedBy($surgeon)->setType(MissionType::BLOCK)
                ->setSchedulePrecision(SchedulePrecision::EXACT)->setStatus(MissionStatus::DRAFT)->setInstrumentist($x)
                ->setStartAt(new \DateTimeImmutable("$day $from", $tz))->setEndAt(new \DateTimeImmutable("$day $to", $tz))
                ->setPlanningVersion($version);
            $this->em->persist($m);
            $this->em->flush();

            return $m;
        };
        $journee = $room('07:45', '18:00');
        $matin = $room('07:45', '13:00');
        $this->em->persist(new \App\Entity\PlanningMultiRoomConfirmation(
            $version, \App\Service\Prestation\PrestationGrouping::missionGroupFingerprint([$journee, $matin]), (int) $x->getId(),
            new \DateTimeImmutable($day), [(int) $journee->getId(), (int) $matin->getId()],
            \App\Entity\PlanningMultiRoomConfirmation::SOURCE_CONFIRMED, $manager,
        ));
        $this->em->flush();

        // Elsewhere, another engagement of hers (the next day) is being written: same lock.
        $nextDay = $start->modify('+3 days')->format('Y-m-d');
        $holder = $this->holdClaim($this->mission($otherSite, MissionStatus::OPEN, $nextDay, '08:00', '12:00'), $x);

        $deploy = fn () => self::getContainer()->get(PlanningDeploymentService::class)->deploy(
            $version->getPeriodStart()->format('Y-m-d'), $version->getPeriodEnd()->format('Y-m-d'),
            $site->getId(), $this->em->find(User::class, $manager->getId()), $version->getId(),
        );
        $this->em->getConnection()->executeStatement('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_TIMEOUT_SECONDS);
        try {
            $deploy();
            self::fail('The deploy must wait for her engagement in progress.');
        } catch (ConflictHttpException) {
        }
        self::assertSame('DRAFT', $this->statusOf($journee->getId())['status'], 'nothing published');

        $holder->getConnection()->commit();
        // Another surgeon's room overlapping the group, already hers (kept from before):
        // the confirmation covers her rooms of THIS group only.
        $elsewhere = $this->mission($otherSite, MissionStatus::ASSIGNED, $day, '14:00', '16:00', $x);
        $this->em->clear();
        try {
            $deploy();
            self::fail('Her confirmed group never covers another surgeon\'s room.');
        } catch (\App\Exception\PlanningDraftConflictException $e) {
            self::assertContains($journee->getId(), array_column($e->getConflicts(), 'missionId'));
        }
        self::assertSame('DRAFT', $this->statusOf($matin->getId())['status']);

        // The other engagement is called off: the confirmed group deploys, both rooms hers.
        $this->em->getConnection()->executeStatement("UPDATE mission SET status = 'CANCELLED' WHERE id = ?", [$elsewhere->getId()]);
        $this->em->clear();
        $result = $deploy();
        self::assertSame(2, $result['missionCount']);
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => (string) $x->getId()], array_map('strval', $this->statusOf($journee->getId())));
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => (string) $x->getId()], array_map('strval', $this->statusOf($matin->getId())));
    }

    // ── 5. the lock itself ───────────────────────────────────────────────────

    public function test_the_schedule_lock_refuses_outside_a_transaction(): void
    {
        $this->expectException(\LogicException::class);
        (new \App\Service\Availability\InstrumentistScheduleLock($this->em))->acquire(1);
    }
}
