<?php

namespace App\Tests\Functional;

use App\Entity\Absence;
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
use App\Service\RecurrenceAlternationRestorationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-197 (BL-123) — continuous alternation on a real database: post API (ISO parities refused,
 * historical presets sent by an older client kept as alternation, legacy D-195 ISO rows read and
 * exposed as their continuous alternation), V2 preview of January 2027, exceptions, inactive posts
 * reactivated, the restoration command (check / apply / idempotence / journal / revert) and the
 * preservation of published missions (R-01).
 */
final class RecurrenceAlternationFunctionalTest extends WebTestCase
{
    use ClockSensitiveTrait;

    private const PASSWORD = 'D197Alternation!2026';

    private EntityManagerInterface $em;
    private KernelBrowser $client;
    private string $token;
    private User $manager;
    /** @var array<string, list<int>> */
    private array $created = ['missions' => [], 'versions' => [], 'exceptions' => [], 'posts' => [], 'shift' => [], 'users' => [], 'sites' => [], 'absences' => []];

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
            foreach ($this->created['absences'] as $id) {
                $conn->executeStatement('DELETE FROM absence WHERE id = ?', [$id]);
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
        $u = (new User())->setEmail('d197-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true);
        $this->em->persist($u);
        $this->em->flush();
        $this->created['users'][] = $u->getId();

        return $u;
    }

    private function site(): Hospital
    {
        $h = (new Hospital())->setName('D197 ' . bin2hex(random_bytes(3)));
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

    /** A post exactly as D-195 stored it on 2026-12-08 (ISO pattern, compatibility anchor). */
    private function d195Post(User $surgeon, Hospital $site, int $weekday, RecurrenceWeekPattern $pattern, bool $active = true): SurgeonSchedulePost
    {
        $p = $this->legacyPost($surgeon, $site, $weekday, 2, $pattern === RecurrenceWeekPattern::ISO_ODD ? '2027-01-04' : '2027-01-11', $active);
        $this->em->getConnection()->executeStatement('UPDATE surgeon_schedule_post SET recurrence_week_pattern = ? WHERE id = ?', [$pattern->value, $p->getId()]);
        $this->em->refresh($p);

        return $p;
    }

    private function command(array $args): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('app:recurrence:restore-alternation'));
        $tester->execute($args);

        return $tester;
    }

