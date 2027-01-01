<?php

namespace App\Service;

use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\Hospital;
use App\Entity\PlanningOccurrenceException;
use App\Enum\OccurrenceExceptionType;
use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceWeekPattern;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\ShiftPeriod;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * CRUD + validation for SurgeonSchedulePost. No mission generation happens here (that's
 * PlanningGeneratorServiceV2's job, untouched by this batch) and no existing Mission is
 * ever read or written by this service — this only manages the recurring "poste" itself.
 *
 * Deactivate instead of delete: a post's recurrence history matters (past generated
 * Missions don't reference it back, but exceptions do via a real FK), so it's a soft flag
 * exactly like Batch 1 designed it (`active` already existed on the entity).
 */
class SurgeonSchedulePostService
{
    /** D-197 — occurrences shown by the post form's preview. */
    public const PREVIEW_COUNT = 6;

    public function __construct(
        private readonly EntityManagerInterface $em,
        // D-152 — optional only so plain unit tests can build the service; always autowired.
        private readonly ?MissionEligibilityService $eligibility = null,
    ) {
        $this->rules = new RecurrenceRuleBuilder();
    }

    /** D-194 — recurrence validation shared with the free posts (moved unchanged). */
    private readonly RecurrenceRuleBuilder $rules;

    private function eligibility(): MissionEligibilityService
    {
        return $this->eligibility ?? new MissionEligibilityService($this->em);
    }

    /**
     * @param array{siteId?: int, siteGroupId?: int, surgeonId?: int, active?: bool, type?: MissionType} $filters
     * @return SurgeonSchedulePost[]
     */
    public function search(array $filters): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('p')
            ->from(SurgeonSchedulePost::class, 'p')
            ->orderBy('p.id', 'DESC');

        if (isset($filters['siteId'])) {
            $qb->andWhere('p.site = :siteId')->setParameter('siteId', $filters['siteId']);
        }
        if (isset($filters['siteGroupId'])) {
            $qb->join('App\Entity\SiteGroupMembership', 'sgm', 'WITH', 'sgm.site = p.site')
               ->andWhere('sgm.group = :groupId')->setParameter('groupId', $filters['siteGroupId']);
        }
        if (isset($filters['surgeonId'])) {
            $qb->andWhere('p.surgeon = :surgeonId')->setParameter('surgeonId', $filters['surgeonId']);
        }
        if (isset($filters['active'])) {
            $qb->andWhere('p.active = :active')->setParameter('active', $filters['active']);
        }
        if (isset($filters['type'])) {
            $qb->andWhere('p.type = :type')->setParameter('type', $filters['type']);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * @param array{
     *   surgeonId: int, siteId: int, type: MissionType, period: ShiftPeriod,
     *   instrumentistId?: int|null, startDate: \DateTimeImmutable, endDate?: \DateTimeImmutable|null,
     *   recurrence: array{frequency: RecurrenceFrequency, interval?: int, weekdays?: int[], anchorDate: \DateTimeImmutable, monthWeeks?: int[]}
     * } $input
     */
    public function create(array $input, User $createdBy): SurgeonSchedulePost
    {
        $surgeon = $this->resolveSurgeon($input['surgeonId']);
        $site    = $this->resolveSite($input['siteId']);
        $this->assertPeriodBelongsToSite($site, $input['period']);
        $instrumentist = $this->resolveOptionalInstrumentist($input['instrumentistId'] ?? null, $site);
        $this->assertDateRange($input['startDate'], $input['endDate'] ?? null);
        $recurrence = $this->rules->buildRecurrence($input['recurrence'] ?? []);
        if (RecurrenceRuleBuilder::explicitPattern($input['recurrence'] ?? [])) {
            $this->rules->assertReferenceDate($recurrence);
        }

        $post = new SurgeonSchedulePost();
        $post->setSurgeon($surgeon);
        $post->setSite($site);
        $post->setType($input['type']);
        $post->setPeriod($input['period']);
        $post->setRecurrence($recurrence);
        $post->setInstrumentist($instrumentist);
        $post->setStartDate($input['startDate']);
        $post->setEndDate($input['endDate'] ?? null);
        $post->setCreatedBy($createdBy);
        $this->assertCompatiblePair($post);

        $this->em->persist($post);
        $this->em->flush();

        return $post;
    }

    public function update(SurgeonSchedulePost $post, array $input): SurgeonSchedulePost
    {
        $site = isset($input['siteId']) ? $this->resolveSite($input['siteId']) : $post->getSite();

        if (isset($input['surgeonId'])) {
            $post->setSurgeon($this->resolveSurgeon($input['surgeonId']));
        }

        $period = $input['period'] ?? $post->getPeriod();
        if (isset($input['siteId']) || isset($input['period'])) {
            $this->assertPeriodBelongsToSite($site, $period);
        }
        $post->setSite($site);
        $post->setPeriod($period);

        if (array_key_exists('instrumentistId', $input)) {
            $post->setInstrumentist($this->resolveOptionalInstrumentist($input['instrumentistId'], $site));
        }

        if (isset($input['type'])) {
            $post->setType($input['type']);
        }

        $startDate = $input['startDate'] ?? $post->getStartDate();
        $endDate   = array_key_exists('endDate', $input) ? $input['endDate'] : $post->getEndDate();
        $this->assertDateRange($startDate, $endDate);
        $post->setStartDate($startDate);
        $post->setEndDate($endDate);

        if (isset($input['recurrence'])) {
            $post->setRecurrence($this->rules->keepPhase($this->rules->buildRecurrence($input['recurrence']), $post->getRecurrence(), RecurrenceRuleBuilder::explicitPattern($input['recurrence'])));
        }

        if (array_key_exists('active', $input)) {
            $post->setActive($input['active']);
        }

        $this->assertCompatiblePair($post);
        $this->em->flush();

        return $post;
    }

    /**
     * D-152 — a recurring post can never be configured with an instrumentist incompatible with
     * its surgeon. (A post configured before the incompatibility keeps its row: at generation
     * the slot stays uncovered — MissionEligibilityService rejects the pair.)
     */
    private function assertCompatiblePair(SurgeonSchedulePost $post): void
    {
        $surgeon       = $post->getSurgeon();
        $instrumentist = $post->getInstrumentist();
        if ($surgeon !== null && $instrumentist !== null && $this->eligibility?->isIncompatible($surgeon, $instrumentist)) {
            throw new UnprocessableEntityHttpException("Cet instrumentiste est incompatible avec ce chirurgien : il ne peut pas lui être associé.");
        }
    }

    public function deactivate(SurgeonSchedulePost $post): void
    {
        $post->setActive(false);
        $this->em->flush();
    }

    public function reactivate(SurgeonSchedulePost $post): void
    {
        $post->setActive(true);
        $this->em->flush();
    }

    // ── D-197 — reference date, phase, preview ───────────────────────────────

    /**
     * D-197 — what the post form shows before saving: the next PREVIEW_COUNT occurrences of
     * the configuration being edited (from today, inside its validity), computed by the single
     * engine with the rule exactly as it would be saved (same validation, same phase
     * preservation). For an existing post: whether the rotation would change phase, and the
     * post's own exceptions on those dates (an exception never moves the rotation).
     *
     * @param array{recurrence: array, startDate: \DateTimeImmutable, endDate?: ?\DateTimeImmutable} $input
     * @return array{occurrences: list<array{date: string, exception: ?string, movedTo: ?string}>, referenceDate: ?string, phaseChanged: ?bool}
     */
    public function preview(array $input, ?SurgeonSchedulePost $post): array
    {
        $startDate = $input['startDate'];
        $endDate   = $input['endDate'] ?? null;
        $this->assertDateRange($startDate, $endDate);
        $rule = $this->rules->buildRecurrence($input['recurrence'] ?? []);
        $rule = $post !== null ? $this->rules->keepPhase($rule, $post->getRecurrence(), true) : $rule;
        if ($post === null) {
            $this->rules->assertReferenceDate($rule);
        }

        $dates = (new RecurrenceExpander())->nextOccurrences($rule, $startDate, $endDate, self::today(), self::PREVIEW_COUNT);
        $exceptions = $post !== null ? $this->exceptionsOn($post, $dates) : [];

        $phaseChanged = null;
        if ($post !== null && $rule->effectiveWeekPattern() === RecurrenceWeekPattern::ALTERNATING) {
            $old = $post->getRecurrence();
            $phaseChanged = $old->effectiveWeekPattern() === RecurrenceWeekPattern::ALTERNATING
                ? $rule->getAnchorDate()->format('Y-m-d') !== RecurrenceWeekPatternClassifier::effectiveAnchor($old)->format('Y-m-d')
                    || $rule->getInterval() !== RecurrenceWeekPatternClassifier::effectiveInterval($old)
                : null;
        }

        return [
            'occurrences' => array_map(static fn (\DateTimeImmutable $d) => [
                'date'      => $d->format('Y-m-d'),
                'exception' => $exceptions[$d->format('Y-m-d')]['type'] ?? null,
                'movedTo'   => $exceptions[$d->format('Y-m-d')]['movedTo'] ?? null,
            ], $dates),
            'referenceDate' => $this->referenceDateOf($rule, $startDate, $endDate),
            'phaseChanged'  => $phaseChanged,
        ];
    }

    /** D-197 — the next effective occurrence of the post (see nextOccurrences()), or null. */
    public function nextOccurrence(SurgeonSchedulePost $post): ?\DateTimeImmutable
    {
        return $this->nextOccurrences([$post])[(int) $post->getId()] ?? null;
    }

    /**
     * D-197 — the next EFFECTIVE occurrence of each post, from today (business time zone),
     * inside its validity: an occurrence cancelled by an exception is skipped, a moved one counts
     * on its new date (an exception never moves the rotation itself). One query for all posts.
     *
     * @param SurgeonSchedulePost[] $posts
     * @return array<int, ?\DateTimeImmutable> by post id
     */
    public function nextOccurrences(array $posts): array
    {
        $today = self::today();
        $expander = new RecurrenceExpander();
        $candidates = [];
        $min = $max = null;
        foreach ($posts as $post) {
            $dates = $expander->nextOccurrences($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $today, self::PREVIEW_COUNT);
            $candidates[(int) $post->getId()] = $dates;
            if ($dates !== []) {
                $min = $min === null || $dates[0] < $min ? $dates[0] : $min;
                $max = $max === null || end($dates) > $max ? end($dates) : $max;
            }
        }
        $exceptions = [];
        if ($min !== null) {
            /** @var PlanningOccurrenceException[] $rows */
            $rows = $this->em->createQueryBuilder()
                ->select('e')->from(PlanningOccurrenceException::class, 'e')
                ->where('e.post IN (:posts)')->andWhere('e.occurrenceDate BETWEEN :from AND :to')
                ->andWhere('e.type IN (:types)')
                ->setParameter('posts', array_keys($candidates))
                ->setParameter('from', $min, 'date_immutable')
                ->setParameter('to', $max, 'date_immutable')
                ->setParameter('types', [OccurrenceExceptionType::CANCELLED, OccurrenceExceptionType::MOVED])
                ->getQuery()->getResult();
            foreach ($rows as $row) {
                $exceptions[(int) $row->getPost()?->getId()][$row->getOccurrenceDate()->format('Y-m-d')] = $row;
            }
        }

        $next = [];
        foreach ($candidates as $postId => $dates) {
            $best = null;
            foreach ($dates as $date) {
                $exception = $exceptions[$postId][$date->format('Y-m-d')] ?? null;
                $effective = match (true) {
                    $exception === null => $date,
                    $exception->getType() === OccurrenceExceptionType::MOVED => $exception->getOverrideDate(),
                    default => null,
                };
                if ($effective !== null && $effective >= $today && ($best === null || $effective < $best)) {
                    $best = $effective;
                }
            }
            $next[$postId] = $best;
        }

        return $next;
    }

    /**
     * D-197 — the rotation's reference date as the manager reads it: the stored anchor when it
     * is a day of the post (a date chosen in the form), otherwise — a historical technical
     * anchor such as the Monday 2024-01-01 of the old presets — the next occurrence, which is in
     * the same phase. Saving that date back keeps the stored anchor (keepPhase()). Null for a
     * rule that is not an alternation.
     */
    public function referenceDate(SurgeonSchedulePost $post): ?string
    {
        return $this->referenceDateOf($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $post);
    }

    /**
     * For a technical anchor, the next occurrence of the rotation that is actually planned: an
     * occurrence cancelled or moved by an exception is skipped (a moved date may fall on another
     * day, outside the rotation's phase).
     */
    private function referenceDateOf(RecurrenceRule $rule, \DateTimeImmutable $startDate, ?\DateTimeImmutable $endDate, ?SurgeonSchedulePost $post = null): ?string
    {
        if ($rule->effectiveWeekPattern() !== RecurrenceWeekPattern::ALTERNATING) {
            return null;
        }
        $anchor = RecurrenceWeekPatternClassifier::effectiveAnchor($rule);
        // A historical anchor (2024-01-01 / 2024-01-08) is technical even when it falls on a day
        // of the post (Monday posts): the manager reads the next planned occurrence instead.
        $legacy = in_array($anchor->format('Y-m-d'), [RecurrenceWeekPatternClassifier::LEGACY_ODD_ANCHOR, RecurrenceWeekPatternClassifier::LEGACY_EVEN_ANCHOR], true);
        if (!$legacy && in_array((int) $anchor->format('N'), $rule->getWeekdays(), true)) {
            return $anchor->format('Y-m-d');
        }
        $expander = new RecurrenceExpander();
        $dates = $expander->nextOccurrences($rule, $startDate, $endDate, self::today(), self::PREVIEW_COUNT)
            ?: $expander->nextOccurrences($rule, $startDate, $endDate, $startDate, self::PREVIEW_COUNT);
        $exceptions = $post !== null ? $this->exceptionsOn($post, $dates) : [];
        foreach ($dates as $date) {
            if (!isset($exceptions[$date->format('Y-m-d')])) {
                return $date->format('Y-m-d');
            }
        }

        return isset($dates[0]) ? $dates[0]->format('Y-m-d') : null;
    }

    /**
     * @param \DateTimeImmutable[] $dates
     * @return array<string, array{type: string, movedTo: ?string}>
     */
    private function exceptionsOn(SurgeonSchedulePost $post, array $dates): array
    {
        if ($dates === [] || $post->getId() === null) {
            return [];
        }
        $wanted = array_fill_keys(array_map(static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'), $dates), true);
        /** @var PlanningOccurrenceException[] $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('e')->from(PlanningOccurrenceException::class, 'e')
            ->where('e.post = :post')->andWhere('e.occurrenceDate BETWEEN :from AND :to')
            ->setParameter('post', $post)
            ->setParameter('from', $dates[0], 'date_immutable')
            ->setParameter('to', $dates[count($dates) - 1], 'date_immutable')
            ->getQuery()->getResult();
        $out = [];
        foreach ($rows as $row) {
            if (isset($wanted[$row->getOccurrenceDate()->format('Y-m-d')])
                && in_array($row->getType(), [OccurrenceExceptionType::CANCELLED, OccurrenceExceptionType::MOVED], true)) {
                $out[$row->getOccurrenceDate()->format('Y-m-d')] = [
                    'type'    => $row->getType()->value,
                    'movedTo' => $row->getOverrideDate()?->format('Y-m-d'),
                ];
            }
        }

        return $out;
    }

    /** Today in the business time zone, as a date-only value like the posts' dates. */
    private static function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(Clock::get()->now()->setTimezone(new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE))->format('Y-m-d'));
    }

    // ── Validation ────────────────────────────────────────────────────────────

    private function resolveSurgeon(int $surgeonId): User
    {
        $surgeon = $this->em->find(User::class, $surgeonId);
        if ($surgeon === null) {
            throw $this->notFound('Chirurgien introuvable.');
        }
        if (!in_array('ROLE_SURGEON', $surgeon->getRoles(), true)) {
            throw new UnprocessableEntityHttpException("L'utilisateur sélectionné n'a pas le rôle chirurgien.");
        }
        return $surgeon;
    }

    private function resolveSite(int $siteId): Hospital
    {
        $site = $this->em->find(Hospital::class, $siteId);
        if ($site === null) {
            throw $this->notFound('Site introuvable.');
        }
        return $site;
    }

    private function assertPeriodBelongsToSite(Hospital $site, ShiftPeriod $period): void
    {
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(c.id)')
            ->from(ShiftPeriodConfig::class, 'c')
            ->where('c.site = :site')
            ->andWhere('c.period = :period')
            ->andWhere('c.active = true')
            ->setParameter('site', $site)
            ->setParameter('period', $period)
            ->getQuery()
            ->getSingleScalarResult();

        if ($count === 0) {
            throw new UnprocessableEntityHttpException(sprintf(
                "Aucune configuration active pour la période %s sur ce site.",
                $period->value,
            ));
        }
    }

    private function resolveOptionalInstrumentist(?int $instrumentistId, Hospital $site): ?User
    {
        if ($instrumentistId === null) {
            return null;
        }

        $instrumentist = $this->em->find(User::class, $instrumentistId);
        if ($instrumentist === null) {
            throw $this->notFound('Instrumentiste introuvable.');
        }
        if (!$instrumentist->isActive()) {
            throw new UnprocessableEntityHttpException("L'instrumentiste sélectionné est inactif.");
        }
        if (!in_array('ROLE_INSTRUMENTIST', $instrumentist->getRoles(), true)) {
            throw new UnprocessableEntityHttpException("L'utilisateur sélectionné n'est pas instrumentiste.");
        }

        // D-196 — the single affiliation rule (MissionEligibilityService), same for everyone.
        if (!$this->eligibility()->hasSiteMembership($instrumentist, $site)) {
            throw new UnprocessableEntityHttpException("L'instrumentiste n'est pas affilié au site sélectionné.");
        }

        return $instrumentist;
    }

    private function assertDateRange(\DateTimeImmutable $startDate, ?\DateTimeImmutable $endDate): void
    {
        if ($endDate !== null && $endDate < $startDate) {
            throw new BadRequestHttpException('La date de fin doit être égale ou postérieure à la date de début.');
        }
    }

    private function notFound(string $message): NotFoundHttpException
    {
        return new NotFoundHttpException($message);
    }
}
