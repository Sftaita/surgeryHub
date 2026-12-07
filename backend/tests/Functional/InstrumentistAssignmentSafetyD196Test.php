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
use App\Enum\EligibilityReason;
use App\Enum\EmploymentType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\PlanningAlertType;
use App\Enum\PlanningVersionStatus;
use App\Enum\SchedulePrecision;
use App\Exception\InstrumentistIneligibleException;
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
}
