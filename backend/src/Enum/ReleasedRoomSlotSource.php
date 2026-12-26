<?php

namespace App\Enum;

/**
 * D-194 — origine d'une ligne `released_operating_room_slot` (« Salles disponibles »), un seul
 * module pour les deux :
 *
 * - ABSENCE_RELEASE — salle libérée ponctuellement par l'absence du chirurgien prévu (Lot D,
 *   D-124, D-158–D-161, D-177). Comportement strictement inchangé.
 * - FREE_POST — occurrence d'un poste libre récurrent (`FreeSchedulePost`), matérialisée sur un
 *   horizon glissant. Jamais une mission : la mission n'existe qu'après réservation.
 *
 * Colonne VARCHAR(24) NOT NULL DEFAULT 'ABSENCE_RELEASE' : toutes les lignes antérieures à
 * D-194 sont des salles libérées par absence.
 */
enum ReleasedRoomSlotSource: string
{
    case ABSENCE_RELEASE = 'ABSENCE_RELEASE';
    case FREE_POST = 'FREE_POST';
}
