<?php

namespace App\Entity;

use App\Entity\Traits\TimestampableTrait;
use App\Enum\MaterialLineBillingState;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

/**
 * Lot 5 (D-068) : rattachement au référentiel InterventionType.
 *
 * `code`/`label` deviennent un **instantané figé à la création** (copié depuis
 * `interventionType->getCode()`/`getLabel()` par InterventionService, jamais relu
 * depuis le référentiel par la suite) — c'est ce qui garantit que l'affichage
 * historique d'une intervention ne change jamais si le manager renomme ou désactive
 * le type ensuite ailleurs dans la configuration. Pour les lignes créées avant ce lot
 * (ex: mission #529, `code="LCA"`, non mappée — voir migration Version20260717210000),
 * `code`/`label` restent l'unique source de vérité (`interventionType` = null,
 * *legacy read-only*) : elles ne sont ni recalculées ni supprimées.
 *
 * `interventionType` est **obligatoire pour tout nouvel encodage** (imposé par
 * InterventionService::create(), pas par une contrainte NOT NULL en base — voir la
 * migration pour la raison). `primaryFirm` reste toujours facultatif.
 *
 * EPIC Revue instrumentiste, Lot 3 — implémente MaterialAttachmentTarget : la cible
 * "réelle" du contrat (toujours ouverte, jamais de redirection, toujours CATALOGUED),
 * par opposition à MissionInterventionDraft (cible provisoire).
 */
#[ORM\Entity]
#[ORM\Table(indexes: [new ORM\Index(name: 'idx_intervention_mission', columns: ['mission_id'])])]
#[ORM\HasLifecycleCallbacks]
class MissionIntervention implements MaterialAttachmentTarget
{
    use TimestampableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?int $id = null;

    /**
     * D-154 — version optimiste (Doctrine, incrémentée à chaque modification) : renvoyée
     * par le client en If-Match (EncodingVersionGuard) pour qu'une modification concurrente
     * (instrumentiste, chirurgien, manager) ne soit jamais écrasée en silence.
     */
    #[ORM\Version]
    #[ORM\Column(type: 'integer', options: ['default' => 1])]
    private int $version = 1;

    #[ORM\ManyToOne(inversedBy: 'interventions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?Mission $mission = null;

    /** Instantané (snapshot), voir docblock de la classe — jamais relu depuis le référentiel. */
    #[ORM\Column(length: 100)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?string $code = null;

    /** Instantané (snapshot), voir docblock de la classe — jamais relu depuis le référentiel. */
    #[ORM\Column(length: 255)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?string $label = null;

    /** Null uniquement pour les lignes historiques pré-Lot 5 (legacy). */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'intervention_type_id', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?InterventionType $interventionType = null;

    /** Toujours facultative. */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'primary_firm_id', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?Firm $primaryFirm = null;

    #[ORM\Column(type: 'smallint')]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?int $orderIndex = 0;

    /**
     * Refonte Catalogue/Prestations (D-092) — donnée FACTUELLE encodée par
     * l'instrumentiste ("un délégué de la firme principale était-il présent ?"), jamais
     * une donnée financière. null = jamais répondu (legacy, ou question non pertinente
     * pour cette prestation). La conséquence financière éventuelle est décidée
     * exclusivement par FinancialCalculationService via RepresentativePolicyResolver —
     * cette entité ne connaît aucune politique commerciale.
     */
    #[ORM\Column(name: 'representative_present', type: 'boolean', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?bool $representativePresent = null;

    /**
     * Tarification firme conditionnée à un choix obligatoire — réponse de l'instrumentiste
     * à la question posée par RequiredChoiceGroup::question quand la prestation
     * (firm, interventionType) en configure un. `null` = prestation standard (forfait
     * unique, immense majorité des cas) ou groupe pas encore répondu (bloquant si le
     * groupe est opérationnel — voir InterventionService::assertChoiceAnswered()).
     * Jamais un montant : cette entité ignore totalement PricingRule, comme
     * representativePresent ci-dessus (D-092).
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'selected_choice_option_id', nullable: true)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private ?ChoiceOption $selectedChoiceOption = null;

    /**
     * D-178 — auteur de l'encodage de cette intervention (création directe, ou auteur du
     * draft converti par le manager). Sert uniquement aux raccourcis « firmes récemment
     * utilisées » (EncodingSuggestionService) — jamais une règle métier ni une autorisation.
     * `null` pour les lignes antérieures à D-178 (aucun auteur reconstruit).
     */
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?User $createdBy = null;