    // ── API ─────────────────────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_api_refuses_iso_parities(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        foreach (['ISO_ODD', 'ISO_EVEN'] as $pattern) {
            $r = $this->request('POST', '/api/planning/surgeon-posts', [
                'surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN',
                'startDate' => '2026-12-01',
                'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [4], 'anchorDate' => '2024-01-01', 'weekPattern' => $pattern],
            ]);
            self::assertSame(400, $r->getStatusCode(), (string) $r->getContent());
            self::assertStringContainsString('D-197', (string) $r->getContent());
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM surgeon_schedule_post WHERE surgeon_id = ?', [$surgeon->getId()]));
    }

    #[WithoutErrorHandler]
    public function test_api_keeps_historical_presets_sent_by_an_older_client_as_continuous_alternation(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $base = ['surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN', 'startDate' => '2026-12-01'];

        // Old "Semaines impaires" payload (no weekPattern): never re-read as ISO (B00-1 cancelled).
        $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [5], 'anchorDate' => '2024-01-01']]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $odd = $this->body($r);
        $this->created['posts'][] = $odd['id'];
        self::assertSame('ALTERNATING', $odd['recurrence']['weekPattern']);
        self::assertSame('2024-01-01', $odd['recurrence']['anchorDate']);
        self::assertSame('2024-01-01', $odd['recurrence']['effectiveAnchorDate']);
        // Fridays 15 and 29 January 2027 (and 1 January), not 8 and 22.
        self::assertSame(['2027-01-01', '2027-01-15', '2027-01-29'], $this->januaryPreviewDates($site, $odd['id']));

        // "Une semaine sur deux" from a start date: alternation, anchor kept.
        $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [2], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ALTERNATING']]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $alt = $this->body($r);
        $this->created['posts'][] = $alt['id'];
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
            ['frequency' => 'MONTHLY', 'weekdays' => [1], 'monthWeeks' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ALTERNATING'],
            ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ALTERNATING'],
            ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'EVERY_WEEK'],
            ['frequency' => 'WEEKLY', 'weekdays' => [1], 'anchorDate' => '2026-12-01', 'weekPattern' => 'ISO_SOMETHING'],
        ] as $recurrence) {
            $r = $this->request('POST', '/api/planning/surgeon-posts', $base + ['recurrence' => $recurrence]);
            self::assertSame(400, $r->getStatusCode(), json_encode($recurrence) . ' ' . $r->getContent());
        }
    }

    #[WithoutErrorHandler]
    public function test_legacy_d195_rows_are_read_and_exposed_as_their_continuous_alternation(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $odd  = $this->d195Post($surgeon, $site, 5, RecurrenceWeekPattern::ISO_ODD);   // Friday "impaires"
        $even = $this->d195Post($surgeon, $site, 2, RecurrenceWeekPattern::ISO_EVEN);  // Tuesday "paires"

        self::assertSame(['2027-01-01', '2027-01-15', '2027-01-29'], $this->januaryPreviewDates($site, $odd->getId()));
        self::assertSame(['2027-01-05', '2027-01-19'], $this->januaryPreviewDates($site, $even->getId()));

        $r = $this->request('GET', '/api/planning/surgeon-posts/' . $odd->getId());
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        $rec = $this->body($r)['recurrence'];
        self::assertSame('ISO_ODD', $rec['weekPattern']);
        self::assertSame('ALTERNATING', $rec['effectiveWeekPattern']);
        self::assertSame('2024-01-01', $rec['effectiveAnchorDate']);
        self::assertSame(2, $rec['effectiveInterval']);
    }

    // ── Preview / génération ─────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_occurrence_exception_applies_to_continuous_dates(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $post = $this->d195Post($surgeon, $site, 4, RecurrenceWeekPattern::ISO_ODD);

        $e = (new PlanningOccurrenceException())->setPost($post)->setOccurrenceDate(new \DateTimeImmutable('2027-01-14'))
            ->setType(OccurrenceExceptionType::CANCELLED)->setCreatedBy($this->em->find(User::class, $this->manager->getId()));
        $this->em->persist($e);
        $this->em->flush();

        self::assertSame(['2027-01-28'], $this->januaryPreviewDates($site, $post->getId()));
    }

    #[WithoutErrorHandler]
    public function test_inactive_post_restored_then_reactivated_keeps_the_right_phase(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $post = $this->d195Post($surgeon, $site, 1, RecurrenceWeekPattern::ISO_EVEN, active: false);
        self::assertSame([], $this->januaryPreviewDates($site, $post->getId()), 'inactive: never generated');

        $t = $this->command(['--apply' => true, '--post' => [(string) $post->getId()]]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertFalse($this->reload($post)->isActive(), 'restoration never reactivates');

        $this->em->getConnection()->executeStatement('UPDATE surgeon_schedule_post SET active = 1 WHERE id = ?', [$post->getId()]);
        self::assertSame(['2027-01-04', '2027-01-18'], $this->januaryPreviewDates($site, $post->getId()));
        $r = $this->request('POST', '/api/planning/v2/preview', ['siteId' => $site->getId(), 'siteGroupId' => null, 'year' => 2033, 'month' => 1]);
        $dates = array_values(array_map(static fn (array $l) => $l['date'], array_filter($this->body($r)['lines'], static fn (array $l) => $l['postId'] === $post->getId())));
        sort($dates);
        // 2032 is a 53-week ISO year: still continuous (… 2032-12-13, 2032-12-27, 2033-01-10, 2033-01-24;
        // 469 weeks after 2024-01-08 is 2033-01-03, odd: not a "paires" week).
        self::assertSame(['2033-01-10', '2033-01-24'], $dates);
    }

    #[WithoutErrorHandler]
    public function test_published_missions_are_never_touched_by_restoration_and_generation(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $instr = $this->user('ROLE_INSTRUMENTIST');
        $site = $this->site();
        $post = $this->d195Post($surgeon, $site, 4, RecurrenceWeekPattern::ISO_ODD);

        // A version published with the D-195 (wrong) date 2027-01-07.
        $v = (new PlanningVersion())->setSite($site)->setPeriodStart(new \DateTimeImmutable('2027-01-01'))
            ->setPeriodEnd(new \DateTimeImmutable('2027-01-31'))->setVersionNumber(random_int(1000, 999999))
            ->setStatus(PlanningVersionStatus::ACTIVE)->setGeneratedBy($this->manager);
        $this->em->persist($v);
        $m = (new Mission())->setStatus(MissionStatus::ASSIGNED)->setType(MissionType::BLOCK)->setSurgeon($this->em->find(User::class, $surgeon->getId()))
            ->setInstrumentist($this->em->find(User::class, $instr->getId()))->setSite($this->em->find(Hospital::class, $site->getId()))
            ->setStartAt(new \DateTimeImmutable('2027-01-07 08:00:00'))
            ->setEndAt(new \DateTimeImmutable('2027-01-07 13:00:00'))->setCreatedBy($this->em->find(User::class, $this->manager->getId()))
            ->setSchedulePrecision(SchedulePrecision::EXACT)->setPlanningVersion($v);
        $m->linkToScheduleOccurrence($this->em->find(SurgeonSchedulePost::class, $post->getId()), new \DateTimeImmutable('2027-01-07'));
        $this->em->persist($m);
        $this->em->flush();
        $this->created['versions'][] = $v->getId();
        $this->created['missions'][] = $m->getId();
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$m->getId()]);

        // The plan reports the published mission as linked off the corrected rule.
        $plan = static::getContainer()->get(RecurrenceAlternationRestorationService::class)
            ->plan(new \DateTimeImmutable('2027-01-01'), new \DateTimeImmutable('2027-01-31'), [$post->getId()]);
        self::assertSame(['2027-01-14', '2027-01-28'], $plan[0]['occurrences']);
        self::assertStringContainsString('mission #' . $m->getId(), implode("\n", $plan[0]['misaligned']));

        static::getContainer()->get(RecurrenceAlternationRestorationService::class)->restore([$post->getId()]);

        $r = $this->request('POST', '/api/planning/v2/generate', ['siteId' => $site->getId(), 'siteGroupId' => null, 'year' => 2027, 'month' => 1]);
        self::assertContains($r->getStatusCode(), [200, 201], (string) $r->getContent());
        $this->created['versions'][] = $this->body($r)['versionId'];

        $after = $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$m->getId()]);
        self::assertSame($before, $after, 'A published mission is never regenerated nor moved by generation (R-01).');
    }

    // ── D-197 — date de référence, aperçu, phase conservée (formulaire des postes) ──

    /** @return array<string, mixed> */
    private function previewOf(array $recurrence, string $startDate, ?int $postId = null, ?string $endDate = null): Response
    {
        return $this->request('POST', '/api/planning/surgeon-posts/recurrence-preview', array_filter([
            'recurrence' => $recurrence, 'startDate' => $startDate, 'endDate' => $endDate, 'postId' => $postId,
        ], static fn ($v) => $v !== null));
    }

    private static function fridays(string $reference): array
    {
        return ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [5], 'anchorDate' => $reference, 'weekPattern' => 'ALTERNATING', 'monthWeeks' => []];
    }

    /** @return array<string, ?string> date => preview status of this post's lines for one month */
    private function monthLines(Hospital $site, int $postId, int $year, int $month): array
    {
        $r = $this->request('POST', '/api/planning/v2/preview', ['siteId' => $site->getId(), 'siteGroupId' => null, 'year' => $year, 'month' => $month]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        $out = [];
        foreach ($this->body($r)['lines'] as $line) {
            if ($line['postId'] === $postId) {
                $out[$line['date']] = ($line['status'] ?? null) . ' ' . ($line['startTime'] ?? '') . '-' . ($line['endTime'] ?? '');
            }
        }
        ksort($out);

        return $out;
    }

    #[WithoutErrorHandler]
    public function test_post_form_reference_date_and_six_occurrence_preview(): void
    {
        self::mockTime('2026-12-18 09:00:00');
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();

        // Specification example: Friday, every other week, reference date 15 January 2027.
        $r = $this->previewOf(self::fridays('2027-01-15'), '2027-01-15');
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame(['2027-01-15', '2027-01-29', '2027-02-12', '2027-02-26', '2027-03-12', '2027-03-26'], array_column($this->body($r)['occurrences'], 'date'));
        self::assertSame('2027-01-15', $this->body($r)['referenceDate']);
        self::assertNull($this->body($r)['phaseChanged']);

        // The reference date must be a day of the post (a Thursday for a Friday post is refused).
        $r = $this->previewOf(self::fridays('2027-01-14'), '2027-01-01');
        self::assertSame(400, $r->getStatusCode());
        self::assertStringContainsString('doit être un jour où le poste est prévu (vendredi)', $this->body($r)['error']['message']);
        $r = $this->request('POST', '/api/planning/surgeon-posts', ['surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN', 'startDate' => '2027-01-01', 'recurrence' => self::fridays('2027-01-14')]);
        self::assertSame(400, $r->getStatusCode());

        // Reference date BEFORE the validity start date: independent parameters, same rotation.
        $r = $this->request('POST', '/api/planning/surgeon-posts', ['surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN', 'startDate' => '2027-01-04', 'recurrence' => self::fridays('2026-01-02')]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $post = $this->body($r);
        $this->created['posts'][] = $post['id'];
        self::assertSame('2026-01-02', $post['recurrence']['anchorDate']);
        self::assertSame('2026-01-02', $post['recurrence']['referenceDate']);
        self::assertSame('2027-01-04', $post['startDate']);
        self::assertSame('2027-01-15', $post['nextOccurrence'], 'first occurrence of the rotation from the start date');
        self::assertSame(['2027-01-15', '2027-01-29'], $this->januaryPreviewDates($site, $post['id']));
        // Several months generated independently, across the summer-time change of 28 March 2027:
        // same phase, same local hours.
        self::assertSame(['2027-03-12' => 'COVERED 08:00-13:00', '2027-03-26' => 'COVERED 08:00-13:00'], array_map(static fn ($v) => str_replace(['UNCOVERED', 'OPEN'], 'COVERED', $v), $this->monthLines($site, $post['id'], 2027, 3)));
        self::assertSame(['2027-04-09', '2027-04-23'], array_keys($this->monthLines($site, $post['id'], 2027, 4)));
        foreach ($this->monthLines($site, $post['id'], 2027, 4) as $line) {
            self::assertStringEndsWith('08:00-13:00', $line);
        }
    }

    #[WithoutErrorHandler]
    public function test_editing_keeps_the_historical_anchor_and_a_new_phase_is_explicit_and_never_touches_published_missions(): void
    {
        self::mockTime('2026-12-18 09:00:00');
        $surgeon = $this->user('ROLE_SURGEON');
        $instr = $this->user('ROLE_INSTRUMENTIST');
        $site = $this->site();
        // A post restored by D-197: historical Monday anchor 2024-01-01, Friday.
        $post = $this->legacyPost($surgeon, $site, 5, 2, '2024-01-01');
        $this->em->getConnection()->executeStatement("UPDATE surgeon_schedule_post SET recurrence_week_pattern = 'ALTERNATING' WHERE id = ?", [$post->getId()]);
        $mondays = [];
        foreach (['2024-01-01', '2024-01-08'] as $anchor) {
            $mondays[$anchor] = $this->legacyPost($surgeon, $site, 1, 2, $anchor)->getId();
            $this->em->getConnection()->executeStatement("UPDATE surgeon_schedule_post SET recurrence_week_pattern = 'ALTERNATING' WHERE id = ?", [$mondays[$anchor]]);
        }

        $shown = $this->body($this->request('GET', '/api/planning/surgeon-posts/' . $post->getId()));
        self::assertSame('2024-01-01', $shown['recurrence']['anchorDate'], 'technical anchor kept');
        self::assertSame('2026-12-18', $shown['recurrence']['referenceDate'], 'shown as a real occurrence, same phase');
        self::assertSame('2026-12-18', $shown['nextOccurrence']);
        // A cancelled date (exception) is never offered as the reference date: the next planned one is.
        $e = (new PlanningOccurrenceException())->setPost($this->em->find(SurgeonSchedulePost::class, $post->getId()))->setOccurrenceDate(new \DateTimeImmutable('2026-12-18'))
            ->setType(OccurrenceExceptionType::CANCELLED)->setCreatedBy($this->em->find(User::class, $this->manager->getId()));
        $this->em->persist($e);
        $this->em->flush();
        $shown = $this->body($this->request('GET', '/api/planning/surgeon-posts/' . $post->getId()));
        self::assertSame('2027-01-01', $shown['recurrence']['referenceDate']);
        self::assertSame('2027-01-01', $shown['nextOccurrence']);
        $this->em->remove($e);
        $this->em->flush();
        // Restored Monday posts (historical anchors 2024-01-01 / 2024-01-08 fall on a Monday):
        // the reference date shown is the next planned occurrence, never a 2024 date.
        // Today 2026-12-18: 2024-01-01 → Mondays 28/12/2026, 11/01/2027 ; 2024-01-08 → 21/12/2026, 04/01/2027.
        foreach (['2024-01-01' => '2026-12-28', '2024-01-08' => '2026-12-21'] as $anchor => $expected) {
            $shownMonday = $this->body($this->request('GET', '/api/planning/surgeon-posts/' . $mondays[$anchor]));
            self::assertSame($anchor, $shownMonday['recurrence']['anchorDate'], 'technical anchor kept');
            self::assertSame($expected, $shownMonday['recurrence']['referenceDate'], 'never a 2024 date');
            self::assertSame($expected, $shownMonday['nextOccurrence']);
        }

        // A published mission of this post (1 January 2027).
        $v = (new PlanningVersion())->setSite($this->em->find(Hospital::class, $site->getId()))->setPeriodStart(new \DateTimeImmutable('2027-01-01'))
            ->setPeriodEnd(new \DateTimeImmutable('2027-01-31'))->setVersionNumber(random_int(1000, 999999))
            ->setStatus(PlanningVersionStatus::ACTIVE)->setGeneratedBy($this->em->find(User::class, $this->manager->getId()));
        $this->em->persist($v);
        $m = (new Mission())->setStatus(MissionStatus::ASSIGNED)->setType(MissionType::BLOCK)->setSurgeon($this->em->find(User::class, $surgeon->getId()))
            ->setInstrumentist($this->em->find(User::class, $instr->getId()))->setSite($this->em->find(Hospital::class, $site->getId()))
            ->setStartAt(new \DateTimeImmutable('2027-01-01 08:00:00'))->setEndAt(new \DateTimeImmutable('2027-01-01 13:00:00'))
            ->setCreatedBy($this->em->find(User::class, $this->manager->getId()))->setSchedulePrecision(SchedulePrecision::EXACT)->setPlanningVersion($v);
        $m->linkToScheduleOccurrence($this->em->find(SurgeonSchedulePost::class, $post->getId()), new \DateTimeImmutable('2027-01-01'));
        $this->em->persist($m);
        $this->em->flush();
        $this->created['versions'][] = $v->getId();
        $this->created['missions'][] = $m->getId();
        $before = $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$m->getId()]);

        // Saving the date shown (same phase): the anchor 2024-01-01 is kept, nothing changes.
        $r = $this->previewOf(self::fridays('2026-12-18'), '2026-06-01', $post->getId());
        self::assertFalse($this->body($r)['phaseChanged']);
        $r = $this->request('PATCH', '/api/planning/surgeon-posts/' . $post->getId(), ['recurrence' => self::fridays('2026-12-18')]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame('2024-01-01', $this->body($r)['recurrence']['anchorDate']);
        self::assertSame(['2027-01-01', '2027-01-15', '2027-01-29'], $this->januaryPreviewDates($site, $post->getId()));
        // Any other date of the same rotation too (Friday 29 January 2027).
        $r = $this->request('PATCH', '/api/planning/surgeon-posts/' . $post->getId(), ['recurrence' => self::fridays('2027-01-29')]);
        self::assertSame('2024-01-01', $this->body($r)['recurrence']['anchorDate']);

        // Another phase: an explicit decision, announced by the preview, applied to the post only.
        $r = $this->previewOf(self::fridays('2027-01-08'), '2026-06-01', $post->getId());
        self::assertTrue($this->body($r)['phaseChanged']);
        self::assertSame(['2026-12-25', '2027-01-08', '2027-01-22'], array_slice(array_column($this->body($r)['occurrences'], 'date'), 0, 3));
        $r = $this->request('PATCH', '/api/planning/surgeon-posts/' . $post->getId(), ['recurrence' => self::fridays('2027-01-08')]);
        self::assertSame(200, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame('2027-01-08', $this->body($r)['recurrence']['anchorDate']);
        self::assertSame($before, $this->em->getConnection()->fetchAssociative('SELECT * FROM mission WHERE id = ?', [$m->getId()]),
            'a published mission is never altered by a post edit');
    }

    #[WithoutErrorHandler]
    public function test_exceptions_absences_and_deactivation_never_move_the_rotation(): void
    {
        self::mockTime('2026-12-18 09:00:00');
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $r = $this->request('POST', '/api/planning/surgeon-posts', ['surgeonId' => $surgeon->getId(), 'siteId' => $site->getId(), 'type' => 'BLOCK', 'period' => 'MATIN', 'startDate' => '2027-01-15', 'recurrence' => self::fridays('2027-01-15')]);
        self::assertSame(201, $r->getStatusCode(), (string) $r->getContent());
        $id = $this->body($r)['id'];
        $this->created['posts'][] = $id;
        $expected = ['2027-01-15', '2027-01-29', '2027-02-12', '2027-02-26', '2027-03-12', '2027-03-26'];

        // A cancelled occurrence (exception): shown as such, the following dates do not move.
        $r = $this->request('POST', "/api/planning/surgeon-posts/{$id}/exceptions", ['occurrenceDate' => '2027-01-29', 'type' => 'CANCELLED']);
        self::assertContains($r->getStatusCode(), [200, 201], (string) $r->getContent());
        $preview = $this->body($this->previewOf(self::fridays('2027-01-15'), '2027-01-15', $id));
        self::assertSame($expected, array_column($preview['occurrences'], 'date'));
        self::assertSame([null, 'CANCELLED', null, null, null, null], array_column($preview['occurrences'], 'exception'));
        self::assertFalse($preview['phaseChanged']);
        // The next EFFECTIVE occurrence skips a cancelled date (list and single post).
        self::mockTime('2027-01-20 09:00:00');
        self::assertSame('2027-02-12', $this->body($this->request('GET', "/api/planning/surgeon-posts/{$id}"))['nextOccurrence']);
        $listed = array_values(array_filter($this->body($this->request('GET', '/api/planning/surgeon-posts?siteId=' . $site->getId()))['items'], static fn (array $p) => $p['id'] === $id));
        self::assertSame('2027-02-12', $listed[0]['nextOccurrence']);
        self::mockTime('2026-12-18 09:00:00');

        // A surgeon absence on 12 February: that line is neutralised, the rotation continues.
        $a = (new Absence())->setUser($this->em->find(User::class, $surgeon->getId()))->setDateStart(new \DateTimeImmutable('2027-02-08'))
            ->setDateEnd(new \DateTimeImmutable('2027-02-14'))->setCreatedBy($this->em->find(User::class, $this->manager->getId()));
        $this->em->persist($a);
        $this->em->flush();
        $this->created['absences'][] = $a->getId();
        $feb = $this->monthLines($site, $id, 2027, 2);
        self::assertSame(['2027-02-12', '2027-02-26'], array_keys($feb));
        self::assertStringStartsWith('SKIPPED', $feb['2027-02-12']);
        self::assertStringStartsNotWith('SKIPPED', $feb['2027-02-26']);
        self::assertSame(['2027-03-12', '2027-03-26'], array_keys($this->monthLines($site, $id, 2027, 3)));

        // Deactivation then reactivation: same anchor, same dates.
        self::assertSame(204, $this->request('DELETE', "/api/planning/surgeon-posts/{$id}")->getStatusCode());
        self::assertSame([], $this->monthLines($site, $id, 2027, 3), 'inactive: never generated');
        $r = $this->request('PATCH', "/api/planning/surgeon-posts/{$id}", ['active' => true]);
        self::assertSame('2027-01-15', $this->body($r)['recurrence']['anchorDate']);
        self::assertSame($expected, array_column($this->body($this->previewOf(self::fridays('2027-01-15'), '2027-01-15', $id))['occurrences'], 'date'));
        self::assertSame(['2027-03-12', '2027-03-26'], array_keys($this->monthLines($site, $id, 2027, 3)));
    }

    #[WithoutErrorHandler]
    public function test_other_recurrence_modes_are_unchanged_in_the_preview(): void
    {
        self::mockTime('2026-12-18 09:00:00');
        $r = $this->previewOf(['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [1, 4], 'anchorDate' => '2026-12-21', 'weekPattern' => 'EVERY_WEEK', 'monthWeeks' => []], '2026-12-21');
        self::assertSame(['2026-12-21', '2026-12-24', '2026-12-28', '2026-12-31', '2027-01-04', '2027-01-07'], array_column($this->body($r)['occurrences'], 'date'));
        self::assertNull($this->body($r)['referenceDate']);
        // Second and fourth Tuesdays of the month.
        $r = $this->previewOf(['frequency' => 'MONTHLY', 'interval' => 1, 'weekdays' => [2], 'anchorDate' => '2026-12-01', 'monthWeeks' => [2, 4]], '2026-12-01');
        self::assertSame(['2026-12-22', '2027-01-12', '2027-01-26', '2027-02-09', '2027-02-23', '2027-03-09'], array_column($this->body($r)['occurrences'], 'date'));
        // Ended validity: nothing left to show.
        $r = $this->previewOf(self::fridays('2026-01-02'), '2026-01-01', null, '2026-06-30');
        self::assertSame([], $this->body($r)['occurrences']);
    }

    // ── Commande de restauration ──────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_command_checks_without_writing_then_restores_only_named_posts_idempotently_and_reverts_from_journal(): void
    {
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $odd = $this->d195Post($surgeon, $site, 4, RecurrenceWeekPattern::ISO_ODD);
        $evenInactive = $this->d195Post($surgeon, $site, 1, RecurrenceWeekPattern::ISO_EVEN, active: false);
        $nullPreset = $this->legacyPost($surgeon, $site, 3, 2, '2024-01-08');
        $realAlt = $this->legacyPost($surgeon, $site, 2, 2, '2026-10-19');
        $ids = [$odd->getId(), $evenInactive->getId(), $nullPreset->getId(), $realAlt->getId()];
        $snapshot = fn () => $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, recurrence_interval, recurrence_anchor_date, recurrence_week_pattern FROM surgeon_schedule_post WHERE id IN (?, ?, ?, ?) ORDER BY id', $ids);
        $preview = fn () => [$this->januaryPreviewDates($site, $odd->getId()), $this->januaryPreviewDates($site, $nullPreset->getId()), $this->januaryPreviewDates($site, $realAlt->getId())];

        // Check mode: nothing written, posts to restore reported (exit 1).
        $before = $snapshot();
        $datesBefore = $preview();
        $t = $this->command(['--from' => '2026-12-01', '--to' => '2027-03-31', '--post' => array_map('strval', $ids)]);
        self::assertSame(1, $t->getStatusCode());
        self::assertSame($before, $snapshot());
        self::assertStringContainsString('TO_RESTORE', $t->getDisplay());
        self::assertStringContainsString('EXPLICIT', $t->getDisplay());

        // --apply without --post is refused.
        self::assertSame(2, $this->command(['--apply' => true])->getStatusCode());

        // Apply: the three legacy rules (including the inactive one); never the real alternation.
        $dir = sys_get_temp_dir() . '/d197-' . bin2hex(random_bytes(4));
        $t = $this->command(['--apply' => true, '--post' => array_map('strval', $ids), '--journal-dir' => $dir]);
        self::assertSame(1, $t->getStatusCode(), $t->getDisplay()); // the real alternation is skipped
        $rows = array_column($snapshot(), null, 'id');
        foreach ([[$odd, '2024-01-01'], [$evenInactive, '2024-01-08'], [$nullPreset, '2024-01-08']] as [$p, $anchor]) {
            self::assertSame('ALTERNATING', $rows[$p->getId()]['recurrence_week_pattern']);
            self::assertSame('2', (string) $rows[$p->getId()]['recurrence_interval']);
            self::assertSame($anchor, $rows[$p->getId()]['recurrence_anchor_date']);
        }
        self::assertNull($rows[$realAlt->getId()]['recurrence_week_pattern']);
        self::assertSame($datesBefore, $preview(), 'date-neutral');

        // Journaled (governed entity, before → after).
        $journal = (int) $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM activity_event WHERE subject_id = ? AND event_type LIKE 'SURGEON_SCHEDULE_POST_%'", [$odd->getId()]);
        self::assertGreaterThanOrEqual(1, $journal);

        // Idempotent: a second apply changes nothing.
        $after = $snapshot();
        $t = $this->command(['--apply' => true, '--post' => [(string) $odd->getId()], '--journal-dir' => $dir]);
        self::assertStringContainsString('déjà explicite', $t->getDisplay());
        self::assertSame($after, $snapshot());

        // Revert from the JSON journal: exact previous state.
        $files = glob($dir . '/restore-alternation-*.json');
        self::assertCount(1, $files);
        $t = $this->command(['--revert' => $files[0]]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertSame($before, $snapshot());
        array_map('unlink', $files);
        @rmdir($dir);
    }
}
