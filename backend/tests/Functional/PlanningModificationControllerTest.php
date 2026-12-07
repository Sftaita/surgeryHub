<?php

namespace App\Tests\Functional;

use App\Tests\Support\AffiliatesInstrumentists;
use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\Absence;
use App\Entity\AuditEvent;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningAlert;
use App\Entity\PlanningVersion;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningVersionStatus;
use App\Message\PlanningModificationAppliedMessage;
use App\Message\SendBillingEmailMessage;
use App\Message\SendTemplatedEmailMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Functional HTTP tests for Planning V2 Modification mode's batch-apply endpoint —
 * POST /api/planning/versions/{id}/apply-modifications. Real EntityManager throughout
 * (never mocked — D-042): asserts actual Mission mutations land in the DB, not just that
 * a service method was called.
 */
final class PlanningModificationControllerTest extends WebTestCase
{
    use AffiliatesInstrumentists;
    // D-151 — "now" is frozen just before the fixture dates: a started mission is no
    // longer claimable (MISSION_ALREADY_STARTED), so the fixtures must stay in the future.
    use ClockSensitiveTrait;

    private const PASSWORD = 'Modification16A!';

    private EntityManagerInterface $em;
    private array $createdMissionIds  = [];
    private array $createdUserIds     = [];
    private array $createdSiteIds     = [];
    private array $createdVersionIds  = [];
    private array $createdAbsenceIds  = [];

    protected function setUp(): void
    {
        self::mockTime('2026-08-01 00:00:00');
        parent::setUp();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        if (isset($this->em) && $this->em->isOpen()) {
            // H3 (D-129) — the recaps and pool offers are now traced notifications (dispatch,
            // per-channel outbound rows, in-app items): removed before their users/missions.
            if ($this->createdUserIds !== []) {
                $conn = $this->em->getConnection();
                $ids  = implode(',', array_map('intval', $this->createdUserIds));
                $conn->executeStatement("DELETE FROM notification_dispatch WHERE recipient_user_id IN ($ids)");
                $conn->executeStatement("DELETE a FROM outbound_notification_attempt a JOIN outbound_notification o ON o.id = a.notification_id WHERE o.recipient_user_id IN ($ids)");
                $conn->executeStatement("DELETE FROM outbound_notification WHERE recipient_user_id IN ($ids)");
                $conn->executeStatement("DELETE FROM notification_event WHERE user_id IN ($ids)");
                $conn->executeStatement("DELETE FROM site_membership WHERE user_id IN ($ids)");
                // Pool offers may also reach instrumentists outside this test (e.g. freelancers):
                // their in-app items point to this test's missions.
                $versions = implode(',', array_map('intval', $this->createdVersionIds)) ?: '0';
                $missions = implode(',', array_map('intval', $this->createdMissionIds)) ?: '0';
                $conn->executeStatement("DELETE FROM notification_event WHERE mission_id IN ($missions) OR mission_id IN (SELECT id FROM mission WHERE planning_version_id IN ($versions))");
                // Forget the notification entities the in-process worker left managed.
                $this->em->clear();
            }
            foreach ($this->createdMissionIds as $id) {
                foreach ($this->em->getRepository(AuditEvent::class)->findBy(['mission' => $id]) as $evt) {
                    $this->em->remove($evt);
                }
                // D-091 — a cross-site conflict alert may have been raised (correctly)
                // against fixture missions that happen to overlap; must be removed before
                // the mission itself (FK_PA_MISSION has no cascade).
                foreach ($this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $id]) as $alert) {
                    $this->em->remove($alert);
                }
            }
            $this->em->flush();

