<?php

namespace App\Service;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\FreeSchedulePost;
use App\Entity\Hospital;
use App\Entity\RecurrenceRule;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\FreePostOccurrenceWithdrawReason;
use App\Enum\MissionType;
use App\Enum\RecurrenceWeekPattern;
use App\Enum\ReleasedRoomSlotSource;
use App\Enum\ReleasedRoomSlotStatus;
use App\Enum\ShiftPeriod;
use App\Exception\FreePostConflictException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * D-194 (Batch 02) — the only writer of `FreeSchedulePost` and of its occurrences (rows of
 * `released_operating_room_slot` with source FREE_POST).
 *
 * **A free post never creates a Mission.** It creates availabilities: its occurrences, on a rolling
 * horizon of HORIZON_WEEKS weeks from today, in the existing « Salles disponibles » table. A Mission
 * exists only once a surgeon has reserved an occurrence (Batch 03).
 *
 * **Recurrence.** Same rule embeddable, same validation (RecurrenceRuleBuilder, D-197: every week or
 * one week out of two from a reference date, never an ISO parity) and same engine
 * (RecurrenceExpander) as the nominative posts.
 *
 * **Materialization (D-9, validated 2026-12-24).** Synchronous on create / update / reactivate, in the
 * same transaction, then extended daily by `app:free-posts:materialize` (production cron enabled
 * separately). Idempotent: identity (free_post_id, occurrence_date) is UNIQUE and every insert is
 * `ON DUPLICATE KEY UPDATE id = id` — never a duplicate, whoever runs concurrently.
 *
 * **Never destructive.** A synchronisation only ever:
 * - inserts a missing occurrence (AVAILABLE);
 * - withdraws an AVAILABLE occurrence the post no longer produces (POST_CHANGED / POST_DEACTIVATED);
 * - restores an occurrence it had itself withdrawn for those reasons once the post produces it again;
 * - moves to the post's new hours an unreserved occurrence that still had the post's previous hours.
 * A RESERVED occurrence (CLAIMED) is never withdrawn, re-timed nor deleted (D-15 / D-2: its
 * cancellation goes through the manager); it is reported in the impact instead. A manager's own
 * exception (MANAGER_EXCEPTION) and a one-off schedule are never undone. Past occurrences are never
 * touched. No row is ever deleted.
 *
 * **Locks.** Post row (PESSIMISTIC_WRITE), then its future occurrences (SELECT … FOR UPDATE): the
 * reservation (Batch 03) locks one occurrence, never the post — no cycle.
 */
class FreeSchedulePostService
{
    /** D-194 / A-H — rolling horizon of materialized occurrences (≈ one quarter). */
    public const HORIZON_WEEKS = 13;

    /** Occurrences listed by the form's preview (same count as the nominative posts). */
    public const PREVIEW_COUNT = 6;

    /** A delay beyond the horizon would make every date impossible to propose. */
    public const MAX_RELEASE_LEAD_DAYS = 60;

    private const WEEKDAY_TITLES = [1 => 'Lundi', 2 => 'Mardi', 3 => 'Mercredi', 4 => 'Jeudi', 5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche'];
    private const PERIOD_TITLES = ['MATIN' => ' matin', 'APRES_MIDI' => ' après-midi', 'JOURNEE' => ''];

    private readonly RecurrenceRuleBuilder $rules;
    private readonly RecurrenceExpander $expander;
    private readonly ConvertedPostOccupancy $occupancy;

    /** @var list<\App\Entity\FreePostPreassignment> ended by the running transaction, announced once it is committed */
    private array $endedPreassignments = [];
    private ?User $actor = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AuditService $audit,
        // D-194 (lot 04) — optional only for the hand-wired tests; always autowired.
        private readonly ?FreePostPreassignmentService $preassignments = null,
    ) {
        $this->rules = new RecurrenceRuleBuilder();
        $this->expander = new RecurrenceExpander();
        $this->occupancy = new ConvertedPostOccupancy($em);
    }

    // ── Posts ────────────────────────────────────────────────────────────────

