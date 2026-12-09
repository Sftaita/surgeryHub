<?php

namespace App\Tests\Functional;

use App\Entity\AuditEvent;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningAlert;
use App\Entity\PlanningVersion;
use App\Entity\SiteMembership;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\EmploymentType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningAlertType;
use App\Enum\PlanningVersionStatus;
use App\Enum\SchedulePrecision;
use App\Exception\InstrumentistIneligibleException;
use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\MissionEligibilityService;
use App\Service\MissionPostDeployService;
use App\Service\PlanningDraftRevalidationService;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * D-196 — Batch 01: one affiliation rule for everyone, global availability, every path.
 * Real HTTP + real MySQL. The concurrency half (two real connections) lives in
 * tests/Integration/InstrumentistScheduleConcurrencyTest.php.
 */
final class InstrumentistAssignmentSafetyD196Test extends WebTestCase
{
    use LivingPlanningFixturesTrait {
        tearDown as fixturesTearDown;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
    }

    protected function tearDown(): void
    {
        // Suspension / affiliation removal write user_audit_event rows (actor or target = ours).
        if (isset($this->em) && $this->fx['users'] !== []) {
            $ids = implode(',', array_map('intval', $this->fx['users']));
            $this->em->getConnection()->executeStatement("DELETE FROM user_audit_event WHERE actor_id IN ($ids) OR target_user_id IN ($ids)");
        }
        $this->fixturesTearDown();
    }

    // ── Fixtures ─────────────────────────────────────────────────────────────

