<?php

namespace App\Service;

use App\Entity\Mission;
use App\Entity\PlanningOccurrenceException;
use App\Entity\PlanningVersion;
use App\Entity\RecurrenceRule;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\SurgeonSchedulePost;
use App\Enum\MissionStatus;
use App\Enum\PlanningVersionStatus;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-197 (BL-123) — rewrites the "one week out of two" posts that D-195 stored as an ISO parity
 * (ISO_ODD / ISO_EVEN, anchors 2027-01-04 / 2027-01-11) — and any historical NULL-pattern
 * preset — into their explicit continuous alternation: ALTERNATING, interval 2, original anchor
 * 2024-01-01 / 2024-01-08. Used by `app:recurrence:restore-alternation`.
 *
 * Date-neutral under D-197 (the engine already reads a legacy ISO row as that alternation): the
 * rewrite exists so that the stored data is unambiguous and stays correct for every code version,
 * a rollback to D-195 included (D-187) — an ALTERNATING rule is the alternation everywhere.
 * Inactive posts are rewritten too: a post reactivated later keeps the right phase.
 *
 * - plan(): read only — every WEEKLY post with interval ≥ 2 or a pattern, its stored and target
 *   rule, and what is linked to it but is NOT an occurrence of the corrected rule in the window
 *   (missions, exceptions, released rooms): the missions are reconciled separately
 *   (app:planning:reconcile-rotation), the rest is reported, never modified here.
 * - restore(): only the posts named explicitly, one transaction, each post locked and re-read;
 *   the post is a governed entity, so every change is journaled (activity_event, before → after).
 *   Returns the previous stored rule of each post (the command writes it to a JSON journal).
 * - revert(): from that journal, only for a post still in the exact restored form.
 *
 * Never touches a Mission, an occurrence exception or a released room.
 */
final class RecurrenceAlternationRestorationService
{
    public const TO_RESTORE   = 'TO_RESTORE';
    public const EXPLICIT     = 'EXPLICIT';

