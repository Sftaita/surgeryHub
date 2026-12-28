<?php

namespace App\Service;

use App\Entity\Mission;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\RoomReservationCancellationRequest;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\MissionChangeType;
use App\Enum\MissionStatus;
use App\Enum\ReleasedRoomSlotStatus;
use App\Exception\FreePostConflictException;
use App\Message\MissionLifecycleChangedMessage;
use App\Enum\RoomCancellationRequestStatus;
use App\Security\Voter\ReleasedRoomSlotVoter;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\Clock;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * D-194 (Batch 03, D-2) — réservation ferme d'une date de poste libre.
 *
 * La réservation elle-même est la reprise D-124 (`ReleasedRoomSlotTakeoverService::takeOver()` :
 * verrou de la salle, UNE mission OPEN publiée au pool — D-4, D-6b). Ce service porte ce qui la
 * distingue : le chirurgien ne l'annule jamais lui-même.
 *
 * - requestCancellation() : le chirurgien demande, motif obligatoire. Rien ne change : salle
 *   réservée, mission active, affectation inchangée. Une seule demande en attente par salle (verrou
 *   de la salle + UNIQUE `pending_slot_id`). Les managers opérationnels sont prévenus.
 * - refuse() : un manager refuse ; la réservation reste. Le chirurgien est prévenu.
 * - accept() / cancelByManager() : un manager accepte la demande, ou annule directement. La mission
 *   est annulée par MissionPostDeployService::cancel() (workflow existant : affectation close,
 *   instrumentiste prévenue par le pipeline CANCELLED) ; la salle est remise à disposition ou
 *   retirée, au choix du manager. Refusé (409) si la mission a déjà commencé.
 *
 * Ordre des verrous : salle, puis demande, puis mission — celui de la reprise et de release().
 * Toutes les notifications partent APRÈS commit (R-07) ; un échec de transaction n'en envoie aucune.
 */
class FreePostReservationService
{
    private const CANCELLABLE_STATUSES = [MissionStatus::OPEN, MissionStatus::ASSIGNED];
    private const REASON_MAX = 1000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MissionPostDeployService $postDeploy,
        private readonly FreeSchedulePostService $freePosts,
        private readonly AuditService $audit,
        private readonly MessageBusInterface $bus,
        private readonly AuthorizationCheckerInterface $authorization,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Server-decided actions on a free-post date for the current viewer (merged into the room's
     * `allowedActions`): request a cancellation (the surgeon who reserved, nothing pending), cancel
     * the reservation (a manager).
     *
     * @return array{requestCancellation: bool, cancelReservation: bool}
     */
    public function allowedActions(ReleasedOperatingRoomSlot $slot, ?RoomReservationCancellationRequest $latest): array
    {
        if (!$slot->isFreePostOccurrence()) {
            return ['requestCancellation' => false, 'cancelReservation' => false];
        }
        $pending = $latest !== null && $latest->isPending();

        return [
            'requestCancellation' => !$pending && $this->authorization->isGranted(ReleasedRoomSlotVoter::REQUEST_CANCELLATION, $slot),
            'cancelReservation' => $this->authorization->isGranted(ReleasedRoomSlotVoter::CANCEL_RESERVATION, $slot),
        ];
    }

    public function latestRequest(ReleasedOperatingRoomSlot $slot): ?RoomReservationCancellationRequest
    {
        return $slot->isFreePostOccurrence() && $slot->getStatus() === ReleasedRoomSlotStatus::CLAIMED
            ? $this->findLatestForReservation($slot)
            : null;
    }

