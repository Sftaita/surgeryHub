<?php

namespace App\Enum;

/**
 * D-194 (Batch 03, D-2) — demande d'annulation d'une réservation ferme de poste libre.
 * PENDING → ACCEPTED (mission annulée, salle remise à disposition ou retirée) | REFUSED
 * (réservation maintenue). Une seule demande PENDING par salle (contrainte UNIQUE).
 */
enum RoomCancellationRequestStatus: string
{
    case PENDING = 'PENDING';
    case ACCEPTED = 'ACCEPTED';
    case REFUSED = 'REFUSED';
}
