<?php

namespace App\Service;

use App\Entity\Hospital;
use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceWeekPattern;
use App\Entity\ShiftPeriodConfig;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionType;
use App\Enum\RecurrenceFrequency;
use App\Enum\ShiftPeriod;
use Doctrine\ORM\EntityManagerInterface;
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
    public function __construct(
        private readonly EntityManagerInterface $em,
        // D-152 — optional only so plain unit tests can build the service; always autowired.
        private readonly ?MissionEligibilityService $eligibility = null,
    ) {}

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
        $recurrence = $this->buildRecurrence($input['recurrence'] ?? []);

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
            $post->setRecurrence($this->buildRecurrence($input['recurrence']));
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
            throw new BadRequestHttpException('endDate doit être postérieure ou égale à startDate.');
        }
    }

    /** @param array{frequency?: mixed, interval?: mixed, weekdays?: mixed, anchorDate?: mixed, monthWeeks?: mixed, weekPattern?: mixed} $data */
    private function buildRecurrence(array $data): RecurrenceRule
    {
        $frequency = $data['frequency'] ?? null;
        if (!$frequency instanceof RecurrenceFrequency) {
            throw new BadRequestHttpException('recurrence.frequency est requis (WEEKLY ou MONTHLY).');
        }

        $interval = $data['interval'] ?? 1;
        if (!is_int($interval) || $interval < 1) {
            throw new BadRequestHttpException('recurrence.interval doit être un entier >= 1.');
        }

        $weekdays = $data['weekdays'] ?? [];
        if (!is_array($weekdays) || $weekdays === []) {
            throw new BadRequestHttpException('recurrence.weekdays est requis (au moins un jour 1-7).');
        }
        foreach ($weekdays as $day) {
            if (!is_int($day) || $day < 1 || $day > 7) {
                throw new BadRequestHttpException('recurrence.weekdays doit contenir des entiers entre 1 (lundi) et 7 (dimanche).');
            }
        }

        $weekPattern = $data['weekPattern'] ?? null;
        if ($weekPattern !== null && !$weekPattern instanceof RecurrenceWeekPattern) {
            throw new BadRequestHttpException('recurrence.weekPattern invalide.');
        }
        if ($weekPattern !== null && $frequency !== RecurrenceFrequency::WEEKLY) {
            throw new BadRequestHttpException("recurrence.weekPattern ne s'applique qu'à une récurrence WEEKLY.");
        }

        if ($weekPattern?->isIsoParity()) {
            // D-197 (BL-123) — cancels B00-1 of D-195: the ISO parity is never written again.
            throw new BadRequestHttpException(
                'Les semaines paires / impaires ISO ne sont plus proposées (D-197) : elles inversaient '
                . 'les rotations après une année de 53 semaines. Choisissez « une semaine sur deux » '
                . '(ALTERNATING) avec une date de référence.'
            );
        }

        $anchorDate = $data['anchorDate'] ?? null;
        if (!$anchorDate instanceof \DateTimeImmutable) {
            throw new BadRequestHttpException('recurrence.anchorDate est requis et doit être une date valide.');
        }

        $monthWeeks = $data['monthWeeks'] ?? [];
        if ($frequency === RecurrenceFrequency::MONTHLY) {
            if (!is_array($monthWeeks) || $monthWeeks === []) {
                throw new BadRequestHttpException('recurrence.monthWeeks est requis pour une récurrence MONTHLY (au moins une occurrence 1-5).');
            }
            foreach ($monthWeeks as $week) {
                if (!is_int($week) || $week < 1 || $week > 5) {
                    throw new BadRequestHttpException('recurrence.monthWeeks doit contenir des entiers entre 1 et 5.');
                }
            }
        }

        $rule = new RecurrenceRule();
        $rule->setFrequency($frequency);
        $rule->setInterval($interval);
        $rule->setWeekdays(array_values(array_unique($weekdays)));
        $rule->setAnchorDate($anchorDate);
        $rule->setMonthWeeks($frequency === RecurrenceFrequency::MONTHLY ? array_values(array_unique($monthWeeks)) : []);

        if ($frequency === RecurrenceFrequency::WEEKLY) {
            $this->applyWeekPattern($rule, $weekPattern);
        }

        return $rule;
    }

    /**
     * D-195 / D-197 — every WEEKLY rule written carries an explicit pattern: EVERY_WEEK or
     * ALTERNATING (ISO parities are refused upstream).
     *
     * Without one (a client predating D-195, e.g. a cached PWA): interval 1 = every week,
     * interval ≥ 2 = continuous alternation from the given anchor — exactly what the engine
     * computes for it. D-197 cancels B00-1: the historical presets (anchor 2024-01-01 /
     * 2024-01-08) are NEVER re-read as an ISO parity.
     */
    private function applyWeekPattern(RecurrenceRule $rule, ?RecurrenceWeekPattern $pattern): void
    {
        $pattern ??= $rule->getInterval() <= 1 ? RecurrenceWeekPattern::EVERY_WEEK : RecurrenceWeekPattern::ALTERNATING;

        if ($pattern->isIsoParity()) {
            throw new \LogicException('ISO parities are refused before applyWeekPattern() (D-197).');
        }
        if ($pattern === RecurrenceWeekPattern::EVERY_WEEK && $rule->getInterval() !== 1) {
            throw new BadRequestHttpException('recurrence.interval doit valoir 1 pour une récurrence chaque semaine.');
        }
        if ($pattern === RecurrenceWeekPattern::ALTERNATING && $rule->getInterval() < 2) {
            throw new BadRequestHttpException('recurrence.interval doit être >= 2 pour une alternance (une semaine sur N).');
        }
        $rule->setWeekPattern($pattern);
    }

    private function notFound(string $message): NotFoundHttpException
    {
        return new NotFoundHttpException($message);
    }
}
