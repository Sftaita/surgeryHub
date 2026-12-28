<?php

namespace App\Tests\Functional;

use App\Entity\AuditEvent;
use App\Entity\Hospital;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\ReleasedRoomSlotSource;
use App\Enum\ReleasedRoomSlotStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-194 — release de repli (D-187). Les données écrites par la release D-194 (postes libres,
 * dates FREE_POST à post_id NULL, statut WITHDRAWN, réservation, nouveaux types d'audit) doivent :
 * - se lire sans erreur (hydratation Doctrine, contrôle deploy/rollback/enum-compat.php) ;
 * - n'être jamais servies : ni listées, ni comptées, ni consultables, ni réservables, ni libérables ;
 * - rester intactes (aucune écriture de la release de repli sur ces lignes).
 * Les salles libérées par absence restent servies normalement (non-régression D-124 ailleurs).
 */
final class D194FallbackCompatibilityTest extends WebTestCase
{
    private const PASSWORD = 'password123';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private array $userIds = [];
    private array $siteIds = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $conn = $this->em->getConnection();
        foreach ($this->siteIds as $siteId) {
            $conn->executeStatement('DELETE r FROM room_reservation_cancellation_request r JOIN released_operating_room_slot s ON s.id = r.slot_id WHERE s.site_id = ?', [$siteId]);
            $conn->executeStatement('DELETE FROM released_operating_room_slot WHERE site_id = ?', [$siteId]);
            $conn->executeStatement('DELETE FROM free_schedule_post WHERE site_id = ?', [$siteId]);
        }
        foreach ($this->userIds as $uid) {
            foreach ($conn->fetchFirstColumn('SELECT id FROM mission WHERE surgeon_id = ? OR created_by_id = ?', [$uid, $uid]) as $mid) {
                foreach (['notification_event', 'outbound_notification', 'audit_event', 'planning_alert', 'notification_dispatch'] as $table) {
                    try { $conn->executeStatement("DELETE FROM {$table} WHERE mission_id = ?", [$mid]); } catch (\Throwable) {}
                }
                $conn->executeStatement('DELETE FROM mission WHERE id = ?', [$mid]);
            }
            try { $conn->executeStatement('DELETE FROM notification_event WHERE user_id = ?', [$uid]); } catch (\Throwable) {}
            $conn->executeStatement('DELETE FROM audit_event WHERE actor_id = ?', [$uid]);
            $conn->executeStatement('DELETE FROM site_membership WHERE user_id = ?', [$uid]);
            $conn->executeStatement('DELETE FROM user WHERE id = ?', [$uid]);
        }
        foreach ($this->siteIds as $siteId) {
            $conn->executeStatement('DELETE FROM hospital WHERE id = ?', [$siteId]);
        }
        parent::tearDown();
    }

    public function test_free_post_data_written_by_d194_is_readable_hidden_and_untouched(): void
    {
        $site = $this->site();
        $manager = $this->user('ROLE_MANAGER');
        $surgeon = $this->user('ROLE_SURGEON');
        $colleague = $this->user('ROLE_SURGEON');
        $this->affiliate($surgeon, $site);
        $this->affiliate($colleague, $site);
        $day = (new \DateTimeImmutable('today'))->modify('+5 days')->format('Y-m-d');

        // Rows exactly as the D-194 release writes them (raw SQL: this release has no writer).
        $conn = $this->em->getConnection();
        $conn->insert('free_schedule_post', [
            'site_id' => $site->getId(), 'created_by_id' => $manager->getId(), 'title' => 'Poste libre repli', 'type' => 'BLOCK',
            'period' => 'MATIN', 'start_time' => '08:00:00', 'end_time' => '13:00:00', 'start_date' => $day, 'end_date' => null,
            'status' => 'ACTIVE', 'created_at' => '2026-12-24 08:00:00', 'updated_at' => '2026-12-24 08:00:00',
            'recurrence_frequency' => 'WEEKLY', 'recurrence_interval' => 1, 'recurrence_weekdays' => '[1]',
            'recurrence_anchor_date' => $day, 'recurrence_month_weeks' => '[]', 'recurrence_week_pattern' => null,
        ]);
        $postId = (int) $conn->lastInsertId();
        $slotIds = [];
        foreach ([[$day, 'AVAILABLE', null, null], [(new \DateTimeImmutable($day))->modify('+7 days')->format('Y-m-d'), 'WITHDRAWN', null, 'MANAGER_EXCEPTION'],
                  [(new \DateTimeImmutable($day))->modify('+14 days')->format('Y-m-d'), 'CLAIMED', $surgeon->getId(), null]] as [$date, $status, $claimedBy, $withdrawReason]) {
            $conn->insert('released_operating_room_slot', [
                'site_id' => $site->getId(), 'post_id' => null, 'schedule_post_id' => null, 'occurrence_date' => $date, 'period' => 'MATIN',
                'start_time' => '08:00:00', 'end_time' => '13:00:00', 'surgeon_id' => null, 'source_absence_id' => null, 'status' => $status,
                'created_at' => '2026-12-24 08:00:00', 'claimed_by_id' => $claimedBy, 'claimed_at' => $claimedBy !== null ? '2026-12-24 09:00:00' : null,
                'source' => 'FREE_POST', 'free_post_id' => $postId, 'withdrawn_at' => $withdrawReason !== null ? '2026-12-24 10:00:00' : null,
                'withdrawn_reason' => $withdrawReason,
            ]);
            $slotIds[] = (int) $conn->lastInsertId();
        }
        $conn->insert('room_reservation_cancellation_request', [
            'slot_id' => $slotIds[2], 'mission_id' => null, 'requested_by_id' => $surgeon->getId(), 'reason' => 'Congrès', 'status' => 'PENDING',
            'pending_slot_id' => $slotIds[2], 'created_at' => '2026-12-24 11:00:00',
        ]);
        foreach (['ROOM_SLOT_WITHDRAWN', 'ROOM_SLOT_CANCELLATION_REQUESTED', 'ROOM_SLOT_RESERVATION_CANCELLED'] as $type) {
            $conn->insert('audit_event', ['actor_id' => $manager->getId(), 'mission_id' => null, 'event_type' => $type,
                'payload' => json_encode(['roomSlotId' => $slotIds[1]]), 'created_at' => '2026-12-24 12:00:00', 'updated_at' => '2026-12-24 12:00:00']);
        }
        $before = $conn->fetchAllAssociative('SELECT * FROM released_operating_room_slot WHERE free_post_id = ? ORDER BY id', [$postId]);

        // 1. Readable: Doctrine hydrates every row, and the D-187 data check finds nothing unknown.
        $this->em->clear();
        foreach ($slotIds as $id) {
            $slot = $this->em->find(ReleasedOperatingRoomSlot::class, $id);
            self::assertNull($slot->getPostId());
            self::assertSame(ReleasedRoomSlotSource::FREE_POST, $slot->getSource());
        }
        self::assertSame(ReleasedRoomSlotStatus::WITHDRAWN, $this->em->find(ReleasedOperatingRoomSlot::class, $slotIds[1])->getStatus());
        self::assertCount(3, $this->em->getRepository(AuditEvent::class)->findBy(['actor' => $manager->getId()]));
        require_once dirname(__DIR__, 3) . '/deploy/rollback/enum-compat.php';
        $problems = surgicalhub_enum_incompatibilities($this->em);
        self::assertSame([], $problems, 'the fallback must read every enum value the D-194 release writes');

        // 2. Hidden from the surgeons and the managers, in lists, counts and by id.
        $surgeonToken = $this->login($surgeon);
        $colleagueToken = $this->login($colleague);
        $managerToken = $this->login($manager);
        foreach ([$surgeonToken, $colleagueToken] as $token) {
            $list = $this->get('/api/me/available-rooms', $token);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame([], array_values(array_intersect($slotIds, array_column($list['items'], 'id'))));
            $count = $this->get('/api/me/available-rooms/count', $token);
            self::assertSame(200, $this->client->getResponse()->getStatusCode());
            self::assertSame(0, $count['count'] ?? $count['total'] ?? 0);
            foreach ($slotIds as $id) {
                $this->get('/api/me/available-rooms/' . $id, $token);
                self::assertSame(404, $this->client->getResponse()->getStatusCode());
            }
        }
        $list = $this->get('/api/planning/available-rooms?includePast=1', $managerToken);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertSame([], array_values(array_intersect($slotIds, array_column($list['items'], 'id'))));
        $this->get('/api/manager/audit-events', $managerToken);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // 3. Never reservable nor releasable, by anyone.
        $this->post('/api/available-rooms/' . $slotIds[0] . '/take-over', $colleagueToken);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->post('/api/available-rooms/' . $slotIds[2] . '/release', $surgeonToken);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->post('/api/available-rooms/' . $slotIds[2] . '/release', $managerToken);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        // 4. Untouched.
        self::assertSame($before, $conn->fetchAllAssociative('SELECT * FROM released_operating_room_slot WHERE free_post_id = ? ORDER BY id', [$postId]));
        self::assertSame('PENDING', $conn->fetchOne('SELECT status FROM room_reservation_cancellation_request WHERE slot_id = ?', [$slotIds[2]]));
    }

    /**
     * BL-138 — the release that fixes the removal of a surgeon's affiliation writes
     * SURGEON_UNAFFILIATED alerts and queues PlanningAlertRaisedMessage for them. After a rollback,
     * those rows are read and listed (never deleted, never changed) and a message still waiting in
     * Messenger is handled like any planning alert.
     */
    public function test_surgeon_unaffiliated_alerts_and_their_queued_messages_are_handled(): void
    {
        $manager = $this->user('ROLE_MANAGER');
        $surgeon = $this->user('ROLE_SURGEON');
        $site = $this->site();
        $tz = new \DateTimeZone('Europe/Brussels');
        $day = (new \DateTimeImmutable('today', $tz))->modify('+5 days')->format('Y-m-d');
        $mission = (new \App\Entity\Mission())->setStatus(\App\Enum\MissionStatus::OPEN)->setType(\App\Enum\MissionType::BLOCK)
            ->setSurgeon($this->em->find(User::class, $surgeon->getId()))->setSite($this->em->find(Hospital::class, $site->getId()))
            ->setStartAt(new \DateTimeImmutable("{$day} 08:00:00", $tz))->setEndAt(new \DateTimeImmutable("{$day} 13:00:00", $tz))
            ->setCreatedBy($this->em->find(User::class, $manager->getId()));
        $this->em->persist($mission);
        $this->em->flush();
        $conn = $this->em->getConnection();
        // Written as the BL-138 release writes it (raw row: nothing of this release's code involved).
        $conn->executeStatement("INSERT INTO planning_alert (mission_id, type, status, detected_at, snapshot_json) VALUES (?, 'SURGEON_UNAFFILIATED', 'OPEN', NOW(), ?)", [
            $mission->getId(), json_encode(['missionId' => $mission->getId(), 'surgeonId' => $surgeon->getId(), 'siteId' => $site->getId()]),
        ]);
        $alertId = (int) $conn->lastInsertId();
        $before = $conn->fetchAssociative('SELECT * FROM planning_alert WHERE id = ?', [$alertId]);
        $this->em->clear();

        $token = $this->login($manager);
        $list = $this->get('/api/planning/alerts?limit=100', $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $row = array_values(array_filter($list['items'] ?? [], static fn (array $a) => $a['id'] === $alertId))[0] ?? null;
        self::assertNotNull($row, 'listed');
        self::assertSame('SURGEON_UNAFFILIATED', $row['type']);
        self::assertSame('REVIEW', $row['actions']['recommendedAction']);
        self::assertFalse($row['actions']['canReassign']);
        $this->get('/api/planning/alerts/' . $alertId, $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        // A message queued by the BL-138 release, consumed by this release's worker.
        $handler = static::getContainer()->get(\App\MessageHandler\PlanningAlertRaisedMessageHandler::class);
        $handler(new \App\Message\PlanningAlertRaisedMessage(
            alertId: $alertId, alertType: 'SURGEON_UNAFFILIATED', missionId: (int) $mission->getId(), siteId: $site->getId(), siteName: $site->getName(),
            missionDate: $day, absenceId: null, surgeonId: $surgeon->getId(), instrumentistId: null,
            recipientUserIds: [$manager->getId()], detectedAt: (new \DateTimeImmutable())->format(\DateTimeInterface::ATOM),
        ));
        self::assertGreaterThan(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM notification_event WHERE user_id = ? AND event_type = 'PLANNING_ALERT'", [$manager->getId()]));
        $this->get('/api/notifications', $token);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        self::assertSame($before, $conn->fetchAssociative('SELECT * FROM planning_alert WHERE id = ?', [$alertId]), 'untouched');
        self::assertSame('OPEN', $conn->fetchOne('SELECT status FROM mission WHERE id = ?', [$mission->getId()]));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function get(string $url, string $token): array
    {
        $this->client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function post(string $url, string $token): void
    {
        $this->client->request('POST', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], content: '{}');
    }

    private function login(User $user): string
    {
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'] ?? '';
    }

    private function user(string $role): User
    {
        $u = new User();
        $u->setEmail('d194fb-' . bin2hex(random_bytes(4)) . '@surgicalhub.test');
        $u->setRoles([$role]);
        $u->setActive(true);
        $u->setFirstname('Repli');
        $u->setLastname('Test');
        $u->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->userIds[] = $u->getId();

        return $u;
    }

    private function site(): Hospital
    {
        $h = new Hospital();
        $h->setName('D194 repli ' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->siteIds[] = $h->getId();

        return $h;
    }

    private function affiliate(User $user, Hospital $site): void
    {
        $sm = new SiteMembership();
        $sm->setUser($this->em->find(User::class, $user->getId()));
        $sm->setSite($this->em->find(Hospital::class, $site->getId()));
        $sm->setSiteRole('SURGEON');
        $this->em->persist($sm);
        $this->em->flush();
    }
}