            // Include any mission created BY the endpoint itself (not tracked at setup time).
            if (!empty($this->createdVersionIds)) {
                $extra = $this->em->createQueryBuilder()
                    ->select('m')->from(Mission::class, 'm')
                    ->where('m.planningVersion IN (:versions)')
                    ->setParameter('versions', $this->createdVersionIds)
                    ->getQuery()->getResult();
                foreach ($extra as $m) {
                    foreach ($this->em->getRepository(AuditEvent::class)->findBy(['mission' => $m->getId()]) as $evt) {
                        $this->em->remove($evt);
                    }
                    foreach ($this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $m->getId()]) as $alert) {
                        $this->em->remove($alert);
                    }
                    foreach ($this->em->getRepository(\App\Entity\MissionAssignment::class)->findBy(['mission' => $m]) as $assignment) {
                        $this->em->remove($assignment); // D-150 — affectation history first
                    }
                    $this->em->remove($m);
                }
                $this->em->flush();
            }

            foreach ($this->createdMissionIds as $id) {
                $e = $this->em->find(Mission::class, $id);
                if ($e !== null) { foreach ($this->em->getRepository(\App\Entity\MissionAssignment::class)->findBy(['mission' => $e]) as $a) { $this->em->remove($a); } $this->em->remove($e); } // D-150 — affectation history first
            }
            $this->em->flush();

            foreach ($this->createdVersionIds as $id) {
                $e = $this->em->find(PlanningVersion::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();

            foreach ($this->createdAbsenceIds as $id) {
                $e = $this->em->find(Absence::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();

            foreach ($this->createdUserIds as $id) {
                $e = $this->em->find(User::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            foreach ($this->createdSiteIds as $id) {
                $e = $this->em->find(Hospital::class, $id);
                if ($e !== null) { $this->em->remove($e); }
            }
            $this->em->flush();
        }
        parent::tearDown();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function boot(): KernelBrowser
    {
        $client = static::createClient();
        // Without this, KernelBrowser reboots (fresh container) on every request() call —
        // any InMemoryTransport reference captured beforehand would point at a discarded
        // container and always report zero sent messages, independent of app behavior.
        $client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        return $client;
    }

    private function createUser(string $role): User
    {
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $u = new User();
        $u->setEmail('mod16a-' . bin2hex(random_bytes(4)) . '@surgicalhub.test');
        $u->setRoles([$role]);
        $u->setActive(true);
        $u->setFirstname('Test');
        $u->setLastname('User');
        $u->setPassword($hasher->hashPassword($u, self::PASSWORD));
        $this->em->persist($u);
        $this->em->flush();
        $this->createdUserIds[] = $u->getId();
        $this->trackInstrumentistForAffiliation($this->em, $u); // D-196
        return $u;
    }

    private function login(KernelBrowser $client, User $user): string
    {
        $client->request('POST', '/api/auth/login',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]),
        );
        $data = json_decode((string) $client->getResponse()->getContent(), true) ?? [];
        self::assertArrayHasKey('token', $data, 'Login failed: ' . $client->getResponse()->getContent());
        return $data['token'];
    }

    private function makeSite(): Hospital
    {
        $h = new Hospital();
        $h->setName('Mod16A-' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        $this->em->flush();
        $this->createdSiteIds[] = $h->getId();
        $this->trackSiteForAffiliation($this->em, $h); // D-196
        return $h;
    }

    private function makeVersion(Hospital $site, User $manager): PlanningVersion
    {
        $v = new PlanningVersion();
        $v->setSite($site);
        $v->setPeriodStart(new \DateTimeImmutable('2026-09-01'));
        $v->setPeriodEnd(new \DateTimeImmutable('2026-09-30'));
        $v->setVersionNumber(1);
        $v->setStatus(PlanningVersionStatus::ACTIVE);
        $v->setGeneratedBy($manager);
        $this->em->persist($v);
        $this->em->flush();
        $this->createdVersionIds[] = $v->getId();
        return $v;
    }

    private function makeMission(PlanningVersion $version, Hospital $site, User $surgeon, User $createdBy, MissionStatus $status, ?User $instrumentist = null, string $startTime = '08:00:00', string $endTime = '13:00:00'): Mission
    {
        // D-066/D-090: business wall-clock digits — Europe/Brussels explicit, exactly like
        // PlanningGeneratorServiceV2::generate() and the now-fixed combineDateTime(). A naive
        // construction here would make this fixture itself "correct" only by coincidentally
        // matching the very bug D-090 fixes — see PlanningModificationControllerTest's own
        // regression history for what happens when a test fixture and the code under test
        // share the same wrong convention.
        $businessTz = new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        $m = new Mission();
        $m->setPlanningVersion($version);
        $m->setType(MissionType::BLOCK);
        $m->setSite($site);
        $m->setSurgeon($surgeon);
        $m->setCreatedBy($createdBy);
        $m->setStartAt(new \DateTimeImmutable("2026-09-15 {$startTime}", $businessTz));
        $m->setEndAt(new \DateTimeImmutable("2026-09-15 {$endTime}", $businessTz));
        $m->setStatus($status);
        if ($instrumentist !== null) {
            $m->setInstrumentist($instrumentist);
        }
        $this->em->persist($m);
        $this->em->flush();
        $this->affiliateToSite($this->em, $instrumentist, $site); // D-196
        $this->createdMissionIds[] = $m->getId();
        return $m;
    }

    private function postJson(KernelBrowser $client, string $token, string $uri, array $body): Response
    {
        $client->request('POST', $uri,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token],
            content: json_encode($body),
        );
        return $client->getResponse();
    }

    private function makeAbsence(User $user, string $dateStart, string $dateEnd): Absence
    {
        $a = new Absence();
        $a->setUser($user);
        $a->setDateStart(new \DateTimeImmutable($dateStart));
        $a->setDateEnd(new \DateTimeImmutable($dateEnd));
        $a->setCreatedBy($user);
        $this->em->persist($a);
        $this->em->flush();
        $this->createdAbsenceIds[] = $a->getId();
        return $a;
    }

    private function lineFor(Mission $m, array $overrides = []): array
    {
        return array_merge([
            'date'                     => $m->getStartAt()->format('Y-m-d'),
            'postId'                   => $m->getId(),
            'surgeonId'                => $m->getSurgeon()?->getId(),
            'surgeonName'              => '',
            'missionType'              => $m->getType()->value,
            'startTime'                => $m->getStartAt()->format('H:i'),
            'endTime'                  => $m->getEndAt()->format('H:i'),
            'siteId'                   => $m->getSite()?->getId(),
            'siteName'                 => '',
            'instrumentistId'          => $m->getInstrumentist()?->getId(),
            'instrumentistName'        => null,
            'status'                   => $m->getInstrumentist() !== null ? 'COVERED' : 'UNCOVERED',
            'existingMissionId'        => $m->getId(),
            'existingInstrumentistId'  => $m->getInstrumentist()?->getId(),
            'existingInstrumentistName'=> null,
            'freedFrom'                => false,
        ], $overrides);
    }

    /**
     * CAS C (D-116) — a brand-new line as sent by the "Ajouter" button in ACTIVE/
     * Modification mode: no existingMissionId, postId null (never a real Post — this is a
     * genuinely one-off addition, per the CAS C rule of never minting a SurgeonSchedulePost
     * for it).
     */
    private function newLineFor(Hospital $site, User $surgeon, ?User $instrumentist, string $date = '2026-09-15', string $startTime = '08:00', string $endTime = '13:00'): array
    {
        return [
            'date'                     => $date,
            'postId'                   => null,
            'surgeonId'                => $surgeon->getId(),
            'surgeonName'              => '',
            'missionType'              => MissionType::BLOCK->value,
            'startTime'                => $startTime,
            'endTime'                  => $endTime,
            'siteId'                   => $site->getId(),
            'siteName'                 => '',
            'instrumentistId'          => $instrumentist?->getId(),
            'instrumentistName'        => null,
            'status'                   => $instrumentist !== null ? 'COVERED' : 'UNCOVERED',
            'existingMissionId'        => null,
            'existingInstrumentistId'  => null,
            'existingInstrumentistName'=> null,
            'freedFrom'                => false,
        ];
    }

    private function findCreatedMission(PlanningVersion $version, User $surgeon): ?Mission
    {
        $this->em->clear();
        $results = $this->em->createQueryBuilder()
            ->select('m')->from(Mission::class, 'm')
            ->where('m.planningVersion = :v')->andWhere('m.surgeon = :s')
            ->setParameter('v', $version->getId())->setParameter('s', $surgeon->getId())
            ->getQuery()->getResult();
        return $results[0] ?? null;
    }

    // ── CAS C (D-116) — "Ajouter" in ACTIVE/Modification mode ────────────────────

    public function test_add_new_mission_with_instrumentist_is_assigned_and_visible_immediately(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->newLineFor($site, $surgeon, $instr)]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['created'] ?? null, json_encode($body));

        $mission = $this->findCreatedMission($version, $surgeon);
        self::assertNotNull($mission, 'the new mission must be persisted and immediately queryable, no F5 needed');
        $this->createdMissionIds[] = $mission->getId();
        self::assertSame(MissionStatus::ASSIGNED, $mission->getStatus());
        self::assertSame($instr->getId(), $mission->getInstrumentist()?->getId());
        self::assertSame($version->getId(), $mission->getPlanningVersion()?->getId());
    }

    public function test_add_new_mission_without_instrumentist_is_open(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->newLineFor($site, $surgeon, null)]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['created'] ?? null, json_encode($body));

        $mission = $this->findCreatedMission($version, $surgeon);
        self::assertNotNull($mission);
        $this->createdMissionIds[] = $mission->getId();
        self::assertSame(MissionStatus::OPEN, $mission->getStatus());
        self::assertNull($mission->getInstrumentist());
    }

    public function test_add_new_mission_never_calls_generate_or_creates_a_post(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $postCountBefore = (int) $this->em->createQuery('SELECT COUNT(p) FROM ' . SurgeonSchedulePost::class . ' p')->getSingleScalarResult();
        $versionCountBefore = (int) $this->em->createQueryBuilder()
            ->select('COUNT(v.id)')->from(PlanningVersion::class, 'v')
            ->where('v.site = :s')->setParameter('s', $site->getId())
            ->getQuery()->getSingleScalarResult();

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->newLineFor($site, $surgeon, $instr)]],
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $mission = $this->findCreatedMission($version, $surgeon);
        self::assertNotNull($mission);
        $this->createdMissionIds[] = $mission->getId();

        // No SurgeonSchedulePost was ever minted for this one-off addition...
        $postCountAfter = (int) $this->em->createQuery('SELECT COUNT(p) FROM ' . SurgeonSchedulePost::class . ' p')->getSingleScalarResult();
        self::assertSame($postCountBefore, $postCountAfter, 'apply-modifications must never create a SurgeonSchedulePost');

        // ...and no second PlanningVersion was minted for this site (i.e. generate() was
        // never invoked — the new Mission was attached to the SAME, already-deployed version).
        $versionCountAfter = (int) $this->em->createQueryBuilder()
            ->select('COUNT(v.id)')->from(PlanningVersion::class, 'v')
            ->where('v.site = :s')->setParameter('s', $site->getId())
            ->getQuery()->getSingleScalarResult();
        self::assertSame($versionCountBefore, $versionCountAfter, 'apply-modifications must never call generate() / mint a new PlanningVersion');
    }

    public function test_add_new_mission_writes_the_post_deploy_audit_event(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->newLineFor($site, $surgeon, $instr)]],
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $mission = $this->findCreatedMission($version, $surgeon);
        self::assertNotNull($mission);
        $this->createdMissionIds[] = $mission->getId();

        $events = $this->em->getRepository(AuditEvent::class)->findBy(['mission' => $mission->getId()]);
        self::assertNotEmpty($events, 'a post-deploy addition must be audited');
        $types = array_map(static fn (AuditEvent $e) => $e->getEventType(), $events);
        self::assertContains(AuditEventType::MISSION_ADDED_POST_DEPLOY, $types);
    }

    public function test_add_new_mission_to_absent_instrumentist_is_rejected(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        // Line is on 2026-09-15 (newLineFor's default date) — absence covers it.
        $this->makeAbsence($instr, '2026-09-10', '2026-09-20');

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->newLineFor($site, $surgeon, $instr)]],
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame('INSTRUMENTIST_INCOMPATIBLE', $body['error']['code']);
        self::assertContains('ABSENT', array_column($body['error']['violations'], 'message'));

        self::assertNull($this->findCreatedMission($version, $surgeon), 'nothing must be persisted when the new assignment is refused');
    }

    /**
     * D-091/D-052 — under PLANNING_MODIFICATION policy, SCHEDULE_CONFLICT is deliberately
     * NON-blocking (see EligibilityEnforcementPolicy's own doc comment: a double-booking may
     * be a conscious manager choice). "Refusé selon les règles existantes" here means the
     * EXISTING rule applies unchanged: the mission is still created/assigned, and the
     * conflict surfaces as a non-blocking PlanningAlert instead of a 409 — exactly like any
     * other Modification-mode reassignment that creates a conflict.
     */
    public function test_add_new_mission_with_schedule_conflict_is_created_and_flagged_not_rejected(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $surgeon1 = $this->createUser('ROLE_SURGEON');
        $surgeon2 = $this->createUser('ROLE_SURGEON');
        $instr    = $this->createUser('ROLE_INSTRUMENTIST');
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);
        // instr already busy 08:00-13:00 on 2026-09-15.
        $existingMission = $this->makeMission($version, $site, $surgeon1, $manager, MissionStatus::ASSIGNED, $instr);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            // Overlapping slot, same instrumentist, different surgeon — a real double-booking.
            ['lines' => [$this->newLineFor($site, $surgeon2, $instr)]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['created'] ?? null, json_encode($body));

        $mission = $this->findCreatedMission($version, $surgeon2);
        self::assertNotNull($mission);
        $this->createdMissionIds[] = $mission->getId();
        self::assertSame(MissionStatus::ASSIGNED, $mission->getStatus(), 'a schedule conflict must not block Modification-mode assignment');
        self::assertSame($instr->getId(), $mission->getInstrumentist()?->getId());

        // The alert is always anchored on the lower-id mission of the conflicting pair
        // (PlanningConflictDetectionService::applySync doc comment) — that's the
        // pre-existing $existingMission here, not necessarily the just-created one.
        $alerts = $this->em->createQueryBuilder()
            ->select('a')->from(PlanningAlert::class, 'a')
            ->where('a.mission IN (:ids)')->setParameter('ids', [$existingMission->getId(), $mission->getId()])
            ->getQuery()->getResult();
        self::assertNotEmpty($alerts, 'the conflict must surface as a non-blocking PlanningAlert');
    }

    /**
     * CAS C (D-116) root-cause guard — the bug this whole lot exists to fix: a stale
     * Modification-mode session targeting a version a concurrent redeploy has since
     * archived must be refused outright, never silently swallow a new mission into an
     * invisible ARCHIVED version.
     */
    public function test_apply_modifications_on_archived_version_is_refused_and_mutates_nothing(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $existing = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);
        $version->setStatus(PlanningVersionStatus::ARCHIVED);
        $this->em->flush();

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [
                $this->lineFor($existing, ['instrumentistId' => null, 'status' => 'UNCOVERED']),
                $this->newLineFor($site, $this->createUser('ROLE_SURGEON'), null),
            ]],
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame('PLANNING_VERSION_NOT_ACTIVE', $body['error']['code'], json_encode($body));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $existing->getId());
        self::assertSame($instr->getId(), $reloaded->getInstrumentist()?->getId(), 'the existing mission must not have been touched');
        self::assertSame(MissionStatus::ASSIGNED, $reloaded->getStatus());
    }

    // ── Reassignment ──────────────────────────────────────────────────────────

    public function test_reassign_line_updates_instrumentist_in_db(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $surgeon  = $this->createUser('ROLE_SURGEON');
        $instr1   = $this->createUser('ROLE_INSTRUMENTIST');
        $instr2   = $this->createUser('ROLE_INSTRUMENTIST');
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);
        $mission  = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr1);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => $instr2->getId()])]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['updated'] ?? null, json_encode($body));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame($instr2->getId(), $reloaded->getInstrumentist()?->getId());
    }

    /**
     * D-101 — PLANNING_MODIFICATION policy: ABSENT blocks even in Mode Modification, no
     * exception for a "conscious manager override" the way SCHEDULE_CONFLICT has.
     */
    public function test_reassign_to_absent_instrumentist_is_rejected(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $surgeon  = $this->createUser('ROLE_SURGEON');
        $instr1   = $this->createUser('ROLE_INSTRUMENTIST');
        $instr2   = $this->createUser('ROLE_INSTRUMENTIST');
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);
        $mission  = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr1);
        // Mission is on 2026-09-15 (makeMission's fixed date) — absence covers it.
        $this->makeAbsence($instr2, '2026-09-10', '2026-09-20');

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => $instr2->getId()])]],
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame('INSTRUMENTIST_INCOMPATIBLE', $body['error']['code']);
        self::assertContains('ABSENT', array_column($body['error']['violations'], 'message'));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame($instr1->getId(), $reloaded->getInstrumentist()?->getId(), 'must not have been reassigned to the absent candidate');
    }

    /** D-101 — PLANNING_MODIFICATION policy: INACTIVE (deactivated account) also blocks. */
    public function test_reassign_to_inactive_instrumentist_is_rejected(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $surgeon  = $this->createUser('ROLE_SURGEON');
        $instr1   = $this->createUser('ROLE_INSTRUMENTIST');
        $instr2   = $this->createUser('ROLE_INSTRUMENTIST');
        $instr2->setActive(false);
        $this->em->flush();
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);
        $mission  = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr1);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => $instr2->getId()])]],
        );

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame('INSTRUMENTIST_INCOMPATIBLE', $body['error']['code']);
        self::assertContains('INACTIVE', array_column($body['error']['violations'], 'message'));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame($instr1->getId(), $reloaded->getInstrumentist()?->getId(), 'must not have been reassigned to the inactive candidate');
    }

    // ── Surgeon-absence invariant — removing the instrumentist on a surgeon-absent line
    // must never reopen the mission to the pool (Case B), while an ordinary release with
    // no absence involved (Case A) must behave exactly as before ─────────────────────────

    /**
     * Simulates a mission still ASSIGNED while a covering surgeon absence already exists
     * but hasn't (yet) been reconciled by AbsenceMissionReactionService's automatic reaction
     * — makeAbsence() here persists the Absence entity directly, bypassing AbsenceController,
     * exactly like PlanningVersionAuditFunctionalTest's own "stale mission" fixtures. This is
     * the defense-in-depth scenario PlanningModificationService::applyLineToMission() now
     * guards against: whatever the editor sends, a currently-surgeon-absent mission must
     * never come out of apply-modifications as OPEN.
     */
    public function test_removing_instrumentist_when_surgeon_absent_cancels_never_reopens_to_pool(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);
        $this->makeAbsence($surgeon, '2026-09-10', '2026-09-20');

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => null, 'status' => 'UNCOVERED'])]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['cancelled'] ?? null, json_encode($body));
        self::assertSame(0, $body['released'] ?? null, 'Must never be counted as a release-to-pool: ' . json_encode($body));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame(MissionStatus::CANCELLED, $reloaded->getStatus(), 'A surgeon-absent occurrence must never become OPEN.');
        self::assertNull($reloaded->getInstrumentist());
    }

    /** Case A regression guard — no absence at all, ordinary release-to-pool must be unaffected. */
    public function test_removing_instrumentist_when_surgeon_present_still_releases_to_pool(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => null, 'status' => 'UNCOVERED'])]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['released'] ?? null, json_encode($body));
        self::assertSame(0, $body['cancelled'] ?? null);

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame(MissionStatus::OPEN, $reloaded->getStatus(), 'Normal release-to-pool must be unaffected when the surgeon is not absent.');
        self::assertNull($reloaded->getInstrumentist());
    }

    /**
     * Scenario E — deleting the covering surgeon absence afterwards must still restore the
     * mission through AbsenceImpactReconciliationService's existing mechanism, proving the
     * new reconciliation call above produces an AuditEvent indistinguishable from the one the
     * already-tested automatic-reaction path produces (same MissionPostDeployService::cancel()
     * call, same causedByAbsenceId payload).
     */
    public function test_absence_deletion_after_editor_driven_cancellation_still_restores_mission(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);
        $absence = $this->makeAbsence($surgeon, '2026-09-10', '2026-09-20');

        $applyResponse = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => null, 'status' => 'UNCOVERED'])]],
        );
        self::assertSame(Response::HTTP_OK, $applyResponse->getStatusCode(), $applyResponse->getContent());
        $this->em->clear();
        self::assertSame(MissionStatus::CANCELLED, $this->em->find(Mission::class, $mission->getId())->getStatus());

        $client->request('DELETE', '/api/absences/' . $absence->getId(),
            server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token],
        );
        self::assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode(), $client->getResponse()->getContent());

        $this->em->clear();
        $restored = $this->em->find(Mission::class, $mission->getId());
        self::assertSame(MissionStatus::ASSIGNED, $restored->getStatus(), 'Restoration must bring the mission back once nothing else justifies the cancellation.');
        self::assertSame($instr->getId(), $restored->getInstrumentist()?->getId(), 'The original instrumentist must be re-applied.');
    }

    // ── Cancellation ──────────────────────────────────────────────────────────

    public function test_cancel_line_on_open_mission_transitions_to_cancelled(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::OPEN);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['status' => 'SKIPPED'])]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['cancelled'] ?? null, json_encode($body));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame(MissionStatus::CANCELLED, $reloaded->getStatus());
    }

    // ── Creation ──────────────────────────────────────────────────────────────

    public function test_new_line_without_existing_mission_id_creates_mission_linked_to_version(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $newLine = [
            'date' => '2026-09-18', 'postId' => -1, 'surgeonId' => $surgeon->getId(), 'surgeonName' => '',
            'missionType' => 'BLOCK', 'startTime' => '08:00', 'endTime' => '13:00',
            'siteId' => $site->getId(), 'siteName' => '', 'instrumentistId' => $instr->getId(),
            'instrumentistName' => null, 'status' => 'COVERED', 'existingMissionId' => null,
            'existingInstrumentistId' => null, 'existingInstrumentistName' => null, 'freedFrom' => false,
        ];

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$newLine]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['created'] ?? null, json_encode($body));

        $this->em->clear();
        $created = $this->em->createQueryBuilder()
            ->select('m')->from(Mission::class, 'm')
            ->where('m.planningVersion = :v')->setParameter('v', $version->getId())
            ->getQuery()->getResult();
        self::assertCount(1, $created);
        self::assertSame(MissionStatus::ASSIGNED, $created[0]->getStatus());
        self::assertSame($instr->getId(), $created[0]->getInstrumentist()?->getId());
    }

    public function test_new_line_marked_skipped_is_not_created(): void
    {
        // A draft line the user removed client-side before submitting (frontend now strips it
        // from the batch entirely — see GeneratePlanningTab::handleCancelMission) must never
        // create a Mission even if a stale/buggy client still sends it with status SKIPPED.
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $withdrawnLine = [
            'date' => '2026-09-18', 'postId' => -1, 'surgeonId' => $surgeon->getId(), 'surgeonName' => '',
            'missionType' => 'BLOCK', 'startTime' => '08:00', 'endTime' => '13:00',
            'siteId' => $site->getId(), 'siteName' => '', 'instrumentistId' => null,
            'instrumentistName' => null, 'status' => 'SKIPPED', 'existingMissionId' => null,
            'existingInstrumentistId' => null, 'existingInstrumentistName' => null, 'freedFrom' => false,
        ];

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$withdrawnLine]],
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['unchanged'] ?? null, json_encode($body));
        self::assertSame(0, $body['created'] ?? null, json_encode($body));

        $this->em->clear();
        $created = $this->em->createQueryBuilder()
            ->select('m')->from(Mission::class, 'm')
            ->where('m.planningVersion = :v')->setParameter('v', $version->getId())
            ->getQuery()->getResult();
        self::assertCount(0, $created, 'A withdrawn draft line must never create a Mission.');
    }

    // ── No-op ─────────────────────────────────────────────────────────────────

    public function test_unchanged_line_is_reported_as_unchanged_and_writes_no_audit_event(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission)]], // identical to current state
        );

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['unchanged'] ?? null, json_encode($body));

        $events = $this->em->getRepository(AuditEvent::class)->findBy(['mission' => $mission->getId()]);
        self::assertEmpty($events, 'No audit event should be written for a genuine no-op line.');
    }

    // ── Authorization ─────────────────────────────────────────────────────────

    public function test_apply_modifications_returns_403_for_instrumentist(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $instr    = $this->createUser('ROLE_INSTRUMENTIST');
        $token    = $this->login($client, $instr);
        $surgeon  = $this->createUser('ROLE_SURGEON');
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => []],
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    // ── Notification targeting — real diff, real dispatch, captured on the in-memory
    // async transport (when@test: async -> in-memory://). Since H3 (D-129) the recap is sent
    // after the batch commits, by PlanningModificationAppliedMessage → NotificationDispatcher
    // → SendTemplatedEmailMessage: the helper plays the worker for that message, then
    // collects the emails. Independent of any Mailpit/worker state.

    /** @return list<SendBillingEmailMessage|SendTemplatedEmailMessage> */
    private function drainSentMessages(InMemoryTransport $transport): array
    {
        $bus    = static::getContainer()->get(MessageBusInterface::class);
        $emails = [];
        for ($i = 0; $i < count($transport->getSent()); $i++) {
            $envelope = $transport->getSent()[$i];
            $message  = $envelope->getMessage();
            if ($message instanceof SendBillingEmailMessage || $message instanceof SendTemplatedEmailMessage) {
                $emails[] = $message;
            } elseif ($message instanceof PlanningModificationAppliedMessage) {
                $bus->dispatch($envelope->with(new ReceivedStamp('async')));
            }
        }

        return $emails;
    }

    private function emailsTo(array $messages, string $email): array
    {
        return array_values(array_filter($messages, static fn ($m) => $m->to === $email));
    }

    public function test_reassignment_notifies_old_instrumentist_new_instrumentist_and_surgeon_only(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $surgeon  = $this->createUser('ROLE_SURGEON');
        $oldInstr = $this->createUser('ROLE_INSTRUMENTIST');
        $newInstr = $this->createUser('ROLE_INSTRUMENTIST');
        $unrelatedInstr = $this->createUser('ROLE_INSTRUMENTIST');
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);
        $mission  = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $oldInstr);
        // Unrelated mission, untouched by this redeploy — its instrumentist must receive
        // nothing. Different time slot (same surgeon, same day) so it is genuinely
        // non-overlapping — D-091 conflict detection would otherwise (correctly) flag two
        // same-surgeon missions sharing the default 08:00–13:00 slot as a real conflict,
        // which is not what this test is about.
        $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $unrelatedInstr, '14:00:00', '17:00:00');

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['instrumentistId' => $newInstr->getId()])]],
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $sent = $this->drainSentMessages($transport);
        self::assertCount(3, $sent, 'Exactly 3 recipients: old instrumentist, new instrumentist, surgeon — no one else.');

        $toOld = $this->emailsTo($sent, $oldInstr->getEmail());
        $toNew = $this->emailsTo($sent, $newInstr->getEmail());
        $toSurgeon = $this->emailsTo($sent, $surgeon->getEmail());
        $toUnrelated = $this->emailsTo($sent, $unrelatedInstr->getEmail());

        self::assertCount(1, $toOld, 'Old instrumentist must be informed the mission was taken from them.');
        self::assertCount(1, $toNew, 'New instrumentist must be informed the mission was assigned to them.');
        self::assertCount(1, $toSurgeon, 'Surgeon must be informed their intervention\'s instrumentist changed.');
        self::assertCount(0, $toUnrelated, 'Instrumentist with an untouched mission in the same version must receive nothing.');
        self::assertSame('Modification de votre planning – Septembre 2026', $toOld[0]->subject, 'Redeploy subject must never read as an initial-deploy email.');

        // One consolidated email per recipient, not one per mutated field.
        self::assertStringContainsString($oldInstr->getFirstname() ?? '', $toOld[0]->context['instrumentist']->getFirstname() ?? '');
    }

    public function test_schedule_change_notifies_surgeon_and_instrumentist_only(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $otherSurgeon = $this->createUser('ROLE_SURGEON');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);
        // Untouched mission for an unrelated surgeon in the same version.
        $this->makeMission($version, $site, $otherSurgeon, $manager, MissionStatus::OPEN);

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['startTime' => '09:00', 'endTime' => '14:00'])]],
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $sent = $this->drainSentMessages($transport);
        self::assertCount(2, $sent, 'Only the surgeon and the instrumentist of the rescheduled mission.');
        self::assertCount(1, $this->emailsTo($sent, $surgeon->getEmail()));
        self::assertCount(1, $this->emailsTo($sent, $instr->getEmail()));
        self::assertCount(0, $this->emailsTo($sent, $otherSurgeon->getEmail()), 'Unrelated surgeon with an untouched OPEN mission must receive nothing.');
    }

    public function test_new_mission_notifies_only_its_own_surgeon_and_instrumentist(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $unrelatedSurgeon = $this->createUser('ROLE_SURGEON');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        // Pre-existing untouched mission — its surgeon must receive nothing.
        $this->makeMission($version, $site, $unrelatedSurgeon, $manager, MissionStatus::ASSIGNED, $this->createUser('ROLE_INSTRUMENTIST'));

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $newLine = [
            'date' => '2026-09-20', 'postId' => -1, 'surgeonId' => $surgeon->getId(), 'surgeonName' => '',
            'missionType' => 'BLOCK', 'startTime' => '08:00', 'endTime' => '13:00',
            'siteId' => $site->getId(), 'siteName' => '', 'instrumentistId' => $instr->getId(),
            'instrumentistName' => null, 'status' => 'COVERED', 'existingMissionId' => null,
            'existingInstrumentistId' => null, 'existingInstrumentistName' => null, 'freedFrom' => false,
        ];

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$newLine]],
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $sent = $this->drainSentMessages($transport);
        self::assertCount(2, $sent, 'Only the new mission\'s own surgeon and instrumentist.');
        self::assertCount(1, $this->emailsTo($sent, $surgeon->getEmail()));
        self::assertCount(1, $this->emailsTo($sent, $instr->getEmail()));
        self::assertCount(0, $this->emailsTo($sent, $unrelatedSurgeon->getEmail()));
    }

    public function test_cancellation_of_assigned_mission_notifies_surgeon_and_instrumentist_only(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $unrelatedInstr = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);
        $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $unrelatedInstr);

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $response = $this->postJson(
            $client, $token,
            '/api/planning/versions/' . $version->getId() . '/apply-modifications',
            ['lines' => [$this->lineFor($mission, ['status' => 'SKIPPED'])]],
        );
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(1, $body['cancelled'] ?? null, json_encode($body));

        $this->em->clear();
        $reloaded = $this->em->find(Mission::class, $mission->getId());
        self::assertSame(MissionStatus::CANCELLED, $reloaded->getStatus());

        $sent = $this->drainSentMessages($transport);
        $toSurgeon = $this->emailsTo($sent, $surgeon->getEmail());
        $toInstr   = $this->emailsTo($sent, $instr->getEmail());
        $toUnrelated = $this->emailsTo($sent, $unrelatedInstr->getEmail());

        self::assertCount(1, $toSurgeon, 'Surgeon of the cancelled mission must be notified.');
        self::assertCount(1, $toInstr, 'Instrumentist who was on the cancelled mission must be notified.');
        self::assertCount(0, $toUnrelated, 'Instrumentist on the OTHER, untouched mission must receive nothing.');

        // Document what the diff mechanism actually reports for a cancellation: the composite
        // matching key (site+surgeon+type+date+roundedStart) is unchanged by cancel() — only
        // status and instrumentist change, and status is never compared (PlanningDiffService::
        // detectChanges() only looks at schedule/instrumentist/surgeon/site). A cancellation
        // therefore surfaces as a "modified" entry (instrumentist -> null), not a "removed"
        // entry — there is currently no diff-level distinction between "released back to the
        // open pool" and "cancelled". Both recipients are still correctly notified; the content
        // is just framed as an instrumentist change rather than a dedicated "cancelled" line.
        $instrContext = $toInstr[0]->context;
        self::assertNotEmpty($instrContext['modified'], 'Cancellation currently surfaces via the modified[] section, not removed[] — see comment above.');
    }

    // ── Cancel-all ("delete this generated month") ──────────────────────────────

    public function test_cancel_all_cancels_every_assigned_and_open_mission(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $surgeon = $this->createUser('ROLE_SURGEON');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $assigned = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $instr);
        $open     = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::OPEN);
        $alreadyCancelled = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::CANCELLED);

        $response = $this->postJson($client, $token, '/api/planning/versions/' . $version->getId() . '/cancel-all', []);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(2, $body['cancelled'] ?? null, json_encode($body));

        $this->em->clear();
        self::assertSame(MissionStatus::CANCELLED, $this->em->find(Mission::class, $assigned->getId())->getStatus());
        self::assertSame(MissionStatus::CANCELLED, $this->em->find(Mission::class, $open->getId())->getStatus());
        self::assertSame(MissionStatus::CANCELLED, $this->em->find(Mission::class, $alreadyCancelled->getId())->getStatus(), 'Untouched — was already cancelled.');
    }

    public function test_cancel_all_notifies_every_affected_person_once_each(): void
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $surgeon1 = $this->createUser('ROLE_SURGEON');
        $surgeon2 = $this->createUser('ROLE_SURGEON');
        $instr1   = $this->createUser('ROLE_INSTRUMENTIST');
        $instr2   = $this->createUser('ROLE_INSTRUMENTIST');
        $site     = $this->makeSite();
        $version  = $this->makeVersion($site, $manager);
        $this->makeMission($version, $site, $surgeon1, $manager, MissionStatus::ASSIGNED, $instr1);
        $this->makeMission($version, $site, $surgeon2, $manager, MissionStatus::OPEN);
        // $instr2 has no mission in this version at all — must receive nothing.

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $response = $this->postJson($client, $token, '/api/planning/versions/' . $version->getId() . '/cancel-all', []);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        // The ASSIGNED mission's instrumentist changes (instr1 → null), a real diff entry —
        // both its surgeon and instrumentist are notified. The OPEN mission's instrumentist
        // was already null and stays null: PlanningDiffService::detectChanges() only compares
        // schedule/instrumentist/surgeon/site (status is excluded, same documented quirk as
        // test_cancellation_of_assigned_mission_notifies_surgeon_and_instrumentist_only above)
        // — cancelling it produces no diff entry at all, so surgeon2 receives nothing either.
        $sent = $this->drainSentMessages($transport);
        self::assertCount(2, $sent);
        self::assertCount(1, $this->emailsTo($sent, $surgeon1->getEmail()));
        self::assertCount(1, $this->emailsTo($sent, $instr1->getEmail()));
        self::assertCount(0, $this->emailsTo($sent, $surgeon2->getEmail()));
        self::assertCount(0, $this->emailsTo($sent, $instr2->getEmail()));
    }

    public function test_cancel_all_rejects_non_active_version(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        $version->setStatus(PlanningVersionStatus::DRAFT);
        $this->em->flush();

        $response = $this->postJson($client, $token, '/api/planning/versions/' . $version->getId() . '/cancel-all', []);

        self::assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode(), $response->getContent());
    }

    public function test_cancel_all_returns_403_for_instrumentist(): void
    {
        $client  = $this->boot();
        $manager = $this->createUser('ROLE_MANAGER');
        $instr   = $this->createUser('ROLE_INSTRUMENTIST');
        $token   = $this->login($client, $instr);
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);

        $response = $this->postJson($client, $token, '/api/planning/versions/' . $version->getId() . '/cancel-all', []);

        self::assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode());
    }

    /**
     * H3 (D-129) — the historic gap: a manager removing an instrumentist in Modification mode
     * used to notify nobody (release(notify: false)). Now, after the batch commits:
     *   - the removed instrumentist gets her recap (PLANNING_CHANGE_SUMMARY), not a pool offer
     *     for the mission she was removed from (excluded for that episode only);
     *   - the eligible pool gets ONE email for the whole batch, listing only the missions
     *     each person can take (the released one + the one the batch created).
     */
    public function test_modification_batch_notifies_the_pool_once_after_commit_and_excludes_the_removed_instrumentist(): void
    {
        $client    = $this->boot();
        $manager   = $this->createUser('ROLE_MANAGER');
        $token     = $this->login($client, $manager);
        $surgeon   = $this->createUser('ROLE_SURGEON');
        $removed   = $this->createUser('ROLE_INSTRUMENTIST');
        $colleague = $this->createUser('ROLE_INSTRUMENTIST');
        $site      = $this->makeSite();
        foreach ([$removed, $colleague] as $person) {
            $this->em->persist((new \App\Entity\SiteMembership())->setUser($person)->setSite($site)->setSiteRole('INSTRUMENTIST'));
        }
        $this->em->flush();
        $version = $this->makeVersion($site, $manager);
        $mission = $this->makeMission($version, $site, $surgeon, $manager, MissionStatus::ASSIGNED, $removed);

        /** @var InMemoryTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.async');
        $transport->reset();

        $response = $this->postJson($client, $token, "/api/planning/versions/{$version->getId()}/apply-modifications", ['lines' => [
            $this->lineFor($mission, ['instrumentistId' => null, 'status' => 'UNCOVERED']),
            $this->newLineFor($site, $surgeon, null, '2026-09-16', '14:00', '18:00'),
        ]]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());

        $queued = array_map(static fn ($e) => $e->getMessage(), $transport->getSent());
        self::assertCount(1, array_filter($queued, static fn ($m) => $m instanceof PlanningModificationAppliedMessage), 'one post-commit message for the whole batch');
        self::assertCount(0, array_filter($queued, static fn ($m) => $m instanceof SendTemplatedEmailMessage || $m instanceof SendBillingEmailMessage), 'nothing is sent before the batch has committed');

        $sent = $this->drainSentMessages($transport);
        $pool = static fn (array $mails) => array_values(array_filter($mails, static fn ($m) => $m->htmlTemplate === 'emails/open_missions_available.html.twig'));

        $toRemoved = $this->emailsTo($sent, $removed->getEmail());
        self::assertCount(1, array_filter($toRemoved, static fn ($m) => $m->htmlTemplate === 'emails/planning_change_summary_instrumentist.html.twig'), 'her recap');
        $removedPool = $pool($toRemoved);
        self::assertCount(1, $removedPool);
        self::assertSame(['16/09/2026'], array_column($removedPool[0]->context['missions'], 'dateLabel'), 'offered the new mission, never the one she was removed from');

        $colleaguePool = $pool($this->emailsTo($sent, $colleague->getEmail()));
        self::assertCount(1, $colleaguePool, 'ONE pool email for the whole batch');
        self::assertSame(['15/09/2026', '16/09/2026'], array_column($colleaguePool[0]->context['missions'], 'dateLabel'));

        $conn = $this->em->getConnection();
        $correlation = $conn->fetchOne("SELECT correlation_id FROM activity_event WHERE event_type = 'PLANNING_MODIFICATION_APPLIED' AND planning_version_id = ? ORDER BY id DESC LIMIT 1", [$version->getId()]);
        $evaluation = $conn->fetchAssociative("SELECT * FROM activity_event WHERE event_type = 'OPEN_POOL_EVALUATED' AND mission_id = ?", [$mission->getId()]);
        self::assertSame($correlation, $evaluation['correlation_id'], 'same correlation from the HTTP request to the pool');
        $ep = json_decode((string) $evaluation['payload'], true);
        self::assertSame(['PLANNING_MODIFICATION', 'BATCH', 1], [$ep['cause'], $ep['mode'], $ep['excludedCount']]);
    }

    // ── D-165 — horaires modifiés et conflits d'affectation (cas Schiepers / Berger) ──

    /** @return array{0: KernelBrowser, 1: string, 2: PlanningVersion, 3: Mission, 4: Mission, 5: User} */
    private function schiepersBergerDay(MissionStatus $schiepersStatus = MissionStatus::ASSIGNED): array
    {
        $client   = $this->boot();
        $manager  = $this->createUser('ROLE_MANAGER');
        $token    = $this->login($client, $manager);
        $philippe = $this->createUser('ROLE_SURGEON');
        $philippe->setFirstname('Philippe')->setLastname('Schiepers');
        $yorick   = $this->createUser('ROLE_SURGEON');
        $yorick->setFirstname('Yorick')->setLastname('Berger');
        $francoise = $this->createUser('ROLE_INSTRUMENTIST');
        $francoise->setFirstname('Françoise')->setLastname('Detrembleur');
        $this->em->flush();
        $site    = $this->makeSite();
        $version = $this->makeVersion($site, $manager);
        // #1085 — Schiepers, Françoise, 07:45–18:00 ; #1084 — Berger, ouverte, 07:45–18:00.
        $schiepers = $this->makeMission($version, $site, $philippe, $manager, $schiepersStatus, $francoise, '07:45:00', '18:00:00');
        $berger    = $this->makeMission($version, $site, $yorick, $manager, MissionStatus::OPEN, null, '07:45:00', '18:00:00');

        return [$client, $token, $version, $schiepers, $berger, $francoise];
    }

    private function applyLines(KernelBrowser $client, string $token, PlanningVersion $version, array $lines): Response
    {
        return $this->postJson($client, $token, '/api/planning/versions/' . $version->getId() . '/apply-modifications', ['lines' => $lines]);
    }

    /** @return PlanningAlert[] */
    private function instrumentistConflictAlerts(Mission ...$missions): array
    {
        return array_values(array_filter(
            $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => array_map(fn (Mission $m) => $m->getId(), $missions)]),
            fn (PlanningAlert $a) => $a->getType() === \App\Enum\PlanningAlertType::INSTRUMENTIST_CONFLICT && $a->getResolvedAt() === null,
        ));
    }

    /** @return string[] audit event types of a mission, oldest first */
    private function auditTypes(Mission $m): array
    {
        return array_map(
            fn (AuditEvent $e) => $e->getEventType()->value,
            $this->em->getRepository(AuditEvent::class)->findBy(['mission' => $m->getId()], ['id' => 'ASC']),
        );
    }

    /**
     * Scénarios 1, 4, 6 — Philippe 07:45–14:00 et Yorick 14:45–18:00 : Françoise couvre les
     * deux, sans perdre son affectation chez Philippe, mêmes missions (ids), historique audité.
     * Yorick's line is sent FIRST on purpose: the batch must apply Philippe's shortening before
     * assigning her (formerly she was checked against Philippe's old 07:45–18:00).
     */
    public function test_d165_successive_slots_keep_both_assignments_same_missions_and_audit(): void
    {
        [$client, $token, $version, $schiepers, $berger, $francoise] = $this->schiepersBergerDay();

        $response = $this->applyLines($client, $token, $version, [
            $this->lineFor($berger, ['startTime' => '14:45', 'instrumentistId' => $francoise->getId(), 'status' => 'COVERED']),
            $this->lineFor($schiepers, ['endTime' => '14:00']),
        ]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());
        $body = json_decode($response->getContent(), true);
        self::assertSame(2, $body['updated'], json_encode($body));
        self::assertSame(0, $body['created'], 'never a delete + recreate');

        $this->em->clear();
        $schiepers = $this->em->find(Mission::class, $schiepers->getId());
        $berger    = $this->em->find(Mission::class, $berger->getId());
        self::assertSame(MissionStatus::ASSIGNED, $schiepers->getStatus());
        self::assertSame($francoise->getId(), $schiepers->getInstrumentist()?->getId(), 'Françoise stays with Philippe');
        self::assertSame('07:45–14:00', $schiepers->getStartAt()->format('H:i') . '–' . $schiepers->getEndAt()->format('H:i'));
        self::assertSame(MissionStatus::ASSIGNED, $berger->getStatus());
        self::assertSame($francoise->getId(), $berger->getInstrumentist()?->getId());
        self::assertSame('14:45–18:00', $berger->getStartAt()->format('H:i') . '–' . $berger->getEndAt()->format('H:i'));
        self::assertSame([], $this->instrumentistConflictAlerts($schiepers, $berger), 'successive slots are not a conflict');

        self::assertSame([AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY->value], $this->auditTypes($schiepers));
        self::assertSame([AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY->value, AuditEventType::MISSION_REASSIGNED_POST_DEPLOY->value], $this->auditTypes($berger),
            'schedule first, then the assignment evaluated on the new slot');
    }

    /** Scénario 2 — 07:45–14:00 et 14:00–18:00 : intervalles [début, fin) contigus, aucun conflit. */
    public function test_d165_adjacent_slots_touching_at_14_00_are_not_a_conflict(): void
    {
        [$client, $token, $version, $schiepers, $berger, $francoise] = $this->schiepersBergerDay();

        $response = $this->applyLines($client, $token, $version, [
            $this->lineFor($schiepers, ['endTime' => '14:00']),
            $this->lineFor($berger, ['startTime' => '14:00', 'instrumentistId' => $francoise->getId(), 'status' => 'COVERED']),
        ]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $this->em->clear();
        self::assertSame($francoise->getId(), $this->em->find(Mission::class, $berger->getId())->getInstrumentist()?->getId());
        self::assertSame([], $this->instrumentistConflictAlerts($schiepers, $berger));
    }

    /** Scénario 3 — 07:45–14:01 et 14:00–18:00 : chevauchement d'une minute détecté (alerte D-091, non bloquante). */
    public function test_d165_one_minute_overlap_is_detected(): void
    {
        [$client, $token, $version, $schiepers, $berger, $francoise] = $this->schiepersBergerDay();

        $response = $this->applyLines($client, $token, $version, [
            $this->lineFor($schiepers, ['endTime' => '14:01']),
            $this->lineFor($berger, ['startTime' => '14:00', 'instrumentistId' => $francoise->getId(), 'status' => 'COVERED']),
        ]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $this->em->clear();
        self::assertCount(1, $this->instrumentistConflictAlerts(
            $this->em->find(Mission::class, $schiepers->getId()), $this->em->find(Mission::class, $berger->getId()),
        ), 'a real overlap is surfaced as an INSTRUMENTIST_CONFLICT alert');
    }

    /** Scénario 7 — mission En cours : horaire prévu corrigé, statut et instrumentiste conservés. */
    public function test_d165_in_progress_mission_end_time_can_be_corrected(): void
    {
        self::mockTime('2026-09-15 10:00:00');
        [$client, $token, $version, $schiepers, $berger, $francoise] = $this->schiepersBergerDay(MissionStatus::IN_PROGRESS);

        $response = $this->applyLines($client, $token, $version, [
            $this->lineFor($schiepers, ['endTime' => '14:00']),
            $this->lineFor($berger, ['startTime' => '14:45', 'instrumentistId' => $francoise->getId(), 'status' => 'COVERED']),
        ]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        $this->em->clear();
        $schiepers = $this->em->find(Mission::class, $schiepers->getId());
        self::assertSame(MissionStatus::IN_PROGRESS, $schiepers->getStatus());
        self::assertSame($francoise->getId(), $schiepers->getInstrumentist()?->getId());
        self::assertSame('14:00', $schiepers->getEndAt()->format('H:i'));
        self::assertSame([AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY->value], $this->auditTypes($schiepers));
        self::assertSame($francoise->getId(), $this->em->find(Mission::class, $berger->getId())->getInstrumentist()?->getId());
    }

    /**
     * Scénario 7 (refus) — changer l'instrumentiste d'une mission En cours est refusé
     * explicitement (409) et le lot entier est annulé : formerly silently "unchanged".
     */
    public function test_d165_in_progress_instrumentist_change_is_refused_explicitly_and_nothing_is_kept(): void
    {
        self::mockTime('2026-09-15 10:00:00');
        [$client, $token, $version, $schiepers, $berger, $francoise] = $this->schiepersBergerDay(MissionStatus::IN_PROGRESS);

        $response = $this->applyLines($client, $token, $version, [
            $this->lineFor($berger, ['startTime' => '14:45', 'instrumentistId' => $francoise->getId(), 'status' => 'COVERED']),
            $this->lineFor($schiepers, ['instrumentistId' => null, 'status' => 'UNCOVERED']),
        ]);
        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode(), $response->getContent());
        $message = json_decode($response->getContent(), true)['error']['message'] ?? '';
        self::assertStringContainsString('« En cours »', $message);
        self::assertStringContainsString('son instrumentiste ne peut plus être modifié', $message);

        $this->em->clear();
        $schiepers = $this->em->find(Mission::class, $schiepers->getId());
        $berger    = $this->em->find(Mission::class, $berger->getId());
        self::assertSame($francoise->getId(), $schiepers->getInstrumentist()?->getId());
        self::assertSame(MissionStatus::OPEN, $berger->getStatus(), 'whole batch rolled back');
        self::assertSame('07:45', $berger->getStartAt()->format('H:i'));
    }

    private function roster(KernelBrowser $client, string $token, Mission $target, string $start, string $end, array $proposals): array
    {
        $response = $this->postJson($client, $token, '/api/planning/v2/eligible-instrumentists', [
            'siteId' => $target->getSite()->getId(), 'date' => '2026-09-15', 'startTime' => $start, 'endTime' => $end,
            'excludeMissionId' => $target->getId(), 'policy' => 'PLANNING_MODIFICATION', 'proposals' => $proposals,
        ]);
        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), $response->getContent());

        return json_decode($response->getContent(), true);
    }

    private static function candidate(array $roster, User $u): array
    {
        foreach ($roster['candidates'] as $c) {
            if ($c['id'] === $u->getId()) {
                return $c;
            }
        }
        self::fail('candidate not in roster');
    }

    /**
     * Section C/D — roster evaluated against the editor's proposed day: the conflict names
     * the responsible mission, its surgeon, its times and whether it is saved or proposed.
     */
    public function test_d165_roster_reflects_proposed_schedules_and_explains_the_conflict(): void
    {
        [$client, $token, , $schiepers, $berger, $francoise] = $this->schiepersBergerDay();

        // Saved state only: Philippe 07:45–18:00 → conflict with the saved mission.
        $c = self::candidate($this->roster($client, $token, $berger, '14:45', '18:00', []), $francoise);
        self::assertContains('SCHEDULE_CONFLICT', $c['reasons']);
        self::assertTrue($c['selectable'], 'non-blocking in Mode Modification (D-091)');
        self::assertSame($schiepers->getId(), $c['conflict']['missionId']);
        self::assertSame('Philippe Schiepers', $c['conflict']['surgeonName']);
        self::assertSame('PERSISTED', $c['conflict']['source']);
        self::assertSame('ASSIGNED', $c['conflict']['missionStatus']);
        self::assertStringStartsWith('2026-09-15T07:45', $c['conflict']['startAt']);
        self::assertStringStartsWith('2026-09-15T18:00', $c['conflict']['endAt']);

        $philippeProposed = fn (string $end) => [[
            'missionId' => $schiepers->getId(), 'instrumentistId' => $francoise->getId(), 'startTime' => '07:45', 'endTime' => $end,
            'surgeonId' => $schiepers->getSurgeon()->getId(), 'siteId' => $schiepers->getSite()->getId(), 'cancelled' => false,
        ]];

        // Scénarios 1 & 2 — Philippe proposed until 14:00: Françoise free from 14:45 and from 14:00.
        // (NO_SITE_MEMBERSHIP is informational here — the fixture has no site membership, D-101.)
        self::assertNotContains('SCHEDULE_CONFLICT', self::candidate($this->roster($client, $token, $berger, '14:45', '18:00', $philippeProposed('14:00')), $francoise)['reasons']);
        self::assertNotContains('SCHEDULE_CONFLICT', self::candidate($this->roster($client, $token, $berger, '14:00', '18:00', $philippeProposed('14:00')), $francoise)['reasons']);

        // Scénario 3 — proposed until 14:01: overlap, reported as a PROPOSED line.
        $c = self::candidate($this->roster($client, $token, $berger, '14:00', '18:00', $philippeProposed('14:01')), $francoise);
        self::assertContains('SCHEDULE_CONFLICT', $c['reasons']);
        self::assertSame('PROPOSED', $c['conflict']['source']);
        self::assertSame('Philippe Schiepers', $c['conflict']['surgeonName']);
        self::assertStringStartsWith('2026-09-15T14:01', $c['conflict']['endAt']);

        // A proposed cancellation of Philippe frees her entirely.
        $cancelled = $philippeProposed('18:00');
        $cancelled[0]['cancelled'] = true;
        self::assertNotContains('SCHEDULE_CONFLICT', self::candidate($this->roster($client, $token, $berger, '07:45', '18:00', $cancelled), $francoise)['reasons']);

        // A brand-new proposed line holding Françoise conflicts too (no mission id).
        $newLine = [['missionId' => null, 'instrumentistId' => $francoise->getId(), 'startTime' => '15:00', 'endTime' => '16:00',
            'surgeonId' => $berger->getSurgeon()->getId(), 'siteId' => $berger->getSite()->getId(), 'cancelled' => false]];
        $c = self::candidate($this->roster($client, $token, $berger, '14:45', '18:00', [...$philippeProposed('14:00'), ...$newLine]), $francoise);
        self::assertSame('PROPOSED', $c['conflict']['source']);
        self::assertNull($c['conflict']['missionId']);
        self::assertSame('Yorick Berger', $c['conflict']['surgeonName']);
    }
}
