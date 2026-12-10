<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\MissionAssignment;
use App\Entity\PlanningOccurrenceException;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\OccurrenceExceptionType;
use App\Enum\PlanningVersionStatus;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Enum\SchedulePrecision;
use App\Enum\ShiftPeriod;
use App\Service\RecurrenceWeekPatternMigrationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-195 — ISO week parity on a real database: post API (explicit pattern, historical presets
 * sent by an older client, validation), V2 preview of January 2027 (ISO vs legacy),
 * exceptions, the classification command (check / apply / idempotence / inactive posts / real
 * alternation / draft guard / revert / journal) and the preservation of published missions.
 */
final class RecurrenceWeekPatternFunctionalTest extends WebTestCase
{
    private const PASSWORD = 'D195Parity!2026';

    private EntityManagerInterface $em;
    private KernelBrowser $client;
    private string $token;
    private User $manager;
    /** @var array<string, list<int>> */
    private array $created = ['missions' => [], 'versions' => [], 'exceptions' => [], 'posts' => [], 'shift' => [], 'users' => [], 'sites' => []];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->manager = $this->user('ROLE_MANAGER');
        $this->manager->setPassword($hasher->hashPassword($this->manager, self::PASSWORD));
        $this->em->flush();
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $this->manager->getEmail(), 'password' => self::PASSWORD]));
        $this->token = json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    protected function tearDown(): void
    {
        if (isset($this->em) && $this->em->isOpen()) {
            $conn = $this->em->getConnection();
            foreach ($this->created['missions'] as $id) {
                $conn->executeStatement('DELETE FROM audit_event WHERE mission_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM mission_assignment WHERE mission_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM mission WHERE id = ?', [$id]);
            }
            foreach ($this->created['posts'] as $id) {
                $conn->executeStatement('DELETE FROM mission_assignment WHERE mission_id IN (SELECT id FROM mission WHERE schedule_post_id = ?)', [$id]);
                $conn->executeStatement('DELETE FROM mission WHERE schedule_post_id = ?', [$id]);
            }
            foreach ($this->created['versions'] as $id) {
                $conn->executeStatement('DELETE FROM mission WHERE planning_version_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM planning_version WHERE id = ?', [$id]);
            }
            foreach ($this->created['posts'] as $id) {
                $conn->executeStatement('DELETE FROM planning_occurrence_exception WHERE post_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM surgeon_schedule_post WHERE id = ?', [$id]);
            }
            foreach ($this->created['shift'] as $id) {
                $conn->executeStatement('DELETE FROM shift_period_config WHERE id = ?', [$id]);
            }
            foreach ($this->created['users'] as $id) {
                $conn->executeStatement('DELETE FROM planning_version WHERE generated_by_id = ?', [$id]);
                $conn->executeStatement('DELETE FROM user WHERE id = ?', [$id]);
            }
            foreach ($this->created['sites'] as $id) {
                $conn->executeStatement('DELETE FROM hospital WHERE id = ?', [$id]);
            }
        }
        parent::tearDown();
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function user(string $role): User
    {
        $u = (new User())->setEmail('d195-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true);
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = $u->getId();

        return $u;
    }

    private function site(): Hospital
    {
        $h = (new Hospital())->setName('D195 ' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->created['sites'][] = $h->getId();
        $c = (new ShiftPeriodConfig())->setSite($h)->setPeriod(ShiftPeriod::MATIN)
            ->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('13:00'));
        $this->em->persist($c);
        $this->em->flush();
        $this->created['shift'][] = $c->getId();

        return $h;
    }

    /** A post exactly as stored before D-195 (pattern NULL). */
    private function legacyPost(User $surgeon, Hospital $site, int $weekday, int $interval, string $anchor, bool $active = true): SurgeonSchedulePost
    {
        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setInterval($interval)
            ->setWeekdays([$weekday])->setAnchorDate(new \DateTimeImmutable($anchor));
        $p = (new SurgeonSchedulePost())->setSurgeon($surgeon)->setSite($site)->setType(MissionType::BLOCK)
            ->setPeriod(ShiftPeriod::MATIN)->setRecurrence($rule)->setStartDate(new \DateTimeImmutable('2026-06-01'))
            ->setCreatedBy($this->manager)->setActive($active);
        $this->em->persist($p);
        $this->em->flush();
        $this->created['posts'][] = $p->getId();

        return $p;
    }

    private function request(string $method, string $uri, ?array $body = null): Response
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->token];
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $this->client->request($method, $uri, server: $server, content: $body !== null ? json_encode($body) : null);

        return $this->client->getResponse();
    }

    private function body(Response $r): array
    {
        return json_decode((string) $r->getContent(), true) ?? [];
    }

    /** @return string[] dates of the January 2027 preview lines of this post */
    private function januaryPreviewDates(Hospital $site, int $postId): array
    {
        $r = $this->request('POST', '/api/planning/v2/preview', ['siteId' => $site->getId(), 'siteGroupId' => null, 'year' => 2027, 'month' => 1]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        $dates = [];
        foreach ($this->body($r)['lines'] as $line) {
            if ($line['postId'] === $postId) {
                $dates[] = $line['date'];
            }
        }
        sort($dates);

        return $dates;
    }

    private function reload(SurgeonSchedulePost $p): SurgeonSchedulePost
    {
        $this->em->clear();

        return $this->em->find(SurgeonSchedulePost::class, $p->getId());
    }

    private function command(array $args): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:recurrence:classify-week-pattern'));
        $tester->execute($args);

        return $tester;
    }

    // ── API ─────────────────────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_api_stores_explicit_iso_pattern_canonically_and_serializes_it(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $r = $this->request('POST', '/api/planning/surgeon-posts', [
            'surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN',
            'startDate' => '2026-12-01',
            'recurrence' => ['frequency' => 'WEEKLY', 'weekdays' => [4], 'weekPattern' => 'ISO_ODD'],
        ]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $data = $this->body($r);
        $this->created['posts'][] = $data['id'];
        self::assertSame('ISO_ODD', $data['recurrence']['weekPattern']);
        self::assertSame('ISO_ODD', $data['recurrence']['effectiveWeekPattern']);
        self::assertSame(2, $data['recurrence']['interval']);
        self::assertSame('2027-01-04', $data['recurrence']['anchorDate']);

        $post = $this->em->find(SurgeonSchedulePost::class, $data['id']);
        self::assertSame(['2027-01-07', '2027-01-21'], $this->januaryPreviewDates($site, $post->getId()));
    }

    #[WithoutErrorHandler]
    public function test_api_reads_historical_presets_sent_by_an_older_client_as_iso_and_keeps_real_alternation(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $base = ['surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN', 'startDate' => '2026-12-01'];

        // Old "Semaines paires" payload (no weekPattern): ISO_EVEN (B00-1).
        $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [1], 'anchorDate' => '2024-01-08']]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $this->created['posts'][] = $this->body($r)['id'];
        self::assertSame('ISO_EVEN', $this->body($r)['recurrence']['weekPattern']);
        self::assertSame('2027-01-11', $this->body($r)['recurrence']['anchorDate']);

        // "Une semaine sur deux" from a start date: real alternation, anchor kept.
        $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [2], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ALTERNATING']]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $alt = $this->body($r);
        $this->created['posts'][] = $alt['id'];
        self::assertSame('ALTERNATING', $alt['recurrence']['weekPattern']);
        self::assertSame('2026-12-01', $alt['recurrence']['anchorDate']);
        // Strict alternation from 2026-12-01: 12-15, 12-29, 01-12, 01-26 (not ISO-aligned).
        self::assertSame(['2027-01-12', '2027-01-26'], $this->januaryPreviewDates($site, $alt['id']));

        // Every week without pattern.
        $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [3], 'anchorDate' => '2026-12-01']]);
        $this->created['posts'][] = $this->body($r)['id'];
        self::assertSame('EVERY_WEEK', $this->body($r)['recurrence']['weekPattern']);
    }

    #[WithoutErrorHandler]
    public function test_api_rejects_inconsistent_patterns(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $base = ['surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN', 'startDate' => '2026-12-01'];
        foreach ([
            ['frequency' => 'MONTHLY', 'weekdays' => [1], 'monthWeeks' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ISO_ODD'],
            ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ALTERNATING'],
            ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'EVERY_WEEK'],
            ['frequency' => 'WEEKLY', 'weekdays' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ISO_SOMETHING'],
        ] as $recurrence) {
            $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => $recurrence]);
            self::assertSame(400, $r->getStatusCode(), json_encode($recurrence) . ' ' . $r->getContent());
        }
    }

    // ── Preview / génération ─────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_unclassified_post_keeps_historical_dates_until_classified_then_follows_iso(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $post = $this->legacyPost($surgeon, $site, 4, 2, '2024-01-01'); // old "impaires", Thursday

        // Non-regression: until classified, exactly the historical (inverted) January.
        self::assertSame(['2027-01-14', '2027-01-28'], $this->januaryPreviewDates($site, $post->getId()));

        $result = static::getContainer()->get(RecurrenceWeekPatternMigrationService::class)->apply([$post->getId()]);
        self::assertSame([$post->getId()], $result['applied']);
        self::assertSame(['2027-01-07', '2027-01-21'], $this->januaryPreviewDates($site, $post->getId()));
    }

    #[WithoutErrorHandler]
    public function test_occurrence_exception_applies_to_iso_dates(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $post = $this->legacyPost($surgeon, $site, 4, 2, '2024-01-01');
        static::getContainer()->get(RecurrenceWeekPatternMigrationService::class)->apply([$post->getId()]);
        $post = $this->reload($post);

        $e = (new PlanningOccurrenceException())->setPost($post)->setOccurrenceDate(new \DateTimeImmutable('2027-01-07'))
            ->setType(OccurrenceExceptionType::CANCELLED)->setCreatedBy($this->em->find(User::class, $this->manager->getId()));
        $this->em->persist($e);
        $this->em->flush();

        self::assertSame(['2027-01-21'], $this->januaryPreviewDates($site, $post->getId()));
    }

    #[WithoutErrorHandler]
    public function test_published_missions_are_never_touched_by_classification_and_generation(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $instr = $this->user('ROLE_INSTRUMENTIST');
        $site = $this->site();
        $post = $this->legacyPost($surgeon, $site, 4, 2, '2024-01-01');

        // A version published with the historical (wrong) date 2027-01-14.
        $v = (new PlanningVersion())->setSite($site)->setPeriodStart(new \DateTimeImmutable('2027-01-01'))
            ->setPeriodEnd(new \DateTimeImmutable('2027-01-31'))->setVersionNumber(random_int(1000, 999999))
            ->setStatus(PlanningVersionStatus::ACTIVE)->setGeneratedBy($this->manager);
        $this->em->persist($v);
        $m = (new Mission())->setStatus(MissionStatus::ASSIGNED)->setType(MissionType::BLOCK)->setSurgeon($surgeon)
            ->setInstrumentist($instr)->setSite($site)->setStartAt(new \DateTimeImmutable('2027-01-14 08:00:00'))
            ->setEndAt(new \DateTimeImmutable('2027-01-14 13:00:00'))->setCreatedBy($this->manager)
            ->setSchedulePrecision(SchedulePrecision::EXACT)->setPlanningVersion($v);
        $m->linkToScheduleOccurrence($post, new \DateTimeImmutable('2027-01-14'));
        $this->em->persist($m);
        $this->em->flush();
        $this->created['versions'][] = $v->getId();
        $this->created['missions'][] = $m->getId();
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$m->getId()]);

        // The plan reports the published mission on a date that leaves the recurrence.
        $plan = static::getContainer()->get(RecurrenceWeekPatternMigrationService::class)
            ->plan(new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-01-31'), [$post->getId()]);
        self::assertContains('2027-01-14', $plan[0]['datesRemoved']);
        self::assertContains('2027-01-07', $plan[0]['datesAdded']);
        self::assertStringContainsString('mission #' . $m->getId(), implode("\n", $plan[0]['affected']));

        static::getContainer()->get(RecurrenceWeekPatternMigrationService::class)->apply([$post->getId()]);

        $r = $this->request('POST', '/api/planning/v2/generate', ['siteId' => $site->getId(), 'siteGroupId' => null, 'year' => 2027, 'month' => 1]);
        self::assertContains($r->getStatusCode(), [200, 201], (string) $r->getContent());
        $this->created['versions'][] = $this->body($r)['versionId'];

        $after = $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$m->getId()]);
        self::assertSame($before, $after, 'A published mission is never regenerated nor moved (R-01).');
        $drafts = $this->em->getConnection()->fetchFirstColumn(
            "SELECT DATE(start_at) FROM mission WHERE schedule_post_id = ? AND status = 'DRAFT' ORDER BY start_at", [$post->getId()]);
        self::assertSame(['2027-01-07', '2027-01-21'], $drafts);
    }

    // ── Commande de classification ───────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_command_checks_without_writing_then_applies_only_named_posts_idempotently_and_reverts(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $odd = $this->legacyPost($surgeon, $site, 4, 2, '2024-01-01');
        $evenInactive = $this->legacyPost($surgeon, $site, 1, 2, '2024-01-08', active: false);
        $realAlt = $this->legacyPost($surgeon, $site, 2, 2, '2026-10-19');
        $ids = [$odd->getId(), $evenInactive->getId(), $realAlt->getId()];
        $snapshot = fn () => $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, recurrence_interval, recurrence_anchor_date, recurrence_week_pattern FROM surgeon_schedule_post WHERE id IN (?, ?, ?) ORDER BY id', $ids);

        // Check mode: nothing written, classifiable posts reported (exit 1).
        $before = $snapshot();
        $t = $this->command(['--from' => '2026-12-01', '--to' => '2027-03-31', '--post' => array_map('strval', $ids)]);
        self::assertSame(1, $t->getStatusCode());
        self::assertSame($before, $snapshot());
        self::assertStringContainsString('ISO_ODD', $t->getDisplay());
        self::assertStringContainsString('REAL_ALTERNATION', $t->getDisplay());

        // --apply without --post is refused.
        self::assertSame(2, $this->command(['--apply' => true])->getStatusCode());

        // Apply: the two historical presets (including the inactive one); never the real alternation.
        $t = $this->command(['--apply' => true, '--post' => array_map('strval', $ids)]);
        self::assertSame(1, $t->getStatusCode(), $t->getDisplay()); // real alternation skipped
        $rows = array_column($snapshot(), null, 'id');
        self::assertSame('ISO_ODD', $rows[$odd->getId()]['recurrence_week_pattern']);
        self::assertSame('2027-01-04', $rows[$odd->getId()]['recurrence_anchor_date']);
        self::assertSame('ISO_EVEN', $rows[$evenInactive->getId()]['recurrence_week_pattern']);
        self::assertSame('2027-01-11', $rows[$evenInactive->getId()]['recurrence_anchor_date']);
        self::assertNull($rows[$realAlt->getId()]['recurrence_week_pattern']);
        self::assertSame('2026-10-19', $rows[$realAlt->getId()]['recurrence_anchor_date']);
        $this->em->clear();
        self::assertFalse($this->em->find(SurgeonSchedulePost::class, $evenInactive->getId())->isActive(), 'classification never reactivates');

        // Journaled (governed entity, before → after).
        $journal = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM activity_event WHERE subject_id = ? AND event_type LIKE 'SURGEON_SCHEDULE_POST_%'", [$odd->getId()]);
        self::assertGreaterThanOrEqual(1, $journal);

        // Idempotent: a second apply changes nothing.
        $after = $snapshot();
        $t = $this->command(['--apply' => true, '--post' => [(string) $odd->getId()]]);
        self::assertStringContainsString('déjà classé', $t->getDisplay());
        self::assertSame($after, $snapshot());

        // Revert: exact previous state.
        $t = $this->command(['--revert' => true, '--post' => [(string) $odd->getId(), (string) $evenInactive->getId()]]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertSame($before, $snapshot());
    }

    #[WithoutErrorHandler]
    public function test_command_refuses_a_post_covered_by_a_draft_planning(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $post = $this->legacyPost($surgeon, $site, 4, 2, '2024-01-01');
        $v = (new PlanningVersion())->setSite($site)->setPeriodStart(new \DateTimeImmutable('2027-01-01'))
            ->setPeriodEnd(new \DateTimeImmutable('2027-01-31'))->setVersionNumber(random_int(1000, 999999))
            ->setStatus(PlanningVersionStatus::DRAFT)->setGeneratedBy($this->manager);
        $this->em->persist($v);
        $this->em->flush();
        $this->created['versions'][] = $v->getId();

        $t = $this->command(['--apply' => true, '--post' => [(string) $post->getId()]]);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('brouillon', $t->getDisplay());
        self::assertNull($this->em->getConnection()->fetchOne('SELECT recurrence_week_pattern FROM surgeon_schedule_post WHERE id = ?', [$post->getId()]));
    }
}