    /**
     * @param array{title: string, siteId: int, period: ShiftPeriod, startTime?: ?\DateTimeImmutable, endTime?: ?\DateTimeImmutable,
     *   startDate: \DateTimeImmutable, endDate?: ?\DateTimeImmutable, recurrence: array} $input
     */
    public function create(array $input, User $actor): FreeSchedulePost
    {
        $site = $this->resolveSite($input['siteId']);
        $config = $this->periodConfig($site, $input['period']);
        [$startTime, $endTime] = $this->resolveHours($input['startTime'] ?? null, $input['endTime'] ?? null, $config);
        $this->assertDateRange($input['startDate'], $input['endDate'] ?? null);
        $rule = $this->rules->buildRecurrence($input['recurrence'] ?? []);
        if (RecurrenceRuleBuilder::explicitPattern($input['recurrence'] ?? [])) {
            $this->rules->assertReferenceDate($rule);
        }

        $post = (new FreeSchedulePost())
            ->setTitle($this->normalizeTitle($input['title'] ?? ''))
            ->setSite($site)
            ->setType(MissionType::BLOCK)
            ->setPeriod($input['period'])
            ->setStartTime($startTime)
            ->setEndTime($endTime)
            ->setRecurrence($rule)
            ->setStartDate($input['startDate'])
            ->setEndDate($input['endDate'] ?? null)
            ->setReleaseLeadDays(self::leadDays($input['releaseLeadDays'] ?? 14))
            ->setCreatedBy($actor);

        $this->transactional(function () use ($post): void {
            $this->em->persist($post);
            $this->em->flush();
            $this->synchronize($post, null);
        });

        return $post;
    }

    /**
     * Lot 02b — the free post that takes over a nominative post from $from, inside the caller's
     * transaction (FreePostConversionService). Same site, period, rotation and end. The withheld dates
     * (still occupied, or cancelled) are written first as WITHDRAWN, even past the horizon: the daily
     * materialization must never offer a room a published mission still uses.
     *
     * @param list<string> $withheld dates YYYY-MM-DD
     */
    public function createFromPostInTransaction(SurgeonSchedulePost $source, \DateTimeImmutable $from, ?string $title, array $withheld, User $actor): FreeSchedulePost
    {
        $site = $source->getSite();
        $config = $this->periodConfig($site, $source->getPeriod());
        $title = $title !== null && trim($title) !== '' ? $title : self::suggestTitle($source->getRecurrence()->getWeekdays(), $source->getPeriod(), $site);

        $post = (new FreeSchedulePost())
            ->setTitle($this->normalizeTitle($title))
            ->setSite($site)
            ->setType($source->getType())
            ->setPeriod($source->getPeriod())
            ->setStartTime($config->getStartTime())
            ->setEndTime($config->getEndTime())
            ->setRecurrence(clone $source->getRecurrence())
            ->setStartDate($from)
            ->setEndDate($source->getEndDate())
            ->setConvertedFromPost($source)
            ->setCreatedBy($actor);
        $this->em->persist($post);
        $this->em->flush();

        foreach ($withheld as $date) {
            $this->insertOccurrence($post, $date, FreePostOccurrenceWithdrawReason::MANAGER_EXCEPTION);
        }
        $this->synchronize($post, null);

        return $post;
    }

