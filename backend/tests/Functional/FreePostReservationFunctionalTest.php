<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\NotificationEvent;
use App\Entity\PlanningAlert;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SiteMembership;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\EmploymentType;
use App\Enum\MissionChangeType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\NotificationType;
use App\Enum\PlanningAlertType;
use App\Message\PlanningAlertRaisedMessage;
use App\Enum\PlanningVersionStatus;
use App\Enum\RecurrenceFrequency;
use App\Enum\ShiftPeriod;
use App\Message\MissionLifecycleChangedMessage;
use App\MessageHandler\MissionLifecycleChangedMessageHandler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-194 (Batch 03) — réservation ferme d'une date de poste libre, de bout en bout par l'API réelle
 * et une vraie base : visibilité limitée aux chirurgiens affiliés (D-10), aucune mission avant
 * réservation, UNE mission OPEN publiée au pool à la réservation (D-4, D-6b) rattachée à la version
 * ACTIVE quand elle existe, rejeu idempotent, conflits du chirurgien (autre site : mission, brouillon,
 * poste nominatif non généré ; même site : double salle admise), et D-2 : jamais d'annulation par le
 * chirurgien, demande motivée, refus, acceptation (salle remise à disposition ou retirée), annulation
 * directe par un manager, refus quand la mission a commencé. Les notifications sont vérifiées en
 * exécutant le VRAI handler sur les messages effectivement dispatchés (transport in-memory, aucun
 * envoi réel).
 */
final class FreePostReservationFunctionalTest extends WebTestCase
{
    /** D-194 (D-2) — the acknowledgement the reservation dialog sends after showing the firm-commitment warning. */
    private const ACK = ['firmCommitmentAcknowledged' => true];

    private const PASSWORD = 'FreePostResa03!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private InMemoryTransport $transport;
    /** @var list<int> */
    private array $userIds = [];
    /** @var list<int> */
    private array $siteIds = [];
    private Hospital $site;
    private User $manager;
    private string $managerToken;
    private \DateTimeImmutable $day;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->transport = static::getContainer()->get('messenger.transport.async');
        $this->transport->reset();

