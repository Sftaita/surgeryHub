<?php

namespace App\Tests\Functional;

use App\Entity\Absence;
use App\Entity\AuditEvent;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SiteGroup;
use App\Entity\SiteGroupMembership;
use App\Entity\SiteMembership;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\ReleasedRoomSlotSource;
use App\Enum\ShiftPeriod;
use App\Service\SurgeonAbsenceBlockOccurrenceResolver;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\WithoutErrorHandler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * D-198 — the construction editor over real HTTP: adjustments (modify, add, remove, put back),
 * before the first generation and on a saved draft, down to the published planning.
 */
final class PlanningConstructionEditorTest extends WebTestCase
{
    private const PASSWORD = 'Construction123!';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private string $token;
    private string $month;
    private \DateTimeImmutable $monday;
    private Hospital $siteA;
    private Hospital $siteB;
    private SiteGroup $group;
    private User $manager;
    private User $anne;
    private User $bruno;
    private User $ines;
    private User $iris;
    /** @var int[] */
    private array $userIds = [];
    /** @var int[] */
    private array $siteIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        $first = new \DateTimeImmutable('first day of +2 months midnight');
        $this->month  = $first->format('Y-m');
        $this->monday = $first->format('N') === '1' ? $first : $first->modify('next monday');

        $this->manager = $this->user('ROLE_MANAGER', 'Manon', true);
        $this->token   = $this->login($this->manager);
        $this->siteA = $this->site('Alpha');
        $this->siteB = $this->site('Beta');
        $this->group = (new SiteGroup())->setName('Groupe ' . bin2hex(random_bytes(3)))->setCreatedBy($this->manager);
        $this->em->persist($this->group);
        foreach ([$this->siteA, $this->siteB] as $site) {
            $m = new SiteGroupMembership();
            $m->setGroup($this->group);
            $m->setSite($site);
            $this->em->persist($m);
        }
        $this->anne  = $this->user('ROLE_SURGEON', 'Anne');
        $this->bruno = $this->user('ROLE_SURGEON', 'Bruno');
        $this->ines  = $this->user('ROLE_INSTRUMENTIST', 'Ines');
        $this->iris  = $this->user('ROLE_INSTRUMENTIST', 'Iris');
        foreach ([$this->anne, $this->bruno, $this->ines, $this->iris] as $person) {
            $this->affiliate($person, $this->siteA);
        }
        $this->affiliate($this->iris, $this->siteB);
        $this->em->flush();
        static::getContainer()->get('messenger.transport.async')->reset();
    }

    protected function tearDown(): void
    {
        $conn = $this->em->getConnection();
        $users = implode(',', $this->userIds) ?: '0';
        $sites = implode(',', $this->siteIds) ?: '0';
        $missions = implode(',', $conn->fetchFirstColumn("SELECT id FROM mission WHERE site_id IN ($sites) OR surgeon_id IN ($users)")) ?: '0';
        $versions = implode(',', $conn->fetchFirstColumn("SELECT id FROM planning_version WHERE generated_by_id IN ($users)")) ?: '0';
        foreach ([
            "DELETE FROM released_operating_room_slot WHERE site_id IN ($sites)",
            "DELETE FROM planning_occurrence_exception WHERE post_id IN (SELECT id FROM surgeon_schedule_post WHERE site_id IN ($sites))",
            "DELETE FROM planning_multi_room_confirmation WHERE planning_version_id IN ($versions)",
            "DELETE FROM planning_alert WHERE mission_id IN ($missions)",
            "DELETE FROM audit_event WHERE mission_id IN ($missions) OR actor_id IN ($users)",
            "DELETE FROM notification_event WHERE mission_id IN ($missions) OR user_id IN ($users)",
            "DELETE FROM mission_publication WHERE mission_id IN ($missions)",
            "DELETE FROM mission_assignment WHERE mission_id IN ($missions)",
            "DELETE FROM mission_communication WHERE mission_id IN ($missions)",
            "DELETE FROM mission WHERE id IN ($missions)",
            "DELETE FROM planning_deployment WHERE planning_version_id IN ($versions)",
            "DELETE FROM planning_version WHERE id IN ($versions)",
            "DELETE FROM absence WHERE user_id IN ($users)",
            "DELETE FROM surgeon_schedule_post WHERE site_id IN ($sites)",
            "DELETE FROM shift_period_config WHERE site_id IN ($sites)",
            'DELETE FROM site_group_membership WHERE group_id = ' . (int) $this->group->getId(),
            'DELETE FROM site_group WHERE id = ' . (int) $this->group->getId(),
            "DELETE FROM site_membership WHERE user_id IN ($users)",
            "DELETE FROM user WHERE id IN ($users)",
            "DELETE FROM hospital WHERE id IN ($sites)",
        ] as $sql) {
            try { $conn->executeStatement($sql); } catch (\Throwable) { /* best effort */ }
        }
        parent::tearDown();
    }

    // ── §7.1–7.4 — modification of one occurrence, before and after the first generation ─────

    /** @return iterable<string, array{0: list<string>}> */
    public static function changedFields(): iterable
    {
        yield 'surgeon only' => [['surgeonId']];
        yield 'site only' => [['siteId']];
        yield 'instrumentist only' => [['instrumentistId']];
        yield 'surgeon, site and instrumentist' => [['surgeonId', 'siteId', 'instrumentistId']];
        yield 'hours only' => [['startTime', 'endTime']];
        yield 'to staff later' => [['noInstrumentist']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('changedFields')]
    #[WithoutErrorHandler]
    public function test_modifying_one_occurrence_changes_it_alone(array $fields): void
    {
        $post   = $this->post($this->anne, $this->siteA, $this->iris, weeks: 2);
        $before = $this->postSnapshot($post);
        $all    = ['surgeonId' => $this->bruno->getId(), 'siteId' => $this->siteB->getId(), 'instrumentistId' => $this->ines->getId(), 'startTime' => '09:00', 'endTime' => '12:30'];
        $changes = $fields === ['noInstrumentist'] ? ['instrumentistId' => null] : array_intersect_key($all, array_flip($fields));
        if (count($fields) === 3) {
            $this->affiliate($this->ines, $this->siteB);
        }

        // Before the first generation.
        $lines = $this->preview();
        self::assertCount(2, $lines);
        $key   = $lines[0]['lineKey'];
        $adjustment = $this->modify($lines[0], $changes);
        $lines = $this->preview([$adjustment]);
        $line  = $this->line($lines, $key);
        self::assertArraysContain($changes, $line);
        self::assertTrue($line['modified']);
        self::assertSame($this->anne->getId(), $line['initial']['surgeonId']);
        self::assertNotContains('BLOCKING', array_column($line['issues'], 'severity'), json_encode($line['issues']));
        self::assertFalse($lines[1]['modified'], 'the other occurrence of the same post is untouched');

        $versionId = $this->generate([$adjustment]);
        $draft     = $this->draft($versionId);
        $this->assertSameContent($lines, $draft);
        self::assertTrue($this->line($draft, $key)['modified']);
        self::assertCount(2, $this->missions($versionId));

        // Restored on the saved draft: exactly the initial values, no longer marked.
        $saved = $this->line($draft, $key);
        $this->save($versionId, [$this->modify($saved, $saved['initial'])]);
        $restored = $this->line($this->draft($versionId), $key);
        self::assertFalse($restored['modified']);
        self::assertArraysContain($saved['initial'], $restored);

        // And modified again, on the draft this time.
        $this->save($versionId, [$this->modify($restored, $changes)]);
        self::assertArraysContain($changes, $this->line($this->draft($versionId), $key));
        self::assertCount(2, $this->missions($versionId), 'never a second mission for one occurrence');
        self::assertSame($before, $this->postSnapshot($post), 'the recurring post is never modified');
        $this->assertNothingSent();
    }

    // ── §7.5–7.6 — incompatibilities ────────────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_site_change_keeps_the_people_and_says_what_is_incompatible(): void
    {
        $this->post($this->anne, $this->siteA, $this->ines);
        [$line] = $this->preview();
        $adjustment = $this->modify($line, ['siteId' => $this->siteB->getId()]);
        [$line] = $this->preview([$adjustment]);

        self::assertSame($this->ines->getId(), $line['instrumentistId'], 'never taken off silently');
        self::assertSame($this->anne->getId(), $line['surgeonId']);
        self::assertSame('CONFLICT', $line['status']);
        $issues = array_column($line['issues'], 'severity', 'code');
        self::assertSame('BLOCKING', $issues['INSTRUMENTIST_NOT_AFFILIATED']);
        self::assertSame('WARNING', $issues['SURGEON_NOT_AFFILIATED']);

        $body = $this->request('POST', '/api/planning/v2/generate', $this->scope() + ['adjustments' => [$adjustment]], 409);
        self::assertSame('PLANNING_ADJUSTMENTS_INVALID', $body['error']['code']);
        self::assertSame($line['lineKey'], $body['error']['lines'][0]['lineKey']);
        self::assertSame([], $this->allMissions(), 'nothing saved');
    }

    #[WithoutErrorHandler]
    public function test_surgeon_without_affiliation_is_only_a_warning_and_is_published_without_affiliating_anyone(): void
    {
        $this->post($this->anne, $this->siteA, null);
        [$line] = $this->preview();
        $affiliations = $this->affiliationCount();
        $versionId = $this->generate([
            $this->modify($line, ['siteId' => $this->siteB->getId()]),
            $this->addition('x1', ['siteId' => $this->siteB->getId(), 'surgeonId' => $this->bruno->getId(), 'instrumentistId' => $this->iris->getId()]),
        ]);
        foreach ($this->draft($versionId) as $l) {
            self::assertContains('SURGEON_NOT_AFFILIATED', array_column($l['issues'], 'code'));
            self::assertNotSame('CONFLICT', $l['status']);
        }
        $this->deploy($versionId);

        self::assertSame($affiliations, $this->affiliationCount());
        $surgeonToken = $this->login($this->bruno);
        $mine = $this->request('GET', '/api/missions?limit=100', null, 200, $surgeonToken);
        self::assertSame([$this->siteB->getId()], array_map(static fn (array $m) => $m['site']['id'], $mine['items']));
        // D-194 / requests — the surgeon's own actions stay limited to the affiliations.
        $slot = $this->releasedSlot($this->siteB, null);
        $this->request('POST', '/api/me/available-rooms/' . $slot->getId() . '/take-over', [], [403, 404], $surgeonToken);
    }

    #[WithoutErrorHandler]
    public function test_inter_site_conflicts_are_refused_for_both_people(): void
    {
        $this->post($this->anne, $this->siteA, $this->iris);
        $this->affiliate($this->anne, $this->siteB);
        $conflicting = $this->addition('c1', ['siteId' => $this->siteB->getId(), 'surgeonId' => $this->anne->getId(), 'instrumentistId' => $this->iris->getId()]);
        $line = $this->line($this->preview([$conflicting]), 'add:c1');
        self::assertEqualsCanonicalizing(['SURGEON_CONFLICT', 'INSTRUMENTIST_CONFLICT'], $this->blocking($line));

        // Same rule against a mission of another planning, on a site outside this one.
        $elsewhere = $this->site('Gamma');
        $this->mission($this->bruno, $elsewhere, null, MissionStatus::ASSIGNED);
        $line = $this->line($this->preview([$this->addition('c2', ['surgeonId' => $this->bruno->getId()])]), 'add:c2');
        self::assertSame(['SURGEON_CONFLICT'], $this->blocking($line));

        $this->request('POST', '/api/planning/v2/generate', $this->scope() + ['adjustments' => [$conflicting]], 409);
    }

    #[WithoutErrorHandler]
    public function test_absence_incompatible_hours_scope_and_duplicates(): void
    {
        $this->absence($this->bruno, $this->monday);
        self::assertContains('SURGEON_ABSENT', $this->blocking($this->line($this->preview([$this->addition('a', ['surgeonId' => $this->bruno->getId()])]), 'add:a')));
        self::assertContains('INVALID_HOURS', $this->blocking($this->line($this->preview([$this->addition('b', ['startTime' => '12:00', 'endTime' => '08:00'])]), 'add:b')));

        $outside = $this->site('Delta');
        self::assertContains('SITE_OUT_OF_SCOPE', $this->blocking($this->line($this->preview([$this->addition('c', ['siteId' => $outside->getId()])]), 'add:c')));

        $consultation = ['missionType' => 'CONSULTATION'];
        $lines = $this->preview([$this->addition('d', $consultation), $this->addition('e', $consultation)]);
        self::assertSame(['DUPLICATE_CONSULTATION'], $this->blocking($this->line($lines, 'add:e')));

        $lines = $this->preview([$this->addition('f', []), $this->addition('g', ['startTime' => '06:00'])]);
        $line  = $this->line($lines, 'add:g');
        self::assertSame([], $this->blocking($line), 'two rooms remain possible');
        self::assertEqualsCanonicalizing(['DOUBLE_ROOM', 'HOURS_OUTSIDE_SITE_PERIODS'], array_column($line['issues'], 'code'));
    }

    // ── §7.7–7.9 — one-off additions ────────────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_additions_with_and_without_instrumentist_then_modified_and_removed(): void
    {
        // Same surgeon, site and nearly the same hours as the recurring post: never absorbed by it.
        $this->post($this->anne, $this->siteA, null);
        $posts = $this->rows('surgeon_schedule_post');
        $versionId = $this->generate([
            $this->addition('with', ['surgeonId' => $this->bruno->getId(), 'instrumentistId' => $this->ines->getId()]),
            $this->addition('without', ['surgeonId' => $this->anne->getId(), 'startTime' => '08:15']),
        ]);
        $draft = $this->draft($versionId);
        self::assertCount(3, $draft);
        self::assertSame(2, count(array_filter($draft, static fn (array $l) => $l['manual'])));
        self::assertSame('COVERED', $this->line($draft, 'add:with')['status']);
        self::assertSame('UNCOVERED', $this->line($draft, 'add:without')['status']);
        self::assertSame($posts, $this->rows('surgeon_schedule_post'), 'no recurring post created');

        // A replayed save of the same addition (double click, retry) adds nothing.
        $this->save($versionId, [$this->addition('with', ['surgeonId' => $this->bruno->getId(), 'instrumentistId' => $this->ines->getId()])]);
        self::assertCount(3, $this->missions($versionId));

        $this->save($versionId, [
            $this->modify($this->line($draft, 'add:with'), ['siteId' => $this->siteB->getId(), 'instrumentistId' => $this->iris->getId()]),
            ['lineKey' => 'add:without', 'action' => 'REMOVE'],
        ]);
        $draft = $this->draft($versionId);
        self::assertCount(2, $draft);
        self::assertArraysContain(['siteId' => $this->siteB->getId(), 'instrumentistId' => $this->iris->getId(), 'manual' => true], $this->line($draft, 'add:with'));
        $this->save($versionId, []);
        self::assertCount(2, $this->missions($versionId));
        $this->assertNothingSent();
    }

    // ── §7.10–7.13 — recalculation, removals, regeneration ──────────────────────────────────

    #[WithoutErrorHandler]
    public function test_removed_occurrence_never_comes_back_until_put_back(): void
    {
        $this->post($this->anne, $this->siteA, $this->iris, weeks: 2);
        [$first, $second] = $this->preview();
        $versionId = $this->generate([['lineKey' => $first['lineKey'], 'action' => 'REMOVE']]);
        self::assertCount(1, $this->missions($versionId));

        // Removed on the saved draft too, with the alert it may carry.
        $this->em->getConnection()->executeStatement(
            "INSERT INTO planning_alert (mission_id, type, status, snapshot_json, detected_at) SELECT id, 'SURGEON_CONFLICT', 'OPEN', '{}', NOW() FROM mission WHERE planning_version_id = ?", [$versionId]);
        $this->save($versionId, [['lineKey' => $second['lineKey'], 'action' => 'REMOVE']]);
        self::assertCount(0, $this->missions($versionId));

        for ($i = 0; $i < 2; $i++) {
            $draft = $this->draft($versionId);
            self::assertSame([true, true], array_column($draft, 'removed'));
            self::assertSame(['SKIPPED', 'SKIPPED'], array_column($draft, 'status'));
            $this->save($versionId, []);
            self::assertCount(0, $this->missions($versionId), 'no save resurrects a removed occurrence');
        }

        $this->save($versionId, [['lineKey' => $second['lineKey'], 'action' => 'INCLUDE']]);
        self::assertSame([true, false], array_column($this->draft($versionId), 'removed'));
        self::assertCount(1, $this->missions($versionId));
    }

    #[WithoutErrorHandler]
    public function test_adjustments_survive_a_recalculation_and_a_changed_base_is_an_explicit_conflict(): void
    {
        $post = $this->post($this->anne, $this->siteA, $this->ines);
        $response = $this->request('POST', '/api/planning/v2/preview', $this->scope());
        $line = $response['lines'][0];
        $adjustment = $this->modify($line, ['instrumentistId' => $this->iris->getId()]);

        // The recurring post changes underneath: other instrumentist.
        $other = $this->user('ROLE_INSTRUMENTIST', 'Olga');
        $this->affiliate($other, $this->siteA);
        $this->em->find(SurgeonSchedulePost::class, $post->getId())->setInstrumentist($other);
        $this->em->flush();

        $expired = $this->request('POST', '/api/planning/v2/generate', $this->scope() + ['previewVersion' => $response['previewVersion'], 'adjustments' => [$adjustment]], 409);
        self::assertSame('PREVIEW_EXPIRED', $expired['code']);

        $line = $this->preview([$adjustment])[0];
        self::assertSame($this->iris->getId(), $line['instrumentistId'], 'the manager\'s choice is kept');
        self::assertSame(['BASE_CHANGED'], $this->blocking($line));
        self::assertSame($other->getId(), $line['issues'][0]['current']);

        // Confirmed on the current value.
        $adjustment['base']['instrumentistId'] = $other->getId();
        $versionId = $this->generate([$adjustment]);
        self::assertSame($this->iris->getId(), $this->draft($versionId)[0]['instrumentistId']);

        // A line that no longer exists: the adjustment is reported, never forgotten.
        $body = $this->request('POST', "/api/planning/v2/drafts/$versionId/evaluate", ['adjustments' => [['lineKey' => '999999_' . $this->monday->format('Y-m-d'), 'action' => 'MODIFY', 'changes' => ['startTime' => '09:00']]]]);
        self::assertSame('LINE_NOT_FOUND', $body['unresolvedAdjustments'][0]['code']);
    }

    #[WithoutErrorHandler]
    public function test_generated_then_published_matches_the_preview_and_regenerating_duplicates_nothing(): void
    {
        $post = $this->post($this->anne, $this->siteA, $this->ines, weeks: 3);
        $before = $this->postSnapshot($post);
        $lines = $this->preview();
        $adjustments = [
            $this->modify($lines[0], ['surgeonId' => $this->bruno->getId(), 'siteId' => $this->siteB->getId(), 'instrumentistId' => $this->iris->getId(), 'startTime' => '10:00']),
            ['lineKey' => $lines[1]['lineKey'], 'action' => 'REMOVE'],
            $this->addition('pub', ['surgeonId' => $this->bruno->getId(), 'date' => $this->monday->modify('+1 day')->format('Y-m-d')]),
        ];
        $expected  = $this->preview($adjustments);
        $versionId = $this->generate($adjustments);
        $this->assertSameContent($expected, $this->draft($versionId));
        $this->assertNothingSent();
        $this->deploy($versionId);

        $published = $this->missions($versionId);
        self::assertCount(3, $published);
        $actual = array_map(static fn (Mission $m) => implode('|', [$m->getStartAt()->format('Y-m-d H:i'), $m->getEndAt()->format('H:i'), $m->getSurgeon()->getId(), $m->getSite()->getId(), $m->getInstrumentist()?->getId(), $m->getStatus()->value]), $published);
        $wanted = array_map(static fn (array $l) => implode('|', [$l['date'] . ' ' . $l['startTime'], $l['endTime'], $l['surgeonId'], $l['siteId'], $l['instrumentistId'], $l['instrumentistId'] !== null ? 'ASSIGNED' : 'OPEN']), array_filter($expected, static fn (array $l) => $l['status'] !== 'SKIPPED'));
        self::assertEqualsCanonicalizing(array_values($wanted), $actual);

        // A new generation of the same month: published missions shown as they are, locked; the
        // removed occurrence still out; nothing created, nothing changed.
        $again = $this->preview();
        self::assertCount(3, $again);
        self::assertSame([$this->bruno->getId(), 'ASSIGNED'], [$this->line($again, $lines[0]['lineKey'])['surgeonId'], $this->line($again, $lines[0]['lineKey'])['existingMissionStatus']]);
        self::assertTrue($this->line($again, $lines[1]['lineKey'])['removed']);
        $body = $this->request('POST', '/api/planning/v2/preview', $this->scope() + ['adjustments' => [$this->modify($this->line($again, $lines[0]['lineKey']), ['startTime' => '11:00'])]]);
        self::assertSame('LINE_LOCKED', $body['unresolvedAdjustments'][0]['code']);
        $second = $this->generate([]);
        self::assertCount(0, $this->missions($second));
        self::assertCount(3, $this->allMissions());
        // Same result for a body without adjustments (older client).
        $this->request('DELETE', "/api/planning/versions/$second", status: 204);
        $third = $this->request('POST', '/api/planning/v2/generate', $this->scope())['versionId'];
        self::assertCount(0, $this->missions($third));
        self::assertSame($before, $this->postSnapshot($post));
    }

    #[WithoutErrorHandler]
    public function test_saving_a_draft_refreshes_its_conflict_alerts_without_notifying_anyone(): void
    {
        $this->post($this->anne, $this->siteA, null);
        $versionId = $this->generate([]);
        $elsewhere = $this->mission($this->anne, $this->siteB, null, MissionStatus::ASSIGNED);
        [$line] = $this->draft($versionId);
        self::assertSame(['SURGEON_CONFLICT'], $this->blocking($line));

        $this->save($versionId, []);
        $open = fn (): int => (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM planning_alert a JOIN mission m ON m.id = a.mission_id WHERE m.surgeon_id = ? AND a.status = 'OPEN'", [$this->anne->getId()]);
        self::assertSame(1, $open());

        // Resolved from the editor: the alert closes, still without any message.
        $this->save($versionId, [$this->modify($line, ['surgeonId' => $this->bruno->getId()])]);
        self::assertSame(0, $open());
        self::assertSame('ASSIGNED', $this->em->find(Mission::class, $elsewhere->getId())->getStatus()->value);
        $this->assertNothingSent();
    }

    #[WithoutErrorHandler]
    public function test_the_roster_follows_the_edited_surgeon_and_site(): void
    {
        $this->post($this->anne, $this->siteA, null);
        $versionId = $this->generate([]);
        [$line] = $this->draft($versionId);
        $roster = fn (int $siteId): array => array_column($this->request('POST', '/api/planning/v2/eligible-instrumentists', [
            'siteId' => $siteId, 'surgeonId' => $this->bruno->getId(), 'date' => $line['date'], 'startTime' => $line['startTime'], 'endTime' => $line['endTime'],
            'excludeMissionId' => $line['existingMissionId'],
        ])['candidates'], 'selectable', 'id');
        self::assertTrue($roster($this->siteA->getId())[$this->ines->getId()]);
        self::assertFalse($roster($this->siteB->getId())[$this->ines->getId()]);
        self::assertTrue($roster($this->siteB->getId())[$this->iris->getId()]);
    }

    #[WithoutErrorHandler]
    public function test_two_lines_may_exchange_their_instrumentists(): void
    {
        $this->post($this->anne, $this->siteA, $this->ines);
        $this->post($this->bruno, $this->siteA, $this->iris);
        $versionId = $this->generate([]);
        [$a, $b] = $this->draft($versionId);
        $this->save($versionId, [
            $this->modify($a, ['instrumentistId' => $b['instrumentistId']]),
            $this->modify($b, ['instrumentistId' => $a['instrumentistId']]),
        ]);
        $draft = $this->draft($versionId);
        self::assertSame($b['instrumentistId'], $this->line($draft, $a['lineKey'])['instrumentistId']);
        self::assertSame($a['instrumentistId'], $this->line($draft, $b['lineKey'])['instrumentistId']);
        self::assertSame(['COVERED', 'COVERED'], array_column($draft, 'status'));
    }

    // ── Rooms and D-194 ─────────────────────────────────────────────────────────────────────

    #[WithoutErrorHandler]
    public function test_room_held_by_a_replacement_surgeon_is_not_released_by_the_usual_surgeons_absence(): void
    {
        $this->post($this->anne, $this->siteA, null, weeks: 2);
        $lines = $this->preview();
        $this->generate([$this->modify($lines[0], ['surgeonId' => $this->bruno->getId()])]);
        $resolver = static::getContainer()->get(SurgeonAbsenceBlockOccurrenceResolver::class);
        $released = $resolver->resolveForWindow($this->em->find(User::class, $this->anne->getId()), $this->monday, $this->monday->modify('+7 days'));
        self::assertSame(
            [$this->monday->modify('+7 days')->format('Y-m-d')],
            array_map(static fn (array $o) => $o['date']->format('Y-m-d'), $released[$this->siteA->getId()]['occurrences']),
        );
    }

    #[WithoutErrorHandler]
    public function test_a_room_already_released_is_never_attributed_a_second_time(): void
    {
        $post = $this->post($this->anne, $this->siteA, null);
        $versionId = $this->generate([]);
        $this->absence($this->anne, $this->monday);
        $this->releasedSlot($this->siteA, $post);
        [$line] = $this->draft($versionId);
        self::assertSame(['SURGEON_ABSENT'], $this->blocking($line));
        $body = $this->request('POST', "/api/planning/v2/drafts/$versionId/evaluate", ['adjustments' => [$this->modify($line, ['surgeonId' => $this->bruno->getId()])]]);
        self::assertSame(['ROOM_ALREADY_RELEASED'], $this->blocking($body['lines'][0]));
    }

    #[WithoutErrorHandler]
    public function test_a_free_room_the_same_day_is_only_mentioned(): void
    {
        $slot = $this->releasedSlot($this->siteA, null);
        $line = $this->line($this->preview([$this->addition('r', [])]), 'add:r');
        self::assertContains('FREE_ROOM_SAME_DAY', array_column($line['issues'], 'code'));
        $this->generate([$this->addition('r', [])]);
        $this->em->clear();
        self::assertSame('AVAILABLE', $this->em->find(ReleasedOperatingRoomSlot::class, $slot->getId())->getStatus()->value);
    }

    #[WithoutErrorHandler]
    public function test_only_managers_compose_a_planning(): void
    {
        $token = $this->login($this->bruno);
        $this->request('POST', '/api/planning/v2/preview', $this->scope() + ['adjustments' => []], 403, $token);
        $versionId = $this->generate([]);
        $this->request('POST', "/api/planning/v2/drafts/$versionId/evaluate", ['adjustments' => []], 403, $token);
        $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['adjustments' => []], 403, $token);
        $this->request('POST', '/api/planning/v2/preview', $this->scope() + ['adjustments' => [['lineKey' => 'x', 'action' => 'PUBLISH']]], 400);
    }

    #[WithoutErrorHandler]
    public function test_a_published_draft_refuses_any_adjustment(): void
    {
        $this->post($this->anne, $this->siteA, null);
        $versionId = $this->generate([]);
        [$line] = $this->draft($versionId);
        $this->deploy($versionId);
        $body = $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['adjustments' => [$this->modify($line, ['startTime' => '09:00'])]], 409);
        self::assertSame('PLANNING_VERSION_NOT_DRAFT', $body['error']['code']);
    }

    // ── Review of PR #138 — removals kept whatever the request format ───────────────────────

    /** The occurrence an older client ignored (status SKIPPED, no « removed » mark). */
    #[WithoutErrorHandler]
    public function test_legacy_lines_generation_remembers_the_ignored_occurrence(): void
    {
        $this->post($this->anne, $this->siteA, $this->ines, weeks: 2);
        $lines = $this->preview();
        $key = $lines[0]['lineKey'];
        $lines[0]['status'] = 'SKIPPED';
        $versionId = $this->request('POST', '/api/planning/v2/generate', $this->scope() + ['lines' => $lines])['versionId'];
        self::assertCount(1, $this->missions($versionId));
        self::assertTrue($this->line($this->draft($versionId), $key)['removed']);

        $this->save($versionId, []);
        $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['lines' => $this->draft($versionId)]);
        self::assertCount(1, $this->missions($versionId), 'neither format recreates it');
        $this->deploy($versionId);
        self::assertTrue($this->line($this->preview(), $key)['removed'], 'nor a new generation of the month');
    }

    /** @return iterable<string, array{0: bool}> */
    public static function staleOrMissing(): iterable
    {
        yield 'the client sends the occurrence back' => [true];
        yield 'the client omits the occurrence' => [false];
    }

    #[WithoutErrorHandler]
    #[\PHPUnit\Framework\Attributes\DataProvider('staleOrMissing')]
    public function test_legacy_lines_regeneration_keeps_a_published_removal(bool $sentBack): void
    {
        $this->post($this->anne, $this->siteA, $this->ines, weeks: 2);
        $lines = $this->preview();
        $key = $lines[0]['lineKey'];
        $this->deploy($this->generate([['lineKey' => $key, 'action' => 'REMOVE']]));

        $sent = array_map(fn (array $l) => $l['lineKey'] === $key ? $lines[0] : $l, $this->preview());
        if (!$sentBack) {
            $sent = array_values(array_filter($sent, static fn (array $l) => $l['lineKey'] !== $key));
        }
        $versionId = $this->request('POST', '/api/planning/v2/generate', $this->scope() + ['lines' => $sent])['versionId'];
        self::assertCount(0, $this->missions($versionId));
        self::assertCount(1, $this->allMissions());
        self::assertTrue($this->line($this->draft($versionId), $key)['removed']);
        self::assertSame([$key], $this->removedOf($versionId), 'carried by the new version itself');
    }

    #[WithoutErrorHandler]
    public function test_legacy_lines_save_keeps_every_removal_and_never_invents_one(): void
    {
        $this->post($this->anne, $this->siteA, $this->ines);
        $versionId = $this->generate([]);
        // Two posts added since: never saved in this draft. The surgeon of the second is absent.
        $this->post($this->bruno, $this->siteA, $this->iris);
        $absent = $this->user('ROLE_SURGEON', 'Zoe');
        $this->affiliate($absent, $this->siteA);
        $this->post($absent, $this->siteA, null);
        $this->absence($absent, $this->monday);
        $stale = $this->draft($versionId);
        self::assertCount(3, $stale);
        $of = static fn (array $lines, User $surgeon): array => array_values(array_filter($lines, static fn (array $l) => $l['surgeonId'] === $surgeon->getId()))[0];
        $key = $of($stale, $this->bruno)['lineKey'];

        $ignored = array_map(static fn (array $l) => $l['lineKey'] === $key ? ['status' => 'SKIPPED'] + $l : $l, $stale);
        $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['lines' => $ignored]);
        self::assertSame([$key], $this->removedOf($versionId), 'ignored: remembered; an absence is not a removal');

        // A page opened before the removal still sends the occurrence as planned.
        $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['lines' => $stale]);
        self::assertCount(1, $this->missions($versionId));
        self::assertSame([$key], $this->removedOf($versionId));

        // Only an explicit « put back » cancels it.
        $this->save($versionId, [['lineKey' => $key, 'action' => 'INCLUDE']]);
        self::assertCount(2, $this->missions($versionId));
        self::assertSame([], $this->removedOf($versionId));
        $this->assertNothingSent();
    }

    // ── Review of PR #138 — a removal frees its instrumentist in the same save ──────────────

    /** @return iterable<string, array{0: int, 1: bool}> */
    public static function removalOrders(): iterable
    {
        foreach (['first line removed' => 0, 'last line removed' => 1] as $label => $index) {
            yield "$label, removal sent first" => [$index, true];
            yield "$label, removal sent last" => [$index, false];
        }
    }

    #[WithoutErrorHandler]
    #[\PHPUnit\Framework\Attributes\DataProvider('removalOrders')]
    public function test_a_removal_frees_its_instrumentist_whatever_the_order(int $removed, bool $removalFirst): void
    {
        $posts = [$this->anne, $this->bruno];
        foreach ($posts as $i => $surgeon) {
            $this->post($surgeon, $this->siteA, $i === $removed ? $this->ines : null);
        }
        $versionId = $this->generate([]);
        $lines = $this->draft($versionId);
        $adjustments = [
            ['lineKey' => $lines[$removed]['lineKey'], 'action' => 'REMOVE'],
            $this->modify($lines[1 - $removed], ['instrumentistId' => $this->ines->getId()]),
        ];
        $this->save($versionId, $removalFirst ? $adjustments : array_reverse($adjustments));
        $missions = $this->missions($versionId);
        self::assertCount(1, $missions);
        self::assertSame($this->ines->getId(), $missions[0]->getInstrumentist()?->getId());
        self::assertSame([$lines[$removed]['lineKey']], $this->removedOf($versionId));
        $this->assertNothingSent();
    }

    #[WithoutErrorHandler]
    #[\PHPUnit\Framework\Attributes\DataProvider('removalOrders')]
    public function test_legacy_lines_removal_frees_its_instrumentist_whatever_the_order(int $removed, bool $removalFirst): void
    {
        foreach ([$this->anne, $this->bruno] as $i => $surgeon) {
            $this->post($surgeon, $this->siteA, $i === $removed ? $this->ines : null);
        }
        $versionId = $this->generate([]);
        $lines = $this->draft($versionId);
        $lines[$removed]['status'] = 'SKIPPED';
        $lines[1 - $removed]['instrumentistId'] = $this->ines->getId();
        $sent = [$lines[$removed], $lines[1 - $removed]];
        $result = $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['lines' => $removalFirst ? $sent : array_reverse($sent)]);
        self::assertSame([], $result['rejectedAssignments']);
        self::assertSame($this->ines->getId(), $this->missions($versionId)[0]->getInstrumentist()?->getId());
    }

    #[WithoutErrorHandler]
    public function test_a_removal_frees_its_instrumentist_for_another_site_or_an_addition_and_nothing_else(): void
    {
        $this->post($this->anne, $this->siteA, $this->iris);
        $versionId = $this->generate([]);
        [$line] = $this->draft($versionId);
        $other = $this->addition('beta', ['siteId' => $this->siteB->getId(), 'surgeonId' => $this->bruno->getId(), 'instrumentistId' => $this->iris->getId()]);

        // Without the removal she is still busy (D-196): refused, nothing written.
        $body = $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['adjustments' => [$other]], 409);
        self::assertSame('PLANNING_ADJUSTMENTS_INVALID', $body['error']['code']);
        self::assertCount(1, $this->missions($versionId));

        // One impossible line: the removal of the same save is undone with it.
        $impossible = $this->addition('ines', ['siteId' => $this->siteB->getId(), 'surgeonId' => $this->bruno->getId(), 'date' => $this->monday->modify('+1 day')->format('Y-m-d'), 'instrumentistId' => $this->ines->getId()]);
        $removal = ['lineKey' => $line['lineKey'], 'action' => 'REMOVE'];
        $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['adjustments' => [$other, $removal, $impossible]], 409);
        self::assertCount(1, $this->missions($versionId));
        self::assertSame([], $this->removedOf($versionId));

        $this->save($versionId, [$other, $removal]);
        $missions = $this->missions($versionId);
        self::assertCount(1, $missions);
        self::assertSame([$this->siteB->getId(), $this->iris->getId()], [$missions[0]->getSite()->getId(), $missions[0]->getInstrumentist()?->getId()]);
        $this->deploy($versionId);
    }

    /** A group generation takes over the draft of one of its sites: the removal applies there too. */
    #[WithoutErrorHandler]
    #[\PHPUnit\Framework\Attributes\DataProvider('removalOrders')]
    public function test_generation_removes_an_existing_draft_mission_and_reuses_its_instrumentist(int $removed, bool $removalFirst): void
    {
        foreach ([$this->anne, $this->bruno] as $i => $surgeon) {
            $this->post($surgeon, $this->siteA, $i === $removed ? $this->ines : null);
        }
        $this->request('POST', '/api/planning/v2/generate', ['siteId' => $this->siteA->getId(), 'siteGroupId' => null, 'adjustments' => []] + $this->scope());
        $lines = $this->preview();
        self::assertNotNull($lines[$removed]['existingMissionId']);
        $adjustments = [
            ['lineKey' => $lines[$removed]['lineKey'], 'action' => 'REMOVE'],
            $this->modify($lines[1 - $removed], ['instrumentistId' => $this->ines->getId()]),
        ];
        $versionId = $this->generate($removalFirst ? $adjustments : array_reverse($adjustments));
        self::assertCount(1, $this->allMissions());
        self::assertSame($this->ines->getId(), $this->missions($versionId)[0]->getInstrumentist()?->getId());
        self::assertTrue($this->line($this->draft($versionId), $lines[$removed]['lineKey'])['removed']);
    }

    /** D-156 — a mission created by hand in « Missions » is never deleted by a generation. */
    #[WithoutErrorHandler]
    public function test_generation_never_deletes_a_mission_created_by_hand(): void
    {
        $this->post($this->anne, $this->siteA, $this->ines);
        $mission = $this->mission($this->anne, $this->siteA, $this->ines, MissionStatus::DRAFT);
        $mission->setStartAt($mission->getStartAt()->setTime(8, 0));
        $mission->setEndAt($mission->getEndAt()->setTime(13, 0));
        $audit = (new AuditEvent())->setMission($mission)->setActor($this->em->getReference(User::class, $this->manager->getId()))->setEventType(AuditEventType::MISSION_CREATED_MANUALLY);
        $this->em->persist($audit);
        $this->em->flush();
        [$line] = $this->preview();
        self::assertSame($mission->getId(), $line['existingMissionId']);
        $this->generate([['lineKey' => $line['lineKey'], 'action' => 'REMOVE']]);
        self::assertSame([$mission->getId()], array_map(static fn (Mission $m) => $m->getId(), $this->allMissions()));
    }

    // ── Helpers ─────────────────────────────────────────────────────────────────────────────

    private function scope(): array
    {
        [$year, $month] = explode('-', $this->month);

        return ['siteId' => null, 'siteGroupId' => $this->group->getId(), 'year' => (int) $year, 'month' => (int) $month];
    }

    private function preview(array $adjustments = []): array
    {
        return $this->request('POST', '/api/planning/v2/preview', $this->scope() + ['adjustments' => $adjustments])['lines'];
    }

    private function generate(array $adjustments): int
    {
        return $this->request('POST', '/api/planning/v2/generate', $this->scope() + ['adjustments' => $adjustments])['versionId'];
    }

    private function draft(int $versionId): array
    {
        return $this->request('GET', "/api/planning/v2/drafts/$versionId")['lines'];
    }

    private function save(int $versionId, array $adjustments): array
    {
        return $this->request('PATCH', "/api/planning/v2/drafts/$versionId", ['adjustments' => $adjustments]);
    }

    /** @return list<string> */
    private function removedOf(int $versionId): array
    {
        $this->em->clear();

        return $this->em->find(PlanningVersion::class, $versionId)->getRemovedOccurrences();
    }

    private function deploy(int $versionId): void
    {
        $this->request('POST', '/api/planning/v2/deploy', ['planningVersionId' => $versionId]);
    }

    private function modify(array $line, array $changes): array
    {
        return ['lineKey' => $line['lineKey'], 'action' => 'MODIFY', 'base' => array_intersect_key($line, $changes), 'changes' => $changes];
    }

    private function addition(string $id, array $values): array
    {
        return ['lineKey' => "add:$id", 'action' => 'ADD', 'values' => $values + [
            'date' => $this->monday->format('Y-m-d'), 'siteId' => $this->siteA->getId(), 'surgeonId' => $this->anne->getId(),
            'missionType' => 'BLOCK', 'startTime' => '08:00', 'endTime' => '13:00', 'instrumentistId' => null,
        ]];
    }

    private function line(array $lines, string $key): array
    {
        $found = array_values(array_filter($lines, static fn (array $l) => $l['lineKey'] === $key));
        self::assertCount(1, $found, "one line for $key");

        return $found[0];
    }

    /** @return list<string> */
    private function blocking(array $line): array
    {
        return array_values(array_unique(array_column(array_filter($line['issues'], static fn (array $i) => $i['severity'] === 'BLOCKING'), 'code')));
    }

    private function assertSameContent(array $expected, array $actual): void
    {
        $content = static function (array $lines): array {
            $rows = array_map(static fn (array $l) => array_intersect_key($l, array_flip(['lineKey', 'date', 'surgeonId', 'siteId', 'instrumentistId', 'startTime', 'endTime', 'missionType', 'status', 'removed', 'manual', 'modified'])), $lines);
            usort($rows, static fn (array $a, array $b) => $a['lineKey'] <=> $b['lineKey']);

            return $rows;
        };
        self::assertEquals($content($expected), $content($actual));
    }

    private static function assertArraysContain(array $expected, array $actual): void
    {
        $picked = array_intersect_key($actual, $expected);
        ksort($expected);
        ksort($picked);
        self::assertSame($expected, $picked);
    }

    private function assertNothingSent(): void
    {
        self::assertSame([], static::getContainer()->get('messenger.transport.async')->getSent(), 'no notification during construction');
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM notification_event WHERE user_id IN (' . implode(',', $this->userIds) . ')'));
    }

    /** @return Mission[] */
    private function missions(int $versionId): array
    {
        $this->em->clear();

        return $this->em->getRepository(Mission::class)->findBy(['planningVersion' => $versionId], ['startAt' => 'ASC']);
    }

    /** @return Mission[] */
    private function allMissions(): array
    {
        $this->em->clear();

        return $this->em->getRepository(Mission::class)->findBy(['site' => $this->siteIds]);
    }

    private function rows(string $table): int
    {
        return (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM $table");
    }

    private function affiliationCount(): int
    {
        return $this->rows('site_membership');
    }

    private function postSnapshot(SurgeonSchedulePost $post): array
    {
        return $this->em->getConnection()->fetchAssociative('SELECT * FROM surgeon_schedule_post WHERE id = ?', [$post->getId()]);
    }

    private function request(string $method, string $uri, ?array $body = null, int|array $status = 200, ?string $token = null): array
    {
        $this->em->clear();
        $this->client->request($method, $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token), 'CONTENT_TYPE' => 'application/json'], content: $body !== null ? json_encode($body) : null);
        $response = $this->client->getResponse();
        self::assertContains($response->getStatusCode(), (array) $status, substr((string) $response->getContent(), 0, 1500));

        return json_decode((string) $response->getContent(), true) ?? [];
    }

    private function login(User $user): string
    {
        $user = $this->em->find(User::class, $user->getId());
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em->flush();
        $this->client->request('POST', '/api/auth/login', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['email' => $user->getEmail(), 'password' => self::PASSWORD]));

        return json_decode((string) $this->client->getResponse()->getContent(), true)['token'];
    }

    private function user(string $role, string $firstname): User
    {
        $u = (new User())->setEmail('editor-' . bin2hex(random_bytes(5)) . '@surgicalhub.test');
        $u->setRoles([$role]);
        $u->setActive(true);
        $u->setFirstname($firstname);
        $u->setLastname('Test');
        $this->em->persist($u);
        $this->em->flush();
        $this->userIds[] = $u->getId();

        return $u;
    }

    private function site(string $name): Hospital
    {
        $h = (new Hospital())->setName($name . ' ' . bin2hex(random_bytes(3)));
        $this->em->persist($h);
        foreach ([[ShiftPeriod::MATIN, '08:00', '13:00'], [ShiftPeriod::APRES_MIDI, '13:00', '18:00']] as [$period, $start, $end]) {
            $c = new ShiftPeriodConfig();
            $c->setSite($h)->setPeriod($period)->setStartTime(new \DateTimeImmutable($start))->setEndTime(new \DateTimeImmutable($end));
            $this->em->persist($c);
        }
        $this->em->flush();
        $this->siteIds[] = $h->getId();

        return $h;
    }

    private function affiliate(User $user, Hospital $site): void
    {
        $m = new SiteMembership();
        $m->setUser($this->em->getReference(User::class, $user->getId()))->setSite($this->em->getReference(Hospital::class, $site->getId()))->setSiteRole(str_replace('ROLE_', '', $user->getRoles()[0]));
        $this->em->persist($m);
        $this->em->flush();
    }

    private function post(User $surgeon, Hospital $site, ?User $instrumentist, int $weeks = 1): SurgeonSchedulePost
    {
        $rule = new RecurrenceRule();
        $rule->setFrequency(RecurrenceFrequency::WEEKLY);
        $rule->setInterval(1);
        $rule->setWeekdays([1]);
        $rule->setAnchorDate($this->monday);
        $p = new SurgeonSchedulePost();
        $p->setSurgeon($this->em->getReference(User::class, $surgeon->getId()));
        $p->setSite($this->em->getReference(Hospital::class, $site->getId()));
        $p->setType(MissionType::BLOCK);
        $p->setPeriod(ShiftPeriod::MATIN);
        $p->setRecurrence($rule);
        $p->setInstrumentist($instrumentist !== null ? $this->em->getReference(User::class, $instrumentist->getId()) : null);
        $p->setStartDate($this->monday);
        $p->setEndDate($this->monday->modify('+' . ($weeks - 1) * 7 . ' days'));
        $p->setCreatedBy($this->em->getReference(User::class, $this->manager->getId()));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function mission(User $surgeon, Hospital $site, ?User $instrumentist, MissionStatus $status): Mission
    {
        $day = new \DateTimeImmutable($this->monday->format('Y-m-d'), new \DateTimeZone('Europe/Brussels'));
        $m = new Mission();
        $m->setStatus($status);
        $m->setType(MissionType::BLOCK);
        $m->setSurgeon($this->em->getReference(User::class, $surgeon->getId()));
        $m->setSite($this->em->getReference(Hospital::class, $site->getId()));
        $m->setInstrumentist($instrumentist !== null ? $this->em->getReference(User::class, $instrumentist->getId()) : null);
        $m->setStartAt($day->setTime(9, 0));
        $m->setEndAt($day->setTime(11, 0));
        $m->setSchedulePrecision(\App\Enum\SchedulePrecision::EXACT);
        $m->setCreatedBy($this->em->getReference(User::class, $this->manager->getId()));
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    private function absence(User $user, \DateTimeImmutable $day): void
    {
        $a = new Absence();
        $a->setUser($this->em->getReference(User::class, $user->getId()));
        $a->setCreatedBy($this->em->getReference(User::class, $this->manager->getId()));
        $a->setDateStart($day);
        $a->setDateEnd($day);
        $this->em->persist($a);
        $this->em->flush();
    }

    private function releasedSlot(Hospital $site, ?SurgeonSchedulePost $post): ReleasedOperatingRoomSlot
    {
        $conn = $this->em->getConnection();
        $conn->insert('released_operating_room_slot', [
            'site_id' => $site->getId(), 'post_id' => $post?->getId(), 'schedule_post_id' => $post?->getId(),
            'occurrence_date' => $this->monday->format('Y-m-d'), 'period' => 'MATIN', 'start_time' => '08:00:00', 'end_time' => '13:00:00',
            'surgeon_id' => $post !== null ? $this->anne->getId() : null, 'status' => 'AVAILABLE',
            'source' => ($post !== null ? ReleasedRoomSlotSource::ABSENCE_RELEASE : ReleasedRoomSlotSource::FREE_POST)->value,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $this->em->find(ReleasedOperatingRoomSlot::class, (int) $conn->lastInsertId());
    }
}
