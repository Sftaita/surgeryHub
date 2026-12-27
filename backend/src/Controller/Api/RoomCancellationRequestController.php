<?php

namespace App\Controller\Api;

use App\Entity\RoomReservationCancellationRequest;
use App\Entity\User;
use App\Enum\RoomCancellationRequestStatus;
use App\Repository\RoomReservationCancellationRequestRepository;
use App\Security\Voter\PlanningVoter;
use App\Service\FreePostReservationService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * D-194 (Batch 03, D-2) — managers' side of the firm reservation of a free-post date: the
 * cancellation requests surgeons submitted, and the decision on each (one endpoint per
 * transition). RBAC: PlanningVoter::PLANNING_MANAGE, like every « Salles disponibles » manager
 * screen. The decision itself is re-checked under the room's lock by FreePostReservationService.
 */
class RoomCancellationRequestController extends AbstractController
{
    public function __construct(
        private readonly RoomReservationCancellationRequestRepository $requests,
        private readonly FreePostReservationService $reservations,
    ) {
    }

    #[Route('/api/planning/room-cancellation-requests', name: 'api_room_cancellation_requests_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);
        $rawStatus = $request->query->getString('status', RoomCancellationRequestStatus::PENDING->value);
        $status = $rawStatus === 'ALL' ? null : RoomCancellationRequestStatus::tryFrom($rawStatus);
        if ($rawStatus !== 'ALL' && $status === null) {
            return $this->json(['error' => ['code' => 'VALIDATION_FAILED', 'message' => 'status invalide.']], 400);
        }

        return $this->json(['items' => array_map(fn (RoomReservationCancellationRequest $r) => $this->toPayload($r), $this->requests->findByStatus($status))]);
    }

    /** Body: `reopenRoom` (bool, required — the room offered again, or withdrawn), `comment` (optional). */
    #[Route('/api/planning/room-cancellation-requests/{id}/accept', name: 'api_room_cancellation_requests_accept', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function accept(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);
        $cancellation = $this->requests->find($id) ?? throw $this->createNotFoundException('Demande introuvable.');
        $body = $this->jsonBody($request);
        if (!is_bool($body['reopenRoom'] ?? null)) {
            return $this->json(['error' => ['code' => 'VALIDATION_FAILED', 'message' => 'Indiquez si la salle est remise à disposition (reopenRoom).']], 422);
        }

        return $this->json($this->toPayload($this->reservations->accept($cancellation, $currentUser, $body['reopenRoom'], is_string($body['comment'] ?? null) ? $body['comment'] : null)));
    }

    /** Body: `comment` (optional, shown to the surgeon). */
    #[Route('/api/planning/room-cancellation-requests/{id}/refuse', name: 'api_room_cancellation_requests_refuse', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function refuse(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);
        $cancellation = $this->requests->find($id) ?? throw $this->createNotFoundException('Demande introuvable.');
        $body = $this->jsonBody($request);

        return $this->json($this->toPayload($this->reservations->refuse($cancellation, $currentUser, is_string($body['comment'] ?? null) ? $body['comment'] : null)));
    }

    /** @return array<string, mixed> */
    private function toPayload(RoomReservationCancellationRequest $r): array
    {
        $slot = $r->getSlot();
        $mission = $r->getMission();

        return AvailableRoomsController::cancellationRequestPayload($r) + [
            'room' => [
                'id' => $slot->getId(),
                'status' => $slot->getStatus()->value,
                'occurrenceDate' => $slot->getOccurrenceDate()->format('Y-m-d'),
                'startTime' => $slot->getStartTime()?->format('H:i'),
                'endTime' => $slot->getEndTime()?->format('H:i'),
                'site' => $slot->getSite() !== null ? ['id' => $slot->getSite()->getId(), 'name' => $slot->getSite()->getName()] : null,
                'freePost' => $slot->getFreePost() !== null ? ['id' => $slot->getFreePost()->getId(), 'title' => $slot->getFreePost()->getTitle()] : null,
            ],
            'mission' => $mission !== null ? [
                'id' => $mission->getId(),
                'status' => $mission->getStatus()->value,
                'instrumentist' => $mission->getInstrumentist() !== null ? [
                    'id' => $mission->getInstrumentist()->getId(),
                    'name' => trim(($mission->getInstrumentist()->getFirstname() ?? '') . ' ' . ($mission->getInstrumentist()->getLastname() ?? '')),
                ] : null,
            ] : null,
            'allowedActions' => [
                'decide' => $r->isPending(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
    {
        $body = json_decode($request->getContent() ?: '{}', true);

        return is_array($body) ? $body : [];
    }
}
