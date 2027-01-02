<?php

namespace App\Controller\Api;

use App\Entity\FreePostPreassignment;
use App\Entity\FreeSchedulePost;
use App\Entity\User;
use App\Enum\PreassignmentStatus;
use App\Security\Voter\FreePostPreassignmentVoter;
use App\Security\Voter\PlanningVoter;
use App\Service\FreePostPreassignmentService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/** D-194 (lots 04 et 05) — préaffectations sur les dates d'un poste libre. Contrat : docs/api.md. */
final class FreePostPreassignmentController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly FreePostPreassignmentService $service,
    ) {
    }

    #[Route('/api/planning/free-posts/{id}/preassignment-candidates', name: 'api_planning_preassignment_candidates', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function candidates(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        return $this->json($this->service->candidates($this->post($id)));
    }

    #[Route('/api/planning/free-posts/{id}/preassignment-offers', name: 'api_planning_preassignment_offer', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function offer(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = $this->decode($request);
        if (!is_int($data['instrumentistId'] ?? null)) {
            throw new BadRequestHttpException('instrumentistId est requis.');
        }
        $result = $this->service->offer($this->post($id), $data['instrumentistId'], self::ids($data['occurrenceIds'] ?? null, 'occurrenceIds'), $currentUser);

        return $this->json(['offered' => array_map([self::class, 'summary'], $result['offered']), 'skipped' => $result['skipped']], 201);
    }

    #[Route('/api/planning/free-post-preassignments/{id}/release', name: 'api_planning_preassignment_release', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function release(int $id, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $row = $this->row($id);
        $this->service->releaseByManager($row, $currentUser);

        return $this->json(self::summary($row));
    }

    #[Route('/api/me/free-post-preassignments', name: 'api_me_preassignments', methods: ['GET'])]
    public function mine(#[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(FreePostPreassignmentVoter::VIEW_OWN);

        return $this->json(['items' => array_map(function (FreePostPreassignment $p): array {
            $slot = $p->getOccurrence();

            return self::summary($p) + [
                'offerRef'       => $p->getOfferRef(),
                'title'          => $slot->getFreePost()?->getTitle(),
                'site'           => ['id' => $slot->getSite()?->getId(), 'name' => $slot->getSite()?->getName()],
                'date'           => $slot->getOccurrenceDate()->format('Y-m-d'),
                'startTime'      => $slot->getStartTime()?->format('H:i'),
                'endTime'        => $slot->getEndTime()?->format('H:i'),
                'withdrawUntil'  => FreePostPreassignmentService::withdrawUntil($slot)->format('Y-m-d'),
                'allowedActions' => ['answer' => $p->getStatus() === PreassignmentStatus::PENDING, 'withdraw' => $this->service->canWithdraw($p)],
            ];
        }, $this->service->forInstrumentist($currentUser))]);
    }

    #[Route('/api/me/free-post-preassignments/accept', name: 'api_me_preassignments_accept', methods: ['POST'])]
    public function accept(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        return $this->json($this->service->answer($this->own($request), true, $currentUser));
    }

    #[Route('/api/me/free-post-preassignments/refuse', name: 'api_me_preassignments_refuse', methods: ['POST'])]
    public function refuse(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        return $this->json($this->service->answer($this->own($request), false, $currentUser));
    }

    #[Route('/api/me/free-post-preassignments/{id}/withdraw', name: 'api_me_preassignment_withdraw', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function withdraw(int $id, #[CurrentUser] User $currentUser): JsonResponse
    {
        $row = $this->row($id);
        $this->denyAccessUnlessGranted(FreePostPreassignmentVoter::RESPOND, $row);
        $this->service->withdraw($row, $currentUser);

        return $this->json(self::summary($row));
    }

    /** @return array<string, mixed> */
    public static function summary(FreePostPreassignment $p): array
    {
        $who = $p->getInstrumentist();

        return [
            'id'            => $p->getId(),
            'occurrenceId'  => $p->getOccurrence()->getId(),
            'status'        => $p->getStatus()->value,
            'instrumentist' => ['id' => $who->getId(), 'name' => trim(($who->getFirstname() ?? '') . ' ' . ($who->getLastname() ?? '')) ?: $who->getEmail()],
            'respondBy'     => $p->getRespondBy()->format(\DateTimeInterface::ATOM),
            'releaseOn'     => $p->getReleaseOn()->format('Y-m-d'),
            'missionId'     => $p->getMission()?->getId(),
        ];
    }

    /** @return list<FreePostPreassignment> */
    private function own(Request $request): array
    {
        $this->denyAccessUnlessGranted(FreePostPreassignmentVoter::VIEW_OWN);
        $rows = array_map(fn (int $id) => $this->row($id), self::ids($this->decode($request)['ids'] ?? null, 'ids'));
        foreach ($rows as $row) {
            $this->denyAccessUnlessGranted(FreePostPreassignmentVoter::RESPOND, $row);
        }

        return $rows;
    }

    private function post(int $id): FreeSchedulePost
    {
        return $this->em->find(FreeSchedulePost::class, $id) ?? throw $this->createNotFoundException('Poste libre introuvable.');
    }

    private function row(int $id): FreePostPreassignment
    {
        return $this->em->find(FreePostPreassignment::class, $id) ?? throw $this->createNotFoundException('Préaffectation introuvable.');
    }

    /** @return array<string, mixed> */
    private function decode(Request $request): array
    {
        $data = json_decode($request->getContent() ?: '{}', true);

        return is_array($data) ? $data : throw new BadRequestHttpException('Corps JSON invalide.');
    }

    /** @return list<int> */
    private static function ids(mixed $value, string $field): array
    {
        if (!is_array($value) || $value === [] || count($value) > 200 || array_filter($value, static fn ($v) => !is_int($v) || $v < 1) !== []) {
            throw new BadRequestHttpException(sprintf('%s doit être une liste d\'identifiants.', $field));
        }

        return array_values(array_unique($value));
    }
}
