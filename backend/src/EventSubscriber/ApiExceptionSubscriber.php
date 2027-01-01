<?php

namespace App\EventSubscriber;

use App\Exception\InstrumentistIneligibleException;
use App\Exception\InterventionTypeInactiveException;
use App\Exception\InterventionTypeNotFoundException;
use App\Enum\EligibilityReason;
use App\Exception\MissionClaimIneligibleException;
use App\Exception\MissionNotDraftException;
use App\Exception\PlanningDraftScopeAlreadyConfirmedException;
use App\Exception\PlanningDraftScopeConfirmationRequiredException;
use App\Exception\PlanningVersionNotActiveException;
use App\Exception\PlanningVersionNotDraftException;
use App\Exception\PrimaryFirmInactiveException;
use App\Exception\PrimaryFirmNotFoundException;
use App\Exception\PricingRuleImmutableException;
use App\Exception\PricingRulePeriodOverlapException;
use App\Exception\PricingRuleConflictException;
use App\Exception\InstrumentistRateConflictException;
use App\Exception\InstrumentistRateImmutableException;
use App\Exception\InstrumentistRateLockedPeriodException;
use App\Exception\InstrumentistRatePeriodOverlapException;
use App\Exception\FinancialCalculationIneligibleException;
use App\Exception\FinancialCalculationAnomaliesException;
use App\Exception\DocumentLineSelectionException;
use App\Exception\DocumentAlreadyIssuedException;
use App\Exception\InvoiceStatusTransitionException;
use App\Exception\DocumentCannotReleaseLinesException;
use App\Exception\DocumentNotIssuedException;
use App\Exception\PaymentExceedsRemainingException;
use App\Exception\PaymentCurrencyMismatchException;
use App\Exception\CorrectionValidationException;
use App\Exception\ConflictingMaterialAttachmentInputException;
use App\Exception\CorrectionNotEligibleException;
use App\Exception\DraftAlreadyExistsException;
use App\Exception\DraftAlreadyResolvedException;
use App\Exception\InterventionTypeRequestWithoutDraftException;
use App\Exception\MaterialAttachmentTargetClosedException;
use App\Exception\MaterialAttachmentTargetNotFoundException;
use App\Exception\MaterialItemRequestAlreadyProcessedException;
use App\Exception\MissingIgnoreStrategyException;
use App\Exception\RefundExceedsOverpaidException;
use App\Exception\AssignmentRefusalException;
use App\Exception\IncompatibilityException;
use App\Exception\EncodingConcurrencyException;
use App\Service\Operation\OperationIdReusedException;
use App\Service\Operation\PendingOperationsException;
use Doctrine\ORM\OptimisticLockException;
use App\Exception\FreePostConflictException;
use App\Exception\ReleasedRoomSlotConflictException;
use App\Exception\StatisticsExportException;
use App\Exception\SurgeonMissionRequestAlreadyReviewedException;
use App\Exception\SurgeonMissionRequestConflictException;
use App\Exception\EncodingAnomalyReportAlreadyResolvedException;
use App\Exception\EncodingIncompleteException;
use App\Exception\CatalogueRequestException;
use App\Exception\IncompatibleChoiceMaterialException;
use App\Exception\ChoiceOptionChangeRequiresConfirmationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use App\Exception\MissionCreatedNotDispatchedException;
use App\Exception\PrestationConflictException;
use App\Exception\EncodingDeletionException;
use App\Exception\MissionReassignmentException;
use App\Exception\MissionCancellationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\KernelInterface;

