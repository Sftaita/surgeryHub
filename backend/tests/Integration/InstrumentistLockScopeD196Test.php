<?php

namespace App\Tests\Integration;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\EmploymentType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\SchedulePrecision;
use App\EventSubscriber\ApiExceptionSubscriber;
use App\Service\Availability\InstrumentistCommitmentReader;
use App\Service\AuditService;
use App\Service\MissionEligibilityService;
use App\Service\MissionPostDeployService;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * D-196 — portée des verrous d'un engagement en cours, sur des connexions MySQL réelles.
 *
 * Défaut corrigé (révélé par la CI #110 sur une base neuve) : la relecture verrouillante des
 * engagements de la personne (FOR SHARE) suivait le plan choisi par les statistiques. Sur une
 * table de missions petite ou peu analysée, MySQL parcourait la clé primaire et verrouillait
 * TOUTES les missions lues : la prise d'une mission libre par un autre instrumentiste attendait
 * alors la fin de la transaction, jusqu'à l'erreur 1205. La lecture impose désormais l'index de
 * la personne (InstrumentistCommitmentReader::MISSION_INSTRUMENTIST_INDEX).
 *
 * Chaque scénario sensible tourne sur trois jeux : table presque vide ; volume supérieur à la
 * production (389 missions le 10/12/2026) ; instrumentiste très chargé (historique de 400 missions
 * passées sur 900). Ce dernier reproduit de façon DÉTERMINISTE le plan fautif, statistiques à
 * jour (MySQL 8.0.46 et 8.3) : la plage d'index de la personne n'étant plus sélective,
 * l'optimiseur parcourt la clé primaire — ce que le test vérifie pendant la course, avant de
 * mesurer. Le résultat ne doit dépendre ni du volume, ni des statistiques, ni de l'historique.
 */
final class InstrumentistLockScopeD196Test extends KernelTestCase
{
    private const LOCK_TIMEOUT_SECONDS = 2;

    private EntityManagerInterface $em;
    /** @var array{users: int[], sites: int[]} */
    private array $created = ['users' => [], 'sites' => []];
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
            "DELETE FROM site_membership WHERE user_id IN ($users)",
            "DELETE FROM activity_event WHERE actor_id IN ($users)",
            "DELETE FROM `user` WHERE id IN ($users)",
            "DELETE FROM hospital WHERE id IN ($sites)",
        ] as $sql) {
            try {
                $conn->executeStatement($sql);
            } catch (\Throwable) {
                // best effort : une table absente de cette version du schéma est ignorée
            }
        }
        parent::tearDown();
    }

    public static function volumes(): array
    {
        return [
            'table presque vide' => [0, 0],
            'volume supérieur à la production' => [1500, 0],
            'instrumentiste très chargé (plan fautif reproduit)' => [500, 400],
        ];
    }

    // ── 1. Les index imposés existent (sinon FORCE INDEX échouerait) ─────────

    public function test_the_forced_indexes_exist_on_the_expected_columns(): void
    {
        $columns = fn (string $table, string $index) => $this->em->getConnection()->fetchFirstColumn(
            'SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? ORDER BY seq_in_index',
            [$table, $index],
        );

        self::assertSame(['instrumentist_id'], $columns('mission', InstrumentistCommitmentReader::MISSION_INSTRUMENTIST_INDEX));
        self::assertSame(['surgeon_id', 'instrumentist_id', 'lifted_at'], $columns('surgeon_instrumentist_incompatibility', 'idx_sii_pair'));
    }

    // ── 2. Un engagement en cours ne verrouille aucune mission d'un autre ────

    #[DataProvider('volumes')]
    public function test_an_engagement_in_progress_locks_no_mission_of_another_instrumentist(int $volume, int $history): void
    {
        $site = $this->site();
        $manager = $this->user('ROLE_MANAGER');
        // Ids croissants Y < Z < W < X. Les entrées d'index de Y et Z se placent avant celles de
        // W, donc hors des intervalles qui bordent X ; W précède X immédiatement (sa ligne reste
        // libre). Les opérations aux bornes mêmes des entrées de X sont mesurées au test 2 bis.
        [$y, $z, $w, $x] = [$this->user('ROLE_INSTRUMENTIST', $site), $this->user('ROLE_INSTRUMENTIST', $site), $this->user('ROLE_INSTRUMENTIST', $site), $this->user('ROLE_INSTRUMENTIST', $site)];
        $this->backgroundVolume($site, $volume);
        $day = $this->day();

        $xEarlier = $this->mission($site, MissionStatus::ASSIGNED, $day, '07:00', '08:00', $x);
        $target = $this->mission($site, MissionStatus::OPEN, $day, '08:00', '13:00');
        $freeSameSlot = $this->mission($site, MissionStatus::OPEN, $day, '08:00', '13:00');
        $wMission = $this->mission($site, MissionStatus::ASSIGNED, $day, '08:00', '13:00', $w);
        $zMission = $this->mission($site, MissionStatus::ASSIGNED, $day, '09:00', '12:00', $z);
        $this->history($x, $site, $history);
        $this->em->getConnection()->fetchAllAssociative('ANALYZE TABLE mission');

        // T1 : X prend la mission cible, transaction ouverte (verrous tenus).
        $t1 = $this->holdClaim($target, $x);
        $this->assertUnhintedPlanIsFaulty($history, $x, $target);

        // Verrous de ligne posés par T1 sur la table mission : seulement ses propres missions.
        $locked = $this->primaryRowLocksOnMission($t1);
        self::assertNotEmpty($locked, 'le diagnostic doit voir les verrous de T1');
        $ownMissions = array_map('intval', $this->em->getConnection()->fetchFirstColumn('SELECT id FROM mission WHERE instrumentist_id = ?', [$x->getId()]));
        self::assertContains($xEarlier->getId(), $locked, "l'engagement de X qui borde le créneau est bien relu sous verrou");
        self::assertSame([], array_values(array_diff($locked, [$target->getId(), ...$ownMissions])),
            'T1 ne verrouille que la mission prise et des missions de X — jamais celles des autres ni les missions libres.');

        // T2 : un autre instrumentiste prend une mission libre du même créneau, sans attendre.
        $t2 = $this->connection();
        $started = microtime(true);
        $t2->getConnection()->beginTransaction();
        $this->postDeploy($t2)->claim($t2->find(Mission::class, $freeSameSlot->getId()), $t2->find(User::class, $y->getId()));
        $t2->getConnection()->commit();
        self::assertLessThan(self::LOCK_TIMEOUT_SECONDS, microtime(true) - $started, 'aucune attente sur le verrou de X');

        // T3 : la mission de Z est annulée, celle de W (voisin immédiat de X) verrouillée, sans attendre.
        $t3 = $this->connection();
        $t3->getConnection()->beginTransaction();
        $t3->getConnection()->fetchOne('SELECT id FROM mission WHERE id = ? FOR UPDATE', [$wMission->getId()]);
        $this->postDeploy($t3)->cancel($t3->find(Mission::class, $zMission->getId()), $t3->find(User::class, $manager->getId()), reason: 'test', notify: false);
        $t3->getConnection()->commit();

        $t1->getConnection()->commit();

        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => $x->getId()], $this->statusOf($target->getId()));
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => $y->getId()], $this->statusOf($freeSameSlot->getId()));
        self::assertSame('CANCELLED', $this->statusOf($zMission->getId())['status']);
    }

    // ── 2 bis. Résiduel mesuré : voisin immédiat de X dans l'index ───────────
    //
    // En REPEATABLE READ, la lecture verrouillante pose aussi des verrous d'INTERVALLE sur
    // l'index instrumentist_id, aux bornes des entrées de X. Une prise de mission par
    // l'instrumentiste dont l'entrée d'index tombe dans un de ces intervalles attend donc la fin
    // de la transaction de X (quelques millisecondes en pratique). Garanti : aucune ligne de
    // ses missions n'est verrouillée, l'attente est bornée, et un dépassement répond 409
    // (« réessayez »), jamais 500 ; la prise réussit dès que X a terminé.

    public function test_a_claim_by_the_immediate_index_neighbour_waits_at_most_for_the_engagement_in_progress(): void
    {
        $site = $this->site();
        $x = $this->user('ROLE_INSTRUMENTIST', $site);
        $neighbour = $this->user('ROLE_INSTRUMENTIST', $site); // id juste après X, sans mission
        $later = $this->user('ROLE_INSTRUMENTIST', $site);
        $day = $this->day();
        $this->mission($site, MissionStatus::ASSIGNED, $day, '18:00', '19:00', $later);
        $target = $this->mission($site, MissionStatus::OPEN, $day, '08:00', '13:00');
        $free = $this->mission($site, MissionStatus::OPEN, $day, '08:00', '13:00');

        $t1 = $this->holdClaim($target, $x);

        $t2 = $this->connection();
        try {
            $t2->getConnection()->beginTransaction();
            $this->postDeploy($t2)->claim($t2->find(Mission::class, $free->getId()), $t2->find(User::class, $neighbour->getId()));
            $t2->getConnection()->commit();
            $waited = false;
        } catch (LockWaitTimeoutException $e) {
            $waited = true;
            self::assertSame(409, $this->httpStatusFor($e), 'jamais une 500');
            $t2->getConnection()->rollBack();
        }

        $t1->getConnection()->commit();

        if ($waited) {
            $retry = $this->connection();
            $retry->getConnection()->beginTransaction();
            $this->postDeploy($retry)->claim($retry->find(Mission::class, $free->getId()), $retry->find(User::class, $neighbour->getId()));
            $retry->getConnection()->commit();
        }
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => $neighbour->getId()], $this->statusOf($free->getId()));
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => $x->getId()], $this->statusOf($target->getId()));
    }

    // ── 3. Le même instrumentiste reste sérialisé, quel que soit le volume ───

    #[DataProvider('volumes')]
    public function test_a_concurrent_overlapping_claim_by_the_same_instrumentist_waits_then_is_refused_with_409(int $volume, int $history): void
    {
        [$siteA, $siteB] = [$this->site(), $this->site()];
        $x = $this->user('ROLE_INSTRUMENTIST', $siteA, $siteB);
        $this->backgroundVolume($siteA, $volume);
        $a = $this->mission($siteA, MissionStatus::OPEN, $this->day(), '08:00', '13:00');
        $b = $this->mission($siteB, MissionStatus::OPEN, $this->day(), '11:00', '16:00');
        $this->history($x, $siteA, $history);
        $this->em->getConnection()->fetchAllAssociative('ANALYZE TABLE mission');

        $loser = $this->connection();
        $staleB = $loser->find(Mission::class, $b->getId());
        $staleX = $loser->find(User::class, $x->getId());

        $winner = $this->holdClaim($a, $x);
        $this->assertUnhintedPlanIsFaulty($history, $x, $b);

        $waiting = $this->connection();
        try {
            $this->postDeploy($waiting)->claim($waiting->find(Mission::class, $b->getId()), $waiting->find(User::class, $x->getId()));
            self::fail('Une prise concurrente de la même personne doit attendre la première.');
        } catch (ConflictHttpException $e) {
            self::assertSame(409, $e->getStatusCode());
            self::assertStringContainsString('en cours de modification', $e->getMessage());
        }

        $winner->getConnection()->commit();

        try {
            $this->postDeploy($loser)->claim($staleB, $staleX);
            self::fail('Après la première prise, la prise qui chevauche doit être refusée.');
        } catch (\App\Exception\MissionClaimIneligibleException) {
            // refus métier (409)
        }
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => $x->getId()], $this->statusOf($a->getId()));
        self::assertSame(['status' => 'OPEN', 'instrumentist_id' => null], $this->statusOf($b->getId()), 'jamais de double affectation');
    }

    // ── 4. Prise de mission / annulation de la même mission ──────────────────

    public function test_a_cancellation_waits_for_a_claim_in_progress_answers_409_then_applies_on_retry(): void
    {
        $site = $this->site();
        $manager = $this->user('ROLE_MANAGER');
        $x = $this->user('ROLE_INSTRUMENTIST', $site);
        $mission = $this->mission($site, MissionStatus::OPEN, $this->day(), '08:00', '13:00');

        $claim = $this->holdClaim($mission, $x);

        $cancel = $this->connection();
        try {
            $cancel->getConnection()->beginTransaction();
            $this->postDeploy($cancel)->cancel($cancel->find(Mission::class, $mission->getId()), $cancel->find(User::class, $manager->getId()), reason: 'test', notify: false);
            self::fail("L'annulation doit attendre la prise en cours.");
        } catch (LockWaitTimeoutException $e) {
            self::assertSame(409, $this->httpStatusFor($e), 'jamais une 500 : réponse 409 « réessayez »');
            $cancel->getConnection()->rollBack();
        }

        $claim->getConnection()->commit();
        self::assertSame(['status' => 'ASSIGNED', 'instrumentist_id' => $x->getId()], $this->statusOf($mission->getId()));

        $retry = $this->connection();
        $retry->getConnection()->beginTransaction();
        $this->postDeploy($retry)->cancel($retry->find(Mission::class, $mission->getId()), $retry->find(User::class, $manager->getId()), reason: 'test', notify: false);
        $retry->getConnection()->commit();
        self::assertSame('CANCELLED', $this->statusOf($mission->getId())['status']);
    }

    public function test_a_claim_waits_for_a_cancellation_in_progress_then_is_refused(): void
    {
        $site = $this->site();
        $manager = $this->user('ROLE_MANAGER');
        $x = $this->user('ROLE_INSTRUMENTIST', $site);
        $mission = $this->mission($site, MissionStatus::OPEN, $this->day(), '08:00', '13:00');

        $cancel = $this->connection();
        $cancel->getConnection()->beginTransaction();
        $this->postDeploy($cancel)->cancel($cancel->find(Mission::class, $mission->getId()), $cancel->find(User::class, $manager->getId()), reason: 'test', notify: false);

        $claim = $this->connection();
        $staleMission = $claim->find(Mission::class, $mission->getId());
        $staleX = $claim->find(User::class, $x->getId());
        try {
            $this->postDeploy($claim)->claim($staleMission, $staleX);
            self::fail("La prise doit attendre l'annulation en cours.");
        } catch (LockWaitTimeoutException $e) {
            self::assertSame(409, $this->httpStatusFor($e));
        }

        $cancel->getConnection()->commit();

        $retry = $this->connection();
        try {
            $this->postDeploy($retry)->claim($retry->find(Mission::class, $mission->getId()), $retry->find(User::class, $x->getId()));
            self::fail('Une mission annulée ne peut plus être prise.');
        } catch (ConflictHttpException $e) {
            self::assertSame(409, $e->getStatusCode());
        }
        self::assertSame(['status' => 'CANCELLED', 'instrumentist_id' => null], $this->statusOf($mission->getId()));
    }

    // ── Outils ───────────────────────────────────────────────────────────────

    /** Ids des lignes de mission (index PRIMARY) verrouillées par la transaction ouverte de $em. */
    private function primaryRowLocksOnMission(EntityManagerInterface $em): array
    {
        $trx = $em->getConnection()->fetchOne('SELECT trx_id FROM information_schema.innodb_trx WHERE trx_mysql_thread_id = CONNECTION_ID()');
        $rows = $this->em->getConnection()->fetchFirstColumn(
            "SELECT lock_data FROM performance_schema.data_locks
              WHERE object_schema = DATABASE() AND object_name = 'mission' AND index_name = 'PRIMARY'
                AND lock_type = 'RECORD' AND engine_transaction_id = ?",
            [$trx],
        );

        return array_values(array_unique(array_map('intval', array_filter($rows, 'ctype_digit'))));
    }

    private function httpStatusFor(\Throwable $e): int
    {
        $event = new ExceptionEvent(self::$kernel, Request::create('/api/missions/1/claim', 'POST'), HttpKernelInterface::MAIN_REQUEST, $e);
        self::getContainer()->get(ApiExceptionSubscriber::class)->onKernelException($event);

        return $event->getResponse()?->getStatusCode() ?? 0;
    }

    /** Historique de $count missions passées (clôturées, 2023-2025) de $instrumentist. */
    private function history(User $instrumentist, Hospital $site, int $count): void
    {
        if ($count === 0) {
            return;
        }
        $surgeon = $this->user('ROLE_SURGEON')->getId();
        $values = [];
        for ($i = 0; $i < $count; $i++) {
            $day = (new \DateTimeImmutable('2023-01-02'))->modify('+' . (int) ($i * 2.5) . ' days')->format('Y-m-d');
            $values[] = sprintf("(%d, %d, 'BLOCK', 'CLOSED', '%s 08:00:00', '%s 13:00:00', %d, %d, NOW(), NOW())", $site->getId(), $surgeon, $day, $day, $instrumentist->getId(), $surgeon);
        }
        foreach (array_chunk($values, 500) as $chunk) {
            $this->em->getConnection()->executeStatement('INSERT INTO mission (site_id, surgeon_id, type, status, start_at, end_at, instrumentist_id, created_by_id, created_at, updated_at) VALUES ' . implode(',', $chunk));
        }
    }

    /**
     * Précondition du jeu « instrumentiste très chargé », vérifiée pendant la course (transaction
     * concurrente ouverte, statistiques à jour) : la lecture verrouillante de CE test (cette
     * personne, ce créneau), SANS FORCE INDEX, n'utiliserait pas l'index de la personne — elle
     * parcourrait d'autres lignes et les verrouillerait. Le plan fautif est donc bien reproduit.
     */
    private function assertUnhintedPlanIsFaulty(int $history, User $instrumentist, Mission $atStake): void
    {
        if ($history === 0) {
            return;
        }
        $plan = $this->em->getConnection()->fetchAssociative(
            'EXPLAIN SELECT id FROM mission WHERE instrumentist_id = ? AND start_at < ? AND end_at > ?
                AND status IN (?) AND id NOT IN (?) FOR SHARE',
            [
                $instrumentist->getId(),
                $atStake->getEndAt()->format('Y-m-d H:i:s'),
                $atStake->getStartAt()->format('Y-m-d H:i:s'),
                'ASSIGNED',
                $atStake->getId(),
            ],
        );
        self::assertNotSame(InstrumentistCommitmentReader::MISSION_INSTRUMENTIST_INDEX, $plan['key'],
            'le jeu « instrumentiste très chargé » doit reproduire le plan fautif : ' . json_encode($plan));
    }

    /** $count missions de fond (40 instrumentistes, 12 mois, 1/7 non affectées), insérées en SQL. */
    private function backgroundVolume(Hospital $site, int $count): void
    {
        if ($count === 0) {
            return;
        }
        $pool = [];
        for ($i = 0; $i < 40; $i++) {
            $pool[] = $this->user('ROLE_INSTRUMENTIST', $site)->getId();
        }
        $surgeon = $this->user('ROLE_SURGEON')->getId();
        $conn = $this->em->getConnection();
        $values = [];
        for ($i = 0; $i < $count; $i++) {
            $day = (new \DateTimeImmutable('2026-06-01'))->modify('+' . ($i % 365) . ' days')->format('Y-m-d');
            $instr = $i % 7 === 0 ? 'NULL' : (string) $pool[$i % 40];
            $status = $i % 7 === 0 ? 'OPEN' : 'ASSIGNED';
            $values[] = sprintf("(%d, %d, 'BLOCK', '%s', '%s 08:00:00', '%s 13:00:00', %s, %d, NOW(), NOW())", $site->getId(), $surgeon, $status, $day, $day, $instr, $surgeon);
        }
        foreach (array_chunk($values, 500) as $chunk) {
            $conn->executeStatement('INSERT INTO mission (site_id, surgeon_id, type, status, start_at, end_at, instrumentist_id, created_by_id, created_at, updated_at) VALUES ' . implode(',', $chunk));
        }
    }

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

    private function holdClaim(Mission $mission, User $who): EntityManagerInterface
    {
        $em = $this->connection();
        $em->getConnection()->beginTransaction();
        $this->postDeploy($em)->claim($em->find(Mission::class, $mission->getId()), $em->find(User::class, $who->getId()));

        return $em;
    }

    private function user(string $role, Hospital ...$sites): User
    {
        $u = new User();
        $u->setEmail('d196lock-' . bin2hex(random_bytes(4)) . '@surgicalhub.test');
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
        $h->setName('D196L ' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->created['sites'][] = $h->getId();

        return $h;
    }

    private function mission(Hospital $site, MissionStatus $status, string $day, string $from, string $to, ?User $instrumentist = null): Mission
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $surgeon = $this->user('ROLE_SURGEON');
        $m = new Mission();
        $m->setSite($site)->setSurgeon($surgeon)->setCreatedBy($surgeon)->setType(MissionType::BLOCK)
            ->setSchedulePrecision(SchedulePrecision::EXACT)->setStatus($status)->setInstrumentist($instrumentist)
            ->setStartAt(new \DateTimeImmutable("$day $from", $tz))->setEndAt(new \DateTimeImmutable("$day $to", $tz));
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
        $row = $this->em->getConnection()->fetchAssociative('SELECT status, instrumentist_id FROM mission WHERE id = ?', [$missionId]);
        $row['instrumentist_id'] = $row['instrumentist_id'] === null ? null : (int) $row['instrumentist_id'];

        return $row;
    }
}
