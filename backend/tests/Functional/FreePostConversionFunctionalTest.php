<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningOccurrenceException;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\OccurrenceExceptionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Enum\ShiftPeriod;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-194 (lot 02b) — convertir un poste nominatif en poste libre, par l'API réelle et une vraie base : rien de
 * publié ne change, une salle encore occupée n'est jamais proposée, et un aperçu périmé n'est jamais appliqué.
 * Mercredis de journée à partir du 6 janvier 2027 ; conversion au 3 février.
 */
final class FreePostConversionFunctionalTest extends WebTestCase
{
    private const PASSWORD = 'Conversion123!';
    private const FROM = '2027-02-03';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $db;
    private Hospital $site;
    private User $manager;
    private User $surgeon;
    private string $token;
    private SurgeonSchedulePost $post;
    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->site = (new Hospital())->setName('Conversion ' . bin2hex(random_bytes(3)));
        $this->em->persist($this->site);
        $this->em->persist((new ShiftPeriodConfig())->setSite($this->site)->setPeriod(ShiftPeriod::JOURNEE)
            ->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('18:00')));
        [$this->manager, $this->token] = $this->user('ROLE_MANAGER');
        [$this->surgeon] = $this->user('ROLE_SURGEON');
        $this->reload();
        $this->post = $this->post();
        $this->em->flush();
        Clock::set(new MockClock('2027-01-11 10:00:00', 'Europe/Brussels'));
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        $site = [$this->site->getId()];
        $this->db->executeStatement('DELETE FROM audit_event WHERE actor_id IN (?)', [$this->userIds], [ArrayParameterType::INTEGER]);
        foreach ([
            'DELETE FROM released_operating_room_slot WHERE site_id = ?',
            'DELETE FROM free_schedule_post WHERE site_id = ?',
            'DELETE FROM mission WHERE site_id = ?',
            'DELETE FROM planning_version WHERE site_id = ?',
            'DELETE e FROM planning_occurrence_exception e JOIN surgeon_schedule_post p ON p.id = e.post_id WHERE p.site_id = ?',
            'DELETE FROM surgeon_schedule_post WHERE site_id = ?',
            'DELETE FROM shift_period_config WHERE site_id = ?',
        ] as $sql) {
            $this->db->executeStatement($sql, $site);
        }
        $this->db->executeStatement('DELETE FROM user WHERE id IN (?)', [$this->userIds], [ArrayParameterType::INTEGER]);
        $this->db->executeStatement('DELETE FROM hospital WHERE id = ?', $site);
        parent::tearDown();
    }

    public function test_published_missions_are_untouched_and_their_rooms_never_offered(): void
    {
        $kept = $this->mission('2027-02-10', MissionStatus::ASSIGNED);
        $this->mission('2027-02-17', MissionStatus::CANCELLED);
        // Publiée bien au-delà de l'horizon de 13 semaines : la matérialisation quotidienne ne doit jamais la doubler.
        $far = $this->mission('2027-05-05', MissionStatus::OPEN);
        // Ajoutée à la main, sans lien avec le poste : même chirurgien, même site, même jour.
        $manual = $this->mission('2027-02-24', MissionStatus::OPEN, linked: false);
        $before = $this->mission('2027-01-20', MissionStatus::ASSIGNED);
        $this->exception('2027-03-03', OccurrenceExceptionType::CANCELLED);
        $this->exception('2027-03-10', OccurrenceExceptionType::TIME_OVERRIDE);
        $this->releasedRoom('2027-03-17');
        $state = $this->missions();

        $preview = $this->preview();
        self::assertSame('2027-02-02', $preview['nominativeEnd']);
        self::assertSame(
            [['2027-02-10', 'MISSION'], ['2027-02-24', 'MISSION'], ['2027-03-03', 'EXCEPTION'], ['2027-03-17', 'RELEASED_ROOM'], ['2027-05-05', 'MISSION']],
            array_map(static fn (array $w) => [$w['date'], $w['reason']], $preview['withheld']),
        );
        self::assertSame($kept, $preview['withheld'][0]['mission']['id']);
        self::assertSame($manual, $preview['withheld'][1]['mission']['id']);
        self::assertSame(['2027-02-03', '2027-02-17', '2027-03-10', '2027-03-24', '2027-03-31', '2027-04-07'], $preview['offeredDates']);
        self::assertSame(['2027-03-10', 'TIME_OVERRIDE'], [$preview['manualExceptions'][0]['date'], $preview['manualExceptions'][0]['type']]);
        self::assertSame(0, $this->freePosts(), 'the preview writes nothing');

        $free = $this->convert($preview, ['title' => 'Mercredi libre']);
        self::assertSame(['Mercredi libre', self::FROM, null, '08:00', '18:00'], [$free['title'], $free['startDate'], $free['endDate'], $free['startTime'], $free['endTime']]);
        self::assertSame($this->post->getId(), $free['convertedFrom']['postId']);
        self::assertSame('2027-02-02', $this->db->fetchOne('SELECT end_date FROM surgeon_schedule_post WHERE id = ?', [$this->post->getId()]));
        self::assertSame($state, $this->missions(), 'no mission created, changed nor removed');
        self::assertContains($before, array_column($state, 'id'));

        $available = fn () => $this->db->fetchFirstColumn("SELECT occurrence_date FROM released_operating_room_slot WHERE free_post_id = ? AND status = 'AVAILABLE' ORDER BY occurrence_date", [$free['id']]);
        self::assertSame($preview['offeredDates'], $available());

        // Le temps passe : l'horizon atteint le 5 mai, dont la mission est toujours publiée.
        Clock::set(new MockClock('2027-02-15 02:00:00', 'Europe/Brussels'));
        $tester = new \Symfony\Component\Console\Tester\CommandTester((new \Symfony\Bundle\FrameworkBundle\Console\Application(static::$kernel))->find('app:free-posts:materialize'));
        self::assertSame(0, $tester->execute([]));
        self::assertContains('2027-05-12', $available());
        self::assertNotContains('2027-05-05', $available());

        // Remettre la date : refusé tant que la mission occupe la salle, permis une fois annulée.
        $dates = $this->occurrences($free['id']);
        self::assertSame($kept, $this->occurrencesAt($free['id'], '2027-02-10')['occupiedBy']['mission']['id']);
        self::assertFalse($dates['2027-02-24']['allowedActions']['restore']);
        $refused = $this->api('POST', '/api/planning/free-post-occurrences/' . $dates['2027-02-24']['id'] . '/restore', [], 409);
        self::assertSame('FREE_POST_ROOM_OCCUPIED', $refused['error']['code']);
        $this->db->executeStatement("UPDATE mission SET status = 'CANCELLED' WHERE id = ?", [$manual]);
        self::assertSame('AVAILABLE', $this->api('POST', '/api/planning/free-post-occurrences/' . $dates['2027-02-24']['id'] . '/restore', [])['status']);
        $room = $this->api('POST', '/api/planning/free-post-occurrences/' . $dates['2027-03-17']['id'] . '/restore', [], 409);
        self::assertSame('FREE_POST_ROOM_OCCUPIED', $room['error']['code'], 'already offered after an absence');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM notification_event WHERE user_id IN (?)', [$this->userIds], [ArrayParameterType::INTEGER]), 'nobody is notified');
        self::assertGreaterThan(0, $far);
    }

    public function test_a_planning_being_built_blocks_the_conversion(): void
    {
        $this->reload();
        $draft = (new PlanningVersion())->setSite($this->site)->setPeriodStart(new \DateTimeImmutable('2027-02-01'))->setPeriodEnd(new \DateTimeImmutable('2027-02-28'))->setGeneratedBy($this->manager);
        $this->em->persist($draft);
        $this->em->flush();

        $preview = $this->preview();
        self::assertSame($draft->getId(), $preview['blockingDrafts'][0]['versionId']);
        $refused = $this->convert($preview, [], 409);
        self::assertSame('FREE_POST_CONVERSION_DRAFT', $refused['error']['code']);
        self::assertSame(0, $this->freePosts());

        // Un brouillon de janvier ne couvre aucune date convertie en mars.
        self::assertSame([], $this->preview('2027-03-03')['blockingDrafts']);
    }

    public function test_a_stale_preview_is_never_applied_and_a_second_click_converts_once(): void
    {
        $preview = $this->preview();
        $this->mission('2027-02-10', MissionStatus::OPEN);
        self::assertSame('FREE_POST_CONVERSION_CHANGED', $this->convert($preview, [], 409)['error']['code']);
        self::assertSame(0, $this->freePosts());
        self::assertNull($this->db->fetchOne('SELECT end_date FROM surgeon_schedule_post WHERE id = ?', [$this->post->getId()]));

        $preview = $this->preview();
        $this->convert($preview);
        $this->convert($preview, [], 422);
        self::assertSame(1, $this->freePosts());
    }

    public function test_the_rotation_continues_without_shifting(): void
    {
        $this->reload();
        $this->post->getRecurrence()->setInterval(2)->setWeekPattern(RecurrenceWeekPattern::ALTERNATING);
        $this->em->flush();
        // Une semaine sur deux depuis le 6 janvier : 20 janvier, 3 et 17 février, 3 mars…
        $preview = $this->preview('2027-02-10');
        self::assertSame(['2027-02-17', '2027-03-03', '2027-03-17', '2027-03-31'], $preview['offeredDates']);
        $free = $this->convert($preview, ['effectiveDate' => '2027-02-10']);
        self::assertSame(array_keys($this->occurrences($free['id'])), $preview['offeredDates']);
    }

    public function test_refusals_and_rights(): void
    {
        $uri = '/api/planning/surgeon-posts/' . $this->post->getId() . '/convert-to-free-post/preview?effectiveDate=';
        $this->api('GET', $uri . '2027-01-04', null, 422);
        $this->api('GET', $uri . '2027-13-45', null, 400);
        $this->reload();
        $this->post->setEndDate(new \DateTimeImmutable('2027-02-01'));
        $this->em->flush();
        $this->api('GET', $uri . self::FROM, null, 422);
        $this->reload();
        $this->post->setEndDate(null)->setType(MissionType::CONSULTATION);
        $this->em->flush();
        $this->api('GET', $uri . self::FROM, null, 422);
        $this->reload();
        $this->post->setType(MissionType::BLOCK)->setActive(false);
        $this->em->flush();
        $this->api('GET', $uri . self::FROM, null, 422);

        foreach (['ROLE_SURGEON', 'ROLE_INSTRUMENTIST'] as $role) {
            [, $token] = $this->user($role);
            $this->api('GET', $uri . self::FROM, null, 403, $token);
            $this->api('POST', '/api/planning/surgeon-posts/' . $this->post->getId() . '/convert-to-free-post', ['effectiveDate' => self::FROM, 'fingerprint' => 'x'], 403, $token);
        }
        self::assertSame(0, $this->freePosts());
    }

    /** Chaque requête détache les entités : on les relit avant d'écrire. */
    private function reload(): void
    {
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->site = $this->em->find(Hospital::class, $this->site->getId());
        $this->manager = $this->em->find(User::class, $this->manager->getId());
        $this->surgeon = $this->em->find(User::class, $this->surgeon->getId());
        if (isset($this->post)) {
            $this->post = $this->em->find(SurgeonSchedulePost::class, $this->post->getId());
        }
    }

    // ── Outils ───────────────────────────────────────────────────────────────

    private function preview(string $from = self::FROM): array
    {
        return $this->api('GET', '/api/planning/surgeon-posts/' . $this->post->getId() . '/convert-to-free-post/preview?effectiveDate=' . $from);
    }

    private function convert(array $preview, array $extra = [], int $expected = 201): array
    {
        return $this->api('POST', '/api/planning/surgeon-posts/' . $this->post->getId() . '/convert-to-free-post',
            $extra + ['effectiveDate' => self::FROM, 'fingerprint' => $preview['fingerprint']], $expected);
    }

    private function freePosts(): int
    {
        return (int) $this->db->fetchOne('SELECT COUNT(*) FROM free_schedule_post WHERE site_id = ?', [$this->site->getId()]);
    }

    private function missions(): array
    {
        return $this->db->fetchAllAssociative('SELECT id, status, start_at, end_at, surgeon_id, instrumentist_id, schedule_post_id, planning_version_id FROM mission WHERE site_id = ? ORDER BY id', [$this->site->getId()]);
    }

    /** @return array<string, array<string, mixed>> */
    private function occurrences(int $freePostId, string $query = ''): array
    {
        return array_column($this->api('GET', '/api/planning/free-posts/' . $freePostId . '/occurrences' . $query)['items'], null, 'occurrenceDate');
    }

    private function occurrencesAt(int $freePostId, string $date): array
    {
        return $this->occurrences($freePostId, '?from=' . $date . '&to=' . $date)[$date];
    }

    private function post(): SurgeonSchedulePost
    {
        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setInterval(1)->setWeekdays([3])
            ->setAnchorDate(new \DateTimeImmutable('2027-01-06'))->setMonthWeeks([])->setWeekPattern(RecurrenceWeekPattern::EVERY_WEEK);
        $post = (new SurgeonSchedulePost())->setSurgeon($this->surgeon)->setSite($this->site)->setType(MissionType::BLOCK)->setPeriod(ShiftPeriod::JOURNEE)
            ->setRecurrence($rule)->setStartDate(new \DateTimeImmutable('2027-01-06'))->setCreatedBy($this->manager);
        $this->em->persist($post);

        return $post;
    }

    private function mission(string $date, MissionStatus $status, bool $linked = true): int
    {
        $this->reload();
        $zone = new \DateTimeZone('Europe/Brussels');
        $mission = (new Mission())->setSite($this->site)->setSurgeon($this->surgeon)->setType(MissionType::BLOCK)->setStatus($status)
            ->setSchedulePrecision(\App\Enum\SchedulePrecision::EXACT)->setCreatedBy($this->manager)
            ->setStartAt(new \DateTimeImmutable($date . ' 08:00', $zone))->setEndAt(new \DateTimeImmutable($date . ' 18:00', $zone));
        if ($linked) {
            $mission->linkToScheduleOccurrence($this->post, new \DateTimeImmutable($date));
        }
        $this->em->persist($mission);
        $this->em->flush();

        return (int) $mission->getId();
    }

    private function exception(string $date, OccurrenceExceptionType $type): void
    {
        $this->reload();
        $exception = (new PlanningOccurrenceException())->setPost($this->post)->setOccurrenceDate(new \DateTimeImmutable($date))->setType($type)->setCreatedBy($this->manager);
        if ($type === OccurrenceExceptionType::TIME_OVERRIDE) {
            $exception->setOverrideStartTime(new \DateTimeImmutable('09:00'))->setOverrideEndTime(new \DateTimeImmutable('12:00'));
        }
        $this->em->persist($exception);
        $this->em->flush();
    }

    private function releasedRoom(string $date): void
    {
        $this->reload();
        $slot = (new ReleasedOperatingRoomSlot())->setSite($this->site)->setPostId((int) $this->post->getId())->setSchedulePost($this->post)
            ->setOccurrenceDate(new \DateTimeImmutable($date))->setPeriod(ShiftPeriod::JOURNEE)->setSurgeon($this->surgeon)->setStatus(\App\Enum\ReleasedRoomSlotStatus::AVAILABLE);
        $this->em->persist($slot);
        $this->em->flush();
    }

    private function api(string $method, string $uri, ?array $body = null, int $expected = 200, ?string $token = null): array
    {
        $this->client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token)],
            content: $body !== null ? json_encode($body) : null);
        $response = $this->client->getResponse();
        self::assertSame($expected, $response->getStatusCode(), $method . ' ' . $uri . ' → ' . substr((string) $response->getContent(), 0, 600));

        return json_decode((string) $response->getContent(), true) ?? [];
    }

    /** @return array{0: User, 1: string} */
    private function user(string $role): array
    {
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())->setEmail('conversion-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)->setFirstname('Test')->setLastname(substr($role, 5));
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em->persist($user);
        $this->em->flush();
        $this->userIds[] = (int) $user->getId();
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        return [$user, json_decode((string) $this->client->getResponse()->getContent(), true)['token'] ?? ''];
    }
}