    public function requestCancellation(ReleasedOperatingRoomSlot $slot, User $surgeon, string $reason): RoomReservationCancellationRequest
    {
        $reason = self::requiredText($reason, 'Le motif de la demande d\'annulation est obligatoire.');

        $request = $this->transactional(function () use ($slot, $surgeon, $reason): RoomReservationCancellationRequest {
            $this->lockSlot($slot);
            $mission = $slot->getTakeoverMission();
            if ($slot->getStatus() !== ReleasedRoomSlotStatus::CLAIMED || $slot->getClaimedBy()?->getId() !== $surgeon->getId()) {
                throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette salle ne fait plus partie de vos réservations.');
            }
            if ($mission === null || !in_array($this->lockMission($mission)->getStatus(), self::CANCELLABLE_STATUSES, true)) {
                throw new FreePostConflictException(FreePostConflictException::MISSION_STARTED, 'La mission de cette salle a déjà commencé ou n\'est plus active : elle ne peut plus être annulée.');
            }
            if ($this->findPendingForSlot($slot) !== null) {
                throw new FreePostConflictException(FreePostConflictException::CANCELLATION_PENDING, 'Une demande d\'annulation est déjà en attente de décision pour cette salle.');
            }

            $request = new RoomReservationCancellationRequest($slot, $mission, $surgeon, $reason, Clock::get()->now());
            $this->em->persist($request);
            $this->em->flush(); // request id in the audit payload (UNIQUE pending_slot_id checked here)
            $this->audit->record($mission, $surgeon, AuditEventType::ROOM_SLOT_CANCELLATION_REQUESTED, $this->payload($slot, $request, $surgeon));
            $this->em->flush();

            return $request;
        });

        $this->dispatch($request->getMission(), MissionChangeType::ROOM_CANCELLATION_REQUESTED, $surgeon, $this->messagePayload($request, $surgeon));

        return $request;
    }

    public function refuse(RoomReservationCancellationRequest $request, User $manager, ?string $comment): RoomReservationCancellationRequest
    {
        $comment = self::optionalText($comment);
        $this->transactional(function () use ($request, $manager, $comment): void {
            $slot = $request->getSlot();
            $this->lockSlot($slot);
            $this->lockRequest($request);
            if (!$request->isPending()) {
                throw new FreePostConflictException(FreePostConflictException::CANCELLATION_DECIDED, 'Cette demande a déjà été traitée.');
            }
            $request->refuse($manager, $comment, Clock::get()->now());
            if ($request->getMission() !== null) {
                $this->audit->record($request->getMission(), $manager, AuditEventType::ROOM_SLOT_CANCELLATION_REFUSED, $this->payload($slot, $request, $manager));
            } else {
                $this->audit->recordGlobal($manager, AuditEventType::ROOM_SLOT_CANCELLATION_REFUSED, $this->payload($slot, $request, $manager));
            }
            $this->em->flush();
        });

        $this->dispatch($request->getMission(), MissionChangeType::ROOM_CANCELLATION_DECIDED, $manager, $this->messagePayload($request, $manager));

        return $request;
    }

    public function accept(RoomReservationCancellationRequest $request, User $manager, bool $reopenRoom, ?string $comment): RoomReservationCancellationRequest
    {
        $comment = self::optionalText($comment);
        $cancelled = $this->transactional(function () use ($request, $manager, $reopenRoom, $comment): ?array {
            $slot = $request->getSlot();
            $this->lockSlot($slot);
            $this->lockRequest($request);
            if (!$request->isPending()) {
                throw new FreePostConflictException(FreePostConflictException::CANCELLATION_DECIDED, 'Cette demande a déjà été traitée.');
            }
            $this->assertCancellable($slot); // before any change, even in memory
            $request->accept($manager, $reopenRoom, $comment, Clock::get()->now());

            return $this->cancelReservationLocked($slot, $manager, $reopenRoom, $request->getReason(), $request);
        });

        $this->afterCancellation($request->getSlot(), $manager, $cancelled);
        $this->dispatch($cancelled['mission'] ?? $request->getMission(), MissionChangeType::ROOM_CANCELLATION_DECIDED, $manager, $this->messagePayload($request, $manager));

        return $request;
    }

