<?php

namespace App\Tests\Functional;

use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningMultiRoomConfirmation;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\ShiftPeriod;
use App\Service\Prestation\MultiRoomConfirmationService;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * D-156 — targeted confirmation of the multi-room assignments proposed by the recurring
 * posts (Dr Deltour's Wednesdays: Journée + Matin + Après-midi, all three posts on Sophie).
 * The posts keep their usual instrumentist; the draft cannot be deployed until the manager
 * confirms or reorganises each group, checked server-side.
 */
final class PlanningMultiRoomConfirmationTest extends WebTestCase
{
    use LivingPlanningFixturesTrait;

    private KernelBrowser $client;
    private string $token;
    private Hospital $site;
    private User $deltour;
    private User $sophie;
    private User $salve;

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = $this->boot();
        $this->token = $this->login($this->client, $this->makeUser('ROLE_MANAGER'));
        $this->site = $this->makeSite(); // MATIN 08:00–13:00
        foreach ([[ShiftPeriod::JOURNEE, '07:45', '18:00'], [ShiftPeriod::APRES_MIDI, '13:00', '18:00']] as [$period, $from, $to]) {
            $c = new ShiftPeriodConfig();
            $c->setSite($this->ref($this->site));
            $c->setPeriod($period);
            $c->setStartTime(new \DateTimeImmutable($from));
            $c->setEndTime(new \DateTimeImmutable($to));
            $this->em->persist($c);
        }
        $this->em->flush();
        $this->deltour = $this->makeUser('ROLE_SURGEON', 'Arnaud', 'Deltour');
        $this->sophie = $this->makeSiteInstrumentist($this->site, 'Sophie', 'Collette');
        $this->salve = $this->makeSiteInstrumentist($this->site, 'Salve', 'Decorte');
    }

    #[WithoutErrorHandler]
    public function test_posts_proposing_one_instrumentist_on_simultaneous_rooms_need_confirmation_before_deploy(): void
    {
        $this->wednesdayPosts($this->sophie, $this->sophie, $this->sophie);

        // Preview: every Wednesday group is "to confirm".
        $preview = $this->body($this->api($this->client, $this->token, 'POST', '/api/planning/v2/preview', $this->target()));
        $wednesdays = $this->wednesdays();
        foreach ($this->deltourLines($preview['lines'], $wednesdays[0]) as $line) {
            self::assertSame('REQUIRED', $line['multiRoomConfirmation']);
            self::assertSame(3, $line['multiRoomCount']);
            self::assertNotNull($line['multiRoomGroupKey']);
        }

        // The posts are applied as usual (Sophie on the three missions)...
        $versionId = $this->generate();
        $lines = $this->reopen($versionId);
        foreach ($wednesdays as $day) {
            $group = $this->deltourLines($lines, $day);
            self::assertCount(3, $group);
            self::assertSame([$this->sophie->getId()], array_values(array_unique(array_column($group, 'instrumentistId'))));
            self::assertSame(['REQUIRED'], array_values(array_unique(array_column($group, 'multiRoomConfirmation'))));
        }

        // ...but deploy refuses until confirmed — server-side, one entry per Wednesday.
        $dep = $this->deploy($versionId);
        self::assertSame(409, $dep->getStatusCode(), (string) $dep->getContent());
        self::assertSame('MULTI_ROOM_CONFIRMATION_REQUIRED', $this->body($dep)['code']);
        self::assertCount(count($wednesdays), $this->body($dep)['groups']);
        self::assertSame(['07:45–18:00', '08:00–13:00', '13:00–18:00'], $this->body($dep)['groups'][0]['slots']);
        self::assertSame(0, $this->countMissionsPublished($versionId), 'Nothing published');
    }

    #[WithoutErrorHandler]
    public function test_confirming_selected_dates_only_then_all_allows_deploy_and_one_prestation_per_day(): void
    {
        $this->wednesdayPosts($this->sophie, $this->sophie, $this->sophie);
        $versionId = $this->generate();
        $wednesdays = $this->wednesdays();

        // Confirm the first two Wednesdays only (multi-date decision, other dates untouched).
        $lines = $this->reopen($versionId);
        $this->patch($versionId, $this->confirm($lines, array_slice($wednesdays, 0, 2)));
        $lines = $this->reopen($versionId);
        foreach ($wednesdays as $i => $day) {
            $expected = $i < 2 ? 'CONFIRMED' : 'REQUIRED';
            self::assertSame([$expected], array_values(array_unique(array_column($this->deltourLines($lines, $day), 'multiRoomConfirmation'))), $day);
        }
        $dep = $this->deploy($versionId);
        self::assertSame(409, $dep->getStatusCode());
        self::assertCount(count($wednesdays) - 2, $this->body($dep)['groups']);

        // Saving again (unrelated save) keeps the confirmations; confirm the rest, deploy.
        $this->patch($versionId, $lines);
        $this->patch($versionId, $this->confirm($this->reopen($versionId), $wednesdays));
        $dep = $this->deploy($versionId);
        self::assertSame(200, $dep->getStatusCode(), (string) $dep->getContent());

        // Published: one regrouped prestation of the three missions per Wednesday.
        $ids = $this->deltourMissionIds($wednesdays[0]);
        self::assertCount(3, $ids);
        $view = $this->body($this->api($this->client, $this->token, 'GET', "/api/missions/{$ids[0]}/prestation"));
        self::assertSame(3, $view['size']);
        self::assertSame(615, $view['planned']['unionMinutes']);
    }

    #[WithoutErrorHandler]
    public function test_reorganising_or_leaving_rooms_open_needs_no_confirmation_and_touches_only_that_date(): void
    {
        $this->wednesdayPosts($this->sophie, $this->sophie, $this->sophie);
        $versionId = $this->generate();
        [$first, $second] = $this->wednesdays();

        $lines = $this->reopen($versionId);
        foreach ($lines as &$line) {
            if ($line['surgeonId'] !== $this->deltour->getId()) {
                continue;
            }
            // Wednesday 1: Sophie on Journée, Salve on Matin and Après-midi.
            if ($line['date'] === $first && $line['startTime'] !== '07:45') {
                $line['instrumentistId'] = $this->salve->getId();
            }
            // Wednesday 2: Matin and Après-midi left to fill.
            if ($line['date'] === $second && $line['startTime'] !== '07:45') {
                $line['instrumentistId'] = null;
            }
        }
        unset($line);
        $this->patch($versionId, $lines);

        $lines = $this->reopen($versionId);
        foreach ([$first, $second] as $day) {
            self::assertSame([null], array_values(array_unique(array_column($this->deltourLines($lines, $day), 'multiRoomConfirmation'))), "{$day}: no multi-room group left");
        }
        $byStart = array_column($this->deltourLines($lines, $first), 'instrumentistId', 'startTime');
        self::assertSame([$this->sophie->getId(), $this->salve->getId(), $this->salve->getId()], [$byStart['07:45'], $byStart['08:00'], $byStart['13:00']]);
        $byStart = array_column($this->deltourLines($lines, $second), 'instrumentistId', 'startTime');
        self::assertSame([$this->sophie->getId(), null, null], [$byStart['07:45'], $byStart['08:00'], $byStart['13:00']]);
        // The other Wednesdays are unchanged: Sophie on three missions, still to confirm.
        $third = $this->wednesdays()[2];
        self::assertSame(['REQUIRED'], array_values(array_unique(array_column($this->deltourLines($lines, $third), 'multiRoomConfirmation'))));
        self::assertSame([$this->sophie->getId()], array_values(array_unique(array_column($this->deltourLines($lines, $third), 'instrumentistId'))));

        // Confirm the remaining Wednesdays: deploy allowed, two distinct prestations on day 1.
        $this->patch($versionId, $this->confirm($lines, array_slice($this->wednesdays(), 2)));
        $dep = $this->deploy($versionId);
        self::assertSame(200, $dep->getStatusCode(), (string) $dep->getContent());
        $ids = $this->deltourMissionIds($first);
        $sizes = array_map(fn (int $id) => $this->body($this->api($this->client, $this->token, 'GET', "/api/missions/{$id}/prestation"))['size'], $ids);
        sort($sizes);
        self::assertSame([1, 1, 1], $sizes, 'Sophie alone on Journée; Salve on Matin then Après-midi (they only touch)');
    }

    #[WithoutErrorHandler]
    public function test_an_explicit_assignment_in_the_editor_counts_as_confirmation(): void
    {
        // Usual posts: Sophie on Journée only; Matin and Après-midi to fill.
        $this->wednesdayPosts($this->sophie, null, null);
        $versionId = $this->generate();
        $first = $this->wednesdays()[0];
        self::assertSame([null], array_values(array_unique(array_column($this->deltourLines($this->reopen($versionId), $first), 'multiRoomConfirmation'))));

        // The manager himself puts Sophie on the Matin of the first Wednesday.
        $lines = $this->reopen($versionId);
        foreach ($lines as &$line) {
            if ($line['date'] === $first && $line['surgeonId'] === $this->deltour->getId() && $line['startTime'] === '08:00') {
                $line['instrumentistId'] = $this->sophie->getId();
            }
        }
        unset($line);
        $this->patch($versionId, $lines);

        $group = array_values(array_filter($this->deltourLines($this->reopen($versionId), $first), static fn (array $l) => $l['multiRoomCount'] !== null));
        self::assertCount(2, $group);
        self::assertSame(['CONFIRMED'], array_values(array_unique(array_column($group, 'multiRoomConfirmation'))), 'Never asked to confirm his own decision');
        $this->em->clear();
        $row = $this->em->getRepository(PlanningMultiRoomConfirmation::class)->findOneBy(['planningVersion' => $versionId]);
        self::assertSame(PlanningMultiRoomConfirmation::SOURCE_EXPLICIT_ASSIGNMENT, $row->getSource());
        self::assertSame(200, $this->deploy($versionId)->getStatusCode());
    }

    #[WithoutErrorHandler]
    public function test_a_confirmation_becomes_stale_when_the_group_hours_or_composition_change(): void
    {
        $this->wednesdayPosts($this->sophie, $this->sophie, $this->sophie);
        $versionId = $this->generate();
        $wednesdays = $this->wednesdays();
        $this->patch($versionId, $this->confirm($this->reopen($versionId), $wednesdays));
        self::assertSame([], $this->unconfirmed($versionId));

        // Hours of one room changed on the draft (PATCH /api/missions/{id}): to confirm again.
        $matin = array_values(array_filter($this->deltourLines($this->reopen($versionId), $wednesdays[0]), static fn (array $l) => $l['startTime'] === '08:00'))[0];
        $res = $this->api($this->client, $this->token, 'PATCH', "/api/missions/{$matin['existingMissionId']}", ['endAt' => $this->at(new \DateTimeImmutable($wednesdays[0]), '12:30')]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
        $group = $this->deltourLines($this->reopen($versionId), $wednesdays[0]);
        self::assertSame(['REQUIRED'], array_values(array_unique(array_column($group, 'multiRoomConfirmation'))));
        self::assertSame([$wednesdays[0]], array_column($this->unconfirmed($versionId), 'date'));

        // Composition changed on another date (Après-midi to Salve): the remaining Journée +
        // Matin group of Sophie was never confirmed as such — to confirm again.
        $lines = $this->reopen($versionId);
        foreach ($lines as &$line) {
            if ($line['date'] === $wednesdays[1] && $line['surgeonId'] === $this->deltour->getId() && $line['startTime'] === '13:00') {
                $line['instrumentistId'] = $this->salve->getId();
            }
        }
        unset($line);
        $this->patch($versionId, $lines);
        self::assertSame([$wednesdays[0], $wednesdays[1]], array_column($this->unconfirmed($versionId), 'date'));
    }

    #[WithoutErrorHandler]
    public function test_rooms_starting_at_the_same_time_keep_their_own_lines_and_a_swap_is_saved_in_one_go(): void
    {
        // Production shift times: Matin starts at 07:45 like the Journée (recette 2026-10-19).
        $this->em->createQuery('UPDATE App\Entity\ShiftPeriodConfig c SET c.startTime = :t WHERE c.site = :s AND c.period = :p')
            ->setParameter('t', new \DateTimeImmutable('07:45'))->setParameter('s', $this->site->getId())->setParameter('p', ShiftPeriod::MATIN)->execute();
        $this->wednesdayPosts($this->sophie, $this->sophie, $this->sophie);
        $versionId = $this->generate();
        $first = $this->wednesdays()[0];

        // Each line is backed by ITS mission (the Journée line used to show the Matin mission).
        $this->assertLinesMatchMissions($this->reopen($versionId), $first);

        // Journée to Salve, then in ONE save: Journée back to Sophie and Matin to Salve.
        $this->patch($versionId, $this->assignOn($this->reopen($versionId), $first, '18:00', $this->salve));
        $lines = $this->assignOn($this->reopen($versionId), $first, '18:00', $this->sophie);
        $lines = $this->assignOn($lines, $first, '13:00', $this->salve, '07:45');
        $res = $this->api($this->client, $this->token, 'PATCH', "/api/planning/v2/drafts/{$versionId}", ['lines' => $lines]);
        self::assertSame([], $this->body($res)['rejectedAssignments'], 'Salve is free once the Journée moved to Sophie');

        $lines = $this->reopen($versionId);
        $this->assertLinesMatchMissions($lines, $first);
        $byEnd = [];
        foreach ($this->deltourLines($lines, $first) as $line) {
            $byEnd[$line['startTime'] . '-' . $line['endTime']] = $line['instrumentistId'];
        }
        self::assertSame([$this->salve->getId(), $this->sophie->getId(), $this->sophie->getId()], [$byEnd['07:45-13:00'], $byEnd['07:45-18:00'], $byEnd['13:00-18:00']]);
    }

    #[WithoutErrorHandler]
    public function test_a_real_conflict_with_another_surgeon_still_blocks_and_is_never_a_multi_room_group(): void
    {
        $this->wednesdayPosts($this->sophie, null, null);
        $other = $this->makeUser('ROLE_SURGEON', 'Yorick', 'Berger');
        $this->post($other, $this->sophie, ShiftPeriod::MATIN);
        $versionId = $this->generate();
        $first = $this->wednesdays()[0];
        // D-196 Révision 1 — generation itself refuses the second overlapping line now; the
        // conflicting draft is the one a generation made before the revision: written directly.
        $this->em->getConnection()->executeStatement(
            'UPDATE mission SET instrumentist_id = ? WHERE planning_version_id = ? AND instrumentist_id IS NULL AND DATE(start_at) = ?
               AND (surgeon_id = ? OR (surgeon_id = ? AND TIME(start_at) = ? AND TIME(end_at) = ?))',
            [$this->sophie->getId(), $versionId, $first, $other->getId(), $this->deltour->getId(), '07:45:00', '18:00:00'],
        );
        $lines = $this->reopen($versionId);
        $sophieLines = array_values(array_filter($lines, fn (array $l) => $l['date'] === $first && $l['instrumentistId'] === $this->sophie->getId()));
        self::assertCount(2, $sophieLines);
        self::assertSame(['CONFLICT'], array_values(array_unique(array_column($sophieLines, 'status'))));
        self::assertSame([null], array_values(array_unique(array_column($sophieLines, 'multiRoomConfirmation'))));
        $dep = $this->deploy($versionId);
        self::assertSame(409, $dep->getStatusCode());
        self::assertSame('DRAFT_CONFLICTS', $this->body($dep)['code']);
    }

    /**
     * D-165 × D-156 — the editor's roster for a line not saved yet: the same instrumentist on a
     * simultaneous BLOC room of the same surgeon and site (proposed, not saved) is one
     * prestation, never a SCHEDULE_CONFLICT; another surgeon's room still is.
     */
    #[WithoutErrorHandler]
    public function test_editor_roster_never_reports_a_proposed_multi_room_line_as_a_conflict(): void
    {
        $day = $this->wednesdays()[0];
        $journee = ['missionId' => null, 'instrumentistId' => $this->sophie->getId(), 'startTime' => '07:45', 'endTime' => '18:00',
            'surgeonId' => $this->deltour->getId(), 'siteId' => $this->site->getId(), 'cancelled' => false, 'missionType' => 'BLOCK'];
        $roster = function (array $proposal, ?string $type) use ($day): ?string {
            $res = $this->api($this->client, $this->token, 'POST', '/api/planning/v2/eligible-instrumentists', [
                'siteId' => $this->site->getId(), 'date' => $day, 'startTime' => '08:00', 'endTime' => '13:00',
                'surgeonId' => $this->deltour->getId(), 'missionType' => $type, 'policy' => 'STRICT_ASSIGNMENT', 'proposals' => [$proposal],
            ]);
            self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
            foreach ($this->body($res)['candidates'] as $c) {
                if ($c['id'] === $this->sophie->getId()) {
                    return in_array('SCHEDULE_CONFLICT', $c['reasons'], true) ? 'CONFLICT' : 'OK';
                }
            }

            return null;
        };

        self::assertSame('OK', $roster($journee, 'BLOCK'), 'Same surgeon, same site, BLOC: one multi-room prestation');
        self::assertSame('CONFLICT', $roster(['surgeonId' => $this->makeUser('ROLE_SURGEON', 'Yorick', 'Berger')->getId()] + $journee, 'BLOCK'), 'Another surgeon: a real conflict');
        self::assertSame('CONFLICT', $roster($journee, 'CONSULTATION'), 'A consultation never forms a prestation');
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    // ── D-196 Révision 3 (2026-12-09) — D-156 only inside its workflow ──────────

    /** Generates, confirms every Wednesday and deploys; returns the first Wednesday's mission ids. */
    private function confirmedAndDeployed(): array
    {
        $this->wednesdayPosts($this->sophie, $this->sophie, $this->sophie);
        $versionId = $this->generate();
        $this->patch($versionId, $this->confirm($this->reopen($versionId), $this->wednesdays()));
        $dep = $this->deploy($versionId);
        self::assertSame(200, $dep->getStatusCode(), (string) $dep->getContent());

        return $this->deltourMissionIds($this->wednesdays()[0]);
    }

    private function eligibilityOf(int $missionId, User $who): array
    {
        $this->em->clear();
        $result = static::getContainer()->get(\App\Service\MissionEligibilityService::class)
            ->evaluateForReassignment($this->em->find(Mission::class, $missionId), $this->em->find(User::class, $who->getId()));

        return array_map(static fn ($r) => $r->value, $result->reasons);
    }

    #[WithoutErrorHandler]
    public function test_a_confirmed_group_stays_one_prestation_after_publication_but_nothing_joins_it_implicitly(): void
    {
        $ids = $this->confirmedAndDeployed();
        self::assertCount(3, $ids);
        // Confirmed together: her other rooms of the group are not conflicts.
        self::assertSame([], $this->eligibilityOf($ids[0], $this->sophie));

        // A 4th simultaneous room of the same surgeon, same site, same day, added after
        // publication: same D-156 criteria, but outside the confirmed group → refused.
        $this->em->clear();
        $day = $this->wednesdays()[0];
        $tz = new \DateTimeZone('Europe/Brussels');
        try {
            static::getContainer()->get(\App\Service\MissionPostDeployService::class)->createPostDeploy(
                null, $this->em->find(User::class, $this->fx['users'][0]), $this->em->find(Hospital::class, $this->site->getId()),
                $this->em->find(User::class, $this->deltour->getId()), $this->em->find(User::class, $this->sophie->getId()), MissionType::BLOCK,
                new \DateTimeImmutable("$day 09:00", $tz), new \DateTimeImmutable("$day 12:00", $tz), false,
            );
            self::fail('No implicit multi-room exemption after publication.');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            self::assertSame(['SCHEDULE_CONFLICT'], array_map(static fn ($r) => $r->value, $e->getReasons()));
        }
        self::assertCount(3, $this->deltourMissionIds($day));
    }

    #[WithoutErrorHandler]
    public function test_a_conflict_with_another_prestation_is_refused_even_for_a_confirmed_group_member(): void
    {
        $ids = $this->confirmedAndDeployed();
        $day = $this->wednesdays()[0];
        $tz = new \DateTimeZone('Europe/Brussels');
        $other = $this->makeUser('ROLE_SURGEON', 'Yorick', 'Berger');
        $m = new Mission();
        $m->setSite($this->ref($this->site))->setSurgeon($this->ref($other))->setCreatedBy($this->ref($other))
            ->setType(MissionType::BLOCK)->setSchedulePrecision(\App\Enum\SchedulePrecision::EXACT)->setStatus(MissionStatus::OPEN)
            ->setStartAt(new \DateTimeImmutable("$day 10:00", $tz))->setEndAt(new \DateTimeImmutable("$day 12:00", $tz));
        $this->em->persist($m);
        $this->em->flush();

        // Another surgeon's room (another prestation): a real conflict for her.
        self::assertContains('SCHEDULE_CONFLICT', $this->eligibilityOf((int) $m->getId(), $this->sophie));
        $this->em->clear();
        try {
            static::getContainer()->get(\App\Service\MissionPostDeployService::class)->assign(
                $this->em->find(Mission::class, $m->getId()), $this->em->find(User::class, $this->fx['users'][0]), $this->sophie->getId(), false,
            );
            self::fail('Another prestation overlapping her confirmed group must be refused.');
        } catch (\App\Exception\InstrumentistIneligibleException $e) {
            self::assertSame(['SCHEDULE_CONFLICT'], array_map(static fn ($r) => $r->value, $e->getReasons()));
        }
        self::assertSame([], $this->eligibilityOf($ids[1], $this->sophie), 'her own group stays legitimate');
    }

    #[WithoutErrorHandler]
    public function test_the_same_surgeon_on_another_site_is_a_conflict_never_a_multi_room_group(): void
    {
        $otherSite = $this->makeSite();
        $membership = new \App\Entity\SiteMembership();
        $membership->setUser($this->ref($this->sophie))->setSite($this->ref($otherSite))->setSiteRole('INSTRUMENTIST');
        $this->em->persist($membership);
        $this->em->flush();
        $day = $this->wednesdays()[0];
        $tz = new \DateTimeZone('Europe/Brussels');
        $m = new Mission();
        $m->setSite($this->ref($otherSite))->setSurgeon($this->ref($this->deltour))->setCreatedBy($this->ref($this->deltour))
            ->setInstrumentist($this->ref($this->sophie))->setType(MissionType::BLOCK)->setSchedulePrecision(\App\Enum\SchedulePrecision::EXACT)
            ->setStatus(MissionStatus::ASSIGNED)
            ->setStartAt(new \DateTimeImmutable("$day 07:45", $tz))->setEndAt(new \DateTimeImmutable("$day 13:00", $tz));
        $this->em->persist($m);
        $this->em->flush();

        $this->post($this->deltour, $this->sophie, ShiftPeriod::JOURNEE);
        $gen = $this->api($this->client, $this->token, 'POST', '/api/planning/v2/generate', $this->target());
        self::assertSame(200, $gen->getStatusCode(), (string) $gen->getContent());
        $rejected = array_values(array_filter($this->body($gen)['rejectedAssignments'], static fn (array $r) => $r['date'] === $day));
        self::assertCount(1, $rejected);
        self::assertSame(['SCHEDULE_CONFLICT'], $rejected[0]['reasons']);
    }

    #[WithoutErrorHandler]
    public function test_a_non_affiliated_or_absent_instrumentist_never_forms_a_multi_room_group(): void
    {
        $outsider = $this->makeUser('ROLE_INSTRUMENTIST', 'Nora', 'Externe'); // no affiliation
        $this->post($this->deltour, $outsider, ShiftPeriod::JOURNEE);
        $this->post($this->deltour, $outsider, ShiftPeriod::MATIN);
        $first = $this->wednesdays()[0];
        $this->makeAbsence($this->sophie, new \DateTimeImmutable($first));
        $this->post($this->deltour, $this->sophie, ShiftPeriod::APRES_MIDI);

        $gen = $this->api($this->client, $this->token, 'POST', '/api/planning/v2/generate', $this->target());
        self::assertSame(200, $gen->getStatusCode(), (string) $gen->getContent());
        $byPerson = [];
        foreach ($this->body($gen)['rejectedAssignments'] as $r) {
            if ($r['date'] === $first) {
                $byPerson[$r['requestedInstrumentistId']][] = $r['reasons'];
            }
        }
        self::assertSame([['NO_SITE_MEMBERSHIP'], ['NO_SITE_MEMBERSHIP']], $byPerson[$outsider->getId()] ?? []);
        // Absent that day: the generation never proposes her (the line stays uncovered).
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM mission WHERE surgeon_id = ? AND instrumentist_id = ? AND DATE(start_at) = ?',
            [$this->deltour->getId(), $this->sophie->getId(), $first],
        ));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM mission WHERE surgeon_id = ? AND instrumentist_id = ?',
            [$this->deltour->getId(), $outsider->getId()],
        ));
    }

    public function test_an_accepted_pre_assignment_is_never_covered_by_a_multi_room_group(): void
    {
        $ids = $this->confirmedAndDeployed();
        $this->em->clear();
        $mission = $this->em->find(Mission::class, $ids[0]);
        // A future accepted pre-assignment (extension point InstrumentistCommitmentSource).
        $source = new class ((int) $this->sophie->getId(), $mission->getStartAt(), $mission->getEndAt()) implements \App\Service\Availability\InstrumentistCommitmentSource {
            public function __construct(private int $who, private \DateTimeImmutable $start, private \DateTimeImmutable $end) {}
            public function commitmentsOverlapping(array $instrumentistIds, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, bool $locking): array
            {
                return in_array($this->who, $instrumentistIds, true)
                    ? [new \App\Service\Availability\InstrumentistCommitment($this->who, $this->start, $this->end, \App\Enum\EligibilityReason::SCHEDULE_CONFLICT, 'PRE_ASSIGNMENT', 1)]
                    : [];
            }
        };
        $service = new \App\Service\MissionEligibilityService($this->em, new \App\Service\Availability\InstrumentistCommitmentReader($this->em, [$source]));
        $reasons = array_map(static fn ($r) => $r->value, $service->evaluateForReassignment($mission, $this->em->find(User::class, $this->sophie->getId()))->reasons);
        self::assertSame(['SCHEDULE_CONFLICT'], $reasons, 'the confirmed group exempts her rooms, never another engagement');
    }

    public function test_a_past_unconfirmed_multi_room_prestation_is_preserved_as_it_is(): void
    {
        $day = new \DateTimeImmutable('-7 days');
        $tz = new \DateTimeZone('Europe/Brussels');
        $make = function (string $from, string $to) use ($day, $tz): Mission {
            $m = new Mission();
            $m->setSite($this->ref($this->site))->setSurgeon($this->ref($this->deltour))->setCreatedBy($this->ref($this->deltour))
                ->setInstrumentist($this->ref($this->sophie))->setType(MissionType::BLOCK)->setSchedulePrecision(\App\Enum\SchedulePrecision::EXACT)
                ->setStatus(MissionStatus::VALIDATED)
                ->setStartAt(new \DateTimeImmutable($day->format('Y-m-d') . " $from", $tz))->setEndAt(new \DateTimeImmutable($day->format('Y-m-d') . " $to", $tz));
            $this->em->persist($m);
            $this->em->flush();

            return $m;
        };
        $a = $make('07:45', '18:00');
        $b = $make('07:45', '13:00');

        self::assertSame([], $this->eligibilityOf((int) $a->getId(), $this->sophie), 'historical prestation: never a conflict');
        $view = $this->body($this->api($this->client, $this->token, 'GET', "/api/missions/{$a->getId()}/prestation"));
        $expected = [(int) $a->getId(), (int) $b->getId()];
        sort($expected);
        self::assertSame($expected, $view['missionIds'], 'billing grouping unchanged');
    }

    private function assignOn(array $lines, string $day, string $endTime, ?User $instrumentist, ?string $startTime = null): array
    {
        foreach ($lines as &$line) {
            if ($line['date'] === $day && $line['surgeonId'] === $this->deltour->getId() && $line['endTime'] === $endTime
                && ($startTime === null || $line['startTime'] === $startTime)) {
                $line['instrumentistId'] = $instrumentist?->getId();
            }
        }
        unset($line);

        return $lines;
    }

    private function assertLinesMatchMissions(array $lines, string $day): void
    {
        $this->em->clear();
        foreach ($this->deltourLines($lines, $day) as $line) {
            $mission = $this->em->find(\App\Entity\Mission::class, $line['existingMissionId']);
            $tz = new \DateTimeZone('Europe/Brussels');
            self::assertSame(
                [$line['startTime'], $line['endTime']],
                [$mission->getStartAt()->setTimezone($tz)->format('H:i'), $mission->getEndAt()->setTimezone($tz)->format('H:i')],
                'A line is backed by the mission of its own slot',
            );
            self::assertSame($line['instrumentistId'], $mission->getInstrumentist()?->getId());
        }
    }

    private function wednesdayPosts(?User $journee, ?User $matin, ?User $apresMidi): void
    {
        $this->post($this->deltour, $journee, ShiftPeriod::JOURNEE);
        $this->post($this->deltour, $matin, ShiftPeriod::MATIN);
        $this->post($this->deltour, $apresMidi, ShiftPeriod::APRES_MIDI);
    }

    private function post(User $surgeon, ?User $instrumentist, ShiftPeriod $period): void
    {
        $rule = new RecurrenceRule();
        $rule->setFrequency(RecurrenceFrequency::WEEKLY);
        $rule->setInterval(1);
        $rule->setWeekdays([3]);
        $rule->setAnchorDate($this->firstMonday());
        $p = new SurgeonSchedulePost();
        $p->setSurgeon($this->ref($surgeon));
        $p->setSite($this->ref($this->site));
        $p->setType(MissionType::BLOCK);
        $p->setPeriod($period);
        $p->setRecurrence($rule);
        $p->setInstrumentist($instrumentist !== null ? $this->ref($instrumentist) : null);
        $p->setStartDate(new \DateTimeImmutable(sprintf('%04d-%02d-01', self::testYear(), self::testMonth())));
        $p->setCreatedBy($this->ref($surgeon));
        $this->em->persist($p);
        $this->em->flush();
        $this->fx['posts'][] = $p->getId();
    }

    /** @return list<string> Y-m-d of the test month's Wednesdays */
    private function wednesdays(): array
    {
        $day = new \DateTimeImmutable(sprintf('%04d-%02d-01', self::testYear(), self::testMonth()));
        $days = [];
        while ((int) $day->format('n') === self::testMonth()) {
            if ((int) $day->format('N') === 3) {
                $days[] = $day->format('Y-m-d');
            }
            $day = $day->modify('+1 day');
        }

        return $days;
    }

    private function target(): array
    {
        return ['siteId' => $this->site->getId(), 'siteGroupId' => null, 'year' => self::testYear(), 'month' => self::testMonth()];
    }

    private function generate(): int
    {
        $gen = $this->api($this->client, $this->token, 'POST', '/api/planning/v2/generate', $this->target());
        self::assertSame(200, $gen->getStatusCode(), (string) $gen->getContent());

        return (int) $this->body($gen)['versionId'];
    }

    private function reopen(int $versionId): array
    {
        $res = $this->api($this->client, $this->token, 'GET', "/api/planning/v2/drafts/{$versionId}");
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());

        return $this->body($res)['lines'];
    }

    private function patch(int $versionId, array $lines): void
    {
        $res = $this->api($this->client, $this->token, 'PATCH', "/api/planning/v2/drafts/{$versionId}", ['lines' => $lines]);
        self::assertSame(200, $res->getStatusCode(), (string) $res->getContent());
    }

    private function deploy(int $versionId)
    {
        return $this->api($this->client, $this->token, 'POST', '/api/planning/v2/deploy', ['planningVersionId' => $versionId]);
    }

    /** What the editor sends for "Confirmer l'affectation commune" on the given dates. */
    private function confirm(array $lines, array $days): array
    {
        foreach ($lines as &$line) {
            if (in_array($line['date'], $days, true) && ($line['multiRoomConfirmation'] ?? null) === 'REQUIRED') {
                $line['multiRoomConfirmedKey'] = $line['multiRoomGroupKey'];
            }
        }
        unset($line);

        return $lines;
    }

    /** The deploy gate's own check, without deploying. */
    private function unconfirmed(int $versionId): array
    {
        $this->em->clear();
        $service = static::getContainer()->get(MultiRoomConfirmationService::class);

        return MultiRoomConfirmationService::describe($service->unconfirmedGroups($this->em->find(PlanningVersion::class, $versionId)));
    }

    private function deltourLines(array $lines, string $day): array
    {
        $out = array_values(array_filter($lines, fn (array $l) => $l['date'] === $day && $l['surgeonId'] === $this->deltour->getId()));
        usort($out, static fn (array $a, array $b) => [$a['startTime'], $a['endTime']] <=> [$b['startTime'], $b['endTime']]);

        return $out;
    }

    /** @return list<int> */
    private function deltourMissionIds(string $day): array
    {
        $this->em->clear();

        return array_map('intval', array_column($this->em->createQuery(
            'SELECT m.id FROM App\Entity\Mission m WHERE m.surgeon = :s AND m.startAt >= :from AND m.startAt < :to ORDER BY m.startAt, m.endAt'
        )->setParameter('s', $this->deltour->getId())
            ->setParameter('from', new \DateTimeImmutable($day . ' 00:00:00'))
            ->setParameter('to', new \DateTimeImmutable($day . ' 23:59:59'))
            ->getArrayResult(), 'id'));
    }

    private function countMissionsPublished(int $versionId): int
    {
        return (int) $this->em->createQuery("SELECT COUNT(m.id) FROM App\\Entity\\Mission m WHERE m.planningVersion = :v AND m.status != 'DRAFT'")
            ->setParameter('v', $versionId)->getSingleScalarResult();
    }
}
