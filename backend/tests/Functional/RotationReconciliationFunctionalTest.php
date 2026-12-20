<?php

namespace App\Tests\Functional;

use App\Entity\Absence;
use App\Entity\AuditEvent;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningDeployment;
use App\Entity\MissionClaim;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\SiteMembership;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningDeploymentStatus;
use App\Enum\PlanningVersionStatus;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Enum\SchedulePrecision;
use App\Enum\ShiftPeriod;
use App\Message\MissionLifecycleChangedMessage;
use App\Message\PlanningDeployPdfsMessage;
use App\MessageHandler\PlanningDeployPdfsMessageHandler;
use App\Service\MissionAssignmentService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * D-197 (BL-123) — reconciliation of the published January 2027 missions on a real database,
 * replaying the production incident with fictitious people: six posts stored as D-195 left them
 * (ISO parity), the twelve missions generated on the wrong weeks, one of them OPEN because its
 * instrumentist is absent. Dry run, apply (ids and history kept, no notification), idempotence,
 * email previews and one recap per person, revert, and every guard (stale plan, absence, claim,
 * manual change, final status, ambiguity).
 */
final class RotationReconciliationFunctionalTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private User $manager;
    private Hospital $site;
    /** @var array<string, User> */
    private array $u = [];
    /** @var array<string, SurgeonSchedulePost> */
    private array $p = [];
    /** @var array<string, int> production id => fixture mission id */
    private array $m = [];
    private PlanningVersion $version;
    private string $dir;
    /** @var array<string, list<int>> */
    private array $created = ['missions' => [], 'posts' => [], 'users' => [], 'sites' => [], 'versions' => [], 'absences' => [], 'deployments' => []];

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        Clock::set(new MockClock('2026-12-17 10:00:00', 'Europe/Brussels'));
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->dir = sys_get_temp_dir() . '/d197-rec-' . bin2hex(random_bytes(4));
        $this->scenario();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        if (isset($this->em)) {
            if (!$this->em->isOpen()) {
                $this->em = static::getContainer()->get('doctrine')->resetManager();
            }
            $conn = $this->em->getConnection();
            $ids = $this->created['missions'] ?: [0];
            $in = implode(',', array_map('intval', $ids));
            foreach (['notification_dispatch_delivery' => "dispatch_id IN (SELECT id FROM notification_dispatch WHERE recipient_user_id IN (%u))",
                      'outbound_notification' => 'recipient_user_id IN (%u)', 'notification_event' => 'user_id IN (%u)',
                      'mission_communication' => 'user_id IN (%u)', 'notification_dispatch' => 'recipient_user_id IN (%u)'] as $table => $where) {
                try {
                    $conn->executeStatement(sprintf("DELETE FROM %s WHERE %s", $table, str_replace('%u', implode(',', array_map('intval', $this->created['users'] ?: [0])), $where)));
                } catch (\Throwable) {
                }
            }
            // Rows the deployment and the pool wrote (publications, episodes, communications…):
            // every table referencing the fixture missions, users or deployments.
            $fks = $conn->fetchAllAssociative("SELECT TABLE_NAME t, COLUMN_NAME c, REFERENCED_TABLE_NAME r FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IN ('mission', 'user', 'planning_deployment') AND TABLE_NAME NOT IN ('mission', 'user', 'surgeon_schedule_post', 'site_membership', 'absence', 'planning_version', 'hospital')");
            $keys = ['mission' => $in, 'user' => implode(',', array_map('intval', $this->created['users'] ?: [0])), 'planning_deployment' => implode(',', array_map('intval', $this->created['deployments'] ?: [0]))];
            for ($pass = 0; $pass < 3; ++$pass) {
                foreach ($fks as $fk) {
                    try {
                        $conn->executeStatement(sprintf('DELETE FROM `%s` WHERE `%s` IN (%s)', $fk['t'], $fk['c'], $keys[$fk['r']]));
                    } catch (\Throwable) {
                    }
                }
            }
            foreach ($this->created['deployments'] as $id) {
                $conn->executeStatement('DELETE FROM planning_deployment WHERE id = ?', [$id]);
            }
            foreach (["DELETE FROM planning_alert WHERE mission_id IN ($in)", "DELETE FROM audit_event WHERE mission_id IN ($in)",
                      "DELETE FROM mission_claim WHERE mission_id IN ($in)", "DELETE FROM mission_assignment WHERE mission_id IN ($in)",
                      "DELETE FROM mission WHERE id IN ($in)"] as $sql) {
                try {
                    $conn->executeStatement($sql);
                } catch (\Throwable) {
                }
            }
            foreach ($this->created['absences'] as $id) {
                $conn->executeStatement('DELETE FROM absence WHERE id = ?', [$id]);
            }
            foreach ($this->created['versions'] as $id) {
                $conn->executeStatement('DELETE FROM planning_version WHERE id = ?', [$id]);
            }
            foreach ($this->created['posts'] as $id) {
                $conn->executeStatement('DELETE FROM planning_occurrence_exception WHERE post_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM surgeon_schedule_post WHERE id = ?', [$id]);
            }
            foreach ($this->created['users'] as $id) {
                $conn->executeStatement('DELETE FROM site_membership WHERE user_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM user WHERE id = ?', [$id]);
            }
            foreach ($this->created['sites'] as $id) {
                $conn->executeStatement('DELETE FROM hospital WHERE id = ?', [$id]);
            }
        }
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            is_dir($f) ? array_map('unlink', glob($f . '/*') ?: []) && rmdir($f) : unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    // ── Scénario (fictif) reproduisant l'incident de production ──────────────

    private function user(string $role, string $first, string $last): User
    {
        $u = (new User())->setEmail('d197-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)
            ->setFirstname($first)->setLastname($last);
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = $u->getId();
        if ($role === 'ROLE_INSTRUMENTIST' && isset($this->site)) {
            $this->em->persist((new SiteMembership())->setUser($u)->setSite($this->site)->setSiteRole('INSTRUMENTIST'));
            $this->em->flush();
        }

        return $u;
    }

    private function post(string $key, User $surgeon, ?User $instr, int $weekday, ShiftPeriod $period, ?RecurrenceWeekPattern $iso, bool $active = true): void
    {
        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setWeekdays([$weekday])
            ->setInterval($iso === null ? 1 : 2)
            ->setAnchorDate(new \DateTimeImmutable($iso === RecurrenceWeekPattern::ISO_EVEN ? '2027-01-11' : '2027-01-04'))
            ->setWeekPattern($iso ?? RecurrenceWeekPattern::EVERY_WEEK);
        $p = (new SurgeonSchedulePost())->setSurgeon($surgeon)->setSite($this->site)->setType(MissionType::BLOCK)
            ->setPeriod($period)->setRecurrence($rule)->setStartDate(new \DateTimeImmutable('2026-01-01'))
            ->setInstrumentist($instr)->setCreatedBy($this->manager)->setActive($active);
        $this->em->persist($p);
        $this->em->flush();
        $this->created['posts'][] = $p->getId();
        $this->p[$key] = $p;
    }

    private function mission(string $key, string $post, string $date, string $start, string $end, ?User $instr): void
    {
        $p = $this->p[$post];
        $m = (new Mission())->setStatus($instr !== null ? MissionStatus::ASSIGNED : MissionStatus::OPEN)->setType(MissionType::BLOCK)
            ->setSurgeon($p->getSurgeon())->setInstrumentist($instr)->setSite($this->site)
            ->setStartAt(new \DateTimeImmutable("$date $start:00", new \DateTimeZone('Europe/Brussels')))
            ->setEndAt(new \DateTimeImmutable("$date $end:00", new \DateTimeZone('Europe/Brussels')))
            ->setCreatedBy($this->manager)->setSchedulePrecision(SchedulePrecision::EXACT)->setPlanningVersion($this->version);
        $m->linkToScheduleOccurrence($p, new \DateTimeImmutable($date));
        $this->em->persist($m);
        $this->em->flush();
        $this->created['missions'][] = $m->getId();
        $this->m[$key] = (int) $m->getId();
    }

    private function absence(User $user, string $date): void
    {
        $a = (new Absence())->setUser($user)->setDateStart(new \DateTimeImmutable($date))->setDateEnd(new \DateTimeImmutable($date))
            ->setCreatedBy($this->em->find(User::class, $this->manager->getId()));
        $this->em->persist($a);
        $this->em->flush();
        $this->created['absences'][] = $a->getId();
    }

    private function scenario(): void
    {
        $this->site = (new Hospital())->setName('D197 ' . bin2hex(random_bytes(3)));
        $this->em->persist($this->site);
        $this->em->flush();
        $this->created['sites'][] = $this->site->getId();
        $this->manager = $this->user('ROLE_MANAGER', 'Marie', 'Manager');

        $sA = $this->user('ROLE_SURGEON', 'Alain', 'Chirurgien-A'); // Monday pair + Thursday morning
        $sF = $this->user('ROLE_SURGEON', 'Fabien', 'Chirurgien-F'); // Thursday afternoon
        $sB = $this->user('ROLE_SURGEON', 'Bruno', 'Chirurgien-B'); // Friday
        $sS = $this->user('ROLE_SURGEON', 'Serge', 'Chirurgien-S'); // Tuesday afternoon
        $iP = $this->u['P'] = $this->user('ROLE_INSTRUMENTIST', 'Paule', 'Instru-P');
        $iM = $this->u['M'] = $this->user('ROLE_INSTRUMENTIST', 'Mia', 'Instru-M');
        $iC = $this->u['C'] = $this->user('ROLE_INSTRUMENTIST', 'Claire', 'Instru-C');
        $iG = $this->u['G'] = $this->user('ROLE_INSTRUMENTIST', 'Gaby', 'Instru-G');
        $this->u['X'] = $this->user('ROLE_INSTRUMENTIST', 'Xavière', 'Instru-X');
        $this->u += ['A' => $sA, 'F' => $sF, 'B' => $sB, 'S' => $sS];

        // As D-195 stored them on 2026-12-08.
        $this->post('12', $sF, $iP, 4, ShiftPeriod::APRES_MIDI, RecurrenceWeekPattern::ISO_ODD);
        $this->post('13', $sA, $iP, 4, ShiftPeriod::MATIN, RecurrenceWeekPattern::ISO_ODD);
        $this->post('19', $sB, $iC, 5, ShiftPeriod::JOURNEE, RecurrenceWeekPattern::ISO_ODD);
        $this->post('21', $sS, $iG, 2, ShiftPeriod::APRES_MIDI, RecurrenceWeekPattern::ISO_EVEN);
        $this->post('24', $sA, $iP, 1, ShiftPeriod::JOURNEE, RecurrenceWeekPattern::ISO_EVEN);
        $this->post('25', $sA, $iM, 1, ShiftPeriod::JOURNEE, RecurrenceWeekPattern::ISO_ODD);
        $this->post('10', $sA, null, 3, ShiftPeriod::MATIN, RecurrenceWeekPattern::ISO_ODD, active: false);
        $this->post('W', $sS, $iC, 3, ShiftPeriod::MATIN, null); // every week: never touched

        $this->version = (new PlanningVersion())->setSite($this->site)->setPeriodStart(new \DateTimeImmutable('2027-01-01'))
            ->setPeriodEnd(new \DateTimeImmutable('2027-01-31'))->setVersionNumber(random_int(1000, 999999))
            ->setStatus(PlanningVersionStatus::ACTIVE)->setGeneratedBy($this->manager);
        $this->em->persist($this->version);
        $this->em->flush();
        $this->created['versions'][] = $this->version->getId();

        // The twelve missions as generated on 2026-12-14 (wrong weeks), plus correct ones.
        $this->mission('1274', '21', '2027-01-12', '13:00', '18:00', $iG);
        $this->mission('1300', '21', '2027-01-26', '13:00', '18:00', $iG);
        $this->mission('1267', '13', '2027-01-07', '07:45', '13:00', $iP);
        $this->mission('1293', '13', '2027-01-21', '07:45', '13:00', $iP);
        $this->mission('1266', '12', '2027-01-07', '13:00', '18:00', $iP);
        $this->mission('1292', '12', '2027-01-21', '13:00', '18:00', $iP);
        $this->mission('1269', '19', '2027-01-08', '07:45', '18:00', $iC);
        $this->mission('1295', '19', '2027-01-22', '07:45', '18:00', $iC);
        $this->mission('1258', '25', '2027-01-04', '07:45', '18:00', $iM);
        $this->mission('1272', '24', '2027-01-11', '07:45', '18:00', $iP);
        $this->mission('1284', '25', '2027-01-18', '07:45', '18:00', null); // instrumentist absent that day
        $this->mission('1298', '24', '2027-01-25', '07:45', '18:00', $iP);
        $this->mission('ok-0101', '19', '2027-01-01', '07:45', '18:00', $iC); // valid under both rules
        $this->mission('weekly', 'W', '2027-01-06', '07:45', '13:00', $iC);
        $this->absence($iM, '2027-01-18');

        static::getContainer()->get(MissionAssignmentService::class)->openForDeployedVersion((int) $this->version->getId(), $this->manager);
        $this->em->clear();
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function command(array $args): CommandTester
    {
        $t = new CommandTester((new Application(self::$kernel))->find('app:planning:reconcile-rotation'));
        $t->execute($args);

        return $t;
    }

    private function dryRun(): array
    {
        $json = $this->dir . '/plan.json';
        @mkdir($this->dir, 0775, true);
        @unlink($json);
        $t = $this->command(['--site' => [(string) $this->site->getId()], '--from' => '2027-01-01', '--to' => '2027-01-31', '--json' => $json]);

        return [$t, is_file($json) ? json_decode((string) file_get_contents($json), true) : null];
    }

    private function apply(string $hash): CommandTester
    {
        return $this->command(['--site' => [(string) $this->site->getId()], '--from' => '2027-01-01', '--to' => '2027-01-31',
            '--apply' => true, '--expect-hash' => $hash, '--actor' => (string) $this->manager->getId(), '--journal-dir' => $this->dir]);
    }

    /** @return array<string, string> production id => "post|occurrence|start|end|instrumentist|status" */
    private function state(): array
    {
        $out = [];
        foreach ($this->m as $key => $id) {
            $r = $this->em->getConnection()->fetchAssociative('SELECT schedule_post_id, schedule_occurrence_date, start_at, end_at, instrumentist_id, status FROM mission WHERE id = ?', [$id]);
            $out[$key] = implode('|', $r);
        }

        return $out;
    }

    private function row(string $key): array
    {
        return $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$this->m[$key]]);
    }

    private function journal(): array
    {
        $files = glob($this->dir . '/reconcile-rotation-*.json');
        self::assertCount(1, $files);

        return [$files[0], json_decode((string) file_get_contents($files[0]), true)];
    }

    // ── Tests ───────────────────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_dry_run_plans_the_twelve_corrections_without_writing(): void
    {
        $before = $this->state();
        [$t, $plan] = $this->dryRun();
        self::assertSame(1, $t->getStatusCode(), 'corrections pending');
        self::assertSame($before, $this->state(), 'dry run writes nothing');

        $byKey = [];
        foreach ($plan['actions'] as $a) {
            $byKey[array_search($a['missionId'], $this->m, true)] = $a;
        }
        ksort($byKey);
        $expected = [
            '1258' => ['RELINK', '24', '2027-01-04', 'P'], '1266' => ['MOVE', '12', '2027-01-14', 'P'], '1267' => ['MOVE', '13', '2027-01-14', 'P'],
            '1269' => ['MOVE', '19', '2027-01-15', 'C'], '1272' => ['RELINK', '25', '2027-01-11', 'M'], '1274' => ['MOVE', '21', '2027-01-05', 'G'],
            '1284' => ['RELINK', '24', '2027-01-18', 'P'], '1292' => ['MOVE', '12', '2027-01-28', 'P'], '1293' => ['MOVE', '13', '2027-01-28', 'P'],
            '1295' => ['MOVE', '19', '2027-01-29', 'C'], '1298' => ['RELINK', '25', '2027-01-25', 'M'], '1300' => ['MOVE', '21', '2027-01-19', 'G'],
        ];
        self::assertSame(array_map('strval', array_keys($expected)), array_map('strval', array_keys($byKey)));
        foreach ($expected as $key => [$type, $post, $date, $instr]) {
            $a = $byKey[$key];
            self::assertSame($type, $a['type'], $key);
            self::assertSame($this->p[$post]->getId(), $a['after']['postId'], $key);
            self::assertSame($date, $a['after']['occurrenceDate'], $key);
            self::assertSame($date, substr($a['after']['startAt'], 0, 10), $key);
            self::assertSame(substr($a['before']['startAt'], 11), substr($a['after']['startAt'], 11), "$key keeps its times");
            self::assertSame($this->u[$instr]->getId(), $a['after']['instrumentistId'], $key);
            self::assertSame([], $a['blocking'], $key . ' ' . json_encode($a['blocking']));
        }
        self::assertSame([], $plan['ambiguities']);
        self::assertStringContainsString($plan['hash'], $t->getDisplay());
        self::assertStringContainsString('récapitulatif après application : 8', $t->getDisplay());
    }

    #[WithoutErrorHandler]
    public function test_apply_corrects_in_place_silently_then_previews_sends_once_is_idempotent_and_reverts(): void
    {
        $original = $this->state();
        [, $plan] = $this->dryRun();
        $transport = static::getContainer()->get('messenger.transport.async');
        $sentBefore = count($transport->getSent());

        $t = $this->apply($plan['hash']);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());

        // Same ids, corrected in place.
        self::assertSame('2027-01-05 13:00:00', $this->row('1274')['start_at']);
        self::assertSame('2027-01-14 07:45:00', $this->row('1267')['start_at']);
        self::assertSame('2027-01-14', $this->row('1267')['schedule_occurrence_date']);
        self::assertSame('2027-01-29 18:00:00', $this->row('1295')['end_at']);
        self::assertSame((string) $this->u['P']->getId(), (string) $this->row('1258')['instrumentist_id']);
        self::assertSame((string) $this->p['24']->getId(), (string) $this->row('1258')['schedule_post_id']);
        self::assertSame('2027-01-04 07:45:00', $this->row('1258')['start_at']);
        self::assertSame((string) $this->u['M']->getId(), (string) $this->row('1272')['instrumentist_id']);
        self::assertSame('ASSIGNED', $this->row('1284')['status']);
        self::assertSame((string) $this->u['P']->getId(), (string) $this->row('1284')['instrumentist_id']);
        self::assertSame($original['ok-0101'], $this->state()['ok-0101'], 'a correct mission is never touched');
        self::assertSame($original['weekly'], $this->state()['weekly'], 'an every-week post is never touched');

        // History: one audit record per correction carrying the D-197 reference; affectations follow.
        $conn = $this->em->getConnection();
        $audits = $conn->fetchAllAssociative('SELECT mission_id, event_type, payload FROM audit_event WHERE mission_id IN (' . implode(',', array_slice($this->m, 0, 12)) . ')');
        self::assertCount(12, $audits);
        foreach ($audits as $a) {
            self::assertStringContainsString('D-197 / BL-123', $a['payload']);
            self::assertContains($a['event_type'], [AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY->value, AuditEventType::MISSION_REASSIGNED_POST_DEPLOY->value]);
        }
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM mission_assignment WHERE mission_id = ? AND ended_at IS NULL AND instrumentist_id = ?', [$this->m['1258'], $this->u['P']->getId()]));
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM mission_assignment WHERE mission_id = ? AND ended_at IS NOT NULL AND instrumentist_id = ?', [$this->m['1258'], $this->u['M']->getId()]));

        // Nothing notified by the corrections themselves.
        $lifecycle = array_filter(array_slice($transport->getSent(), $sentBefore), static fn ($e) => $e->getMessage() instanceof MissionLifecycleChangedMessage);
        self::assertSame([], $lifecycle);
        $users = implode(',', $this->created['users']);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id IN ($users)"));

        // Idempotent: nothing left to correct.
        [$t, $after] = $this->dryRun();
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertSame([], $after['actions'] ?? []);

        // Previews: one per person (4 instrumentists, 4 surgeons), nothing dispatched.
        [$file, $journal] = $this->journal();
        $t = $this->command(['--journal' => $file, '--preview-emails' => $this->dir . '/preview']);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        $previews = glob($this->dir . '/preview/*.html');
        self::assertCount(8, $previews);
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id IN ($users)"));
        $paule = file_get_contents(current(array_filter($previews, fn ($f) => str_contains($f, '/' . $this->u['P']->getId() . '-'))));
        self::assertStringContainsString('Missions retirées de votre planning (6)', $paule);
        self::assertStringContainsString('Missions ajoutées à votre planning (6)', $paule);
        self::assertStringContainsString('Lundi 18/01/2027, 07:45–18:00', $paule);
        self::assertStringContainsString('remplace celui qui vous a été communiqué le 14 décembre 2026', $paule);
        self::assertStringContainsString('53 semaines', $paule);
        $alain = file_get_contents(current(array_filter($previews, fn ($f) => str_contains($f, '/' . $this->u['A']->getId() . '-'))));
        self::assertStringContainsString('Missions corrigées (6)', $alain);
        self::assertStringContainsString('non couverte', $alain);
        self::assertStringContainsString('Jeudi 07/01/2027, 07:45–13:00', $alain);

        // Send: one recap per person; a second run sends nothing more.
        $t = $this->command(['--journal' => $file, '--send-emails' => true]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        $count = fn () => (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id IN ($users) AND notification_type = 'PLANNING_CHANGE_SUMMARY'");
        self::assertSame(8, $count());
        $this->command(['--journal' => $file, '--send-emails' => true]);
        self::assertSame(8, $count());

        // Revert: exact previous state, ids kept, silently.
        $t = $this->command(['--journal' => $file, '--revert' => true, '--actor' => (string) $this->manager->getId()]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertSame($original, $this->state());
        self::assertSame('OPEN', $this->row('1284')['status']);
    }

    #[WithoutErrorHandler]
    public function test_apply_refuses_a_stale_plan_and_a_blocked_correction_and_writes_nothing(): void
    {
        $before = $this->state();
        [, $plan] = $this->dryRun();

        $t = $this->apply('0000000000000000');
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('Le plan a changé', $t->getDisplay());
        self::assertSame($before, $this->state());

        // The instrumentist who should take 1258 (Monday 4 January) becomes absent that day.
        $this->absence($this->em->find(User::class, $this->u['P']->getId()), '2027-01-04');
        [$t, $plan] = $this->dryRun();
        self::assertStringContainsString('BLOQUANT', $t->getDisplay());
        $blocked = array_values(array_filter($plan['actions'], fn (array $a) => $a['blocking'] !== []));
        self::assertSame([$this->m['1258']], array_column($blocked, 'missionId'));
        self::assertStringContainsString('ABSENT', implode(' ', $blocked[0]['blocking']));

        $t = $this->apply($plan['hash']);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('bloquée', $t->getDisplay());
        self::assertSame($before, $this->state(), 'all or nothing');
    }

    #[WithoutErrorHandler]
    public function test_claimed_changed_or_finalised_missions_are_never_corrected(): void
    {
        $conn = $this->em->getConnection();
        // 1284 taken from the pool by someone else since the audit.
        $conn->executeStatement("UPDATE mission SET status = 'ASSIGNED', instrumentist_id = ? WHERE id = ?", [$this->u['X']->getId(), $this->m['1284']]);
        $claim = (new MissionClaim())->setMission($this->em->find(Mission::class, $this->m['1284']))->setInstrumentist($this->em->find(User::class, $this->u['X']->getId()))->setClaimedAt(new \DateTimeImmutable());
        $this->em->persist($claim);
        // 1300 changed manually since its generation.
        $audit = (new AuditEvent())->setMission($this->em->find(Mission::class, $this->m['1300']))->setActor($this->em->find(User::class, $this->manager->getId()))
            ->setEventType(AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY)->setPayload(['manual' => true]);
        $this->em->persist($audit);
        $this->em->flush();
        // 1295 already submitted.
        $conn->executeStatement("UPDATE mission SET status = 'SUBMITTED' WHERE id = ?", [$this->m['1295']]);
        $this->em->clear();

        [, $plan] = $this->dryRun();
        $blocking = [];
        foreach ($plan['actions'] as $a) {
            if ($a['blocking'] !== []) {
                $blocking[array_search($a['missionId'], $this->m, true)] = implode(' ', $a['blocking']);
            }
        }
        self::assertStringContainsString('prise depuis le pool', $blocking['1284']);
        self::assertStringContainsString('modifiée depuis sa génération', $blocking['1300']);
        self::assertStringContainsString('statut SUBMITTED', $blocking['1295']);

        $before = $this->state();
        self::assertSame(1, $this->apply($plan['hash'])->getStatusCode());
        self::assertSame($before, $this->state());
    }

    #[WithoutErrorHandler]
    public function test_ambiguous_situations_are_reported_and_never_corrected(): void
    {
        // A mission already sits on a corrected Tuesday of post 21: two misplaced, one free date.
        $this->version = $this->em->find(PlanningVersion::class, $this->version->getId());
        $this->site = $this->em->find(Hospital::class, $this->site->getId());
        $this->manager = $this->em->find(User::class, $this->manager->getId());
        $this->p['21'] = $this->em->find(SurgeonSchedulePost::class, $this->p['21']->getId());
        $this->mission('extra', '21', '2027-01-19', '13:00', '18:00', $this->em->find(User::class, $this->u['X']->getId()));

        [$t, $plan] = $this->dryRun();
        self::assertEqualsCanonicalizing([$this->m['1274'], $this->m['1300']], array_column($plan['ambiguities'], 'missionId'));
        self::assertStringContainsString('à arbitrer', $t->getDisplay());
        self::assertNotContains($this->m['1274'], array_column($plan['actions'], 'missionId'));
        self::assertCount(10, $plan['actions']);
    }

    public function test_intentional_cancellations_and_the_published_period_bound_every_destination(): void
    {
        // A wider window changes nothing: a correction stays inside the published version (January).
        [, $january] = $this->dryRun();
        $t = $this->command(['--site' => [(string) $this->site->getId()], '--from' => '2026-12-01', '--to' => '2027-03-31', '--json' => $this->dir . '/wide.json']);
        $wide = json_decode((string) file_get_contents($this->dir . '/wide.json'), true);
        self::assertSame(1, $t->getStatusCode());
        self::assertSame($january['hash'], $wide['hash']);
        self::assertCount(12, $wide['actions']);
        self::assertSame([], $wide['ambiguities']);

        // A corrected occurrence cancelled on purpose (surgeon absence) is never a destination.
        $before = $this->state();
        $this->em->getConnection()->executeStatement(
            "INSERT INTO planning_occurrence_exception (post_id, occurrence_date, type, created_by_id, created_at, source) VALUES (?, '2027-01-14', 'CANCELLED', ?, NOW(), 'SURGEON_ABSENCE')",
            [$this->p['12']->getId(), $this->manager->getId()],
        );
        [$t, $plan] = $this->dryRun();
        self::assertEqualsCanonicalizing([$this->m['1266'], $this->m['1292']], array_column($plan['ambiguities'], 'missionId'));
        self::assertStringContainsString('exclues : 2027-01-14 (exception CANCELLED', $plan['ambiguities'][0]['reason'] ?? json_encode($plan['ambiguities']));
        self::assertCount(10, $plan['actions']);
        self::assertSame($before, $this->state(), 'a dry run never writes');
    }

    /**
     * BL-124 + D-197 — the deployment of 14 December really sent (deploy handler: personal PDFs,
     * global PDF, pool offer of the OPEN mission). After the correction, ONE message per person:
     * corrected planning (A), corrected PDF only (B), withdrawn offer (C), several groups merged
     * into one message, manager summary with the global PDF; an explicit exclusion; nothing sent
     * unless the corrections are in place; idempotent; traced.
     */
    #[WithoutErrorHandler]
    public function test_one_message_per_person_replaces_the_deployment_pdfs_and_withdraws_the_pool_offer(): void
    {
        $this->site = $this->em->find(Hospital::class, $this->site->getId());
        $this->manager = $this->em->find(User::class, $this->manager->getId());
        $this->version = $this->em->find(PlanningVersion::class, $this->version->getId());
        // Untouched by the rotation correction: they only received a PDF (group B).
        $sL = $this->u['L'] = $this->user('ROLE_SURGEON', 'Luc', 'Chirurgien-L');
        $iV = $this->u['V'] = $this->user('ROLE_INSTRUMENTIST', 'Vera', 'Instru-V');
        $this->post('L', $sL, $iV, 3, ShiftPeriod::APRES_MIDI, null);
        $this->mission('l-0113', 'L', '2027-01-13', '13:00', '18:00', $iV);

        $deployment = (new PlanningDeployment())->setPeriodFrom(new \DateTimeImmutable('2027-01-01'))->setPeriodTo(new \DateTimeImmutable('2027-01-31'))
            ->setSite($this->site)->setDeployedBy($this->manager)->setStatus(PlanningDeploymentStatus::PENDING);
        $this->em->persist($deployment);
        $this->em->flush();
        $this->created['deployments'][] = $depId = (int) $deployment->getId();
        static::getContainer()->get(PlanningDeployPdfsMessageHandler::class)(new PlanningDeployPdfsMessage(
            '2027-01-01', '2027-01-31', (int) $this->site->getId(), (int) $this->manager->getId(), $depId, [$this->m['1284']]));
        $this->em->clear();

        $conn = $this->em->getConnection();
        $users = implode(',', $this->created['users']);
        $id = fn (string $k) => (int) $this->u[$k]->getId();
        self::assertSame(11, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE episode_ref = ? AND notification_type LIKE 'PLANNING_DEPLOYED_%'", ['deployment:' . $depId]),
            '10 personal planning PDFs (P, M, C, G, V; A, F, B, S, L) + the manager');
        $solicited = array_map('intval', $conn->fetchFirstColumn("SELECT DISTINCT recipient_user_id FROM outbound_notification WHERE mission_id = ? AND notification_type = 'OPEN_MISSION_AVAILABLE' AND channel = 'IN_APP'", [$this->m['1284']]));
        foreach (['X', 'V', 'C', 'G'] as $k) {
            self::assertContains($id($k), $solicited, "$k was offered the OPEN mission 1284");
        }
        self::assertNotContains($id('M'), $solicited, 'M is absent that day');

        [, $plan] = $this->dryRun();
        $t = $this->apply($plan['hash']);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        [$file, $journal] = $this->journal();
        $j1284 = current(array_filter($journal['actions'], fn (array $a) => $a['missionId'] === $this->m['1284']));
        self::assertSame($solicited, $j1284['poolSolicitedIds']);

        // Dry run of the audience: who receives what, one line per person.
        $t = $this->command(['--site' => [(string) $this->site->getId()], '--from' => '2027-01-01', '--to' => '2027-01-31',
            '--replaces-deployment' => (string) $depId, '--exclude-user' => [(string) $id('X')]]);
        self::assertSame(0, $t->getStatusCode(), 'nothing left to correct');

        // Previews: one email per person, with her corrected PDF when she had received one.
        $t = $this->command(['--journal' => $file, '--replaces-deployment' => (string) $depId, '--preview-emails' => $this->dir . '/preview']);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertStringContainsString('12 message(s), un par personne ; 0 exclu(s).', $t->getDisplay());
        self::assertCount(12, glob($this->dir . '/preview/*.html'));
        self::assertCount(11, glob($this->dir . '/preview/*.pdf'), 'every recipient of a 14/12 PDF, not X');
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id IN ($users) AND notification_type = 'PLANNING_CHANGE_SUMMARY'"));
        $html = fn (string $k) => (string) file_get_contents(current(glob($this->dir . '/preview/' . $id($k) . '-*.html')));
        $managerHtml = (string) file_get_contents(current(glob($this->dir . '/preview/' . $this->manager->getId() . '-*.html')));

        $luc = $html('L');
        self::assertStringContainsString('Vos dates et vos affectations restent inchangées', $luc);
        self::assertStringContainsString('une heure', $luc);
        self::assertStringContainsString('Le PDF joint annule et remplace celui qui vous a été communiqué le 14 décembre 2026', $luc);
        self::assertStringNotContainsString('53 semaines', $luc);
        self::assertStringNotContainsString('plus disponible', $luc);

        $vera = $html('V'); // B + C in one message
        self::assertStringContainsString('Vos dates et vos affectations restent inchangées', $vera);
        self::assertStringContainsString('Mission proposée qui n\'est plus disponible (1)', $vera);
        self::assertStringContainsString('Lundi 18/01/2027, 07:45–18:00', $vera);

        $xav = $html('X'); // C only: no PDF, nothing changes for her
        self::assertStringContainsString('n\'est plus disponible : elle a été pourvue', $xav);
        self::assertStringContainsString('Votre planning n\'est pas modifié', $xav);
        self::assertStringNotContainsString('PDF joint', $xav);
        self::assertSame([], glob($this->dir . '/preview/' . $id('X') . '-*.pdf'));

        $claire = $html('C'); // A + offer withdrawn + hours of the PDF, in one message
        self::assertStringContainsString('Missions retirées de votre planning (2)', $claire);
        self::assertStringContainsString('Mission proposée qui n\'est plus disponible (1)', $claire);
        self::assertStringContainsString('Horaires du PDF', $claire);
        self::assertStringContainsString('annule et remplace celui qui vous a été communiqué le 14 décembre 2026', $claire);
        self::assertStringNotContainsString('plus disponible', $html('P'), 'the mission is now hers');

        self::assertStringContainsString('Missions corrigées (12)', $managerHtml);
        self::assertStringContainsString('Le PDF global joint annule et remplace', $managerHtml);
        self::assertStringContainsString('PDF corrigé, planning inchangé</span> (2)', $managerHtml);
        self::assertStringContainsString('Mission proposée plus disponible</span> (4)', $managerHtml);
        $index = (string) file_get_contents($this->dir . '/preview/index.txt');
        self::assertStringContainsString('planning-global-2027-01-01-2027-01-31-corrige.pdf', $index);

        // Send, X explicitly excluded: one message per other person, traced; a second run sends nothing.
        $args = ['--journal' => $file, '--replaces-deployment' => (string) $depId, '--exclude-user' => [(string) $id('X')], '--send-emails' => true];
        $t = $this->command($args);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        $count = fn () => (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id IN ($users) AND notification_type = 'PLANNING_CHANGE_SUMMARY'");
        self::assertSame(11, $count());
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id = ? AND notification_type = 'PLANNING_CHANGE_SUMMARY'", [$id('X')]));
        self::assertSame(11, (int) $conn->fetchOne("SELECT COUNT(DISTINCT recipient_user_id) FROM notification_dispatch WHERE recipient_user_id IN ($users) AND notification_type = 'PLANNING_CHANGE_SUMMARY'"), 'one per person');
        self::assertSame(11, (int) $conn->fetchOne("SELECT COUNT(*) FROM outbound_notification WHERE recipient_user_id IN ($users) AND notification_type = 'PLANNING_CHANGE_SUMMARY' AND channel = 'EMAIL'"), 'email mandatory for all');
        $payload = json_decode((string) $conn->fetchOne("SELECT payload FROM notification_event WHERE user_id = ? AND event_type = 'PLANNING_CHANGE_SUMMARY'", [$id('V')]), true);
        self::assertSame(['B', 'C'], $payload['groups'] ?? null);
        self::assertSame('PDF de votre planning corrigé', $payload['correctionTitle'] ?? null);
        $reports = glob(preg_replace('/\.json$/', '', $file) . '.send-*.json');
        self::assertCount(1, $reports);
        $report = json_decode((string) file_get_contents($reports[0]), true);
        self::assertSame([$id('X')], $report['excludedUserIds']);
        self::assertSame($depId, $report['replacedDeploymentId']);
        $this->command($args);
        self::assertSame(11, $count());

        // Never sent once the corrections are no longer in place (revert).
        $t = $this->command(['--journal' => $file, '--revert' => true, '--actor' => (string) $this->manager->getId()]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        $t = $this->command(['--journal' => $file, '--replaces-deployment' => (string) $depId, '--send-emails' => true]);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('ne sont pas toutes en place', $t->getDisplay());
        self::assertSame(11, $count());
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_dispatch WHERE recipient_user_id = ? AND notification_type = 'PLANNING_CHANGE_SUMMARY'", [$id('X')]));
    }
}