    /**
     * A manager cancels the reservation directly (a pending request, if any, is accepted with it).
     */
    public function cancelByManager(ReleasedOperatingRoomSlot $slot, User $manager, string $reason, bool $reopenRoom): ReleasedOperatingRoomSlot
    {
        $reason = self::requiredText($reason, 'Le motif de l\'annulation est obligatoire.');
        $pendingRequest = null;
        $cancelled = $this->transactional(function () use ($slot, $manager, $reason, $reopenRoom, &$pendingRequest): ?array {
            $this->lockSlot($slot);
            $this->assertCancellable($slot); // before any change, even in memory
            $pendingRequest = $this->findPendingForSlot($slot);
            if ($pendingRequest !== null) {
                $this->lockRequest($pendingRequest);
                $pendingRequest->accept($manager, $reopenRoom, $reason, Clock::get()->now());
            }

            return $this->cancelReservationLocked($slot, $manager, $reopenRoom, $reason, $pendingRequest);
        });

        $this->afterCancellation($slot, $manager, $cancelled);
        if ($pendingRequest !== null) {
            $this->dispatch($cancelled['mission'] ?? $pendingRequest->getMission(), MissionChangeType::ROOM_CANCELLATION_DECIDED, $manager, $this->messagePayload($pendingRequest, $manager));
        }

        return $slot;
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Under the slot lock (and the request's): the mission cancelled by the existing workflow when
     * still OPEN/ASSIGNED (already CANCELLED elsewhere: the room is only given its fate), the room
     * reopened or withdrawn, the whole traced. Refused before any write when the mission started.
     *
     * @return array{mission: ?Mission, cancelPayload: ?array<string, mixed>, reopened: bool}
     */
    private function cancelReservationLocked(ReleasedOperatingRoomSlot $slot, User $manager, bool $reopenRoom, string $reason, ?RoomReservationCancellationRequest $request): array
    {
        $this->assertCancellable($slot);
        $taker = $slot->getClaimedBy();
        $mission = $slot->getTakeoverMission();
        $cancelPayload = null;

        if ($mission !== null) {
            if (in_array($mission->getStatus(), self::CANCELLABLE_STATUSES, true)) {
                $fromInstrumentist = $mission->getInstrumentist();
                $label = sprintf('Réservation de salle annulée (%s)', $reason);
                $this->postDeploy->cancel($mission, $manager, reason: $label, notify: false);
                $cancelPayload = [
                    'reason'                => $label,
                    'roomSlotId'            => $slot->getId(),
                    'fromInstrumentistId'   => $fromInstrumentist?->getId(),
                    'fromInstrumentistName' => $fromInstrumentist !== null ? self::displayName($fromInstrumentist) : null,
                    'actorId'               => $manager->getId(),
                    'actorName'             => self::displayName($manager),
                ];
            }
        }

        $payload = $this->payload($slot, $request, $manager) + [
            'reason'              => $reason,
            'reopenRoom'          => $reopenRoom,
            'previousTakenById'   => $taker?->getId(),
            'previousTakenByName' => $taker?->getDrName(),
            'takeoverMissionId'   => $mission?->getId(),
            'missionWasCancelled' => $cancelPayload !== null,
        ];
        if ($reopenRoom) {
            $slot->markAvailableAgain();
        } else {
            $slot->markWithdrawnAfterCancellation(Clock::get()->now());
        }
        if ($mission !== null) {
            $this->audit->record($mission, $manager, AuditEventType::ROOM_SLOT_RESERVATION_CANCELLED, $payload);
        } else {
            $this->audit->recordGlobal($manager, AuditEventType::ROOM_SLOT_RESERVATION_CANCELLED, $payload);
        }
        $this->em->flush();

        return ['mission' => $mission, 'cancelPayload' => $cancelPayload, 'reopened' => $reopenRoom];
    }

    /**
     * After commit: the instrumentist told through the existing CANCELLED pipeline; a reopened date
     * re-synchronised with its post (an inactive post, or a rule that no longer produces the date,
     * withdraws it again — never a room left offered that the post does not plan).
     *
     * @param array{mission: ?Mission, cancelPayload: ?array<string, mixed>, reopened: bool}|null $cancelled
     */
    private function afterCancellation(ReleasedOperatingRoomSlot $slot, User $manager, ?array $cancelled): void
    {
        if ($cancelled === null) {
            return;
        }
        if ($cancelled['cancelPayload'] !== null && $cancelled['mission'] !== null) {
            $this->dispatch($cancelled['mission'], MissionChangeType::CANCELLED, $manager, $cancelled['cancelPayload']);
        }
        if ($cancelled['reopened'] && $slot->getFreePost() !== null) {
            try {
                $this->freePosts->materialize($slot->getFreePost());
            } catch (\Throwable $e) {
                // the daily materialisation reconciles it anyway (idempotent)
                $this->logger->error('FreePostReservation: re-synchronisation after cancellation failed', ['slotId' => $slot->getId(), 'error' => $e->getMessage()]);
            }
        }
    }

    /** @param array<string, mixed> $payload */
    private function dispatch(?Mission $mission, MissionChangeType $type, User $actor, array $payload): void
    {
        if ($mission === null || $mission->getId() === null) {
            return;
        }
        try {
            $this->bus->dispatch(new MissionLifecycleChangedMessage(
                missionId: $mission->getId(),
                changeType: $type,
                actorId: $actor->getId(),
                payload: $payload,
                occurredAt: Clock::get()->now(),
            ));
        } catch (\Throwable $e) {
            // committed already: a lost notification must never turn a done decision into an error
            $this->logger->error('FreePostReservation: notification dispatch failed', ['missionId' => $mission->getId(), 'type' => $type->value, 'error' => $e->getMessage()]);
        }
    }

    /** @return array<string, mixed> */
    private function payload(ReleasedOperatingRoomSlot $slot, ?RoomReservationCancellationRequest $request, User $actor): array
    {
        $post = $slot->getFreePost();

        return [
            'roomSlotId'       => $slot->getId(),
            'source'           => $slot->getSource()->value,
            'freePostId'       => $post?->getId(),
            'freePostTitle'    => $post?->getTitle(),
            'occurrenceDate'   => $slot->getOccurrenceDate()->format('Y-m-d'),
            'period'           => $slot->getPeriod()->value,
            'startTime'        => $slot->getStartTime()?->format('H:i'),
            'endTime'          => $slot->getEndTime()?->format('H:i'),
            'siteId'           => $slot->getSite()?->getId(),
            'siteName'         => $slot->getSite()?->getName(),
            'requestId'        => $request?->getId(),
            'requestReason'    => $request?->getReason(),
            'requestedById'    => $request?->getRequestedBy()->getId(),
            'requestedByName'  => $request?->getRequestedBy()->getDrName(),
            'decision'         => $request?->getStatus()->value,
            'decisionComment'  => $request?->getDecisionComment(),
            'actorId'          => $actor->getId(),
            'actorName'        => self::displayName($actor),
        ];
    }

    /** @return array<string, mixed> */
    private function messagePayload(RoomReservationCancellationRequest $request, User $actor): array
    {
        $slot = $request->getSlot();

        return [
            'requestId'       => $request->getId(),
            'roomSlotId'      => $slot->getId(),
            'freePostTitle'   => $slot->getFreePost()?->getTitle(),
            'occurrenceDate'  => $slot->getOccurrenceDate()->format('Y-m-d'),
            'requestReason'   => $request->getReason(),
            'requestedById'   => $request->getRequestedBy()->getId(),
            'requestedByName' => $request->getRequestedBy()->getDrName(),
            'decision'        => $request->getStatus()->value,
            'decisionComment' => $request->getDecisionComment(),
            'reopenRoom'      => $request->getReopenRoom(),
            'actorId'         => $actor->getId(),
            'actorName'       => self::displayName($actor),
        ];
    }

    // Read through this service's own EntityManager (never a repository service bound to another one).
    private function findPendingForSlot(ReleasedOperatingRoomSlot $slot): ?RoomReservationCancellationRequest
    {
        return $this->em->createQueryBuilder()
            ->select('r')->from(RoomReservationCancellationRequest::class, 'r')
            ->where('r.slot = :slot')->andWhere('r.status = :pending')
            ->setParameter('slot', $slot)->setParameter('pending', RoomCancellationRequestStatus::PENDING)
            ->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    private function findLatestForReservation(ReleasedOperatingRoomSlot $slot): ?RoomReservationCancellationRequest
    {
        if ($slot->getTakeoverMission() === null) {
            return null;
        }

        return $this->em->createQueryBuilder()
            ->select('r')->from(RoomReservationCancellationRequest::class, 'r')
            ->where('r.slot = :slot')->andWhere('r.mission = :mission')
            ->setParameter('slot', $slot)->setParameter('mission', $slot->getTakeoverMission())
            ->orderBy('r.id', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /** Every refusal of a cancellation, read under the slot lock (the mission locked and re-read). */
    private function assertCancellable(ReleasedOperatingRoomSlot $slot): void
    {
        if ($slot->getStatus() !== ReleasedRoomSlotStatus::CLAIMED) {
            throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette salle n\'est plus réservée.');
        }
        if ($slot->getOccurrenceDate() < new \DateTimeImmutable('today')) {
            throw new FreePostConflictException(FreePostConflictException::OCCURRENCE_PAST, 'Cette date est passée : la réservation ne peut plus être annulée.');
        }
        $mission = $slot->getTakeoverMission();
        if ($mission !== null) {
            $status = $this->lockMission($mission)->getStatus();
            if (!in_array($status, self::CANCELLABLE_STATUSES, true) && $status !== MissionStatus::CANCELLED) {
                throw new FreePostConflictException(FreePostConflictException::MISSION_STARTED, 'La mission de cette salle a déjà commencé : la réservation ne peut plus être annulée.');
            }
        }
    }

    private function lockSlot(ReleasedOperatingRoomSlot $slot): void
    {
        if (!$slot->isFreePostOccurrence()) {
            throw new FreePostConflictException(FreePostConflictException::INVALID_TRANSITION, 'Cette salle n\'est pas une date de poste libre.');
        }
        $this->em->lock($slot, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($slot);
    }

    private function lockRequest(RoomReservationCancellationRequest $request): void
    {
        $this->em->lock($request, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($request);
    }

    private function lockMission(Mission $mission): Mission
    {
        $this->em->lock($mission, LockMode::PESSIMISTIC_WRITE);
        $this->em->refresh($mission);

        return $mission;
    }

    /**
     * Plain connection-level transaction (a 409 is an ordinary business answer: the EntityManager
     * must stay open — same as ReleasedRoomSlotTakeoverService). Every refusal is raised before the
     * first write, so a connection rollback suffices.
     *
     * @template T
     * @param callable(): T $work
     * @return T
     */
    private function transactional(callable $work): mixed
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $result = $work();
            $connection->commit();

            return $result;
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
    }

    private static function requiredText(string $text, string $message): string
    {
        $text = trim($text);
        if ($text === '') {
            throw new UnprocessableEntityHttpException($message);
        }
        if (mb_strlen($text) > self::REASON_MAX) {
            throw new UnprocessableEntityHttpException(sprintf('Le motif ne peut pas dépasser %d caractères.', self::REASON_MAX));
        }

        return $text;
    }

    private static function optionalText(?string $text): ?string
    {
        $text = $text !== null ? trim($text) : null;
        if ($text !== null && mb_strlen($text) > self::REASON_MAX) {
            throw new UnprocessableEntityHttpException(sprintf('Le commentaire ne peut pas dépasser %d caractères.', self::REASON_MAX));
        }

        return $text === '' ? null : $text;
    }

    private static function displayName(User $user): string
    {
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));

        return $name !== '' ? $name : ($user->getEmail() ?? '');
    }
}