    /**
     * D-178 — « Aucune firme » choisi explicitement, sur un type alors autorisé sans firme
     * (InterventionType::$allowedWithoutFirm). Seule une intervention marquée ainsi est
     * légitimement sans firme (complétude, calcul financier) ; une firme manquante sans ce
     * marqueur reste une donnée manquante (D-146 bis). Exclusif de $primaryFirm. Jamais
     * reconstruit pour l'historique : les lignes antérieures restent à false.
     */
    #[ORM\Column(options: ['default' => false])]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private bool $withoutFirm = false;

    /**
     * @var Collection<int, MaterialLine>
     */
    #[ORM\OneToMany(mappedBy: 'missionIntervention', targetEntity: MaterialLine::class)]
    #[Groups(['mission:read', 'mission:read_manager'])]
    private Collection $materialLines;

    public function __construct()
    {
        $this->materialLines = new ArrayCollection();
    }

    /**
     * `int` non-nullable (contrat MaterialAttachmentTarget) : lève si appelée avant
     * persist()/flush(). Aucun appelant existant ne dépend d'un retour null (vérifié) —
     * en pratique cette méthode n'est jamais atteinte sur une intervention non persistée.
     */
    public function getId(): int
    {
        return $this->id ?? throw new \LogicException('MissionIntervention::getId() called before the entity was persisted.');
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /** Voir docblock de getId() — même raisonnement, mission_id est NOT NULL en base. */
    public function getMission(): Mission
    {
        return $this->mission ?? throw new \LogicException('MissionIntervention::getMission() called before a Mission was set.');
    }

    public function setMission(?Mission $mission): static
    {
        $this->mission = $mission;
        return $this;
    }

    public function getCode(): ?string
    {
        return $this->code;
    }

    public function setCode(string $code): static
    {
        $this->code = $code;
        return $this;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(string $label): static
    {
        $this->label = $label;
        return $this;
    }

    /** Jamais null après construction : défaut 0, setter non-nullable — voir $orderIndex. */
    public function getOrderIndex(): int
    {
        return $this->orderIndex ?? 0;
    }

    public function setOrderIndex(int $orderIndex): static
    {
        $this->orderIndex = $orderIndex;
        return $this;
    }

    public function getInterventionType(): ?InterventionType
    {
        return $this->interventionType;
    }

    public function setInterventionType(?InterventionType $interventionType): static
    {
        $this->interventionType = $interventionType;
        return $this;
    }

    public function getPrimaryFirm(): ?Firm
    {
        return $this->primaryFirm;
    }

    public function setPrimaryFirm(?Firm $primaryFirm): static
    {
        $this->primaryFirm = $primaryFirm;
        return $this;
    }

    public function getRepresentativePresent(): ?bool
    {
        return $this->representativePresent;
    }

    public function setRepresentativePresent(?bool $representativePresent): static
    {
        $this->representativePresent = $representativePresent;
        return $this;
    }

    public function getSelectedChoiceOption(): ?ChoiceOption
    {
        return $this->selectedChoiceOption;
    }

    public function setSelectedChoiceOption(?ChoiceOption $selectedChoiceOption): static
    {
        $this->selectedChoiceOption = $selectedChoiceOption;
        return $this;
    }

    public function isWithoutFirm(): bool
    {
        return $this->withoutFirm;
    }

    public function setWithoutFirm(bool $withoutFirm): static
    {
        $this->withoutFirm = $withoutFirm;
        return $this;
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }

    public function setCreatedBy(?User $createdBy): static
    {
        $this->createdBy = $createdBy;
        return $this;
    }

    /**
     * @return Collection<int, MaterialLine>
     */
    public function getMaterialLines(): Collection
    {
        return $this->materialLines;
    }

    // ── MaterialAttachmentTarget ────────────────────────────────────────

    public function acceptsNewMaterial(): bool
    {
        return true;
    }

    public function redirectTarget(): ?MaterialAttachmentTarget
    {
        return null;
    }

    public function billingEligibility(): MaterialLineBillingState
    {
        return MaterialLineBillingState::CATALOGUED;
    }

    /**
     * D-192 — contexte d'audit d'une suppression (snapshot de l'élément, matériel supprimé avec
     * lui, lignes financières historiques dont la référence est libérée), posé par
     * EncodingDeletionService juste avant remove() et repris par le journal d'activité. Non
     * persisté : la trace durable est l'événement d'activité.
     *
     * @var array<string,mixed>
     */
    private array $deletionAudit = [];

    /** @return array<string,mixed> */
    public function getDeletionAudit(): array
    {
        return $this->deletionAudit;
    }

    /** @param array<string,mixed> $audit */
    public function setDeletionAudit(array $audit): static
    {
        $this->deletionAudit = $audit;
        return $this;
    }
}