    private function affiliate(User $user, Hospital $site): SiteMembership
    {
        $m = new SiteMembership();
        $m->setUser($this->ref($user))->setSite($this->ref($site))->setSiteRole('INSTRUMENTIST');
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    private function instrumentist(EmploymentType $type, Hospital ...$sites): User
    {
        $u = $this->makeUser('ROLE_INSTRUMENTIST', 'Inst', $type->value, $type);
        foreach ($sites as $site) {
            $this->affiliate($u, $site);
        }

        return $u;
    }

    private function mission(Hospital $site, User $surgeon, ?User $instrumentist, MissionStatus $status, \DateTimeImmutable $day, string $from, string $to, ?PlanningVersion $version = null): Mission
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $m = new Mission();
        $m->setSite($this->ref($site))
            ->setSurgeon($this->ref($surgeon))
            ->setInstrumentist($instrumentist !== null ? $this->ref($instrumentist) : null)
            ->setType(MissionType::BLOCK)
            ->setSchedulePrecision(SchedulePrecision::EXACT)
            ->setStatus($status)
            ->setCreatedBy($this->ref($surgeon))
            ->setStartAt(new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $from, $tz))
            ->setEndAt(new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $to, $tz))
            ->setPlanningVersion($version !== null ? $this->ref($version) : null);
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    private function version(User $manager, Hospital $site): PlanningVersion
    {
        $v = new PlanningVersion();
        $v->setSite($this->ref($site));
        $v->setPeriodStart(new \DateTimeImmutable(sprintf('%04d-%02d-01', self::testYear(), self::testMonth())));
        $v->setPeriodEnd((new \DateTimeImmutable(sprintf('%04d-%02d-01', self::testYear(), self::testMonth())))->modify('last day of this month'));
        $v->setGeneratedBy($this->ref($manager));
        $v->setStatus(PlanningVersionStatus::DRAFT);
        $v->setVersionNumber(random_int(100, 999));
        $this->em->persist($v);
        $this->em->flush();

        return $v;
    }

    private function postDeploy(): MissionPostDeployService
    {
        return static::getContainer()->get(MissionPostDeployService::class);
    }

    private function eligibility(): MissionEligibilityService
    {
        return static::getContainer()->get(MissionEligibilityService::class);
    }

    private function freshMission(int $id): Mission
    {
        $this->em->clear();

        return $this->em->find(Mission::class, $id);
    }

    /** @return array{0: KernelBrowser, 1: string, 2: User, 3: Hospital, 4: Hospital, 5: User, 6: \DateTimeImmutable} */
    private function world(): array
    {
        $client  = $this->boot();
        $manager = $this->makeUser('ROLE_MANAGER');
        $token   = $this->login($client, $manager);

        return [$client, $token, $manager, $this->makeSite(), $this->makeSite(), $this->makeUser('ROLE_SURGEON'), $this->firstMonday()->modify('+1 day')];
    }

    // ── B01-4 — global availability ──────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_overlapping_missions_on_two_sites_the_second_claim_is_refused(): void
    {
        [$client, , , $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $xToken = $this->login($client, $x);
        $m1 = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');
        $m2 = $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), null, MissionStatus::OPEN, $day, '12:00', '16:00');

        self::assertSame(200, $this->api($client, $xToken, 'POST', "/api/missions/{$m1->getId()}/claim")->getStatusCode());

        $res = $this->api($client, $xToken, 'POST', "/api/missions/{$m2->getId()}/claim");
        self::assertSame(409, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame('MISSION_CLAIM_INELIGIBLE', $this->body($res)['error']['code'] ?? null);
        self::assertSame(MissionStatus::OPEN, $this->freshMission($m2->getId())->getStatus());
    }

    public function test_missions_of_two_planning_versions_conflict_for_a_manager_assignment(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '13:00', $this->version($manager, $siteA));
        $target = $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), null, MissionStatus::OPEN, $day, '09:00', '11:00', $this->version($manager, $siteB));

        try {
            $this->postDeploy()->assign($this->freshMission($target->getId()), $this->em->find(User::class, $manager->getId()), $x->getId());
            self::fail('An overlapping engagement in another planning version must block the assignment.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertNull($this->freshMission($target->getId())->getInstrumentist());
    }

    public function test_a_future_schedule_change_creating_a_conflict_is_refused_and_nothing_changes(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '12:00');
        $moved = $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '13:00', '17:00');

        $tz = new \DateTimeZone('Europe/Brussels');
        try {
            $this->postDeploy()->updateSchedule(
                $this->freshMission($moved->getId()), $this->em->find(User::class, $manager->getId()),
                new \DateTimeImmutable($day->format('Y-m-d') . ' 11:00', $tz), null, null, null, false,
            );
            self::fail('Moving it over her other mission must be refused (B01-1).');
        } catch (InstrumentistIneligibleException $e) {
            self::assertContains(EligibilityReason::SCHEDULE_CONFLICT, $e->getReasons());
        }
        self::assertSame('13:00', $this->freshMission($moved->getId())->getStartAt()->setTimezone($tz)->format('H:i'));
    }

    public function test_an_open_mission_without_instrumentist_blocks_nobody(): void
    {
        [$client, , , $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $this->mission($siteA, $this->makeUser('ROLE_SURGEON'), null, MissionStatus::OPEN, $day, '08:00', '13:00');
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');

        $res = $this->api($client, $this->login($client, $x), 'POST', "/api/missions/{$m->getId()}/claim");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    }

    // ── B01-5 — affiliation, the same for everyone ───────────────────────────

    #[WithoutErrorHandler]
    public function test_a_non_affiliated_employee_is_refused_on_every_path(): void
    {
        $this->assertRefusedEverywhere(EmploymentType::EMPLOYEE);
    }

    #[WithoutErrorHandler]
    public function test_a_non_affiliated_freelancer_is_refused_on_every_path(): void
    {
        $this->assertRefusedEverywhere(EmploymentType::FREELANCER);
    }

    #[WithoutErrorHandler]
    public function test_an_affiliated_freelancer_claims_like_an_affiliated_employee(): void
    {
        [$client, , , $siteA, , $surgeon, $day] = $this->world();
        $freelancer = $this->instrumentist(EmploymentType::FREELANCER, $siteA);
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');

        $res = $this->api($client, $this->login($client, $freelancer), 'POST', "/api/missions/{$m->getId()}/claim");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    }

    private function assertRefusedEverywhere(EmploymentType $type): void
    {
        [$client, $token, $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $outsider = $this->instrumentist($type, $siteB); // affiliated elsewhere only
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');

        // claim (self-service)
        $res = $this->api($client, $this->login($client, $outsider), 'POST', "/api/missions/{$m->getId()}/claim");
        self::assertSame(409, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame('MISSION_CLAIM_INELIGIBLE', $this->body($res)['error']['code'] ?? null);
        // offers list
        $res = $this->api($client, $this->login($client, $outsider), 'GET', '/api/missions?eligibleToMe=true&limit=100');
        self::assertNotContains($m->getId(), array_map('intval', array_column($this->body($res)['items'] ?? [], 'id')));
        // pool solicitation
        self::assertNotContains($outsider->getId(), array_map(
            static fn (User $u) => $u->getId(),
            $this->eligibility()->findEligibleByMission([$this->freshMission($m->getId())])[$m->getId()],
        ));
        // manager assignment of a published mission
        try {
            $this->postDeploy()->assign($this->freshMission($m->getId()), $this->em->find(User::class, $manager->getId()), $outsider->getId());
            self::fail('A manager may no longer assign outside the affiliations (D-196).');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::NO_SITE_MEMBERSHIP], $e->getReasons());
        }
        // nominative offer
        $res = $this->api($client, $token, 'POST', "/api/missions/{$m->getId()}/publish", ['scope' => 'TARGETED', 'targetUserId' => $outsider->getId()]);
        self::assertSame(409, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame(MissionStatus::OPEN, $this->freshMission($m->getId())->getStatus());
        self::assertNull($this->freshMission($m->getId())->getInstrumentist());
    }

    public function test_the_manager_picker_lists_a_non_affiliated_person_greyed_with_the_reason(): void
    {
        [$client, $token, , $siteA, $siteB, $surgeon, $day] = $this->world();
        $member   = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $outsider = $this->instrumentist(EmploymentType::FREELANCER, $siteB);
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');

        $res = $this->api($client, $token, 'GET', "/api/missions/{$m->getId()}/eligible-instrumentists");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $byId = array_column($this->body($res)['candidates'], null, 'id');

        self::assertTrue($byId[$member->getId()]['selectable']);
        self::assertFalse($byId[$outsider->getId()]['selectable']);
        self::assertSame(['NO_SITE_MEMBERSHIP'], $byId[$outsider->getId()]['reasons']);
    }

    public function test_an_inactive_instrumentist_is_refused(): void
    {
        [, , $manager, $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $x->setActive(false);
        $this->em->flush();
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');

        $this->expectException(InstrumentistIneligibleException::class);
        $this->postDeploy()->assign($this->freshMission($m->getId()), $this->em->find(User::class, $manager->getId()), $x->getId());
    }

    public function test_an_administrative_correction_of_a_past_mission_ignores_todays_affiliations(): void
    {
        [, , , $siteA, $siteB, $surgeon] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteB);
        $past = $this->mission($siteA, $surgeon, null, MissionStatus::VALIDATED, new \DateTimeImmutable('-20 days'), '08:00', '12:00');

        $result = $this->eligibility()->evaluateForReassignment($this->freshMission($past->getId()), $this->em->find(User::class, $x->getId()));

        self::assertNotContains(EligibilityReason::NO_SITE_MEMBERSHIP, $result->reasons, 'B01-1');
    }

    // ── B01-2 — removal of an affiliation / suspension ───────────────────────

    #[WithoutErrorHandler]
    public function test_removing_an_affiliation_alerts_the_manager_cancels_nothing_and_refuses_new_assignments(): void
    {
        [$client, $token, $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteB);
        $membership = $this->affiliate($x, $siteA);
        $engaged = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '13:00');
        $elsewhere = $this->mission($siteB, $surgeon, $x, MissionStatus::ASSIGNED, $day->modify('+1 day'), '08:00', '13:00');

        $this->em->clear(); // the request reloads her memberships
        $res = $this->api($client, $token, 'DELETE', "/api/instrumentists/{$x->getId()}/site-memberships/{$membership->getId()}");
        self::assertContains($res->getStatusCode(), [200, 204], (string) $res->getContent());

        $this->em->clear();
        $alerts = $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $engaged->getId(), 'type' => PlanningAlertType::SITE_AFFILIATION_REMOVED]);
        self::assertCount(1, $alerts);
        self::assertSame([], $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $elsewhere->getId()]), 'only the site she left');
        $kept = $this->em->find(Mission::class, $engaged->getId());
        self::assertSame(MissionStatus::ASSIGNED, $kept->getStatus(), 'never cancelled automatically');
        self::assertSame($x->getId(), $kept->getInstrumentist()?->getId());

        $new = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day->modify('+2 days'), '08:00', '13:00');
        try {
            $this->postDeploy()->assign($this->freshMission($new->getId()), $this->em->find(User::class, $manager->getId()), $x->getId());
            self::fail('No new assignment on the site she left.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::NO_SITE_MEMBERSHIP], $e->getReasons());
        }
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM site_membership WHERE user_id = ? AND site_id = ?', [$x->getId(), $siteA->getId()]), 'never re-created');
    }

    public function test_suspending_an_instrumentist_alerts_on_her_future_engagements(): void
    {
        [$client, $token, , $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $engaged = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '13:00');

        $res = $this->api($client, $token, 'POST', "/api/instrumentists/{$x->getId()}/suspend");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());

        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(PlanningAlert::class)->findBy(['mission' => $engaged->getId(), 'type' => PlanningAlertType::INSTRUMENTIST_INACTIVE]));
        self::assertSame(MissionStatus::ASSIGNED, $this->em->find(Mission::class, $engaged->getId())->getStatus());
    }

    // ── B01-3 — declared mission revealing a conflict ────────────────────────

    #[WithoutErrorHandler]
    public function test_a_declared_mission_in_conflict_is_recorded_shown_at_approval_and_approvable(): void
    {
        [$client, $token, , $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $busy = $this->mission($siteA, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '08:00', '13:00');

        $res = $this->api($client, $this->login($client, $x), 'POST', '/api/missions/declare', [
            'siteId' => $siteA->getId(), 'type' => 'BLOCK', 'schedulePrecision' => 'EXACT',
            'startAt' => $this->at($day, '10:00'), 'endAt' => $this->at($day, '14:00'),
            'surgeonUserId' => $surgeon->getId(), 'comment' => 'Urgence',
        ]);
        self::assertSame(201, $res->getStatusCode(), 'never refused: ' . $res->getContent());
        $declaredId = (int) $this->body($res)['id'];

        $detail = $this->body($this->api($client, $token, 'GET', "/api/missions/{$declaredId}"));
        self::assertSame('DECLARED', $detail['status']);
        self::assertContains('SCHEDULE_CONFLICT', $detail['declarationReview']['reasons']);
        self::assertSame($busy->getId(), $detail['declarationReview']['conflicts'][0]['missionId']);

        $res = $this->api($client, $token, 'POST', "/api/missions/{$declaredId}/approve-declared");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame('ASSIGNED', $this->body($res)['status']);

        $this->em->clear();
        $audit = $this->em->getRepository(AuditEvent::class)->findOneBy(['mission' => $declaredId, 'eventType' => AuditEventType::MISSION_DECLARED_APPROVED]);
        self::assertContains('SCHEDULE_CONFLICT', $audit->getPayload()['approvedDespite']['reasons'] ?? []);
    }

    // ── Deployment ───────────────────────────────────────────────────────────

    public function test_a_draft_whose_instrumentist_is_not_affiliated_blocks_the_deploy(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::FREELANCER, $siteB);
        $version = $this->version($manager, $siteA);
        $this->mission($siteA, $surgeon, $x, MissionStatus::DRAFT, $day, '08:00', '13:00', $version);

        $this->em->clear();
        $conflicts = static::getContainer()->get(PlanningDraftRevalidationService::class)
            ->revalidate($this->em->find(PlanningVersion::class, $version->getId()))['blockingConflicts'];

        self::assertSame(['NOT_AFFILIATED'], array_column($conflicts, 'type'));
    }

    // ── D-196 revision of D-091 (2026-12-08) — future conflicts block everywhere ──

    private function conflictAlertsOn(int ...$missionIds): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM planning_alert WHERE type = ? AND status IN (?, ?) AND mission_id IN (' . implode(',', array_map('intval', $missionIds)) . ')',
            [PlanningAlertType::INSTRUMENTIST_CONFLICT->value, 'OPEN', 'ACKNOWLEDGED'],
        );
    }

    private function changeTimes(Mission $mission, User $manager, \DateTimeImmutable $day, ?string $from, ?string $to, EligibilityEnforcementPolicy $policy): void
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $this->postDeploy()->updateSchedule(
            $this->freshMission($mission->getId()), $this->em->find(User::class, $manager->getId()),
            $from !== null ? new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $from, $tz) : null,
            $to !== null ? new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $to, $tz) : null,
            null, null, false, $policy,
        );
    }

    private function hhmm(int $missionId): string
    {
        $m = $this->freshMission($missionId);
        $tz = new \DateTimeZone('Europe/Brussels');

        return $m->getStartAt()->setTimezone($tz)->format('H:i') . '-' . $m->getEndAt()->setTimezone($tz)->format('H:i');
    }

    public function test_modification_mode_a_time_change_creating_a_conflict_is_refused(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '12:00', '16:00');
        $moved = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '11:00');

        try {
            $this->changeTimes($moved, $manager, $day, null, '13:00', EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
            self::fail('Mode Modification no longer lets a future conflict through (D-196 revision of D-091).');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertSame('08:00-11:00', $this->hhmm($moved->getId()));
    }

    public function test_a_time_change_without_conflict_succeeds_in_both_modes(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '12:00', '16:00');
        $moved = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '11:00');

        $this->changeTimes($moved, $manager, $day, '07:30', '12:00', EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
        self::assertSame('07:30-12:00', $this->hhmm($moved->getId()), 'touching the other mission is not overlapping it');
        $this->changeTimes($moved, $manager, $day, '08:00', null, EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
        self::assertSame('08:00-12:00', $this->hhmm($moved->getId()));
    }

    public function test_a_date_change_creating_a_cross_site_conflict_is_refused(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $next = $day->modify('+1 day');
        $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $next, '08:00', '13:00');
        $moved = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '09:00', '12:00');
        $tz = new \DateTimeZone('Europe/Brussels');

        try {
            $this->postDeploy()->updateSchedule(
                $this->freshMission($moved->getId()), $this->em->find(User::class, $manager->getId()),
                new \DateTimeImmutable($next->format('Y-m-d') . ' 09:00', $tz), new \DateTimeImmutable($next->format('Y-m-d') . ' 12:00', $tz),
                null, null, false, EligibilityEnforcementPolicy::PLANNING_MODIFICATION,
            );
            self::fail('Moving it to a day where she works on another site at that time must be refused.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertSame($day->format('Y-m-d'), $this->freshMission($moved->getId())->getStartAt()->setTimezone($tz)->format('Y-m-d'));
    }

    public function test_modification_mode_assignment_and_reassignment_without_conflict_succeed_and_with_conflict_are_refused(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $y = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '08:00', '12:00');
        $open = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '10:00', '14:00');
        $actor = fn () => $this->em->find(User::class, $manager->getId());

        try {
            $this->postDeploy()->assign($this->freshMission($open->getId()), $actor(), $x->getId(), false, EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
            self::fail('A conflicting assignment is refused in Mode Modification too.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        $this->postDeploy()->assign($this->freshMission($open->getId()), $actor(), $y->getId(), false, EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
        self::assertSame($y->getId(), $this->freshMission($open->getId())->getInstrumentist()?->getId());

        try {
            $this->postDeploy()->reassign($this->freshMission($open->getId()), $actor(), $x->getId(), false, EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
            self::fail('A conflicting reassignment is refused in Mode Modification too.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertSame($y->getId(), $this->freshMission($open->getId())->getInstrumentist()?->getId());
    }

    public function test_a_historical_conflict_is_signalled_never_deleted_and_never_aggravated(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        // Kept from before D-196 (D-091 let Mode Modification create it): written directly.
        $a = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '12:00');
        $b = $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '10:00', '14:00');

        // Signalled, nothing deleted.
        static::getContainer()->get(\App\Service\PlanningConflictDetectionService::class)->syncAlertsForMission($this->freshMission($a->getId()));
        self::assertSame(1, $this->conflictAlertsOn($a->getId(), $b->getId()));
        self::assertSame(MissionStatus::ASSIGNED, $this->freshMission($a->getId())->getStatus());
        self::assertSame(MissionStatus::ASSIGNED, $this->freshMission($b->getId())->getStatus());

        // A change of A that does not aggravate it (overlap reduced) is accepted, traced, still signalled.
        $this->changeTimes($a, $manager, $day, null, '11:00', EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
        self::assertSame('08:00-11:00', $this->hhmm($a->getId()));
        $this->em->clear();
        $audit = $this->em->getRepository(AuditEvent::class)->findOneBy(['mission' => $a->getId(), 'eventType' => AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY], ['id' => 'DESC']);
        self::assertSame(InstrumentistEngagementGuard::TOLERANCE_NOT_AGGRAVATED, $audit->getPayload()['toleratedConflict']['tolerance'] ?? null);
        self::assertSame([$b->getId()], $audit->getPayload()['toleratedConflict']['conflictingMissionIds'] ?? null);
        self::assertSame(1, $this->conflictAlertsOn($a->getId(), $b->getId()));

        // Widening the overlap is aggravating it: refused.
        try {
            $this->changeTimes($a, $manager, $day, null, '13:00', EligibilityEnforcementPolicy::PLANNING_MODIFICATION);
            self::fail('A wider overlap aggravates the kept conflict.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertSame('08:00-11:00', $this->hhmm($a->getId()));

        // A new assignment over it is refused.
        // (another surgeon: the same surgeon's simultaneous BLOC room on the same site would be one
        // multi-room prestation, D-156, never a conflict)
        $third = $this->mission($siteA, $this->makeUser('ROLE_SURGEON'), null, MissionStatus::OPEN, $day, '09:00', '10:00');
        try {
            $this->postDeploy()->assign($this->freshMission($third->getId()), $this->em->find(User::class, $manager->getId()), $x->getId());
            self::fail('A new assignment never aggravates a kept conflict.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
        self::assertNull($this->freshMission($third->getId())->getInstrumentist());
    }

    public function test_an_administrative_correction_of_a_past_mission_in_conflict_is_accepted_traced_and_signalled(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $past = new \DateTimeImmutable('-3 days');
        $other = $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $past, '13:00', '17:00');
        $corrected = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $past, '08:00', '12:00');

        // The real end was 14:00: recorded as it happened.
        $this->changeTimes($corrected, $manager, $past, null, '14:00', EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
        self::assertSame('08:00-14:00', $this->hhmm($corrected->getId()));
        $this->em->clear();
        $audit = $this->em->getRepository(AuditEvent::class)->findOneBy(['mission' => $corrected->getId(), 'eventType' => AuditEventType::MISSION_TIME_CHANGED_POST_DEPLOY], ['id' => 'DESC']);
        self::assertSame(InstrumentistEngagementGuard::TOLERANCE_ADMINISTRATIVE_CORRECTION, $audit->getPayload()['toleratedConflict']['tolerance'] ?? null);
        self::assertSame(1, $this->conflictAlertsOn($corrected->getId(), $other->getId()));
        self::assertSame(MissionStatus::ASSIGNED, $this->freshMission($other->getId())->getStatus());

        // Moving a past mission into the future is not an administrative correction.
        $tomorrow = new \DateTimeImmutable('+1 day');
        $this->mission($siteB, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $tomorrow, '08:00', '12:00');
        $tz = new \DateTimeZone('Europe/Brussels');
        try {
            $this->postDeploy()->updateSchedule(
                $this->freshMission($corrected->getId()), $this->em->find(User::class, $manager->getId()),
                new \DateTimeImmutable($tomorrow->format('Y-m-d') . ' 09:00', $tz), new \DateTimeImmutable($tomorrow->format('Y-m-d') . ' 11:00', $tz),
                null, null, false,
            );
            self::fail('A future slot is checked in full.');
        } catch (InstrumentistIneligibleException $e) {
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $e->getReasons());
        }
    }

    #[WithoutErrorHandler]
    public function test_a_declared_mission_actually_performed_in_conflict_is_recorded_with_an_alert(): void
    {
        [$client, , , $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $busy = $this->mission($siteA, $this->makeUser('ROLE_SURGEON'), $x, MissionStatus::ASSIGNED, $day, '08:00', '13:00');

        $res = $this->api($client, $this->login($client, $x), 'POST', '/api/missions/declare', [
            'siteId' => $siteA->getId(), 'type' => 'BLOCK', 'schedulePrecision' => 'EXACT',
            'startAt' => $this->at($day, '12:00'), 'endAt' => $this->at($day, '15:00'),
            'surgeonUserId' => $surgeon->getId(), 'comment' => 'Urgence',
        ]);
        self::assertSame(201, $res->getStatusCode(), (string) $res->getContent());
        $declaredId = (int) $this->body($res)['id'];

        $this->em->clear();
        self::assertSame(MissionStatus::DECLARED, $this->em->find(Mission::class, $declaredId)->getStatus(), 'recorded');
        self::assertSame(1, $this->conflictAlertsOn($busy->getId(), $declaredId), 'signalled to the managers');
        self::assertSame(MissionStatus::ASSIGNED, $this->em->find(Mission::class, $busy->getId())->getStatus(), 'nothing cancelled');
        $audit = $this->em->getRepository(AuditEvent::class)->findOneBy(['mission' => $declaredId, 'eventType' => AuditEventType::MISSION_DECLARED]);
        self::assertContains('SCHEDULE_CONFLICT', $audit->getPayload()['declarationReview']['reasons'] ?? [], 'traced');
    }

    public function test_generation_never_gives_one_person_two_overlapping_lines_of_the_same_batch(): void
    {
        [, , $manager, $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA, $siteB);
        $version = $this->version($manager, $siteA);
        $tz = new \DateTimeZone('Europe/Brussels');
        $line = function (Hospital $site, string $from, string $to) use ($surgeon, $day, $tz, $version, $x): Mission {
            $m = new Mission();
            $m->setSite($this->ref($site))->setSurgeon($this->ref($surgeon))->setType(MissionType::CONSULTATION)
                ->setSchedulePrecision(SchedulePrecision::EXACT)->setStatus(MissionStatus::DRAFT)->setCreatedBy($this->ref($surgeon))
                ->setStartAt(new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $from, $tz))
                ->setEndAt(new \DateTimeImmutable($day->format('Y-m-d') . ' ' . $to, $tz))
                ->setPlanningVersion($this->ref($version));

            return $m;
        };
        $guard = static::getContainer()->get(InstrumentistEngagementGuard::class);
        $person = $this->em->find(User::class, $x->getId());
        $first = $line($siteA, '08:00', '12:00');
        $second = $line($siteB, '11:00', '15:00');
        $third = $line($siteB, '12:00', '15:00');

        $this->em->getConnection()->beginTransaction();
        try {
            $guard->beginBatch();
            self::assertTrue($guard->evaluateLocked($first, $person)->eligible);
            $guard->recordBatchEngagement($first);
            $first->setInstrumentist($person); // not flushed: invisible to the database read
            self::assertSame([EligibilityReason::SCHEDULE_CONFLICT], $guard->evaluateLocked($second, $person)->reasons);
            self::assertTrue($guard->evaluateLocked($third, $person)->eligible, 'adjacent, not overlapping');
        } finally {
            $guard->endBatch();
            $this->em->getConnection()->rollBack();
        }
        // Outside a batch the register is gone.
        $this->em->getConnection()->beginTransaction();
        try {
            self::assertTrue($guard->evaluateLocked($second, $person)->eligible);
        } finally {
            $this->em->getConnection()->rollBack();
        }
    }

    public function test_the_manager_pickers_expose_the_affiliation_and_the_server_group(): void
    {
        [$client, $token, , $siteA, $siteB, $surgeon, $day] = $this->world();
        $free     = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $busy     = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $outsider = $this->instrumentist(EmploymentType::FREELANCER, $siteB);
        $this->mission($siteA, $this->makeUser('ROLE_SURGEON'), $busy, MissionStatus::ASSIGNED, $day, '07:00', '09:00');
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');

        $check = function (array $candidates) use ($free, $busy, $outsider): void {
            $byId = array_column($candidates, null, 'id');
            self::assertSame([true, true, 'AVAILABLE'], [$byId[$free->getId()]['affiliated'], $byId[$free->getId()]['selectable'], $byId[$free->getId()]['pickerGroup']]);
            self::assertSame([true, false, 'AFFILIATED_UNAVAILABLE'], [$byId[$busy->getId()]['affiliated'], $byId[$busy->getId()]['selectable'], $byId[$busy->getId()]['pickerGroup']]);
            self::assertSame(['SCHEDULE_CONFLICT'], $byId[$busy->getId()]['reasons']);
            self::assertSame([false, false, 'NOT_AFFILIATED'], [$byId[$outsider->getId()]['affiliated'], $byId[$outsider->getId()]['selectable'], $byId[$outsider->getId()]['pickerGroup']]);
        };

        $res = $this->api($client, $token, 'GET', "/api/missions/{$m->getId()}/eligible-instrumentists");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $check($this->body($res)['candidates']);

        // Mode Modification roster: the conflict blocks there too now.
        $res = $this->api($client, $token, 'GET', '/api/planning/v2/eligible-instrumentists?' . http_build_query([
            'siteId' => $siteA->getId(), 'date' => $day->format('Y-m-d'), 'startTime' => '08:00', 'endTime' => '13:00', 'policy' => 'PLANNING_MODIFICATION',
        ]));
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $check($this->body($res)['candidates']);
    }

    public function test_access_rights_are_unchanged_on_the_pickers_and_assignment_endpoints(): void
    {
        [$client, , , $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $m = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '13:00');
        $xToken = $this->login($client, $x);
        $surgeonToken = $this->login($client, $surgeon);

        foreach ([$xToken, $surgeonToken] as $token) {
            self::assertSame(403, $this->api($client, $token, 'GET', "/api/missions/{$m->getId()}/eligible-instrumentists")->getStatusCode());
            self::assertSame(403, $this->api($client, $token, 'GET', '/api/planning/v2/eligible-instrumentists?' . http_build_query([
                'siteId' => $siteA->getId(), 'date' => $day->format('Y-m-d'), 'startTime' => '08:00', 'endTime' => '13:00',
            ]))->getStatusCode());
            self::assertSame(403, $this->api($client, $token, 'POST', "/api/missions/{$m->getId()}/assign-directly", ['instrumentistId' => $x->getId()])->getStatusCode());
            self::assertSame(403, $this->api($client, $token, 'POST', '/api/planning/v2/conflicts/authorize', ['conflicts' => [['missionId' => $m->getId(), 'conflictingMissionId' => $m->getId()]]])->getStatusCode());
        }
        self::assertNull($this->freshMission($m->getId())->getInstrumentist());
    }

    // ── 2026-12-09 — administrative correction UX, interventions unchanged ──

    #[WithoutErrorHandler]
    public function test_a_past_mission_can_be_corrected_to_a_non_affiliated_person_traced_while_a_future_one_never_can(): void
    {
        [$client, $token, , $siteA, $siteB, $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $outsider = $this->instrumentist(EmploymentType::EMPLOYEE, $siteB);
        $past = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, new \DateTimeImmutable('-3 days'), '08:00', '12:00');
        $future = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, $day, '08:00', '12:00');

        $entry = function (Mission $m) use ($client, $token, $outsider): array {
            $res = $this->api($client, $token, 'GET', "/api/missions/{$m->getId()}/eligible-instrumentists");
            self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());

            return array_column($this->body($res)['candidates'], null, 'id')[$outsider->getId()];
        };
        $p = $entry($past);
        self::assertSame([false, true, 'NOT_AFFILIATED', ['ASSIGN_ADMINISTRATIVE_CORRECTION']], [$p['affiliated'], $p['selectable'], $p['pickerGroup'], $p['allowedActions']]);
        $f = $entry($future);
        self::assertSame([false, false, 'NOT_AFFILIATED', []], [$f['affiliated'], $f['selectable'], $f['pickerGroup'], $f['allowedActions']]);

        // Rights: an instrumentist cannot do it (MissionVoter::REASSIGN), nothing changes.
        $this->api($client, $this->login($client, $x), 'POST', '/api/missions/reassignments', ['items' => [[
            'missionId' => $past->getId(), 'instrumentistId' => $outsider->getId(), 'mode' => 'DIRECT', 'expectedInstrumentistId' => $x->getId(),
        ]]]);
        self::assertSame($x->getId(), $this->freshMission($past->getId())->getInstrumentist()?->getId());

        // The manager corrects the past mission: accepted, traced as exceptional.
        $res = $this->api($client, $token, 'POST', '/api/missions/reassignments', ['items' => [[
            'missionId' => $past->getId(), 'instrumentistId' => $outsider->getId(), 'mode' => 'DIRECT', 'expectedInstrumentistId' => $x->getId(),
        ]], 'comment' => 'Activité réellement prestée par une remplaçante']);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame('DONE', $this->body($res)['results'][0]['status'] ?? null, (string) $res->getContent());
        self::assertSame($outsider->getId(), $this->freshMission($past->getId())->getInstrumentist()?->getId());
        $audit = $this->em->getRepository(AuditEvent::class)->findOneBy(['mission' => $past->getId(), 'eventType' => AuditEventType::MISSION_REASSIGNED_POST_DEPLOY], ['id' => 'DESC']);
        self::assertSame(['kind' => 'PAST_MISSION_NOT_AFFILIATED', 'siteId' => $siteA->getId()], $audit->getPayload()['administrativeCorrection'] ?? null);

        // The same on the future mission: refused, unchanged.
        $res = $this->api($client, $token, 'POST', '/api/missions/reassignments', ['items' => [[
            'missionId' => $future->getId(), 'instrumentistId' => $outsider->getId(), 'mode' => 'DIRECT', 'expectedInstrumentistId' => $x->getId(),
        ]]]);
        self::assertNotSame('DONE', $this->body($res)['results'][0]['status'] ?? null, (string) $res->getContent());
        self::assertSame($x->getId(), $this->freshMission($future->getId())->getInstrumentist()?->getId());
    }

    #[WithoutErrorHandler]
    public function test_several_interventions_encoded_in_one_mission_are_never_simultaneous_missions(): void
    {
        [$client, $token, $manager, $siteA, , $surgeon, $day] = $this->world();
        $x = $this->instrumentist(EmploymentType::EMPLOYEE, $siteA);
        $mission = $this->mission($siteA, $surgeon, $x, MissionStatus::ASSIGNED, new \DateTimeImmutable('-1 day'), '08:00', '18:00');
        $firm = (new \App\Entity\Firm())->setName('D196-Firm-' . bin2hex(random_bytes(3)));
        $this->em->persist($firm);
        $type = (new \App\Entity\InterventionType())->setCode('D196-' . bin2hex(random_bytes(3)))->setLabel('Prothèse D196')->setActive(true);
        $this->em->persist($type);
        $this->em->flush();

        try {
            $xToken = $this->login($client, $x);
            foreach ([0, 1, 2] as $order) {
                $res = $this->api($client, $xToken, 'POST', "/api/missions/{$mission->getId()}/interventions", ['interventionTypeId' => $type->getId(), 'primaryFirmId' => $firm->getId(), 'orderIndex' => $order]);
                self::assertSame(201, $res->getStatusCode(), (string) $res->getContent());
            }
            $conn = $this->em->getConnection();
            self::assertSame(3, (int) $conn->fetchOne('SELECT COUNT(*) FROM mission_intervention WHERE mission_id = ?', [$mission->getId()]));

            // Still ONE engagement: interventions are not missions, they never block anything.
            $fresh = $this->freshMission($mission->getId());
            $engagements = static::getContainer()->get(\App\Service\Availability\InstrumentistCommitmentReader::class)
                ->overlappingMissions([$this->em->find(User::class, $x->getId())], $fresh->getStartAt(), $fresh->getEndAt());
            self::assertSame([$mission->getId()], array_map(static fn (Mission $m) => $m->getId(), $engagements));
            self::assertSame(0, $this->conflictAlertsOn($mission->getId()));
            self::assertSame(MissionStatus::ASSIGNED, $fresh->getStatus());
            self::assertSame($x->getId(), $fresh->getInstrumentist()?->getId());

            // Her next (non-overlapping) mission is assignable as usual.
            $next = $this->mission($siteA, $this->makeUser('ROLE_SURGEON'), null, MissionStatus::OPEN, $day, '08:00', '12:00');
            $this->postDeploy()->assign($this->freshMission($next->getId()), $this->em->find(User::class, $manager->getId()), $x->getId());
            self::assertSame($x->getId(), $this->freshMission($next->getId())->getInstrumentist()?->getId());
        } finally {
            $conn = $this->em->getConnection();
            $conn->executeStatement('DELETE FROM material_line WHERE mission_id = ?', [$mission->getId()]);
            $conn->executeStatement('DELETE FROM mission_intervention WHERE mission_id = ?', [$mission->getId()]);
            $conn->executeStatement('DELETE FROM intervention_type WHERE id = ?', [$type->getId()]);
            $conn->executeStatement('DELETE FROM firm WHERE id = ?', [$firm->getId()]);
        }
    }

    #[WithoutErrorHandler]
    public function test_a_past_open_mission_directly_assigned_to_a_non_affiliated_person_is_traced_as_an_administrative_correction(): void
    {
        [$client, $token, , $siteA, $siteB, $surgeon, $day] = $this->world();
        $outsider = $this->instrumentist(EmploymentType::EMPLOYEE, $siteB);
        $past = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, new \DateTimeImmutable('-2 days'), '08:00', '12:00');
        $future = $this->mission($siteA, $surgeon, null, MissionStatus::OPEN, $day, '08:00', '12:00');

        $res = $this->api($client, $token, 'POST', "/api/missions/{$future->getId()}/assign-directly", ['instrumentistId' => $outsider->getId()]);
        self::assertSame(409, $res->getStatusCode(), (string) $res->getContent());
        self::assertNull($this->freshMission($future->getId())->getInstrumentist());

        $res = $this->api($client, $token, 'POST', "/api/missions/{$past->getId()}/assign-directly", ['instrumentistId' => $outsider->getId()]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        self::assertSame($outsider->getId(), $this->freshMission($past->getId())->getInstrumentist()?->getId());
        $audit = $this->em->getRepository(AuditEvent::class)->findOneBy(['mission' => $past->getId(), 'eventType' => AuditEventType::MISSION_ASSIGNED_DIRECTLY]);
        self::assertSame('PAST_MISSION_NOT_AFFILIATED', $audit->getPayload()['administrativeCorrection']['kind'] ?? null);
    }
}
