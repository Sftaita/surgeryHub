<?php

namespace App\Repository;

use App\Entity\FreeSchedulePost;
use App\Enum\FreePostStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FreeSchedulePost>
 */
class FreeSchedulePostRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FreeSchedulePost::class);
    }

    /**
     * Postes actifs d'abord, puis par titre (liste de l'onglet Postes).
     *
     * @return list<FreeSchedulePost>
     */
    public function search(?int $siteId, ?FreePostStatus $status): array
    {
        $qb = $this->createQueryBuilder('p')
            ->addSelect('CASE WHEN p.status = :active THEN 0 ELSE 1 END AS HIDDEN activeFirst')
            ->setParameter('active', FreePostStatus::ACTIVE)
            ->orderBy('activeFirst', 'ASC')
            ->addOrderBy('p.title', 'ASC')
            ->addOrderBy('p.id', 'ASC');

        if ($siteId !== null) {
            $qb->andWhere('p.site = :siteId')->setParameter('siteId', $siteId);
        }
        if ($status !== null) {
            $qb->andWhere('p.status = :status')->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }

    /** @return list<FreeSchedulePost> */
    public function findActive(): array
    {
        return $this->findBy(['status' => FreePostStatus::ACTIVE], ['id' => 'ASC']);
    }
}
