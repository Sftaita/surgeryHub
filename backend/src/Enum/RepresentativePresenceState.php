<?php

namespace App\Enum;

/**
 * D-193 — état affichable de la présence du délégué de firme sur une intervention encodée,
 * calculé par le backend à partir de la donnée enregistrée (`representativePresent`) et de la
 * politique de la prestation (FirmServiceOffering::representativePresenceRelevant, lue via
 * RepresentativePolicyResolver). Purement informatif : aucune conséquence tarifaire n'est
 * décidée ici (seul FinancialCalculationService applique la politique).
 *
 * - PRESENT / ABSENT : présence pertinente et réponse enregistrée.
 * - UNKNOWN : présence pertinente mais réponse absente (NULL) — jamais assimilée à une absence.
 * - NOT_APPLICABLE : présence non pertinente pour la prestation (aucune prestation configurée,
 *   prestation sans question délégué, intervention sans firme ou sans type). Une valeur
 *   éventuellement enregistrée reste exposée telle quelle dans `representativePresent`.
 */
enum RepresentativePresenceState: string
{
    case PRESENT = 'PRESENT';
    case ABSENT = 'ABSENT';
    case UNKNOWN = 'UNKNOWN';
    case NOT_APPLICABLE = 'NOT_APPLICABLE';

    public static function resolve(bool $presenceRelevant, ?bool $representativePresent): self
    {
        if (!$presenceRelevant) {
            return self::NOT_APPLICABLE;
        }

        return match ($representativePresent) {
            true => self::PRESENT,
            false => self::ABSENT,
            null => self::UNKNOWN,
        };
    }
}
