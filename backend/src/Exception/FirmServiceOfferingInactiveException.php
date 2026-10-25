<?php

namespace App\Exception;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * D-170 — la prestation (firme × type) existe chez cette firme mais active=false : un
 * nouvel encodage ne peut pas l'utiliser (les interventions déjà encodées restent
 * inchangées). Indépendant de InterventionTypeInactiveException (statut global du type).
 * Mappée à error.code = 'FIRM_SERVICE_OFFERING_INACTIVE' par ApiExceptionSubscriber.
 */
class FirmServiceOfferingInactiveException extends UnprocessableEntityHttpException
{
}
