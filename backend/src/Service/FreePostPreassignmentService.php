<?php

namespace App\Service;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\FreePostPreassignment;
use App\Entity\FreeSchedulePost;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\EligibilityReason;
use App\Enum\MissionAssignmentSource;
use App\Enum\MissionChangeType;
use App\Enum\MissionStatus;
use App\Enum\PreassignmentEndReason;
use App\Enum\PreassignmentStatus;
use App\Enum\ReleasedRoomSlotStatus;
use App\Exception\FreePostConflictException;
use App\Exception\InstrumentistIneligibleException;
use App\Message\MissionLifecycleChangedMessage;
use App\Message\PreassignmentNotificationMessage as Notice;
use App\Service\Availability\InstrumentistEngagementGuard;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * D-194 (lot 04) — the ONLY writer of FreePostPreassignment.
 *
 * Every change is made under the lock of its date (the room row), then of the instrumentist: the order of a reservation. A
 * reservation, a release, a withdrawal and an answer on the same date are therefore serialised, and each one re-reads the state.
 *
 * Releasing an instrumentist never touches the free post nor its dates: they stay offered to the surgeons.
 * Notifications leave after commit; a lost one never undoes a decision.
 */
class FreePostPreassignmentService
{
    /** D-3a — an answer within 7 days at most, never later than the release day. */
    public const RESPONSE_DAYS = 7;
    /** D-3c — she withdraws on her own up to this many days before, reserved or not; then through a manager. */
    public const WITHDRAW_DAYS = 14;
    /** RELEASED payload: she left by herself, nobody has to tell her. */
    public const ORIGIN_WITHDRAWAL = 'INSTRUMENTIST_WITHDRAWAL';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InstrumentistEngagementGuard $guard,
        private readonly MissionEligibilityService $eligibility,
        private readonly MissionPostDeployService $postDeploy,
        private readonly AuditService $audit,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger,
    ) {
    }

    // ── Manager ──────────────────────────────────────────────────────────────

    /**
     * Who may be proposed, date by date. Dates whose release day is already reached are listed apart: they stay reservable, without
     * a pre-assigned instrumentist, unless the manager shortens the delay of the post.
     *
     * @return array{dates: list<array<string, mixed>>, candidates: list<array<string, mixed>>}
     */
    public function candidates(FreeSchedulePost $post): array
    {
        $dates = [];
        $people = [];
        foreach ($this->futureOccurrences($post) as $slot) {
            $blocked = $this->unofferableReason($slot, ($live = $this->liveOf($slot)) !== null && $this->isOverdue($live) ? null : $live);
            $dates[] = ['occurrenceId' => $slot->getId(), 'date' => $slot->getOccurrenceDate()->format('Y-m-d'), 'selectable' => $blocked === null, 'reason' => $blocked];
            if ($blocked !== null) {
                continue;
            }
            [$start, $end] = self::interval($slot);
            foreach ($this->eligibility->evaluateRoster($slot->getSite(), $start, $end, slotType: $post->getType()) as $result) {
                $id = (int) $result->candidate->getId();
                $people[$id] ??= ['id' => $id, 'name' => self::name($result->candidate), 'dates' => []];
                $people[$id]['dates'][] = [
                    'occurrenceId' => $slot->getId(),
                    'date'         => $slot->getOccurrenceDate()->format('Y-m-d'),
                    'selectable'   => $result->eligible,
                    'reason'       => $result->eligible ? null : implode(', ', array_map(static fn (EligibilityReason $r) => $r->label(), $result->reasons)),
                ];
            }
        }
        $candidates = array_map(static function (array $p): array {
            $p['eligibleCount'] = count(array_filter($p['dates'], static fn (array $d) => $d['selectable']));
            $p['total'] = count($p['dates']);

            return $p;
        }, array_values($people));
        usort($candidates, static fn (array $a, array $b) => [$b['eligibleCount'], $a['name']] <=> [$a['eligibleCount'], $b['name']]);

        return ['dates' => $dates, 'candidates' => $candidates];
    }

    /**
     * One proposal for several dates. A date that cannot be proposed any more is returned with its reason, the others are sent.
     *
     * @param list<int> $occurrenceIds
     * @return array{offered: list<FreePostPreassignment>, skipped: list<array{occurrenceId: int, date: ?string, message: string}>}
     */
    public function offer(FreeSchedulePost $post, int $instrumentistId, array $occurrenceIds, User $manager): array
    {
        $occurrenceIds = array_values(array_unique(array_filter($occurrenceIds, static fn (int $id) => $id > 0)));
        sort($occurrenceIds);
        if ($occurrenceIds === []) {
            throw new BadRequestHttpException('Choisissez au moins une date à proposer.');
        }
        $person = $this->em->find(User::class, $instrumentistId);
        if ($person === null || !in_array('ROLE_INSTRUMENTIST', $person->getRoles(), true)) {
            throw new NotFoundHttpException('Instrumentiste introuvable.');
        }
        $ref = bin2hex(random_bytes(16));
        $this->expireDue($post);
        $offered = $skipped = [];
        foreach ($occurrenceIds as $id) {
            $slot = $this->em->find(ReleasedOperatingRoomSlot::class, $id);
            if ($slot === null || $slot->getFreePost()?->getId() !== $post->getId()) {
                throw new NotFoundHttpException('Cette date ne fait pas partie du poste libre.');
            }
            try {
                $this->transactional(function () use ($slot, $person, $manager, $ref, &$offered): void {
                    $this->lockSlot($slot);
                    if (($reason = $this->unofferableReason($slot, $this->liveOf($slot))) !== null) {
                        throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, $reason);
                    }
                    $this->assertEligible($slot, $person);
                    $now = Clock::get()->now();
                    $releaseOn = $this->releaseDay($slot);
                    $row = new FreePostPreassignment($slot, $person, $ref, $manager, $now, min($now->modify(sprintf('+%d days', self::RESPONSE_DAYS)), self::startOfDay($releaseOn)), $releaseOn);
                    $this->em->persist($row);
                    $this->em->flush();
                    $this->trace($row, $manager);
                    $offered[] = $row;
                });
            } catch (FreePostConflictException|InstrumentistIneligibleException $e) {
                $skipped[] = ['occurrenceId' => $id, 'date' => $slot->getOccurrenceDate()->format('Y-m-d'), 'message' => $e->getMessage()];
            }
        }
        $this->notify(Notice::OFFERED, $offered, $manager);

        return ['offered' => $offered, 'skipped' => $skipped];
    }

    /** A manager frees her, whatever the date. Reserved already: the usual mission workflow applies, not this one. */
    public function releaseByManager(FreePostPreassignment $row, User $manager): void
    {
        $this->transactional(function () use ($row, $manager): void {
            $this->lockRow($row);
            if (!$row->getStatus()->isLive()) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, $row->getStatus() === PreassignmentStatus::CONVERTED
                    ? 'Cette date est devenue une mission : modifiez son affectation depuis la mission.'
                    : 'Cette préaffectation est déjà terminée.');
            }
            $this->close($row, PreassignmentEndReason::MANAGER_RELEASED, $manager);
        });
        $this->notify(Notice::MANAGER_RELEASED, [$row], $manager);
    }

    /** The delay of the post changed: a longer one frees the current engagements earlier, a shorter one only concerns later proposals. */
    public function onLeadDaysChanged(FreeSchedulePost $post): void
    {
        foreach ($this->liveRows('s.freePost = :post', ['post' => $post]) as $row) {
            $this->transactional(function () use ($row): void {
                $this->lockRow($row);
                if ($row->getStatus()->isLive()) {
                    $day = $this->releaseDay($row->getOccurrence());
                    $row->releaseNoLaterThan($day, self::startOfDay($day));
                    $this->em->flush();
                }
            });
        }
        $this->expireDue($post);
    }

    // ── Instrumentist ────────────────────────────────────────────────────────

    /**
     * Each date stands alone: one that became impossible never cancels the others.
     *
     * @param list<FreePostPreassignment> $rows hers (voter)
     * @return array{done: list<int>, rejected: list<array{id: int, date: string, message: string}>}
     */
    public function answer(array $rows, bool $accept, User $instrumentist): array
    {
        $done = $rejected = $answered = [];
        foreach ($rows as $row) {
            try {
                $this->transactional(function () use ($row, $accept, $instrumentist, &$answered): void {
                    $this->lockRow($row);
                    if ($row->getStatus() === ($accept ? PreassignmentStatus::ACCEPTED : PreassignmentStatus::REFUSED)) {
                        return; // double click, request sent again: the same answer
                    }
                    if ($row->getStatus() !== PreassignmentStatus::PENDING) {
                        throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette date ne vous est plus proposée.');
                    }
                    if ($this->isOverdue($row)) {
                        throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Le délai de réponse est dépassé pour cette date.');
                    }
                    if ($accept) {
                        if ($row->getOccurrence()->getStatus() !== ReleasedRoomSlotStatus::AVAILABLE) {
                            throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette date ne vous est plus proposée.');
                        }
                        $this->assertEligible($row->getOccurrence(), $instrumentist);
                        $row->accept(Clock::get()->now());
                    } else {
                        $row->refuse(Clock::get()->now());
                    }
                    $this->trace($row, $instrumentist);
                    $this->em->flush();
                    $answered[] = $row;
                });
                $done[] = (int) $row->getId();
            } catch (FreePostConflictException|InstrumentistIneligibleException $e) {
                $rejected[] = ['id' => (int) $row->getId(), 'date' => $row->getOccurrence()->getOccurrenceDate()->format('Y-m-d'), 'message' => $e->getMessage()];
            }
        }
        $this->notify(Notice::ANSWERED, $answered, $instrumentist);

        return ['done' => $done, 'rejected' => $rejected];
    }

    /**
     * D-3c — up to J-14, alone, even when a surgeon has reserved: his reservation and the mission stay, the mission goes back to
     * the usual pool (MissionPostDeployService::release(): surgeon told, eligible instrumentists solicited), the managers are told.
     */
    public function withdraw(FreePostPreassignment $row, User $instrumentist): void
    {
        $mission = null;
        $this->transactional(function () use ($row, $instrumentist, &$mission): void {
            $this->lockRow($row);
            if (!self::withdrawalOpen($row->getOccurrence())) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, sprintf('Le désistement se fait jusqu\'à %d jours avant la date. Contactez votre responsable.', self::WITHDRAW_DAYS));
            }
            if ($row->getStatus() === PreassignmentStatus::ACCEPTED) {
                $this->close($row, PreassignmentEndReason::INSTRUMENTIST_WITHDREW, $instrumentist);

                return;
            }
            if (!$this->holdsMission($row, $instrumentist)) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Vous n\'êtes plus engagée sur cette date.');
            }
            $mission = $row->getMission();
            $this->postDeploy->release($mission, $instrumentist, notify: false, reason: 'Désistement de l\'instrumentiste');
            $this->trace($row, $instrumentist, ['withdrew' => true]);
            $this->em->flush();
        });
        if ($mission !== null) {
            $this->lifecycle($mission, MissionChangeType::RELEASED, $instrumentist, [
                'fromInstrumentistId'   => $instrumentist->getId(),
                'fromInstrumentistName' => self::name($instrumentist),
                'origin'                => self::ORIGIN_WITHDRAWAL,
            ]);
        }
        $this->notify(Notice::WITHDREW, [$row], $instrumentist);
    }

    public function canWithdraw(FreePostPreassignment $row): bool
    {
        return self::withdrawalOpen($row->getOccurrence())
            && (($row->getStatus() === PreassignmentStatus::ACCEPTED && !$this->isOverdue($row)) || $this->holdsMission($row, $row->getInstrumentist()));
    }

    public static function withdrawUntil(ReleasedOperatingRoomSlot $slot): \DateTimeImmutable
    {
        return $slot->getOccurrenceDate()->modify(sprintf('-%d days', self::WITHDRAW_DAYS));
    }

    // ── Reservation by a surgeon ─────────────────────────────────────────────

    /**
     * Inside the reservation's transaction, the date locked and $mission just created (OPEN, nobody on it). Accepted and still
     * eligible for THIS mission: she gets it. Otherwise the pre-assignment yields, never the reservation.
     *
     * @return array{event: string, row: FreePostPreassignment}|null what to announce after commit
     */
    public function resolveReservation(ReleasedOperatingRoomSlot $slot, Mission $mission, User $actor): ?array
    {
        $row = $this->liveOf($slot);
        if ($row === null) {
            return null;
        }
        $this->lockPersonThenRow($row);
        if (!$row->getStatus()->isLive()) {
            return null;
        }
        if ($this->isOverdue($row)) {
            $wasPending = $row->getStatus() === PreassignmentStatus::PENDING;
            $this->expire($row);

            return ['event' => $wasPending ? Notice::NO_REPLY : Notice::RELEASED_UNRESERVED, 'row' => $row];
        }
        if ($row->getStatus() === PreassignmentStatus::PENDING) {
            $this->close($row, PreassignmentEndReason::RESERVED_BEFORE_ANSWER, $actor);

            return ['event' => Notice::RESERVED_BEFORE_ANSWER, 'row' => $row];
        }
        // Closed first: her own pre-assignment must not count as a conflict with the mission it becomes.
        $row->end(PreassignmentEndReason::INELIGIBLE_AT_RESERVATION, $actor, Clock::get()->now());
        $this->em->flush();
        try {
            // OFFER_ACCEPTED: she accepted it herself, so the surgeon may refuse her under D-151 (D-11).
            $this->postDeploy->assign($mission, $actor, (int) $row->getInstrumentist()->getId(), notify: false, source: MissionAssignmentSource::OFFER_ACCEPTED);
        } catch (InstrumentistIneligibleException $e) {
            $this->trace($row, $actor, ['reasons' => array_map(static fn (EligibilityReason $r) => $r->value, $e->getReasons())]);

            return ['event' => Notice::NOT_KEPT, 'row' => $row];
        }
        $row->convert($mission);
        $this->trace($row, $actor);

        return ['event' => Notice::CONFIRMED, 'row' => $row];
    }

    /** @param array{event: string, row: FreePostPreassignment}|null $outcome */
    public function afterReservation(?array $outcome, User $actor): void
    {
        if ($outcome === null) {
            return;
        }
        $mission = $outcome['row']->getMission();
        if ($mission === null) {
            $this->notify($outcome['event'], [$outcome['row']], $actor);

            return;
        }
        // The usual « mission attribuée » (her) and « intervention couverte » (surgeon) notifications.
        $this->lifecycle($mission, MissionChangeType::REASSIGNED, $actor, [
            'fromInstrumentistId' => null,
            'toInstrumentistId'   => $outcome['row']->getInstrumentist()->getId(),
            'toInstrumentistName' => self::name($outcome['row']->getInstrumentist()),
        ]);
    }

    // ── Reactions ────────────────────────────────────────────────────────────

    /** Nightly (and after a delay change): answers never given, and engagements nobody reserved by the release day. Idempotent. */
    public function expireDue(?FreeSchedulePost $post = null, bool $dryRun = false): int
    {
        $now = Clock::get()->now();
        $rows = $this->liveRows(
            '((p.status = :pending AND p.respondBy <= :now) OR p.releaseOn <= :today)' . ($post !== null ? ' AND s.freePost = :post' : ''),
            ['pending' => PreassignmentStatus::PENDING, 'now' => $now, 'today' => FreeSchedulePostService::today()] + ($post !== null ? ['post' => $post] : []),
        );
        if ($dryRun) {
            return count($rows);
        }
        $expired = [];
        foreach ($rows as $row) {
            $this->transactional(function () use ($row, &$expired): void {
                $this->lockRow($row);
                if ($row->getStatus()->isLive() && $this->isOverdue($row)) {
                    $this->expire($row);
                    $expired[] = $row;
                }
            });
        }
        $this->notifyExpired($expired);

        return count($expired);
    }

    /** She can no longer come: absence recorded, affiliation removed, account suspended. Nothing is restored automatically later. */
    public function endForPerson(User $person, PreassignmentEndReason $reason, ?User $actor, ?Hospital $site = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): int
    {
        $where = 'p.instrumentist = :person';
        $params = ['person' => $person];
        foreach (['s.site = :site' => ['site', $site], 's.occurrenceDate >= :from' => ['from', $from], 's.occurrenceDate <= :to' => ['to', $to]] as $clause => [$key, $value]) {
            if ($value !== null) {
                $where .= ' AND ' . $clause;
                $params[$key] = $value;
            }
        }

        $ended = $this->endAll($this->liveRows($where, $params), $reason, $actor);
        $this->notify(Notice::ENDED, $ended, $actor);

        return count($ended);
    }

    /**
     * Inside the transaction that withdraws dates or changes their hours: what she accepted no longer exists as such.
     * The caller announces the result with announceEnded() once committed.
     *
     * @param list<int> $slotIds
     * @return list<FreePostPreassignment>
     */
    public function endForChangedDates(array $slotIds, ?User $actor): array
    {
        return $slotIds === [] ? [] : $this->endAll($this->liveRows('s.id IN (:slots)', ['slots' => $slotIds]), PreassignmentEndReason::DATE_CHANGED, $actor);
    }

    /** @param list<FreePostPreassignment> $rows */
    public function announceEnded(array $rows, ?User $actor): void
    {
        $this->notify(Notice::ENDED, $rows, $actor);
    }

    /**
     * @param list<FreePostPreassignment> $rows
     * @return list<FreePostPreassignment> the ones really ended
     */
    private function endAll(array $rows, PreassignmentEndReason $reason, ?User $actor): array
    {
        $ended = [];
        foreach ($rows as $row) {
            $this->transactional(function () use ($row, $reason, $actor, &$ended): void {
                $this->lockRow($row);
                if ($row->getStatus()->isLive()) {
                    $this->close($row, $reason, $actor);
                    $ended[] = $row;
                }
            });
        }

        return $ended;
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    public function liveOf(ReleasedOperatingRoomSlot $slot): ?FreePostPreassignment
    {
        return $this->em->getRepository(FreePostPreassignment::class)->findOneBy(['liveOccurrenceId' => $slot->getId()]);
    }

    /**
     * @param list<ReleasedOperatingRoomSlot> $slots
     * @return array<int, FreePostPreassignment> the latest useful line of each date: live, or become a mission
     */
    public function bySlot(array $slots): array
    {
        $out = [];
        if ($slots !== []) {
            /** @var list<FreePostPreassignment> $rows */
            $rows = $this->em->createQueryBuilder()->select('p', 'u')->from(FreePostPreassignment::class, 'p')->join('p.instrumentist', 'u')
                ->where('p.occurrence IN (:slots)')->setParameter('slots', $slots)->orderBy('p.id', 'ASC')->getQuery()->getResult();
            foreach ($rows as $row) {
                $out[(int) $row->getOccurrence()->getId()] = $row;
            }
        }

        return $out;
    }

    /** @return list<FreePostPreassignment> hers from today: proposals, engagements, and engagements become missions she still holds */
    public function forInstrumentist(User $instrumentist): array
    {
        /** @var list<FreePostPreassignment> $rows */
        $rows = $this->em->createQueryBuilder()->select('p', 's', 'f', 'h', 'm')->from(FreePostPreassignment::class, 'p')
            ->join('p.occurrence', 's')->join('s.freePost', 'f')->leftJoin('s.site', 'h')->leftJoin('p.mission', 'm')
            ->where('p.instrumentist = :me')->andWhere('p.status IN (:useful)')->andWhere('s.occurrenceDate >= :today')
            ->setParameter('me', $instrumentist)->setParameter('today', FreeSchedulePostService::today(), 'date_immutable')
            ->setParameter('useful', [PreassignmentStatus::PENDING, PreassignmentStatus::ACCEPTED, PreassignmentStatus::CONVERTED])
            ->orderBy('s.occurrenceDate', 'ASC')->addOrderBy('p.id', 'ASC')->getQuery()->getResult();

        return array_values(array_filter($rows, fn (FreePostPreassignment $p) => $p->getStatus() === PreassignmentStatus::CONVERTED
            ? $this->holdsMission($p, $instrumentist)
            : !$this->isOverdue($p)));
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    public static function interval(ReleasedOperatingRoomSlot $slot): array
    {
        $tz = new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        $day = $slot->getOccurrenceDate()->format('Y-m-d');

        return [new \DateTimeImmutable($day . ' ' . $slot->getStartTime()?->format('H:i'), $tz), new \DateTimeImmutable($day . ' ' . $slot->getEndTime()?->format('H:i'), $tz)];
    }

    // ── Rules ────────────────────────────────────────────────────────────────

    private static function withdrawalOpen(ReleasedOperatingRoomSlot $slot): bool
    {
        return FreeSchedulePostService::today() <= self::withdrawUntil($slot);
    }

    /** A rule of dates, not of the nightly command: a proposal past its deadline or a reached release day counts at once. */
    private function isOverdue(FreePostPreassignment $row): bool
    {
        return $row->getReleaseOn() <= FreeSchedulePostService::today()
            || ($row->getStatus() === PreassignmentStatus::PENDING && $row->getRespondBy() <= Clock::get()->now());
    }

    private function holdsMission(FreePostPreassignment $row, User $instrumentist): bool
    {
        $mission = $row->getMission();

        return $row->getStatus() === PreassignmentStatus::CONVERTED && $mission !== null
            && $mission->getStatus() === MissionStatus::ASSIGNED && $mission->getInstrumentist()?->getId() === $instrumentist->getId();
    }

    private function releaseDay(ReleasedOperatingRoomSlot $slot): \DateTimeImmutable
    {
        return $slot->getOccurrenceDate()->modify(sprintf('-%d days', $slot->getFreePost()?->getReleaseLeadDays() ?? self::WITHDRAW_DAYS));
    }

    private function unofferableReason(ReleasedOperatingRoomSlot $slot, ?FreePostPreassignment $live): ?string
    {
        return match (true) {
            $slot->getStatus() === ReleasedRoomSlotStatus::CLAIMED => 'Déjà réservée par un chirurgien',
            $slot->getStatus() !== ReleasedRoomSlotStatus::AVAILABLE, $slot->getFreePost()?->isActive() !== true => 'Date retirée',
            $live !== null => sprintf('%s : %s', $live->getStatus() === PreassignmentStatus::ACCEPTED ? 'Déjà acceptée' : 'Déjà proposée', self::name($live->getInstrumentist())),
            $this->releaseDay($slot) <= FreeSchedulePostService::today() => sprintf('À moins de %d jours : réservable sans instrumentiste préaffectée', $slot->getFreePost()->getReleaseLeadDays()),
            default => null,
        };
    }

    /** Full eligibility under her lock: account, affiliation, absence, every engagement on every site. No surgeon is known yet. */
    private function assertEligible(ReleasedOperatingRoomSlot $slot, User $person): void
    {
        [$start, $end] = self::interval($slot);
        $probe = (new Mission())->setSite($slot->getSite())->setType($slot->getFreePost()->getType())->setStartAt($start)->setEndAt($end)->setStatus(MissionStatus::OPEN);
        $this->guard->guard($probe, $person, EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** @return list<ReleasedOperatingRoomSlot> */
    private function futureOccurrences(FreeSchedulePost $post): array
    {
        return $this->em->createQueryBuilder()->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.freePost = :post')->andWhere('s.occurrenceDate > :today')->andWhere('s.status <> :withdrawn')
            ->setParameter('post', $post)->setParameter('today', FreeSchedulePostService::today(), 'date_immutable')->setParameter('withdrawn', ReleasedRoomSlotStatus::WITHDRAWN)
            ->orderBy('s.occurrenceDate', 'ASC')->getQuery()->getResult();
    }

    /**
     * @param array<string, mixed> $params
     * @return list<FreePostPreassignment> by date id: two operations always lock in the same order
     */
    private function liveRows(string $where, array $params): array
    {
        $qb = $this->em->createQueryBuilder()->select('p')->from(FreePostPreassignment::class, 'p')->join('p.occurrence', 's')
            ->where('p.liveOccurrenceId IS NOT NULL')->andWhere($where)->orderBy('s.id', 'ASC');
        foreach ($params as $key => $value) {
            $qb->setParameter($key, $value, in_array($key, ['from', 'to', 'today'], true) ? 'date_immutable' : ($key === 'now' ? 'datetime_immutable' : null));
        }

        return $qb->getQuery()->getResult();
    }

    private function lockSlot(ReleasedOperatingRoomSlot $slot): void
    {
        $this->em->lock($slot, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($slot);
    }

    /**
     * Date → mission → instrumentist → pre-assignment. The instrumentist before the row: every engagement being written holds her
     * lock while it reads her accepted pre-assignments (FOR SHARE), the reverse order would deadlock with it.
     */
    private function lockRow(FreePostPreassignment $row): void
    {
        $this->lockSlot($row->getOccurrence());
        $this->em->refresh($row);
        if ($row->getMission() !== null) {
            $this->em->lock($row->getMission(), LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($row->getMission());
        }
        $this->lockPersonThenRow($row);
    }

    private function lockPersonThenRow(FreePostPreassignment $row): void
    {
        $this->guard->lock($row->getInstrumentist());
        $this->em->lock($row, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($row);
    }

    /** @param array<string, mixed> $payload */
    private function lifecycle(Mission $mission, MissionChangeType $type, User $actor, array $payload): void
    {
        $this->bus->dispatch(new MissionLifecycleChangedMessage(
            missionId: (int) $mission->getId(),
            changeType: $type,
            actorId: $actor->getId(),
            payload: $payload + ['actorId' => $actor->getId(), 'actorName' => self::name($actor)],
            occurredAt: Clock::get()->now(),
        ));
    }

    private function expire(FreePostPreassignment $row): void
    {
        $this->close($row, $row->getStatus() === PreassignmentStatus::PENDING ? PreassignmentEndReason::RESPONSE_DEADLINE : PreassignmentEndReason::RELEASE_DEADLINE, null);
    }

    private function close(FreePostPreassignment $row, PreassignmentEndReason $reason, ?User $actor): void
    {
        $row->end($reason, $actor, Clock::get()->now());
        $this->trace($row, $actor);
        $this->em->flush();
    }

    /** @param array<string, mixed> $extra */
    private function trace(FreePostPreassignment $row, ?User $actor, array $extra = []): void
    {
        $slot = $row->getOccurrence();
        $payload = [
            'preassignmentId'   => $row->getId(),
            'status'            => $row->getStatus()->value,
            'endReason'         => $row->getEndReason()?->value,
            'roomSlotId'        => $slot->getId(),
            'freePostId'        => $slot->getFreePost()?->getId(),
            'freePostTitle'     => $slot->getFreePost()?->getTitle(),
            'occurrenceDate'    => $slot->getOccurrenceDate()->format('Y-m-d'),
            'siteId'            => $slot->getSite()?->getId(),
            'siteName'          => $slot->getSite()?->getName(),
            'instrumentistId'   => $row->getInstrumentist()->getId(),
            'instrumentistName' => self::name($row->getInstrumentist()),
            'missionId'         => $row->getMission()?->getId(),
            'actorId'           => $actor?->getId(),
            'actorName'         => $actor !== null ? self::name($actor) : null,
        ] + $extra;
        // The manager who proposed stands for the system when nobody acted (audit_event.actor is mandatory).
        $by = $actor ?? $row->getOfferedBy();
        if ($row->getMission() !== null) {
            $this->audit->record($row->getMission(), $by, AuditEventType::FREE_POST_PREASSIGNMENT, $payload);
        } else {
            $this->audit->recordGlobal($by, AuditEventType::FREE_POST_PREASSIGNMENT, $payload);
        }
    }

    /** @param list<FreePostPreassignment> $rows */
    private function notifyExpired(array $rows): void
    {
        $this->notify(Notice::NO_REPLY, array_values(array_filter($rows, static fn ($r) => $r->getEndReason() === PreassignmentEndReason::RESPONSE_DEADLINE)), null);
        $this->notify(Notice::RELEASED_UNRESERVED, array_values(array_filter($rows, static fn ($r) => $r->getEndReason() === PreassignmentEndReason::RELEASE_DEADLINE)), null);
    }

    /** @param list<FreePostPreassignment> $rows one message per instrumentist and per manager who proposed */
    private function notify(string $event, array $rows, ?User $actor): void
    {
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row->getInstrumentist()->getId() . '-' . $row->getOfferedBy()->getId()][] = (int) $row->getId();
        }
        foreach ($groups as $ids) {
            try {
                $this->bus->dispatch(new Notice($event, $ids, $actor?->getId(), bin2hex(random_bytes(16))));
            } catch (\Throwable $e) {
                $this->logger->error('FreePostPreassignment: notification dispatch failed', ['event' => $event, 'ids' => $ids, 'error' => $e->getMessage()]);
            }
        }
    }

    private static function startOfDay(\DateTimeImmutable $day): \DateTimeImmutable
    {
        // Stored like every instant, in the server's zone: a datetime column keeps no zone.
        return (new \DateTimeImmutable($day->format('Y-m-d') . ' 00:00', new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE)))
            ->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    }

    private static function name(User $user): string
    {
        return trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? '')) ?: (string) $user->getEmail();
    }

    /** Every refusal is raised before the first write: a connection rollback suffices and the EntityManager stays open. */
    private function transactional(callable $work): void
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $work();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }
}
