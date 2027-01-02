<?php

namespace App\Controller\Api;

use App\Entity\FreeSchedulePost;
use App\Entity\ReleasedOperatingRoomSlot;
use App\Entity\User;
use App\Enum\FreePostStatus;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Enum\ReleasedRoomSlotStatus;
use App\Enum\ShiftPeriod;
use App\Repository\FreeSchedulePostRepository;
use App\Security\Voter\PlanningVoter;
use App\Entity\SurgeonSchedulePost;
use App\Message\FreePostPublishedMessage;
use App\Service\FreePostConversionService;
use App\Service\FreePostPreassignmentService;
use App\Service\FreeSchedulePostService;
use App\Service\RecurrenceWeekPatternClassifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * D-194 (Batch 02) — postes libres récurrents, côté manager (PlanningVoter::PLANNING_MANAGE, comme
 * les postes nominatifs). Orchestrateur seulement (R-09) : toute écriture passe par
 * FreeSchedulePostService. Chaque transition a son endpoint (deactivate / reactivate, withdraw /
 * restore d'une occurrence) ; le PATCH ne touche jamais le statut.
 */
class FreeSchedulePostController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FreeSchedulePostRepository $posts,
        private readonly FreeSchedulePostService $service,
        private readonly FreePostConversionService $conversion,
        private readonly FreePostPreassignmentService $preassignments,
        private readonly MessageBusInterface $bus,
    ) {}

    #[Route('/api/planning/free-posts', name: 'api_planning_free_posts_list', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $siteId = $request->query->getInt('siteId', 0) ?: null;
        $rawStatus = $request->query->getString('status', '');
        $status = $rawStatus !== '' ? (FreePostStatus::tryFrom($rawStatus) ?? throw new BadRequestHttpException('status invalide (ACTIVE ou INACTIVE).')) : null;

        $posts = $this->posts->search($siteId, $status);
        $counters = $this->service->counters($posts);

        return $this->json([
            'items'      => array_map(fn (FreeSchedulePost $p) => $this->serialize($p, $counters[(int) $p->getId()] ?? null), $posts),
            'horizonEnd' => FreeSchedulePostService::horizonEnd()->format('Y-m-d'),
        ]);
    }

    #[Route('/api/planning/free-posts', name: 'api_planning_free_posts_create', methods: ['POST'])]
    public function create(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $post = $this->service->create($this->parseInput($request, requireAll: true), $currentUser);
        $this->announce($post);

        return $this->json($this->serialize($post), 201);
    }

    /**
     * The form's preview (writes nothing): next occurrences, suggested title, site's default hours,
     * horizon, and for an existing post (postId) the impact of saving on its materialized dates.
     */
    #[Route('/api/planning/free-posts/preview', name: 'api_planning_free_posts_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = $this->decode($request);
        $post = isset($data['postId']) && is_numeric($data['postId']) ? $this->findPost((int) $data['postId']) : null;
        $input = [
            'recurrence' => $this->parseRecurrence(is_array($data['recurrence'] ?? null) ? $data['recurrence'] : []),
            'startDate'  => $this->parseDate($data['startDate'] ?? null, 'startDate'),
            'endDate'    => isset($data['endDate']) && $data['endDate'] !== '' ? $this->parseDate($data['endDate'], 'endDate') : null,
        ];
        if (isset($data['siteId']) && is_numeric($data['siteId'])) {
            $input['siteId'] = (int) $data['siteId'];
        }
        if (isset($data['period'])) {
            $input['period'] = ShiftPeriod::tryFrom((string) $data['period']) ?? throw new BadRequestHttpException('period invalide.');
        }
        if (isset($data['startTime'], $data['endTime']) && $data['startTime'] !== '' && $data['endTime'] !== '') {
            $input['startTime'] = $this->parseTime($data['startTime'], 'startTime');
            $input['endTime'] = $this->parseTime($data['endTime'], 'endTime');
        }

        return $this->json($this->service->preview($input, $post));
    }

    #[Route('/api/planning/free-posts/{id}', name: 'api_planning_free_post_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        return $this->json($this->serialize($this->findPost($id)));
    }

    #[Route('/api/planning/free-posts/{id}', name: 'api_planning_free_post_update', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = $this->decode($request);
        if (array_key_exists('status', $data) || array_key_exists('active', $data)) {
            throw new BadRequestHttpException('Le statut d\'un poste libre change par /deactivate ou /reactivate, jamais par PATCH.');
        }
        $result = $this->service->update($this->findPost($id), $this->parseInput($request, requireAll: false), $currentUser);

        return $this->json($this->serialize($result['post']) + ['impact' => $result['impact']]);
    }

    #[Route('/api/planning/free-posts/{id}/deactivate', name: 'api_planning_free_post_deactivate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function deactivate(int $id, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $post = $this->findPost($id);
        $impact = $this->service->deactivate($post, $currentUser);

        return $this->json($this->serialize($post) + ['impact' => $impact]);
    }

    #[Route('/api/planning/free-posts/{id}/reactivate', name: 'api_planning_free_post_reactivate', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function reactivate(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $post = $this->findPost($id);
        $impact = $this->service->reactivate($post);
        $this->announce($post);

        return $this->json($this->serialize($post) + ['impact' => $impact]);
    }

    /** Materialized occurrences of the post (every status), default: today → end of the horizon. */
    #[Route('/api/planning/free-posts/{id}/occurrences', name: 'api_planning_free_post_occurrences', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function occurrences(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $post = $this->findPost($id);
        $from = $request->query->getString('from', '') !== '' ? $this->parseDate($request->query->getString('from'), 'from') : FreeSchedulePostService::today();
        $to = $request->query->getString('to', '') !== '' ? $this->parseDate($request->query->getString('to'), 'to') : FreeSchedulePostService::horizonEnd();
        if ($to < $from || $from->diff($to)->days > 400) {
            throw new BadRequestHttpException('Période invalide (au plus 400 jours).');
        }

        $occupied = $this->service->occupiedDates($post);

        $slots = $this->service->occurrences($post, $from, $to);
        $preassigned = $this->preassignments->bySlot($slots);

        return $this->json([
            'items'      => array_map(fn (ReleasedOperatingRoomSlot $s) => $this->serializeOccurrence($s, $occupied, $preassigned), $slots),
            'horizonEnd' => FreeSchedulePostService::horizonEnd()->format('Y-m-d'),
        ]);
    }

    #[Route('/api/planning/free-post-occurrences/{slotId}/withdraw', name: 'api_planning_free_post_occurrence_withdraw', methods: ['POST'], requirements: ['slotId' => '\d+'])]
    public function withdraw(int $slotId, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        return $this->json($this->serializeOccurrence($this->service->withdrawOccurrence($this->findOccurrence($slotId), $currentUser)));
    }

    #[Route('/api/planning/free-post-occurrences/{slotId}/restore', name: 'api_planning_free_post_occurrence_restore', methods: ['POST'], requirements: ['slotId' => '\d+'])]
    public function restore(int $slotId, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        return $this->json($this->serializeOccurrence($this->service->restoreOccurrence($this->findOccurrence($slotId), $currentUser)));
    }

    #[Route('/api/planning/free-post-occurrences/{slotId}/schedule', name: 'api_planning_free_post_occurrence_schedule', methods: ['PATCH'], requirements: ['slotId' => '\d+'])]
    public function schedule(int $slotId, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = $this->decode($request);
        $slot = $this->service->rescheduleOccurrence(
            $this->findOccurrence($slotId),
            $this->parseTime($data['startTime'] ?? null, 'startTime'),
            $this->parseTime($data['endTime'] ?? null, 'endTime'),
            $currentUser,
        );

        return $this->json($this->serializeOccurrence($slot));
    }

    /** Lot 02b — what converting a nominative post into a free post from `effectiveDate` would do (writes nothing). */
    #[Route('/api/planning/surgeon-posts/{id}/convert-to-free-post/preview', name: 'api_planning_surgeon_post_conversion_preview', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function conversionPreview(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        return $this->json($this->conversion->preview($this->findSurgeonPost($id), $this->parseDate($request->query->getString('effectiveDate'), 'effectiveDate')));
    }

    #[Route('/api/planning/surgeon-posts/{id}/convert-to-free-post', name: 'api_planning_surgeon_post_convert', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function convert(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = $this->decode($request);
        $post = $this->conversion->convert(
            $this->findSurgeonPost($id),
            $this->parseDate($data['effectiveDate'] ?? null, 'effectiveDate'),
            is_string($data['fingerprint'] ?? null) ? $data['fingerprint'] : throw new BadRequestHttpException('fingerprint est requis : relisez l\'aperçu.'),
            is_string($data['title'] ?? null) ? $data['title'] : null,
            $currentUser,
        );
        // A conversion tells nobody (ADR D-194, batch 02b): the dates simply become available.

        return $this->json($this->serialize($post), 201);
    }

    /** D-13 — tells the surgeons of the site, once saved (asynchronous, per site setting). */
    private function announce(FreeSchedulePost $post): void
    {
        $this->bus->dispatch(new FreePostPublishedMessage((int) $post->getId(), bin2hex(random_bytes(16))));
    }

    // ── Private ───────────────────────────────────────────────────────────────

    private function findPost(int $id): FreeSchedulePost
    {
        return $this->posts->find($id) ?? throw $this->createNotFoundException('Poste libre introuvable.');
    }

    private function findSurgeonPost(int $id): SurgeonSchedulePost
    {
        return $this->em->find(SurgeonSchedulePost::class, $id) ?? throw $this->createNotFoundException('Poste introuvable.');
    }

    private function findOccurrence(int $slotId): ReleasedOperatingRoomSlot
    {
        $slot = $this->em->find(ReleasedOperatingRoomSlot::class, $slotId);
        if ($slot === null || !$slot->isFreePostOccurrence()) {
            throw $this->createNotFoundException('Occurrence de poste libre introuvable.');
        }

        return $slot;
    }

    /** @return array<string, mixed> */
    private function decode(Request $request): array
    {
        $data = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($data)) {
            throw new BadRequestHttpException('Corps JSON invalide.');
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function parseInput(Request $request, bool $requireAll): array
    {
        $data = $this->decode($request);
        $input = [];

        if ($requireAll || array_key_exists('title', $data)) {
            $input['title'] = $data['title'] ?? '';
        }
        if ($requireAll || isset($data['siteId'])) {
            if (!isset($data['siteId']) || !is_numeric($data['siteId'])) {
                throw new BadRequestHttpException('siteId est requis.');
            }
            $input['siteId'] = (int) $data['siteId'];
        }
        if ($requireAll || isset($data['period'])) {
            $input['period'] = ShiftPeriod::tryFrom((string) ($data['period'] ?? ''))
                ?? throw new BadRequestHttpException('period est requis (MATIN, APRES_MIDI ou JOURNEE).');
        }
        foreach (['startTime', 'endTime'] as $field) {
            if (array_key_exists($field, $data)) {
                $input[$field] = $data[$field] !== null && $data[$field] !== '' ? $this->parseTime($data[$field], $field) : null;
            }
        }
        if ($requireAll || isset($data['startDate'])) {
            $input['startDate'] = $this->parseDate($data['startDate'] ?? null, 'startDate');
        }
        if (array_key_exists('endDate', $data)) {
            $input['endDate'] = $data['endDate'] !== null && $data['endDate'] !== '' ? $this->parseDate($data['endDate'], 'endDate') : null;
        }
        if (array_key_exists('releaseLeadDays', $data)) {
            $input['releaseLeadDays'] = $data['releaseLeadDays'];
        }
        if ($requireAll || isset($data['recurrence'])) {
            $input['recurrence'] = $this->parseRecurrence(is_array($data['recurrence'] ?? null) ? $data['recurrence'] : []);
        }

        return $input;
    }

    /** Same parsing as the nominative posts (the validation itself is RecurrenceRuleBuilder's). */
    private function parseRecurrence(array $data): array
    {
        $recurrence = [];
        $frequency = RecurrenceFrequency::tryFrom((string) ($data['frequency'] ?? ''));
        if ($frequency !== null) {
            $recurrence['frequency'] = $frequency;
        } elseif (isset($data['frequency'])) {
            throw new BadRequestHttpException('recurrence.frequency invalide.');
        }
        if (isset($data['interval'])) {
            $recurrence['interval'] = (int) $data['interval'];
        }
        if (isset($data['weekdays']) && is_array($data['weekdays'])) {
            $recurrence['weekdays'] = array_map('intval', $data['weekdays']);
        }
        if (isset($data['anchorDate'])) {
            $recurrence['anchorDate'] = $this->parseDate($data['anchorDate'], 'recurrence.anchorDate');
        }
        if (isset($data['monthWeeks']) && is_array($data['monthWeeks'])) {
            $recurrence['monthWeeks'] = array_map('intval', $data['monthWeeks']);
        }
        if (array_key_exists('weekPattern', $data) && $data['weekPattern'] !== null) {
            $recurrence['weekPattern'] = RecurrenceWeekPattern::tryFrom((string) $data['weekPattern'])
                ?? throw new BadRequestHttpException('recurrence.weekPattern invalide (EVERY_WEEK ou ALTERNATING).');
        }

        return $recurrence;
    }

    private function parseDate(mixed $value, string $field): \DateTimeImmutable
    {
        if (!is_string($value) || ($date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value)) === false || $date->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException(sprintf('%s doit être une date valide (YYYY-MM-DD).', $field));
        }

        return $date;
    }

    private function parseTime(mixed $value, string $field): \DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1) {
            throw new BadRequestHttpException(sprintf('%s doit être une heure valide (HH:MM).', $field));
        }

        return new \DateTimeImmutable('1970-01-01 ' . $value);
    }

    /**
     * @param array{available: int, reserved: int, withdrawn: int, nextAvailable: ?string}|null $counters
     * @return array<string, mixed>
     */
    private function serialize(FreeSchedulePost $post, ?array $counters = null): array
    {
        $rule = $post->getRecurrence();
        $counters ??= $this->service->counters([$post])[(int) $post->getId()] ?? null;
        $creator = $post->getCreatedBy();

        return [
            'id'        => $post->getId(),
            'title'     => $post->getTitle(),
            'site'      => ['id' => $post->getSite()?->getId(), 'name' => $post->getSite()?->getName()],
            'type'      => $post->getType()->value,
            'period'    => $post->getPeriod()->value,
            'startTime' => $post->getStartTime()->format('H:i'),
            'endTime'   => $post->getEndTime()->format('H:i'),
            'startDate' => $post->getStartDate()->format('Y-m-d'),
            'endDate'   => $post->getEndDate()?->format('Y-m-d'),
            'status'    => $post->getStatus()->value,
            'releaseLeadDays' => $post->getReleaseLeadDays(),
            'recurrence' => [
                'frequency'            => $rule->getFrequency()->value,
                'interval'             => $rule->getInterval(),
                'weekdays'             => $rule->getWeekdays(),
                'anchorDate'           => $rule->getAnchorDate()->format('Y-m-d'),
                'monthWeeks'           => $rule->getMonthWeeks(),
                'weekPattern'          => $rule->getWeekPattern()?->value,
                'effectiveWeekPattern' => $rule->effectiveWeekPattern()?->value,
                'effectiveAnchorDate'  => RecurrenceWeekPatternClassifier::effectiveAnchor($rule)->format('Y-m-d'),
                'effectiveInterval'    => RecurrenceWeekPatternClassifier::effectiveInterval($rule),
                'referenceDate'        => $rule->effectiveWeekPattern() === RecurrenceWeekPattern::ALTERNATING ? $rule->getAnchorDate()->format('Y-m-d') : null,
            ],
            'counters'   => $counters ?? ['available' => 0, 'reserved' => 0, 'withdrawn' => 0, 'nextAvailable' => null],
            'horizonEnd' => FreeSchedulePostService::horizonEnd()->format('Y-m-d'),
            'createdAt'  => $post->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'createdBy'  => $creator !== null ? ['id' => $creator->getId(), 'name' => trim(($creator->getFirstname() ?? '') . ' ' . ($creator->getLastname() ?? '')) ?: $creator->getEmail()] : null,
            'convertedFrom'  => $post->getConvertedFromPost() !== null ? ['postId' => $post->getConvertedFromPost()->getId(), 'surgeonName' => $post->getConvertedFromPost()->getSurgeon()?->getDrName()] : null,
            'allowedActions' => $this->service->allowedActions($post),
        ];
    }

    /**
     * @param array<string, ?\App\Entity\Mission>|null $occupied dates of a converted post still used (lot 02b)
     * @param array<int, \App\Entity\FreePostPreassignment>|null $preassigned by date id (lot 04)
     * @return array<string, mixed>
     */
    private function serializeOccurrence(ReleasedOperatingRoomSlot $slot, ?array $occupied = null, ?array $preassigned = null): array
    {
        $preassignment = ($preassigned ?? $this->preassignments->bySlot([$slot]))[(int) $slot->getId()] ?? null;
        $occupied ??= $slot->getFreePost() !== null ? $this->service->occupiedDates($slot->getFreePost()) : [];
        $date = $slot->getOccurrenceDate()->format('Y-m-d');
        $kept = $slot->getStatus() === ReleasedRoomSlotStatus::WITHDRAWN && array_key_exists($date, $occupied);
        $actions = $this->service->occurrenceAllowedActions($slot);
        $actions['restore'] = $actions['restore'] && !$kept;

        $claimedBy = $slot->getClaimedBy();
        $mission = $slot->getTakeoverMission();

        return [
            'id'              => $slot->getId(),
            'occurrenceDate'  => $slot->getOccurrenceDate()->format('Y-m-d'),
            'period'          => $slot->getPeriod()->value,
            'startTime'       => $slot->getStartTime()?->format('H:i'),
            'endTime'         => $slot->getEndTime()?->format('H:i'),
            'status'          => $slot->getStatus()->value,
            'withdrawnReason' => $slot->getWithdrawnReason()?->value,
            'reservedBy'      => $claimedBy !== null ? ['id' => $claimedBy->getId(), 'name' => $claimedBy->getDrName()] : null,
            'reservedAt'      => $slot->getClaimedAt()?->format(\DateTimeInterface::ATOM),
            'mission'         => $mission !== null ? ['id' => $mission->getId(), 'status' => $mission->getStatus()->value] : null,
            // Lot 02b — the room is still used by what was published before the conversion: never offered again.
            'occupiedBy'      => $kept ? ['mission' => $occupied[$date] !== null ? FreePostConversionService::mission($occupied[$date]) : null] : null,
            // Lot 04 — the latest line of this date, whatever its state; only a live one can be released.
            'preassignment'   => $preassignment !== null ? FreePostPreassignmentController::summary($preassignment) : null,
            'allowedActions'  => $actions + ['releaseInstrumentist' => $preassignment?->getStatus()->isLive() ?? false],
        ];
    }
}
