<?php

namespace App\Controller\Api;

use App\Dto\Request\DeclareMissionRequest;
use App\Dto\Request\MissionCreateRequest;
use App\Dto\Request\MissionFilter;
use App\Dto\Request\MissionPatchRequest;
use App\Dto\Request\MissionPublishRequest;
use App\Dto\Request\MissionSubmitRequest;
use App\Entity\AuditEvent;
use App\Exception\MissionCreatedNotDispatchedException;
use App\Entity\Mission;
use App\Entity\User;
use App\Entity\Hospital;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\MissionAssignmentRefusalScope;
use App\Enum\MissionDispatchMode;
use App\Security\Voter\MissionVoter;
use App\Service\MissionCancellationPolicy;
use App\Service\MissionDispatchService;
use App\Service\MissionEligibilityService;
use App\Service\MissionEncodingService;
use App\Service\MissionMapper;
use App\Service\MissionPostDeployService;
use App\Service\MissionReassignmentService;
use App\Service\MissionService;
use App\Service\RoomTakeoverPriorityService;
use App\Service\Prestation\MissionListAnnotator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Route(path: '/api/missions')]
class MissionController extends AbstractController
{
    public function __construct(
        private readonly MissionService            $missionService,
        private readonly MissionMapper             $mapper,
        private readonly MissionEncodingService    $encodingService,
        private readonly SerializerInterface       $serializer,
        private readonly ValidatorInterface        $validator,
        private readonly MessageBusInterface       $bus,
        private readonly EntityManagerInterface    $em,
        private readonly MissionPostDeployService  $missionPostDeployService,
        private readonly MissionEligibilityService $eligibilityService,
        private readonly MissionDispatchService    $dispatchService,
        private readonly RoomTakeoverPriorityService $priorities,
        private readonly MissionListAnnotator      $listAnnotator,
        private readonly MissionReassignmentService $reassignments,
    ) {}

    #[Route(name: 'api_missions_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->denyAccessUnlessGranted(MissionVoter::CREATE, Mission::class);

        /** @var MissionCreateRequest $dto */
        $dto = $this->deserializeAndValidate($request->getContent(), MissionCreateRequest::class);

        // D-156 lot 1 — create + dispatch in ONE request. The dispatch is validated first on
        // the transient slot (same rules as the real dispatch, MissionDispatchService), so an
        // ineligible choice is refused with nothing created — same sequencing as accepting a
        // SurgeonMissionRequest. Residual window (eligibility changing between the check and
        // the dispatch): the mission exists as DRAFT and a 409 MISSION_CREATED_NOT_DISPATCHED
        // carries its id, so the client opens it instead of creating a duplicate.
        if ($dto->dispatchMode !== null) {
            $slot = (new Mission())
                ->setSite($this->em->find(Hospital::class, (int) $dto->siteId) ?? throw new NotFoundHttpException('Site not found'))
                ->setSurgeon($this->em->find(User::class, (int) $dto->surgeonUserId) ?? throw new NotFoundHttpException('Surgeon not found'))
                ->setType($dto->type)
                ->setStartAt($dto->startAt)
                ->setEndAt($dto->endAt);
            $this->dispatchService->assertDispatchable($slot, $dto->dispatchMode, $dto->dispatchInstrumentistId);
        }

        $mission = $this->missionService->create($dto, $user);

