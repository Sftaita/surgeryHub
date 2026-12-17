<?php

namespace App\Service;

use App\Activity\ActivityJournal;
use App\Entity\AuditEvent;
use App\Entity\Mission;
use App\Entity\MissionClaim;
use App\Entity\MissionPublication;
use App\Entity\PlanningOccurrenceException;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\OccurrenceExceptionType;
use App\Enum\PublicationScope;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Exception\RotationReconciliationException;
use App\Service\Prestation\MissionEncodingDataGuard;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;

/**
 * D-197 (BL-123) — reconciles the published missions of the "one week out of two" posts that
 * the D-195 ISO parity placed on the wrong week (January 2027: the 53-week ISO year 2026
 * inverted every rotation). Used by `app:planning:reconcile-rotation`.
 *
 * Never regenerates anything (R-01) and never touches a post (R-02): every live mission linked
 * to an alternating post, inside the window, whose occurrence date is NOT an occurrence of the
 * corrected rule (RecurrenceExpander, continuous alternation) is matched to a free occurrence of
 * the corrected rule, and corrected in place — same id, same history:
 *
 *   1. RELINK — the date is a free occurrence of the complementary post of the same surgeon
 *      (same site, period and type: e.g. the Monday pair "one week each"): the mission keeps its
 *      date and times and takes that post's instrumentist;
 *   2. MOVE — otherwise, the post's own misplaced missions and free occurrences, both in date
 *      order, are paired one week apart: the mission keeps its instrumentist and times.
 *
 * Anything else is an AMBIGUITY, listed for a manager and never acted upon: counts that do not
 * pair, a pair more than one week apart, a post without instrumentist, an exception or a
 * released room on a source / target occurrence, a mission changed since its generation (any
 * audit record), a claim, an open targeted offer, encoded data, a started mission.
 *
 * plan() is read only and returns a hash of its actions; apply() locks the missions, recomputes
 * the plan, refuses if its hash differs from the one the operator validated or if any action
 * is blocked (absence, conflict, affiliation, exclusion — the same D-101 evaluation as every
 * manager assignment), and runs every correction in ONE transaction through
 * MissionPostDeployService::correctRecurringOccurrence() (R-04), without any notification.
 * Conflict alerts are re-synchronised for every touched mission. The returned journal (before
 * / after of each mission) drives the recap emails and revert().
 */
