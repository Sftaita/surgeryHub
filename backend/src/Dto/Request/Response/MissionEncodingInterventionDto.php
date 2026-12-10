<?php

namespace App\Dto\Request\Response;

final class MissionEncodingInterventionDto
{
    /**
     * @param MissionEncodingMaterialLineDto[] $materialLines
     * @param MissionEncodingMaterialItemRequestDto[] $materialItemRequests
     * @param MaterialItemSlimDto[] $suggestedMaterials matériels suggérés par la
     *        prestation (firme principale × type) — vide si `primaryFirm` n'est pas
     *        défini ou si aucune prestation ne couvre ce couple (Lot 6)
     *
     * `code`/`label` restent l'instantané figé à la création (voir MissionIntervention) —
     * inchangés même si `interventionType` est ensuite renommé/désactivé. `interventionType`
     * est null uniquement pour les lignes historiques pré-Lot 5 (legacy, non mappées).
     */
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly string $label,
        public readonly int $orderIndex,
        public readonly ?InterventionTypeSlimDto $interventionType,
        public readonly ?FirmSlimDto $primaryFirm,
        public readonly array $materialLines,
        public readonly array $materialItemRequests,
        public readonly array $suggestedMaterials,
        public readonly MissionInterventionCoherenceDto $coherence,
        /**
         * Refonte Catalogue/Prestations (D-092) — donnée factuelle, jamais financière.
         * null = jamais répondu (legacy, ou question non pertinente pour cette prestation).
         */
        public readonly ?bool $representativePresent = null,
        /**
         * Tarification firme conditionnée à un choix obligatoire — jamais un montant
         * (voir docblock de ChoiceOption). null = prestation standard ou groupe pas
         * encore répondu.
         */
        public readonly ?int $selectedChoiceOptionId = null,
        public readonly ?string $selectedChoiceOptionLabel = null,
        /** D-178 — « Aucune firme » enregistré (légitimement sans firme). */
        public readonly bool $withoutFirm = false,
        /**
         * D-193 — réponse historiquement enregistrée sur la présence du délégué : PRESENT, ABSENT
         * ou NOT_RECORDED (jamais une absence). Exposée telle quelle, même si la politique
         * actuelle de la prestation ne pose pas la question. null pour kind=DRAFT.
         * Voir RepresentativePresenceRecord.
         */
        public readonly ?string $representativePresenceRecorded = null,
        /**
         * D-193 — pertinence de la présence du délégué selon le paramétrage commercial ACTUEL de
         * la prestation (FirmServiceOffering.representativePresenceRelevant, via
         * RepresentativePolicyResolver) ; false sans firme, sans type ou sans prestation
         * configurée. null pour kind=DRAFT.
         */
        public readonly ?bool $representativePresenceRelevant = null,
    ) {}
}
