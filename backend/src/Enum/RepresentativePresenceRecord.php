<?php

namespace App\Enum;

/**
 * D-193 (révision du 2026-12-10) — réponse historiquement enregistrée sur la présence du délégué
 * de firme d'une intervention encodée, exposée telle quelle, indépendamment de la politique
 * commerciale actuelle (servie à part : `representativePresenceRelevant`).
 *
 * - PRESENT / ABSENT : réponse enregistrée (`MissionIntervention::representativePresent`).
 * - NOT_RECORDED : aucune réponse (NULL) — jamais assimilée à une absence.
 *
 * Purement informatif : aucune conséquence tarifaire n'est décidée ici (seul
 * FinancialCalculationService applique la politique).
 */
enum RepresentativePresenceRecord: string
{
    case PRESENT = 'PRESENT';
    case ABSENT = 'ABSENT';
    case NOT_RECORDED = 'NOT_RECORDED';

    public static function fromRecorded(?bool $representativePresent): self
    {
        return match ($representativePresent) {
            true => self::PRESENT,
            false => self::ABSENT,
            null => self::NOT_RECORDED,
        };
    }
}
