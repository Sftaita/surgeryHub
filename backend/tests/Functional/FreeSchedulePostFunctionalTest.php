<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\ShiftPeriodConfig;
use App\Entity\User;
use App\Enum\ShiftPeriod;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-194 (Batch 02) — postes libres récurrents, de bout en bout par l'API réelle et une vraie base :
 * création sans chirurgien, occurrences dans « Salles disponibles » (source FREE_POST) et jamais une
 * mission, alternance continue depuis une date de référence (D-197, à travers l'année ISO de 53
 * semaines 2026), matérialisation idempotente, modifications jamais destructives (une date réservée
 * n'est jamais retirée ni re-horodatée), exceptions ponctuelles, transitions dédiées, RBAC, et
 * invisibilité côté chirurgien tant que la réservation (Batch 03) n'est pas livrée.
 */
final class FreeSchedulePostFunctionalTest extends WebTestCase
{
    private const PASSWORD = 'FreePostTest123!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $db;
    private Hospital $site;
    private User $manager;
    private string $managerToken;
    /** @var list<int> */
    private array $userIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();

        $this->site = (new Hospital())->setName('CHIREC Delta ' . bin2hex(random_bytes(3)));
        $this->em->persist($this->site);
        foreach ([[ShiftPeriod::JOURNEE, '08:00', '18:00'], [ShiftPeriod::MATIN, '08:00', '13:00']] as [$period, $start, $end]) {
            $this->em->persist((new ShiftPeriodConfig())->setSite($this->site)->setPeriod($period)
                ->setStartTime(new \DateTimeImmutable($start))->setEndTime(new \DateTimeImmutable($end)));
        }
        $this->em->flush();

        [$this->manager, $this->managerToken] = $this->user('ROLE_MANAGER');
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        $siteId = $this->site->getId();
        $this->db->executeStatement('DELETE FROM audit_event WHERE actor_id IN (?)', [$this->userIds], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
        $this->db->executeStatement('DELETE FROM released_operating_room_slot WHERE site_id = ?', [$siteId]);
        $this->db->executeStatement('DELETE FROM free_schedule_post WHERE site_id = ?', [$siteId]);
        $this->db->executeStatement('DELETE FROM shift_period_config WHERE site_id = ?', [$siteId]);
        $this->db->executeStatement('DELETE FROM site_membership WHERE site_id = ?', [$siteId]);
        $this->db->executeStatement('DELETE FROM user WHERE id IN (?)', [$this->userIds], [\Doctrine\DBAL\ArrayParameterType::INTEGER]);
        $this->db->executeStatement('DELETE FROM hospital WHERE id = ?', [$siteId]);
        parent::tearDown();
    }

    // ── Création, récurrence, aucune mission ─────────────────────────────────

    public function test_manager_creates_a_free_post_without_surgeon_whose_dates_become_available_rooms_and_never_missions(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels')); // a Monday

        $missionsBefore = (int) $this->db->fetchOne('SELECT COUNT(*) FROM mission');
        $post = $this->createPost(['title' => 'Mercredi – Delta']);

        self::assertSame('Mercredi – Delta', $post['title']);
        self::assertSame('ACTIVE', $post['status']);
        self::assertSame('08:00', $post['startTime']);
        self::assertSame('18:00', $post['endTime']);
        self::assertArrayNotHasKey('surgeon', $post, 'a free post has no surgeon, not even a placeholder');

        // D-197 — one week out of two from the reference date 2026-12-23, continuous across the
        // 53-week ISO year 2026 (W52 → W1 of 2027 is two weeks, never re-aligned on parity).
        // Horizon: 13 weeks from 2026-12-21 → 2027-03-21.
        self::assertSame(
            ['2026-12-23', '2027-01-06', '2027-01-20', '2027-02-03', '2027-02-17', '2027-03-03', '2027-03-17'],
            $this->dates($post['id']),
        );
        $rows = $this->db->fetchAllAssociative('SELECT * FROM released_operating_room_slot WHERE free_post_id = ?', [$post['id']]);
        foreach ($rows as $row) {
            self::assertSame('FREE_POST', $row['source']);
            self::assertSame('AVAILABLE', $row['status']);
            self::assertNull($row['post_id']);
            self::assertNull($row['surgeon_id']);
            self::assertNull($row['source_absence_id']);
            self::assertSame(['08:00:00', '18:00:00'], [$row['start_time'], $row['end_time']]);
        }
        self::assertSame(7, $post['counters']['available']);
        self::assertSame($missionsBefore, (int) $this->db->fetchOne('SELECT COUNT(*) FROM mission'), 'no mission before a reservation');

        // Listed with its origin in the managers' « Salles disponibles ».
        $list = $this->api('GET', '/api/planning/available-rooms?includePast=1&limit=100&siteId=' . $this->site->getId());
        self::assertCount(7, $list['items']);
        self::assertSame('FREE_POST', $list['items'][0]['source']);
        self::assertSame(['id' => $post['id'], 'title' => 'Mercredi – Delta'], $list['items'][0]['freePost']);
        self::assertNull($list['items'][0]['surgeon']);
    }

    public function test_hours_default_to_the_site_period_and_the_preview_suggests_a_title(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));

        $preview = $this->api('POST', '/api/planning/free-posts/preview', [
            'siteId' => $this->site->getId(), 'period' => 'MATIN', 'startDate' => '2026-12-21',
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [4], 'anchorDate' => '2026-12-21', 'weekPattern' => 'EVERY_WEEK'],
        ]);
        self::assertSame('Jeudi matin – ' . $this->site->getName(), $preview['suggestedTitle']);
        self::assertSame(['startTime' => '08:00', 'endTime' => '13:00'], $preview['defaultHours']);
        self::assertSame(['2026-12-24', '2026-12-31', '2027-01-07', '2027-01-14', '2027-01-21', '2027-01-28'], $preview['occurrences']);
        self::assertSame(13, $preview['occurrencesInHorizon']);
        self::assertSame('2027-03-21', $preview['horizonEnd']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM free_schedule_post WHERE site_id = ?', [$this->site->getId()]), 'the preview writes nothing');

        $post = $this->createPost(['period' => 'MATIN', 'startTime' => null, 'endTime' => null,
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [4], 'anchorDate' => '2026-12-21', 'weekPattern' => 'EVERY_WEEK']]);
        self::assertSame(['08:00', '13:00'], [$post['startTime'], $post['endTime']]);
        self::assertSame(13, $post['counters']['available']);
    }

    public function test_materialization_is_idempotent_and_extends_the_rolling_horizon(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));
        $post = $this->createPost();
        self::assertCount(7, $this->dates($post['id']));

        $this->runMaterialize();
        $this->runMaterialize();
        self::assertCount(7, $this->dates($post['id']), 'running again never duplicates');

        // Two weeks later: the horizon moves, one new date enters it; past ones stay untouched.
        Clock::set(new MockClock('2027-01-04 06:00:00', 'Europe/Brussels'));
        $this->runMaterialize();
        $dates = $this->dates($post['id']);
        self::assertSame('2027-03-31', end($dates));
        self::assertCount(8, $dates);
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM (SELECT occurrence_date FROM released_operating_room_slot WHERE free_post_id = ? GROUP BY occurrence_date HAVING COUNT(*) > 1) d', [$post['id']]));
    }

    public function test_a_date_published_past_todays_horizon_stays_available_while_the_rule_produces_it(): void
    {
        // Recette D-194 (A-05) — a run with the clock three weeks ahead (skewed host) published dates past
        // today's horizon; the next normal run must not withdraw them for that reason alone.
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));
        $post = $this->createPost(['recurrence' => $this->weekly([3])]);
        Clock::set(new MockClock('2027-01-11 06:00:00', 'Europe/Brussels'));
        $this->runMaterialize();
        $ahead = $this->dates($post['id']);
        self::assertSame('2027-04-07', end($ahead));

        Clock::set(new MockClock('2026-12-21 12:00:00', 'Europe/Brussels'));
        $this->runMaterialize();
        self::assertSame($ahead, $this->dates($post['id']), 'nothing created twice, nothing deleted');
        self::assertSame(0, (int) $this->db->fetchOne("SELECT COUNT(*) FROM released_operating_room_slot WHERE free_post_id = ? AND status <> 'AVAILABLE'", [$post['id']]));

        // The rule still decides beyond the horizon: an end date before them withdraws them (never deleted).
        $updated = $this->api('PATCH', '/api/planning/free-posts/' . $post['id'], ['endDate' => '2027-03-17']);
        self::assertSame(3, $updated['impact']['withdrawn']);
        self::assertSame(['WITHDRAWN', 'POST_CHANGED'], $this->statusAndReason($this->slotId($post['id'], '2027-04-07')));
        self::assertSame(['AVAILABLE', null], $this->statusAndReason($this->slotId($post['id'], '2027-03-17')));
        self::assertSame($ahead, $this->dates($post['id']));
    }

    // ── Modifications jamais destructives ────────────────────────────────────

    public function test_changing_the_recurrence_withdraws_unreserved_dates_keeps_reserved_ones_and_can_be_undone(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));
        $post = $this->createPost(['recurrence' => $this->weekly([3])]);
        [$surgeon] = $this->user('ROLE_SURGEON');
        $reserved = $this->slotId($post['id'], '2027-01-13');
        $this->db->executeStatement("UPDATE released_operating_room_slot SET status = 'CLAIMED', claimed_by_id = ?, claimed_at = NOW() WHERE id = ?", [$surgeon->getId(), $reserved]);

        $preview = $this->api('POST', '/api/planning/free-posts/preview', [
            'postId' => $post['id'], 'startDate' => '2026-12-21', 'recurrence' => $this->weekly([4]),
        ]);
        self::assertSame(12, $preview['impact']['withdrawn']);
        self::assertCount(1, $preview['impact']['reservedKept']);
        self::assertSame('2027-01-13', $preview['impact']['reservedKept'][0]['date']);

        $updated = $this->api('PATCH', '/api/planning/free-posts/' . $post['id'], ['recurrence' => $this->weekly([4])]);
        self::assertSame(12, $updated['impact']['withdrawn']);
        self::assertSame(13, $updated['impact']['created']);
        self::assertSame('CLAIMED', $this->slotStatus($reserved), 'a reservation is never withdrawn silently (D-15)');
        self::assertSame(['WITHDRAWN', 'POST_CHANGED'], $this->statusAndReason($this->slotId($post['id'], '2027-01-06')));

        // Back to Wednesday: the dates it had withdrawn come back, Thursday's go.
        $back = $this->api('PATCH', '/api/planning/free-posts/' . $post['id'], ['recurrence' => $this->weekly([3])]);
        self::assertSame(12, $back['impact']['restored']);
        self::assertSame(13, $back['impact']['withdrawn']);
        self::assertSame(['AVAILABLE', null], $this->statusAndReason($this->slotId($post['id'], '2027-01-06')));
        self::assertSame('CLAIMED', $this->slotStatus($reserved));
    }

    public function test_new_hours_move_unreserved_dates_but_never_a_one_off_schedule_nor_a_reservation(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));
        $post = $this->createPost(['recurrence' => $this->weekly([3])]);
        $oneOff = $this->slotId($post['id'], '2026-12-30');
        $reserved = $this->slotId($post['id'], '2027-01-06');
        $this->api('PATCH', '/api/planning/free-post-occurrences/' . $oneOff . '/schedule', ['startTime' => '09:00', 'endTime' => '13:00']);
        [$surgeon] = $this->user('ROLE_SURGEON');
        $this->db->executeStatement("UPDATE released_operating_room_slot SET status = 'CLAIMED', claimed_by_id = ? WHERE id = ?", [$surgeon->getId(), $reserved]);

        $updated = $this->api('PATCH', '/api/planning/free-posts/' . $post['id'], ['startTime' => '07:30', 'endTime' => '17:00']);
        self::assertSame(11, $updated['impact']['retimed']);
        self::assertSame(['07:30:00', '17:00:00'], $this->hours($this->slotId($post['id'], '2027-01-13')));
        self::assertSame(['09:00:00', '13:00:00'], $this->hours($oneOff));
        self::assertSame(['08:00:00', '18:00:00'], $this->hours($reserved));

        $this->api('PATCH', '/api/planning/free-post-occurrences/' . $reserved . '/schedule', ['startTime' => '09:00', 'endTime' => '13:00'], 409);
    }

    public function test_deactivation_and_reactivation_are_dedicated_transitions_that_keep_reservations_and_manager_exceptions(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));
        $post = $this->createPost(['recurrence' => $this->weekly([3])]);
        $exception = $this->slotId($post['id'], '2026-12-30');
        $reserved = $this->slotId($post['id'], '2027-01-06');
        $this->api('POST', '/api/planning/free-post-occurrences/' . $exception . '/withdraw');
        [$surgeon] = $this->user('ROLE_SURGEON');
        $this->db->executeStatement("UPDATE released_operating_room_slot SET status = 'CLAIMED', claimed_by_id = ? WHERE id = ?", [$surgeon->getId(), $reserved]);

        $this->api('PATCH', '/api/planning/free-posts/' . $post['id'], ['status' => 'INACTIVE'], 400);

        $off = $this->api('POST', '/api/planning/free-posts/' . $post['id'] . '/deactivate');
        self::assertSame('INACTIVE', $off['status']);
        self::assertSame(11, $off['impact']['withdrawn']);
        self::assertSame('CLAIMED', $this->slotStatus($reserved));
        self::assertSame(['WITHDRAWN', 'POST_DEACTIVATED'], $this->statusAndReason($this->slotId($post['id'], '2027-01-13')));
        self::assertSame(['deactivate' => false, 'reactivate' => true], array_intersect_key($off['allowedActions'], ['deactivate' => 1, 'reactivate' => 1]));
        $this->api('POST', '/api/planning/free-posts/' . $post['id'] . '/deactivate', null, 409);
        $this->api('POST', '/api/planning/free-post-occurrences/' . $exception . '/restore', null, 409);

        $on = $this->api('POST', '/api/planning/free-posts/' . $post['id'] . '/reactivate');
        self::assertSame('ACTIVE', $on['status']);
        self::assertSame(11, $on['impact']['restored']);
        self::assertSame(['WITHDRAWN', 'MANAGER_EXCEPTION'], $this->statusAndReason($exception), 'the manager\'s own exception stays');
        self::assertSame('CLAIMED', $this->slotStatus($reserved));
    }

    public function test_one_off_exceptions_are_journaled_and_never_apply_to_a_reserved_date(): void
    {
        Clock::set(new MockClock('2026-12-21 10:00:00', 'Europe/Brussels'));
        $post = $this->createPost(['recurrence' => $this->weekly([3])]);
        $slot = $this->slotId($post['id'], '2027-01-20');

        $withdrawn = $this->api('POST', '/api/planning/free-post-occurrences/' . $slot . '/withdraw');
        self::assertSame('WITHDRAWN', $withdrawn['status']);
        self::assertSame(['withdraw' => false, 'restore' => true, 'reschedule' => true], $withdrawn['allowedActions']);
        $this->api('POST', '/api/planning/free-post-occurrences/' . $slot . '/withdraw', null, 409);
        self::assertSame('AVAILABLE', $this->api('POST', '/api/planning/free-post-occurrences/' . $slot . '/restore')['status']);

        $types = $this->db->fetchFirstColumn('SELECT event_type FROM audit_event WHERE actor_id = ? ORDER BY id', [$this->manager->getId()]);
        self::assertSame(['ROOM_SLOT_WITHDRAWN', 'ROOM_SLOT_RESTORED'], $types);

        [$surgeon] = $this->user('ROLE_SURGEON');
        $this->db->executeStatement("UPDATE released_operating_room_slot SET status = 'CLAIMED', claimed_by_id = ? WHERE id = ?", [$surgeon->getId(), $slot]);
        $refused = $this->api('POST', '/api/planning/free-post-occurrences/' . $slot . '/withdraw', null, 409);
        self::assertSame('FREE_POST_OCCURRENCE_RESERVED', $refused['error']['code']);

        // A withdrawn free-post date is not an available room for the managers' default list.
        $this->api('POST', '/api/planning/free-post-occurrences/' . $this->slotId($post['id'], '2027-01-27') . '/withdraw');
        $list = $this->api('GET', '/api/planning/available-rooms?includePast=1&limit=100&siteId=' . $this->site->getId());
        self::assertNotContains('WITHDRAWN', array_column($list['items'], 'status'));
        self::assertCount(1, $this->api('GET', '/api/planning/available-rooms?includePast=1&status=WITHDRAWN&siteId=' . $this->site->getId())['items']);
    }

    public function test_absence_released_rooms_are_never_withdrawn_through_the_free_post_endpoints(): void
    {
        $this->db->insert('released_operating_room_slot', [
            'site_id' => $this->site->getId(), 'post_id' => 999999, 'occurrence_date' => (new \DateTimeImmutable('+10 days'))->format('Y-m-d'),
            'period' => 'JOURNEE', 'status' => 'AVAILABLE', 'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);
        $id = (int) $this->db->lastInsertId();
        self::assertSame('ABSENCE_RELEASE', $this->db->fetchOne('SELECT source FROM released_operating_room_slot WHERE id = ?', [$id]));

        $this->api('POST', '/api/planning/free-post-occurrences/' . $id . '/withdraw', null, 404);
        self::assertSame('AVAILABLE', $this->slotStatus($id));
    }

    // ── Validation, RBAC, visibilité chirurgien (Batch 02) ───────────────────

    public function test_validation_reuses_the_nominative_post_rules(): void
    {
        $this->createPost(['period' => 'APRES_MIDI'], 422); // not configured on the site
        $this->createPost(['title' => '   '], 400);
        $this->createPost(['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [3], 'anchorDate' => '2026-12-23', 'weekPattern' => 'ISO_ODD']], 400); // D-197
        $this->createPost(['recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [3], 'anchorDate' => '2026-12-24', 'weekPattern' => 'ALTERNATING']], 400); // reference date not a Wednesday
        $this->createPost(['startTime' => '18:00', 'endTime' => '08:00'], 400);
        $this->createPost(['endDate' => '2026-01-01'], 400);

        $post = $this->createPost();
        $other = (new Hospital())->setName('Cavell ' . bin2hex(random_bytes(3)));
        $this->em->persist($other);
        $this->em->flush();
        try {
            $this->api('PATCH', '/api/planning/free-posts/' . $post['id'], ['siteId' => $other->getId()], 400);
        } finally {
            $this->db->executeStatement('DELETE FROM hospital WHERE id = ?', [$other->getId()]);
        }
    }

    public function test_only_managers_manage_free_posts(): void
    {
        $post = $this->createPost();
        foreach (['ROLE_SURGEON', 'ROLE_INSTRUMENTIST'] as $role) {
            [, $token] = $this->user($role);
            $this->api('GET', '/api/planning/free-posts', null, 403, $token);
            $this->api('POST', '/api/planning/free-posts', ['title' => 'x'], 403, $token);
            $this->api('POST', '/api/planning/free-posts/' . $post['id'] . '/deactivate', null, 403, $token);
            $this->api('POST', '/api/planning/free-post-occurrences/' . $this->firstSlotId($post['id']) . '/withdraw', null, 403, $token);
        }
    }

    public function test_batch_02_free_post_dates_are_not_yet_visible_nor_reservable_by_surgeons(): void
    {
        $post = $this->createPost(['startDate' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [1, 2, 3, 4, 5], 'anchorDate' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'weekPattern' => 'EVERY_WEEK']]);
        [$surgeon, $token] = $this->user('ROLE_SURGEON');
        $this->db->insert('site_membership', ['site_id' => $this->site->getId(), 'user_id' => $surgeon->getId(), 'site_role' => 'SURGEON', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);

        self::assertSame([], $this->api('GET', '/api/me/available-rooms?limit=100', null, 200, $token)['items']);
        self::assertSame(0, $this->api('GET', '/api/me/available-rooms/count', null, 200, $token)['count']);
        $slot = $this->firstSlotId($post['id']);
        $this->api('GET', '/api/me/available-rooms/' . $slot, null, 404, $token);
        $this->api('POST', '/api/available-rooms/' . $slot . '/take-over', null, 403, $token);
        self::assertSame('AVAILABLE', $this->slotStatus($slot));
    }

    public function test_batch_02_no_path_can_reserve_a_free_post_date_not_even_the_takeover_service_itself(): void
    {
        $post = $this->createPost(['startDate' => (new \DateTimeImmutable('today'))->format('Y-m-d'),
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [1, 2, 3, 4, 5], 'anchorDate' => (new \DateTimeImmutable('today'))->format('Y-m-d'), 'weekPattern' => 'EVERY_WEEK']]);
        [$surgeon] = $this->user('ROLE_SURGEON');
        $slotId = $this->firstSlotId($post['id']);
        $missionsBefore = (int) $this->db->fetchOne('SELECT COUNT(*) FROM mission');

        // The kernel's current container and entity manager (the client may have rebooted it).
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $service = $container->get(\App\Service\ReleasedRoomSlotTakeoverService::class);
        $slot = $em->find(\App\Entity\ReleasedOperatingRoomSlot::class, $slotId);
        $em->getConnection()->beginTransaction();
        try {
            $service->takeOverInTransaction($slot, $em->find(User::class, $surgeon->getId()), $em->find(User::class, $this->manager->getId()));
            self::fail('A free post date must not be reservable before Batch 03.');
        } catch (\App\Exception\ReleasedRoomSlotConflictException $e) {
            self::assertSame('ROOM_SLOT_NOT_AVAILABLE', $e->getErrorCode());
        } finally {
            $em->getConnection()->rollBack();
        }
        self::assertSame('AVAILABLE', $this->slotStatus($slotId));
        self::assertSame($missionsBefore, (int) $this->db->fetchOne('SELECT COUNT(*) FROM mission'));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function createPost(array $overrides = [], int $expected = 201): array
    {
        $payload = array_merge([
            'title'      => 'Mercredi – Delta',
            'siteId'     => $this->site->getId(),
            'period'     => 'JOURNEE',
            'startTime'  => '08:00',
            'endTime'    => '18:00',
            'startDate'  => '2026-12-21',
            'endDate'    => null,
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 2, 'weekdays' => [3], 'anchorDate' => '2026-12-23', 'weekPattern' => 'ALTERNATING'],
        ], $overrides);

        return $this->api('POST', '/api/planning/free-posts', $payload, $expected);
    }

    private function weekly(array $days): array
    {
        return ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => $days, 'anchorDate' => '2026-12-21', 'weekPattern' => 'EVERY_WEEK'];
    }

    private function api(string $method, string $uri, ?array $body = null, int $expected = 200, ?string $token = null): array
    {
        $this->client->request($method, $uri, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->managerToken),
        ], content: $body !== null ? json_encode($body) : null);
        $response = $this->client->getResponse();
        self::assertSame($expected, $response->getStatusCode(), $method . ' ' . $uri . ' → ' . $response->getContent());

        return json_decode((string) $response->getContent(), true) ?? [];
    }

    /** @return array{0: User, 1: string} */
    private function user(string $role): array
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user = (new User())->setEmail('free-post-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)
            ->setFirstname('Test')->setLastname(substr($role, 5));
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $this->em->persist($user);
        $this->em->flush();
        $this->userIds[] = (int) $user->getId();

        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        return [$user, json_decode((string) $this->client->getResponse()->getContent(), true)['token'] ?? ''];
    }

    private function runMaterialize(): void
    {
        $tester = new \Symfony\Component\Console\Tester\CommandTester(
            (new \Symfony\Bundle\FrameworkBundle\Console\Application(static::$kernel))->find('app:free-posts:materialize'),
        );
        self::assertSame(0, $tester->execute([]));
    }

    /** @return list<string> */
    private function dates(int $postId): array
    {
        return $this->db->fetchFirstColumn('SELECT occurrence_date FROM released_operating_room_slot WHERE free_post_id = ? ORDER BY occurrence_date', [$postId]);
    }

    private function slotId(int $postId, string $date): int
    {
        $id = $this->db->fetchOne('SELECT id FROM released_operating_room_slot WHERE free_post_id = ? AND occurrence_date = ?', [$postId, $date]);
        self::assertNotFalse($id, 'no occurrence on ' . $date);

        return (int) $id;
    }

    private function firstSlotId(int $postId): int
    {
        return (int) $this->db->fetchOne('SELECT id FROM released_operating_room_slot WHERE free_post_id = ? ORDER BY occurrence_date LIMIT 1', [$postId]);
    }

    private function slotStatus(int $slotId): string
    {
        return (string) $this->db->fetchOne('SELECT status FROM released_operating_room_slot WHERE id = ?', [$slotId]);
    }

    /** @return array{0: string, 1: ?string} */
    private function statusAndReason(int $slotId): array
    {
        $row = $this->db->fetchAssociative('SELECT status, withdrawn_reason FROM released_operating_room_slot WHERE id = ?', [$slotId]);

        return [$row['status'], $row['withdrawn_reason']];
    }

    /** @return array{0: string, 1: string} */
    private function hours(int $slotId): array
    {
        $row = $this->db->fetchAssociative('SELECT start_time, end_time FROM released_operating_room_slot WHERE id = ?', [$slotId]);

        return [$row['start_time'], $row['end_time']];
    }
}
