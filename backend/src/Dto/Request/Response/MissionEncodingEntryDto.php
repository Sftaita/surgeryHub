<?php

namespace App\Dto\Request\Response;

/**
 * EPIC Revue instrumentiste, Lot 3, commit 7 — modèle de lecture unifié de l'écran
 * d'encodage : une seule liste ordonnée par orderIndex mêlant MissionIntervention
 * (kind=INTERVENTION) et MissionInterventionDraft (kind=DRAFT) encore utiles à
 * l'instrumentiste, pour que le frontend n'ait pas à fusionner deux listes indépendantes
 * lui-même. Voir MissionEncodingService::buildEncodingDto()/mapInterventionToEntry()/
 * mapDraftToEntry() pour les règles de construction (drafts CONVERTED/MATERIAL_REASSIGNED
 * jamais dupliqués, KEPT_AS_HISTORY masqué si vide).
 *
 * `interventionType`/`requestId`/`requestedFirmNameSnapshot` sont spécifiques à un seul
 * `kind` (toujours null pour l'autre) plutôt que deux classes distinctes : une union
 * discriminée par champ `kind` reste plus simple à consommer côté frontend qu'un
 * polymorphisme de classes DTO, pour une liste qui ne porte que quelques champs
 * optionnels en plus des champs communs.
 */
final class MissionEncodingEntryDto
{
    /**
     * @param MissionEncodingMaterialLineDto[] $materialLines matériel catalogue attaché à
     *        cette cible (via MaterialLine::attachmentTarget()), jamais dupliqué ailleurs
     * @param MissionEncodingMaterialItemRequestDto[] $materialItemRequests demandes de
     *        matériel PENDING attachées à cette cible (via MaterialItemRequest::attachmentTarget())
     *
     * `status` : pour kind=INTERVENTION, toujours "CATALOGUED" (MaterialLineBillingState,
     * une MissionIntervention réelle est toujours cataloguée) ; pour kind=DRAFT, le statut
     * brut du draft ("OPEN" ou "KEPT_AS_HISTORY" — CONVERTED/MATERIAL_REASSIGNED ne
     * produisent jamais d'entrée, voir mapDraftToEntry()), volontairement le statut brut
     * plutôt que sa MaterialLineBillingState pour que le frontend distingue explicitement
     * "OPEN" (modifiable) de "KEPT_AS_HISTORY" (à afficher comme "Conservé comme
     * historique" ou équivalent).
     * `readOnly` : dérivé de `!target->acceptsNewMaterial()` (toujours false pour une
     * intervention réelle, true pour un draft KEPT_AS_HISTORY).
     */
    public function __construct(
        public readonly string $kind,
        public readonly int $id,
        public readonly ?int $requestId,
        public readonly int $orderIndex,
        public readonly string $label,
        public readonly ?InterventionTypeSlimDto $interventionType,
        public readonly ?FirmSlimDto $firm,
        public readonly ?string $requestedFirmNameSnapshot,
        public readonly string $status,
        public readonly bool $readOnly,
        public readonly array $materialLines,
        public readonly array $materialItemRequests,
        /**
         * Refonte Catalogue/Prestations (D-092) — toujours null pour kind=DRAFT (donnée
         * spécifique à une MissionIntervention réelle). Jamais financière.
         */
        public readonly ?bool $representativePresent = null,
        /** Tarification firme conditionnée à un choix obligatoire — toujours null pour kind=DRAFT. */
        public readonly ?int $selectedChoiceOptionId = null,
        public readonly ?string $selectedChoiceOptionLabel = null,
        /**
         * D-146 bis — kind=DRAFT : firme proposée en texte libre (« Ma firme n'est pas dans
         * la liste ») quand `firm` est null. Toujours null pour kind=INTERVENTION.
         */
        public readonly ?string $proposedFirmName = null,
        /** D-154 — version optimiste (If-Match) d'une intervention réelle ; null pour kind=DRAFT. */
        public readonly ?int $version = null,
        /** D-178 — « Aucune firme » : intervention enregistrée sans firme, ou demande faite sans firme. */
        public readonly bool $withoutFirm = false,
        /**
         * Complément D-156 — mission qui porte l'élément. Dans la liste unifiée d'une
         * prestation multi-salles, les éléments de plusieurs missions se côtoient : le client
         * adresse chaque modification à la mission de l'élément, jamais à une autre.
         */
        public readonly ?int $missionId = null,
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
