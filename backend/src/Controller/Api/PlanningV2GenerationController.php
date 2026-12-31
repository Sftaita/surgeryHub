<?php

namespace App\Controller\Api;

use App\Dto\ProposedSlot;
use App\Dto\Request\Response\DeployResponse;
use App\Dto\Request\Response\DraftReopenResponse;
use App\Dto\Request\Response\DraftUpdateResponse;
use App\Dto\Request\Response\DraftVersionSummaryResponse;
use App\Dto\Request\Response\GeneratedPlanningResponse;
use App\Dto\Request\Response\PreviewLineResponse;
use App\Dto\Request\Response\PreviewResponse;
use App\Dto\Request\Response\PreviewSummaryResponse;
use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningVersion;
use App\Entity\User;
use App\Enum\EligibilityEnforcementPolicy;
use App\Enum\PlanningVersionStatus;
use App\Exception\PlanningDraftAlreadyExistsException;
use App\Exception\MultiRoomConfirmationRequiredException;
use App\Exception\PlanningDraftConflictException;
use App\Security\Voter\PlanningVoter;
use App\Service\MissionConflictWaiverService;
use App\Service\MissionEligibilityService;
use App\Service\PlanningConstructionService;
use App\Service\PlanningDeploymentService;
use App\Service\PlanningDraftService;
use App\Service\PlanningGeneratorServiceV2;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Exposes PlanningGeneratorServiceV2 (built Batch 2, never wired to HTTP until now —
 * the single most important finding of the Batch 8 architecture freeze) through its
 * own dedicated routes, entirely parallel to V1's /api/planning/preview|generate and
 * PlanningDeployController. No V1 code touched. No feature flag/cutover wiring here —
 * these routes simply exist; nothing routes V1 traffic to them.
 *
 * Deploy reuses PlanningDeploymentService unchanged — V2-generated missions are
 * structurally identical Mission/PlanningVersion rows, so the existing deploy/PDF/diff
 * pipeline already works on them with zero changes (confirmed Batch 8 §D).
 */
class PlanningV2GenerationController extends AbstractController
{
    public function __construct(
        private readonly PlanningGeneratorServiceV2 $generator,
        private readonly PlanningDeploymentService $deploymentService,
        private readonly EntityManagerInterface $em,
        private readonly MissionEligibilityService $eligibilityService,
        private readonly PlanningDraftService $draftService,
        private readonly MissionConflictWaiverService $conflictWaiver,
        private readonly PlanningConstructionService $construction,
    ) {}

    #[Route('/api/planning/v2/preview', name: 'api_planning_v2_preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        [$siteId, $siteGroupId, $month] = $this->parseTargetAndMonth($request);

        // D-198 — optional `adjustments`: the preview as the manager is composing it (nothing written).
        $composed       = $this->compose($request, $month, $siteId, $siteGroupId);
        $previewVersion = $this->generator->computePreviewVersion($month, $siteId, $siteGroupId);

        $response = new PreviewResponse(
            lines: array_map(PreviewLineResponse::fromLine(...), $composed['lines']),
            summary: PreviewSummaryResponse::fromLines($composed['lines']),
            previewVersion: $previewVersion,
            generatedAt: (new \DateTimeImmutable())->format(\DateTimeInterface::RFC3339),
            unresolvedAdjustments: $composed['unresolvedAdjustments'],
        );

