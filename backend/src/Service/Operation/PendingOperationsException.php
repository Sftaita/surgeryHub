<?php

namespace App\Service\Operation;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** BL-142 (phase B) — jamais de soumission tant qu'une saisie de l'appareil n'est pas enregistrée. */
final class PendingOperationsException extends ConflictHttpException
{
    public const CODE = 'ENCODING_PENDING_OPERATIONS';

    /** @param list<string> $missing */
    public function __construct(public readonly array $missing)
    {
        parent::__construct('Des saisies de cet appareil ne sont pas encore enregistrées : attendez leur envoi avant de soumettre l\'encodage.');
    }
}
