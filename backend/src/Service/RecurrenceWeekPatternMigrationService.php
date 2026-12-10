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
use Doctrine\ORM\EntityManagerInterface;

/**
 * D-195 — explicit, verifiable and reversible classification of the posts built with the
 * historical "Semaines paires / impaires" presets (B00-1), used by
 * `app:recurrence:classify-week-pattern`.
 *
 * - plan(): read only — every WEEKLY post with interval ≥ 2, its proposed classification, the
 *   occurrence dates that change in the window, and what already exists on those dates
 *   (exceptions, released rooms, linked missions) so that nothing is silently orphaned.
 * - apply() / revert(): only the posts explicitly named, only the historical presets, never a
 *   post with a draft planning covering one of its future dates, one transaction; the post is a
 *   governed entity, so every change is journaled (activity_event, before → after).
 *
 * Never touches a Mission, an occurrence exception or a released room: an already generated or
 * published mission keeps its date (R-01) — the plan lists it for a human decision instead.
 */
final class RecurrenceWeekPatternMigrationService
{
    public const CLASSIFIABLE      = 'CLASSIFIABLE';
    public const ALREADY_CLASSIFIED = 'ALREADY_CLASSIFIED';
    public const REAL_ALTERNATION  = 'REAL_ALTERNATION';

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
            $rule     = $post->getRecurrence();
            $proposed = $this->classifier->legacyPresetPattern($rule);
            $status   = $rule->getWeekPattern() !== null ? self::ALREADY_CLASSIFIED
                : ($proposed !== null ? self::CLASSIFIABLE : self::REAL_ALTERNATION);

            $added = $removed = [];
            if ($proposed !== null) {
                $target = clone $rule;
                $this->classifier->applyIso($target, $proposed);
                $now  = $this->dates($rule, $post, $from, $to);
                $next = $this->dates($target, $post, $from, $to);
                $added   = array_values(array_diff($next, $now));
                $removed = array_values(array_diff($now, $next));
            }