        return $this->json($response);
    }

    #[Route('/api/planning/v2/generate', name: 'api_planning_v2_generate', methods: ['POST'])]
    public function generate(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        [$siteId, $siteGroupId, $month] = $this->parseTargetAndMonth($request);
        [$periodStart, $periodEnd]      = $this->monthRange($month);

        try {
            $this->assertNoUndeployedDraftExists($siteId, $periodStart, $periodEnd);
        } catch (PlanningDraftAlreadyExistsException $e) {
            // CAS D (D-115) — structured, so the frontend can offer "Ouvrir le brouillon"
            // directly instead of a dead-end message. Fallback path only: the primary UX
            // already shows "Brouillon existant" before generate() is ever called again.
            return $this->json([
                'code'      => 'PLANNING_DRAFT_ALREADY_EXISTS',
                'message'   => $e->getMessage(),
                'versionId' => $e->getExistingVersionId(),
            ], 409);
        }

        $data = json_decode($request->getContent() ?: '{}', true) ?? [];

        // Validate previewVersion when the client sends one (stale-preview guard).
        $clientVersion = isset($data['previewVersion']) && is_string($data['previewVersion'])
            ? $data['previewVersion']
            : null;

        if ($clientVersion !== null) {
            $serverVersion = $this->generator->computePreviewVersion($month, $siteId, $siteGroupId);
            if ($clientVersion !== $serverVersion) {
                return $this->json(
                    ['code' => 'PREVIEW_EXPIRED', 'message' => "Le planning a changé depuis la prévisualisation. Veuillez régénérer l'aperçu."],
                    409,
                );
            }
        }

        $overrideLines = isset($data['lines']) && is_array($data['lines']) ? self::clientLines($data['lines']) : null;
        // D-198 — the editor sends its adjustments: the lines are recomputed here, never trusted.
        // Without any (older client), still composed: a removed occurrence never comes back silently.
        if (isset($data['adjustments']) || $overrideLines === null) {
            $composed = $this->compose($request, $month, $siteId, $siteGroupId);
            PlanningConstructionService::assertSavable($composed);
            $overrideLines = $composed['lines'];
        } else {
            $overrideLines = PlanningConstructionService::withRemovals($overrideLines, $this->compose($request, $month, $siteId, $siteGroupId)['lines']);
        }

        $result = $this->generator->generate($month, $siteId, $siteGroupId, null, $currentUser, $overrideLines);

        return $this->json(new GeneratedPlanningResponse(
            versionId: $result['versionId'],
            created: $result['created'],
            updated: $result['updated'],
            skipped: $result['skipped'],
            rejectedAssignments: $result['rejectedAssignments'] ?? [],
        ));
    }

    #[Route('/api/planning/v2/deploy', name: 'api_planning_v2_deploy', methods: ['POST'])]
    public function deploy(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = json_decode($request->getContent() ?: '{}', true) ?? [];

        if (!isset($data['planningVersionId']) || !is_numeric($data['planningVersionId'])) {
            throw new BadRequestHttpException('planningVersionId est requis.');
        }

        $version = $this->em->find(PlanningVersion::class, (int) $data['planningVersionId']);
        if ($version === null) {
            throw $this->createNotFoundException('PlanningVersion introuvable.');
        }

        // D-115bis follow-up — a group-scoped draft whose scope was only RECONSTRUCTED
        // (never captured live at generate() time) must never be deployed until a manager
        // has explicitly confirmed it — see PlanningDraftService::confirmScope().
        $this->draftService->assertScopeConfirmed($version);

        try {
            $result = $this->deploymentService->deploy(
                from: $version->getPeriodStart()->format('Y-m-d'),
                to: $version->getPeriodEnd()->format('Y-m-d'),
                siteId: $version->getSite()?->getId(),
                deployedBy: $currentUser,
                versionId: $version->getId(),
                selectedUncoveredMissionIds: [],
            );
        } catch (PlanningDraftConflictException $e) {
            // D-090 — structured, never a bare 500/generic 409: the manager needs to see
            // exactly which mission/date/instrumentist is conflicting to resolve it.
            return $this->json([
                'code'      => 'DRAFT_CONFLICTS',
                'message'   => $e->getMessage(),
                'conflicts' => $e->getConflicts(),
            ], 409);
        } catch (MultiRoomConfirmationRequiredException $e) {
            // D-156 — multi-room assignments proposed by the posts, still to confirm or reorganise.
            return $this->json([
                'code'    => 'MULTI_ROOM_CONFIRMATION_REQUIRED',
                'message' => $e->getMessage(),
                'groups'  => $e->getGroups(),
            ], 409);
        }

        return $this->json(new DeployResponse(
            deploymentId: $result['deploymentId'],
            missionCount: $result['missionCount'],
            openPoolCount: $result['openPoolCount'],
        ));
    }

    /**
     * D-091 follow-up — a manager's explicit, per-pair authorization to deploy despite a
     * CROSS_SITE_CONFLICT (see MissionConflictWaiverService's own docblock for exactly
     * which shape qualifies — same surgeon + same instrumentist + same site). Body:
     * `{conflicts: [{missionId, conflictingMissionId}], reason?: string}` — accepts several
     * pairs in one call ("tout autoriser") but authorizes each independently: one pair
     * failing (e.g. it no longer overlaps, or drifted to a non-waivable shape) never blocks
     * the others. Never trusts the pair ids blindly — MissionConflictWaiverService::
     * authorize() re-derives eligibility and re-checks the overlap against each mission's
     * CURRENT state before persisting anything.
     */
    #[Route('/api/planning/v2/conflicts/authorize', name: 'api_planning_v2_conflicts_authorize', methods: ['POST'])]
    public function authorizeConflicts(Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data      = json_decode($request->getContent() ?: '{}', true) ?? [];
        $conflicts = isset($data['conflicts']) && is_array($data['conflicts']) ? $data['conflicts'] : [];
        $reason    = isset($data['reason']) && is_string($data['reason']) && trim($data['reason']) !== '' ? trim($data['reason']) : null;

        if ($conflicts === []) {
            throw new BadRequestHttpException('conflicts est requis et ne peut pas être vide.');
        }

        $authorized = [];
        $failed     = [];

        foreach ($conflicts as $pair) {
            $missionId            = $pair['missionId'] ?? null;
            $conflictingMissionId = $pair['conflictingMissionId'] ?? null;
            if (!is_numeric($missionId) || !is_numeric($conflictingMissionId)) {
                $failed[] = ['missionId' => $missionId, 'conflictingMissionId' => $conflictingMissionId, 'reason' => 'missionId/conflictingMissionId invalides.'];
                continue;
            }

            $mission  = $this->em->find(Mission::class, (int) $missionId);
            $other    = $this->em->find(Mission::class, (int) $conflictingMissionId);
            if ($mission === null || $other === null) {
                $failed[] = ['missionId' => (int) $missionId, 'conflictingMissionId' => (int) $conflictingMissionId, 'reason' => 'Mission introuvable.'];
                continue;
            }

            try {
                $waiver = $this->conflictWaiver->authorize($mission, $other, $currentUser, $reason);
            } catch (BadRequestHttpException $e) {
                $failed[] = ['missionId' => $mission->getId(), 'conflictingMissionId' => $other->getId(), 'reason' => $e->getMessage()];
                continue;
            }

            $authorized[] = [
                'missionId'            => $mission->getId(),
                'conflictingMissionId' => $other->getId(),
                'waiverId'             => $waiver->getId(),
            ];
        }

        return $this->json([
            'authorized' => $authorized,
            'failed'     => $failed,
        ]);
    }

    /**
     * D-102 (Lot 2) — eligibility-aware instrumentist roster for the Preview Editor's
     * candidate pickers (single-line Inspector, bulk-assign, Mode Modification
     * "add mission" draft), none of which have a persisted Mission to query against
     * (a new/edited preview line, before generate()). Delegates to
     * `MissionEligibilityService::evaluateRoster()` — the SAME full active roster the
     * Preview Editor already fetches today (`GET /api/instrumentists?active=true`),
     * now annotated with real ABSENT/SCHEDULE_CONFLICT/NO_SITE_MEMBERSHIP reasons
     * instead of the frontend recomputing absence/conflict itself. `?policy=` defaults
     * to STRICT_ASSIGNMENT (generation) — the Preview Editor passes
     * PLANNING_MODIFICATION when editing an already-deployed month.
     */
    #[Route('/api/planning/v2/eligible-instrumentists', name: 'api_planning_v2_eligible_instrumentists', methods: ['GET'])]
    public function eligibleInstrumentistsForSlot(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        return $this->rosterResponse($request->query->all(), []);
    }

    /**
     * D-165 — same roster, evaluated against the editor's unsaved lines of that day
     * (`proposals`, see MissionEligibilityService::evaluateRoster()): a conflict reflects the
     * schedules being composed, and says whether it is with a saved mission (PERSISTED) or a
     * proposed line (PROPOSED). POST only because the proposals are a list; nothing is written.
     */
    #[Route('/api/planning/v2/eligible-instrumentists', name: 'api_planning_v2_eligible_instrumentists_proposed', methods: ['POST'])]
    public function eligibleInstrumentistsForProposedSlot(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $data = json_decode($request->getContent() ?: '{}', true);
        if (!is_array($data)) {
            throw new BadRequestHttpException('Corps JSON invalide.');
        }
        $proposals = $data['proposals'] ?? [];
        if (!is_array($proposals) || count($proposals) > 200) {
            throw new BadRequestHttpException('proposals doit être une liste (200 lignes au plus).');
        }

        return $this->rosterResponse($data, $proposals);
    }

    /**
     * @param array<string, mixed>             $params    siteId, date, startTime, endTime, excludeMissionId, surgeonId, policy
     * @param array<int, array<string, mixed>> $proposals
     */
    private function rosterResponse(array $params, array $proposals): JsonResponse
    {
        $siteId = isset($params['siteId']) && $params['siteId'] !== '' ? (int) $params['siteId'] : null;
        $date   = $params['date'] ?? null;
        $start  = $params['startTime'] ?? null;
        $end    = $params['endTime'] ?? null;

        if (!is_string($date) || !is_string($start) || !is_string($end)) {
            throw new BadRequestHttpException('date, startTime et endTime sont requis.');
        }

        $site = $siteId !== null ? $this->em->find(Hospital::class, $siteId) : null;
        if ($siteId !== null && $site === null) {
            throw new BadRequestHttpException('Site introuvable.');
        }

        [$startAt, $endAt] = $this->parseSlot($date, $start, $end);

        $excludeMissionId = isset($params['excludeMissionId']) && $params['excludeMissionId'] !== ''
            ? (int) $params['excludeMissionId']
            : null;

        $policy = EligibilityEnforcementPolicy::tryFrom((string) ($params['policy'] ?? ''))
            ?? EligibilityEnforcementPolicy::STRICT_ASSIGNMENT;

        // D-152 — the slot's surgeon, so his incompatible instrumentists are flagged: ?surgeonId
        // (a new line), otherwise the surgeon of the mission being edited (?excludeMissionId).
        $surgeon = null;
        if (isset($params['surgeonId']) && $params['surgeonId'] !== '') {
            $surgeon = $this->em->find(\App\Entity\User::class, (int) $params['surgeonId']);
        } elseif ($excludeMissionId !== null) {
            $surgeon = $this->em->find(\App\Entity\Mission::class, $excludeMissionId)?->getSurgeon();
        }

        $proposedSlots = [];
        foreach ($proposals as $p) {
            if (!is_array($p) || !is_string($p['startTime'] ?? null) || !is_string($p['endTime'] ?? null)) {
                throw new BadRequestHttpException('Chaque proposition doit porter startTime et endTime.');
            }
            [$pStart, $pEnd] = $this->parseSlot(is_string($p['date'] ?? null) ? $p['date'] : $date, $p['startTime'], $p['endTime']);
            $proposedSlots[] = new ProposedSlot(
                isset($p['missionId']) ? (int) $p['missionId'] : null,
                isset($p['instrumentistId']) ? (int) $p['instrumentistId'] : null,
                $pStart,
                $pEnd,
                isset($p['surgeonId']) ? (int) $p['surgeonId'] : null,
                isset($p['siteId']) ? (int) $p['siteId'] : null,
                (bool) ($p['cancelled'] ?? false),
                \App\Enum\MissionType::tryFrom((string) ($p['missionType'] ?? '')),
            );
        }

        // D-156 — the slot's mission type (a new line), so a simultaneous BLOC room of the same
        // surgeon and site is not reported as a conflict; the edited mission's own type otherwise.
        $slotType = \App\Enum\MissionType::tryFrom((string) ($params['missionType'] ?? ''));
        $results    = $this->eligibilityService->evaluateRoster($site, $startAt, $endAt, $excludeMissionId, $surgeon, $proposedSlots, $slotType,
            // D-196 Révision 3 — a new line of the generation / draft editor (never Mode Modification).
            draftLine: $excludeMissionId === null && $policy === EligibilityEnforcementPolicy::STRICT_ASSIGNMENT);
        $candidates = array_map(
            fn ($result) => $this->eligibilityService->serializeCandidate($result, $policy),
            $results,
        );

        return $this->json([
            'policy'     => $policy->value,
            'candidates' => $candidates,
        ]);
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} business-time [start, end) */
    private function parseSlot(string $date, string $start, string $end): array
    {
        $businessTz = new \DateTimeZone(BusinessDateTimeImmutableType::BUSINESS_TIMEZONE);
        try {
            $startAt = new \DateTimeImmutable("{$date}T{$start}:00", $businessTz);
            $endAt   = new \DateTimeImmutable("{$date}T{$end}:00", $businessTz);
        } catch (\Throwable) {
            throw new BadRequestHttpException('Format de date/heure invalide.');
        }
        if ($endAt <= $startAt) {
            throw new BadRequestHttpException('endTime doit être après startTime.');
        }

        return [$startAt, $endAt];
    }

    // ── Private ───────────────────────────────────────────────────────────────

    /** @return array{0: ?int, 1: ?int, 2: string} [siteId, siteGroupId, "YYYY-MM"] */
    private function parseTargetAndMonth(Request $request): array
    {
        $data = json_decode($request->getContent() ?: '{}', true) ?? [];

        $siteId      = isset($data['siteId']) && $data['siteId'] !== null ? (int) $data['siteId'] : null;
        $siteGroupId = isset($data['siteGroupId']) && $data['siteGroupId'] !== null ? (int) $data['siteGroupId'] : null;

        if ($siteId !== null && $siteGroupId !== null) {
            throw new BadRequestHttpException('Fournir siteId OU siteGroupId, pas les deux.');
        }
        if ($siteId === null && $siteGroupId === null) {
            throw new BadRequestHttpException('siteId ou siteGroupId est requis.');
        }

        if (!isset($data['year']) || !is_numeric($data['year']) || !isset($data['month']) || !is_numeric($data['month'])) {
            throw new BadRequestHttpException('year et month sont requis.');
        }

        $year  = (int) $data['year'];
        $month = (int) $data['month'];
        if ($month < 1 || $month > 12) {
            throw new BadRequestHttpException('month doit être compris entre 1 et 12.');
        }

        return [$siteId, $siteGroupId, sprintf('%04d-%02d', $year, $month)];
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable} */
    private function monthRange(string $month): array
    {
        $start = new \DateTimeImmutable($month . '-01');
        return [$start, $start->modify('last day of this month')];
    }

    /**
     * Explicit duplicate rejection (chosen over silent idempotency): generating twice
     * for the same site+period while an undeployed DRAFT already exists is almost
     * certainly a mistake (double-click, or forgetting a draft was already made) —
     * the manager must deploy or delete the existing draft first. Once a version is
     * ACTIVE/ARCHIVED, regenerating the same period is allowed (matches V1's existing
     * versioning semantics — a new DRAFT with the next version number).
     *
     * Known limitation (documented in Batch 8 §B/§I): a site-group generation stores
     * PlanningVersion.site = null, the same "no site filter" bucket V1 uses — two
     * different site groups generated for the same month would collide in this check.
     * Not fixed here; PlanningVersion has no siteGroupId column today.
     */
    private function assertNoUndeployedDraftExists(?int $siteId, \DateTimeImmutable $periodStart, \DateTimeImmutable $periodEnd): void
    {
        $qb = $this->em->createQueryBuilder()
            ->select('v')
            ->from(PlanningVersion::class, 'v')
            ->where('v.periodStart = :periodStart')
            ->andWhere('v.periodEnd = :periodEnd')
            ->andWhere('v.status = :draft')
            ->setParameter('periodStart', $periodStart)
            ->setParameter('periodEnd', $periodEnd)
            ->setParameter('draft', PlanningVersionStatus::DRAFT)
            ->setMaxResults(1);

        if ($siteId !== null) {
            $qb->andWhere('v.site = :siteId')->setParameter('siteId', $siteId);
        } else {
            $qb->andWhere('v.site IS NULL');
        }

        $existing = $qb->getQuery()->getOneOrNullResult();
        if ($existing !== null) {
            throw new PlanningDraftAlreadyExistsException($existing->getId());
        }
    }

    // ── CAS D (D-115) — reopen / update / delete an already-persisted draft ────

    /**
     * "Ouvrir le brouillon" — reconstructs the Preview Editor from this draft's real,
     * persisted Missions (never a silent re-preview-as-source-of-truth — see
     * PlanningDraftService's docblock). `divergent` is informational only: it never
     * blocks the reopen or replaces anything already saved.
     */
    #[Route('/api/planning/v2/drafts/{id}', name: 'api_planning_v2_draft_reopen', methods: ['GET'])]
    public function reopenDraft(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $version = $this->em->find(PlanningVersion::class, $id);
        if ($version === null) {
            throw $this->createNotFoundException('PlanningVersion introuvable.');
        }

        return $this->draftResponse($version);
    }

    /**
     * D-198 — the draft as it would be with these unsaved `adjustments`: same body as the
     * reopening, with each line's issues. Nothing is written.
     */
    #[Route('/api/planning/v2/drafts/{id}/evaluate', name: 'api_planning_v2_draft_evaluate', methods: ['POST'])]
    public function evaluateDraft(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $version = $this->em->find(PlanningVersion::class, $id);
        if ($version === null) {
            throw $this->createNotFoundException('PlanningVersion introuvable.');
        }
        $data = $request->toArray();

        return $this->draftResponse($version, self::adjustments($data), self::confirmedKeys($data));
    }

    /**
     * @param array<int, mixed> $adjustments
     * @param list<string>      $confirmedKeys
     */
    private function draftResponse(PlanningVersion $version, array $adjustments = [], array $confirmedKeys = []): JsonResponse
    {
        $result = $this->draftService->reopen($version, $adjustments, $confirmedKeys);

        return $this->json(new DraftReopenResponse(
            version: DraftVersionSummaryResponse::fromVersion($version),
            lines: array_map(PreviewLineResponse::fromLine(...), $result['lines']),
            summary: PreviewSummaryResponse::fromLines($result['lines']),
            previewVersion: $result['previewVersion'],
            divergent: $result['divergent'],
            generatedAt: (new \DateTimeImmutable())->format(\DateTimeInterface::RFC3339),
            unresolvedAdjustments: $result['unresolvedAdjustments'],
        ));
    }

    /** @return array{lines: list<array<string, mixed>>, unresolvedAdjustments: list<array<string, mixed>>} */
    private function compose(Request $request, string $month, ?int $siteId, ?int $siteGroupId): array
    {
        $data = json_decode($request->getContent() ?: '{}', true) ?? [];

        return $this->construction->compose(
            $this->generator->preview($month, $siteId, $siteGroupId, null),
            self::adjustments($data),
            $month,
            $this->generator->resolveSiteIds($siteId, $siteGroupId),
            confirmedKeys: self::confirmedKeys($data),
        );
    }

    /** @return array<int, mixed> */
    private static function adjustments(array $data): array
    {
        $adjustments = $data['adjustments'] ?? [];
        if (!is_array($adjustments)) {
            throw new BadRequestHttpException('adjustments doit être une liste.');
        }

        return $adjustments;
    }

    /** @return list<string> */
    private static function confirmedKeys(array $data): array
    {
        return array_values(array_filter((array) ($data['multiRoomConfirmedKeys'] ?? []), 'is_string'));
    }

    /**
     * D-198 — lines sent by a client keep their historical meaning; what the server alone
     * composes (adjusted slot, manual mark…) is never read from them.
     *
     * @return list<array<string, mixed>>
     */
    private static function clientLines(array $lines): array
    {
        return array_map(
            static fn (array $l) => array_diff_key($l, array_flip(['adjusted', 'instrumentistAdjusted', 'modified', 'initial', 'removed', 'issues', 'manual'])),
            array_values(array_filter($lines, 'is_array')),
        );
    }

    /**
     * Saves further editor changes (reassign/remove/add a line) directly onto this
     * draft's own Missions — never a new generate()/PlanningVersion. Body: `{lines:
     * PreviewLineV2[]}`, the exact same shape the editor already sends to generate()'s
     * override mode; or, D-198, `{adjustments: [], multiRoomConfirmedKeys: []}` — what the
     * manager changed, replayed on the draft's current state (409 PLANNING_ADJUSTMENTS_INVALID,
     * nothing saved, when one of them is impossible).
     */
    #[Route('/api/planning/v2/drafts/{id}', name: 'api_planning_v2_draft_update', methods: ['PATCH'])]
    public function updateDraft(int $id, Request $request, #[CurrentUser] User $currentUser): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $version = $this->em->find(PlanningVersion::class, $id);
        if ($version === null) {
            throw $this->createNotFoundException('PlanningVersion introuvable.');
        }

        $data  = $request->toArray();
        $lines = isset($data['lines']) && is_array($data['lines']) ? self::clientLines($data['lines']) : [];

        $result = isset($data['adjustments'])
            ? $this->draftService->saveAdjustments($version, self::adjustments($data), self::confirmedKeys($data), $currentUser)
            : $this->draftService->update($version, $lines, $currentUser);

        return $this->json(new DraftUpdateResponse(
            created: $result['created'],
            updated: $result['updated'],
            removed: $result['removed'],
            skipped: $result['skipped'],
            rejectedAssignments: $result['rejectedAssignments'],
        ));
    }

    /**
     * D-115bis follow-up — a manager's explicit review of a RECONSTRUCTED scope (see
     * PlanningVersionScopeSource). Body: `{siteIds: number[]}`, typically pre-filled by the
     * frontend with the reconstructed guess already shown via reopenDraft(), but editable —
     * the manager may add a site the reconstruction missed or remove one it wrongly kept.
     * Never accepted for a SNAPSHOT/CONFIRMED version, and never idempotently re-accepted
     * once CONFIRMED (see PlanningDraftScopeAlreadyConfirmedException) — an already-locked-
     * in manager decision is never silently overwritten.
     */
    #[Route('/api/planning/v2/drafts/{id}/confirm-scope', name: 'api_planning_v2_draft_confirm_scope', methods: ['POST'])]
    public function confirmDraftScope(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(PlanningVoter::PLANNING_MANAGE);

        $version = $this->em->find(PlanningVersion::class, $id);
        if ($version === null) {
            throw $this->createNotFoundException('PlanningVersion introuvable.');
        }

        $data = $request->toArray();
        $siteIds = isset($data['siteIds']) && is_array($data['siteIds']) ? $data['siteIds'] : [];

        $confirmed = $this->draftService->confirmScope($version, $siteIds);

        return $this->json(DraftVersionSummaryResponse::fromVersion($confirmed));
    }
}
