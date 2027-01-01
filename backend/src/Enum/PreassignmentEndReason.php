<?php

namespace App\Enum;

/** D-194 (lot 04) — pourquoi une préaffectation s'est terminée sans mission. Jamais montré tel quel à l'instrumentiste. */
enum PreassignmentEndReason: string
{
    case RESPONSE_DEADLINE = 'RESPONSE_DEADLINE';
    /** Aucune réservation à la date de libération (J-14 par défaut). */
    case RELEASE_DEADLINE = 'RELEASE_DEADLINE';
    case RESERVED_BEFORE_ANSWER = 'RESERVED_BEFORE_ANSWER';
    /** Devenue impossible au moment de la réservation (absence, conflit, affiliation, incompatibilité). */
    case INELIGIBLE_AT_RESERVATION = 'INELIGIBLE_AT_RESERVATION';
    case MANAGER_RELEASED = 'MANAGER_RELEASED';
    case INSTRUMENTIST_WITHDREW = 'INSTRUMENTIST_WITHDREW';
    case ABSENCE = 'ABSENCE';
    case MEMBERSHIP_REMOVED = 'MEMBERSHIP_REMOVED';
    case ACCOUNT_SUSPENDED = 'ACCOUNT_SUSPENDED';
    /** Date retirée, poste désactivé ou horaires modifiés : une acceptation ne vaut que pour ce qui a été accepté. */
    case DATE_CHANGED = 'DATE_CHANGED';
}
