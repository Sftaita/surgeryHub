<?php

namespace App\Entity;

use App\Enum\PreassignmentEndReason;
use App\Enum\PreassignmentStatus;
use Doctrine\ORM\Mapping as ORM;

/**
 * D-194 (lot 04) — une instrumentiste proposée, puis engagée sous condition, sur UNE date de poste libre.
 *
 * Jamais supprimée ni rouverte : une nouvelle proposition est une nouvelle ligne. Au plus une ligne vivante par date :
 * `liveOccurrenceId` vaut l'id de la date tant que la ligne est PENDING ou ACCEPTED, NULL ensuite, et porte une contrainte UNIQUE.
 * Toute écriture passe par FreePostPreassignmentService, sous le verrou de la date.
 *
 * `releaseOn` : jour où elle est libérée si personne n'a réservé, fixé à l'envoi selon le délai du poste.
 */
#[ORM\Entity]
#[ORM\Table(name: 'free_post_preassignment')]
#[ORM\UniqueConstraint(name: 'uniq_preassignment_live_occurrence', columns: ['live_occurrence_id'])]
#[ORM\UniqueConstraint(name: 'uniq_preassignment_mission', columns: ['mission_id'])]
#[ORM\Index(columns: ['instrumentist_id', 'status'], name: 'idx_preassignment_person_status')]
#[ORM\Index(columns: ['status', 'release_on'], name: 'idx_preassignment_status_release')]
class FreePostPreassignment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'occurrence_id', nullable: false, onDelete: 'RESTRICT')]
    private ReleasedOperatingRoomSlot $occurrence;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'instrumentist_id', nullable: false, onDelete: 'RESTRICT')]
    private User $instrumentist;

    /** Dates proposées ensemble : une seule notification. */
    #[ORM\Column(length: 36)]
    private string $offerRef;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'offered_by_id', nullable: false, onDelete: 'RESTRICT')]
    private User $offeredBy;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $offeredAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $respondBy;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $releaseOn;

    #[ORM\Column(enumType: PreassignmentStatus::class, length: 16)]
    private PreassignmentStatus $status = PreassignmentStatus::PENDING;

    #[ORM\Column(name: 'live_occurrence_id', type: 'integer', nullable: true)]
    private ?int $liveOccurrenceId;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $respondedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column(enumType: PreassignmentEndReason::class, length: 32, nullable: true)]
    private ?PreassignmentEndReason $endReason = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'ended_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $endedBy = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'mission_id', nullable: true, onDelete: 'SET NULL')]
    private ?Mission $mission = null;

    public function __construct(ReleasedOperatingRoomSlot $occurrence, User $instrumentist, string $offerRef, User $offeredBy, \DateTimeImmutable $offeredAt, \DateTimeImmutable $respondBy, \DateTimeImmutable $releaseOn)
    {
        $this->occurrence = $occurrence;
        $this->instrumentist = $instrumentist;
        $this->offerRef = $offerRef;
        $this->offeredBy = $offeredBy;
        $this->offeredAt = $offeredAt;
        $this->respondBy = $respondBy;
        $this->releaseOn = $releaseOn;
        $this->liveOccurrenceId = $occurrence->getId();
    }

    public function getId(): ?int { return $this->id; }
    public function getOccurrence(): ReleasedOperatingRoomSlot { return $this->occurrence; }
    public function getInstrumentist(): User { return $this->instrumentist; }
    public function getOfferRef(): string { return $this->offerRef; }
    public function getOfferedBy(): User { return $this->offeredBy; }
    public function getOfferedAt(): \DateTimeImmutable { return $this->offeredAt; }
    public function getRespondBy(): \DateTimeImmutable { return $this->respondBy; }
    public function getReleaseOn(): \DateTimeImmutable { return $this->releaseOn; }
    public function getStatus(): PreassignmentStatus { return $this->status; }
    public function getRespondedAt(): ?\DateTimeImmutable { return $this->respondedAt; }
    public function getEndedAt(): ?\DateTimeImmutable { return $this->endedAt; }
    public function getEndReason(): ?PreassignmentEndReason { return $this->endReason; }
    public function getEndedBy(): ?User { return $this->endedBy; }
    public function getMission(): ?Mission { return $this->mission; }

    public function accept(\DateTimeImmutable $at): static
    {
        $this->assertStatus(PreassignmentStatus::PENDING);
        $this->status = PreassignmentStatus::ACCEPTED;
        $this->respondedAt = $at;

        return $this;
    }

    public function refuse(\DateTimeImmutable $at): static
    {
        $this->assertStatus(PreassignmentStatus::PENDING);
        $this->status = PreassignmentStatus::REFUSED;
        $this->respondedAt = $at;
        $this->liveOccurrenceId = null;

        return $this;
    }

    public function end(PreassignmentEndReason $reason, ?User $by, \DateTimeImmutable $at): static
    {
        $this->assertStatus(PreassignmentStatus::PENDING, PreassignmentStatus::ACCEPTED);
        $this->status = PreassignmentStatus::ENDED;
        $this->endReason = $reason;
        $this->endedBy = $by;
        $this->endedAt = $at;
        $this->liveOccurrenceId = null;

        return $this;
    }

    public function convert(Mission $mission): static
    {
        $this->assertStatus(PreassignmentStatus::ENDED); // closed first: the mission takes the commitment over
        $this->status = PreassignmentStatus::CONVERTED;
        $this->endReason = null;
        $this->mission = $mission;

        return $this;
    }

    /** A longer release delay frees earlier; a shorter one never extends what was accepted. */
    public function releaseNoLaterThan(\DateTimeImmutable $day, \DateTimeImmutable $respondBy): static
    {
        $this->releaseOn = min($this->releaseOn, $day);
        $this->respondBy = min($this->respondBy, $respondBy);

        return $this;
    }

    private function assertStatus(PreassignmentStatus ...$allowed): void
    {
        if (!in_array($this->status, $allowed, true)) {
            throw new \LogicException(sprintf('Transition de préaffectation impossible depuis %s (D-194).', $this->status->value));
        }
    }
}