        if ($dto->dispatchMode !== null) {
            try {
                $this->dispatchService->dispatch($mission, $user, $dto->dispatchMode, $dto->dispatchInstrumentistId);
            } catch (\Throwable $e) {
                throw new MissionCreatedNotDispatchedException((int) $mission->getId(), $e->getMessage(), $e);
            }
        }

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_CREATED);
    }

    // ✅ Lot B3 — declare
    #[Route(path: '/declare', name: 'api_missions_declare', methods: ['POST'])]
    public function declare(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->denyAccessUnlessGranted(MissionVoter::DECLARE, Mission::class);

        /** @var DeclareMissionRequest $dto */
        $dto = $this->deserializeAndValidate($request->getContent(), DeclareMissionRequest::class);

        $mission = $this->missionService->declareMission($dto, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_CREATED);
    }

    // ✅ Lot B3 — approve DECLARED → ASSIGNED
    #[Route(path: '/{id}/approve-declared', name: 'api_missions_approve_declared', methods: ['POST'])]
    public function approveDeclared(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::APPROVE_DECLARED, $mission);

        // ✅ Lot B4: actor explicite
        $mission = $this->missionService->approveDeclared($mission, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    // ✅ Lot B3 — reject DECLARED → REJECTED
    #[Route(path: '/{id}/reject-declared', name: 'api_missions_reject_declared', methods: ['POST'])]
    public function rejectDeclared(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::REJECT_DECLARED, $mission);

        // ✅ Lot B4: actor explicite
        $mission = $this->missionService->rejectDeclared($mission, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    #[Route(path: '/{id}', name: 'api_missions_patch', methods: ['PATCH'])]
    public function patch(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::EDIT, $mission);

        /** @var MissionPatchRequest $dto */
        $dto = $this->deserializeAndValidate($request->getContent(), MissionPatchRequest::class);

        $mission = $this->missionService->patch($mission, $dto, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    #[Route(path: '/{id}/publish', name: 'api_missions_publish', methods: ['POST'])]
    public function publish(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::PUBLISH, $mission);

        /** @var MissionPublishRequest $dto */
        $dto = $this->deserializeAndValidate($request->getContent(), MissionPublishRequest::class);

        // D-125 — POOL and TARGETED both go through MissionDispatchService (audit + the right
        // notification per mode). POOL → MissionPublishedMessage (async): eligible pool through
        // OpenMissionPoolNotifier (H3, D-129) + surgeon notification; TARGETED is a nominative
        // request, never broadcast to the pool anymore.
        $this->dispatchService->dispatch(
            $mission,
            $user,
            $dto->scope === \App\Enum\PublicationScope::TARGETED ? MissionDispatchMode::TARGETED : MissionDispatchMode::POOL,
            $dto->targetUserId,
        );

        return new JsonResponse(null, JsonResponse::HTTP_NO_CONTENT);
    }

    /**
     * D-125 — "Attribuer directement": DRAFT|OPEN(unassigned) → ASSIGNED, no acceptance step
     * (agreement obtained outside SurgicalHub). Same PUBLISH permission as the pool/targeted
     * dispatch — the three modes are one manager decision.
     */
    #[Route(path: '/{id}/assign-directly', name: 'api_missions_assign_directly', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function assignDirectly(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::PUBLISH, $mission);

        $data = json_decode($request->getContent(), true) ?? [];
        $instrumentistId = isset($data['instrumentistId']) ? (int) $data['instrumentistId'] : null;

        $this->dispatchService->dispatch($mission, $user, MissionDispatchMode::DIRECT, $instrumentistId);

        return $this->json($this->mapper->toDetailDto($mission, $user));
    }

    /**
     * D-125 — the target of a pending nominative request refuses it (accepting it is the
     * existing POST /claim). Mission stays OPEN and uncovered; managers are notified.
     */
    #[Route(path: '/{id}/decline-offer', name: 'api_missions_decline_offer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function declineOffer(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::DECLINE_OFFER, $mission);

        $data = json_decode($request->getContent(), true) ?? [];
        $reason = isset($data['reason']) ? (string) $data['reason'] : null;

        $this->dispatchService->declineOffer($mission, $user, $reason);

        return $this->json($this->mapper->toDetailDto($mission, $user));
    }

    /**
     * D-177 — Cas D: a manager lifts the exclusive priority of a room take-over (imminent
     * mission, urgency) and opens the eligible pool at once. Justification required (422),
     * audited as ROOM_TAKEOVER_PRIORITY_ENDED (LIFTED_BY_MANAGER). 409 when no priority is
     * pending any more (answered, expired, lifted concurrently).
     */
    #[Route(path: '/{id}/lift-priority', name: 'api_missions_lift_priority', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function liftPriority(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::LIFT_PRIORITY, $mission);

        $data = json_decode($request->getContent(), true) ?? [];
        $justification = isset($data['justification']) ? (string) $data['justification'] : null;

        $this->priorities->liftByManager($mission, $user, $justification);

        return $this->json($this->mapper->toDetailDto($mission, $user));
    }

    /**
     * D-125 — instrumentists of a site for a slot that has no persisted Mission yet (manual
     * creation wizard, surgeon request acceptance), with the same eligibility annotation as
     * GET /{id}/eligible-instrumentists (same service methods, never recomputed client-side).
     * `missionId` (optional) excludes that mission from the conflict check when it exists.
     */
    #[Route(path: '/dispatch-candidates', name: 'api_missions_dispatch_candidates', methods: ['GET'])]
    public function dispatchCandidates(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(MissionVoter::CREATE, Mission::class);

        $site = $this->em->find(Hospital::class, (int) $request->query->get('siteId', 0));
        try {
            $startAt = new \DateTimeImmutable((string) $request->query->get('startAt', ''));
            $endAt   = new \DateTimeImmutable((string) $request->query->get('endAt', ''));
        } catch (\Throwable) {
            throw new UnprocessableEntityHttpException('startAt and endAt must be ISO 8601 datetimes');
        }
        if ($site === null || !$request->query->has('startAt') || !$request->query->has('endAt') || $endAt <= $startAt) {
            throw new UnprocessableEntityHttpException('siteId, startAt and endAt (after startAt) are required');
        }

        $existing = $request->query->has('missionId')
            ? $this->em->find(Mission::class, (int) $request->query->get('missionId'))
            : null;

        // Transient slot (never persisted) — evaluateAllCandidates() only reads site/startAt/endAt/id.
        // D-066: relabel to Europe/Brussels so the conflict query compares the same wall-clock
        // digits a hydrated Mission would carry (the client sends an offset-bearing instant).
        $tz   = new \DateTimeZone(\App\Doctrine\Type\BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        $slot = $existing ?? (new Mission())->setSite($site)->setStartAt($startAt->setTimezone($tz))->setEndAt($endAt->setTimezone($tz));

        $policy     = EligibilityEnforcementPolicy::STRICT_ASSIGNMENT;
        $candidates = array_map(
            fn ($result) => $this->eligibilityService->serializeCandidate($result, $policy),
            $this->eligibilityService->evaluateAllCandidates($slot),
        );

        return $this->json(['policy' => $policy->value, 'candidates' => $candidates]);
    }

    // Pre-deploy assignment only (DRAFT). Deployed missions must use /release or /reassign (R-04, D-056).
    #[Route(path: '/{id}/assign-instrumentist', name: 'api_missions_assign_instrumentist', methods: ['POST'])]
    public function assignInstrumentist(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::ASSIGN_INSTRUMENTIST, $mission);

        $data = json_decode($request->getContent(), true) ?? [];
        $instrumentistId = $data['instrumentistId'] ?? null;

        $mission = $this->missionService->assignInstrumentistDraft($mission, $instrumentistId, $this->getUser() instanceof User ? $this->getUser() : null);

        return $this->json($this->mapper->toDetailDto($mission, $currentUser));
    }

    #[Route(path: '/{id}/claim', name: 'api_missions_claim', methods: ['POST'])]
    public function claim(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::CLAIM, $mission);

        $this->missionPostDeployService->claim($mission, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    // ── Eligibility (Batch 15D) ───────────────────────────────────────────────

    /**
     * D-102 (Lot 2) — single flat `candidates[]` list (superseded the old `eligible[]`/
     * `ineligible[]` split — only consumer was ReassignMissionDialog.tsx, low blast
     * radius), each entry `eligible`+`selectable`+`reasons`+optional detail (see
     * MissionEligibilityService::serializeCandidate()). `?policy=` defaults to
     * STRICT_ASSIGNMENT (this endpoint's only real caller today, direct single-mission
     * reassign) — accepts `PLANNING_MODIFICATION` for a future Mode-Modification-aware
     * consumer without ever duplicating the blocking-reasons decision frontend-side.
     */
    #[Route(path: '/{id}/eligible-instrumentists', name: 'api_missions_eligible_instrumentists', methods: ['GET'])]
    public function eligibleInstrumentists(int $id, Request $request): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::VIEW_ELIGIBLE_INSTRUMENTISTS, $mission);

        $policy = EligibilityEnforcementPolicy::tryFrom($request->query->get('policy', ''))
            ?? EligibilityEnforcementPolicy::STRICT_ASSIGNMENT;

        $results    = $this->eligibilityService->evaluateAllCandidates($mission);
        $candidates = array_map(
            fn ($result) => $this->eligibilityService->serializeCandidate($result, $policy),
            $results,
        );

        return $this->json([
            'missionId'     => $mission->getId(),
            'missionStatus' => $mission->getStatus()->value,
            'policy'        => $policy->value,
            'candidates'    => $candidates,
        ]);
    }

    // ── Audit history (Batch 15F) ─────────────────────────────────────────────

    #[Route(path: '/{id}/audit', name: 'api_missions_audit', methods: ['GET'])]
    public function audit(int $id): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::VIEW_AUDIT, $mission);

        /** @var AuditEvent[] $events */
        $events = $this->em->createQuery(
            'SELECT a, actor FROM App\Entity\AuditEvent a
             JOIN a.actor actor
             WHERE a.mission = :mission
             ORDER BY a.createdAt DESC'
        )
            ->setParameter('mission', $mission)
            ->getResult();

        // D-181 — the manager's internal comment on a reassignment stays among managers (the
        // mission's surgeon also reads this history).
        $seesInternalComments = $this->isGranted(MissionVoter::REASSIGN, $mission);

        $items = array_map(static function (AuditEvent $ae) use ($seesInternalComments): array {
            $actor = $ae->getActor();
            $payload = $ae->getPayload();
            if (!$seesInternalComments && is_array($payload)) {
                unset($payload['internalComment']);
            }
            return [
                'eventType'  => $ae->getEventType()->value,
                'occurredAt' => $ae->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                'actorId'    => $actor?->getId(),
                'actorName'  => trim(($actor?->getFirstname() ?? '') . ' ' . ($actor?->getLastname() ?? '')),
                'payload'    => $payload,
            ];
        }, $events);

        return $this->json($items);
    }

    // ── Post-deploy lifecycle (Batch 15B) ─────────────────────────────────────

    #[Route(path: '/{id}/release', name: 'api_missions_release', methods: ['POST'])]
    public function release(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::RELEASE, $mission);

        $this->missionPostDeployService->release($mission, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    #[Route(path: '/{id}/cancel', name: 'api_missions_cancel', methods: ['POST'])]
    public function cancel(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::CANCEL, $mission);

        $data   = json_decode($request->getContent(), true) ?? [];
        $reason = isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : null;

        // D-182 — a manager's cancellation: the programme did not take place (also once
        // started or encoded; a duplicate goes through /cancel-as-replaced instead).
        $this->missionPostDeployService->cancelByManager(
            $mission, $user,
            MissionCancellationPolicy::REASON_PROGRAM_CANCELLED,
            $reason,
            internalComment: isset($data['internalComment']) && is_string($data['internalComment']) ? $data['internalComment'] : null,
            correctionConfirmed: $this->cancellationCorrectionConfirmed($mission, $data),
        );

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    /**
     * D-182 — a submitted / validated mission is cancelled after the explicit correction of its
     * encoding (MissionCancellationPolicy::correction()), confirmed by the manager: also
     * authorised as that correction itself would be (MissionVoter::ENCODING_REJECT / _REOPEN).
     *
     * @param array<string,mixed> $data
     */
    private function cancellationCorrectionConfirmed(Mission $mission, array $data): bool
    {
        $confirmed = ($data['correctionConfirmed'] ?? false) === true;
        $correction = MissionCancellationPolicy::correction($mission);
        if ($confirmed && $correction !== null) {
            $this->denyAccessUnlessGranted($correction['action'] === MissionCancellationPolicy::CORRECTION_REJECT
                ? MissionVoter::ENCODING_REJECT
                : MissionVoter::ENCODING_REOPEN, $mission);
        }

        return $confirmed;
    }

    /**
     * D-155 — the activity of this started, uncovered OPEN mission really took place without
     * an instrumentist: OPEN → ENCODING_IN_PROGRESS, out of the pool, encodable without hours.
     */
    #[Route(path: '/{id}/declare-executed-without-instrumentist', name: 'api_missions_declare_executed_without_instrumentist', methods: ['POST'])]
    public function declareExecutedWithoutInstrumentist(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::DECLARE_EXECUTED_WITHOUT_INSTRUMENTIST, $mission);

        $this->missionPostDeployService->declareExecutedWithoutInstrumentist($mission, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    /** D-155 — a manager cancels an erroneous declaration (reason required, before submission). */
    #[Route(path: '/{id}/cancel-executed-without-instrumentist', name: 'api_missions_cancel_executed_without_instrumentist', methods: ['POST'])]
    public function cancelExecutedWithoutInstrumentist(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::CANCEL_EXECUTED_WITHOUT_INSTRUMENTIST, $mission);

        $data = json_decode($request->getContent(), true) ?? [];
        $reason = isset($data['reason']) && is_string($data['reason']) ? $data['reason'] : '';

        $this->missionPostDeployService->cancelExecutedWithoutInstrumentistDeclaration($mission, $user, $reason);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    #[Route(path: '/{id}/reassign', name: 'api_missions_reassign', methods: ['POST'])]
    public function reassign(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::REASSIGN, $mission);

        $data            = json_decode($request->getContent(), true) ?? [];
        $instrumentistId = $data['instrumentistId'] ?? null;

        if (!is_numeric($instrumentistId)) {
            return $this->json(
                ['error' => ['status' => 422, 'code' => 'VALIDATION_FAILED', 'message' => 'instrumentistId is required', 'violations' => []]],
                JsonResponse::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        // D-156 — correction contrôlée : une mission qui porte déjà des interventions / du
        // matériel n'est réaffectée qu'après confirmation explicite et motivée (409 sinon).
        // D-181 — même opération que la réaffectation multiple (une seule mission) : mission
        // commencée, relais, contrôle de concurrence et e-mails aux trois personnes concernées.
        $this->reassignments->reassign($user, [[
            'missionId'               => $mission->getId(),
            'instrumentistId'         => (int) $instrumentistId,
            'mode'                    => $data['mode'] ?? null,
            'relayAt'                 => $data['relayAt'] ?? null,
            'expectedInstrumentistId' => $data['expectedInstrumentistId'] ?? null,
            'confirmEncodingData'     => (bool) ($data['confirmEncodingData'] ?? false),
            'encodingDataReason'      => $data['encodingDataReason'] ?? null,
        ]], isset($data['comment']) ? (string) $data['comment'] : null, fn (Mission $m) => $this->isGranted(MissionVoter::REASSIGN, $m), throwOnFailure: true);
        $this->em->refresh($mission);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    /**
     * Badge "offres non lues" (Lot 6, audit PWA/mobile/admin 2026-07-29) — remplace le
     * badge cumulatif de la nav instrumentiste (comptait toutes les offres OPEN
     * disponibles, sans notion de lecture, ne redescendait jamais en visitant l'écran
     * Offres). Réutilise exactement la même logique d'éligibilité que
     * `GET /api/missions?eligibleToMe=true` (MissionService::list, `createdAfter`
     * programmatique) — pas de duplication de la règle métier. `limit=1` : seul le
     * `total` de la pagination nous intéresse ici.
     */
    #[Route(path: '/offers/unread-count', name: 'api_missions_offers_unread_count', methods: ['GET'])]
    public function offersUnreadCount(#[CurrentUser] User $user): JsonResponse
    {
        $filter = new MissionFilter();
        $filter->eligibleToMe = true;
        $filter->createdAfter = $user->getOffersLastSeenAt();
        $filter->limit = 1;

        $result = $this->missionService->list($filter, $user);

        return $this->json(['unreadCount' => $result['total']]);
    }

    #[Route(name: 'api_missions_list', methods: ['GET'])]
    public function list(Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $dto = MissionFilter::fromQuery($request->query->all());
        $this->validateObject($dto);

        $result = $this->missionService->list($dto, $user);

        // D-156 — prestation + vrais conflits, calculés pour toute la page en deux requêtes.
        $annotations = $this->listAnnotator->annotate($result['items']);
        if ($dto->eligibleToMe === true) {
            // BL-136 — une offre impossible à prendre le dit, avec la règle même de la prise.
            foreach ($result['items'] as $mission) {
                $annotations[(int) $mission->getId()]['claimBlock'] = $this->eligibilityService->claimBlock($mission, $user);
            }
        }
        $items = $this->mapper->toListDtos($result['items'], $user, $annotations);

        return $this->json([
            'items' => $items,
            'total' => $result['total'],
            'page' => $result['page'],
            'limit' => $result['limit'],
            // D-172 — nombre de missions annulées masquées (null : aucun masquage demandé).
            'cancelledExcluded' => $result['cancelledExcluded'] ?? null,
        ]);
    }

    #[Route(path: '/{id}', name: 'api_missions_get', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function getOne(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);

        // D-151 — an instrumentist whose affectation ended keeps a minimal view of it.
        if (!$this->isGranted(MissionVoter::VIEW, $mission)) {
            $this->denyAccessUnlessGranted(MissionVoter::VIEW_FORMER_ASSIGNMENT, $mission);

            return $this->json($this->mapper->toFormerAssigneeDetailDto($mission), JsonResponse::HTTP_OK);
        }

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    /**
     * D-151 — the mission's surgeon refuses the instrumentist who accepted it, within the
     * refusal window. {assignmentId} is the affectation he was shown: if the mission has been
     * given to someone else since, 409 ASSIGNMENT_SUPERSEDED. Body: {"scope": "PUNCTUAL"}
     * (default). All business conditions are decided server-side, under the mission lock.
     */
    #[Route(path: '/{id}/assignments/{assignmentId}/refuse', name: 'api_missions_refuse_assignment', methods: ['POST'], requirements: ['id' => '\d+', 'assignmentId' => '\d+'])]
    public function refuseAssignment(int $id, int $assignmentId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::REFUSE_ASSIGNMENT, $mission);

        $body  = json_decode($request->getContent() ?: '{}', true);
        $scope = MissionAssignmentRefusalScope::tryFrom(is_array($body) ? (string) ($body['scope'] ?? 'PUNCTUAL') : '');
        if ($scope === null) {
            throw new UnprocessableEntityHttpException('scope must be PUNCTUAL');
        }

        $this->missionPostDeployService->refuseAssignment($mission, $user, $assignmentId, $scope);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    /**
     * D-151 — the mission's surgeon asks the managers to intervene on its current affectation
     * (refusal window over, mission imminent, affectation not refusable). Idempotent per
     * affectation: a second request answers 200 without notifying again.
     */
    #[Route(path: '/{id}/assignment-review-request', name: 'api_missions_request_assignment_review', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function requestAssignmentReview(int $id, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::REQUEST_ASSIGNMENT_REVIEW, $mission);

        $this->missionPostDeployService->requestAssignmentReview($mission, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    #[Route(path: '/{id}/submit', name: 'api_missions_submit', methods: ['POST'])]
    public function submit(int $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $mission = $this->missionService->getOr404($id);
        $this->denyAccessUnlessGranted(MissionVoter::SUBMIT, $mission);

        /** @var MissionSubmitRequest $dto */
        $dto = $this->deserializeAndValidate($request->getContent(), MissionSubmitRequest::class);

        $mission = $this->missionService->submit($mission, $dto, $user);

        return $this->json($this->mapper->toDetailDto($mission, $user), JsonResponse::HTTP_OK);
    }

    /**
     * Lot 6 (D-100) — VIEW_ENCODING (lecture), jamais EDIT_ENCODING : la mutation
     * business-gate `MissionEncodingGuard::assertEncodingAllowed()` (verrou
     * REJECTED/encodingLockedAt, fenêtre "pas avant startAt" instrumentiste) concerne
     * exclusivement l'écriture — l'appeler ici bloquait à tort la lecture d'une mission
     * VALIDATED/CLOSED/REJECTED pour TOUT le monde, y compris le manager (contournement
     * visible côté frontend manager avant ce lot : requête désactivée pour ces 3
     * statuts). Ce lot corrige ce couplage en le retirant du chemin de lecture — aucune
     * mutation n'est possible ici, seul GET.
     */
    #[Route(path: '/{id}/encoding', name: 'api_missions_get_encoding', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function getEncoding(int $id, #[CurrentUser] User $user): JsonResponse
    {
        // IMPORTANT: ne pas utiliser getOr404ForEncoding() (ça déclenche l’hydratation proxy MissionIntervention -> warning 500)
        $mission = $this->missionService->getOr404($id);

        $this->denyAccessUnlessGranted(MissionVoter::VIEW_ENCODING, $mission);

        // MissionEncodingService attend (Mission $mission, User $viewer)
        $encodingDto = $this->encodingService->buildEncodingDto($mission, $user);

        // SKIP_NULL_VALUES uniquement pour le viewer chirurgien : billingStatus (jamais
        // envoyé, voir MissionEncodingService) doit être absent du JSON, pas juste null
        // (audit §5 : aucun "billing state" visible). Manager/instrumentiste : contexte
        // par défaut inchangé — ne pas risquer de faire disparaître un autre champ null
        // (ex. primaryFirm) déjà consommé explicitement par leurs vues existantes.
        $isSurgeonViewer = in_array('ROLE_SURGEON', $user->getRoles(), true)
            && $mission->getSurgeon()?->getId() === $user->getId();

        return $this->json($encodingDto, JsonResponse::HTTP_OK, [], $isSurgeonViewer ? [
            AbstractObjectNormalizer::SKIP_NULL_VALUES => true,
        ] : []);
    }

    private function deserializeAndValidate(string $json, string $class): object
    {
        $dto = $this->serializer->deserialize(
            $json,
            $class,
            'json',
            [
                DateTimeNormalizer::FORMAT_KEY => \DateTimeInterface::ATOM,
            ]
        );

        $this->validateObject($dto);

        return $dto;
    }

    private function validateObject(object $dto): void
    {
        $errors = $this->validator->validate($dto);
        if (count($errors) > 0) {
            throw new UnprocessableEntityHttpException((string) $errors);
        }
    }
}