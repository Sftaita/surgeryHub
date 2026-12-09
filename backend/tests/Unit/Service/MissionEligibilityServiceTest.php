<?php

namespace App\Tests\Unit\Service;

use App\Dto\EligibilityResult;
use App\Entity\Absence;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\User;
use App\Enum\EligibilityReason;
use App\Enum\MissionStatus;
use App\Service\MissionEligibilityService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class MissionEligibilityServiceTest extends TestCase
{
    // D-151 — "now" is frozen just before the fixture dates: a started mission is no
    // longer claimable (MISSION_ALREADY_STARTED), so the fixtures must stay in the future.
    use ClockSensitiveTrait;

    private EntityManagerInterface&MockObject $em;
    private MissionEligibilityService $service;

    private static int $nextId = 1;

    protected function setUp(): void
    {
        self::mockTime('2026-06-01 00:00:00');
        $this->em      = $this->createMock(EntityManagerInterface::class);
        $this->service = new MissionEligibilityService($this->em);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function setId(object $entity, int $id): void
    {
        $rp = new \ReflectionProperty($entity, 'id');
        $rp->setAccessible(true);
        $rp->setValue($entity, $id);
    }

    private function makeUser(bool $active = true, array $roles = ['ROLE_INSTRUMENTIST']): User
    {
        $u = new User();
        $u->setEmail('u' . self::$nextId . '@test.com');
        $u->setActive($active);
        $u->setRoles($roles);
        $this->setId($u, self::$nextId++);
        return $u;
    }

    private function makeSite(): Hospital
    {
        $s = new Hospital();
        $s->setName('Site ' . self::$nextId);
        $this->setId($s, self::$nextId++);
        return $s;
    }

    private function makeMission(
        MissionStatus $status = MissionStatus::OPEN,
        ?User $instrumentist = null,
        ?Hospital $site = null,
    ): Mission {
        $m = new Mission();
        $m->setStatus($status);
        $m->setInstrumentist($instrumentist);
        $m->setSite($site ?? $this->makeSite());
        $m->setStartAt(new \DateTimeImmutable('2026-07-15 08:00:00'));
        $m->setEndAt(new \DateTimeImmutable('2026-07-15 13:00:00'));
        $this->setId($m, self::$nextId++);
        return $m;
    }

    private function makeAbsence(User $user, string $start = '2026-07-15', string $end = '2026-07-15'): Absence
    {
        $a = new Absence();
        $a->setUser($user);
        $a->setDateStart(new \DateTimeImmutable($start));
        $a->setDateEnd(new \DateTimeImmutable($end));
        $a->setCreatedBy($user);
        $this->setId($a, self::$nextId++);
        return $a;
    }

    private function makeConflictMission(User $instrumentist, ?Mission $excludeId = null): Mission
    {
        $m = new Mission();
        $m->setStatus(MissionStatus::ASSIGNED);
        $m->setInstrumentist($instrumentist);
        $m->setStartAt(new \DateTimeImmutable('2026-07-15 09:00:00'));
        $m->setEndAt(new \DateTimeImmutable('2026-07-15 12:00:00'));
        $this->setId($m, self::$nextId++);
        return $m;
    }

    /** @return list<Mission> $count overlapping missions of an unrelated context (a real conflict). */
    private function conflictRows(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = $this->makeConflictMission($this->makeUser());
        }
        return $rows;
    }

    /**
     * Set up em->createQuery for evaluate() calls.
     * Q1 = membership count, Q2 = absence count, Q3 = conflict count.
     */
    private function setupEvaluateQueries(int $memberCount, int $absenceCount, int $conflictCount): void
    {
        $call = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$call, $memberCount, $absenceCount, $conflictCount): Query {
                $call++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getSingleScalarResult')->willReturn(match ($call) {
                    1 => $memberCount,
                    2 => $absenceCount,
                    default => 0,
                });
                // D-156 — the conflict query returns the overlapping missions themselves
                // (the multi-room exception is applied on them), not a count.
                $q->method('getResult')->willReturn($call === 3 ? $this->conflictRows($conflictCount) : []);
                return $q;
            });
    }

    // ── D-151 — a started mission can no longer be claimed (controlled clock) ──

    public function test_evaluate_refuses_a_mission_once_its_start_has_passed_by_the_clock(): void
    {
        $mission   = $this->makeMission(); // starts 2026-07-15 08:00
        $candidate = $this->makeUser();
        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 0, conflictCount: 0);

        self::mockTime('2026-07-15 07:59:00');
        self::assertNotContains(EligibilityReason::MISSION_ALREADY_STARTED, $this->service->evaluate($mission, $candidate)->reasons);

        self::mockTime('2026-07-15 08:00:00');
        self::assertContains(EligibilityReason::MISSION_ALREADY_STARTED, $this->service->evaluate($mission, $candidate)->reasons);
    }

    // ── evaluate() — single candidate ─────────────────────────────────────────

    public function test_evaluate_returns_eligible_when_all_checks_pass(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertTrue($result->eligible);
        $this->assertEmpty($result->reasons);
        $this->assertSame($candidate, $result->candidate);
    }

    public function test_evaluate_inactive_user_returns_inactive_reason(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser(active: false);

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::INACTIVE, $result->reasons);
    }

    public function test_evaluate_no_site_membership_returns_reason(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 0, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::NO_SITE_MEMBERSHIP, $result->reasons);
    }

    /**
     * RC1-C: evaluate() must bypass the site-membership check for FREELANCER candidates,
     * mirroring findEligible() and MissionVoter::isEligibleInstrumentistForOpenMission()
     * (D-057). Without this, a freelancer without a formal SiteMembership row could never
     * claim any OPEN pool mission — defeating the point of being freelance.
     */
    /** D-196 (B01-5) — a freelancer is no longer exempted: same membership query, same refusal. */
    public function test_evaluate_freelancer_without_membership_is_ineligible(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::FREELANCER);

        $this->setupEvaluateQueries(memberCount: 0, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::NO_SITE_MEMBERSHIP, $result->reasons);
    }

    public function test_evaluate_non_freelancer_without_membership_still_ineligible(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::EMPLOYEE);

        $this->setupEvaluateQueries(memberCount: 0, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::NO_SITE_MEMBERSHIP, $result->reasons);
    }

    public function test_evaluate_absent_candidate_returns_absent_reason(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 1, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::ABSENT, $result->reasons);
    }

    public function test_evaluate_conflicting_mission_returns_schedule_conflict(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 0, conflictCount: 1);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::SCHEDULE_CONFLICT, $result->reasons);
    }

    public function test_evaluate_assigned_mission_returns_already_assigned(): void
    {
        $assigned  = $this->makeUser();
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED, instrumentist: $assigned);
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::ALREADY_ASSIGNED, $result->reasons);
    }

    public function test_evaluate_non_open_mission_returns_incompatible_status(): void
    {
        $mission   = $this->makeMission(status: MissionStatus::CANCELLED);
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::INCOMPATIBLE_STATUS, $result->reasons);
    }

    public function test_evaluate_accumulates_multiple_reasons(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();

        $this->setupEvaluateQueries(memberCount: 1, absenceCount: 1, conflictCount: 1);

        $result = $this->service->evaluate($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::ABSENT, $result->reasons);
        $this->assertContains(EligibilityReason::SCHEDULE_CONFLICT, $result->reasons);
    }

    /** 3 queries (DQL; the D-151/D-152 exclusions — refusal on the mission, incompatibility with its surgeon — are one more DBAL UNION query). */
    public function test_evaluate_uses_exactly_3_db_queries(): void
    {
        $mission   = $this->makeMission();
        $candidate = $this->makeUser();

        $queryCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$queryCount): Query {
                $queryCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getSingleScalarResult')->willReturn(0);
                return $q;
            });

        $this->service->evaluate($mission, $candidate);

        $this->assertSame(3, $queryCount, 'evaluate() must run exactly 3 DQL queries.');
    }

    // ── evaluateAllCandidates() ────────────────────────────────────────────────

    public function test_evaluate_all_candidates_returns_eligible_and_ineligible(): void
    {
        $site      = $this->makeSite();
        $mission   = $this->makeMission(site: $site);
        $eligible  = $this->makeUser();
        $absent    = $this->makeUser();
        $absence   = $this->makeAbsence($absent);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $eligible, $absent, $absence): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => self::memberRows($eligible, $absent),  // Q1: candidates (D-196: with membership)
                    2 => [$absence],             // Q2: absences
                    3 => [],                     // Q3: no conflicts
                    default => [],
                });
                return $q;
            });

        $results = $this->service->evaluateAllCandidates($mission);

        $this->assertCount(2, $results);

        $eligibleResult = array_values(array_filter($results, fn ($r) => $r->candidate === $eligible))[0];
        $this->assertTrue($eligibleResult->eligible);

        $absentResult = array_values(array_filter($results, fn ($r) => $r->candidate === $absent))[0];
        $this->assertFalse($absentResult->eligible);
        $this->assertContains(EligibilityReason::ABSENT, $absentResult->reasons);
    }

    /**
     * D-102 (Lot 2) — cas Christine Vanmessem (§3 de la spec) : un instrumentiste
     * inactif du site doit rester dans la liste, marqué INACTIVE, jamais silencieusement
     * exclu de la requête Q1.
     */
    public function test_evaluate_all_candidates_includes_inactive_site_member_as_ghost(): void
    {
        $site     = $this->makeSite();
        $mission  = $this->makeMission(site: $site);
        $inactive = $this->makeUser(active: false);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $inactive): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => self::memberRows($inactive),
                    default => [],
                });
                return $q;
            });

        $results = $this->service->evaluateAllCandidates($mission);

        $this->assertCount(1, $results, 'inactive candidate must still appear in the list');
        $this->assertFalse($results[0]->eligible);
        $this->assertContains(EligibilityReason::INACTIVE, $results[0]->reasons);
    }

    /**
     * D-102 (Lot 2) — cas Sophie Collette : le résultat doit porter l'Absence réelle
     * (pas juste le code ABSENT) pour qu'une UI affiche "Absente — 01/08 → 16/08".
     */
    public function test_evaluate_all_candidates_populates_absence_detail(): void
    {
        $site    = $this->makeSite();
        $mission = $this->makeMission(site: $site, status: MissionStatus::ASSIGNED);
        $sophie  = $this->makeUser();
        $absence = $this->makeAbsence($sophie, '2026-08-01', '2026-08-16');
        $mission->setStartAt(new \DateTimeImmutable('2026-08-14 08:00:00'));
        $mission->setEndAt(new \DateTimeImmutable('2026-08-14 18:00:00'));

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $sophie, $absence): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => self::memberRows($sophie),
                    2 => [$absence],
                    default => [],
                });
                return $q;
            });

        $results = $this->service->evaluateAllCandidates($mission);

        $this->assertCount(1, $results);
        $this->assertSame($absence, $results[0]->absence);
        $this->assertSame('2026-08-01', $results[0]->absence->getDateStart()->format('Y-m-d'));
        $this->assertSame('2026-08-16', $results[0]->absence->getDateEnd()->format('Y-m-d'));
    }

    /** D-102 (Lot 2) — same for SCHEDULE_CONFLICT: the conflicting Mission is carried too. */
    public function test_evaluate_all_candidates_populates_conflicting_mission_detail(): void
    {
        $site      = $this->makeSite();
        $mission   = $this->makeMission(site: $site, status: MissionStatus::ASSIGNED);
        $candidate = $this->makeUser();
        $conflict  = $this->makeConflictMission($candidate);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $candidate, $conflict): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => self::memberRows($candidate),
                    3 => [$conflict],
                    default => [],
                });
                return $q;
            });

        $results = $this->service->evaluateAllCandidates($mission);

        $this->assertCount(1, $results);
        $this->assertSame($conflict, $results[0]->conflictingMission);
    }

    /**
     * D-196 (B01-5) — a non-affiliated instrumentist (here a FREELANCER: no exemption any more)
     * is listed, greyed with NO_SITE_MEMBERSHIP, blocking under every policy — never hidden.
     */
    public function test_evaluate_all_candidates_lists_a_non_affiliated_freelancer_with_no_site_membership(): void
    {
        $mission    = $this->makeMission(site: $this->makeSite());
        $freelancer = $this->makeUser();
        $freelancer->setEmploymentType(\App\Enum\EmploymentType::FREELANCER);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $freelancer): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn($callCount === 1 ? [['user' => $freelancer, 'membershipId' => null]] : []);
                return $q;
            });

        $results = $this->service->evaluateAllCandidates($mission);

        $this->assertCount(1, $results);
        $this->assertSame([EligibilityReason::NO_SITE_MEMBERSHIP], $results[0]->reasons);
        $this->assertFalse($results[0]->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT));
        $this->assertFalse($results[0]->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION));
    }

    /** @return list<array{user: User, membershipId: int}> evaluateAllCandidates() Q1 rows of site members */
    private static function memberRows(User ...$users): array
    {
        return array_map(static fn (User $u) => ['user' => $u, 'membershipId' => 1], $users);
    }

    public function test_evaluate_all_candidates_returns_empty_when_no_site(): void
    {
        $mission = new Mission();
        $mission->setStatus(MissionStatus::OPEN);
        $this->setId($mission, self::$nextId++);

        $this->em->expects($this->never())->method('createQuery');

        $results = $this->service->evaluateAllCandidates($mission);

        $this->assertEmpty($results);
    }

    /** 3 queries (DQL; the D-151/D-152 exclusions — refusal on the mission, incompatibility with its surgeon — are one more DBAL UNION query). */
    public function test_evaluate_all_candidates_uses_exactly_3_db_queries(): void
    {
        $site      = $this->makeSite();
        $mission   = $this->makeMission(site: $site);
        $candidate = $this->makeUser();

        $queryCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$queryCount, $candidate): Query {
                $queryCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                // Q1 must return at least one candidate so Q2 and Q3 are executed
                $q->method('getResult')->willReturn($queryCount === 1 ? self::memberRows($candidate) : []);
                return $q;
            });

        $this->service->evaluateAllCandidates($mission);

        $this->assertSame(3, $queryCount, 'evaluateAllCandidates() must run exactly 3 DQL queries.');
    }

    // ── findEligibleByMission() — H3 (D-129): per-mission candidates, same 3 queries ──

    public function test_find_eligible_by_mission_returns_eligible_users_keyed_by_mission(): void
    {
        $site      = $this->makeSite();
        $mission   = $this->makeMission(site: $site);
        $candidate = $this->makeUser();

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $candidate, $site): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => [['user' => $candidate, 'siteId' => $site->getId()]],  // Q1: candidates
                    2 => [],     // Q2: no absences
                    3 => [],     // Q3: no conflicts
                    default => [],
                });
                return $q;
            });

        $result = $this->service->findEligibleByMission([$mission]);

        $this->assertSame([$mission->getId()], array_keys($result));
        $this->assertContains($candidate, $result[$mission->getId()]);
    }

    public function test_find_eligible_by_mission_excludes_absent_candidate(): void
    {
        $site      = $this->makeSite();
        $mission   = $this->makeMission(site: $site);
        $candidate = $this->makeUser();
        $absence   = $this->makeAbsence($candidate);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $candidate, $site, $absence): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => [['user' => $candidate, 'siteId' => $site->getId()]],  // Q1: candidates
                    2 => [$absence],  // Q2: candidate is absent
                    3 => [],          // Q3: no conflicts
                    default => [],
                });
                return $q;
            });

        $result = $this->service->findEligibleByMission([$mission]);

        $this->assertArrayHasKey($mission->getId(), $result, 'every input mission is a key');
        $this->assertSame([], $result[$mission->getId()]);
    }

    public function test_find_eligible_by_mission_excludes_candidate_with_schedule_conflict(): void
    {
        $site      = $this->makeSite();
        $mission   = $this->makeMission(site: $site);
        $candidate = $this->makeUser();
        $conflict  = $this->makeConflictMission($candidate);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $candidate, $site, $conflict): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => [['user' => $candidate, 'siteId' => $site->getId()]],  // Q1: candidates
                    2 => [],           // Q2: no absences
                    3 => [$conflict],  // Q3: conflicting mission
                    default => [],
                });
                return $q;
            });

        $result = $this->service->findEligibleByMission([$mission]);

        $this->assertArrayHasKey($mission->getId(), $result, 'every input mission is a key');
        $this->assertSame([], $result[$mission->getId()]);
    }

    public function test_find_eligible_by_mission_returns_empty_for_empty_input(): void
    {
        $this->em->expects($this->never())->method('createQuery');

        $result = $this->service->findEligibleByMission([]);

        $this->assertEmpty($result);
    }

    /** 3 queries (DQL; the D-151/D-152 exclusions — refusal on the mission, incompatibility with its surgeon — are one more DBAL UNION query), whatever the number of missions. */
    public function test_find_eligible_by_mission_uses_exactly_3_db_queries_for_multiple_missions(): void
    {
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $m1        = $this->makeMission(site: $site);
        $m2        = $this->makeMission(site: $site);
        $m3        = $this->makeMission(site: $site);

        $queryCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$queryCount, $candidate, $site): Query {
                $queryCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                // Q1 must return at least one candidate so Q2 and Q3 are executed
                $q->method('getResult')->willReturn(
                    $queryCount === 1 ? [['user' => $candidate, 'siteId' => $site->getId()]] : []
                );
                return $q;
            });

        $this->service->findEligibleByMission([$m1, $m2, $m3]);

        $this->assertSame(3, $queryCount,
            'findEligibleByMission() must run exactly 3 DQL queries regardless of mission count (D-036, no N+1).'
        );
    }

    /** D-196 (B01-5) — a freelancer without membership is never solicited for the pool any more. */
    public function test_find_eligible_by_mission_freelancer_without_membership_is_excluded(): void
    {
        $site       = $this->makeSite();
        $mission    = $this->makeMission(site: $site);
        $freelancer = $this->makeUser();
        $freelancer->setEmploymentType(\App\Enum\EmploymentType::FREELANCER);

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $freelancer): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    // Q1 (JOIN on the membership): a row without a site never makes her eligible.
                    1 => [['user' => $freelancer, 'siteId' => null]],
                    2 => [],
                    3 => [],
                    default => [],
                });
                return $q;
            });

        $result = $this->service->findEligibleByMission([$mission]);

        $this->assertNotContains($freelancer, $result[$mission->getId()]);
    }

    public function test_find_eligible_by_mission_isolates_candidates_per_mission(): void
    {
        // Same site, two missions: the candidate has a conflict only with m2's slot.
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $m1        = $this->makeMission(site: $site);
        $m2        = $this->makeMission(site: $site);
        $m2->setStartAt(new \DateTimeImmutable('2026-07-16 08:00:00'));
        $m2->setEndAt(new \DateTimeImmutable('2026-07-16 13:00:00'));
        $conflict = $this->makeConflictMission($candidate);
        $conflict->setStartAt(new \DateTimeImmutable('2026-07-16 09:00:00'));
        $conflict->setEndAt(new \DateTimeImmutable('2026-07-16 12:00:00'));

        $callCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$callCount, $candidate, $site, $conflict): Query {
                $callCount++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match ($callCount) {
                    1 => [['user' => $candidate, 'siteId' => $site->getId()]],
                    3 => [$conflict],
                    default => [],
                });
                return $q;
            });

        $result = $this->service->findEligibleByMission([$m1, $m2]);

        $this->assertContains($candidate, $result[$m1->getId()], 'eligible for the mission she is free for');
        $this->assertSame([], $result[$m2->getId()], 'not offered the mission she has a conflict with');
    }

    public function test_find_eligible_by_mission_returns_an_empty_list_for_a_mission_that_is_no_longer_open(): void
    {
        $assigned = $this->makeMission(status: MissionStatus::ASSIGNED, instrumentist: $this->makeUser());
        $this->em->expects($this->never())->method('createQuery');

        $result = $this->service->findEligibleByMission([$assigned]);

        $this->assertSame([$assigned->getId() => []], $result);
    }

    // ── evaluateForReassignment() — D-101, single canonical source of truth ────
    //
    // D-196 — 3 queries like evaluate(): membership (now required of everyone, managers'
    // assignments included — amends D-101), absence, conflict.

    /** Set up em->createQuery for evaluateForReassignment() calls: Q1 = membership, Q2 = absence, Q3 = conflict. */
    private function setupReassignmentQueries(int $absenceCount, int $conflictCount, int $memberCount = 1): void
    {
        $call = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function () use (&$call, $absenceCount, $conflictCount, $memberCount): Query {
                $call++;
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getSingleScalarResult')->willReturn(match ($call) {
                    1 => $memberCount,
                    2 => $absenceCount,
                    default => 0,
                });
                $q->method('getResult')->willReturn($call === 3 ? $this->conflictRows($conflictCount) : []);
                return $q;
            });
    }

    public function test_evaluate_for_reassignment_returns_eligible_when_all_checks_pass(): void
    {
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED, instrumentist: $this->makeUser());
        $candidate = $this->makeUser();

        $this->setupReassignmentQueries(absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertTrue($result->eligible);
    }

    /**
     * D-101 — cas Sophie Collette : evaluateForReassignment() ne doit JAMAIS ignorer une
     * absence sous prétexte que la mission est déjà ASSIGNED (contrairement à evaluate(),
     * qui est réservé au flux claim() sur mission OPEN).
     */
    public function test_evaluate_for_reassignment_absent_candidate_returns_absent_reason(): void
    {
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED);
        $candidate = $this->makeUser();

        $this->setupReassignmentQueries(absenceCount: 1, conflictCount: 0);

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::ABSENT, $result->reasons);
    }

    public function test_evaluate_for_reassignment_conflicting_candidate_returns_schedule_conflict(): void
    {
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED);
        $candidate = $this->makeUser();

        $this->setupReassignmentQueries(absenceCount: 0, conflictCount: 1);

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::SCHEDULE_CONFLICT, $result->reasons);
    }

    public function test_evaluate_for_reassignment_does_not_flag_already_assigned_or_incompatible_status(): void
    {
        $existing  = $this->makeUser();
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED, instrumentist: $existing);
        $candidate = $this->makeUser();

        $this->setupReassignmentQueries(absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertTrue($result->eligible, 'reassignment onto a non-OPEN, already-assigned mission is the normal case');
        $this->assertNotContains(EligibilityReason::ALREADY_ASSIGNED, $result->reasons);
        $this->assertNotContains(EligibilityReason::INCOMPATIBLE_STATUS, $result->reasons);
    }

    /**
     * D-196 (B01-5) — the carve-out of D-101 is gone: a manager's assignment of a
     * non-affiliated instrumentist (employee or freelancer alike) is refused.
     */
    public function test_evaluate_for_reassignment_requires_site_membership_of_everyone(): void
    {
        foreach ([\App\Enum\EmploymentType::EMPLOYEE, \App\Enum\EmploymentType::FREELANCER] as $type) {
            $this->setUp();
            $mission   = $this->makeMission(status: MissionStatus::ASSIGNED);
            $candidate = $this->makeUser();
            $candidate->setEmploymentType($type);

            $this->setupReassignmentQueries(absenceCount: 0, conflictCount: 0, memberCount: 0);

            $result = $this->service->evaluateForReassignment($mission, $candidate);

            $this->assertSame([EligibilityReason::NO_SITE_MEMBERSHIP], $result->reasons, $type->value);
        }
    }

    /**
     * D-196 (B01-1) — an administrative correction of a mission already over is never blocked
     * retroactively by today's affiliations: no membership query for it at all.
     */
    public function test_evaluate_for_reassignment_does_not_apply_membership_to_a_mission_already_over(): void
    {
        $mission = $this->makeMission(status: MissionStatus::VALIDATED);
        $mission->setStartAt(new \DateTimeImmutable('2026-05-10 08:00:00')); // clock: 2026-06-01
        $mission->setEndAt(new \DateTimeImmutable('2026-05-10 13:00:00'));
        $candidate = $this->makeUser();

        $queryCount = 0;
        $this->em->method('createQuery')
            ->willReturnCallback(function (string $dql) use (&$queryCount): Query {
                $queryCount++;
                self::assertStringNotContainsString('SiteMembership', $dql);
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getSingleScalarResult')->willReturn(0);
                $q->method('getResult')->willReturn([]);
                return $q;
            });

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertTrue($result->eligible);
        $this->assertSame(2, $queryCount, 'absence + conflict only');
    }

    public function test_evaluate_for_reassignment_inactive_candidate_returns_inactive_reason(): void
    {
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED);
        $candidate = $this->makeUser(active: false);

        $this->setupReassignmentQueries(absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertFalse($result->eligible);
        $this->assertContains(EligibilityReason::INACTIVE, $result->reasons);
    }

    /** Adjacent slots (end-exclusive) must never be reported as a conflict. */
    public function test_evaluate_for_reassignment_adjacent_slots_are_not_a_conflict(): void
    {
        $mission   = $this->makeMission(status: MissionStatus::ASSIGNED);
        $candidate = $this->makeUser();

        // conflictCount=0 simulates the real DQL (m.startAt < :endAt AND m.endAt > :startAt)
        // correctly excluding a mission ending exactly when this one starts (08:00–10:00 vs
        // 10:00–12:00) — the query itself is exercised end-to-end in the functional test.
        $this->setupReassignmentQueries(absenceCount: 0, conflictCount: 0);

        $result = $this->service->evaluateForReassignment($mission, $candidate);

        $this->assertTrue($result->eligible);
    }

    public function test_evaluate_for_reassignment_excludes_own_mission_id_by_default(): void
    {
        $instrumentist = $this->makeUser();
        $mission       = $this->makeMission(status: MissionStatus::ASSIGNED, instrumentist: $instrumentist);

        $excludedId = null;
        $this->em->method('createQuery')
            ->willReturnCallback(function (string $dql) use (&$excludedId, $mission): Query {
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnCallback(function (string $name, $value) use (&$excludedId, $q) {
                    if ($name === 'excluded') {
                        $excludedId = $value;
                    }
                    return $q;
                });
                $q->method('getSingleScalarResult')->willReturn(1);
                $q->method('getResult')->willReturn([]);
                return $q;
            });

        $this->service->evaluateForReassignment($mission, $instrumentist);

        $this->assertSame([$mission->getId()], $excludedId, 'a mission must never conflict against itself');
    }

    // ── EligibilityResult::selectableUnder() — D-102 (Lot 2) ────────────────────

    public function test_selectable_under_strict_assignment_blocks_absent(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), [EligibilityReason::ABSENT]);

        $this->assertFalse($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT));
    }

    public function test_selectable_under_planning_modification_blocks_absent(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), [EligibilityReason::ABSENT]);

        $this->assertFalse($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION));
    }

    public function test_selectable_under_planning_modification_blocks_inactive(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), [EligibilityReason::INACTIVE]);

        $this->assertFalse($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION));
    }

    /**
     * D-101/D-102 — the whole point of the PLANNING_MODIFICATION policy: a
     * SCHEDULE_CONFLICT-only candidate stays selectable (D-091/D-052), even though the
     * raw $eligible fact is false.
     */
    /** D-196 Révision 1 — a schedule conflict blocks under PLANNING_MODIFICATION too (revises D-091). */
    public function test_selectable_under_planning_modification_blocks_schedule_conflict(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), [EligibilityReason::SCHEDULE_CONFLICT]);

        $this->assertFalse($result->eligible, 'raw eligibility is still false — reasons[] is never hidden');
        $this->assertFalse($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION));
    }

    /** D-196 Révision 1 — the two policies block exactly the same reasons now. */
    public function test_both_policies_block_the_same_reasons(): void
    {
        $this->assertEqualsCanonicalizing(
            array_map(static fn ($r) => $r->value, \App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT->blockingReasons()),
            array_map(static fn ($r) => $r->value, \App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION->blockingReasons()),
        );
    }

    public function test_selectable_under_strict_assignment_blocks_schedule_conflict(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), [EligibilityReason::SCHEDULE_CONFLICT]);

        $this->assertFalse($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT));
    }

    public function test_selectable_true_when_no_reasons(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), []);

        $this->assertTrue($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT));
        $this->assertTrue($result->selectableUnder(\App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION));
    }

    // ── serializeCandidate() — D-102 (Lot 2) ─────────────────────────────────────

    public function test_serialize_candidate_includes_unavailability_detail_for_absent(): void
    {
        $user = $this->makeUser();
        $user->setFirstname('Sophie');
        $user->setLastname('Collette');
        $absence = $this->makeAbsence($user, '2026-08-01', '2026-08-16');
        $result  = new \App\Dto\EligibilityResult($user, [EligibilityReason::ABSENT], $absence, null);

        $entry = $this->service->serializeCandidate($result, \App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);

        $this->assertSame('Sophie Collette', $entry['name']);
        $this->assertFalse($entry['eligible']);
        $this->assertFalse($entry['selectable']);
        $this->assertSame(['ABSENT'], $entry['reasons']);
        $this->assertSame(['type' => 'ABSENCE', 'dateStart' => '2026-08-01', 'dateEnd' => '2026-08-16'], $entry['unavailability']);
        $this->assertNull($entry['conflict']);
    }

    public function test_serialize_candidate_schedule_conflict_not_selectable_under_planning_modification(): void
    {
        $user     = $this->makeUser();
        $conflict = $this->makeConflictMission($user);
        $result   = new \App\Dto\EligibilityResult($user, [EligibilityReason::SCHEDULE_CONFLICT], null, $conflict);

        $entry = $this->service->serializeCandidate($result, \App\Enum\EligibilityEnforcementPolicy::PLANNING_MODIFICATION);

        $this->assertFalse($entry['eligible']);
        $this->assertFalse($entry['selectable'], 'D-196 Révision 1 — PLANNING_MODIFICATION blocks SCHEDULE_CONFLICT');
        $this->assertSame('AFFILIATED_UNAVAILABLE', $entry['pickerGroup'], 'affiliation unknown here (null): never the non-affiliated group');
        $this->assertNull($entry['affiliated']);
        $this->assertSame(['SCHEDULE_CONFLICT'], $entry['reasons']);
        $this->assertNotNull($entry['conflict']);
        $this->assertSame($conflict->getId(), $entry['conflict']['missionId']);
    }

    public function test_serialize_candidate_eligible_candidate_has_no_detail(): void
    {
        $result = new \App\Dto\EligibilityResult($this->makeUser(), []);

        $entry = $this->service->serializeCandidate($result, \App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);

        $this->assertTrue($entry['eligible']);
        $this->assertTrue($entry['selectable']);
        $this->assertSame('AVAILABLE', $entry['pickerGroup']);
        $this->assertSame(['ASSIGN'], $entry['allowedActions']);
        $this->assertSame([], $entry['reasons']);
        $this->assertNull($entry['unavailability']);
        $this->assertNull($entry['conflict']);
    }

    /** D-196 — a non-affiliated person is never selectable, whatever the reasons reported. */
    public function test_serialize_candidate_not_affiliated_is_its_own_group_and_never_selectable(): void
    {
        $entry = $this->service->serializeCandidate(
            new \App\Dto\EligibilityResult($this->makeUser(), [], null, null, null, false),
            \App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        );

        $this->assertFalse($entry['selectable']);
        $this->assertFalse($entry['affiliated']);
        $this->assertSame('NOT_AFFILIATED', $entry['pickerGroup']);
        $this->assertSame([], $entry['allowedActions']);
    }

    /** D-196 (B01-1) — a slot already over: the non-affiliated person is offered as an administrative correction only. */
    public function test_serialize_candidate_not_affiliated_on_a_past_slot_is_an_administrative_correction(): void
    {
        $entry = $this->service->serializeCandidate(
            new \App\Dto\EligibilityResult($this->makeUser(), [], null, null, null, false, true),
            \App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        );
        $this->assertTrue($entry['selectable']);
        $this->assertSame('NOT_AFFILIATED', $entry['pickerGroup']);
        $this->assertSame(['ASSIGN_ADMINISTRATIVE_CORRECTION'], $entry['allowedActions']);

        // …never when another reason blocks (a conflict stays a conflict, past or not).
        $blocked = $this->service->serializeCandidate(
            new \App\Dto\EligibilityResult($this->makeUser(), [EligibilityReason::SCHEDULE_CONFLICT], null, null, null, false, true),
            \App\Enum\EligibilityEnforcementPolicy::STRICT_ASSIGNMENT,
        );
        $this->assertFalse($blocked['selectable']);
        $this->assertSame([], $blocked['allowedActions']);
    }

    // ── evaluateRoster() — D-102 (Lot 2), Preview Editor missionless slots ───────

    /**
     * evaluateRoster()'s Q2 (membership) is conditional — skipped entirely when every
     * candidate is FREELANCER — so mapping by call-count would misalign; branch on DQL
     * content instead (same pattern already used across this file's other query-content
     * mocks and the PlanningGeneratorServiceV2 test suites).
     */
    private function setupRosterQueries(array $roster, array $absenceRows, array $conflictRows, array $membershipRows = []): void
    {
        $this->em->method('createQuery')
            ->willReturnCallback(function (string $dql) use ($roster, $absenceRows, $conflictRows, $membershipRows): Query {
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnSelf();
                $q->method('getResult')->willReturn(match (true) {
                    str_contains($dql, 'FROM App\Entity\User u') => $roster,
                    str_contains($dql, 'SiteMembership sm') => $membershipRows,
                    str_contains($dql, 'FROM App\Entity\Absence a') => $absenceRows,
                    str_contains($dql, 'FROM App\Entity\Mission m') => $conflictRows,
                    default => [],
                });
                return $q;
            });
    }

    public function test_evaluate_roster_absent_candidate_is_flagged(): void
    {
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::FREELANCER); // skip membership query content
        $absence   = $this->makeAbsence($candidate, '2026-08-01', '2026-08-16');

        $this->setupRosterQueries([$candidate], [$absence], []);

        $results = $this->service->evaluateRoster(
            $site,
            new \DateTimeImmutable('2026-08-14 08:00:00'),
            new \DateTimeImmutable('2026-08-14 18:00:00'),
        );

        $this->assertCount(1, $results);
        $this->assertContains(EligibilityReason::ABSENT, $results[0]->reasons);
    }

    public function test_evaluate_roster_non_freelancer_without_membership_flagged_no_site_membership(): void
    {
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::EMPLOYEE);

        $this->setupRosterQueries([$candidate], [], [], []);

        $results = $this->service->evaluateRoster(
            $site,
            new \DateTimeImmutable('2026-08-14 08:00:00'),
            new \DateTimeImmutable('2026-08-14 18:00:00'),
        );

        $this->assertCount(1, $results);
        $this->assertContains(EligibilityReason::NO_SITE_MEMBERSHIP, $results[0]->reasons);
    }

    /** D-196 (B01-5) — no freelancer exemption in the roster either. */
    public function test_evaluate_roster_freelancer_without_membership_is_flagged(): void
    {
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::FREELANCER);

        $this->setupRosterQueries([$candidate], [], []);

        $results = $this->service->evaluateRoster(
            $site,
            new \DateTimeImmutable('2026-08-14 08:00:00'),
            new \DateTimeImmutable('2026-08-14 18:00:00'),
        );

        $this->assertCount(1, $results);
        $this->assertFalse($results[0]->eligible);
        $this->assertSame([EligibilityReason::NO_SITE_MEMBERSHIP], $results[0]->reasons);
    }

    public function test_evaluate_roster_no_site_given_skips_membership_check(): void
    {
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::EMPLOYEE);

        $this->setupRosterQueries([$candidate], [], []);

        $results = $this->service->evaluateRoster(
            null,
            new \DateTimeImmutable('2026-08-14 08:00:00'),
            new \DateTimeImmutable('2026-08-14 18:00:00'),
        );

        $this->assertTrue($results[0]->eligible);
    }

    public function test_evaluate_roster_conflicting_candidate_is_flagged(): void
    {
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::FREELANCER);
        $conflict  = $this->makeConflictMission($candidate);

        $this->setupRosterQueries([$candidate], [], [$conflict]);

        $results = $this->service->evaluateRoster(
            $site,
            new \DateTimeImmutable('2026-07-15 08:00:00'),
            new \DateTimeImmutable('2026-07-15 13:00:00'),
        );

        $this->assertContains(EligibilityReason::SCHEDULE_CONFLICT, $results[0]->reasons);
    }

    public function test_evaluate_roster_excludes_own_mission_id(): void
    {
        $site      = $this->makeSite();
        $candidate = $this->makeUser();
        $candidate->setEmploymentType(\App\Enum\EmploymentType::FREELANCER);

        $excludedId = null;
        $this->em->method('createQuery')
            ->willReturnCallback(function (string $dql) use (&$excludedId, $candidate): Query {
                $q = $this->createMock(Query::class);
                $q->method('setParameter')->willReturnCallback(function (string $name, $value) use (&$excludedId, $q) {
                    if ($name === 'excluded') {
                        $excludedId = $value;
                    }
                    return $q;
                });
                $q->method('getResult')->willReturnCallback(fn () => str_contains($dql, 'App\Entity\User u') ? [$candidate] : []);
                return $q;
            });

        $this->service->evaluateRoster(
            $site,
            new \DateTimeImmutable('2026-08-14 08:00:00'),
            new \DateTimeImmutable('2026-08-14 18:00:00'),
            42,
        );

        $this->assertSame([42], $excludedId);
    }
}