    /**
     * Title, period, hours, dates and recurrence. Never the status (dedicated endpoints) nor the
     * site (an occurrence already reserved there would change hospital: create another post).
     *
     * @return array{post: FreeSchedulePost, impact: array<string, mixed>}
     */
    public function update(FreeSchedulePost $post, array $input, ?User $actor = null): array
    {
        $this->actor = $actor;
        if (isset($input['siteId']) && $input['siteId'] !== $post->getSite()?->getId()) {
            throw new BadRequestHttpException('Le site d\'un poste libre ne se modifie pas : désactivez-le et créez un poste libre sur l\'autre site.');
        }

        $impact = [];
        $previousLead = $post->getReleaseLeadDays();
        $this->transactional(function () use ($post, $input, &$impact, &$previousLead): void {
            $this->em->lock($post, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($post);

            $previousHours = [$post->getStartTime(), $post->getEndTime()];
            $previousLead = $post->getReleaseLeadDays();
            $this->applyChanges($post, $input);
            $post->touch(Clock::get()->now());
            $this->em->flush();

            $impact = $this->synchronize($post, $previousHours);
        });
        if ($previousLead !== $post->getReleaseLeadDays()) {
            $this->preassignments?->onLeadDaysChanged($post);
        }

        return ['post' => $post, 'impact' => $impact];
    }

    /**
     * ACTIVE → INACTIVE. Future AVAILABLE occurrences withdrawn (POST_DEACTIVATED); reserved ones
     * stay reserved (a reservation is an operational reality), reported in the impact.
     *
     * @return array<string, mixed> impact
     */
    public function deactivate(FreeSchedulePost $post, ?User $actor = null): array
    {
        $this->actor = $actor;
        $impact = [];
        $this->transactional(function () use ($post, &$impact): void {
            $this->em->lock($post, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($post);
            if (!$post->isActive()) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Ce poste libre est déjà inactif.');
            }
            $post->markInactive();
            $post->touch(Clock::get()->now());
            $this->em->flush();
            $impact = $this->synchronize($post, null);
        });

        return $impact;
    }

    /** INACTIVE → ACTIVE: the horizon is materialized again, occurrences withdrawn by the deactivation come back. */
    public function reactivate(FreeSchedulePost $post): array
    {
        $impact = [];
        $this->transactional(function () use ($post, &$impact): void {
            $this->em->lock($post, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($post);
            if ($post->isActive()) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Ce poste libre est déjà actif.');
            }
            $post->markActive();
            $post->touch(Clock::get()->now());
            $this->em->flush();
            $impact = $this->synchronize($post, null);
        });

        return $impact;
    }

    /**
     * Daily extension of the horizon (`app:free-posts:materialize`) — idempotent, never destructive.
     *
     * @return array<string, mixed> impact
     */
    public function materialize(FreeSchedulePost $post): array
    {
        $impact = [];
        $this->transactional(function () use ($post, &$impact): void {
            $this->em->lock($post, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($post);
            $impact = $this->synchronize($post, null);
        });

        return $impact;
    }

    /** --dry-run of app:free-posts:materialize: the impact of materialize(), nothing written. */
    public function materializationPreview(FreeSchedulePost $post): array
    {
        return $this->plan($post, $this->futureOccurrences($post, false), null, self::today())['impact'];
    }

    /**
     * What the form shows before saving (writes nothing): the next occurrences of the configuration
     * being edited, the suggested title, the reference date, the horizon end, and — for an existing
     * post — what saving would do to its materialized occurrences (impact, reservations kept).
     *
     * @return array<string, mixed>
     */
    public function preview(array $input, ?FreeSchedulePost $post): array
    {
        $site = isset($input['siteId']) ? $this->resolveSite($input['siteId']) : $post?->getSite();
        $period = $input['period'] ?? $post?->getPeriod();
        $this->assertDateRange($input['startDate'], $input['endDate'] ?? null);
        $rule = $this->rules->buildRecurrence($input['recurrence'] ?? []);
        $rule = $post !== null ? $this->rules->keepPhase($rule, $post->getRecurrence(), true) : $rule;
        if ($post === null) {
            $this->rules->assertReferenceDate($rule);
        }

        $today = self::today();
        $dates = $this->expander->nextOccurrences($rule, $input['startDate'], $input['endDate'] ?? null, $today, self::PREVIEW_COUNT);
        $inHorizon = $this->expander->occurrences($rule, $input['startDate'], $input['endDate'] ?? null, $today, self::horizonEnd($today));

        $impact = null;
        if ($post !== null) {
            $candidate = clone $post;
            $candidate->setRecurrence($rule)->setStartDate($input['startDate'])->setEndDate($input['endDate'] ?? null);
            if ($period instanceof ShiftPeriod) {
                $candidate->setPeriod($period);
            }
            if (isset($input['startTime'], $input['endTime'])) {
                $candidate->setStartTime($input['startTime'])->setEndTime($input['endTime']);
            }
            $impact = $this->plan($candidate, $this->futureOccurrences($post, false), [$post->getStartTime(), $post->getEndTime()], $today)['impact'];
        }

        return [
            'occurrences'      => array_map(static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'), $dates),
            'horizonEnd'       => self::horizonEnd($today)->format('Y-m-d'),
            'occurrencesInHorizon' => count($inHorizon),
            // D-197 — the rotation's reference date (a day of the post, checked above).
            'referenceDate'    => $rule->effectiveWeekPattern() === RecurrenceWeekPattern::ALTERNATING ? $rule->getAnchorDate()->format('Y-m-d') : null,
            'suggestedTitle'   => $site !== null && $period instanceof ShiftPeriod ? self::suggestTitle($rule->getWeekdays(), $period, $site) : null,
            'defaultHours'     => $site !== null && $period instanceof ShiftPeriod ? $this->defaultHours($site, $period) : null,
            'impact'           => $impact,
        ];
    }

    /** e.g. « Mercredi – CHIREC Delta », « Jeudi matin – CHIREC Delta ». The manager edits it freely. */
    public static function suggestTitle(array $weekdays, ShiftPeriod $period, Hospital $site): string
    {
        sort($weekdays);
        $days = implode(' / ', array_map(static fn (int $d) => self::WEEKDAY_TITLES[$d] ?? (string) $d, $weekdays));
        $title = sprintf('%s%s – %s', $days, self::PERIOD_TITLES[$period->value] ?? '', $site->getName() ?? '');

        return mb_substr($title, 0, FreeSchedulePost::TITLE_MAX_LENGTH);
    }

    /** @return array{startTime: string, endTime: string}|null the site's configured hours for this period */
    public function defaultHours(Hospital $site, ShiftPeriod $period): ?array
    {
        $config = $this->em->getRepository(ShiftPeriodConfig::class)->findOneBy(['site' => $site, 'period' => $period, 'active' => true]);

        return $config !== null ? ['startTime' => $config->getStartTime()->format('H:i'), 'endTime' => $config->getEndTime()->format('H:i')] : null;
    }

    // ── Occurrences (manager exceptions) ─────────────────────────────────────

    /** AVAILABLE → WITHDRAWN (MANAGER_EXCEPTION). A reserved occurrence is never withdrawn here (D-2). */
    public function withdrawOccurrence(ReleasedOperatingRoomSlot $slot, User $actor): ReleasedOperatingRoomSlot
    {
        $this->transactional(function () use ($slot, $actor): void {
            $this->lockOccurrence($slot);
            if ($slot->getStatus() === ReleasedRoomSlotStatus::CLAIMED) {
                throw new FreePostConflictException(
                    FreePostConflictException::OCCURRENCE_RESERVED,
                    'Cette date est réservée par un chirurgien : elle ne peut pas être retirée. Son annulation suit la procédure validée par un manager.',
                );
            }
            if ($slot->getStatus() !== ReleasedRoomSlotStatus::AVAILABLE) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette date est déjà retirée.');
            }
            $slot->markWithdrawn(FreePostOccurrenceWithdrawReason::MANAGER_EXCEPTION, Clock::get()->now());
            $this->endPreassignments([$slot], $actor);
            $this->audit->recordGlobal($actor, AuditEventType::ROOM_SLOT_WITHDRAWN, $this->snapshot($slot, $actor));
            $this->em->flush();
        });

        return $slot;
    }

    /** WITHDRAWN → AVAILABLE, only on an active post that still produces this date. */
    public function restoreOccurrence(ReleasedOperatingRoomSlot $slot, User $actor): ReleasedOperatingRoomSlot
    {
        $this->transactional(function () use ($slot, $actor): void {
            $this->lockOccurrence($slot);
            if ($slot->getStatus() !== ReleasedRoomSlotStatus::WITHDRAWN) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette date n\'est pas retirée.');
            }
            $post = $slot->getFreePost();
            if ($post === null || !$post->isActive() || !$this->produces($post, $slot->getOccurrenceDate())) {
                throw new FreePostConflictException(
                    FreePostConflictException::INVALID_TRANSITION,
                    'Le poste libre ne prévoit plus cette date (poste inactif ou récurrence modifiée) : elle ne peut pas être rendue.',
                );
            }
            if (($occupied = $this->stillOccupied($slot)) !== null) {
                throw new FreePostConflictException(FreePostConflictException::ROOM_OCCUPIED, $occupied);
            }
            $slot->markRestored();
            $this->audit->recordGlobal($actor, AuditEventType::ROOM_SLOT_RESTORED, $this->snapshot($slot, $actor));
            $this->em->flush();
        });

        return $slot;
    }

