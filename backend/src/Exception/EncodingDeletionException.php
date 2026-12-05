<?php

namespace App\Exception;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * D-192 — suppression d'une intervention ou d'un matériel d'encodage refusée (409), avec un code
 * stable, un message en français et le contexte utile (calculs, documents, demandes concernés).
 * Jamais une suppression partielle : levée avant toute écriture, ou après un rollback complet.
 */
final class EncodingDeletionException extends ConflictHttpException
{
    /** Un calcul financier verrouillé (intégré à un document) contient l'élément. */
    public const FINANCIAL_CALCULATION_LOCKED = 'ENCODING_DELETION_FINANCIAL_LOCKED';
    /** Un calcul approuvé encore actif (non invalidé par une réouverture) contient l'élément. */
    public const FINANCIAL_CALCULATION_ACTIVE = 'ENCODING_DELETION_FINANCIAL_ACTIVE';
    /** Une facture firme ou un relevé instrumentiste reprend l'élément. */
    public const FINANCIAL_DOCUMENT = 'ENCODING_DELETION_FINANCIAL_DOCUMENT';
    /** Le snapshot d'une ligne financière historique est incomplet : la suppression effacerait une information. */
    public const FINANCIAL_SNAPSHOT_INCOMPLETE = 'ENCODING_DELETION_SNAPSHOT_INCOMPLETE';
    /** Demande d'ajout au catalogue, signalement de matériel manquant ou demande résolue rattachés à l'intervention. */
    public const LINKED_REQUESTS = 'ENCODING_DELETION_LINKED_REQUESTS';
    /** Un calcul financier est en cours de modification : réessayer. */
    public const BUSY = 'ENCODING_DELETION_BUSY';
    /** Dépendance non prévue détectée par la base : rien n'a été supprimé. */
    public const REFERENCED = 'ENCODING_DELETION_REFERENCED';

    /** @param array<string,mixed> $extra */
    public function __construct(private readonly string $errorCode, string $message, private readonly array $extra = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string,mixed> */
    public function getExtra(): array
    {
        return $this->extra;
    }
}