    private readonly RecurrenceWeekPatternClassifier $classifier;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RecurrenceExpander $expander,
        ?RecurrenceWeekPatternClassifier $classifier = null,
    ) {
        $this->classifier = $classifier ?? new RecurrenceWeekPatternClassifier();
    }

    /**
     * @param int[]|null $postIds null = every candidate
     * @return list<array<string, mixed>>
     */
    public function plan(\DateTimeImmutable $from, \DateTimeImmutable $to, ?array $postIds = null, ?\DateTimeImmutable $today = null): array
    {
        $today ??= new \DateTimeImmutable('today');
        $rows = [];
        foreach ($this->candidates($postIds) as $post) {
            $rule   = $post->getRecurrence();
            $target = $this->classifier->needsRestoration($rule) ? $this->classifier->restoredRule($rule) : null;
            $dates  = $this->dates($target ?? $rule, $post, $from, $to);

            $rows[] = [
                'postId'          => (int) $post->getId(),
                'active'          => $post->isActive(),
                'surgeonId'       => $post->getSurgeon()?->getId(),
                'instrumentistId' => $post->getInstrumentist()?->getId(),
                'siteId'          => $post->getSite()?->getId(),
                'period'          => $post->getPeriod()->value,
                'weekdays'        => $rule->getWeekdays(),
                'stored'          => self::describe($rule),
                'target'          => $target !== null ? self::describe($target) : null,
                'status'          => $target !== null ? self::TO_RESTORE : self::EXPLICIT,
                // Under the corrected rule — identical before and after restore() (date-neutral).
                'occurrences'     => $dates,
                'draftVersionIds' => $this->coveringDraftVersionIds($post, $today),
                'misaligned'      => $this->misaligned($post, $dates, $from, $to),
            ];
        }

        return $rows;
    }

    /**
     * @param int[] $postIds explicit list, required
     * @return array{applied: array<int, array{weekPattern: ?string, interval: int, anchorDate: string}>, skipped: array<int, string>}
     */
    public function restore(array $postIds): array
    {
        if ($postIds === []) {
            throw new \InvalidArgumentException('Au moins un poste doit être nommé explicitement.');
        }

        return $this->em->wrapInTransaction(function () use ($postIds): array {
            $applied = [];
            $skipped = [];
            foreach (array_values(array_unique(array_map('intval', $postIds))) as $id) {
                $post = $this->lockedPost($id);
                if ($post === null) {
                    $skipped[$id] = 'poste introuvable';
                    continue;
                }
                $rule = $post->getRecurrence();
                if (!$this->classifier->needsRestoration($rule)) {
                    $skipped[$id] = sprintf('déjà explicite (%s) : rien à restaurer', $rule->getWeekPattern()?->value ?? 'NULL');
                    continue;
                }
                $applied[$id] = self::describe($rule);
                $post->setRecurrence($this->classifier->restoredRule($rule));
            }
            $this->em->flush();

            return ['applied' => $applied, 'skipped' => $skipped];
        });
    }

    /**
     * @param array<int|string, array{weekPattern: ?string, interval: int, anchorDate: string}> $previous postId => rule before restore()
     * @return array{applied: int[], skipped: array<int, string>}
     */
    public function revert(array $previous): array
    {
        if ($previous === []) {
            throw new \InvalidArgumentException('Journal vide : rien à annuler.');
        }

        return $this->em->wrapInTransaction(function () use ($previous): array {
            $applied = [];
            $skipped = [];
            foreach ($previous as $id => $before) {
                $id   = (int) $id;
                $post = $this->lockedPost($id);
                if ($post === null) {
                    $skipped[$id] = 'poste introuvable';
                    continue;
                }
                $rule = $post->getRecurrence();
                $beforeRule = clone $rule;
                $beforeRule->setWeekPattern($before['weekPattern'] !== null ? RecurrenceWeekPattern::from($before['weekPattern']) : null);
                $beforeRule->setInterval((int) $before['interval']);
                $beforeRule->setAnchorDate(new \DateTimeImmutable($before['anchorDate']));
                if (!$this->classifier->needsRestoration($beforeRule)
                    || self::describe($this->classifier->restoredRule($beforeRule)) !== self::describe($rule)) {
                    $skipped[$id] = 'modifié depuis la restauration : retour arrière refusé (vérifier le journal d\'activité)';
                    continue;
                }
                $post->setRecurrence($beforeRule);
                $applied[] = $id;
            }
            $this->em->flush();

            return ['applied' => $applied, 'skipped' => $skipped];
        });
    }

    /** @return array{weekPattern: ?string, interval: int, anchorDate: string} */
    public static function describe(RecurrenceRule $rule): array
    {
        return [
            'weekPattern' => $rule->getWeekPattern()?->value,
            'interval'    => $rule->getInterval(),
            'anchorDate'  => $rule->getAnchorDate()->format('Y-m-d'),
        ];
    }

    private function lockedPost(int $id): ?SurgeonSchedulePost
    {
        $post = $this->em->find(SurgeonSchedulePost::class, $id, LockMode::PESSIMISTIC_WRITE);
        if ($post !== null) {
            $this->em->refresh($post);
        }

        return $post;
    }

    /** @return SurgeonSchedulePost[] */
    private function candidates(?array $postIds): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('p')->from(SurgeonSchedulePost::class, 'p')
            ->where('p.recurrence.frequency = :weekly')
            ->andWhere('p.recurrence.interval >= 2 OR p.recurrence.weekPattern IS NOT NULL')
            ->setParameter('weekly', RecurrenceFrequency::WEEKLY)
            ->orderBy('p.id', 'ASC');
        if ($postIds !== null) {
            $qb->andWhere('p.id IN (:ids)')->setParameter('ids', $postIds);
        }

        return $qb->getQuery()->getResult();
    }

    /** @return string[] Y-m-d */
    private function dates(RecurrenceRule $rule, SurgeonSchedulePost $post, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_map(
            static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'),
            $this->expander->occurrences($rule, $post->getStartDate(), $post->getEndDate(), $from, $to),
        );
    }

    /** @return int[] DRAFT versions whose period reaches today or later and whose sites include the post's site */
    private function coveringDraftVersionIds(SurgeonSchedulePost $post, \DateTimeImmutable $today): array
    {
        $siteId = $post->getSite()?->getId();
        /** @var PlanningVersion[] $drafts */
        $drafts = $this->em->createQueryBuilder()
            ->select('v')->from(PlanningVersion::class, 'v')
            ->where('v.status = :draft')->andWhere('v.periodEnd >= :today')
            ->setParameter('draft', PlanningVersionStatus::DRAFT)->setParameter('today', $today)
            ->getQuery()->getResult();

        $ids = [];
        foreach ($drafts as $v) {
            $sites = $v->getScopeSiteIds() ?? [];
            if ($v->getSite()?->getId() === $siteId || in_array($siteId, array_map('intval', $sites), true)) {
                $ids[] = (int) $v->getId();
            }
        }

        return $ids;
    }

    /**
     * What is linked to the post in [from, to] on a date that is NOT an occurrence of the
     * corrected rule — reported, never modified here.
     *
     * @param string[] $occurrences
     * @return list<string>
     */
    private function misaligned(SurgeonSchedulePost $post, array $occurrences, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $out = [];
        $off = static fn (\DateTimeImmutable $d) => !in_array($d->format('Y-m-d'), $occurrences, true);

        foreach ($this->em->createQueryBuilder()->select('e')->from(PlanningOccurrenceException::class, 'e')
            ->where('e.post = :post')->andWhere('e.occurrenceDate BETWEEN :from AND :to')
            ->setParameter('post', $post)->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult() as $e) {
            if ($off($e->getOccurrenceDate())) {
                $out[] = sprintf('exception #%d (%s) le %s', $e->getId(), $e->getType()->value, $e->getOccurrenceDate()->format('Y-m-d'));
            }
        }
        foreach ($this->em->createQueryBuilder()->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.postId = :pid')->andWhere('s.occurrenceDate BETWEEN :from AND :to')
            ->setParameter('pid', $post->getId())->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult() as $s) {
            if ($off($s->getOccurrenceDate())) {
                $out[] = sprintf('salle libérée #%d (%s) le %s', $s->getId(), $s->getStatus()->value, $s->getOccurrenceDate()->format('Y-m-d'));
            }
        }
        foreach ($this->em->createQueryBuilder()->select('m')->from(Mission::class, 'm')
            ->where('m.schedulePost = :post')->andWhere('m.scheduleOccurrenceDate BETWEEN :from AND :to')
            ->andWhere('m.status NOT IN (:gone)')
            ->setParameter('post', $post)->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->setParameter('gone', [MissionStatus::CANCELLED, MissionStatus::REJECTED])
            ->getQuery()->getResult() as $m) {
            if ($off($m->getScheduleOccurrenceDate())) {
                $out[] = sprintf('mission #%d (%s) le %s', $m->getId(), $m->getStatus()->value, $m->getScheduleOccurrenceDate()->format('Y-m-d'));
            }
        }

        return $out;
    }
}
