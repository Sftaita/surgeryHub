<?php

namespace App\Controller\Api;

use App\Entity\Mission;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\User;
use App\Exception\FreePostConflictException;
use App\Enum\ReleasedRoomSlotSource;
use App\Enum\ReleasedRoomSlotStatus;
use App\Enum\ShiftPeriod;
use App\Repository\ReleasedOperatingRoomSlotRepository;
use App\Security\Voter\PlanningVoter;
use App\Security\Voter\ReleasedRoomSlotVoter;
use App\Entity\RoomReservationCancellationRequest;
use App\Service\FreePostReservationService;
use App\Service\ReleasedRoomSlotHistoryService;
use App\Service\ReleasedRoomSlotTakeoverService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * « Salles libérées » (Lot D, post D-114) — lecture seule de `ReleasedOperatingRoomSlot`,
 * indépendante des emails Room Release (voir `ReleasedOperatingRoomSlotService`). Deux vues :
 * manager (tous les sites, comme `PlanningVoter::PLANNING_MANAGE` partout ailleurs — aucun
 * scoping par site n'existe pour ce rôle dans ce projet) et chirurgien (strictement scopée à
 * ses propres affiliations `SiteMembership`, jamais un `siteId` client de confiance au-delà de
 * cette intersection — §10 de la demande).
 *
 * Intégration planning chirurgien (revue 2026-09-07) : `dateFrom`/`dateTo`/`period` permettent
 * au calendrier de ne requêter que la fenêtre visible (mois/semaine affiché), jamais tout
 * l'historique — §13. `includePast` n'est **jamais** lu côté chirurgien (`myList()`/`myCount()`
 * l'ignorent structurellement, toujours `false`) — un client ne doit jamais pouvoir demander le
 * passé sur son propre espace (§9), contrairement au manager qui garde ce contrôle.
 */
class AvailableRoomsController extends AbstractController
{
    public function __construct(
        private readonly ReleasedOperatingRoomSlotRepository $slots,
        private readonly ReleasedRoomSlotTakeoverService $takeovers,
        private readonly ReleasedRoomSlotHistoryService $history,
        private readonly FreePostReservationService $reservations,
    ) {
    }

    /**
     * D-194 (Batch 03, D-2) — the surgeon who reserved a free-post date asks a manager to cancel it
     * (`reason` required). Nothing changes until a manager decides. RBAC:
     * ReleasedRoomSlotVoter::REQUEST_CANCELLATION. 409 FREE_POST_CANCELLATION_PENDING when one
     * already waits, FREE_POST_MISSION_STARTED when the mission started.
     */
    #[Route('/api/available-rooms/{id}/cancellation-request', name: 'api_available_rooms_cancellation_request', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function requestCancellation(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $slot = $this->slots->find($id) ?? throw $this->createNotFoundException('Créneau introuvable.');
        $this->denyAccessUnlessGranted(ReleasedRoomSlotVoter::REQUEST_CANCELLATION, $slot);
        $body = $this->jsonBody($request);
        $this->reservations->requestCancellation($slot, $currentUser, is_string($body['reason'] ?? null) ? $body['reason'] : '');

        return $this->json($this->toPayload($slot), 201);
    }

    /**
     * D-194 (Batch 03, D-2) — a manager cancels a free-post reservation directly (`reason` required,
     * `reopenRoom`: the room offered again, or withdrawn). A pending request is accepted with it.
     * RBAC: ReleasedRoomSlotVoter::CANCEL_RESERVATION.
     */
    #[Route('/api/available-rooms/{id}/cancel-reservation', name: 'api_available_rooms_cancel_reservation', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancelReservation(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $slot = $this->slots->find($id) ?? throw $this->createNotFoundException('Créneau introuvable.');
        $this->denyAccessUnlessGranted(ReleasedRoomSlotVoter::CANCEL_RESERVATION, $slot);
        $body = $this->jsonBody($request);
        if (!is_bool($body['reopenRoom'] ?? null)) {
            return $this->json(['error' => ['code' => 'VALIDATION_FAILED', 'message' => 'Indiquez si la salle est remise à disposition (reopenRoom).']], 422);
        }
        $this->reservations->cancelByManager($slot, $currentUser, is_string($body['reason'] ?? null) ? $body['reason'] : '', $body['reopenRoom']);

        return $this->json($this->toPayload($slot));
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
    {
        $body = json_decode($request->getContent() ?: '{}', true);

        return is_array($body) ? $body : [];
    }

    /**
     * D-124 — « Reprendre cette salle » : UNE seule action métier (reprise + création de la
     * Mission OPEN, atomiquement, côté serveur). RBAC : ReleasedRoomSlotVoter::TAKE_OVER.
     * Concurrence : 409 `ROOM_SLOT_ALREADY_TAKEN` (+ `takenBy`) pour le perdant.
     */
    #[Route('/api/available-rooms/{id}/take-over', name: 'api_available_rooms_take_over', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function takeOver(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $slot = $this->slots->find($id) ?? throw $this->createNotFoundException('Créneau introuvable.');
        $this->denyAccessUnlessGranted(ReleasedRoomSlotVoter::TAKE_OVER, $slot);

        // D-194 (D-2) — a free post's date is a firm commitment: it is reserved only with the explicit
        // acknowledgement the reservation screen sends after showing the warning. Recette A-04: a frontend
        // still cached from before D-194 shows such a date as an absence-released room, without the warning.
        if ($slot->isFreePostOccurrence() && ($this->jsonBody($request)['firmCommitmentAcknowledged'] ?? false) !== true) {
            throw new FreePostConflictException(
                FreePostConflictException::COMMITMENT_NOT_ACKNOWLEDGED,
                'Cette salle est un poste libre : sa réservation est un engagement ferme. Actualisez l\'application pour la réserver.',
            );
        }

        return $this->json($this->toPayload($this->takeovers->takeOver($slot, $currentUser)));
    }

    /**
     * D-124 — « Libérer la salle » (désistement du repreneur, ou manager). Annule la Mission de
     * reprise selon son statut et rend le créneau AVAILABLE. RBAC : ReleasedRoomSlotVoter::RELEASE.
     */
    #[Route('/api/available-rooms/{id}/release', name: 'api_available_rooms_release', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function release(int $id, #[CurrentUser] User $currentUser): JsonResponse
    {
        $slot = $this->slots->find($id) ?? throw $this->createNotFoundException('Créneau introuvable.');
        $this->denyAccessUnlessGranted(ReleasedRoomSlotVoter::RELEASE, $slot);

        return $this->json($this->toPayload($this->takeovers->release($slot, $currentUser)));
    }

    #[Route('/api/planning/available-rooms', name: 'api_available_rooms_manager_list', methods: ['GET'])]
    public function managerList(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $f = $this->parseFilters($request, allowSurgeonFilter: true, allowIncludePast: true);
        if ($f instanceof JsonResponse) {
            return $f;
        }

        $result = $this->slots->findForList(
            siteIds: null,
            siteId: $f['siteId'],
            status: $f['status'],
            surgeonId: $f['surgeonId'],
            includePast: $f['includePast'],
            page: $f['page'],
            limit: $f['limit'],
            dateFrom: $f['dateFrom'],
            dateTo: $f['dateTo'],
            period: $f['period'],
            sources: $f['source'] !== null ? [$f['source']] : null,
        );

        return $this->json([
            'items' => array_map([$this, 'toPayload'], $result['items']),
            'page' => $f['page'],
            'limit' => $f['limit'],
            'total' => $result['total'],
        ]);
    }

    /**
     * D-177 — permanent chronological history of one released room (absence, availability,
     * request, take-over, publication, priority and its end, pool, final assignment, and every
     * later take-over), with its current operational state and next automatic action.
     * Managers only (PlanningVoter::PLANNING_MANAGE, like the list).
     */
    #[Route('/api/planning/available-rooms/{id}/history', name: 'api_available_rooms_manager_history', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function managerHistory(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $slot = $this->slots->find($id) ?? throw $this->createNotFoundException('Créneau introuvable.');

        return $this->json($this->history->history($slot));
    }

    #[Route('/api/me/available-rooms', name: 'api_me_available_rooms_list', methods: ['GET'])]
    public function myList(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        if (!in_array('ROLE_SURGEON', $currentUser->getRoles(), true)) {
            throw $this->createAccessDeniedException();
        }

        $f = $this->parseFilters($request, allowSurgeonFilter: false, allowIncludePast: false);
        if ($f instanceof JsonResponse) {
            return $f;
        }

        $siteIds = $this->affiliatedSiteIds($currentUser);

        $result = $this->slots->findForList(
            siteIds: $siteIds,
            siteId: $f['siteId'],
            status: $f['status'],
            surgeonId: null,
            includePast: false,
            page: $f['page'],
            limit: $f['limit'],
            dateFrom: $f['dateFrom'],
            dateTo: $f['dateTo'],
            period: $f['period'],
            visibleToSurgeonId: $currentUser->getId(),
            sources: ReleasedOperatingRoomSlotRepository::SURGEON_VISIBLE_SOURCES,
        );

        return $this->json([
            'items' => array_map([$this, 'toPayload'], $result['items']),
            'page' => $f['page'],
            'limit' => $f['limit'],
            'total' => $result['total'],
        ]);
    }

    /**
     * D-161 — le créneau annoncé par une notification « Salle opératoire disponible », relu
     * au moment de l'ouverture : mêmes règles de visibilité que `myList()` (sites affiliés,
     * jamais le passé, jamais une salle reprise par un confrère). 404 `ROOM_SLOT_UNAVAILABLE`
     * quand il ne l'est plus — le frontend n'en déduit rien d'autre ; la reprise elle-même
     * reste revérifiée sous verrou par `take-over`.
     */
    #[Route('/api/me/available-rooms/{id}', name: 'api_me_available_rooms_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function myShow(int $id, #[CurrentUser] User $currentUser): JsonResponse
    {
        if (!in_array('ROLE_SURGEON', $currentUser->getRoles(), true)) {
            throw $this->createAccessDeniedException();
        }

        $slot = $this->slots->findVisibleToSurgeon($id, $this->affiliatedSiteIds($currentUser), (int) $currentUser->getId(), ReleasedOperatingRoomSlotRepository::SURGEON_VISIBLE_SOURCES);
        if ($slot === null) {
            return $this->json(['error' => ['code' => 'ROOM_SLOT_UNAVAILABLE', 'message' => 'Cette salle n\'est plus disponible.']], 404);
        }

        return $this->json($this->toPayload($slot));
    }

    /**
     * Endpoint léger pour le badge CTA du planning chirurgien (revue 2026-09-07) — un seul
     * `SELECT COUNT`, jamais la liste complète. Mêmes filtres/scoping que `myList()`.
     */
    #[Route('/api/me/available-rooms/count', name: 'api_me_available_rooms_count', methods: ['GET'])]
    public function myCount(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        if (!in_array('ROLE_SURGEON', $currentUser->getRoles(), true)) {
            throw $this->createAccessDeniedException();
        }

        $f = $this->parseFilters($request, allowSurgeonFilter: false, allowIncludePast: false);
        if ($f instanceof JsonResponse) {
            return $f;
        }

        $count = $this->slots->countForList(
            siteIds: $this->affiliatedSiteIds($currentUser),
            siteId: $f['siteId'],
            // D-124 — le badge compte les salles encore reprenables, jamais celles déjà reprises.
            status: $f['status'] ?? ReleasedRoomSlotStatus::AVAILABLE->value,
            surgeonId: null,
            includePast: false,
            dateFrom: $f['dateFrom'],
            dateTo: $f['dateTo'],
            period: $f['period'],
            sources: ReleasedOperatingRoomSlotRepository::SURGEON_VISIBLE_SOURCES,
        );

        return $this->json(['count' => $count]);
    }

    /** @return list<int> */
    private function affiliatedSiteIds(User $surgeon): array
    {
        $siteIds = [];
        foreach ($surgeon->getSiteMemberships() as $membership) {
            $site = $membership->getSite();
            if ($site !== null && $site->getId() !== null) {
                $siteIds[] = $site->getId();
            }
        }

        return array_values(array_unique($siteIds));
    }

    /**
     * @return array{siteId: ?int, status: ?string, surgeonId: ?int, includePast: bool, page: int, limit: int, dateFrom: ?\DateTimeImmutable, dateTo: ?\DateTimeImmutable, period: ?string, source: ?ReleasedRoomSlotSource}|JsonResponse
     */
    private function parseFilters(Request $request, bool $allowSurgeonFilter, bool $allowIncludePast): array|JsonResponse
    {
        $siteId = $request->query->getInt('siteId', 0) ?: null;
        $status = $request->query->getString('status', '') ?: null;
        $surgeonId = $allowSurgeonFilter ? ($request->query->getInt('surgeonId', 0) ?: null) : null;
        // §9 : le chirurgien ne peut jamais demander le passé sur son propre espace — le
        // paramètre n'est même pas lu si allowIncludePast est faux, jamais une simple
        // vérification a posteriori qu'un futur refactor pourrait manquer.
        $includePast = $allowIncludePast && $request->query->getBoolean('includePast', false);
        $page = max($request->query->getInt('page', 1), 1);
        $limit = min(max($request->query->getInt('limit', 25), 1), 100);

        $dateFrom = null;
        $rawDateFrom = $request->query->getString('dateFrom', '');
        if ($rawDateFrom !== '') {
            $dateFrom = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDateFrom) ?: null;
            if ($dateFrom === null) {
                return $this->json(['error' => ['message' => 'dateFrom invalide, format attendu Y-m-d.']], 400);
            }
        }

        $dateTo = null;
        $rawDateTo = $request->query->getString('dateTo', '');
        if ($rawDateTo !== '') {
            $dateTo = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDateTo) ?: null;
            if ($dateTo === null) {
                return $this->json(['error' => ['message' => 'dateTo invalide, format attendu Y-m-d.']], 400);
            }
        }

        // D-194 — origin filter (managers: ABSENCE_RELEASE or FREE_POST).
        $source = null;
        $rawSource = $request->query->getString('source', '');
        if ($rawSource !== '') {
            $source = ReleasedRoomSlotSource::tryFrom($rawSource);
            if ($source === null) {
                return $this->json(['error' => ['message' => 'source invalide.']], 400);
            }
        }

        $period = null;
        $rawPeriod = $request->query->getString('period', '');
        if ($rawPeriod !== '') {
            if (ShiftPeriod::tryFrom($rawPeriod) === null) {
                return $this->json(['error' => ['message' => 'period invalide.']], 400);
            }
            $period = $rawPeriod;
        }

        return [
            'siteId' => $siteId,
            'status' => $status,
            'surgeonId' => $surgeonId,
            'includePast' => $includePast,
            'page' => $page,
            'limit' => $limit,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'period' => $period,
            'source' => $source,
        ];
    }

    /** @return array<string, mixed> */
    private function toPayload(ReleasedOperatingRoomSlot $s): array
    {
        $viewer = $this->getUser();
        $viewer = $viewer instanceof User ? $viewer : null;

        return [
            'id' => $s->getId(),
            // D-194 — origin: a room released by an absence, or a date of a free recurring post.
            'source' => $s->getSource()->value,
            'freePost' => $s->getFreePost() !== null ? [
                'id' => $s->getFreePost()->getId(),
                'title' => $s->getFreePost()->getTitle(),
            ] : null,
            'site' => $s->getSite() !== null ? [
                'id' => $s->getSite()->getId(),
                'name' => $s->getSite()->getName(),
            ] : null,
            'occurrenceDate' => $s->getOccurrenceDate()->format('Y-m-d'),
            'period' => $s->getPeriod()->value,
            'startTime' => $s->getStartTime()?->format('H:i'),
            'endTime' => $s->getEndTime()?->format('H:i'),
            'surgeon' => $s->getSurgeon() !== null ? [
                'id' => $s->getSurgeon()->getId(),
                'name' => $s->getSurgeon()->getDrName(),
            ] : null,
            'status' => $s->getStatus()->value,
            'createdAt' => $s->getCreatedAt()->format(\DateTimeInterface::ATOM),
            // D-124 — reprise en cours (null tant que AVAILABLE).
            'claimedBy' => $s->getClaimedBy() !== null ? [
                'id' => $s->getClaimedBy()->getId(),
                'name' => $s->getClaimedBy()->getDrName(),
            ] : null,
            'claimedAt' => $s->getClaimedAt()?->format(\DateTimeInterface::ATOM),
            'claimedByMe' => $viewer !== null && $s->getClaimedBy()?->getId() === $viewer->getId(),
            'takeoverMission' => $this->takeoverMissionPayload($s->getTakeoverMission()),
            // D-177 — priority pending (recipient, deadline, mission starting before it) /
            // pool open / instrumentist confirmed… decided server-side only.
            'operational' => ReleasedRoomSlotHistoryService::operationalState($s),
            // D-194 (Batch 03, D-2) — the current reservation's latest cancellation request.
            'cancellationRequest' => self::cancellationRequestPayload($latest = $this->reservations->latestRequest($s)),
            // Le backend tranche : le frontend n'affiche un CTA que si l'action est ici à true.
            'allowedActions' => $this->takeovers->allowedActions($s) + $this->reservations->allowedActions($s, $latest),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function cancellationRequestPayload(?RoomReservationCancellationRequest $r): ?array
    {
        if ($r === null) {
            return null;
        }

        return [
            'id' => $r->getId(),
            'status' => $r->getStatus()->value,
            'reason' => $r->getReason(),
            'requestedBy' => ['id' => $r->getRequestedBy()->getId(), 'name' => $r->getRequestedBy()->getDrName()],
            'createdAt' => $r->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'decidedBy' => $r->getDecidedBy() !== null ? [
                'id' => $r->getDecidedBy()->getId(),
                'name' => trim(($r->getDecidedBy()->getFirstname() ?? '') . ' ' . ($r->getDecidedBy()->getLastname() ?? '')) ?: $r->getDecidedBy()->getEmail(),
            ] : null,
            'decidedAt' => $r->getDecidedAt()?->format(\DateTimeInterface::ATOM),
            'decisionComment' => $r->getDecisionComment(),
            'reopenRoom' => $r->getReopenRoom(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function takeoverMissionPayload(?Mission $mission): ?array
    {
        if ($mission === null) {
            return null;
        }
        $instrumentist = $mission->getInstrumentist();

        return [
            'id' => $mission->getId(),
            'status' => $mission->getStatus()->value,
            'instrumentist' => $instrumentist !== null ? [
                'id' => $instrumentist->getId(),
                'name' => trim(($instrumentist->getFirstname() ?? '') . ' ' . ($instrumentist->getLastname() ?? '')) ?: $instrumentist->getEmail(),
            ] : null,
        ];
    }
}
