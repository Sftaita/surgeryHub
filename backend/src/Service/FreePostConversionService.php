<?php

namespace App\Service;

use App\Entity\FreeSchedulePost;
use App\Entity\Mission;
use App\Entity\PlanningOccurrenceException;
use App\Entity\PlanningVersion;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\OccurrenceExceptionType;
use App\Enum\PlanningVersionStatus;
use App\Enum\RecurrenceWeekPattern;
use App\Exception\FreePostConflictException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * D-194 (lot 02b) — convertir un poste nominatif en poste libre à partir d'une date.
 *
 * Le poste nominatif s'arrête la veille ; un poste libre reprend le même site, la même période et la
 * même rotation à partir de la date choisie. **Rien de publié ne change** : chaque mission publiée reste
 * telle quelle et sa date n'est pas proposée (retirée du poste libre), comme une date annulée par une
 * exception ou une salle déjà libérée par une absence. Le manager peut la remettre ensuite, une fois la
 * mission annulée par la voie existante.
 *
 * Refusé si un planning en construction couvre une date convertie : il contiendrait encore les postes du
 * chirurgien. Aucune mission n'est créée, modifiée ni supprimée ; aucune notification n'est envoyée.
 *
 * L'aperçu porte une empreinte : la conversion n'est appliquée que si la situation relue sous verrou est
 * celle que le manager a vue.
 */