    /** One-off hours of an unreserved occurrence (the reserved one keeps the hours of its mission). */
    public function rescheduleOccurrence(ReleasedOperatingRoomSlot $slot, \DateTimeImmutable $startTime, \DateTimeImmutable $endTime, User $actor): ReleasedOperatingRoomSlot
    {
        if ($endTime <= $startTime) {
            throw new BadRequestHttpException('L\'heure de fin doit être postérieure à l\'heure de début.');
        }
        $this->transactional(function () use ($slot, $startTime, $endTime, $actor): void {
            $this->lockOccurrence($slot);
            if ($slot->getStatus() === ReleasedRoomSlotStatus::CLAIMED) {
                throw new FreePostConflictException(
                    FreePostConflictException::OCCURRENCE_RESERVED,
                    'Cette date est réservée par un chirurgien : ses horaires sont ceux de sa mission.',
                );
            }
            $before = [$slot->getStartTime()?->format('H:i'), $slot->getEndTime()?->format('H:i')];
            $slot->reschedule($startTime, $endTime);
            if ($before !== [$startTime->format('H:i'), $endTime->format('H:i')]) {
                $this->endPreassignments([$slot], $actor);
            }
            $this->audit->recordGlobal($actor, AuditEventType::ROOM_SLOT_RESCHEDULED, $this->snapshot($slot, $actor) + [
                'fromStartTime' => $before[0],
                'fromEndTime'   => $before[1],
            ]);
            $this->em->flush();
        });

        return $slot;
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    /** @return list<ReleasedOperatingRoomSlot> the post's materialized occurrences in [from, to], every status */
    public function occurrences(FreeSchedulePost $post, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->em->createQueryBuilder()
            ->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.freePost = :post')
            ->andWhere('s.source = :source')
            ->andWhere('s.occurrenceDate BETWEEN :from AND :to')
            ->setParameter('post', $post)
            ->setParameter('source', ReleasedRoomSlotSource::FREE_POST)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('s.occurrenceDate', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * Counters of the upcoming occurrences (from today) of each post, one query for all.
     *
     * @param FreeSchedulePost[] $posts
     * @return array<int, array{available: int, reserved: int, withdrawn: int, nextAvailable: ?string}>
     */
    public function counters(array $posts): array
    {
        $out = [];
        foreach ($posts as $post) {
            $out[(int) $post->getId()] = ['available' => 0, 'reserved' => 0, 'withdrawn' => 0, 'nextAvailable' => null];
        }
        if ($out === []) {
            return $out;
        }
        $rows = $this->em->createQueryBuilder()
            ->select('IDENTITY(s.freePost) AS postId', 's.status AS status', 'COUNT(s.id) AS n', 'MIN(s.occurrenceDate) AS firstDate')
            ->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.freePost IN (:posts)')
            ->andWhere('s.source = :source')
            ->andWhere('s.occurrenceDate >= :today')
            ->setParameter('posts', array_keys($out))
            ->setParameter('source', ReleasedRoomSlotSource::FREE_POST)
            ->setParameter('today', self::today(), Types::DATE_IMMUTABLE)
            ->groupBy('postId', 'status')
            ->getQuery()->getArrayResult();
        foreach ($rows as $row) {
            $id = (int) $row['postId'];
            $status = $row['status'] instanceof ReleasedRoomSlotStatus ? $row['status'] : ReleasedRoomSlotStatus::from((string) $row['status']);
            $key = match ($status) {
                ReleasedRoomSlotStatus::AVAILABLE => 'available',
                ReleasedRoomSlotStatus::CLAIMED   => 'reserved',
                ReleasedRoomSlotStatus::WITHDRAWN => 'withdrawn',
            };
            $out[$id][$key] = (int) $row['n'];
            if ($key === 'available') {
                $first = $row['firstDate'];
                $out[$id]['nextAvailable'] = $first instanceof \DateTimeInterface ? $first->format('Y-m-d') : substr((string) $first, 0, 10);
            }
        }

        return $out;
    }

    /** @return array{edit: bool, deactivate: bool, reactivate: bool} */
    public function allowedActions(FreeSchedulePost $post): array
    {
        return [
            'edit'       => true,
            'deactivate' => $post->isActive(),
            'reactivate' => !$post->isActive(),
        ];
    }

    /** @return array{withdraw: bool, restore: bool, reschedule: bool} manager actions on one occurrence */
    public function occurrenceAllowedActions(ReleasedOperatingRoomSlot $slot): array
    {
        $future = $slot->getOccurrenceDate() >= self::today();
        $post = $slot->getFreePost();
        $active = $post !== null && $post->isActive();

        return [
            'withdraw'   => $future && $active && $slot->getStatus() === ReleasedRoomSlotStatus::AVAILABLE,
            'restore'    => $future && $active && $slot->getStatus() === ReleasedRoomSlotStatus::WITHDRAWN
                && $this->produces($post, $slot->getOccurrenceDate()),
            'reschedule' => $future && $slot->getStatus() !== ReleasedRoomSlotStatus::CLAIMED,
        ];
    }

    public static function horizonEnd(?\DateTimeImmutable $today = null): \DateTimeImmutable
    {
        return ($today ?? self::today())->modify(sprintf('+%d days', self::HORIZON_WEEKS * 7 - 1));
    }

    /** Today in the business time zone, date-only (same as the posts' dates). */
    public static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(Clock::get()->now()->setTimezone(new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE))->format('Y-m-d'));
    }

    // ── Synchronisation ──────────────────────────────────────────────────────

    /**
     * Applies plan() to the post's future occurrences, inside the caller's transaction, post locked.
     *
     * @param array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null $previousHours the post's hours before this change
     * @return array<string, mixed> impact
     */
    private function synchronize(FreeSchedulePost $post, ?array $previousHours): array
    {
        $today = self::today();
        $existing = $this->futureOccurrences($post, true);
        $plan = $this->plan($post, $existing, $previousHours, $today);
        $now = Clock::get()->now();

        foreach ($plan['withdraw'] as [$slot, $reason]) {
            $slot->markWithdrawn($reason, $now);
        }
        foreach ($plan['restore'] as $slot) {
            $slot->markRestored();
        }
        foreach ($plan['retime'] as $slot) {
            $slot->reschedule($post->getStartTime(), $post->getEndTime());
        }
        $this->em->flush();
        $this->endPreassignments([...array_column($plan['withdraw'], 0), ...$plan['retime']], $this->actor);

        foreach ($plan['create'] as $date) {
            $this->insertOccurrence($post, $date->format('Y-m-d'));
        }

        return $plan['impact'];
    }

    /** Idempotent: a concurrent materialization of the same date is absorbed by the UNIQUE. */
    private function insertOccurrence(FreeSchedulePost $post, string $date, ?FreePostOccurrenceWithdrawReason $withdrawn = null): void
    {
        $now = Clock::get()->now()->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement(
            'INSERT INTO released_operating_room_slot
                (site_id, post_id, schedule_post_id, free_post_id, source, occurrence_date, period, start_time, end_time, surgeon_id, source_absence_id, status, created_at, withdrawn_at, withdrawn_reason)
             VALUES (:site, NULL, NULL, :post, :source, :date, :period, :start, :end, NULL, NULL, :status, :createdAt, :withdrawnAt, :withdrawnReason)
             ON DUPLICATE KEY UPDATE id = id',
            [
                'site'      => $post->getSite()?->getId(),
                'post'      => $post->getId(),
                'source'    => ReleasedRoomSlotSource::FREE_POST->value,
                'date'      => $date,
                'period'    => $post->getPeriod()->value,
                'start'     => $post->getStartTime()->format('H:i:s'),
                'end'       => $post->getEndTime()->format('H:i:s'),
                'status'    => ($withdrawn === null ? ReleasedRoomSlotStatus::AVAILABLE : ReleasedRoomSlotStatus::WITHDRAWN)->value,
                'createdAt' => $now,
                'withdrawnAt'     => $withdrawn !== null ? $now : null,
                'withdrawnReason' => $withdrawn?->value,
            ],
        );
    }

    /**
     * Lot 02b — dates of a converted post whose room is still used by what was published before the
     * conversion: date → mission, null for a room already released by an absence. One query each.
     *
     * @return array<string, ?\App\Entity\Mission>
     */
    public function occupiedDates(FreeSchedulePost $post): array
    {
        $source = $post->getConvertedFromPost();
        if ($source === null) {
            return [];
        }

        return $this->occupancy->missionsByDate($source, $post->getStartDate())
            + array_map(static fn () => null, $this->occupancy->releasedRoomsByDate($source, $post->getStartDate()));
    }

    private function stillOccupied(ReleasedOperatingRoomSlot $slot): ?string
    {
        $post = $slot->getFreePost();
        $occupied = $post !== null ? $this->occupiedDates($post) : [];
        $date = $slot->getOccurrenceDate()->format('Y-m-d');
        if (!array_key_exists($date, $occupied)) {
            return null;
        }

        return $occupied[$date] !== null
            ? sprintf('Cette salle est encore occupée par la mission de %s : annulez-la d\'abord depuis le planning.', $occupied[$date]->getSurgeon()?->getDrName() ?? 'ce poste')
            : 'Cette salle est déjà proposée à la suite d\'une absence.';
    }

    /**
     * Pure decision of a synchronisation (also the form's impact preview).
     *
     * @param list<ReleasedOperatingRoomSlot> $existing the post's occurrences from today
     * @param array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null $previousHours
     * @return array{create: list<\DateTimeImmutable>, withdraw: list<array{0: ReleasedOperatingRoomSlot, 1: FreePostOccurrenceWithdrawReason}>,
     *   restore: list<ReleasedOperatingRoomSlot>, retime: list<ReleasedOperatingRoomSlot>, impact: array<string, mixed>}
     */
    private function plan(FreeSchedulePost $post, array $existing, ?array $previousHours, \DateTimeImmutable $today): array
    {
        // Recette D-194 (A-05) — a date already published beyond today's horizon (a run with the clock
        // ahead, a shorter horizon in a later release) is judged against the rule, never withdrawn only for
        // lying past the horizon: the rule is read up to the last existing date, creation stays bounded.
        $horizonEnd = self::horizonEnd($today);
        $until = $horizonEnd;
        foreach ($existing as $slot) {
            if ($slot->getOccurrenceDate() > $until) {
                $until = $slot->getOccurrenceDate();
            }
        }
        $target = [];
        if ($post->isActive()) {
            foreach ($this->expander->occurrences($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $today, $until) as $date) {
                $target[$date->format('Y-m-d')] = $date;
            }
        }
        $withdrawReason = $post->isActive() ? FreePostOccurrenceWithdrawReason::POST_CHANGED : FreePostOccurrenceWithdrawReason::POST_DEACTIVATED;
        $automatic = [FreePostOccurrenceWithdrawReason::POST_CHANGED, FreePostOccurrenceWithdrawReason::POST_DEACTIVATED];

        $byDate = [];
        $create = $withdraw = $restore = $retime = $reservedKept = [];
        foreach ($existing as $slot) {
            $key = $slot->getOccurrenceDate()->format('Y-m-d');
            $byDate[$key] = $slot;
            $produced = isset($target[$key]);

            if ($slot->getStatus() === ReleasedRoomSlotStatus::CLAIMED) {
                if (!$produced) {
                    $reservedKept[] = ['date' => $key, 'reservedBy' => $slot->getClaimedBy()?->getDrName()];
                }
                continue; // never withdrawn, never re-timed (D-15 / D-2)
            }
            if ($slot->getStatus() === ReleasedRoomSlotStatus::AVAILABLE && !$produced) {
                $withdraw[] = [$slot, $withdrawReason];
                continue;
            }
            if ($slot->getStatus() === ReleasedRoomSlotStatus::WITHDRAWN && $produced && in_array($slot->getWithdrawnReason(), $automatic, true)) {
                $restore[] = $slot;
            }
            if ($produced && $previousHours !== null && self::sameHours($slot, $previousHours)
                && !self::sameHours($slot, [$post->getStartTime(), $post->getEndTime()])) {
                $retime[] = $slot;
            }
        }
        foreach ($target as $key => $date) {
            if (!isset($byDate[$key]) && $date <= $horizonEnd) {
                $create[] = $date;
            }
        }

        return [
            'create'   => $create,
            'withdraw' => $withdraw,
            'restore'  => $restore,
            'retime'   => $retime,
            'impact'   => [
                'created'      => count($create),
                'withdrawn'    => count($withdraw),
                'restored'     => count($restore),
                'retimed'      => count($retime),
                // Reservations the new configuration no longer produces: kept as they are.
                'reservedKept' => $reservedKept,
                'horizonEnd'   => self::horizonEnd($today)->format('Y-m-d'),
            ],
        ];
    }

    /** @return list<ReleasedOperatingRoomSlot> */
    private function futureOccurrences(FreeSchedulePost $post, bool $lock): array
    {
        if ($post->getId() === null) {
            return [];
        }
        $query = $this->em->createQueryBuilder()
            ->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.freePost = :post')
            ->andWhere('s.source = :source')
            ->andWhere('s.occurrenceDate >= :today')
            ->setParameter('post', $post->getId())
            ->setParameter('source', ReleasedRoomSlotSource::FREE_POST)
            ->setParameter('today', self::today(), Types::DATE_IMMUTABLE)
            ->orderBy('s.id', 'ASC')
            ->getQuery();
        if ($lock) {
            // SELECT … FOR UPDATE, and the locked rows re-read over any stale copy in memory.
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE)->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true);
        }