final class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly KernelInterface $kernel,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::EXCEPTION => 'onKernelException',
        ];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();

        $status = 500;
        $code = 'INTERNAL_ERROR';
        $message = 'Internal server error';
        $violations = [];
        $extra = [];
        $headers = [];

        if ($e instanceof \Doctrine\DBAL\Exception\DeadlockException || $e instanceof \Doctrine\DBAL\Exception\LockWaitTimeoutException) {
            // D-196 — a concurrent operation interrupted this one: MySQL rolled the whole
            // transaction back, nothing was written; the operation can simply be retried.
            $status = 409;
            $code = 'CONCURRENT_MODIFICATION';
            $message = "Une autre opération modifiait les mêmes données au même moment : rien n'a été enregistré. Réessayez.";
        } elseif ($e instanceof UniqueConstraintViolationException) {
            $status = 409;
            $code = 'CONFLICT';
            $message = $e->getMessage() ?: 'Conflict';
        } elseif ($e instanceof MissionNotDraftException) {
            $status = 409;
            $code = 'MISSION_NOT_DRAFT';
            $message = $e->getMessage() ?: 'Mission is not DRAFT';
        } elseif ($e instanceof \App\Exception\PlanningAdjustmentsInvalidException) {
            // D-198 — nothing was saved; each line says what to correct.
            $status = 409;
            $code = 'PLANNING_ADJUSTMENTS_INVALID';
            $message = $e->getMessage();
            $extra['lines'] = $e->getInvalidLines();
            $extra['unresolvedAdjustments'] = $e->getUnresolved();
        } elseif ($e instanceof PlanningVersionNotDraftException) {
            $status = 409;
            $code = 'PLANNING_VERSION_NOT_DRAFT';
            $message = $e->getMessage() ?: 'This planning version is not a draft.';
        } elseif ($e instanceof PlanningVersionNotActiveException) {
            $status = 409;
            $code = 'PLANNING_VERSION_NOT_ACTIVE';
            $message = $e->getMessage() ?: 'This planning version is not the currently active one.';
        } elseif ($e instanceof PlanningDraftScopeConfirmationRequiredException) {
            $status = 409;
            $code = 'PLANNING_DRAFT_SCOPE_CONFIRMATION_REQUIRED';
            $message = $e->getMessage();
            $extra['versionId'] = $e->getVersionId();
        } elseif ($e instanceof PlanningDraftScopeAlreadyConfirmedException) {
            $status = 409;
            $code = 'PLANNING_DRAFT_SCOPE_ALREADY_CONFIRMED';
            $message = $e->getMessage();
            $extra['versionId'] = $e->getVersionId();
        } elseif ($e instanceof InstrumentistIneligibleException) {
            $status = 409;
            $code = 'INSTRUMENTIST_INCOMPATIBLE';
            $message = $e->getMessage();
            $violations = array_map(
                static fn ($r) => ['field' => 'instrumentistId', 'message' => $r->value],
                $e->getReasons(),
            );
            // D-196 Révision 3 — the engagement in conflict and the planning line refused.
            if ($e->getConflict() !== null) {
                $extra['conflict'] = $e->getConflict();
            }
            if ($e->getPlanningLine() !== null) {
                $extra['line'] = $e->getPlanningLine();
            }
        } elseif ($e instanceof MissionClaimIneligibleException) {
            $status = 409;
            $code = 'MISSION_CLAIM_INELIGIBLE';
            $primary = $e->getPrimaryReason();
            $message = $primary?->label() ?? $e->getMessage();
            // D-151 / D-152 — the claimer never learns that a surgeon refused or blocked her:
            // both reasons leave the API under a neutral code (labels already neutral).
            $publicCode = static fn (EligibilityReason $r): string => in_array($r, [EligibilityReason::REFUSED_FOR_MISSION, EligibilityReason::SURGEON_INCOMPATIBILITY], true)
                ? 'MISSION_UNAVAILABLE'
                : $r->value;
            $violations = array_map(
                static fn ($r) => ['field' => null, 'message' => $publicCode($r)],
                $e->getReasons(),
            );
            $extra['reason'] = $primary !== null ? $publicCode($primary) : null;
            $extra['date'] = $e->getDate()?->format('Y-m-d');
            $absence = $e->getBlockingAbsence();
            if ($absence !== null) {
                $extra['absenceId'] = $absence->getId();
                $extra['absenceDateStart'] = $absence->getDateStart()->format('Y-m-d');
                $extra['absenceDateEnd'] = $absence->getDateEnd()->format('Y-m-d');
            }
        } elseif ($e instanceof PricingRuleConflictException) {
            // D-138 — données tarifaires contradictoires écrites hors application : 409
            // explicite (règles en cause listées), jamais un 500.
            $status = 409;
            $code = 'PRICING_RULE_CONFLICT';
            $message = $e->getMessage();
            $violations = array_map(static fn (array $r) => ['field' => 'pricingRule', 'message' => sprintf('Règle #%d', $r['id'])] + $r, $e->rulesSnapshot());
        } elseif ($e instanceof InstrumentistRateConflictException) {
            $status = 409;
            $code = 'INSTRUMENTIST_RATE_CONFLICT';
            $message = $e->getMessage();
            $violations = array_map(static fn (array $r) => ['field' => 'instrumentistRate', 'message' => sprintf('Tarif #%d', $r['id'])] + $r, $e->ratesSnapshot());
        } elseif ($e instanceof PricingRulePeriodOverlapException) {
            $status = 409;
            $code = 'PRICING_RULE_PERIOD_OVERLAP';
            $message = $e->getMessage() ?: 'Une règle tarifaire existe déjà pour cette période.';
        } elseif ($e instanceof PricingRuleImmutableException) {
            $status = 409;
            $code = 'PRICING_RULE_IMMUTABLE';
            $message = $e->getMessage() ?: 'Cette règle tarifaire est déjà applicable ou passée — elle ne peut plus être modifiée.';
        } elseif ($e instanceof InstrumentistRatePeriodOverlapException) {
            $status = 409;
            $code = 'INSTRUMENTIST_RATE_PERIOD_OVERLAP';
            $message = $e->getMessage() ?: 'Un tarif existe déjà pour cette période.';
        } elseif ($e instanceof InstrumentistRateLockedPeriodException) {
            $status = 409;
            $code = 'INSTRUMENTIST_RATE_LOCKED_PERIOD';
            $message = $e->getMessage() ?: 'La période modifiée contient des calculs financiers verrouillés.';
        } elseif ($e instanceof InstrumentistRateImmutableException) {
            $status = 409;
            $code = 'INSTRUMENTIST_RATE_IMMUTABLE';
            $message = $e->getMessage() ?: 'Ce tarif est déjà applicable ou passé — il ne peut plus être modifié.';
        } elseif ($e instanceof FinancialCalculationIneligibleException) {
            $status = 409;
            $code = 'FINANCIAL_CALCULATION_INELIGIBLE';
            $message = $e->getMessage() ?: 'Cette mission ne peut pas être valorisée dans son état actuel.';
        } elseif ($e instanceof FinancialCalculationAnomaliesException) {
            $status = 422;
            $code = 'FINANCIAL_CALCULATION_ANOMALIES';
            $message = $e->getMessage();
            $violations = array_map(static fn ($a) => $a->toArray(), $e->getAnomalies());
        } elseif ($e instanceof DocumentLineSelectionException) {
            $status = 422;
            $code = 'DOCUMENT_LINE_SELECTION_FAILED';
            $message = $e->getMessage();
            $violations = array_map(static fn ($a) => $a->toArray(), $e->getAnomalies());
        } elseif ($e instanceof InvoiceStatusTransitionException) {
            $status = 409;
            $code = 'INVOICE_STATUS_TRANSITION_INVALID';
            $message = $e->getMessage();
        } elseif ($e instanceof DocumentAlreadyIssuedException) {
            $status = 409;
            $code = 'DOCUMENT_ALREADY_ISSUED';
            $message = $e->getMessage() ?: 'Ce document a déjà été émis.';
        } elseif ($e instanceof DocumentCannotReleaseLinesException) {
            $status = 409;
            $code = 'DOCUMENT_CANNOT_RELEASE_LINES';
            $message = $e->getMessage() ?: 'Les lignes de ce document ne peuvent pas être libérées.';
        } elseif ($e instanceof DocumentNotIssuedException) {
            $status = 409;
            $code = 'DOCUMENT_NOT_ISSUED';
            $message = $e->getMessage() ?: 'Ce document doit être émis avant de pouvoir recevoir un paiement.';
        } elseif ($e instanceof PaymentExceedsRemainingException) {
            $status = 422;
            $code = 'PAYMENT_EXCEEDS_REMAINING';
            $message = $e->getMessage() ?: 'Le montant du paiement dépasse le solde restant dû.';
        } elseif ($e instanceof PaymentCurrencyMismatchException) {
            $status = 422;
            $code = 'PAYMENT_CURRENCY_MISMATCH';
            $message = $e->getMessage() ?: 'La devise du paiement ne correspond pas à celle du document.';
        } elseif ($e instanceof CorrectionValidationException) {
            $status = 422;
            $code = 'CORRECTION_VALIDATION_FAILED';
            $message = $e->getMessage();
            $violations = array_map(static fn ($a) => $a->toArray(), $e->getAnomalies());
        } elseif ($e instanceof CorrectionNotEligibleException) {
            $status = 409;
            $code = 'CORRECTION_NOT_ELIGIBLE';
            $message = $e->getMessage() ?: 'Ce document ne peut pas recevoir de correction dans son état actuel.';
        } elseif ($e instanceof RefundExceedsOverpaidException) {
            $status = 422;
            $code = 'REFUND_EXCEEDS_OVERPAID';
            $message = $e->getMessage() ?: 'Le montant du remboursement dépasse le trop-perçu du document.';
        } elseif ($e instanceof InterventionTypeNotFoundException) {
            $status = 404;
            $code = 'INTERVENTION_TYPE_NOT_FOUND';
            $message = $e->getMessage() ?: 'Type d\'intervention introuvable.';
        } elseif ($e instanceof InterventionTypeInactiveException) {
            $status = 422;
            $code = 'INTERVENTION_TYPE_INACTIVE';
            $message = $e->getMessage() ?: 'Ce type d\'intervention est désactivé.';
        } elseif ($e instanceof PrimaryFirmNotFoundException) {
            $status = 404;
            $code = 'PRIMARY_FIRM_NOT_FOUND';
            $message = $e->getMessage() ?: 'Firme introuvable.';
        } elseif ($e instanceof PrimaryFirmInactiveException) {
            $status = 422;
            $code = 'PRIMARY_FIRM_INACTIVE';
            $message = $e->getMessage() ?: 'Cette firme est désactivée.';
        } elseif ($e instanceof DraftAlreadyExistsException) {
            $status = 409;
            $code = 'DRAFT_ALREADY_EXISTS';
            $message = $e->getMessage() ?: 'Cette demande a déjà une intervention provisoire associée.';
        } elseif ($e instanceof IncompatibleChoiceMaterialException) {
            $status = 409;
            $code = 'INCOMPATIBLE_CHOICE_MATERIAL';
            $message = $e->getMessage() ?: 'Ce matériel n\'est pas compatible avec le choix actuellement sélectionné pour cette intervention.';
        } elseif ($e instanceof ChoiceOptionChangeRequiresConfirmationException) {
            $status = 409;
            $code = 'CHOICE_OPTION_CHANGE_REQUIRES_CONFIRMATION';
            $message = $e->getMessage();
            $violations = array_map(static fn ($l) => [
                'materialLineId' => $l->getId(),
                'materialItemLabel' => $l->getItem()->getLabel(),
            ], $e->getConflictingLines());
        } elseif ($e instanceof ConflictingMaterialAttachmentInputException) {
            $status = 422;
            $code = 'CONFLICTING_MATERIAL_ATTACHMENT_INPUT';
            $message = $e->getMessage() ?: 'missionInterventionId et interventionDraftId ne peuvent pas être fournis simultanément.';
        } elseif ($e instanceof MaterialAttachmentTargetNotFoundException) {
            $status = 404;
            $code = 'MATERIAL_ATTACHMENT_TARGET_NOT_FOUND';
            $message = $e->getMessage() ?: 'Cible introuvable sur cette mission.';
        } elseif ($e instanceof MaterialAttachmentTargetClosedException) {
            $status = 409;
            $code = 'MATERIAL_ATTACHMENT_TARGET_CLOSED';
            $message = $e->getMessage() ?: 'Cette intervention provisoire est close et n\'accepte plus de nouveau matériel.';
        } elseif ($e instanceof InterventionTypeRequestWithoutDraftException) {
            $status = 409;
            $code = 'INTERVENTION_TYPE_REQUEST_WITHOUT_DRAFT';
            $message = $e->getMessage() ?: 'Cette demande n\'a pas d\'intervention provisoire associée.';
        } elseif ($e instanceof DraftAlreadyResolvedException) {
            $status = 409;
            $code = 'DRAFT_ALREADY_RESOLVED';
            $message = $e->getMessage() ?: 'Cette demande a déjà été traitée.';
        } elseif ($e instanceof MaterialItemRequestAlreadyProcessedException) {
            $status = 409;
            $code = 'MATERIAL_ITEM_REQUEST_ALREADY_PROCESSED';
            $message = $e->getMessage() ?: 'Cette demande a déjà été traitée.';
        } elseif ($e instanceof MissingIgnoreStrategyException) {
            $status = 422;
            $code = 'MISSING_IGNORE_STRATEGY';
            $message = $e->getMessage() ?: 'Une stratégie (KEEP_AS_HISTORY ou REASSIGN) est requise : cette demande a déjà du matériel attaché.';
        } elseif ($e instanceof SurgeonMissionRequestAlreadyReviewedException) {
            $status = 409;
            $code = 'SURGEON_MISSION_REQUEST_ALREADY_REVIEWED';
            $message = $e->getMessage() ?: 'Cette demande a déjà été traitée.';
        } elseif ($e instanceof SurgeonMissionRequestConflictException) {
            $status = 409;
            $code = 'SURGEON_MISSION_REQUEST_CONFLICT';
            $message = $e->getMessage() ?: 'Le chirurgien a déjà une autre mission active sur cette période.';
        } elseif ($e instanceof EncodingAnomalyReportAlreadyResolvedException) {
            $status = 409;
            $code = 'ENCODING_ANOMALY_REPORT_ALREADY_RESOLVED';
            $message = $e->getMessage() ?: 'Ce signalement a déjà été traité.';
        } elseif ($e instanceof EncodingIncompleteException) {
            // D-143 — ce qui manque, avec la section à ouvrir : le frontend n'en rejoue rien.
            $status = 422;
            $code = EncodingIncompleteException::CODE;
            $message = $e->getMessage();
            $extra = ['missing' => $e->getMissing()];
        } elseif ($e instanceof CatalogueRequestException) {
            // D-146 bis — refus explicite d'une demande / résolution catalogue, avec les
            // données utiles au manager (firme existante, doublons, réponses à compléter).
            $status = $e->getStatusCode();
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof EncodingConcurrencyException) {
            // D-154 — If-Match differs from the element's version, or is missing for the surgeon.
            $status = $e->getStatusCode();
            $code = $e->getErrorCode();
            $message = $e->getMessage();
        } elseif ($e instanceof OperationIdReusedException) {
            // BL-142 — the same operation identifier for a different request.
            $status = 409;
            $code = OperationIdReusedException::CODE;
            $message = $e->getMessage();
        } elseif ($e instanceof PendingOperationsException) {
            // BL-142 — submission refused: the server never received some of the device's entries.
            $status = 409;
            $code = PendingOperationsException::CODE;
            $message = $e->getMessage();
            $extra = ['missingOperationIds' => $e->missing];
        } elseif ($e instanceof OptimisticLockException) {
            // D-154 — a concurrent write won the race between the If-Match check and the flush.
            $status = 409;
            $code = EncodingConcurrencyException::CONCURRENT_MODIFICATION;
            $message = EncodingConcurrencyException::modified(EncodingConcurrencyException::SUBJECT_INTERVENTION)->getMessage();
        } elseif ($e instanceof IncompatibilityException) {
            // D-152 — incompatibility creation / lifting refused.
            $status = $e->getStatusCode();
            $code = $e->getErrorCode();
            $message = $e->getMessage();
        } elseif ($e instanceof AssignmentRefusalException) {
            // D-151 — surgeon refusal / manager-intervention request refused under the lock.
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
        } elseif ($e instanceof MissionReassignmentException) {
            // D-181 — changement d'instrumentiste refusé, avec un code stable et son contexte.
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof MissionCancellationException) {
            // D-182 — annulation refusée par un manager, avec un code stable et son contexte.
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof EncodingDeletionException) {
            // D-192 — suppression d'encodage refusée, code stable et éléments concernés.
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof PrestationConflictException) {
            // D-156 — refus explicite, avec le contexte permettant de rafraîchir / corriger.
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof MissionCreatedNotDispatchedException) {
            // D-156 lot 1 — created as DRAFT, dispatch refused: the id avoids a duplicate on retry.
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof StatisticsExportException) {
            // D-186 — export PDF refusé explicitement (trop volumineux / données modifiées) ;
            // D-187 — capacité simultanée atteinte (429 + Retry-After).
            $status = $e->getStatusCode();
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
            $headers = $e->getHeaders();
        } elseif ($e instanceof ReleasedRoomSlotConflictException || $e instanceof FreePostConflictException) {
            $status = 409;
            $code = $e->getErrorCode();
            $message = $e->getMessage();
            $extra = $e->getExtra();
        } elseif ($e instanceof HttpExceptionInterface) {
            $status = $e->getStatusCode();
            $message = $e->getMessage() ?: $message;
            // Framework defaults (voter refusal, unknown id) are shown to the user: say them in French.
            if ($status === 403 && str_starts_with($message, 'Access Denied')) {
                $message = "Vous n'avez pas accès à cette page ou à cette action.";
            } elseif ($status === 404 && str_contains($message, 'object not found by')) {
                $message = 'Élément introuvable.';
            }

            $code = match ($status) {
                400 => 'BAD_REQUEST',
                401 => 'UNAUTHORIZED',
                403 => 'FORBIDDEN',
                404 => 'NOT_FOUND',
                409 => 'CONFLICT',
                422 => 'VALIDATION_FAILED',
                default => 'HTTP_ERROR',
            };
        }

        if ($status === 422
            && !$e instanceof FinancialCalculationAnomaliesException
            && !$e instanceof DocumentLineSelectionException
            && !$e instanceof PaymentExceedsRemainingException
            && !$e instanceof PaymentCurrencyMismatchException
            && !$e instanceof CorrectionValidationException
            && !$e instanceof RefundExceedsOverpaidException
            && !$e instanceof EncodingIncompleteException
            && !$e instanceof CatalogueRequestException
            && !$e instanceof IncompatibilityException
            && !$e instanceof StatisticsExportException
        ) {
            $violations = $this->extractViolationsFromMessage($message);
            if (count($violations) > 0) {
                $message = 'Validation failed';
            }
        }

        if ($status === 409 && $message === 'Cette adresse e-mail est déjà utilisée.') {
            $violations = [
                [
                    'field' => 'email',
                    'message' => 'Cette adresse e-mail est déjà utilisée.',
                ],
            ];
        }

        $request = $event->getRequest();

        $logContext = [
            'exception_class' => $e::class,
            'exception_message' => $e->getMessage(),
            'status' => $status,
            'code' => $code,
            'path' => $this->sanitizePath($request->getPathInfo()),
            'method' => $request->getMethod(),
        ];

        if ($status >= 500) {
            $this->logger->error('API exception', $logContext + ['exception' => $e]);
        } else {
            $this->logger->warning('API exception', $logContext + ['exception' => $e]);
        }

        $payload = [
            'error' => array_merge([
                'status' => $status,
                'code' => $code,
                'message' => $message,
                'violations' => $violations,
            ], $extra),
        ];

        if ($this->kernel->getEnvironment() === 'dev') {
            $payload['error']['debug'] = [
                'exceptionClass' => $e::class,
                'exceptionMessage' => $e->getMessage(),
            ];
        }

        $event->setResponse(new JsonResponse($payload, $status, $headers));
    }

    /**
     * @return list<array{field: ?string, message: string}>
     */
    private function extractViolationsFromMessage(string $message): array
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($message)) ?: [];
        $violations = [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^([^:]+):\s*(.+)$/', $line, $matches) === 1) {
                $violations[] = [
                    'field' => trim($matches[1]),
                    'message' => trim($matches[2]),
                ];
                continue;
            }

            $violations[] = [
                'field' => null,
                'message' => $line,
            ];
        }

        return $violations;
    }

    private function sanitizePath(string $path): string
    {
        return preg_replace('#^/api/invitations/[^/]+$#', '/api/invitations/[REDACTED]', $path) ?? $path;
    }
}