        $this->day = (new \DateTimeImmutable('today'))->modify('+3 days');
        $this->site = $this->makeSite('Cavell');
        [$this->manager, $this->managerToken] = $this->loggedUser('ROLE_MANAGER', 'Manon');
    }

    protected function tearDown(): void
    {
        $conn = $this->em->getConnection();
        $sql = static function (string $q, array $p = []) use ($conn): void {
            try { $conn->executeStatement($q, $p); } catch (\Throwable) { /* best effort */ }
        };
        foreach ($this->siteIds as $siteId) {
            $sql('DELETE r FROM room_reservation_cancellation_request r JOIN released_operating_room_slot s ON s.id = r.slot_id WHERE s.site_id = ?', [$siteId]);
            $sql('DELETE FROM released_operating_room_slot WHERE site_id = ?', [$siteId]);
            $sql('DELETE FROM free_schedule_post WHERE site_id = ?', [$siteId]);
        }
        $missionIds = [];
        foreach ($this->userIds as $uid) {
            foreach ($conn->fetchFirstColumn('SELECT id FROM mission WHERE surgeon_id = ? OR instrumentist_id = ? OR created_by_id = ?', [$uid, $uid, $uid]) as $mid) {
                $missionIds[(int) $mid] = true;
            }
        }
        foreach (array_keys($missionIds) as $mid) {
            foreach (['notification_event', 'outbound_notification', 'audit_event', 'mission_claim', 'planning_alert', 'mission_publication', 'notification_dispatch'] as $table) {
                $sql("DELETE FROM {$table} WHERE mission_id = ?", [$mid]);
            }
            $sql('DELETE FROM mission_assignment WHERE mission_id = ?', [$mid]);
            $sql('DELETE FROM mission WHERE id = ?', [$mid]);
        }
        foreach ($this->userIds as $uid) {
            $sql('DELETE FROM notification_event WHERE user_id = ?', [$uid]);
            $sql('DELETE FROM audit_event WHERE actor_id = ?', [$uid]);
            $sql('DELETE FROM planning_version WHERE generated_by_id = ?', [$uid]);
            $sql('DELETE FROM surgeon_schedule_post WHERE surgeon_id = ?', [$uid]);
            $sql('DELETE FROM site_membership WHERE user_id = ?', [$uid]);
            $sql('DELETE FROM refresh_tokens WHERE username IN (SELECT email FROM user WHERE id = ?)', [$uid]);
        }
        foreach ($this->userIds as $uid) {
            $sql('DELETE FROM user WHERE id = ?', [$uid]);
        }
        foreach ($this->siteIds as $siteId) {
            $sql('DELETE FROM shift_period_config WHERE site_id = ?', [$siteId]);
            $sql('DELETE FROM hospital WHERE id = ?', [$siteId]);
        }
        parent::tearDown();
    }

    // ── Visibilité, réservation, publication ────────────────────────────────

    public function test_affiliated_surgeon_reserves_a_date_which_creates_exactly_one_published_pool_mission(): void
    {
        $postId = $this->createPost();
        [$bruno, $brunoToken] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        [$claire, $claireToken] = $this->loggedUser('ROLE_SURGEON', 'Claire');
        [, $outsiderToken] = $this->loggedUser('ROLE_SURGEON', 'Olga'); // not affiliated to this site
        $this->affiliate($bruno, $this->site, 'SURGEON');
        $this->affiliate($claire, $this->site, 'SURGEON');
        $slotId = $this->slotId($postId, $this->day);

        self::assertSame(0, $this->missionCount(), 'no mission before a reservation');
        self::assertSame([], $this->transport->getSent(), 'nothing announced before a reservation (D-13 is Batch 05)');

        // D-10 — only the surgeons affiliated to the site see and reserve.
        $mine = $this->json($this->request('GET', '/api/me/available-rooms?limit=100', $brunoToken));
        self::assertCount(4, array_filter($mine['items'], fn (array $i) => $i['source'] === 'FREE_POST'));
        $row = $this->json($this->request('GET', '/api/me/available-rooms/' . $slotId, $brunoToken));
        self::assertSame('Bloc Cavell', $row['freePost']['title']);
        self::assertNull($row['surgeon']);
        self::assertTrue($row['allowedActions']['takeOver']);
        self::assertFalse($row['allowedActions']['requestCancellation']);
        self::assertSame([], $this->json($this->request('GET', '/api/me/available-rooms?limit=100', $outsiderToken))['items']);
        self::assertSame(404, $this->request('GET', '/api/me/available-rooms/' . $slotId, $outsiderToken)->getStatusCode());
        self::assertSame(403, $this->request('POST', '/api/available-rooms/' . $slotId . '/take-over', $outsiderToken, self::ACK)->getStatusCode());

        $instr = $this->makeUser('ROLE_INSTRUMENTIST', 'Ines', EmploymentType::EMPLOYEE);
        $this->affiliate($instr, $this->site, 'INSTRUMENTIST');

        // Recette D-194 (A-04) — never reserved without the acknowledgement of the firm commitment (D-2):
        // a frontend cached from before D-194 sends none, and is told to refresh. Nothing is created.
        foreach ([null, ['firmCommitmentAcknowledged' => false], ['firmCommitmentAcknowledged' => 'yes']] as $missingAck) {
            $refused = $this->request('POST', '/api/available-rooms/' . $slotId . '/take-over', $brunoToken, $missingAck);
            self::assertSame(409, $refused->getStatusCode(), (string) $refused->getContent());
            self::assertSame('FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED', $this->json($refused)['error']['code']);
        }
        self::assertCount(0, $this->missions());

        $res = $this->request('POST', '/api/available-rooms/' . $slotId . '/take-over', $brunoToken, self::ACK);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        // The pool is solicited through the existing pipeline (ROOM_TAKEN_OVER → pool), after commit.
        self::assertSame(1, $this->runLifecycleHandler(MissionChangeType::ROOM_TAKEN_OVER));
        self::assertNotEmpty($this->notificationsFor($instr, NotificationType::OPEN_MISSION_AVAILABLE));
        $body = $this->json($res);
        self::assertSame('CLAIMED', $body['status']);
        self::assertTrue($body['claimedByMe']);
        self::assertSame('OPEN', $body['takeoverMission']['status']);
        self::assertFalse($body['allowedActions']['release'], 'D-2 — no self-release of a firm reservation');
        self::assertTrue($body['allowedActions']['requestCancellation']);

        // Exactly one mission: OPEN, Bruno, the date's hours, no planning version (none deployed), the pool at once.
        $missions = $this->missions();
        self::assertCount(1, $missions);
        $m = $missions[0];
        self::assertSame('OPEN', $m['status']);
        self::assertSame($bruno->getId(), (int) $m['surgeon_id']);
        self::assertNull($m['instrumentist_id']);
        self::assertNull($m['planning_version_id']);
        self::assertSame('BLOCK', $m['type']);
        self::assertSame($this->day->format('Y-m-d') . ' 08:00', $this->localStart((int) $m['id']));
        self::assertSame('POOL', $this->em->getConnection()->fetchOne('SELECT scope FROM mission_publication WHERE mission_id = ?', [$m['id']]), 'D-6b — no 48-hour priority on a free post');
        self::assertSame((int) $m['id'], (int) $this->em->getConnection()->fetchOne('SELECT takeover_mission_id FROM released_operating_room_slot WHERE id = ?', [$slotId]));

        // The other dates of the recurrence are untouched.
        self::assertSame(['AVAILABLE', 'AVAILABLE', 'AVAILABLE'], array_values(array_map('strval', $this->em->getConnection()->fetchFirstColumn(
            'SELECT status FROM released_operating_room_slot WHERE free_post_id = ? AND id <> ? ORDER BY occurrence_date', [$postId, $slotId]))));

        // Replay (double click): the same reservation, nothing created or dispatched again.
        $again = $this->request('POST', '/api/available-rooms/' . $slotId . '/take-over', $brunoToken, self::ACK);
        self::assertSame(200, $again->getStatusCode(), (string) $again->getContent());
        self::assertCount(1, $this->missions());
        self::assertSame([], $this->transport->getSent(), 'the replay dispatched nothing');

        // A colleague arriving second: 409 with the name, no mission for her.
        $late = $this->request('POST', '/api/available-rooms/' . $slotId . '/take-over', $claireToken, self::ACK);
        self::assertSame(409, $late->getStatusCode());
        self::assertSame('ROOM_SLOT_ALREADY_TAKEN', $this->json($late)['error']['code']);
        self::assertStringStartsWith("Cette salle vient d'être réservée par ", $this->json($late)['error']['message'], 'Recette D-194 (A-02) — un poste libre est « réservé », jamais « repris ».');
        self::assertCount(1, $this->missions());

        // Claire reserves another date of the same post: her own mission, Bruno's untouched.
        $second = $this->slotId($postId, $this->day->modify('+7 days'));
        self::assertSame(200, $this->request('POST', '/api/available-rooms/' . $second . '/take-over', $claireToken, self::ACK)->getStatusCode());
        self::assertCount(2, $this->missions());

    }

    public function test_reservation_is_attached_to_the_active_version_covering_the_day(): void
    {
        $version = (new PlanningVersion())
            ->setSite($this->ref($this->site))
            ->setPeriodStart($this->day->modify('first day of this month'))
            ->setPeriodEnd($this->day->modify('last day of this month'))
            ->setStatus(PlanningVersionStatus::ACTIVE)
            ->setGeneratedBy($this->ref($this->manager))
            ->setDeployedAt(new \DateTimeImmutable());
        $this->em->persist($version);
        $this->em->flush();

        $postId = $this->createPost();
        [$bruno, $token] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $this->affiliate($bruno, $this->site, 'SURGEON');
        self::assertSame(200, $this->request('POST', '/api/available-rooms/' . $this->slotId($postId, $this->day) . '/take-over', $token, self::ACK)->getStatusCode());

        $m = $this->missions()[0];
        self::assertSame($version->getId(), (int) $m['planning_version_id'], 'D-4 — the ACTIVE version of the month');
        self::assertSame('OPEN', $m['status'], 'published at once, never a draft');
    }

    public function test_surgeon_conflicts_at_another_site_are_refused_but_a_second_room_on_the_same_site_is_allowed(): void
    {
        $delta = $this->makeSite('Delta');
        $postId = $this->createPost(['period' => 'MATIN', 'startTime' => '08:00', 'endTime' => '13:00']);
        $date = $this->day;

        // 1. a published mission at Delta that morning.
        [$bruno, $brunoToken] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $this->affiliate($bruno, $this->site, 'SURGEON');
        $this->makeMission($bruno, $delta, MissionStatus::OPEN, $date->format('Y-m-d'));
        $this->assertConflict($postId, $date, $brunoToken, 'Delta');

        // 2. a DRAFT mission of a planning being prepared at Delta.
        [$claire, $claireToken] = $this->loggedUser('ROLE_SURGEON', 'Claire');
        $this->affiliate($claire, $this->site, 'SURGEON');
        $this->makeMission($claire, $delta, MissionStatus::DRAFT, $date->format('Y-m-d'));
        $this->assertConflict($postId, $date, $claireToken, 'Delta'); // a draft counts as planned (findConflict)

        // 3. a nominative post at Delta whose month is not generated (no mission at all).
        [$david, $davidToken] = $this->loggedUser('ROLE_SURGEON', 'David');
        $this->affiliate($david, $this->site, 'SURGEON');
        $this->makeNominativePost($david, $delta, $date, ShiftPeriod::MATIN);
        $this->em->persist((new ShiftPeriodConfig())->setSite($this->ref($delta))->setPeriod(ShiftPeriod::MATIN)
            ->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('12:30')));
        $this->em->flush();
        $this->assertConflict($postId, $date, $davidToken, 'poste récurrent');

        // 4. D-119 / D-156 — a mission at the SAME site that morning is a legitimate double room.
        [$eva, $evaToken] = $this->loggedUser('ROLE_SURGEON', 'Eva');
        $this->affiliate($eva, $this->site, 'SURGEON');
        $this->makeMission($eva, $this->site, MissionStatus::OPEN, $date->format('Y-m-d'));
        $res = $this->request('POST', '/api/available-rooms/' . $this->slotId($postId, $date) . '/take-over', $evaToken, self::ACK);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    }

    // ── D-2 : demande, refus, acceptation, annulation directe ───────────────

    public function test_d2_the_surgeon_can_only_request_and_a_manager_refuses_then_accepts_withdrawing_the_room(): void
    {
        $postId = $this->createPost();
        [$bruno, $brunoToken] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $this->affiliate($bruno, $this->site, 'SURGEON');
        [$instr, $instrToken] = $this->loggedUser('ROLE_INSTRUMENTIST', 'Ines', EmploymentType::EMPLOYEE);
        $this->affiliate($instr, $this->site, 'INSTRUMENTIST');
        $slotId = $this->slotId($postId, $this->day);
        self::assertSame(200, $this->request('POST', "/api/available-rooms/{$slotId}/take-over", $brunoToken, self::ACK)->getStatusCode());
        $missionId = (int) $this->missions()[0]['id'];
        self::assertSame(200, $this->request('POST', "/api/missions/{$missionId}/claim", $instrToken)->getStatusCode(), 'an eligible instrumentist takes it from the pool');
        $this->transport->reset();

        // No direct cancellation by the surgeon, by any endpoint.
        self::assertSame(403, $this->request('POST', "/api/available-rooms/{$slotId}/release", $brunoToken)->getStatusCode());
        self::assertSame(403, $this->request('POST', "/api/available-rooms/{$slotId}/cancel-reservation", $brunoToken, ['reason' => 'x', 'reopenRoom' => true])->getStatusCode());
        self::assertSame(403, $this->request('POST', "/api/missions/{$missionId}/cancel", $brunoToken, ['reason' => 'x'])->getStatusCode());

        // Reason required.
        self::assertSame(422, $this->request('POST', "/api/available-rooms/{$slotId}/cancellation-request", $brunoToken, ['reason' => '   '])->getStatusCode());
        $res = $this->request('POST', "/api/available-rooms/{$slotId}/cancellation-request", $brunoToken, ['reason' => 'Congrès imprévu']);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        // Managers are told (real handler, in-app), after commit.
        self::assertSame(1, $this->runLifecycleHandler(MissionChangeType::ROOM_CANCELLATION_REQUESTED));
        self::assertNotEmpty($this->notificationsFor($this->manager, NotificationType::ROOM_CANCELLATION_REQUESTED));
        $body = $this->json($res);
        self::assertSame('PENDING', $body['cancellationRequest']['status']);
        self::assertFalse($body['allowedActions']['requestCancellation']);
        $requestId = $body['cancellationRequest']['id'];

        // Nothing changes while pending.
        self::assertSame('CLAIMED', $this->slotStatus($slotId));
        self::assertSame(['ASSIGNED', $instr->getId()], $this->missionState($missionId));
        $dup = $this->request('POST', "/api/available-rooms/{$slotId}/cancellation-request", $brunoToken, ['reason' => 'encore']);
        self::assertSame(409, $dup->getStatusCode());
        self::assertSame('FREE_POST_CANCELLATION_PENDING', $this->json($dup)['error']['code']);


        // Only managers decide.
        self::assertSame(403, $this->request('GET', '/api/planning/room-cancellation-requests', $brunoToken)->getStatusCode());
        self::assertSame(403, $this->request('POST', "/api/planning/room-cancellation-requests/{$requestId}/accept", $brunoToken, ['reopenRoom' => true])->getStatusCode());
        $list = $this->json($this->request('GET', '/api/planning/room-cancellation-requests', $this->managerToken));
        self::assertContains($requestId, array_column($list['items'], 'id'));

        // Refused: the reservation stays, the surgeon is told.
        $refused = $this->json($this->request('POST', "/api/planning/room-cancellation-requests/{$requestId}/refuse", $this->managerToken, ['comment' => 'Pas de remplaçant']));
        self::assertSame(1, $this->runLifecycleHandler(MissionChangeType::ROOM_CANCELLATION_DECIDED));
        self::assertSame('REFUSED', $refused['status']);
        self::assertSame('CLAIMED', $this->slotStatus($slotId));
        self::assertSame(['ASSIGNED', $instr->getId()], $this->missionState($missionId));
        self::assertNotEmpty($this->notificationsFor($bruno, NotificationType::ROOM_CANCELLATION_DECIDED, $missionId));
        self::assertSame(409, $this->request('POST', "/api/planning/room-cancellation-requests/{$requestId}/accept", $this->managerToken, ['reopenRoom' => true])->getStatusCode(), 'already decided');

        // A new request, accepted without reopening the room.
        $second = $this->json($this->request('POST', "/api/available-rooms/{$slotId}/cancellation-request", $brunoToken, ['reason' => 'Congrès confirmé']))['cancellationRequest']['id'];
        self::assertSame(422, $this->request('POST', "/api/planning/room-cancellation-requests/{$second}/accept", $this->managerToken, [])->getStatusCode(), 'the room\'s fate is required');
        $accepted = $this->json($this->request('POST', "/api/planning/room-cancellation-requests/{$second}/accept", $this->managerToken, ['reopenRoom' => false]));
        self::assertSame(1, $this->runLifecycleHandlerKeep(MissionChangeType::CANCELLED), 'the instrumentist is told through the CANCELLED pipeline');
        self::assertSame(1, $this->runLifecycleHandler(MissionChangeType::ROOM_CANCELLATION_DECIDED));
        self::assertSame('ACCEPTED', $accepted['status']);
        self::assertSame(['WITHDRAWN', 'RESERVATION_CANCELLED'], $this->slotStatusAndReason($slotId));
        self::assertSame(['CANCELLED', null], $this->missionState($missionId), 'cancelled by the existing workflow, the instrumentist taken off');
        self::assertNotEmpty($this->notificationsFor($instr, NotificationType::PLANNING_MISSION_CANCELLED, $missionId));

        // The manager offers the date again; another reservation makes a NEW mission.
        self::assertSame(200, $this->request('POST', "/api/planning/free-post-occurrences/{$slotId}/restore", $this->managerToken)->getStatusCode());
        self::assertSame(200, $this->request('POST', "/api/available-rooms/{$slotId}/take-over", $brunoToken, self::ACK)->getStatusCode());
        self::assertCount(2, $this->missions());
        self::assertNotSame($missionId, (int) $this->em->getConnection()->fetchOne('SELECT takeover_mission_id FROM released_operating_room_slot WHERE id = ?', [$slotId]));
    }

    public function test_d2_manager_cancels_directly_reopening_the_room_and_closing_the_pending_request(): void
    {
        $postId = $this->createPost();
        [$bruno, $brunoToken] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        [$claire, $claireToken] = $this->loggedUser('ROLE_SURGEON', 'Claire');
        $this->affiliate($bruno, $this->site, 'SURGEON');
        $this->affiliate($claire, $this->site, 'SURGEON');
        $slotId = $this->slotId($postId, $this->day);
        $this->request('POST', "/api/available-rooms/{$slotId}/take-over", $brunoToken, self::ACK);
        $missionId = (int) $this->missions()[0]['id'];
        $requestId = $this->json($this->request('POST', "/api/available-rooms/{$slotId}/cancellation-request", $brunoToken, ['reason' => 'Absent']))['cancellationRequest']['id'];

        $rooms = $this->json($this->request('GET', '/api/planning/available-rooms?source=FREE_POST&limit=100', $this->managerToken))['items'];
        $row = array_values(array_filter($rooms, fn (array $r) => $r['id'] === $slotId))[0];
        self::assertTrue($row['allowedActions']['cancelReservation']);
        self::assertSame('PENDING', $row['cancellationRequest']['status']);

        self::assertSame(422, $this->request('POST', "/api/available-rooms/{$slotId}/cancel-reservation", $this->managerToken, ['reason' => '', 'reopenRoom' => true])->getStatusCode());
        $res = $this->request('POST', "/api/available-rooms/{$slotId}/cancel-reservation", $this->managerToken, ['reason' => 'Demande acceptée par téléphone', 'reopenRoom' => true]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame('AVAILABLE', $this->slotStatus($slotId));
        self::assertSame('CANCELLED', $this->missionState($missionId)[0]);
        self::assertSame('ACCEPTED', $this->em->getConnection()->fetchOne('SELECT status FROM room_reservation_cancellation_request WHERE id = ?', [$requestId]));

        // Offered again: a colleague reserves it.
        self::assertSame(200, $this->request('POST', "/api/available-rooms/{$slotId}/take-over", $claireToken, self::ACK)->getStatusCode());
        self::assertCount(2, $this->missions());
    }

    public function test_d2_a_started_mission_is_never_cancelled_and_a_failed_decision_sends_nothing(): void
    {
        $postId = $this->createPost();
        [$bruno, $brunoToken] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $this->affiliate($bruno, $this->site, 'SURGEON');
        $slotId = $this->slotId($postId, $this->day);
        $this->request('POST', "/api/available-rooms/{$slotId}/take-over", $brunoToken, self::ACK);
        $missionId = (int) $this->missions()[0]['id'];
        $requestId = $this->json($this->request('POST', "/api/available-rooms/{$slotId}/cancellation-request", $brunoToken, ['reason' => 'Imprévu']))['cancellationRequest']['id'];

        $this->em->getConnection()->executeStatement('UPDATE mission SET status = ? WHERE id = ?', [MissionStatus::IN_PROGRESS->value, $missionId]);
        $this->transport->reset();

        $res = $this->request('POST', "/api/planning/room-cancellation-requests/{$requestId}/accept", $this->managerToken, ['reopenRoom' => true]);
        self::assertSame([], $this->transport->getSent(), 'no notification after a failed transaction');
        self::assertSame(409, $res->getStatusCode());
        self::assertSame('FREE_POST_MISSION_STARTED', $this->json($res)['error']['code']);
        self::assertSame('PENDING', $this->em->getConnection()->fetchOne('SELECT status FROM room_reservation_cancellation_request WHERE id = ?', [$requestId]), 'rolled back as a whole');
        self::assertSame('CLAIMED', $this->slotStatus($slotId));
        self::assertSame('IN_PROGRESS', $this->missionState($missionId)[0]);
        self::assertSame(403, $this->request('POST', "/api/available-rooms/{$slotId}/cancel-reservation", $this->managerToken, ['reason' => 'x', 'reopenRoom' => true])->getStatusCode());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    // ── BL-138 — retrait de l'affiliation d'un chirurgien qui a réservé ─────

    public function test_bl138_removing_a_surgeons_affiliation_keeps_his_engagements_alerts_the_managers_and_refuses_new_reservations(): void
    {
        $postId = $this->createPost();
        $other = $this->makeSite('Autre');
        [$bruno, $brunoToken] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $membership = $this->affiliate($bruno, $this->site, 'SURGEON');
        $this->affiliate($bruno, $other, 'SURGEON');
        [$claire, $claireToken] = $this->loggedUser('ROLE_SURGEON', 'Claire');
        $this->affiliate($claire, $this->site, 'SURGEON');
        [$instr, $instrToken] = $this->loggedUser('ROLE_INSTRUMENTIST', 'Ines', EmploymentType::EMPLOYEE);
        $this->affiliate($instr, $this->site, 'INSTRUMENTIST');

        // Two future reservations (one already taken by an instrumentist), one date still free,
        // a past mission there and a mission on his other site.
        $slot1 = $this->slotId($postId, $this->day);
        $slot2 = $this->slotId($postId, $this->day->modify('+7 days'));
        $slot3 = $this->slotId($postId, $this->day->modify('+14 days'));
        self::assertSame(200, $this->request('POST', "/api/available-rooms/{$slot1}/take-over", $brunoToken, self::ACK)->getStatusCode());
        self::assertSame(200, $this->request('POST', "/api/available-rooms/{$slot2}/take-over", $brunoToken, self::ACK)->getStatusCode());
        [$m1, $m2] = array_map(static fn (array $r) => (int) $r['id'], $this->missions());
        self::assertSame(200, $this->request('POST', "/api/missions/{$m1}/claim", $instrToken)->getStatusCode());
        $past = $this->makeMission($bruno, $this->site, MissionStatus::ASSIGNED, (new \DateTimeImmutable('today'))->modify('-3 days')->format('Y-m-d'));
        $elsewhere = $this->makeMission($bruno, $other, MissionStatus::OPEN, $this->day->format('Y-m-d'));
        $this->transport->reset();

        // The manager removes his affiliation to the site.
        $this->em->clear();
        $res = $this->request('DELETE', "/api/surgeons/{$bruno->getId()}/site-memberships/{$membership->getId()}", $this->managerToken);
        self::assertContains($res->getStatusCode(), [200, 204], (string) $res->getContent());

        // One alert per future engagement on that site, through the existing alert circuit.
        $this->em->clear();
        $alertsOf = fn (int $missionId) => $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $missionId, 'type' => PlanningAlertType::SURGEON_UNAFFILIATED]);
        self::assertCount(1, $alertsOf($m1));
        self::assertCount(1, $alertsOf($m2));
        self::assertSame([], $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $past->getId()]), 'never a past mission');
        self::assertSame([], $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $elsewhere->getId()]), 'only the site he left');
        $raised = array_values(array_filter($this->transport->getSent(), static fn ($e) => $e->getMessage() instanceof PlanningAlertRaisedMessage));
        self::assertCount(2, $raised);
        self::assertContains($this->manager->getId(), $raised[0]->getMessage()->recipientUserIds);
        self::assertSame('SURGEON_UNAFFILIATED', $raised[0]->getMessage()->alertType);

        // Nothing cancelled, nobody unassigned, no other message sent.
        self::assertSame(['ASSIGNED', $instr->getId()], $this->missionState($m1));
        self::assertSame(['OPEN', null], $this->missionState($m2));
        self::assertSame('CLAIMED', $this->slotStatus($slot1));
        self::assertSame('CLAIMED', $this->slotStatus($slot2));
        self::assertCount(2, $this->transport->getSent(), 'only the two alerts');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM site_membership WHERE user_id = ? AND site_id = ?', [$bruno->getId(), $this->site->getId()]), 'never re-created');

        // The manager sees it as a decision to review, not a reassignment.
        $alertId = $alertsOf($m1)[0]->getId();
        $alert = $this->json($this->request('GET', "/api/planning/alerts/{$alertId}", $this->managerToken));
        self::assertSame('REVIEW', $alert['actions']['recommendedAction']);
        self::assertFalse($alert['actions']['canReassign']);
        self::assertFalse($alert['actions']['canOpenAsAvailable']);
        self::assertTrue($alert['actions']['canResolve']);

        // He still sees his own reservations, and only them, on that site.
        $mine = $this->json($this->request('GET', '/api/me/available-rooms?limit=100&siteId=' . $this->site->getId(), $brunoToken));
        self::assertEqualsCanonicalizing([$slot1, $slot2], array_column($mine['items'], 'id'));
        foreach ($mine['items'] as $item) {
            self::assertTrue($item['claimedByMe']);
            self::assertFalse($item['allowedActions']['takeOver']);
        }
        self::assertSame(200, $this->request('GET', "/api/me/available-rooms/{$slot1}", $brunoToken)->getStatusCode());
        self::assertSame(404, $this->request('GET', "/api/me/available-rooms/{$slot3}", $brunoToken)->getStatusCode(), 'a room still to take there is hidden');
        self::assertSame(0, $this->json($this->request('GET', '/api/me/available-rooms/count?siteId=' . $this->site->getId(), $brunoToken))['count']);
        self::assertSame(200, $this->request('GET', "/api/missions/{$m1}", $brunoToken)->getStatusCode(), 'his own mission');

        // No new reservation, no unilateral cancellation, nothing else of the site (direct API calls).
        self::assertSame(403, $this->request('POST', "/api/available-rooms/{$slot3}/take-over", $brunoToken, self::ACK)->getStatusCode());
        self::assertSame(403, $this->request('POST', "/api/available-rooms/{$slot1}/release", $brunoToken)->getStatusCode());
        self::assertSame(403, $this->request('POST', "/api/available-rooms/{$slot1}/cancel-reservation", $brunoToken, ['reason' => 'x', 'reopenRoom' => true])->getStatusCode());
        self::assertSame(403, $this->request('POST', "/api/missions/{$m1}/cancel", $brunoToken, ['reason' => 'x'])->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/planning/available-rooms?siteId=' . $this->site->getId(), $brunoToken)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/planning/alerts', $brunoToken)->getStatusCode());
        self::assertSame(403, $this->request('GET', "/api/planning/alerts/{$alertId}", $brunoToken)->getStatusCode());

        // He asks for the cancellation (D-2); the manager accepts and reopens the room.
        self::assertTrue($this->json($this->request('GET', "/api/me/available-rooms/{$slot1}", $brunoToken))['allowedActions']['requestCancellation']);
        $req = $this->request('POST', "/api/available-rooms/{$slot1}/cancellation-request", $brunoToken, ['reason' => 'Je n\'opère plus sur ce site']);
        self::assertSame(201, $req->getStatusCode(), (string) $req->getContent());
        $requestId = $this->json($req)['cancellationRequest']['id'];
        self::assertSame(200, $this->request('POST', "/api/planning/room-cancellation-requests/{$requestId}/accept", $this->managerToken, ['reopenRoom' => true])->getStatusCode());
        self::assertSame('AVAILABLE', $this->slotStatus($slot1));
        self::assertSame(['CANCELLED', null], $this->missionState($m1));
        self::assertSame(404, $this->request('GET', "/api/me/available-rooms/{$slot1}", $brunoToken)->getStatusCode(), 'reopened, offered only to affiliated surgeons');
        self::assertSame(200, $this->request('GET', "/api/me/available-rooms/{$slot1}", $claireToken)->getStatusCode());

        // Affiliated again: he sees and reserves again; removing it again never duplicates an open alert.
        $add = $this->request('POST', "/api/surgeons/{$bruno->getId()}/site-memberships", $this->managerToken, ['siteId' => $this->site->getId()]);
        self::assertContains($add->getStatusCode(), [200, 201], (string) $add->getContent());
        self::assertSame(200, $this->request('POST', "/api/available-rooms/{$slot3}/take-over", $brunoToken, self::ACK)->getStatusCode());
        $again = (int) $this->em->getConnection()->fetchOne('SELECT id FROM site_membership WHERE user_id = ? AND site_id = ?', [$bruno->getId(), $this->site->getId()]);
        $this->em->clear();
        self::assertContains($this->request('DELETE', "/api/surgeons/{$bruno->getId()}/site-memberships/{$again}", $this->managerToken)->getStatusCode(), [200, 204]);
        $this->em->clear();
        self::assertCount(1, $alertsOf($m2), 'still open: never duplicated');
        $m3 = (int) $this->em->getConnection()->fetchOne('SELECT takeover_mission_id FROM released_operating_room_slot WHERE id = ?', [$slot3]);
        self::assertCount(1, $alertsOf($m3));
        self::assertCount(1, $alertsOf($m1), 'the cancelled mission is no longer an engagement: nothing new raised, its first alert left to the manager');
    }

    public function test_bl138_the_admin_removal_path_alerts_the_same_way(): void
    {
        $other = $this->makeSite('Autre');
        [$bruno] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $membership = $this->affiliate($bruno, $this->site, 'SURGEON');
        $this->affiliate($bruno, $other, 'SURGEON');
        $engaged = $this->makeMission($bruno, $this->site, MissionStatus::OPEN, $this->day->format('Y-m-d'));
        [, $adminToken] = $this->loggedUser('ROLE_ADMIN', 'Ada');
        $this->transport->reset();

        $this->em->clear();
        $res = $this->request('DELETE', "/api/admin/users/{$bruno->getId()}/site-memberships/{$membership->getId()}", $adminToken);
        self::assertContains($res->getStatusCode(), [200, 204], (string) $res->getContent());

        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $engaged->getId(), 'type' => PlanningAlertType::SURGEON_UNAFFILIATED]));
        self::assertSame(['OPEN', null], $this->missionState($engaged->getId()));
    }

    public function test_bl138_removing_an_affiliation_without_future_engagement_raises_nothing(): void
    {
        $other = $this->makeSite('Autre');
        [$bruno] = $this->loggedUser('ROLE_SURGEON', 'Bruno');
        $membership = $this->affiliate($bruno, $this->site, 'SURGEON');
        $this->affiliate($bruno, $other, 'SURGEON');
        $this->makeMission($bruno, $this->site, MissionStatus::CANCELLED, $this->day->format('Y-m-d'));
        $this->transport->reset();

        $this->em->clear();
        self::assertContains($this->request('DELETE', "/api/surgeons/{$bruno->getId()}/site-memberships/{$membership->getId()}", $this->managerToken)->getStatusCode(), [200, 204]);

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM planning_alert a JOIN mission m ON m.id = a.mission_id WHERE m.surgeon_id = ?', [$bruno->getId()]));
        self::assertSame([], $this->transport->getSent(), 'no alert, no notification');
    }

    private function assertConflict(int $postId, \DateTimeImmutable $date, string $token, string $expectedFragment): void
    {
        $res = $this->request('POST', '/api/available-rooms/' . $this->slotId($postId, $date) . '/take-over', $token, self::ACK);
        self::assertSame(409, $res->getStatusCode(), (string) $res->getContent());
        $error = $this->json($res)['error'];
        self::assertSame('ROOM_SLOT_SURGEON_CONFLICT', $error['code']);
        self::assertStringContainsString($expectedFragment, $error['message']);
        self::assertSame('AVAILABLE', $this->slotStatus($this->slotId($postId, $date)));
    }

    /** A weekly free post on $this->day's weekday, four dates from $this->day. */
    private function createPost(array $overrides = []): int
    {
        $payload = array_merge([
            'title'      => 'Bloc Cavell',
            'siteId'     => $this->site->getId(),
            'period'     => 'JOURNEE',
            'startTime'  => '08:00',
            'endTime'    => '18:00',
            'startDate'  => $this->day->format('Y-m-d'),
            'endDate'    => $this->day->modify('+21 days')->format('Y-m-d'),
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [(int) $this->day->format('N')], 'anchorDate' => $this->day->format('Y-m-d'), 'weekPattern' => 'EVERY_WEEK'],
        ], $overrides);
        $res = $this->request('POST', '/api/planning/free-posts', $this->managerToken, $payload);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getContent());

        return (int) $this->json($res)['id'];
    }

    private function slotId(int $postId, \DateTimeImmutable $date): int
    {
        $id = $this->em->getConnection()->fetchOne('SELECT id FROM released_operating_room_slot WHERE free_post_id = ? AND occurrence_date = ?', [$postId, $date->format('Y-m-d')]);
        self::assertNotFalse($id, 'no occurrence on ' . $date->format('Y-m-d'));

        return (int) $id;
    }

    private function slotStatus(int $slotId): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT status FROM released_operating_room_slot WHERE id = ?', [$slotId]);
    }

    /** @return array{0: string, 1: ?string} */
    private function slotStatusAndReason(int $slotId): array
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT status, withdrawn_reason FROM released_operating_room_slot WHERE id = ?', [$slotId]);

        return [$row['status'], $row['withdrawn_reason']];
    }

    /** @return array{0: string, 1: ?int} */
    private function missionState(int $missionId): array
    {
        $row = $this->em->getConnection()->fetchAssociative('SELECT status, instrumentist_id FROM mission WHERE id = ?', [$missionId]);

        return [$row['status'], $row['instrumentist_id'] !== null ? (int) $row['instrumentist_id'] : null];
    }

    /** @return list<array<string, mixed>> the missions on this test's site */
    private function missions(): array
    {
        return $this->em->getConnection()->fetchAllAssociative('SELECT * FROM mission WHERE site_id = ? ORDER BY id', [$this->site->getId()]);
    }

    private function missionCount(): int
    {
        return count($this->missions());
    }

    private function localStart(int $missionId): string
    {
        $this->em->clear();
        $m = $this->em->find(Mission::class, $missionId);

        return $m->getStartAt()->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('Y-m-d H:i');
    }

    private function ref(object $entity): object
    {
        return $this->em->find($entity::class, $entity->getId());
    }

    private function login(User $user): string
    {
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        return $this->json($this->client->getResponse())['token'] ?? '';
    }

    /** @return array{0: User, 1: string} */
    private function loggedUser(string $role, string $firstname, ?EmploymentType $employment = null): array
    {
        $u = $this->makeUser($role, $firstname, $employment);

        return [$u, $this->login($u)];
    }

    private function makeUser(string $role, string $firstname, ?EmploymentType $employment = null): User
    {
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $u = (new User())->setEmail('d194-b03-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)
            ->setFirstname($firstname)->setLastname('Test');
        $u->setEmploymentType($employment);
        $u->setPassword($hasher->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->userIds[] = (int) $u->getId();

        return $u;
    }

    private function makeSite(string $name): Hospital
    {
        $h = (new Hospital())->setName($name . ' ' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->siteIds[] = (int) $h->getId();
        foreach ([[ShiftPeriod::JOURNEE, '08:00', '18:00'], [ShiftPeriod::MATIN, '08:00', '13:00']] as [$period, $start, $end]) {
            $this->em->persist((new ShiftPeriodConfig())->setSite($h)->setPeriod($period)
                ->setStartTime(new \DateTimeImmutable($start))->setEndTime(new \DateTimeImmutable($end)));
        }
        $this->em->flush();

        return $h;
    }

    private function affiliate(User $user, Hospital $site, string $role): SiteMembership
    {
        $sm = new SiteMembership();
        $sm->setUser($this->ref($user));
        $sm->setSite($this->ref($site));
        $sm->setSiteRole($role);
        $this->em->persist($sm);
        $this->em->flush();

        return $sm;
    }

    private function makeMission(User $surgeon, Hospital $site, MissionStatus $status, string $day, string $start = '08:00', string $end = '13:00'): Mission
    {
        $tz = new \DateTimeZone(\App\Doctrine\Type\BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        $m = (new Mission())->setStatus($status)->setType(MissionType::BLOCK)->setSurgeon($this->ref($surgeon))->setSite($this->ref($site))
            ->setStartAt(new \DateTimeImmutable("{$day} {$start}:00", $tz))->setEndAt(new \DateTimeImmutable("{$day} {$end}:00", $tz))
            ->setCreatedBy($this->ref($surgeon));
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    private function makeNominativePost(User $surgeon, Hospital $site, \DateTimeImmutable $day, ShiftPeriod $period): SurgeonSchedulePost
    {
        $rule = new RecurrenceRule();
        $rule->setFrequency(RecurrenceFrequency::WEEKLY);
        $rule->setInterval(1);
        $rule->setWeekdays([(int) $day->format('N')]);
        $rule->setAnchorDate($day);
        $rule->setMonthWeeks([]);
        $post = new SurgeonSchedulePost();
        $post->setSurgeon($this->ref($surgeon));
        $post->setSite($this->ref($site));
        $post->setType(MissionType::BLOCK);
        $post->setPeriod($period);
        $post->setRecurrence($rule);
        $post->setStartDate($day->modify('-14 days'));
        $post->setEndDate(null);
        $post->setCreatedBy($this->ref($surgeon));
        $this->em->persist($post);
        $this->em->flush();

        return $post;
    }

    private function request(string $method, string $uri, string $token, ?array $body = null): Response
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }
        $this->client->request($method, $uri, server: $server, content: $body !== null ? json_encode($body) : null);

        return $this->client->getResponse();
    }

    private function json(Response $response): array
    {
        return json_decode((string) $response->getContent(), true) ?? [];
    }

    /** Runs the REAL async handler on every dispatched lifecycle message of this type, then clears the queue. */
    private function runLifecycleHandler(MissionChangeType $type): int
    {
        $ran = $this->runLifecycleHandlerKeep($type);
        $this->transport->reset();

        return $ran;
    }

    /** Same, keeping the queue (several types to replay from one action). */
    private function runLifecycleHandlerKeep(MissionChangeType $type): int
    {
        $handler = static::getContainer()->get(MissionLifecycleChangedMessageHandler::class);
        $ran = 0;
        foreach ($this->transport->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof MissionLifecycleChangedMessage && $message->changeType === $type) {
                $handler($message);
                $ran++;
            }
        }

        return $ran;
    }

    private function notificationsFor(User $user, NotificationType $type, ?int $missionId = null): array
    {
        $criteria = ['user' => $user->getId(), 'eventType' => $type->value];
        if ($missionId !== null) {
            $criteria['mission'] = $missionId;
        }

        return $this->em->getRepository(NotificationEvent::class)->findBy($criteria);
    }
}