        return $query->getResult();
    }

    private function produces(FreeSchedulePost $post, \DateTimeImmutable $date): bool
    {
        return $this->expander->occursOn($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $date);
    }

    private function lockOccurrence(ReleasedOperatingRoomSlot $slot): void
    {
        if (!$slot->isFreePostOccurrence()) {
            throw new NotFoundHttpException('Occurrence de poste libre introuvable.');
        }
        $this->em->lock($slot, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($slot);
        if ($slot->getOccurrenceDate() < self::today()) {
            throw new FreePostConflictException(FreePostConflictException::OCCURRENCE_PAST, 'Cette date est passée : elle ne se modifie plus.');
        }
    }

    /** @param array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable} $hours */
    private static function sameHours(ReleasedOperatingRoomSlot $slot, array $hours): bool
    {
        return $slot->getStartTime()?->format('H:i') === $hours[0]?->format('H:i')
            && $slot->getEndTime()?->format('H:i') === $hours[1]?->format('H:i');
    }

    // ── Validation ───────────────────────────────────────────────────────────

    private function applyChanges(FreeSchedulePost $post, array $input): void
    {
        if (array_key_exists('releaseLeadDays', $input)) {
            $post->setReleaseLeadDays(self::leadDays($input['releaseLeadDays']));
        }
        if (array_key_exists('title', $input)) {
            $post->setTitle($this->normalizeTitle($input['title']));
        }
        $site = $post->getSite();
        $period = $input['period'] ?? $post->getPeriod();
        $config = $this->periodConfig($site, $period);
        $post->setPeriod($period);

        if (isset($input['period']) || array_key_exists('startTime', $input) || array_key_exists('endTime', $input)) {
            $start = $input['startTime'] ?? (isset($input['period']) ? null : $post->getStartTime());
            $end = $input['endTime'] ?? (isset($input['period']) ? null : $post->getEndTime());
            [$start, $end] = $this->resolveHours($start, $end, $config);
            $post->setStartTime($start)->setEndTime($end);
        }

        $startDate = $input['startDate'] ?? $post->getStartDate();
        $endDate = array_key_exists('endDate', $input) ? $input['endDate'] : $post->getEndDate();
        $this->assertDateRange($startDate, $endDate);
        $post->setStartDate($startDate)->setEndDate($endDate);

        if (isset($input['recurrence'])) {
            $post->setRecurrence($this->rules->keepPhase(
                $this->rules->buildRecurrence($input['recurrence']),
                $post->getRecurrence(),
                RecurrenceRuleBuilder::explicitPattern($input['recurrence']),
            ));
        }
    }

    private function normalizeTitle(mixed $title): string
    {
        $title = is_string($title) ? trim(preg_replace('/\s+/u', ' ', $title) ?? '') : '';
        if ($title === '') {
            throw new BadRequestHttpException('Le titre du poste libre est requis.');
        }
        if (mb_strlen($title) > FreeSchedulePost::TITLE_MAX_LENGTH) {
            throw new BadRequestHttpException(sprintf('Le titre ne doit pas dépasser %d caractères.', FreeSchedulePost::TITLE_MAX_LENGTH));
        }

        return $title;
    }

    private function resolveSite(int $siteId): Hospital
    {
        return $this->em->find(Hospital::class, $siteId) ?? throw new NotFoundHttpException('Site introuvable.');
    }

    /** Same rule as the nominative posts: the period must be configured (active) on the site. */
    private function periodConfig(?Hospital $site, ShiftPeriod $period): ShiftPeriodConfig
    {
        $config = $site !== null
            ? $this->em->getRepository(ShiftPeriodConfig::class)->findOneBy(['site' => $site, 'period' => $period, 'active' => true])
            : null;
        if ($config === null) {
            throw new UnprocessableEntityHttpException(sprintf('Aucune configuration active pour la période %s sur ce site.', $period->value));
        }

        return $config;
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} hours given, otherwise the site's configured hours of the period */
    private function resolveHours(?\DateTimeImmutable $start, ?\DateTimeImmutable $end, ShiftPeriodConfig $config): array
    {
        $start ??= $config->getStartTime();
        $end ??= $config->getEndTime();
        $start = new \DateTimeImmutable('1970-01-01 ' . $start->format('H:i'));
        $end = new \DateTimeImmutable('1970-01-01 ' . $end->format('H:i'));
        if ($end <= $start) {
            throw new BadRequestHttpException('L\'heure de fin doit être postérieure à l\'heure de début.');
        }

        return [$start, $end];
    }

    private function assertDateRange(\DateTimeImmutable $startDate, ?\DateTimeImmutable $endDate): void
    {
        if ($endDate !== null && $endDate < $startDate) {
            throw new BadRequestHttpException('La date de fin doit être postérieure ou égale à la date de début.');
        }
    }

    /** @return array<string, mixed> R-12: names snapshotted, no patient data (R-11) */
    private function snapshot(ReleasedOperatingRoomSlot $slot, User $actor): array
    {
        $post = $slot->getFreePost();

        return [
            'roomSlotId'     => $slot->getId(),
            'source'         => $slot->getSource()->value,
            'freePostId'     => $post?->getId(),
            'freePostTitle'  => $post?->getTitle(),
            'occurrenceDate' => $slot->getOccurrenceDate()->format('Y-m-d'),
            'period'         => $slot->getPeriod()->value,
            'startTime'      => $slot->getStartTime()?->format('H:i'),
            'endTime'        => $slot->getEndTime()?->format('H:i'),
            'siteId'         => $slot->getSite()?->getId(),
            'siteName'       => $slot->getSite()?->getName(),
            'actorId'        => $actor->getId(),
            'actorName'      => trim(($actor->getFirstname() ?? '') . ' ' . ($actor->getLastname() ?? '')) ?: $actor->getEmail(),
        ];
    }

    /**
     * Plain connection-level transaction (not wrapInTransaction(), which closes the EntityManager on
     * any exception: a 409 is an ordinary business answer — same as ReleasedRoomSlotTakeoverService).
     * Every refusal is raised before the first write, so a connection rollback suffices.
     */
    private function transactional(callable $work): void
    {
        $this->endedPreassignments = [];
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $work();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        $this->preassignments?->announceEnded($this->endedPreassignments, $this->actor);
    }

    /** @param list<ReleasedOperatingRoomSlot> $slots dates withdrawn or whose hours just changed */
    private function endPreassignments(array $slots, ?User $actor): void
    {
        $this->actor = $actor;
        $ids = array_map(static fn (ReleasedOperatingRoomSlot $s) => (int) $s->getId(), $slots);
        $this->endedPreassignments = [...$this->endedPreassignments, ...($this->preassignments?->endForChangedDates($ids, $actor) ?? [])];
    }

    private static function leadDays(mixed $days): int
    {
        if (!is_int($days) || $days < 0 || $days > self::MAX_RELEASE_LEAD_DAYS) {
            throw new BadRequestHttpException(sprintf('Le délai de libération doit être un nombre entier de jours entre 0 et %d.', self::MAX_RELEASE_LEAD_DAYS));
        }

        return $days;
    }
}
