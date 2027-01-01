<?php

namespace App\Exception;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * D-194 — refus métier (409) d'une action sur un poste libre ou l'une de ses occurrences, levé par
 * `FreeSchedulePostService` après relecture sous verrou. Codes stables, mappés tels quels en
 * `error.code` par ApiExceptionSubscriber :
 *
 * - FREE_POST_INVALID_TRANSITION   — transition impossible dans l'état relu (déjà inactif, date non
 *                                    retirée, date que le poste ne prévoit plus…).
 * - FREE_POST_OCCURRENCE_RESERVED  — la date est réservée par un chirurgien : jamais retirée ni
 *                                    modifiée silencieusement (D-15 ; annulation sous contrôle du
 *                                    manager, D-2).
 * - FREE_POST_OCCURRENCE_PAST      — la date est passée.
 * - FREE_POST_MISSION_STARTED      — Batch 03 (D-2) : la mission de la réservation a commencé (ou
 *                                    n'est plus active) ; la réservation ne s'annule plus.
 * - FREE_POST_CANCELLATION_PENDING — une demande d'annulation attend déjà une décision.
 * - FREE_POST_CANCELLATION_DECIDED — la demande a déjà été traitée (décision concurrente).
 * - FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED — recette D-194 (A-04) : réservation d'une date de poste
 *   libre sans l'accusé de l'engagement ferme (D-2) que seul l'écran actuel envoie — un frontend
 *   ancien (en cache) ne réserve jamais sans avoir montré l'avertissement.
 * - FREE_POST_CONVERSION_DRAFT    — lot 02b : un planning en construction couvre les dates à convertir.
 * - FREE_POST_CONVERSION_CHANGED  — lot 02b : la situation relue n'est plus celle de l'aperçu confirmé.
 * - FREE_POST_ROOM_OCCUPIED       — lot 02b : la salle est encore occupée par une mission du poste converti.
 */
class FreePostConflictException extends ConflictHttpException
{
    public const INVALID_TRANSITION = 'FREE_POST_INVALID_TRANSITION';
    public const OCCURRENCE_RESERVED = 'FREE_POST_OCCURRENCE_RESERVED';
    public const OCCURRENCE_PAST = 'FREE_POST_OCCURRENCE_PAST';
    public const MISSION_STARTED = 'FREE_POST_MISSION_STARTED';
    public const CANCELLATION_PENDING = 'FREE_POST_CANCELLATION_PENDING';
    public const CANCELLATION_DECIDED = 'FREE_POST_CANCELLATION_DECIDED';
    public const CONVERSION_DRAFT = 'FREE_POST_CONVERSION_DRAFT';
    public const CONVERSION_CHANGED = 'FREE_POST_CONVERSION_CHANGED';
    public const ROOM_OCCUPIED = 'FREE_POST_ROOM_OCCUPIED';
    public const COMMITMENT_NOT_ACKNOWLEDGED = 'FREE_POST_COMMITMENT_NOT_ACKNOWLEDGED';

    /** @param array<string, mixed> $extra */
    public function __construct(
        private readonly string $errorCode,
        string $message,
        private readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string, mixed> */
    public function getExtra(): array
    {
        return $this->extra;
    }
}