            $rows[] = [
                'postId'          => (int) $post->getId(),
                'active'          => $post->isActive(),
                'surgeonId'       => $post->getSurgeon()?->getId(),
                'siteId'          => $post->getSite()?->getId(),
                'period'          => $post->getPeriod()->value,
                'weekdays'        => $rule->getWeekdays(),
                'interval'        => $rule->getInterval(),
                'anchorDate'      => $rule->getAnchorDate()->format('Y-m-d'),
                'weekPattern'     => $rule->getWeekPattern()?->value,
                'status'          => $status,
                'proposedPattern' => $proposed?->value,
                'datesAdded'      => $added,
                'datesRemoved'    => $removed,
                'draftVersionIds' => $this->coveringDraftVersionIds($post, $today),
                'affected'        => $this->existingOnDates($post, array_merge($added, $removed)),
            ];
        }

        return $rows;
    }

    /**
     * @param int[] $postIds explicit list, required
     * @return array{applied: int[], skipped: array<int, string>}
     */
    public function apply(array $postIds, ?\DateTimeImmutable $today = null): array
    {
        return $this->change($postIds, $today ?? new \DateTimeImmutable('today'), revert: false);
    }

    /**
     * Exact inverse of apply() for the named posts: ISO_ODD → anchor 2024-01-01, ISO_EVEN →
     * 2024-01-08, pattern NULL (historical behaviour). Only posts in the canonical ISO form.
     *
     * @param int[] $postIds explicit list, required
     * @return array{applied: int[], skipped: array<int, string>}
     */
    public function revert(array $postIds, ?\DateTimeImmutable $today = null): array
    {
        return $this->change($postIds, $today ?? new \DateTimeImmutable('today'), revert: true);
    }

    /** @return array{applied: int[], skipped: array<int, string>} */
    private function change(array $postIds, \DateTimeImmutable $today, bool $revert): array
    {
        if ($postIds === []) {
            throw new \InvalidArgumentException('Au moins un poste doit être nommé explicitement.');
        }

        return $this->em->wrapInTransaction(function () use ($postIds, $today, $revert): array {
            $applied = [];
            $skipped = [];
            foreach (array_values(array_unique(array_map('intval', $postIds))) as $id) {
                $post = $this->em->find(SurgeonSchedulePost::class, $id, \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
                if ($post === null) {
                    $skipped[$id] = 'poste introuvable';
                    continue;
                }
                $this->em->refresh($post);
                $rule = $post->getRecurrence();

                if ($this->coveringDraftVersionIds($post, $today) !== []) {
                    $skipped[$id] = 'un planning brouillon couvre une date future de ce poste : le terminer ou le supprimer d\'abord';
                    continue;
                }

                if ($revert) {
                    $pattern = $rule->getWeekPattern();
                    if ($pattern === null || !$pattern->isIsoParity()
                        || $rule->getAnchorDate()->format('Y-m-d') !== $this->classifier->canonicalAnchor($pattern)->format('Y-m-d')) {
                        $skipped[$id] = 'pas une classification ISO canonique : rien à annuler';
                        continue;
                    }
                    $restored = clone $rule;
                    $restored->setWeekPattern(null);
                    $restored->setInterval(2);
                    $restored->setAnchorDate($this->classifier->legacyAnchor($pattern));
                    $post->setRecurrence($restored);
                } else {
                    if ($rule->getWeekPattern() !== null) {
                        $skipped[$id] = 'déjà classé (' . $rule->getWeekPattern()->value . ')';
                        continue;
                    }
                    $pattern = $this->classifier->legacyPresetPattern($rule);
                    if ($pattern === null) {
                        $skipped[$id] = 'pas un ancien modèle pair / impair (alternance réelle ou autre récurrence) : jamais converti';
                        continue;
                    }
                    // A new embeddable instance so that Doctrine's change set sees every column.
                    $classified = clone $rule;
                    $this->classifier->applyIso($classified, $pattern);
                    $post->setRecurrence($classified);
                }
                $applied[] = $id;
            }
            $this->em->flush();

            return ['applied' => $applied, 'skipped' => $skipped];
        });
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
     * What already exists on the dates that would change — reported, never modified.
     *
     * @param string[] $dates
     * @return list<string>
     */
    private function existingOnDates(SurgeonSchedulePost $post, array $dates): array
    {
        if ($dates === []) {
            return [];
        }
        $days = array_values($dates); // Y-m-d strings, compared with DATE columns
        $out = [];

        foreach ($this->em->createQueryBuilder()->select('e')->from(PlanningOccurrenceException::class, 'e')
            ->where('e.post = :post')->andWhere('e.occurrenceDate IN (:days)')
            ->setParameter('post', $post)->setParameter('days', $days, \Doctrine\DBAL\ArrayParameterType::STRING)
            ->getQuery()->getResult() as $e) {
            $out[] = sprintf('exception #%d (%s) le %s', $e->getId(), $e->getType()->value, $e->getOccurrenceDate()->format('Y-m-d'));
        }
        foreach ($this->em->createQueryBuilder()->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.postId = :pid')->andWhere('s.occurrenceDate IN (:days)')
            ->setParameter('pid', $post->getId())->setParameter('days', $days, \Doctrine\DBAL\ArrayParameterType::STRING)
            ->getQuery()->getResult() as $s) {
            $out[] = sprintf('salle libérée #%d (%s) le %s', $s->getId(), $s->getStatus()->value, $s->getOccurrenceDate()->format('Y-m-d'));
        }
        foreach ($this->em->createQueryBuilder()->select('m')->from(Mission::class, 'm')
            ->where('m.schedulePost = :post')->andWhere('m.scheduleOccurrenceDate IN (:days)')
            ->andWhere('m.status NOT IN (:gone)')
            ->setParameter('post', $post)->setParameter('days', $days, \Doctrine\DBAL\ArrayParameterType::STRING)
            ->setParameter('gone', [MissionStatus::CANCELLED, MissionStatus::REJECTED])
            ->getQuery()->getResult() as $m) {
            $out[] = sprintf('mission #%d (%s) le %s', $m->getId(), $m->getStatus()->value, $m->getScheduleOccurrenceDate()?->format('Y-m-d'));
        }

        return $out;
    }
}
