<?php

namespace App\Repository;

use App\Entity\ReleasedOperatingRoomSlot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * « Salles libérées » (Lot D). Pagination et filtres entièrement en base, même convention que
 * `SurgeonAbsenceCommunicationRepository` (Lot C).
 */
class ReleasedOperatingRoomSlotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ReleasedOperatingRoomSlot::class);
    }

    /**
     * @param list<int>|null $siteIds Restreint aux sites listés (scoping chirurgien via ses
     *        affiliations) — null signifie "aucune restriction" (manager, tous sites).
     * @return array{items: list<ReleasedOperatingRoomSlot>, total: int}
     */
    public function findForList(
        ?array $siteIds,
        ?int $siteId = null,
        ?string $status = null,
        ?int $surgeonId = null,
        bool $includePast = false,
        int $page = 1,
        int $limit = 25,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?string $period = null,
        ?int $visibleToSurgeonId = null,
    ): array {
        $itemsQb = $this->createQueryBuilder('s')
            ->leftJoin('s.site', 'site')->addSelect('site')
            ->leftJoin('s.surgeon', 'surgeon')->addSelect('surgeon')
            // D-124 — reprise en cours : chargée d'emblée (jamais un N+1 par ligne).
            ->leftJoin('s.claimedBy', 'claimedBy')->addSelect('claimedBy')
            ->leftJoin('s.takeoverMission', 'takeoverMission')->addSelect('takeoverMission')
            ->leftJoin('takeoverMission.instrumentist', 'takeoverInstrumentist')->addSelect('takeoverInstrumentist')
            ->orderBy('s.occurrenceDate', 'ASC')
            ->addOrderBy('s.id', 'ASC')
            ->setMaxResults($limit)
            ->setFirstResult(max($page - 1, 0) * $limit);
        $this->applyFilters($itemsQb, 's', $siteIds, $siteId, $status, $surgeonId, $includePast, $dateFrom, $dateTo, $period, $visibleToSurgeonId);

        $countQb = $this->createQueryBuilder('s')->select('COUNT(s.id)');
        $this->applyFilters($countQb, 's', $siteIds, $siteId, $status, $surgeonId, $includePast, $dateFrom, $dateTo, $period, $visibleToSurgeonId);

        /** @var list<ReleasedOperatingRoomSlot> $items */
        $items = $itemsQb->getQuery()->getResult();
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        return ['items' => $items, 'total' => $total];
    }

    /**
     * D-161 — un créneau précis, s'il est visible par ce chirurgien selon exactement les mêmes
     * filtres que sa liste (`GET /api/me/available-rooms`) ; null sinon.
     *
     * @param list<int> $siteIds affiliations du chirurgien
     */
    public function findVisibleToSurgeon(int $id, array $siteIds, int $surgeonId): ?ReleasedOperatingRoomSlot
    {
        $qb = $this->createQueryBuilder('s')
            ->andWhere('s.id = :id')->setParameter('id', $id);
        $this->applyFilters($qb, 's', $siteIds, null, null, null, false, visibleToSurgeonId: $surgeonId);

        /** @var ReleasedOperatingRoomSlot|null $slot */
        $slot = $qb->getQuery()->getOneOrNullResult();

        return $slot;
    }

    /**
     * Compteur seul — même filtres que `findForList()`, sans charger les lignes. Utilisé par
     * l'endpoint léger `GET /api/me/available-rooms/count` (badge CTA planning chirurgien).
     *
     * @param list<int>|null $siteIds
     */
    public function countForList(
        ?array $siteIds,
        ?int $siteId = null,
        ?string $status = null,
        ?int $surgeonId = null,
        bool $includePast = false,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?string $period = null,
    ): int {
        $qb = $this->createQueryBuilder('s')->select('COUNT(s.id)');
        $this->applyFilters($qb, 's', $siteIds, $siteId, $status, $surgeonId, $includePast, $dateFrom, $dateTo, $period);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /** @param list<int>|null $siteIds */
    private function applyFilters(
        \Doctrine\ORM\QueryBuilder $qb,
        string $alias,
        ?array $siteIds,
        ?int $siteId,
        ?string $status,
        ?int $surgeonId,
        bool $includePast,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?string $period = null,
        ?int $visibleToSurgeonId = null,
    ): void {
        // D-194 (release de repli, D-187) — seules les salles libérées par absence sont servies :
        // les dates de postes libres (et leur statut WITHDRAWN) restent en base, intactes, invisibles.
        $qb->andWhere("$alias.source = :compatSource")->setParameter('compatSource', \App\Enum\ReleasedRoomSlotSource::ABSENCE_RELEASE->value);
        // D-124 — côté chirurgien, une salle reprise par un AUTRE chirurgien n'est plus une
        // « salle disponible » : elle disparaît de sa liste. Il voit toujours les créneaux
        // AVAILABLE, plus ceux qu'il a lui-même repris (état « Salle reprise » + Mission).
        if ($visibleToSurgeonId !== null) {
            $qb->andWhere("($alias.status = :availableStatus OR $alias.claimedBy = :viewerId)")
                ->setParameter('availableStatus', \App\Enum\ReleasedRoomSlotStatus::AVAILABLE->value)
                ->setParameter('viewerId', $visibleToSurgeonId);
        }
        if ($siteIds !== null) {
            if (empty($siteIds)) {
                // Aucune affiliation — jamais interpréter comme "tous les sites" (§10 : ne
                // jamais exposer une salle d'un site sans affiliation).
                $qb->andWhere('1 = 0');
                return;
            }
            $qb->andWhere("$alias.site IN (:siteIds)")->setParameter('siteIds', $siteIds);
        }
        if ($siteId !== null) {
            $qb->andWhere("$alias.site = :siteId")->setParameter('siteId', $siteId);
        }
        if ($status !== null) {
            $qb->andWhere("$alias.status = :status")->setParameter('status', $status);
        }
        if ($surgeonId !== null) {
            $qb->andWhere("$alias.surgeon = :surgeonId")->setParameter('surgeonId', $surgeonId);
        }
        if (!$includePast) {
            $qb->andWhere("$alias.occurrenceDate >= :today")
                ->setParameter('today', new \DateTimeImmutable('today'), 'date_immutable');
        }
        // dateFrom/dateTo resserrent la fenêtre en plus du plancher includePast ci-dessus —
        // jamais un moyen de contourner le "jamais de passé" côté chirurgien (§9) : le
        // contrôleur self n'expose de toute façon jamais includePast=true.
        if ($dateFrom !== null) {
            $qb->andWhere("$alias.occurrenceDate >= :dateFrom")->setParameter('dateFrom', $dateFrom, 'date_immutable');
        }
        if ($dateTo !== null) {
            $qb->andWhere("$alias.occurrenceDate <= :dateTo")->setParameter('dateTo', $dateTo, 'date_immutable');
        }
        if ($period !== null) {
            $qb->andWhere("$alias.period = :period")->setParameter('period', $period);
        }
    }

    public function existsFor(int $siteId, int $postId, \DateTimeImmutable $occurrenceDate): bool
    {
        return $this->createQueryBuilder('s')
            ->select('1')
            ->where('s.site = :siteId')
            ->andWhere('s.postId = :postId')
            ->andWhere('s.occurrenceDate = :date')
            ->setParameter('siteId', $siteId)
            ->setParameter('postId', $postId)
            ->setParameter('date', $occurrenceDate, 'date_immutable')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult() !== null;
    }
}