class FreePostConversionService
{
    private readonly RecurrenceExpander $expander;
    private readonly ConvertedPostOccupancy $occupancy;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FreeSchedulePostService $freePosts,
    ) {
        $this->expander = new RecurrenceExpander();
        $this->occupancy = new ConvertedPostOccupancy($em);
    }

    /** @return array<string, mixed> ce que ferait la conversion ; n'écrit rien */
    public function preview(SurgeonSchedulePost $post, \DateTimeImmutable $from): array
    {
        $this->assertConvertible($post, $from);

        return $this->describe($post, $from);
    }

    public function convert(SurgeonSchedulePost $post, \DateTimeImmutable $from, string $fingerprint, ?string $title, User $actor): FreeSchedulePost
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $this->em->lock($post, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($post);
            $this->assertConvertible($post, $from);

            $plan = $this->describe($post, $from);
            if ($plan['blockingDrafts'] !== []) {
                throw new FreePostConflictException(
                    FreePostConflictException::CONVERSION_DRAFT,
                    'Un planning en construction couvre des dates à convertir : publiez-le ou supprimez-le d\'abord.',
                    ['blockingDrafts' => $plan['blockingDrafts']],
                );
            }
            if (!hash_equals($plan['fingerprint'], $fingerprint)) {
                throw new FreePostConflictException(
                    FreePostConflictException::CONVERSION_CHANGED,
                    'La situation de ce poste a changé depuis l\'aperçu : relisez-le avant de confirmer.',
                );
            }

            $free = $this->freePosts->createFromPostInTransaction($post, $from, $title, array_column($plan['withheld'], 'date'), $actor);
            $post->setEndDate($from->modify('-1 day'));
            $this->em->flush();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }

        return $free;
    }

    private function assertConvertible(SurgeonSchedulePost $post, \DateTimeImmutable $from): void
    {
        $refusal = match (true) {
            !$post->isActive() => 'Ce poste est désactivé : réactivez-le avant de le convertir.',
            $post->getType() !== MissionType::BLOCK => 'Seul un poste de bloc peut devenir un poste libre.',
            $from < FreeSchedulePostService::today() => 'La date de conversion ne peut pas être passée.',
            $from <= $post->getStartDate() => 'Ce poste n\'a pas encore commencé à cette date : désactivez-le et créez un poste libre.',
            $post->getEndDate() !== null && $from > $post->getEndDate() => 'Ce poste est déjà terminé à cette date.',
            in_array($post->getRecurrence()->effectiveWeekPattern(), [RecurrenceWeekPattern::ISO_EVEN, RecurrenceWeekPattern::ISO_ODD], true)
                => 'Ce poste suit encore l\'ancien rythme « semaines paires ou impaires » : enregistrez-le d\'abord avec une date de référence.',
            default => null,
        };
        if ($refusal !== null) {
            throw new UnprocessableEntityHttpException($refusal);
        }
    }

    /** @return array<string, mixed> */
    private function describe(SurgeonSchedulePost $post, \DateTimeImmutable $from): array
    {
        $missions = $this->occupancy->missionsByDate($post, $from);
        $released = $this->occupancy->releasedRoomsByDate($post, $from);
        [$cancelled, $manual] = $this->exceptions($post, $from);

        $horizonEnd = FreeSchedulePostService::horizonEnd();
        $known = array_merge(array_keys($missions), array_keys($released), array_keys($cancelled));
        $until = $known !== [] ? max($horizonEnd, new \DateTimeImmutable(max($known))) : $horizonEnd;

        $offered = $withheld = [];
        foreach ($this->expander->occurrences($post->getRecurrence(), $from, $post->getEndDate(), $from, $until) as $date) {
            $key = $date->format('Y-m-d');
            $mission = $missions[$key] ?? null;
            $reason = match (true) {
                $mission !== null => 'MISSION',
                isset($released[$key]) => 'RELEASED_ROOM',
                isset($cancelled[$key]) => 'EXCEPTION',
                default => null,
            };
            if ($reason !== null) {
                $withheld[] = ['date' => $key, 'reason' => $reason, 'mission' => $mission !== null ? self::mission($mission) : null];
            } elseif ($date <= $horizonEnd) {
                $offered[] = $key;
            }
        }

        $plan = [
            'effectiveDate'   => $from->format('Y-m-d'),
            'nominativeEnd'   => $from->modify('-1 day')->format('Y-m-d'),
            'endDate'         => $post->getEndDate()?->format('Y-m-d'),
            'suggestedTitle'  => FreeSchedulePostService::suggestTitle($post->getRecurrence()->getWeekdays(), $post->getPeriod(), $post->getSite()),
            'hours'           => $this->freePosts->defaultHours($post->getSite(), $post->getPeriod()),
            'horizonEnd'      => $horizonEnd->format('Y-m-d'),
            'offeredDates'    => $offered,
            'withheld'        => $withheld,
            'manualExceptions' => $manual,
            'blockingDrafts'  => $this->blockingDrafts($post, $from),
        ];

        return $plan + ['fingerprint' => hash('sha256', json_encode([$plan, $post->getId()], JSON_THROW_ON_ERROR))];
    }

    /**
     * Exceptions du poste à partir de la date : les annulations sont reportées sur le poste libre, les
     * autres (déplacement, horaires, instrumentiste) n'ont pas d'équivalent et restent à l'appréciation du manager.
     *
     * @return array{0: array<string, true>, 1: list<array<string, ?string>>}
     */
    private function exceptions(SurgeonSchedulePost $post, \DateTimeImmutable $from): array
    {
        /** @var PlanningOccurrenceException[] $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('e')->from(PlanningOccurrenceException::class, 'e')
            ->where('e.post = :post')->andWhere('e.occurrenceDate >= :from')
            ->setParameter('post', $post)->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->orderBy('e.occurrenceDate', 'ASC')
            ->getQuery()->getResult();

        $cancelled = $manual = [];
        foreach ($rows as $row) {
            $date = $row->getOccurrenceDate()->format('Y-m-d');
            if ($row->getType() === OccurrenceExceptionType::CANCELLED) {
                $cancelled[$date] = true;
                continue;
            }
            $manual[] = [
                'date'      => $date,
                'type'      => $row->getType()->value,
                'movedTo'   => $row->getOverrideDate()?->format('Y-m-d'),
                'startTime' => $row->getOverrideStartTime()?->format('H:i'),
                'endTime'   => $row->getOverrideEndTime()?->format('H:i'),
            ];
        }

        return [$cancelled, $manual];
    }

    /**
     * Plannings en construction qui couvrent le site à partir de la date, et brouillons de mission du poste
     * qui n'appartiennent à aucun planning.
     *
     * @return list<array{versionId: ?int, periodStart: string, periodEnd: string}>
     */
    private function blockingDrafts(SurgeonSchedulePost $post, \DateTimeImmutable $from): array
    {
        /** @var PlanningVersion[] $versions */
        $versions = $this->em->createQueryBuilder()
            ->select('v')->from(PlanningVersion::class, 'v')
            ->where('v.status = :draft')->andWhere('v.periodEnd >= :from')
            ->setParameter('draft', PlanningVersionStatus::DRAFT)->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->orderBy('v.periodStart', 'ASC')->addOrderBy('v.id', 'ASC')
            ->getQuery()->getResult();

        $siteId = $post->getSite()?->getId();
        $out = [];
        foreach ($versions as $version) {
            $scope = $version->getScopeSiteIds();
            // Un brouillon de groupe sans périmètre enregistré est compté : on ne sait pas l'écarter.
            $covers = $version->getSite() !== null
                ? $version->getSite()->getId() === $siteId
                : $scope === null || in_array($siteId, array_map('intval', $scope), true);
            if ($covers) {
                $out[] = ['versionId' => $version->getId(), 'periodStart' => $version->getPeriodStart()->format('Y-m-d'), 'periodEnd' => $version->getPeriodEnd()->format('Y-m-d')];
            }
        }

        $orphans = $this->em->createQueryBuilder()
            ->select('MIN(m.scheduleOccurrenceDate) AS first', 'MAX(m.scheduleOccurrenceDate) AS last')->from(Mission::class, 'm')
            ->where('m.schedulePost = :post')->andWhere('m.status = :draft')->andWhere('m.planningVersion IS NULL')->andWhere('m.scheduleOccurrenceDate >= :from')
            ->setParameter('post', $post)->setParameter('draft', MissionStatus::DRAFT)->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->getQuery()->getSingleResult();
        if ($orphans['first'] !== null) {
            $out[] = ['versionId' => null, 'periodStart' => substr((string) $orphans['first'], 0, 10), 'periodEnd' => substr((string) $orphans['last'], 0, 10)];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function mission(Mission $mission): array
    {
        $instrumentist = $mission->getInstrumentist();

        return [
            'id'            => $mission->getId(),
            'status'        => $mission->getStatus()->value,
            'surgeon'       => $mission->getSurgeon()?->getDrName(),
            'instrumentist' => $instrumentist !== null ? trim(($instrumentist->getFirstname() ?? '') . ' ' . ($instrumentist->getLastname() ?? '')) ?: $instrumentist->getEmail() : null,
        ];
    }
}
