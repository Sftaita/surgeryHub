<?php

namespace App\Enum;

/**
 * D-194 — pourquoi une occurrence de poste libre est retirée (`ReleasedRoomSlotStatus::WITHDRAWN`).
 * Seule une occurrence AVAILABLE est retirée : une occurrence réservée (CLAIMED) ne l'est jamais
 * silencieusement (D-15, D-2 : annulation sous contrôle du manager).
 *
 * - MANAGER_EXCEPTION : exception ponctuelle décidée par le manager (restaurable).
 * - POST_DEACTIVATED  : le poste a été désactivé (rendue à la réactivation).
 * - POST_CHANGED      : la règle, les dates ou la période du poste ne produisent plus cette date
 *                       (rendue si une modification ultérieure la produit de nouveau).
 * - RESERVATION_CANCELLED : réservation annulée par un manager (D-2) qui n'a pas remis la salle à
 *                       disposition (restaurable par le manager).
 */
enum FreePostOccurrenceWithdrawReason: string
{
    case MANAGER_EXCEPTION = 'MANAGER_EXCEPTION';
    case POST_DEACTIVATED = 'POST_DEACTIVATED';
    case POST_CHANGED = 'POST_CHANGED';
    case RESERVATION_CANCELLED = 'RESERVATION_CANCELLED';
}
