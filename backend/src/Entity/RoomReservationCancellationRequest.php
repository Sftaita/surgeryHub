<?php

namespace App\Entity;

use App\Enum\RoomCancellationRequestStatus;
use App\Repository\RoomReservationCancellationRequestRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * D-194 (Batch 03, D-2) — demande d'annulation de la réservation ferme d'une occurrence de poste
 * libre (`ReleasedOperatingRoomSlot` source FREE_POST, CLAIMED).
 *
 * Le chirurgien ne peut pas annuler lui-même : il demande, motif obligatoire. Tant qu'un manager n'a
 * pas décidé, rien ne change (salle réservée, mission active, affectation inchangée). Acceptée : la
 * mission est annulée par le workflow existant et la salle remise à disposition ou retirée, au choix
 * du manager (`reopenRoom`). Refusée : la réservation reste.
 *
 * Une seule demande PENDING par salle : `pendingSlotId` vaut l'id de la salle tant que la demande est
 * en attente, NULL ensuite, et porte une contrainte UNIQUE (MySQL n'a pas d'index partiel ; plusieurs
 * NULL sont admis). Les écritures se font en plus sous le verrou de la salle.
 */
#[ORM\Entity(repositoryClass: RoomReservationCancellationRequestRepository::class)]
#[ORM\Table(name: 'room_reservation_cancellation_request')]
#[ORM\UniqueConstraint(name: 'uniq_room_cancel_pending_slot', columns: ['pending_slot_id'])]
#[ORM\Index(columns: ['status', 'created_at'], name: 'idx_room_cancel_status_created')]
class RoomReservationCancellationRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'slot_id', nullable: false, onDelete: 'RESTRICT')]
    private ReleasedOperatingRoomSlot $slot;

    /** La mission de la réservation au moment de la demande (jamais modifiée par la demande). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'mission_id', nullable: true, onDelete: 'SET NULL')]
    private ?Mission $mission = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'requested_by_id', nullable: false)]
    private User $requestedBy;

    #[ORM\Column(type: 'text')]
    private string $reason;

    #[ORM\Column(enumType: RoomCancellationRequestStatus::class, length: 16)]
    private RoomCancellationRequestStatus $status = RoomCancellationRequestStatus::PENDING;

    #[ORM\Column(name: 'pending_slot_id', type: 'integer', nullable: true)]
    private ?int $pendingSlotId = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'decided_by_id', nullable: true)]
    private ?User $decidedBy = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $decidedAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $decisionComment = null;

    /** Acceptée : la salle a-t-elle été remise à disposition (true) ou retirée (false) ? */
    #[ORM\Column(type: 'boolean', nullable: true)]
    private ?bool $reopenRoom = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    public function __construct(ReleasedOperatingRoomSlot $slot, ?Mission $mission, User $requestedBy, string $reason, \DateTimeImmutable $at)
    {
        $this->slot = $slot;
        $this->mission = $mission;
        $this->requestedBy = $requestedBy;
        $this->reason = $reason;
        $this->pendingSlotId = $slot->getId();
        $this->createdAt = $at;
    }

    public function getId(): ?int { return $this->id; }
    public function getSlot(): ReleasedOperatingRoomSlot { return $this->slot; }
    public function getMission(): ?Mission { return $this->mission; }
    public function getRequestedBy(): User { return $this->requestedBy; }
    public function getReason(): string { return $this->reason; }
    public function getStatus(): RoomCancellationRequestStatus { return $this->status; }
    public function isPending(): bool { return $this->status === RoomCancellationRequestStatus::PENDING; }
    public function getDecidedBy(): ?User { return $this->decidedBy; }
    public function getDecidedAt(): ?\DateTimeImmutable { return $this->decidedAt; }
    public function getDecisionComment(): ?string { return $this->decisionComment; }
    public function getReopenRoom(): ?bool { return $this->reopenRoom; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function accept(User $manager, bool $reopenRoom, ?string $comment, \DateTimeImmutable $at): static
    {
        $this->decide(RoomCancellationRequestStatus::ACCEPTED, $manager, $comment, $at);
        $this->reopenRoom = $reopenRoom;
        return $this;
    }

    public function refuse(User $manager, ?string $comment, \DateTimeImmutable $at): static
    {
        return $this->decide(RoomCancellationRequestStatus::REFUSED, $manager, $comment, $at);
    }

    private function decide(RoomCancellationRequestStatus $status, User $manager, ?string $comment, \DateTimeImmutable $at): static
    {
        if (!$this->isPending()) {
            throw new \LogicException('Only a PENDING cancellation request can be decided (D-2).');
        }
        $this->status = $status;
        $this->pendingSlotId = null;
        $this->decidedBy = $manager;
        $this->decidedAt = $at;
        $this->decisionComment = $comment;
        return $this;
    }
}
