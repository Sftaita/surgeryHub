<?php

namespace App\Service\Operation;

use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** BL-142 (phase B) — un identifiant d'opération ne désigne qu'une seule demande. */
final class OperationIdReusedException extends ConflictHttpException
{
    public const CODE = 'OPERATION_ID_REUSED';

    public function __construct()
    {
        parent::__construct('Cet identifiant a déjà servi à une autre saisie : rien n\'a été enregistré.');
    }
}
