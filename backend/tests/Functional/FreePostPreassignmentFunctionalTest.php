<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\ShiftPeriod;
use App\Message\FreePostPublishedMessage;
use App\Message\MissionLifecycleChangedMessage;
use App\Message\PreassignmentNotificationMessage;
use App\Service\FreePostPreassignmentService;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-194 (lots 04 et 05) — préaffectations, par l'API réelle et une vraie base : ce qui engage une instrumentiste, ce qui la
 * libère, et ce qui ne doit jamais bouger (le poste libre, la réservation du chirurgien, la mission).
 * Quatre dates hebdomadaires, la première à J+30.
 */
final class FreePostPreassignmentFunctionalTest extends WebTestCase
{
    private const PASSWORD = 'Preassign123!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Connection $db;
    private Hospital $site;
    private \DateTimeImmutable $day;
    /** @var array<string, array{0: User, 1: string}> */
    private array $people = [];
    private int $postId;
    /** @var list<int> */
    private array $slots;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->db = $this->em->getConnection();
        $this->day = (new \DateTimeImmutable('today'))->modify('+30 days');
        $this->site = $this->site('Préaffectation');
        foreach (['manager' => 'ROLE_MANAGER', 'surgeon' => 'ROLE_SURGEON', 'ines' => 'ROLE_INSTRUMENTIST', 'lea' => 'ROLE_INSTRUMENTIST'] as $key => $role) {
            $this->people[$key] = $this->person($role, ucfirst($key));
        }
        $this->postId = $this->createPost();
        $this->slots = array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM released_operating_room_slot WHERE free_post_id = ? ORDER BY occurrence_date', [$this->postId]));
        self::assertCount(4, $this->slots);
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        $ids = array_map(static fn (array $p) => (int) $p[0]->getId(), array_values($this->people));
        $in = [$ids];
        $types = [ArrayParameterType::INTEGER];
        $sites = $this->db->fetchFirstColumn('SELECT DISTINCT site_id FROM site_membership WHERE user_id IN (?)', $in, $types);
        $sites[] = $this->site->getId();
        $missions = $this->db->fetchFirstColumn('SELECT id FROM mission WHERE site_id IN (?)', [$sites], $types);
        $this->db->executeStatement('DELETE p FROM free_post_preassignment p JOIN released_operating_room_slot s ON s.id = p.occurrence_id WHERE s.site_id IN (?)', [$sites], $types);
        $this->db->executeStatement('DELETE FROM released_operating_room_slot WHERE site_id IN (?)', [$sites], $types);
        foreach (['notification_event', 'audit_event', 'mission_claim', 'mission_publication', 'mission_assignment'] as $table) {
            $this->db->executeStatement("DELETE FROM {$table} WHERE mission_id IN (?)", [$missions ?: [0]], $types);
        }
        $this->db->executeStatement('DELETE FROM mission WHERE id IN (?)', [$missions ?: [0]], $types);
        $this->db->executeStatement('DELETE FROM audit_event WHERE actor_id IN (?)', $in, $types);
        $this->db->executeStatement('DELETE FROM notification_event WHERE user_id IN (?)', $in, $types);
        $this->db->executeStatement('DELETE FROM absence WHERE user_id IN (?)', $in, $types);
        $this->db->executeStatement('DELETE FROM free_schedule_post WHERE site_id IN (?)', [$sites], $types);
        $this->db->executeStatement('DELETE FROM absence_communication_site_config WHERE site_id IN (?)', [$sites], $types);
        $this->db->executeStatement('DELETE FROM shift_period_config WHERE site_id IN (?)', [$sites], $types);
        $this->db->executeStatement('DELETE FROM outbound_notification WHERE recipient_user_id IN (?)', $in, $types);
        $this->db->executeStatement('DELETE FROM site_membership WHERE user_id IN (?)', $in, $types);
        $this->db->executeStatement('DELETE FROM user WHERE id IN (?)', $in, $types);
        $this->db->executeStatement('DELETE FROM hospital WHERE id IN (?)', [$sites], $types);
        parent::tearDown();
    }

    // ── Proposition et réponse ───────────────────────────────────────────────

    public function test_offer_then_partial_answer_engages_only_the_accepted_dates(): void
    {
        $offer = $this->offer('ines', $this->slots);
        self::assertCount(4, $offer['offered']);
        self::assertSame([], $offer['skipped']);
        self::assertSame(0, $this->rows('mission', 'site_id', (int) $this->site->getId()), 'aucune mission avant réservation');
        self::assertSame([PreassignmentNotificationMessage::OFFERED], $this->notices(), 'une seule notification pour quatre dates');

        $mine = $this->mine('ines');
        self::assertCount(4, $mine);
        self::assertTrue($mine[0]['allowedActions']['answer']);
        $ids = array_column($offer['offered'], 'id');

        $accepted = $this->ok('POST', '/api/me/free-post-preassignments/accept', 'ines', ['ids' => [$ids[0], $ids[1]]]);
        self::assertSame([$ids[0], $ids[1]], $accepted['done']);
        $this->ok('POST', '/api/me/free-post-preassignments/refuse', 'ines', ['ids' => [$ids[2]]]);
        self::assertSame(['ACCEPTED', 'ACCEPTED', 'REFUSED', 'PENDING'], $this->statuses());
        self::assertSame(['AVAILABLE'], array_values(array_unique($this->slotStatuses())), 'un refus ne retire pas la date');

        // Double clic : même réponse, aucune seconde notification.
        $this->notices();
        $again = $this->ok('POST', '/api/me/free-post-preassignments/accept', 'ines', ['ids' => [$ids[0]]]);
        self::assertSame([$ids[0]], $again['done']);
        self::assertSame([], $this->notices());

        // La date refusée peut être proposée à une autre, la date acceptée non.
        $other = $this->offer('lea', [$this->slots[0], $this->slots[2]]);
        self::assertSame([$this->slots[2]], array_column($other['offered'], 'occurrenceId'));
        self::assertStringContainsString('Déjà acceptée : Ines', $other['skipped'][0]['message']);
    }

    public function test_an_accepted_date_blocks_her_on_every_site_and_a_pending_one_does_not(): void
    {
        $elsewhere = $this->site('Ailleurs');
        $this->affiliate('ines', $elsewhere, 'INSTRUMENTIST');
        $this->affiliate('surgeon', $elsewhere, 'SURGEON');
        $ids = array_column($this->offer('ines', [$this->slots[0], $this->slots[1]])['offered'], 'id');
        $this->accept('ines', [$ids[0]]);
        $eligibility = static::getContainer()->get(\App\Service\MissionEligibilityService::class);
        $reasons = function (int $week) use ($eligibility, $elsewhere): array {
            $start = new \DateTimeImmutable($this->day->modify("+{$week} weeks")->format('Y-m-d') . ' 17:00', new \DateTimeZone('Europe/Brussels'));
            foreach ($eligibility->evaluateRoster($this->em->find(Hospital::class, $elsewhere->getId()), $start, $start->modify('+2 hours')) as $r) {
                if ($r->candidate->getId() === $this->people['ines'][0]->getId()) {
                    return array_map(static fn ($x) => $x->value, $r->reasons);
                }
            }
            self::fail('Ines absente du roster');
        };
        self::assertSame(['SCHEDULE_CONFLICT'], $reasons(0));
        self::assertSame([], $reasons(1));

        // Libérée à J-14 par la règle de date, même si la commande nocturne n'est pas passée.
        $this->at($this->day->modify('-14 days'));
        self::assertSame([], $reasons(0));
    }

    public function test_only_eligible_people_can_be_proposed_and_each_date_says_why(): void
    {
        $stranger = $this->person('ROLE_INSTRUMENTIST', 'Hors', affiliated: false);
        $this->people['hors'] = $stranger;
        $this->absence('ines', $this->day, $this->day);
        $res = $this->offer('ines', [$this->slots[0], $this->slots[1]]);
        self::assertCount(1, $res['offered']);
        self::assertStringContainsString('bsent', $res['skipped'][0]['message']);
        self::assertSame([], $this->offer('hors', [$this->slots[2]])['offered']);

        $candidates = $this->ok('GET', "/api/planning/free-posts/{$this->postId}/preassignment-candidates", 'manager');
        $byName = array_column($candidates['candidates'], null, 'id');
        self::assertSame(3, $byName[$this->people['lea'][0]->getId()]['eligibleCount'], 'la date déjà proposée n\'est plus sélectionnable');
        self::assertSame(0, $byName[$stranger[0]->getId()]['eligibleCount']);
        self::assertFalse($candidates['dates'][1]['selectable']);
    }

    // ── Délais ───────────────────────────────────────────────────────────────

    public function test_response_deadline_is_seven_days_and_never_after_the_release_day(): void
    {
        $this->at($this->day->modify('-25 days'));
        $this->offer('ines', [$this->slots[0]]);
        self::assertSame($this->day->modify('-18 days')->format('Y-m-d'), substr($this->mine('ines')[0]['respondBy'], 0, 10));
        $this->at($this->day->modify('-10 days')); // la 2e date est à J-17
        $this->offer('ines', [$this->slots[1]]);
        $row = array_values(array_filter($this->mine('ines'), fn ($p) => $p['occurrenceId'] === $this->slots[1]))[0];
        self::assertSame($this->day->modify('-7 days')->format('Y-m-d'), $row['releaseOn']);
        self::assertSame((new \DateTimeImmutable($row['releaseOn'] . ' 00:00', new \DateTimeZone('Europe/Brussels')))->getTimestamp(), (new \DateTimeImmutable($row['respondBy']))->getTimestamp());
    }

    public function test_expired_offer_is_closed_by_the_nightly_command_and_the_date_stays_bookable(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id');
        $this->at(new \DateTimeImmutable('+8 days'));
        $late = $this->ok('POST', '/api/me/free-post-preassignments/accept', 'ines', ['ids' => $ids]);
        self::assertSame([], $late['done']);
        self::assertStringContainsString('délai', $late['rejected'][0]['message']);
        self::assertSame([], $this->mine('ines'));
        $this->notices();
        self::assertStringContainsString('1 préaffectation(s)', $this->nightly(['--dry-run' => true]));
        self::assertSame(['PENDING'], $this->statuses());
        $this->nightly();
        self::assertSame(['ENDED'], $this->statuses());
        self::assertSame([PreassignmentNotificationMessage::NO_REPLY], $this->notices());
        self::assertSame('AVAILABLE', $this->slotStatuses()[0]);
        $this->nightly();
        self::assertSame([], $this->notices(), 'rejouer la commande ne notifie pas deux fois');
    }

    public function test_release_at_j14_frees_her_keeps_the_post_and_leaves_reserved_dates_alone(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0], $this->slots[1]])['offered'], 'id');
        $this->accept('ines', $ids);
        $mission = $this->reserve($this->slots[1]);
        $this->notices();
        $this->at($this->day->modify('-15 days'));
        $this->nightly();
        self::assertSame(['ACCEPTED', 'CONVERTED'], $this->statuses());
        $this->at($this->day->modify('-6 days')); // J-13 pour la 2e date, réservée
        $this->nightly();
        self::assertSame(['ENDED', 'CONVERTED'], $this->statuses());
        self::assertSame([PreassignmentNotificationMessage::RELEASED_UNRESERVED], $this->notices());
        self::assertSame(['AVAILABLE', 'CLAIMED', 'AVAILABLE', 'AVAILABLE'], $this->slotStatuses());
        self::assertSame('ACTIVE', $this->db->fetchOne('SELECT status FROM free_schedule_post WHERE id = ?', [$this->postId]));
        self::assertSame(['ASSIGNED', $this->id('ines')], $this->mission($mission));
        self::assertSame(['OPEN', null], $this->mission($this->reserve($this->slots[0])), 'réservée après la libération : recherche habituelle');
    }

    public function test_a_date_under_the_delay_stays_bookable_and_is_proposable_only_if_the_manager_shortens_it(): void
    {
        $this->at($this->day->modify('-10 days'));
        $res = $this->offer('ines', [$this->slots[0]]);
        self::assertSame([], $res['offered']);
        self::assertStringContainsString('réservable', $res['skipped'][0]['message']);
        $this->ok('PATCH', "/api/planning/free-posts/{$this->postId}", 'manager', ['releaseLeadDays' => 5]);
        self::assertCount(1, $this->offer('ines', [$this->slots[0]])['offered']);
        foreach ([-1, 61, '5', null] as $bad) {
            self::assertSame(400, $this->call('PATCH', "/api/planning/free-posts/{$this->postId}", 'manager', ['releaseLeadDays' => $bad]));
        }
    }

    public function test_a_longer_delay_frees_current_engagements_earlier_and_a_shorter_one_never_extends_them(): void
    {
        $this->accept('ines', array_column($this->offer('ines', [$this->slots[0], $this->slots[3]])['offered'], 'id'));
        $release = fn () => $this->db->fetchFirstColumn('SELECT release_on FROM free_post_preassignment ORDER BY id DESC LIMIT 2');
        $before = $release();
        $this->ok('PATCH', "/api/planning/free-posts/{$this->postId}", 'manager', ['releaseLeadDays' => 3]);
        self::assertSame($before, $release());
        $this->ok('PATCH', "/api/planning/free-posts/{$this->postId}", 'manager', ['releaseLeadDays' => 40]);
        self::assertSame(['ENDED', 'ACCEPTED'], $this->statuses(), 'la 1re date (J-30) est déjà dans le nouveau délai');
        self::assertSame($this->day->modify('+21 days')->modify('-40 days')->format('Y-m-d'), $release()[0]);
    }

    // ── Réservation par un chirurgien ────────────────────────────────────────

    public function test_reservation_assigns_the_accepted_instrumentist_and_the_surgeon_may_refuse_her(): void
    {
        $this->accept('ines', array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id'));
        $this->messages();
        $mission = $this->reserve($this->slots[0]);
        self::assertSame(['ASSIGNED', $this->id('ines')], $this->mission($mission));
        self::assertSame('OFFER_ACCEPTED', $this->db->fetchOne('SELECT source FROM mission_assignment WHERE mission_id = ? AND ended_at IS NULL', [$mission]));
        self::assertSame(['CONVERTED'], $this->statuses());
        $changes = array_map(static fn ($m) => $m->changeType->value, array_values(array_filter($this->messages(), static fn ($m) => $m instanceof MissionLifecycleChangedMessage)));
        self::assertSame(['ROOM_TAKEN_OVER', 'REASSIGNED'], $changes);
        self::assertSame($mission, $this->mine('ines')[0]['missionId']);
    }

    public function test_reservation_before_the_answer_closes_the_offer_and_goes_to_the_pool(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id');
        $this->notices();
        $mission = $this->reserve($this->slots[0]);
        self::assertSame(['OPEN', null], $this->mission($mission));
        self::assertSame([PreassignmentNotificationMessage::RESERVED_BEFORE_ANSWER], $this->notices());
        $late = $this->ok('POST', '/api/me/free-post-preassignments/accept', 'ines', ['ids' => $ids]);
        self::assertSame([], $late['done']);
        self::assertSame(['OPEN', null], $this->mission($mission));
    }

    public function test_an_incompatible_instrumentist_never_blocks_the_reservation_nor_learns_why(): void
    {
        $this->accept('ines', array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id'));
        $this->notices();
        $this->db->executeStatement(
            'INSERT INTO surgeon_instrumentist_incompatibility (surgeon_id, instrumentist_id, created_by_id, created_at, origin) VALUES (?, ?, ?, NOW(), ?)',
            [$this->id('surgeon'), $this->id('ines'), $this->id('manager'), 'MANAGER'],
        );
        $mission = $this->reserve($this->slots[0]);
        $this->db->executeStatement('DELETE FROM surgeon_instrumentist_incompatibility WHERE surgeon_id = ?', [$this->id('surgeon')]);
        self::assertSame(['OPEN', null], $this->mission($mission));
        self::assertSame(['ENDED'], $this->statuses());
        self::assertSame([PreassignmentNotificationMessage::NOT_KEPT], $this->notices());
        self::assertSame([], $this->mine('ines'));
    }

    // ── Désistement et libération ────────────────────────────────────────────

    public function test_withdrawal_after_reservation_keeps_it_and_reopens_the_mission(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id');
        $this->accept('ines', $ids);
        $mission = $this->reserve($this->slots[0]);
        $this->messages();
        self::assertTrue($this->mine('ines')[0]['allowedActions']['withdraw']);
        $this->ok('POST', "/api/me/free-post-preassignments/{$ids[0]}/withdraw", 'ines');

        self::assertSame(['OPEN', null], $this->mission($mission));
        self::assertSame(['CLAIMED', $this->id('surgeon'), $mission], array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v,
            array_values($this->db->fetchAssociative('SELECT status, claimed_by_id, takeover_mission_id FROM released_operating_room_slot WHERE id = ?', [$this->slots[0]]))));
        $sent = $this->messages();
        $released = array_values(array_filter($sent, static fn ($m) => $m instanceof MissionLifecycleChangedMessage));
        self::assertCount(1, $released);
        self::assertSame(['RELEASED', FreePostPreassignmentService::ORIGIN_WITHDRAWAL], [$released[0]->changeType->value, $released[0]->payload['origin']]);
        self::assertSame([PreassignmentNotificationMessage::WITHDREW], array_values(array_map(static fn ($m) => $m->event, array_filter($sent, static fn ($m) => $m instanceof PreassignmentNotificationMessage))));
        self::assertSame([], $this->mine('ines'));
        self::assertSame(409, $this->call('POST', "/api/me/free-post-preassignments/{$ids[0]}/withdraw", 'ines'), 'une seule fois');

        // Recherche habituelle : une autre instrumentiste affiliée peut prendre la mission.
        self::assertSame(200, $this->call('POST', "/api/missions/{$mission}/claim", 'lea'));
        self::assertSame(['ASSIGNED', $this->id('lea')], $this->mission($mission));
    }

    public function test_withdrawal_is_open_on_j14_and_closed_the_day_after(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0], $this->slots[1]])['offered'], 'id');
        $this->accept('ines', $ids);
        $first = $this->reserve($this->slots[0]);
        $second = $this->reserve($this->slots[1]);
        $this->at($this->day->modify('-14 days'));
        $this->ok('POST', "/api/me/free-post-preassignments/{$ids[0]}/withdraw", 'ines');
        self::assertSame(['OPEN', null], $this->mission($first));
        $this->at($this->day->modify('-6 days')); // J-13
        self::assertSame(409, $this->call('POST', "/api/me/free-post-preassignments/{$ids[1]}/withdraw", 'ines'));
        self::assertSame(['ASSIGNED', $this->id('ines')], $this->mission($second));
        self::assertFalse($this->mine('ines')[0]['allowedActions']['withdraw']);
    }

    public function test_the_manager_releases_without_touching_the_date(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0], $this->slots[1]])['offered'], 'id');
        $this->accept('ines', $ids);
        $this->reserve($this->slots[1]);
        $this->ok('POST', "/api/planning/free-post-preassignments/{$ids[0]}/release", 'manager');
        self::assertSame(['ENDED', 'CONVERTED'], $this->statuses());
        self::assertSame('AVAILABLE', $this->slotStatuses()[0]);
        self::assertSame(409, $this->call('POST', "/api/planning/free-post-preassignments/{$ids[1]}/release", 'manager'), 'une mission suit le circuit des missions');
    }

    // ── Réactions ────────────────────────────────────────────────────────────

    public function test_absence_membership_and_post_changes_end_only_the_concerned_dates(): void
    {
        $this->accept('ines', array_column($this->offer('ines', $this->slots)['offered'], 'id'));
        $this->notices();
        $this->ok('POST', '/api/absences/mine', 'ines', ['dateStart' => $this->day->format('Y-m-d'), 'dateEnd' => $this->day->format('Y-m-d'), 'reason' => 'Congé'], 201);
        self::assertSame(['ENDED', 'ACCEPTED', 'ACCEPTED', 'ACCEPTED'], $this->statuses());
        self::assertSame([PreassignmentNotificationMessage::ENDED], $this->notices());

        $this->ok('POST', "/api/planning/free-post-occurrences/{$this->slots[1]}/withdraw", 'manager');
        self::assertSame(['ENDED', 'ENDED', 'ACCEPTED', 'ACCEPTED'], $this->statuses());
        $this->ok('PATCH', "/api/planning/free-post-occurrences/{$this->slots[2]}/schedule", 'manager', ['startTime' => '09:00', 'endTime' => '18:00']);
        self::assertSame(['ENDED', 'ENDED', 'ENDED', 'ACCEPTED'], $this->statuses());
        $this->ok('POST', "/api/planning/free-posts/{$this->postId}/deactivate", 'manager');
        self::assertSame(['ENDED', 'ENDED', 'ENDED', 'ENDED'], $this->statuses());
    }

    public function test_suspension_ends_her_preassignments(): void
    {
        $this->accept('ines', array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id'));
        static::getContainer()->get(\App\Service\Availability\InstrumentistAuthorizationChangeReaction::class)->onSuspended($this->em->find(User::class, $this->id('ines')));
        self::assertSame(['ENDED'], $this->statuses());
        self::assertSame('ACCOUNT_SUSPENDED', $this->db->fetchOne('SELECT end_reason FROM free_post_preassignment ORDER BY id DESC LIMIT 1'));
    }

    // ── Droits, annonces, notifications réellement écrites ───────────────────

    public function test_rights(): void
    {
        $ids = array_column($this->offer('ines', [$this->slots[0]])['offered'], 'id');
        foreach (['surgeon', 'ines'] as $who) {
            self::assertSame(403, $this->call('GET', "/api/planning/free-posts/{$this->postId}/preassignment-candidates", $who));
            self::assertSame(403, $this->call('POST', "/api/planning/free-posts/{$this->postId}/preassignment-offers", $who, ['instrumentistId' => $this->id('ines'), 'occurrenceIds' => [$this->slots[1]]]));
            self::assertSame(403, $this->call('POST', "/api/planning/free-post-preassignments/{$ids[0]}/release", $who));
        }
        foreach (['surgeon', 'manager'] as $who) {
            self::assertSame(403, $this->call('GET', '/api/me/free-post-preassignments', $who));
        }
        foreach (['accept', 'refuse'] as $verb) {
            self::assertSame(403, $this->call('POST', "/api/me/free-post-preassignments/{$verb}", 'lea', ['ids' => $ids]));
        }
        self::assertSame(403, $this->call('POST', "/api/me/free-post-preassignments/{$ids[0]}/withdraw", 'lea'));
        self::assertSame(400, $this->call('POST', '/api/me/free-post-preassignments/accept', 'ines', ['ids' => ['x']]));
        self::assertSame(['PENDING'], $this->statuses());
    }

    public function test_notifications_are_written_once_per_person_and_stay_neutral(): void
    {
        $this->offer('ines', $this->slots);
        $this->deliver();
        $rows = $this->db->fetchAllAssociative("SELECT user_id, event_type, payload FROM notification_event WHERE event_type LIKE 'PREASSIGNMENT%' AND user_id IN (?)", [[$this->id('ines'), $this->id('manager'), $this->id('surgeon')]], [ArrayParameterType::INTEGER]);
        self::assertCount(1, $rows);
        self::assertSame([$this->id('ines'), 'PREASSIGNMENT_OFFERED'], [(int) $rows[0]['user_id'], $rows[0]['event_type']]);
        self::assertCount(4, json_decode($rows[0]['payload'], true)['dates']);
        $feed = $this->ok('GET', '/api/notifications', 'ines');
        self::assertStringContainsString('Préaffectation proposée', json_encode($feed, JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('ACTION_REQUIRED', json_encode($feed));
    }

    public function test_new_free_post_is_announced_to_the_surgeons_unless_the_site_turned_it_off(): void
    {
        $announced = fn () => (int) $this->db->fetchOne("SELECT COUNT(*) FROM notification_event WHERE event_type = 'FREE_POST_PUBLISHED' AND user_id = ?", [$this->id('surgeon')]);
        $this->deliver();
        self::assertSame(1, $announced());
        $setting = fn () => array_column(array_map(static fn ($i) => $i + ['sid' => $i['site']['id']], $this->ok('GET', '/api/planning/absence-communication-settings', 'manager')['items']), null, 'sid')[$this->site->getId()]['announceFreePosts'];
        self::assertTrue($setting());
        $this->ok('PATCH', "/api/planning/absence-communication-settings/{$this->site->getId()}", 'manager', ['announceFreePosts' => false]);
        self::assertFalse($setting());
        $this->createPost();
        $this->deliver();
        self::assertSame(1, $announced());
    }

    // ── Aides ────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function offer(string $who, array $slots): array
    {
        return $this->ok('POST', "/api/planning/free-posts/{$this->postId}/preassignment-offers", 'manager', ['instrumentistId' => $this->id($who), 'occurrenceIds' => $slots], 201);
    }

    private function accept(string $who, array $ids): void
    {
        self::assertSame($ids, $this->ok('POST', '/api/me/free-post-preassignments/accept', $who, ['ids' => $ids])['done']);
    }

    private function reserve(int $slot): int
    {
        return (int) $this->ok('POST', "/api/available-rooms/{$slot}/take-over", 'surgeon', ['firmCommitmentAcknowledged' => true])['takeoverMission']['id'];
    }

    /** @return list<array<string, mixed>> */
    private function mine(string $who): array
    {
        return $this->ok('GET', '/api/me/free-post-preassignments', $who)['items'];
    }

    /** @return list<string> par date */
    private function statuses(): array
    {
        return $this->db->fetchFirstColumn('SELECT p.status FROM free_post_preassignment p JOIN released_operating_room_slot s ON s.id = p.occurrence_id WHERE s.free_post_id = ? ORDER BY s.occurrence_date, p.id', [$this->postId]);
    }

    /** @return list<string> */
    private function slotStatuses(): array
    {
        return $this->db->fetchFirstColumn('SELECT status FROM released_operating_room_slot WHERE free_post_id = ? ORDER BY occurrence_date', [$this->postId]);
    }

    /** @return array{0: string, 1: ?int} */
    private function mission(int $id): array
    {
        $row = $this->db->fetchAssociative('SELECT status, instrumentist_id FROM mission WHERE id = ?', [$id]);

        return [$row['status'], $row['instrumentist_id'] !== null ? (int) $row['instrumentist_id'] : null];
    }

    private function rows(string $table, string $column, int $value): int
    {
        return (int) $this->db->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?", [$value]);
    }

    private function nightly(array $options = []): string
    {
        $tester = new CommandTester((new Application(static::$kernel))->find('app:free-posts:materialize'));
        self::assertSame(0, $tester->execute($options));

        return $tester->getDisplay();
    }

    private function at(\DateTimeImmutable $day): void
    {
        Clock::set(new MockClock($day->format('Y-m-d') . ' 09:00:00', date_default_timezone_get()));
    }

    /** @return list<object> messages envoyés depuis le dernier appel */
    private function messages(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        $sent = array_map(static fn ($e) => $e->getMessage(), $transport->getSent());
        $transport->reset();

        return $sent;
    }

    /** @return list<string> */
    private function notices(): array
    {
        return array_values(array_map(static fn ($m) => $m->event, array_filter($this->messages(), static fn ($m) => $m instanceof PreassignmentNotificationMessage)));
    }

    private function deliver(): void
    {
        $container = static::getContainer();
        foreach ($this->messages() as $m) {
            if ($m instanceof PreassignmentNotificationMessage) {
                $container->get(\App\MessageHandler\PreassignmentNotificationMessageHandler::class)($m);
            } elseif ($m instanceof FreePostPublishedMessage) {
                $container->get(\App\MessageHandler\FreePostPublishedMessageHandler::class)($m);
            }
        }
    }

    private function createPost(): int
    {
        return (int) $this->ok('POST', '/api/planning/free-posts', 'manager', [
            'title' => 'Bloc Préaffecté', 'siteId' => $this->site->getId(), 'period' => 'JOURNEE', 'startTime' => '08:00', 'endTime' => '18:00',
            'startDate' => $this->day->format('Y-m-d'), 'endDate' => $this->day->modify('+21 days')->format('Y-m-d'),
            'recurrence' => ['frequency' => 'WEEKLY', 'interval' => 1, 'weekdays' => [(int) $this->day->format('N')], 'anchorDate' => $this->day->format('Y-m-d'), 'weekPattern' => 'EVERY_WEEK'],
        ], 201)['id'];
    }

    private function id(string $who): int
    {
        return (int) $this->people[$who][0]->getId();
    }

    private function absence(string $who, \DateTimeImmutable $from, \DateTimeImmutable $to): void
    {
        $this->em->persist((new \App\Entity\Absence())->setUser($this->em->find(User::class, $this->id($who)))->setDateStart($from)->setDateEnd($to)->setCreatedBy($this->em->find(User::class, $this->id('manager'))));
        $this->em->flush();
    }

    private function site(string $name): Hospital
    {
        $site = (new Hospital())->setName($name . ' ' . bin2hex(random_bytes(3)));
        $this->em->persist($site);
        $this->em->persist((new ShiftPeriodConfig())->setSite($site)->setPeriod(ShiftPeriod::JOURNEE)->setStartTime(new \DateTimeImmutable('08:00'))->setEndTime(new \DateTimeImmutable('18:00')));
        $this->em->flush();

        return $site;
    }

    private function affiliate(string $who, Hospital $site, string $role): void
    {
        $this->em->persist((new SiteMembership())->setUser($this->em->find(User::class, $this->id($who)))->setSite($this->em->find(Hospital::class, $site->getId()))->setSiteRole($role));
        $this->em->flush();
    }

    /** @return array{0: User, 1: string} */
    private function person(string $role, string $name, bool $affiliated = true): array
    {
        $u = (new User())->setEmail('preassign-' . bin2hex(random_bytes(4)) . '@surgicalhub.test')->setRoles([$role])->setActive(true)->setFirstname($name)->setLastname('Test');
        $u->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        if ($affiliated && $role !== 'ROLE_MANAGER') {
            $membership = (new SiteMembership())->setUser($u)->setSite($this->em->find(Hospital::class, $this->site->getId()))->setSiteRole($role === 'ROLE_SURGEON' ? 'SURGEON' : 'INSTRUMENTIST');
            $u->addSiteMembership($membership);
            $this->em->persist($membership);
        }
        $this->em->flush();
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['email' => $u->getEmail(), 'password' => self::PASSWORD]));

        return [$u, json_decode((string) $this->client->getResponse()->getContent(), true)['token'] ?? self::fail('connexion impossible')];
    }

    private function call(string $method, string $url, string $who, ?array $body = null): int
    {
        $this->client->request($method, $url, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->people[$who][1]], content: $body !== null ? json_encode($body) : '');

        return $this->client->getResponse()->getStatusCode();
    }

    /** @return array<string, mixed> */
    private function ok(string $method, string $url, string $who, ?array $body = null, int $expected = 200): array
    {
        $status = $this->call($method, $url, $who, $body);
        self::assertSame($expected, $status, $method . ' ' . $url . ' → ' . mb_substr((string) $this->client->getResponse()->getContent(), 0, 1500));

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
