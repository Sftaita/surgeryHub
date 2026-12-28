<?php

namespace App\Repository;

use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\RoomReservationCancellationRequest;
use App\Enum\RoomCancellationRequestStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<RoomReservationCancellationRequest> */
class RoomReservationCancellationRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RoomReservationCancellationRequest::class);
    }

    public function findPendingForSlot(ReleasedOperatingRoomSlot $slot): ?RoomReservationCancellationRequest
    {
        return $this->findOneBy(['slot' => $slot, 'status' => RoomCancellationRequestStatus::PENDING]);
    }

    /** Latest request of the current reservation (same mission) — what the payload shows. */
    public function findLatestForReservation(ReleasedOperatingRoomSlot $slot): ?RoomReservationCancellationRequest
    {
        if ($slot->getTakeoverMission() === null) {
            return null;
        }

        return $this->findOneBy(['slot' => $slot, 'mission' => $slot->getTakeoverMission()], ['id' => 'DESC']);
    }

    /** @return list<RoomReservationCancellationRequest> */
    public function findByStatus(?RoomCancellationRequestStatus $status, int $limit = 100): array
    {
        $qb = $this->createQueryBuilder('r')
            ->addSelect('s', 'u')
            ->join('r.slot', 's')
            ->join('r.requestedBy', 'u')
            ->orderBy('r.createdAt', $status === RoomCancellationRequestStatus::PENDING ? 'ASC' : 'DESC')
            ->setMaxResults($limit);
        if ($status !== null) {
            $qb->andWhere('r.status = :status')->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }
}
