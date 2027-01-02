<?php

namespace App\Entity;

use App\Enum\FreePostStatus;
use App\Enum\MissionType;
use App\Enum\ShiftPeriod;
use App\Repository\FreeSchedulePostRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * D-194 — poste libre récurrent : une plage opératoire disponible, sans chirurgien désigné
 * (architecture B : entité dédiée, distincte du poste nominatif `SurgeonSchedulePost`, dont le
 * chirurgien reste obligatoire).
 *
 * Un poste libre ne génère AUCUNE mission. Il génère des disponibilités : ses occurrences sont
 * matérialisées, sur un horizon glissant, dans `released_operating_room_slot` (source FREE_POST),
 * le module « Salles disponibles » existant. Une mission n'existe qu'après la réservation d'une
 * occurrence par un chirurgien autorisé.
 *
 * Récurrence : le même embeddable `RecurrenceRule` et le même moteur `RecurrenceExpander` que les
 * postes nominatifs (D-197 : toutes les semaines, ou une semaine sur deux à partir d'une date de
 * référence — jamais de parité ISO).
 *
 * Horaires portés par le poste (pré-remplis depuis `ShiftPeriodConfig`, modifiables) et
 * snapshotés sur chaque occurrence. Écrit exclusivement par `FreeSchedulePostService` ; historisé
 * par le journal gouverné (`FreeSchedulePostDescriber`). Jamais supprimé : désactivé.
 */
#[ORM\Entity(repositoryClass: FreeSchedulePostRepository::class)]
#[ORM\Table(name: 'free_schedule_post')]
#[ORM\Index(columns: ['site_id', 'status'], name: 'idx_free_post_site_status')]
class FreeSchedulePost
{
    public const TITLE_MAX_LENGTH = 120;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: self::TITLE_MAX_LENGTH)]
    private string $title;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?Hospital $site = null;

    #[ORM\Column(enumType: MissionType::class, length: 20)]
    private MissionType $type = MissionType::BLOCK;

    #[ORM\Column(enumType: ShiftPeriod::class, length: 12)]
    private ShiftPeriod $period;

    #[ORM\Column(type: 'time_immutable')]
    private \DateTimeImmutable $startTime;

    #[ORM\Column(type: 'time_immutable')]
    private \DateTimeImmutable $endTime;

    #[ORM\Embedded(class: RecurrenceRule::class)]
    private RecurrenceRule $recurrence;

    #[ORM\Column(type: 'date_immutable')]
    private \DateTimeImmutable $startDate;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $endDate = null;

    /** Lot 02b — le poste nominatif dont ce poste libre a pris la suite, le cas échéant. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'converted_from_post_id', nullable: true, onDelete: 'SET NULL')]
    private ?SurgeonSchedulePost $convertedFromPost = null;

    #[ORM\Column(type: 'smallint', options: ['default' => 14])]
    private int $releaseLeadDays = 14;

    #[ORM\Column(enumType: FreePostStatus::class, length: 16)]
    private FreePostStatus $status = FreePostStatus::ACTIVE;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    private ?User $createdBy = null;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable')]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
        $this->recurrence = new RecurrenceRule();
    }

    public function getId(): ?int { return $this->id; }

    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): static { $this->title = $title; return $this; }

    public function getSite(): ?Hospital { return $this->site; }
    public function setSite(Hospital $site): static { $this->site = $site; return $this; }

    public function getType(): MissionType { return $this->type; }
    public function setType(MissionType $type): static { $this->type = $type; return $this; }

    public function getPeriod(): ShiftPeriod { return $this->period; }
    public function setPeriod(ShiftPeriod $period): static { $this->period = $period; return $this; }

    public function getStartTime(): \DateTimeImmutable { return $this->startTime; }
    public function setStartTime(\DateTimeImmutable $startTime): static { $this->startTime = $startTime; return $this; }

    public function getEndTime(): \DateTimeImmutable { return $this->endTime; }
    public function setEndTime(\DateTimeImmutable $endTime): static { $this->endTime = $endTime; return $this; }

    public function getRecurrence(): RecurrenceRule { return $this->recurrence; }
    public function setRecurrence(RecurrenceRule $recurrence): static { $this->recurrence = $recurrence; return $this; }

    public function getStartDate(): \DateTimeImmutable { return $this->startDate; }
    public function setStartDate(\DateTimeImmutable $startDate): static { $this->startDate = $startDate; return $this; }

    /** D-194 (lot 04) — days before a date at which its pre-assigned instrumentist is freed if nobody reserved it. */
    public function getReleaseLeadDays(): int { return $this->releaseLeadDays; }
    public function setReleaseLeadDays(int $days): static { $this->releaseLeadDays = $days; return $this; }

    public function getConvertedFromPost(): ?SurgeonSchedulePost { return $this->convertedFromPost; }
    public function setConvertedFromPost(?SurgeonSchedulePost $post): static { $this->convertedFromPost = $post; return $this; }

    public function getEndDate(): ?\DateTimeImmutable { return $this->endDate; }
    public function setEndDate(?\DateTimeImmutable $endDate): static { $this->endDate = $endDate; return $this; }

    public function getStatus(): FreePostStatus { return $this->status; }
    public function isActive(): bool { return $this->status === FreePostStatus::ACTIVE; }

    /** Transitions — appelées uniquement par FreeSchedulePostService (endpoints dédiés). */
    public function markInactive(): static { $this->status = FreePostStatus::INACTIVE; return $this; }
    public function markActive(): static { $this->status = FreePostStatus::ACTIVE; return $this; }

    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(User $createdBy): static { $this->createdBy = $createdBy; return $this; }

    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }

    public function getUpdatedAt(): \DateTimeImmutable { return $this->updatedAt; }
    public function touch(\DateTimeImmutable $at): static { $this->updatedAt = $at; return $this; }
}