final class RotationReconciliationService
{
    public const MOVE   = 'MOVE';
    public const RELINK = 'RELINK';
    public const REFERENCE = 'D-197 / BL-123';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly RecurrenceExpander $expander,
        private readonly MissionEligibilityService $eligibility,
        private readonly MissionPostDeployService $postDeploy,
        private readonly PlanningConflictDetectionService $conflictDetection,
    ) {
    }

    /**
     * @param int[] $siteIds
     * @return array{window: array{from: string, to: string}, siteIds: int[], actions: list<array<string, mixed>>, ambiguities: list<array<string, mixed>>, hash: string}
     */
    public function plan(array $siteIds, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if ($siteIds === []) {
            throw new \InvalidArgumentException('Au moins un site doit être nommé explicitement.');
        }
        $now = Clock::get()->now();
        $posts = $this->alternatingPosts($siteIds);

        // Per post: corrected occurrences, linked live missions, and every (post, date) already
        // taken by a mission of any status (a cancelled occurrence stays cancelled).
        $occ = $linked = $taken = [];
        foreach ($posts as $post) {
            $pid = (int) $post->getId();
            $occ[$pid] = array_map(static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'),
                $this->expander->occurrences($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $from, $to));
            $linked[$pid] = [];
            foreach ($this->linkedMissions($post, $from, $to) as $m) {
                $date = $m->getScheduleOccurrenceDate()->format('Y-m-d');
                $taken[$pid][$date] = true;
                if (!in_array($m->getStatus(), [MissionStatus::CANCELLED, MissionStatus::REJECTED], true)) {
                    $linked[$pid][] = $m;
                }
            }
        }

        // An occurrence intentionally cancelled or moved (exception) or whose room was released is
        // never a destination: it is not free, whatever the rule says.
        $withdrawn = $this->withdrawnOccurrences(array_keys($posts), $from, $to);

        $actions = $ambiguities = [];
        $misplaced = [];
        foreach ($posts as $post) {
            $pid = (int) $post->getId();
            foreach ($linked[$pid] as $m) {
                if (!in_array($m->getScheduleOccurrenceDate()->format('Y-m-d'), $occ[$pid], true)) {
                    $misplaced[$pid][] = $m;
                }
            }
        }

        $free = function (SurgeonSchedulePost $p, string $date) use (&$taken, $occ, $withdrawn): bool {
            $pid = (int) $p->getId();

            return $p->isActive() && in_array($date, $occ[$pid] ?? [], true) && !isset($taken[$pid][$date]) && !isset($withdrawn[$pid][$date]);
        };

        // 1. RELINK on a complementary post of the same surgeon, same date.
        foreach ($misplaced as $pid => $missions) {
            foreach ($missions as $i => $m) {
                $date = $m->getScheduleOccurrenceDate()->format('Y-m-d');
                $siblings = array_values(array_filter($posts, fn (SurgeonSchedulePost $q) => $q->getId() !== $pid
                    && $q->getSurgeon()?->getId() === $m->getSurgeon()?->getId()
                    && $q->getSite()?->getId() === $m->getSite()?->getId()
                    && $q->getPeriod() === $m->getSchedulePost()->getPeriod()
                    && $q->getType() === $m->getType()
                    && $free($q, $date)));
                if (count($siblings) > 1) {
                    $ambiguities[] = $this->ambiguity($m, sprintf('plusieurs postes complémentaires libres le %s (%s)', $date, implode(', ', array_map(static fn ($q) => '#' . $q->getId(), $siblings))));
                    unset($misplaced[$pid][$i]);
                    continue;
                }
                if (count($siblings) === 1) {
                    $q = $siblings[0];
                    $taken[(int) $q->getId()][$date] = true;
                    unset($misplaced[$pid][$i]);
                    $after = $this->state($m, $q, $m->getScheduleOccurrenceDate(), $m->getStartAt(), $m->getEndAt(), $q->getInstrumentist());
                    if ($q->getInstrumentist() === null) {
                        $ambiguities[] = $this->ambiguity($m, sprintf('le poste complémentaire #%d n\'a pas d\'instrumentiste par défaut', $q->getId()));
                        continue;
                    }
                    $actions[] = $this->action(self::RELINK, $m, $after, $now);
                }
            }
        }

        // 2. MOVE within the post: misplaced missions and free occurrences paired in date order.
        foreach ($misplaced as $pid => $missions) {
            $missions = array_values($missions);
            if ($missions === []) {
                continue;
            }
            $post = $posts[$pid];
            usort($missions, static fn (Mission $a, Mission $b) => $a->getScheduleOccurrenceDate() <=> $b->getScheduleOccurrenceDate());
            // A correction stays inside the published planning of the mission: only occurrences
            // within the period of the planning version(s) of these missions are destinations.
            $periods = [];
            foreach ($missions as $k => $m) {
                $v = $m->getPlanningVersion();
                if ($v === null) {
                    $ambiguities[] = $this->ambiguity($m, sprintf('poste #%d : mission sans version de planning publiée — à arbitrer', $pid));
                    unset($missions[$k]);
                    continue;
                }
                $periods[(int) $v->getId()] = [$v->getPeriodStart()->format('Y-m-d'), $v->getPeriodEnd()->format('Y-m-d')];
            }
            $missions = array_values($missions);
            if ($missions === []) {
                continue;
            }
            $inScope = static function (string $d) use ($periods): bool {
                foreach ($periods as [$a, $b]) {
                    if ($d >= $a && $d <= $b) {
                        return true;
                    }
                }

                return false;
            };
            $targets = array_values(array_filter($occ[$pid], fn (string $d) => $inScope($d) && $free($post, $d)));
            if (count($targets) !== count($missions)) {
                $excluded = array_map(static fn (string $d, string $why) => $d . ' ' . $why, array_keys($withdrawn[$pid] ?? []), $withdrawn[$pid] ?? []);
                foreach ($missions as $m) {
                    $ambiguities[] = $this->ambiguity($m, sprintf('poste #%d : %d mission(s) hors règle pour %d occurrence(s) libre(s) (%s)%s — à arbitrer',
                        $pid, count($missions), count($targets), implode(' ', $targets) ?: 'aucune',
                        $excluded === [] ? '' : ' ; exclues : ' . implode(', ', $excluded)));
                }
                continue;
            }
            foreach ($missions as $k => $m) {
                $source = $m->getScheduleOccurrenceDate();
                $target = new \DateTimeImmutable($targets[$k]);
                $days   = (int) $source->diff($target)->format('%r%a');
                if (abs($days) !== 7) {
                    $ambiguities[] = $this->ambiguity($m, sprintf('poste #%d : occurrence libre la plus proche %s, à %d jours — à arbitrer', $pid, $targets[$k], $days));
                    continue;
                }
                $taken[$pid][$targets[$k]] = true;
                $shift = sprintf('%+d days', $days);
                $after = $this->state($m, $post, $target, $m->getStartAt()->modify($shift), $m->getEndAt()->modify($shift), $m->getInstrumentist());
                $actions[] = $this->action(self::MOVE, $m, $after, $now);
            }
        }

        // Linked to an inactive post, or anything the passes above left unresolved.
        usort($actions, static fn (array $a, array $b) => [$a['before']['startAt'], $a['missionId']] <=> [$b['before']['startAt'], $b['missionId']]);
        usort($ambiguities, static fn (array $a, array $b) => $a['missionId'] <=> $b['missionId']);

        return [
            'window'      => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
            'siteIds'     => array_values(array_map('intval', $siteIds)),
            'actions'     => $actions,
            'ambiguities' => $ambiguities,
            'hash'        => self::hash($actions, $ambiguities),
        ];
    }

    /**
     * @param int[] $siteIds
     * @return array<string, mixed> the journal: plan hash, actor, every applied action (before / after)
     */
    public function apply(array $siteIds, \DateTimeImmutable $from, \DateTimeImmutable $to, string $expectedHash, User $actor): array
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            // Lock every mission the plan may touch, re-read them, then recompute the plan
            // against the committed state: what the operator validated must still be exactly true.
            $preview = $this->plan($siteIds, $from, $to);
            foreach (array_merge(array_column($preview['actions'], 'missionId'), array_column($preview['ambiguities'], 'missionId')) as $id) {
                $mission = $this->em->find(Mission::class, $id, LockMode::PESSIMISTIC_WRITE);
                if ($mission !== null) {
                    $this->em->refresh($mission);
                }
            }
            $plan = $this->plan($siteIds, $from, $to);
            if ($plan['hash'] !== $expectedHash) {
                throw new RotationReconciliationException(sprintf('Le plan a changé depuis sa validation (attendu %s, actuel %s) : relancer la vérification.', $expectedHash, $plan['hash']));
            }
            $blocked = array_filter($plan['actions'], static fn (array $a) => $a['blocking'] !== []);
            if ($blocked !== []) {
                throw new RotationReconciliationException(sprintf('%d correction(s) bloquée(s) : %s', count($blocked), implode(' ; ', array_map(
                    static fn (array $a) => sprintf('#%d (%s)', $a['missionId'], implode(', ', $a['blocking'])), $blocked))));
            }
            if ($plan['actions'] === []) {
                throw new RotationReconciliationException('Aucune correction à appliquer.');
            }

            foreach ($plan['actions'] as $action) {
                $this->execute($action, $action['after'], $actor, $plan['hash'], false);
            }
            $this->em->flush();
            foreach ($plan['actions'] as $action) {
                $this->conflictDetection->syncAlertsForMission($this->em->find(Mission::class, $action['missionId']));
            }
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->em->clear();
            throw $e;
        }

        return [
            'kind'        => 'D-197/reconcile-rotation',
            'reference'   => self::REFERENCE,
            'appliedAt'   => Clock::get()->now()->format(\DateTimeInterface::ATOM),
            'actorId'     => $actor->getId(),
            'planHash'    => $plan['hash'],
            'window'      => $plan['window'],
            'siteIds'     => $plan['siteIds'],
            'actions'     => $plan['actions'],
            'ambiguities' => $plan['ambiguities'],
        ];
    }

    /**
     * Exact inverse of a journal: each mission back to its "before" state, only if it is still
     * exactly in its "after" state (otherwise nothing at all is reverted). One transaction.
     *
     * @param array<string, mixed> $journal
     * @return int[] reverted mission ids
     */
    public function revert(array $journal, User $actor): array
    {
        if (($journal['kind'] ?? null) !== 'D-197/reconcile-rotation' || !is_array($journal['actions'] ?? null) || $journal['actions'] === []) {
            throw new RotationReconciliationException('Journal illisible ou d\'un autre type.');
        }
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $reverted = [];
            foreach (array_reverse($journal['actions']) as $action) {
                $mission = $this->em->find(Mission::class, $action['missionId'], LockMode::PESSIMISTIC_WRITE);
                if ($mission === null) {
                    throw new RotationReconciliationException(sprintf('Mission #%d introuvable.', $action['missionId']));
                }
                $this->em->refresh($mission);
                if (self::fingerprint($this->snapshot($mission)) !== self::fingerprint($action['after'])) {
                    throw new RotationReconciliationException(sprintf('Mission #%d modifiée depuis la correction : retour arrière refusé (rien n\'a été modifié).', $mission->getId()));
                }
                $this->execute($action, $action['before'], $actor, (string) ($journal['planHash'] ?? ''), true);
                $reverted[] = (int) $mission->getId();
            }
            $this->em->flush();
            foreach ($reverted as $id) {
                $this->conflictDetection->syncAlertsForMission($this->em->find(Mission::class, $id));
            }
            $connection->commit();

            return $reverted;
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->em->clear();
            throw $e;
        }
    }

    /** @param array<string, mixed> $target */
    private function execute(array $action, array $target, User $actor, string $planHash, bool $revert): void
    {
        $mission = $this->em->find(Mission::class, $action['missionId']);
        $post    = $this->em->find(SurgeonSchedulePost::class, $target['postId']);
        if ($mission === null || $post === null) {
            throw new RotationReconciliationException(sprintf('Mission #%d ou poste #%d introuvable.', $action['missionId'], $target['postId']));
        }
        $context = ['correction' => [
            'reference' => self::REFERENCE,
            'kind'      => $action['type'] . ($revert ? '_REVERTED' : ''),
            'planHash'  => $planHash,
            'from'      => ['postId' => $mission->getSchedulePost()?->getId(), 'occurrenceDate' => $mission->getScheduleOccurrenceDate()?->format('Y-m-d')],
            'to'        => ['postId' => $target['postId'], 'occurrenceDate' => $target['occurrenceDate']],
        ]];

        // Revert of an OPEN mission the correction had assigned: back to the pool, silently.
        if ($revert && $target['instrumentistId'] === null && $mission->getInstrumentist() !== null) {
            $this->postDeploy->release($mission, $actor, notify: false, reason: self::REFERENCE . ' — retour arrière');
            $mission->linkToScheduleOccurrence($post, new \DateTimeImmutable($target['occurrenceDate']));
            $this->em->flush();

            return;
        }

        $this->postDeploy->correctRecurringOccurrence(
            $mission, $actor, $post, new \DateTimeImmutable($target['occurrenceDate']),
            new \DateTimeImmutable($target['startAt']), new \DateTimeImmutable($target['endAt']),
            $target['instrumentistId'], $context,
        );
    }

    /** @param int[] $siteIds @return array<int, SurgeonSchedulePost> id => post (active or not) */
    private function alternatingPosts(array $siteIds): array
    {
        $posts = [];
        foreach ($this->em->createQueryBuilder()->select('p')->from(SurgeonSchedulePost::class, 'p')
            ->where('p.recurrence.frequency = :weekly')->andWhere('IDENTITY(p.site) IN (:sites)')
            ->setParameter('weekly', RecurrenceFrequency::WEEKLY)->setParameter('sites', $siteIds)
            ->orderBy('p.id', 'ASC')->getQuery()->getResult() as $p) {
            if ($p->getRecurrence()->effectiveWeekPattern() === RecurrenceWeekPattern::ALTERNATING) {
                $posts[(int) $p->getId()] = $p;
            }
        }

        return $posts;
    }

    /** @return Mission[] every mission linked to the post with an occurrence date in the window, any status */
    private function linkedMissions(SurgeonSchedulePost $post, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->em->createQueryBuilder()->select('m')->from(Mission::class, 'm')
            ->where('m.schedulePost = :post')->andWhere('m.scheduleOccurrenceDate BETWEEN :from AND :to')
            ->setParameter('post', $post)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->orderBy('m.scheduleOccurrenceDate', 'ASC')->addOrderBy('m.id', 'ASC')
            ->getQuery()->getResult();
    }

    /**
     * @param array<string, mixed> $after
     * @return array<string, mixed>
     */
    private function action(string $type, Mission $m, array $after, \DateTimeImmutable $now): array
    {
        $before = $this->snapshot($m);

        return [
            'missionId'   => (int) $m->getId(),
            'type'        => $type,
            'status'      => $m->getStatus()->value,
            'surgeonId'   => $m->getSurgeon()?->getId(),
            'surgeonName' => ActivityJournal::displayName($m->getSurgeon()),
            'siteId'      => $m->getSite()?->getId(),
            'siteName'    => $m->getSite()?->getName(),
            'missionType' => $m->getType()?->value,
            'before'      => $before,
            'after'       => $after,
            'blocking'    => $this->blocking($m, $after, $now),
            'notes'       => $this->notes($m, $after),
            // Who was offered this OPEN mission (pool): told it is no longer available once the
            // correction assigns it (RotationCorrectionNotifier). Not part of the plan hash.
            'poolSolicitedIds' => $this->poolSolicited($m),
        ];
    }

    /** @return list<int> the instrumentists to whom the mission was proposed in the pool */
    private function poolSolicited(Mission $m): array
    {
        return array_map('intval', $this->em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT recipient_user_id FROM outbound_notification WHERE mission_id = ? AND notification_type = 'OPEN_MISSION_AVAILABLE' AND channel = 'IN_APP' ORDER BY recipient_user_id",
            [$m->getId()],
        ));
    }

    /**
     * The missions of a journal that are NOT (or no longer) exactly in their corrected state —
     * the recaps are sent only once every correction is really in place (never before the
     * apply, never after a revert or a later change).
     *
     * @param array<string, mixed> $journal
     * @return list<string> one reason per mission out of its corrected state
     */
    public function notApplied(array $journal): array
    {
        $out = [];
        foreach ($journal['actions'] ?? [] as $action) {
            $mission = $this->em->find(Mission::class, $action['missionId']);
            if ($mission === null) {
                $out[] = sprintf('#%d introuvable', $action['missionId']);
                continue;
            }
            $this->em->refresh($mission);
            $now = $this->snapshot($mission);
            if (self::fingerprint($now) !== self::fingerprint($action['after']) || $now['status'] !== $action['after']['status']) {
                $out[] = sprintf('#%d n\'est pas dans son état corrigé (%s au lieu de %s)', $action['missionId'], self::fingerprint($now), self::fingerprint($action['after']));
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function snapshot(Mission $m): array
    {
        return $this->state($m, $m->getSchedulePost(), $m->getScheduleOccurrenceDate(), $m->getStartAt(), $m->getEndAt(), $m->getInstrumentist());
    }

    /** @return array<string, mixed> */
    private function state(Mission $m, ?SurgeonSchedulePost $post, ?\DateTimeImmutable $date, ?\DateTimeImmutable $start, ?\DateTimeImmutable $end, ?User $instrumentist): array
    {
        return [
            'postId'            => $post?->getId(),
            'occurrenceDate'    => $date?->format('Y-m-d'),
            'startAt'           => $start?->format(\DateTimeInterface::ATOM),
            'endAt'             => $end?->format(\DateTimeInterface::ATOM),
            'status'            => $instrumentist !== null ? MissionStatus::ASSIGNED->value : $m->getStatus()->value,
            'instrumentistId'   => $instrumentist?->getId(),
            'instrumentistName' => ActivityJournal::displayName($instrumentist),
        ];
    }

    /**
     * Reasons the correction cannot be applied as planned — re-checked under lock by apply(),
     * then enforced again by the D-196 guard inside each mutation.
     *
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private function blocking(Mission $m, array $after, \DateTimeImmutable $now): array
    {
        $out = [];
        if (!in_array($m->getStatus(), [MissionStatus::OPEN, MissionStatus::ASSIGNED], true)) {
            $out[] = 'statut ' . $m->getStatus()->value;
        }
        if ($m->getStartAt() <= $now || new \DateTimeImmutable($after['startAt']) <= $now) {
            $out[] = 'mission commencée ou passée';
        }
        $facts = MissionEncodingDataGuard::facts($m);
        if (array_filter($facts) !== []) {
            $out[] = 'données d\'encodage présentes';
        }
        $audits = (int) $this->em->createQueryBuilder()->select('COUNT(a.id)')->from(AuditEvent::class, 'a')
            ->where('a.mission = :m')->setParameter('m', $m)->getQuery()->getSingleScalarResult();
        if ($audits > 0) {
            $out[] = sprintf('modifiée depuis sa génération (%d événement(s) d\'audit) — à arbitrer', $audits);
        }
        if ((int) $this->em->createQueryBuilder()->select('COUNT(c.id)')->from(MissionClaim::class, 'c')
            ->where('c.mission = :m')->setParameter('m', $m)->getQuery()->getSingleScalarResult() > 0) {
            $out[] = 'prise depuis le pool';
        }
        if ((int) $this->em->createQueryBuilder()->select('COUNT(p.id)')->from(MissionPublication::class, 'p')
            ->where('p.mission = :m')->andWhere('p.scope = :t')->andWhere('p.closedAt IS NULL')->andWhere('p.declinedAt IS NULL')
            ->setParameter('m', $m)->setParameter('t', PublicationScope::TARGETED)->getQuery()->getSingleScalarResult() > 0) {
            $out[] = 'proposition nominative en cours';
        }
        foreach ([[$m->getSchedulePost()?->getId(), $m->getScheduleOccurrenceDate()?->format('Y-m-d')], [$after['postId'], $after['occurrenceDate']]] as [$postId, $date]) {
            foreach ($this->occurrenceFacts((int) $postId, (string) $date) as $fact) {
                $out[] = $fact;
            }
        }

        // The instrumentist on the corrected slot: D-101 evaluation (affiliation, absence,
        // engagements, exclusions) of a detached copy carrying the corrected times.
        if ($after['instrumentistId'] !== null) {
            $candidate = $this->em->find(User::class, $after['instrumentistId']);
            $slot = clone $m;
            $slot->setStartAt(new \DateTimeImmutable($after['startAt']));
            $slot->setEndAt(new \DateTimeImmutable($after['endAt']));
            foreach ($this->eligibility->evaluateForReassignment($slot, $candidate, (int) $m->getId())->reasons as $reason) {
                $out[] = sprintf('%s : %s', $after['instrumentistName'], $reason->value);
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * Informative facts the manager should know (never blocking).
     *
     * @param array<string, mixed> $after
     * @return list<string>
     */
    private function notes(Mission $m, array $after): array
    {
        $out = [];
        $pool = count($this->poolSolicited($m));
        if ($pool > 0) {
            $out[] = sprintf('proposée au pool à %d instrumentiste(s) : elle n\'y sera plus disponible', $pool);
        }
        $start = new \DateTimeImmutable($after['startAt']);
        $end   = new \DateTimeImmutable($after['endAt']);
        $surgeonOverlap = $this->em->createQueryBuilder()->select('o.id')->from(Mission::class, 'o')
            ->where('o.surgeon = :s')->andWhere('o.id <> :id')->andWhere('o.startAt < :end')->andWhere('o.endAt > :start')
            ->andWhere('o.status NOT IN (:gone)')
            ->setParameter('s', $m->getSurgeon())->setParameter('id', $m->getId())
            ->setParameter('start', $start)->setParameter('end', $end)
            ->setParameter('gone', [MissionStatus::CANCELLED, MissionStatus::REJECTED])
            ->getQuery()->getSingleColumnResult();
        if ($surgeonOverlap !== []) {
            $out[] = sprintf('le chirurgien a déjà une mission sur ce créneau (#%s) — conflit signalé, à vérifier', implode(', #', $surgeonOverlap));
        }

        return $out;
    }

    /**
     * Occurrences that must stay empty: a CANCELLED / MOVED exception (absence, manager decision)
     * or a released room, per post and date, with the reason.
     *
     * @param int[] $postIds
     * @return array<int, array<string, string>>
     */
    private function withdrawnOccurrences(array $postIds, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        if ($postIds === []) {
            return [];
        }
        $out = [];
        foreach ($this->em->createQueryBuilder()->select('e')->from(PlanningOccurrenceException::class, 'e')
            ->where('IDENTITY(e.post) IN (:p)')->andWhere('e.occurrenceDate BETWEEN :from AND :to')
            ->andWhere('e.type IN (:types)')
            ->setParameter('p', $postIds)->setParameter('types', [OccurrenceExceptionType::CANCELLED, OccurrenceExceptionType::MOVED])
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult() as $e) {
            $out[(int) $e->getPost()->getId()][$e->getOccurrenceDate()->format('Y-m-d')] = sprintf('(exception %s #%d)', $e->getType()->value, $e->getId());
        }
        foreach ($this->em->createQueryBuilder()->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.postId IN (:p)')->andWhere('s.occurrenceDate BETWEEN :from AND :to')
            ->setParameter('p', $postIds)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)->setParameter('to', $to, Types::DATE_IMMUTABLE)
            ->getQuery()->getResult() as $s) {
            $out[(int) $s->getPostId()][$s->getOccurrenceDate()->format('Y-m-d')] ??= sprintf('(salle libérée #%d)', $s->getId());
        }

        return $out;
    }

    /** @return list<string> exceptions and released rooms on (post, date) */
    private function occurrenceFacts(int $postId, string $date): array
    {
        $out = [];
        $day = new \DateTimeImmutable($date);
        foreach ($this->em->createQueryBuilder()->select('e')->from(PlanningOccurrenceException::class, 'e')
            ->where('IDENTITY(e.post) = :p')->andWhere('e.occurrenceDate = :d')
            ->setParameter('p', $postId)->setParameter('d', $day, Types::DATE_IMMUTABLE)->getQuery()->getResult() as $e) {
            $out[] = sprintf('exception #%d (%s) sur le poste #%d le %s', $e->getId(), $e->getType()->value, $postId, $date);
        }
        foreach ($this->em->createQueryBuilder()->select('s')->from(ReleasedOperatingRoomSlot::class, 's')
            ->where('s.postId = :p')->andWhere('s.occurrenceDate = :d')
            ->setParameter('p', $postId)->setParameter('d', $day, Types::DATE_IMMUTABLE)->getQuery()->getResult() as $s) {
            $out[] = sprintf('salle libérée #%d (%s) sur le poste #%d le %s', $s->getId(), $s->getStatus()->value, $postId, $date);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function ambiguity(Mission $m, string $reason): array
    {
        return [
            'missionId' => (int) $m->getId(),
            'status'    => $m->getStatus()->value,
            'surgeonName' => ActivityJournal::displayName($m->getSurgeon()),
            'before'    => $this->snapshot($m),
            'reason'    => $reason,
        ];
    }

    /** @param array<string, mixed> $state */
    private static function fingerprint(array $state): string
    {
        return implode('|', [$state['postId'], $state['occurrenceDate'], $state['startAt'], $state['endAt'], $state['instrumentistId']]);
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param list<array<string, mixed>> $ambiguities
     */
    private static function hash(array $actions, array $ambiguities): string
    {
        $canonical = [
            array_map(static fn (array $a) => [$a['missionId'], $a['type'], $a['status'], self::fingerprint($a['before']), self::fingerprint($a['after']), $a['blocking']], $actions),
            array_map(static fn (array $a) => [$a['missionId'], self::fingerprint($a['before']), $a['reason']], $ambiguities),
        ];

        return substr(hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)), 0, 16);
    }
}
