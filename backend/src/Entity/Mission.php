<?php

namespace App\Entity;

use App\Entity\Traits\TimestampableTrait;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\SchedulePrecision;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Entity]
#[ORM\HasLifecycleCallbacks]
#[ORM\Index(columns: ['updated_at'], name: 'IDX_MISSION_UPDATED_AT')]
#[ORM\Index(columns: ['start_at', 'end_at'], name: 'idx_mission_start_end')]
// EPIC Pilotage financier, Lot 7 (D-077) — période d'activité filtrée par statut
// (overview/pipeline "missions VALIDATED sans calcul").
#[ORM\Index(columns: ['start_at', 'status'], name: 'idx_mission_start_status')]
// D-156 — stable post occurrence of a generated mission (PlanningGeneratorServiceV2::claimMission()).
#[ORM\Index(columns: ['schedule_post_id', 'schedule_occurrence_date'], name: 'idx_mission_schedule_occurrence')]
class Mission
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['mission:read', 'mission:read_manager', 'service:read', 'service:read_manager', 'export:read'])]
    private ?int $id = null;

    #[ORM\Column(enumType: MissionStatus::class)]
    #[Groups(['mission:read', 'mission:read_manager', 'service:read', 'service:read_manager', 'export:read'])]
    private MissionStatus $status = MissionStatus::DRAFT;

    /**
     * D-110 (J-14) — NULL means "no escalation sent for the CURRENT OPEN episode" (including
     * "never been OPEN" / "not OPEN right now"). Reset to NULL by MissionPostDeployService
     * every time this Mission truly leaves OPEN (to ASSIGNED or CANCELLED) — see
     * MissionPostDeployService::resetEscalationIfLeavingOpen(). Only ever set by
     * CheckUncoveredEscalationsCommand.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $uncoveredEscalationSentAt = null;

    #[ORM\Column(enumType: SchedulePrecision::class)]
    #[Groups(['mission:read', 'mission:read_manager', 'service:read', 'service:read_manager', 'export:read'])]
    private SchedulePrecision $schedulePrecision = SchedulePrecision::EXACT;

    #[ORM\Column(enumType: MissionType::class)]
    #[Groups(['mission:read', 'mission:read_manager', 'service:read', 'service:read_manager', 'export:read'])]
    private ?MissionType $type = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['mission:read', 'mission:read_manager', 'rating:read', 'export:read'])]
    private ?User $surgeon = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?User $instrumentist = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['mission:read_manager', 'export:read'])]
    private ?User $createdBy = null;

    #[ORM\ManyToOne(inversedBy: 'missions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?Hospital $site = null;

    // D-066: business_datetime_immutable, not datetime_immutable — see
    // App\Doctrine\Type\BusinessDateTimeImmutableType. Same underlying DATETIME column;
    // only the PHP-side hydration is timezone-correct (Europe/Brussels, not container UTC).
    #[ORM\Column(type: 'business_datetime_immutable')]
    #[Groups(['mission:read', 'mission:read_manager', 'service:read', 'service:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $startAt = null;

    #[ORM\Column(type: 'business_datetime_immutable')]
    #[Groups(['mission:read', 'mission:read_manager', 'service:read', 'service:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $endAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $submittedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $encodingLockedAt = null;

    /** Lot 7 (D-070) — instant du POST .../encoding/start le plus récent (rafraîchi si
     *  un reject/reopen renvoie la mission en ENCODING_IN_PROGRESS puis qu'elle redémarre). */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $encodingStartedAt = null;

    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $invoiceGeneratedAt = null;

    /** D-083 — marque le rappel d'encodage D+1 comme envoyé ; au plus un par mission. */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $encodingReminderSentAt = null;

    /**
     * D-155 — activité réellement exécutée sans instrumentiste : un FAIT posé sur la mission
     * (jamais un statut), par le chirurgien de la mission ou un manager, quand une mission
     * OPEN commencée n'a été couverte par personne. Ouvre l'encodage interventions / matériel
     * sans heures ; le calcul ne porte que sur la firme. Effacé seulement par l'annulation
     * auditée de la déclaration (manager).
     */
    #[ORM\Column(name: 'executed_without_instrumentist_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $executedWithoutInstrumentistAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'executed_without_instrumentist_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $executedWithoutInstrumentistBy = null;

    /**
     * D-171 — reprise manager : interventions et matériel validés alors que les heures prestées de
     * l'instrumentiste manquaient. Un FAIT (jamais une heure créée ni validée) : tant que ces heures
     * manquent, elles restent déclarables malgré le verrou de l'encodage
     * (MissionEncodingCorrectionPolicy::hoursPendingAfterValidation()).
     */
    #[ORM\Column(name: 'encoding_validated_without_hours_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $encodingValidatedWithoutHoursAt = null;

    // ✅ Lot B1 — mission_declared fields (modèle uniquement)
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?\DateTimeImmutable $declaredAt = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?string $declaredComment = null;

    /**
     * Lot 7 (D-070) suite — justification instrumentiste requise à la clôture si aucune
     * ligne de matériel active n'a été encodée (voir
     * MissionEncodingWorkflowService::complete()). Conservé pour traçabilité même après
     * une resoumission ultérieure avec matériel — ne jamais effacer automatiquement,
     * seulement conditionner son affichage manager à $submittedWithoutMaterial.
     */
    #[ORM\Column(type: 'text', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?string $noMaterialComment = null;

    /**
     * Fige, à CHAQUE clôture (complete()), si CETTE soumission avait 0 ligne de matériel
     * active. Sans ce flag distinct du commentaire, impossible de savoir après une
     * resoumission avec matériel si $noMaterialComment est encore une justification
     * active ou un vestige d'une soumission précédente — jamais dérivé après coup d'un
     * comptage live (qui peut devenir inaccessible une fois la mission verrouillée).
     */
    #[ORM\Column(type: 'boolean', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?bool $submittedWithoutMaterial = null;

    /**
     * D-156 — libellé de salle FACULTATIF (« Salle 3 », « Bloc B »), posé par le manager.
     * Purement descriptif : n'intervient dans aucune règle (regroupement, conflit,
     * facturation), jamais exigé, jamais produit par la génération du planning. Sert à
     * distinguer deux missions simultanées d'une même prestation.
     */
    #[ORM\Column(length: 60, nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager', 'export:read'])]
    private ?string $roomLabel = null;

    /**
     * D-156 — the recurring post occurrence this mission was generated for: the post and the
     * date of its occurrence (the ORIGINAL date for a MOVED occurrence). A stable identity,
     * never derived from the times: PlanningGeneratorServiceV2 matches a post's occurrence
     * to THIS mission first, so two rooms of the same surgeon, site and identical times are
     * never swapped in the editor. Null for a mission not generated from a post (manual,
     * surgeon request, room takeover) or generated before the link existed
     * (app:mission:link-schedule-posts). Never a business rule beyond that matching.
     */
    #[ORM\ManyToOne(targetEntity: SurgeonSchedulePost::class)]
    #[ORM\JoinColumn(name: 'schedule_post_id', nullable: true, onDelete: 'SET NULL')]
    private ?SurgeonSchedulePost $schedulePost = null;

    #[ORM\Column(type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $scheduleOccurrenceDate = null;

    /**
     * D-198 — what a manager adjusted on this mission while constructing the planning; null when
     * it is exactly what its post proposed. The recurring post itself is never modified.
     *  - added by hand: {"manual": true, "key": "<client key of the addition>"} — the key makes a
     *    replayed save idempotent, and a post never claims this mission as its own occurrence;
     *  - modified occurrence: {"initial": {surgeonId, siteId, instrumentistId, startTime, endTime}}
     *    — the values the post proposed when it was first modified (« Restaurer »).
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $planningAdjustment = null;

    /**
     * D-181 — relay ("relais") of a started mission: the mission this one continues, from its
     * start, with another instrumentist (MissionPostDeployService::relay()). The original keeps
     * its instrumentist and everything she encoded; its planned end becomes this mission's
     * start, so the slot is never counted twice. Never set by the planning generator.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'relay_of_mission_id', nullable: true, onDelete: 'SET NULL')]
    private ?Mission $relayOf = null;

    /**
     * D-182 — this CANCELLED mission was a duplicate: the existing mission kept in its place
     * for the same programme (MissionReplacementService). Traceability only — the kept mission
     * is never changed by the link.
     */
    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(name: 'replaced_by_mission_id', nullable: true, onDelete: 'SET NULL')]
    private ?Mission $replacedBy = null;

    #[ORM\ManyToOne(inversedBy: 'missions')]
    #[ORM\JoinColumn(nullable: true)]
    private ?PlanningVersion $planningVersion = null;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MissionClaim::class, orphanRemoval: true)]
    private Collection $claims;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MissionPublication::class, orphanRemoval: true)]
    private Collection $publications;

    /**
     * Lot 1 (Exécution & Valorisation) — le RÉALISÉ, distinct de ce bloc "planifié".
     * 0..1 : peut ne pas encore exister (voir MissionExecutionService::resolveEffectiveDuration()
     * pour le repli sur le planifié dans ce cas).
     */
    #[ORM\OneToOne(mappedBy: 'mission', targetEntity: MissionExecution::class, orphanRemoval: true)]
    private ?MissionExecution $execution = null;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: SurgeonRatingByInstrumentist::class, orphanRemoval: true)]
    private Collection $surgeonRatings;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: InstrumentistRating::class, orphanRemoval: true)]
    private Collection $instrumentistRatings;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: ImplantSubMission::class, orphanRemoval: true)]
    private Collection $implantSubMissions;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MissionIntervention::class, orphanRemoval: true)]
    private Collection $interventions;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MaterialLine::class, orphanRemoval: true)]
    private Collection $materialLines;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MaterialItemRequest::class, orphanRemoval: true)]
    private Collection $materialItemRequests;

    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: InterventionTypeRequest::class, orphanRemoval: true)]
    private Collection $interventionTypeRequests;

    /**
     * EPIC Revue instrumentiste, Lot 3 — orphanRemoval=false : un MissionInterventionDraft
     * n'est jamais supprimé au retrait de la collection (jamais un chemin de code qui le
     * fait de toute façon), même principe que FinancialCalculation (Lot 3, D-073).
     */
    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MissionInterventionDraft::class, orphanRemoval: false)]
    private Collection $missionInterventionDrafts;

    /** Lot 7 (D-070) — commentaires manager historisés (reject/reopen), jamais perdus. */
    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: MissionEncodingComment::class, orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'ASC'])]
    private Collection $encodingComments;

    /**
     * EPIC Exécution & Valorisation, Lot 3 (D-073) — 1—0..n : plusieurs calculs
     * successifs possibles (recalcul avant verrouillage). orphanRemoval=false : un
     * FinancialCalculation append-only n'est jamais supprimé au retrait de la
     * collection (jamais un chemin de code qui le fait de toute façon).
     */
    #[ORM\OneToMany(mappedBy: 'mission', targetEntity: FinancialCalculation::class, orphanRemoval: false)]
    #[ORM\OrderBy(['version' => 'ASC'])]
    private Collection $financialCalculations;

    public function __construct()
    {
        $this->claims = new ArrayCollection();
        $this->publications = new ArrayCollection();
        $this->surgeonRatings = new ArrayCollection();
        $this->instrumentistRatings = new ArrayCollection();
        $this->implantSubMissions = new ArrayCollection();
        $this->interventions = new ArrayCollection();
        $this->materialLines = new ArrayCollection();
        $this->materialItemRequests = new ArrayCollection();
        $this->interventionTypeRequests = new ArrayCollection();
        $this->missionInterventionDrafts = new ArrayCollection();
        $this->encodingComments = new ArrayCollection();
        $this->financialCalculations = new ArrayCollection();
    }

    public function getId(): ?int { return $this->id; }

    public function getStatus(): MissionStatus { return $this->status; }
    public function setStatus(MissionStatus $status): static { $this->status = $status; return $this; }

    public function getUncoveredEscalationSentAt(): ?\DateTimeImmutable { return $this->uncoveredEscalationSentAt; }
    public function setUncoveredEscalationSentAt(?\DateTimeImmutable $at): static { $this->uncoveredEscalationSentAt = $at; return $this; }

    public function getSchedulePrecision(): SchedulePrecision { return $this->schedulePrecision; }
    public function setSchedulePrecision(SchedulePrecision $schedulePrecision): static { $this->schedulePrecision = $schedulePrecision; return $this; }

    public function getType(): ?MissionType { return $this->type; }
    public function setType(MissionType $type): static { $this->type = $type; return $this; }

    public function getSurgeon(): ?User { return $this->surgeon; }
    public function setSurgeon(User $surgeon): static { $this->surgeon = $surgeon; return $this; }

    public function getInstrumentist(): ?User { return $this->instrumentist; }
    public function setInstrumentist(?User $instrumentist): static { $this->instrumentist = $instrumentist; return $this; }

    public function getCreatedBy(): ?User { return $this->createdBy; }
    public function setCreatedBy(User $createdBy): static { $this->createdBy = $createdBy; return $this; }

    public function getSite(): ?Hospital { return $this->site; }
    public function setSite(Hospital $site): static { $this->site = $site; return $this; }

    public function getStartAt(): ?\DateTimeImmutable { return $this->startAt; }
    public function setStartAt(\DateTimeImmutable $startAt): static { $this->startAt = $startAt; return $this; }

    public function getEndAt(): ?\DateTimeImmutable { return $this->endAt; }
    public function setEndAt(\DateTimeImmutable $endAt): static { $this->endAt = $endAt; return $this; }

    public function getSubmittedAt(): ?\DateTimeImmutable { return $this->submittedAt; }
    public function setSubmittedAt(?\DateTimeImmutable $submittedAt): static { $this->submittedAt = $submittedAt; return $this; }

    public function getEncodingLockedAt(): ?\DateTimeImmutable { return $this->encodingLockedAt; }
    public function setEncodingLockedAt(?\DateTimeImmutable $encodingLockedAt): static { $this->encodingLockedAt = $encodingLockedAt; return $this; }

    public function getEncodingStartedAt(): ?\DateTimeImmutable { return $this->encodingStartedAt; }
    public function setEncodingStartedAt(?\DateTimeImmutable $encodingStartedAt): static { $this->encodingStartedAt = $encodingStartedAt; return $this; }

    public function getInvoiceGeneratedAt(): ?\DateTimeImmutable { return $this->invoiceGeneratedAt; }
    public function setInvoiceGeneratedAt(?\DateTimeImmutable $invoiceGeneratedAt): static { $this->invoiceGeneratedAt = $invoiceGeneratedAt; return $this; }

    public function getEncodingReminderSentAt(): ?\DateTimeImmutable { return $this->encodingReminderSentAt; }
    public function setEncodingReminderSentAt(?\DateTimeImmutable $encodingReminderSentAt): static { $this->encodingReminderSentAt = $encodingReminderSentAt; return $this; }

    public function getDeclaredAt(): ?\DateTimeImmutable { return $this->declaredAt; }
    public function setDeclaredAt(?\DateTimeImmutable $declaredAt): static { $this->declaredAt = $declaredAt; return $this; }

    public function getDeclaredComment(): ?string { return $this->declaredComment; }
    public function setDeclaredComment(?string $declaredComment): static { $this->declaredComment = $declaredComment; return $this; }

    public function getRoomLabel(): ?string { return $this->roomLabel; }
    public function setRoomLabel(?string $roomLabel): static { $this->roomLabel = $roomLabel; return $this; }

    public function getRelayOf(): ?Mission { return $this->relayOf; }
    public function setRelayOf(?Mission $relayOf): static { $this->relayOf = $relayOf; return $this; }

    public function getReplacedBy(): ?Mission { return $this->replacedBy; }
    public function setReplacedBy(?Mission $replacedBy): static { $this->replacedBy = $replacedBy; return $this; }

    public function getSchedulePost(): ?SurgeonSchedulePost { return $this->schedulePost; }
    public function getScheduleOccurrenceDate(): ?\DateTimeImmutable { return $this->scheduleOccurrenceDate; }

    /** D-156 — "Y-m-d" of the linked post occurrence, null when the mission has no link. */
    public function scheduleOccurrenceKey(): ?string
    {
        return $this->schedulePost !== null && $this->scheduleOccurrenceDate !== null
            ? $this->schedulePost->getId() . '_' . $this->scheduleOccurrenceDate->format('Y-m-d')
            : null;
    }

    public function linkToScheduleOccurrence(SurgeonSchedulePost $post, \DateTimeImmutable $occurrenceDate): static
    {
        $this->schedulePost = $post;
        $this->scheduleOccurrenceDate = $occurrenceDate->setTime(0, 0);

        return $this;
    }

    /** @return array<string, mixed>|null */
    public function getPlanningAdjustment(): ?array { return $this->planningAdjustment; }
    /** @param array<string, mixed>|null $planningAdjustment */
    public function setPlanningAdjustment(?array $planningAdjustment): static { $this->planningAdjustment = $planningAdjustment; return $this; }

    /** D-198 — added by hand in the construction editor: never an occurrence of a recurring post. */
    public function isManualPlanningAddition(): bool { return ($this->planningAdjustment['manual'] ?? false) === true; }

    public function getNoMaterialComment(): ?string { return $this->noMaterialComment; }
    public function setNoMaterialComment(?string $noMaterialComment): static { $this->noMaterialComment = $noMaterialComment; return $this; }

    public function isSubmittedWithoutMaterial(): ?bool { return $this->submittedWithoutMaterial; }
    public function setSubmittedWithoutMaterial(?bool $submittedWithoutMaterial): static { $this->submittedWithoutMaterial = $submittedWithoutMaterial; return $this; }

    public function getPlanningVersion(): ?PlanningVersion { return $this->planningVersion; }
    public function setPlanningVersion(?PlanningVersion $planningVersion): static { $this->planningVersion = $planningVersion; return $this; }

    public function isEncodingLocked(): bool
    {
        return $this->encodingLockedAt !== null || $this->invoiceGeneratedAt !== null;
    }

    public function getExecutedWithoutInstrumentistAt(): ?\DateTimeImmutable { return $this->executedWithoutInstrumentistAt; }
    public function getExecutedWithoutInstrumentistBy(): ?User { return $this->executedWithoutInstrumentistBy; }

    /** D-155 — pose (ou efface, $at = null) le fait « activité exécutée sans instrumentiste ». */
    public function setExecutedWithoutInstrumentist(?\DateTimeImmutable $at, ?User $by): static
    {
        $this->executedWithoutInstrumentistAt = $at;
        $this->executedWithoutInstrumentistBy = $at !== null ? $by : null;
        return $this;
    }

    public function isExecutedWithoutInstrumentist(): bool
    {
        return $this->executedWithoutInstrumentistAt !== null;
    }

    public function getEncodingValidatedWithoutHoursAt(): ?\DateTimeImmutable { return $this->encodingValidatedWithoutHoursAt; }
    public function setEncodingValidatedWithoutHoursAt(?\DateTimeImmutable $at): static { $this->encodingValidatedWithoutHoursAt = $at; return $this; }

    /**
     * D-155 — y a-t-il une activité à encoder et à valoriser : une instrumentiste affectée, ou
     * une activité déclarée exécutée sans instrumentiste (calcul firme uniquement).
     */
    public function hasEncodableActivity(): bool
    {
        return $this->instrumentist !== null || $this->isExecutedWithoutInstrumentist();
    }

    /** @return Collection<int, MissionIntervention> */
    public function getInterventions(): Collection { return $this->interventions; }

    /** @return Collection<int, MaterialLine> */
    public function getMaterialLines(): Collection { return $this->materialLines; }

    /** @return Collection<int, MaterialItemRequest> */
    public function getMaterialItemRequests(): Collection { return $this->materialItemRequests; }

    /** @return Collection<int, InterventionTypeRequest> */
    public function getInterventionTypeRequests(): Collection { return $this->interventionTypeRequests; }

    /** @return Collection<int, MissionInterventionDraft> */
    public function getMissionInterventionDrafts(): Collection { return $this->missionInterventionDrafts; }

    /** @return Collection<int, MissionEncodingComment> */
    public function getEncodingComments(): Collection { return $this->encodingComments; }

    /** @return Collection<int, ImplantSubMission> */
    public function getImplantSubMissions(): Collection { return $this->implantSubMissions; }

    /** @return Collection<int, MissionClaim> */
    public function getClaims(): Collection { return $this->claims; }

    /** @return Collection<int, MissionPublication> */
    public function getPublications(): Collection { return $this->publications; }

    /** D-125 — keeps the in-memory inverse side in sync when a publication is created in the same request. */
    public function addPublication(MissionPublication $publication): static
    {
        if (!$this->publications->contains($publication)) {
            $this->publications->add($publication);
        }

        return $this;
    }

    public function getExecution(): ?MissionExecution { return $this->execution; }

    /** @return Collection<int, FinancialCalculation> */
    public function getFinancialCalculations(): Collection { return $this->financialCalculations; }
    public function setExecution(?MissionExecution $execution): static { $this->execution = $execution; return $this; }

    /** @return Collection<int, SurgeonRatingByInstrumentist> */
    public function getSurgeonRatings(): Collection { return $this->surgeonRatings; }

    /** @return Collection<int, InstrumentistRating> */
    public function getInstrumentistRatings(): Collection { return $this->instrumentistRatings; }
}