<?php

namespace App\Enum;

/** D-194 (lot 04) — préaffectation d'une instrumentiste sur une date de poste libre. Seule ACCEPTED bloque sa disponibilité. */
enum PreassignmentStatus: string
{
    /** Proposée, sans réponse. */
    case PENDING = 'PENDING';
    /** Acceptée : engagement conditionnel, jusqu'à la réservation ou la date de libération. */
    case ACCEPTED = 'ACCEPTED';
    case REFUSED = 'REFUSED';
    /** Close sans mission, avec un motif. */
    case ENDED = 'ENDED';
    /** La réservation du chirurgien en a fait une mission. */
    case CONVERTED = 'CONVERTED';

    public function isLive(): bool
    {
        return $this === self::PENDING || $this === self::ACCEPTED;
    }
}
