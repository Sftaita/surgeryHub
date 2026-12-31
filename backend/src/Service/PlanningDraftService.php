<?php

namespace App\Service;

use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\Availability\InstrumentistScheduleLock;
use App\Activity\Recorder\PlanningActivityRecorder;
use App\Doctrine\Type\BusinessDateTimeImmutableType;
use App\Entity\AuditEvent;
use App\Entity\EncodingAnomalyReport;
use App\Entity\FinancialCalculation;
use App\Entity\FirmInvoiceLine;
use App\Entity\Hospital;
use App\Entity\ImplantSubMission;
use App\Entity\InstrumentistRating;
use App\Entity\InstrumentistStatementLine;
use App\Entity\InterventionTypeRequest;
use App\Entity\MaterialItemRequest;
use App\Entity\MaterialLine;
use App\Entity\MissingMaterialReport;
use App\Entity\Mission;
use App\Entity\MissionClaim;
use App\Entity\MissionConflictWaiver;
use App\Entity\MissionEncodingComment;
use App\Entity\MissionExecution;
use App\Entity\MissionExecutionDispute;
use App\Entity\MissionIntervention;
use App\Entity\MissionInterventionDraft;
use App\Entity\MissionPublication;
use App\Entity\NotificationEvent;
use App\Entity\PlanningAlert;
use App\Entity\PlanningVersion;
use App\Entity\SurgeonRatingByInstrumentist;
use App\Entity\User;
use App\Enum\AuditEventType;
use App\Enum\MissionStatus;
use App\Enum\PlanningDraftDeletionSource;
use App\Enum\PlanningVersionScopeSource;
use App\Enum\PlanningVersionStatus;
use App\Exception\PlanningDraftScopeAlreadyConfirmedException;
use App\Exception\PlanningDraftScopeConfirmationRequiredException;
use App\Exception\PlanningVersionNotDraftException;
use App\Service\Prestation\MultiRoomConfirmationService;
use App\Service\Prestation\PrestationGrouping;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * CAS D (D-115) — lifecycle of an already-persisted Planning V2 draft: reopen it for
 * editing, save further line-level changes, or delete it outright. Never touches a
 * SurgeonSchedulePost, never regenerates via PlanningGeneratorServiceV2::generate() (that
 * would mint a second PlanningVersion and orphan this one — exactly the accumulation
 * problem the 409 guard in PlanningV2GenerationController::generate() exists to prevent).
 *
 * Source of truth for a draft is, and stays, `PlanningVersion` + its DRAFT `Mission[]`
 * (see docs/decisions.md D-115) — reopen() never reconstructs the draft FROM a fresh
 * preview(); it calls preview() only to re-derive display-only, never-persisted
 * information (SKIPPED lines for surgeons absent right now) and overlay it on top of the
 * real, persisted Missions — which preview()'s own claimMission() matching already does
 * for free (it pools every non-REJECTED Mission in the period/site, DRAFT included).
 */
final class PlanningDraftService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlanningGeneratorServiceV2 $generator,
        private readonly MissionEligibilityService $eligibilityService,
        private readonly PlanningActivityRecorder $activity,
        private readonly PlanningDraftRevalidationService $revalidation,
        private readonly MultiRoomConfirmationService $multiRoom,
        // D-196 — always autowired; plain unit tests get the real guard.
        ?InstrumentistEngagementGuard $engagementGuard = null,
        private readonly ?PlanningConstructionService $construction = null,
        private readonly ?PlanningConflictDetectionService $conflictDetection = null,
    ) {
        $this->engagementGuard = $engagementGuard
            ?? new InstrumentistEngagementGuard($em, $eligibilityService, new InstrumentistScheduleLock($em));
    }

    private readonly InstrumentistEngagementGuard $engagementGuard;

    /**
     * D-198 — with $adjustments, the same draft as it would be once they are saved: nothing is
     * written, the editor shows the result and its issues before saving (saveAdjustments()).
     *
     * @param array<int, mixed> $adjustments   see PlanningConstructionService::compose()
     * @param list<string>      $confirmedKeys multi-room groups confirmed in the editor
     * @return array{lines: array, previewVersion: string, divergent: bool, unresolvedAdjustments: list<array<string, mixed>>}
     */
    public function reopen(PlanningVersion $version, array $adjustments = [], array $confirmedKeys = []): array
    {
        $this->assertDraft($version);

        $siteId = $version->getSite()?->getId();
        // D-115bis — a group-scoped draft ($siteId === null) re-previews against its own
        // frozen scope snapshot, never the SiteGroup's current (mutable) membership.
        $explicitSiteIds = $siteId === null ? $this->resolveGroupScopeSiteIds($version) : null;

        $month = $version->getPeriodStart()->format('Y-m');
        $lines = $this->generator->preview($month, $siteId, null, null, $explicitSiteIds);
        $currentHash = $this->generator->computePreviewVersion($month, $siteId, null, $explicitSiteIds);

        $this->normalizeForDraftEditing($lines);
        $this->appendAdHocMissions($version, $lines);
        $this->overlayModifications($version, $lines);
        PlanningConstructionService::markRemoved($lines, $version->getRemovedOccurrences());
        $this->flagBlockingConflicts($version, $lines);
        // Statuses may have changed above (CONFLICT, UNCOVERED, ad-hoc lines): recompute,
        // then read the draft's own multi-room confirmations (D-156).
        PrestationGrouping::annotatePreviewLines($lines);
        $this->multiRoom->annotateConfirmation($lines, $version);
        $composed = $this->construction?->compose($lines, $adjustments, $month, $explicitSiteIds ?? [(int) $siteId], $version, $confirmedKeys)
            ?? ['lines' => $lines, 'unresolvedAdjustments' => []];

        return [
            'lines'          => $composed['lines'],
            'unresolvedAdjustments' => $composed['unresolvedAdjustments'],
            'previewVersion' => $currentHash,
            // Never blocks, never replaces anything — purely informational (§8): a Post,
            // ShiftPeriodConfig, or absence changed since this draft's own generate() ran.
            // Versions created before this lot have no stored hash (null) — never flagged
            // divergent, since there is nothing to compare against.
            'divergent'      => $version->getPreviewHash() !== null
                && !$this->generator->matchesPreviewVersion($version->getPreviewHash(), $month, $siteId, $explicitSiteIds),
        ];
    }

    /**
     * Corrects two artifacts of reusing preview()'s occurrence-matching for an *already-
     * persisted* draft, found via real end-to-end testing (§17) — not covered by the
     * existing unit-level tests because they always resent every line's `instrumentistId`
     * unchanged from the same reopen() response, which masked both:
     *
     * 1. **Silent data loss.** On a MODIFIED line (the persisted Mission's instrumentist
     *    differs from the Post's current template default — e.g. reassigned after
     *    generate()), preview() puts the *template's* default in `instrumentistId` and the
     *    *real* persisted value only in `existingInstrumentistId` — correct for Mode
     *    Modification, where `instrumentistId` is purely a diff display. But
     *    `update()` (and the editor's own edit/resubmit cycle) treats `instrumentistId` as
     *    "the value to (re)write". Left uncorrected, saving *any other* line's edit while
     *    this one is resent as-is (which is exactly what happens whenever a manager edits
     *    one line and saves) silently reverts this Mission's real instrumentist back to the
     *    template default. Confirmed with a real HTTP+DB round trip: generate() an
     *    instrumentist onto line A, PATCH only line B, reopen — line A's real Mission had
     *    lost its instrumentist.
     * 2. **Misleading status.** When both the persisted Mission and the template have no
     *    instrumentist, preview() reports `COVERED` (matches the template's own — empty —
     *    expectation) rather than `UNCOVERED` (still needs staffing) — correct for Mode
     *    Modification (an intentionally-open template slot isn't something to fix in the
     *    editor), misleading for a freshly-generated draft, where every occurrence still
     *    needing an instrumentist must read as such.
     *
     * @param array<int, array<string, mixed>> &$lines
     */
    private function normalizeForDraftEditing(array &$lines): void
    {
        foreach ($lines as &$line) {
            if ($line['existingMissionId'] === null) {
                continue;
            }
            if ($line['status'] === 'MODIFIED') {
                $line['instrumentistId']   = $line['existingInstrumentistId'];
                // 'instrumentistName' is the "live" field — buildLine() guarantees it's
                // always a string ('' when absent, via displayName(null)), never null.
                // 'existingInstrumentistName' is a diff-only field and IS legitimately
                // null when the persisted Mission has no instrumentist — coalesce here or
                // PreviewLineResponse::fromLine() (non-nullable string) throws a TypeError,
                // 500ing the whole reopen() on any draft with an unstaffed MODIFIED line.
                $line['instrumentistName'] = $line['existingInstrumentistName'] ?? '';
            }
            if ($line['instrumentistId'] === null) {
                $line['status'] = 'UNCOVERED';
            }
        }
        unset($line);
    }

    /**
     * D-198 — what the manager changed on a draft mission is the truth of its line, whatever the
     * recurring post proposes today (instrumentist, « freed » suggestion, incompatibility…).
     *
     * @param array<int, array<string, mixed>> &$lines
     */
    private function overlayModifications(PlanningVersion $version, array &$lines): void
    {
        $missions = [];
        foreach ($version->getMissions() as $mission) {
            $missions[(int) $mission->getId()] = $mission;
        }
        foreach ($lines as &$line) {
            $mission = $missions[(int) ($line['existingMissionId'] ?? 0)] ?? null;
            $initial = $mission?->getPlanningAdjustment()['initial'] ?? null;
            if ($mission === null || !is_array($initial) || $mission->getStatus() !== MissionStatus::DRAFT) {
                continue;
            }
            $instrumentist = $mission->getInstrumentist();
            $line = array_merge($line, PlanningGeneratorServiceV2::missionSlotValues($mission, $this->displayName($mission->getSurgeon())), [
                'instrumentistId'        => $instrumentist?->getId(),
                'instrumentistName'      => $this->displayName($instrumentist),
                'instrumentistPhotoPath' => $instrumentist?->getProfilePicturePath(),
                'status'                 => $instrumentist !== null ? 'COVERED' : 'UNCOVERED',
                'blockedReason'          => null,
                'freedFrom'              => false,
                'modified'               => true,
                'initial'                => $initial,
            ]);
        }
        unset($line);
    }

    /**
     * Recette D-156 (A10) — preview() never re-checks a slot already backed by a DRAFT
     * Mission (it only compares instrumentists), so a reopened draft showed a real conflict
     * (same instrumentist booked elsewhere, absent instrumentist) as COVERED while deploy()
     * then refused it. The status now comes from the very check deploy() runs
     * (PlanningDraftRevalidationService::revalidate(): same multi-room exception, same
     * waivers), so the editor and the deploy gate can no longer disagree. Display only:
     * update() ignores the status of a persisted line.
     *
     * @param array<int, array<string, mixed>> &$lines
     */
    private function flagBlockingConflicts(PlanningVersion $version, array &$lines): void
    {
        $conflicting = [];
        foreach ($this->revalidation->revalidate($version)['blockingConflicts'] as $conflict) {
            $conflicting[(int) $conflict['missionId']] = true;
        }
        if ($conflicting === []) {
            return;
        }

        foreach ($lines as &$line) {
            if ($line['existingMissionId'] !== null && isset($conflicting[(int) $line['existingMissionId']]) && $line['status'] !== 'SKIPPED') {
                $line['status'] = 'CONFLICT';
            }
        }
        unset($line);
    }

    /**
     * Applies the editor's current line set to this draft's real, persisted Missions —
     * the draft-editing equivalent of generate()'s override mode, minus creating a new
     * PlanningVersion. A line already backed by a DRAFT Mission of this exact version is
     * reassigned (or removed, if the manager marked it SKIPPED/ignored); a line with no
     * matching Mission yet (a Post added to the scope since this draft was generated) is
     * created fresh via the same helper generate() itself uses — same rules, one call site.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array{created: int, updated: int, removed: int, skipped: int, rejectedAssignments: list<array<string, mixed>>}
     */
    public function update(PlanningVersion $version, array $lines, User $actor): array
    {
        $this->assertDraft($version);
        $this->assertScopeConfirmed($version);

        // D-196 — the editor's save is ONE transaction: the instrumentists of its lines locked
        // up front (ascending id), every assignment re-read under that lock
        // (guardInstrumentist()) and written before commit — never checked then written apart.
        return $this->engagementGuard->transactional(function () use ($version, $lines, $actor): array {
            // Same serialisation as saveAdjustments(): the removals read here are the current ones.
            $this->em->lock($version, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($version);
            $this->assertDraft($version);

            return $this->write($version, $this->withRemovals($version, $lines), $actor);
        });
    }

    /**
     * D-198 — lines sent by an older client: it ignores an occurrence with the status SKIPPED only.
     * The draft is read again to tell it from a surgeon's absence, only when such a line stands for
     * no saved mission (a saved one is removed, then remembered, by applyUpdate()).
     *
     * @param array<int, array<string, mixed>> $lines
     * @return array<int, array<string, mixed>>
     */
    private function withRemovals(PlanningVersion $version, array $lines): array
    {
        foreach ($lines as $line) {
            if (($line['status'] ?? null) === 'SKIPPED' && ($line['existingMissionId'] ?? null) === null && (int) ($line['postId'] ?? 0) > 0) {
                return PlanningConstructionService::withRemovals($lines, $this->reopen($version)['lines']);
            }
        }

        return $lines;
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array{created: int, updated: int, removed: int, skipped: int, rejectedAssignments: list<array<string, mixed>>}
     */
    private function write(PlanningVersion $version, array $lines, User $actor): array
    {
        $this->engagementGuard->lock(...array_values(array_filter(array_map(
            static fn (array $l) => isset($l['instrumentistId']) ? (int) $l['instrumentistId'] : null,
            $lines,
        ))));

        // D-196 — two lines of this save never give one person overlapping missions.
        $this->engagementGuard->beginBatch();
        try {
            return $this->applyUpdate($version, $lines, $actor);
        } finally {
            $this->engagementGuard->endBatch();
        }
    }

    /**
     * D-198 — saves the editor's adjustments on this draft: replayed on its CURRENT state under a
     * lock on the version (two managers, or a double click, are serialised), validated, then
     * written with the same rules as update(). All or nothing: an impossible adjustment is
     * reported (PlanningAdjustmentsInvalidException), never dropped. No notification, no change to
     * a recurring post nor to a published mission.
     *
     * @param array<int, mixed> $adjustments
     * @param list<string>      $confirmedKeys
     * @return array{created: int, updated: int, removed: int, skipped: int, rejectedAssignments: list<array<string, mixed>>}
     */
    public function saveAdjustments(PlanningVersion $version, array $adjustments, array $confirmedKeys, User $actor): array
    {
        $this->assertDraft($version);
        $this->assertScopeConfirmed($version);

        $result = $this->engagementGuard->transactional(function () use ($version, $adjustments, $confirmedKeys, $actor): array {
            $this->em->lock($version, LockMode::PESSIMISTIC_WRITE);
            $this->em->refresh($version);
            $this->assertDraft($version);

            $composed = $this->reopen($version, $adjustments, $confirmedKeys);
            PlanningConstructionService::assertSavable($composed);

            return $this->write($version, $composed['lines'], $actor);
        });

        // Alerts follow what was just saved, in the interface only (no manager notified).
        $this->conflictDetection?->syncAlertsForVersion($version, notify: false);

        return $result;
    }

    /**
     * D-198 — an occurrence removed from the draft leaves with what only described it (alerts,
     * waivers): a RESTRICT foreign key would otherwise refuse the removal.
     */
    public static function removeDraftMission(EntityManagerInterface $em, Mission $mission): void
    {
        $ids = [(int) $mission->getId()];
        self::assertNoProtectedArtifacts($em, $ids);
        foreach (self::CLEANUP_ON_MISSION_DELETE as $entityClass) {
            $em->createQuery(sprintf('DELETE FROM %s e WHERE e.mission IN (:ids)', $entityClass))->setParameter('ids', $ids)->execute();
        }
        $em->createQuery('DELETE FROM ' . MissionConflictWaiver::class . ' w WHERE w.missionLow IN (:ids) OR w.missionHigh IN (:ids)')
            ->setParameter('ids', $ids)
            ->execute();
        $em->remove($mission);
    }

    /**
     * @param array<int, array<string, mixed>> $lines
     * @return array{created: int, updated: int, removed: int, skipped: int, rejectedAssignments: list<array<string, mixed>>}
     */
    private function applyUpdate(PlanningVersion $version, array $lines, User $actor): array
    {
        $created = 0;
        $updated = 0;
        $removed = 0;
        $skipped = 0;
        $rejected = [];
        // D-156 — multi-room confirmations decided in the editor (see generate()).
        $confirmedKeys    = [];
        $explicitMissions = [];
        // D-198 — occurrences removed by hand: kept on the version, so that neither a reopen nor a
        // later save brings them back.
        $removedKeys = array_fill_keys([...$version->getRemovedOccurrences(), ...PlanningGeneratorServiceV2::removedOccurrenceKeys($lines)], true);
        // D-198 — removals first, written at once: whatever the order of the lines, the checks below
        // no longer see the instrumentist engaged by a mission this very save removes.
        $removedIds = [];
        foreach ($lines as $line) {
            $id = $line['existingMissionId'] ?? null;
            if ($id === null || ($line['status'] ?? null) !== 'SKIPPED' || isset($removedIds[$id])) {
                continue;
            }
            $mission = $this->em->find(Mission::class, $id);
            // R-01, and only this draft's own missions (see below).
            if ($mission === null || $mission->getPlanningVersion()?->getId() !== $version->getId() || $mission->getStatus() !== MissionStatus::DRAFT) {
                continue;
            }
            // "Ignorer cette ligne" on an already-persisted draft occurrence — the Mission never
            // should have existed for it, so remove it outright. Its occurrence is remembered as
            // removed: a reopen shows it as such and no later save recreates it.
            if ($mission->scheduleOccurrenceKey() !== null) {
                $removedKeys[$mission->scheduleOccurrenceKey()] = true;
            }
            self::removeDraftMission($this->em, $mission);
            $removedIds[$id] = true;
            $removed++;
        }
        $this->em->flush();
        // D-198 — new slots first, instrumentists taken off: two lines may exchange theirs.
        foreach ($lines as $line) {
            if (($line['adjusted'] ?? false) && ($line['status'] ?? null) !== 'SKIPPED' && ($line['existingMissionId'] ?? null) !== null) {
                $mission = $this->em->find(Mission::class, $line['existingMissionId']);
                if ($mission !== null && $mission->getPlanningVersion()?->getId() === $version->getId() && $mission->getStatus() === MissionStatus::DRAFT) {
                    $this->generator->applyAdjustedSlot($mission, $line);
                }
            }
        }
        $this->em->flush();

        foreach ($lines as $line) {
            $existingMissionId = $line['existingMissionId'] ?? null;
            $status            = $line['status'] ?? null;
            if (is_string($line['multiRoomConfirmedKey'] ?? null) && $status !== 'SKIPPED') {
                $confirmedKeys[$line['multiRoomConfirmedKey']] = true;
            }

            if ($existingMissionId !== null) {
                if (isset($removedIds[$existingMissionId])) {
                    continue;
                }
                $mission = $this->em->find(Mission::class, $existingMissionId);

                // Defensive: a stale line (mission deleted meanwhile, or — should never
                // happen given the version-scoped reopen query — belonging to a different
                // version) is skipped rather than mutated. R-01 (never touch a non-DRAFT
                // mission) enforced the same way generate()'s own override mode does.
                if ($mission === null
                    || $mission->getPlanningVersion()?->getId() !== $version->getId()
                    || $mission->getStatus() !== MissionStatus::DRAFT
                ) {
                    $skipped++;
                    continue;
                }

                // D-156 — the line the manager works on becomes this mission's stable identity.
                $this->generator->adoptOccurrenceLink($mission, $line);

                $newInstrumentistId = $line['instrumentistId'] ?? null;
                // Recette D-156 — an unchanged assignment is not a (re)assignment (D-101 guards
                // those): re-guarding it dropped BOTH sides of a real conflict on any save,
                // publishing them OPEN instead of letting deploy() block for the manager to
                // decide. Kept as-is: reopen() shows it CONFLICT and deploy() still refuses it.
                if ($newInstrumentistId !== null && $mission->getInstrumentist()?->getId() === (int) $newInstrumentistId) {
                    $updated++;
                    continue;
                }
                $newInstrumentist   = $newInstrumentistId !== null
                    ? $this->em->find(User::class, $newInstrumentistId)
                    : null;
                $accepted = $this->guardInstrumentist($mission, $newInstrumentist, $rejected);
                PlanningGeneratorServiceV2::assertAdjustmentAccepted($line, $accepted, $rejected);
                $mission->setInstrumentist($accepted);
                // Written at once: the next line's check reads the database, and would otherwise
                // see this mission with its old instrumentist (recette D-156: Journée moved to
                // Sophie, then Salve refused on the simultaneous Matin because of the Journée).
                $this->em->flush();
                // The manager changed this mission's instrumentist himself: an explicit choice.
                if ($accepted !== null && ($line['instrumentistAdjusted'] ?? true)) {
                    $explicitMissions[] = $mission;
                }
                $updated++;
                continue;
            }

            if ($status === 'SKIPPED') {
                // Never persisted (R-01/roadmap) — nothing to create, nothing to remove.
                $skipped++;
                continue;
            }

            // D-198 — a removed occurrence only comes back through INCLUDE (a composed, adjusted
            // line), never because an older client or a stale page still sends it.
            if (!($line['adjusted'] ?? false) && (int) ($line['postId'] ?? 0) > 0 && isset($removedKeys[PlanningGeneratorServiceV2::occurrenceKeyOf($line)])) {
                $skipped++;
                continue;
            }

            // Two distinct "no existingMissionId yet" origins, told apart by postId's sign —
            // the same convention the editor already uses for a Modification-mode manual
            // add (GeneratePlanningTab.tsx's nextDraftIdRef, negative, decrementing):
            //   > 0  — a real SurgeonSchedulePost added to the scope after this draft's
            //          generate() ran. Same construction as a brand-new generate() line.
            //   <= 0 — CAS C (D-116): "Ajouter" used on a reopened draft. A genuinely
            //          one-off addition — never create a SurgeonSchedulePost for it (per
            //          CAS C rule): createMissionFromLine() marks it as a manual addition.
            $mission  = $this->generator->createMissionFromLine($line + ['postId' => 0], $version, $actor, $rejected);
            if ($mission === null) {
                $skipped++;
                continue;
            }
            unset($removedKeys[$mission->scheduleOccurrenceKey() ?? '']);
            $this->em->persist($mission);
            if ($mission->getInstrumentist() !== null && $this->generator->isExplicitAssignment($line)) {
                $explicitMissions[] = $mission;
            }
            $created++;
        }

        $version->setRemovedOccurrences(array_map('strval', array_keys($removedKeys)));
        $this->em->flush();
        $this->multiRoom->recordFromSave($version, $confirmedKeys, $explicitMissions, $actor);

        return [
            'created'             => $created,
            'updated'             => $updated,
            'removed'             => $removed,
            'skipped'             => $skipped,
            'rejectedAssignments' => $rejected,
        ];
    }

    /**
     * Entities that are purely derived from a Mission's existence (never independently
     * meaningful once that Mission is gone) and are NOT already covered by an
     * orphanRemoval=true collection on Mission itself — so Doctrine's own cascade-on-
     * remove() never reaches them, and their FK to mission is a plain RESTRICT (no
     * ON DELETE clause) at the DB level. Found by a full audit of every FK referencing
     * `mission` (2026-09-08, prompted by a real 500 on planning_alert in production —
     * see docs/decisions.md D-115 errata). Explicitly cleaned up here, scoped to exactly
     * this version's own missions — never a row belonging to a mission outside this
     * version, and never the Absence/whatever else *caused* the row (e.g. a
     * PlanningAlert's source Absence is untouched; only the alert row itself, which is
     * intrinsically mission-scoped, is removed).
     *
     * @var list<class-string>
     */
    /**
     * D-156 lot 1 — ids, among $missionIds, of missions created by hand (never generated):
     * MissionService::create() always records MISSION_CREATED_MANUALLY, generate() never does.
     *
     * @param int[] $missionIds
     * @return int[]
     */
    public static function manuallyCreatedMissionIds(EntityManagerInterface $em, array $missionIds): array
    {
        if ($missionIds === []) {
            return [];
        }

        $rows = $em->createQuery(sprintf(
            'SELECT DISTINCT IDENTITY(a.mission) AS id FROM %s a WHERE a.mission IN (:ids) AND a.eventType = :type',
            AuditEvent::class,
        ))
            ->setParameter('ids', $missionIds)
            ->setParameter('type', AuditEventType::MISSION_CREATED_MANUALLY)
            ->getScalarResult();

        return array_map(static fn (array $r) => (int) $r['id'], $rows);
    }

    private const CLEANUP_ON_MISSION_DELETE = [
        PlanningAlert::class,
        AuditEvent::class,
        NotificationEvent::class,
    ];

    /**
     * Entities that require a Mission to have gone through a post-deploy/post-encoding
     * lifecycle stage (claimed+encoded+validated+invoiced, or disputed after encoding) —
     * structurally impossible on a Mission that has never left DRAFT. Their presence
     * would mean this "draft" isn't actually untouched, so deletion is refused outright
     * (never silently force-deleted — some of these are financial/audit-adjacent records
     * explicitly marked non-cascading elsewhere, e.g. FinancialCalculation/
     * MissionInterventionDraft both have orphanRemoval=false on Mission by deliberate
     * design). Same audit as CLEANUP_ON_MISSION_DELETE above.
     *
     * Extended 2026-09-08 (delete() performance fix) with every remaining
     * `orphanRemoval: true` collection Mission itself declares — MissionClaim (an OPEN-
     * mission claim, structurally impossible pre-deploy), MissionPublication,
     * MissionExecution, SurgeonRatingByInstrumentist, InstrumentistRating,
     * ImplantSubMission, MissionIntervention, MaterialLine, MaterialItemRequest,
     * InterventionTypeRequest, MissionEncodingComment — every one of them a post-deploy or
     * post-encoding artifact, same "never left DRAFT" argument as the original seven. Until
     * now these relied entirely on Doctrine's own per-entity orphanRemoval cascade (fired
     * only inside the removal loop this list now replaces — see delete() below); asserting
     * them empty here first is what makes it safe to bulk-DELETE Mission directly without
     * ever bypassing a real cascade. `outbound_notification` needs no entry (`ON DELETE SET
     * NULL` at the DB level); `service_hours_dispute`/`instrumentist_service` (legacy,
     * unmapped by any current entity) and `surgeon_mission_request.created_mission_id` (a
     * different mission-creation origin, can never reference a generate()'d/CAS-D draft
     * mission) stay out of scope exactly as the original CLEANUP_ON_MISSION_DELETE audit
     * already concluded.
     *
     * @var list<class-string>
     */
    private const PROTECTED_IF_MISSION_TOUCHED = [
        MissingMaterialReport::class,
        MissionExecutionDispute::class,
        EncodingAnomalyReport::class,
        FirmInvoiceLine::class,
        InstrumentistStatementLine::class,
        FinancialCalculation::class,
        MissionInterventionDraft::class,
        MissionClaim::class,
        MissionPublication::class,
        MissionExecution::class,
        SurgeonRatingByInstrumentist::class,
        InstrumentistRating::class,
        ImplantSubMission::class,
        MissionIntervention::class,
        MaterialLine::class,
        MaterialItemRequest::class,
        InterventionTypeRequest::class,
        MissionEncodingComment::class,
    ];

    /**
     * Restores the pre-D-079 DRAFT-delete semantics (removed as an orphaned V1-only route
     * in commit 570a551, "retire Planning V1", without a V2 replacement — see
     * docs/decisions.md D-115): refuses outright if the version itself isn't DRAFT, or if
     * any of its missions already left DRAFT some other way (a partially-published
     * version is never a "simple brouillon" — the manager must resolve that state
     * manually, this is not the place to silently reconcile it). Only ever removes DRAFT
     * missions and the version itself — never a SurgeonSchedulePost, never a published
     * Mission belonging to any other version, never the Absence behind a cleaned-up
     * PlanningAlert. Whole operation is one atomic transaction — any failure rolls back
     * everything, never a partial deletion.
     *
     * Performance (2026-09-08): a draft with many missions (~100) used to issue one
     * individual DELETE per Mission (`$em->remove()` inside a loop, one flush()) — Doctrine
     * never batches entity removal into a single statement, so this was ~100 sequential
     * round trips in one transaction, occasionally slow enough to exceed the frontend's
     * request timeout even though the deletion itself always completed and committed
     * correctly (found via a real browser walkthrough deleting a 97-mission draft: server
     * genuinely finished, but the manager saw a timeout error and a stale "brouillon
     * existant" screen until reloading). `assertNoProtectedArtifacts()` above now also
     * covers every `orphanRemoval: true` collection Mission declares (not just the
     * originally non-cascading ones), which makes it safe to delete every Mission of this
     * version with a single bulk DQL DELETE instead — one statement instead of ~100,
     * same transaction, same 409 guards, zero change to what gets deleted or refused.
     */
    public function delete(PlanningVersion $version, ?User $actor = null): void
    {
        if ($version->getStatus() !== PlanningVersionStatus::DRAFT) {
            throw new PlanningVersionNotDraftException(sprintf(
                'This planning version is %s, not a draft, and cannot be deleted as one.',
                $version->getStatus()->value,
            ));
        }

        $missions = $version->getMissions();
        foreach ($missions as $mission) {
            if ($mission->getStatus() !== MissionStatus::DRAFT) {
                throw new PlanningVersionNotDraftException(
                    'This planning version contains published missions and cannot be deleted as a draft.',
                );
            }
        }

        // D-156 lot 1 — generate() takes over existing DRAFT missions of the scope, including
        // missions a manager created by hand (MissionService::create(), audited
        // MISSION_CREATED_MANUALLY — also the accepted surgeon requests). Deleting the draft
        // used to delete them physically with the generated ones: a mission created in
        // Missions vanished from Missions. They were never this draft's to delete — they are
        // detached (back to "no version", still DRAFT, untouched) and only the generated
        // missions are deleted.
        $manualIds = self::manuallyCreatedMissionIds($this->em, array_map(static fn (Mission $m) => (int) $m->getId(), $missions->toArray()));
        $generated = array_values(array_filter($missions->toArray(), static fn (Mission $m) => !in_array((int) $m->getId(), $manualIds, true)));
        $missionIds = array_map(static fn (Mission $m) => $m->getId(), $generated);

        if ($missionIds !== []) {
            self::assertNoProtectedArtifacts($this->em, $missionIds);
        }

        $manual = array_values(array_filter($missions->toArray(), static fn (Mission $m) => in_array((int) $m->getId(), $manualIds, true)));

        $this->em->wrapInTransaction(function () use ($version, $missionIds, $generated, $manual, $actor): void {
            // Detached first and flushed before the version row is removed (FK).
            foreach ($manual as $mission) {
                $mission->setPlanningVersion(null);
            }
            if ($manual !== []) {
                $this->em->flush();
            }

            // H1 (D-126) — the journal entry is written FIRST, inside this same transaction,
            // while every Mission (and its names) is still loaded: CLEANUP_ON_MISSION_DELETE
            // below physically removes these DRAFT missions together with their AuditEvent,
            // NotificationEvent and PlanningAlert rows (unchanged contract), so this
            // snapshot is what keeps the deletion explainable afterwards. No FK ties
            // activity_event to them, so it survives the DELETEs.
            $this->activity->draftDeleted($version, $generated, PlanningDraftDeletionSource::MANUAL, $actor);

            foreach (self::CLEANUP_ON_MISSION_DELETE as $entityClass) {
                if ($missionIds === []) {
                    break;
                }
                $this->em->createQuery(sprintf('DELETE FROM %s e WHERE e.mission IN (:ids)', $entityClass))
                    ->setParameter('ids', $missionIds)
                    ->execute();
            }

            // MissionConflictWaiver (D-091 follow-up) doesn't fit the generic loop above — it
            // has TWO mission-referencing columns (missionLow/missionHigh, since a waiver is
            // about a *pair*), not one. Found live: authorizing a real double-room conflict on
            // a draft, then deleting that draft, would otherwise hit exactly the same
            // FK-constraint-violation failure mode CLEANUP_ON_MISSION_DELETE's own docblock
            // describes for planning_alert — the waiver row survives the draft, dangling.
            if ($missionIds !== []) {
                $this->em->createQuery('DELETE FROM ' . MissionConflictWaiver::class . ' w WHERE w.missionLow IN (:ids) OR w.missionHigh IN (:ids)')
                    ->setParameter('ids', $missionIds)
                    ->execute();
            }

            if ($missionIds !== []) {
                $this->em->createQuery(sprintf('DELETE FROM %s m WHERE m.id IN (:ids)', Mission::class))
                    ->setParameter('ids', $missionIds)
                    ->execute();
            }
            $this->em->remove($version);
            $this->em->flush();
        });
    }

    /**
     * @param list<int> $missionIds
     */
    private static function assertNoProtectedArtifacts(EntityManagerInterface $em, array $missionIds): void
    {
        foreach (self::PROTECTED_IF_MISSION_TOUCHED as $entityClass) {
            $count = (int) $em->createQuery(sprintf('SELECT COUNT(e) FROM %s e WHERE e.mission IN (:ids)', $entityClass))
                ->setParameter('ids', $missionIds)
                ->getSingleScalarResult();

            if ($count > 0) {
                throw new PlanningVersionNotDraftException(sprintf(
                    'This planning version has %d %s record(s) referencing its missions — a mission that reached this stage should never still be DRAFT, and cannot be deleted as a draft.',
                    $count,
                    (new \ReflectionClass($entityClass))->getShortName(),
                ));
            }
        }
    }

    private function assertDraft(PlanningVersion $version): void
    {
        if ($version->getStatus() !== PlanningVersionStatus::DRAFT) {
            throw new PlanningVersionNotDraftException(sprintf(
                'This planning version is %s, not a draft.',
                $version->getStatus()->value,
            ));
        }
    }

    /**
     * D-115bis follow-up — blocks every draft-mutating action on a group-scoped draft
     * whose scope was only ever RECONSTRUCTED (migration backfill or reopen()'s self-heal),
     * never captured live at generate() time. Deliberately NOT called from reopen() itself
     * (read-only inspection must stay available so a manager can see what a legacy draft
     * contains before deciding) nor from delete() (discarding a legacy draft outright never
     * needs its scope to be certified). A single-site draft, or any SNAPSHOT/CONFIRMED
     * group-scoped one, is entirely unaffected — this only ever fires for RECONSTRUCTED.
     */
    public function assertScopeConfirmed(PlanningVersion $version): void
    {
        if ($version->getScopeSource() === PlanningVersionScopeSource::RECONSTRUCTED) {
            throw new PlanningDraftScopeConfirmationRequiredException($version->getId());
        }
    }

    /**
     * A manager's explicit review of a RECONSTRUCTED scope — the only way a legacy draft's
     * scope can ever become trusted for mutation again. Never auto-fills from the
     * SiteGroup's current membership (same reasoning as $scopeSiteIds itself: that group
     * may have changed since, and may not even be the group this draft was really generated
     * for) — the manager supplies the final site list explicitly, typically pre-filled by
     * the frontend with the reconstructed guess already shown via reopen(), but free to
     * add or remove sites before confirming.
     *
     * @param list<int> $siteIds
     */
    public function confirmScope(PlanningVersion $version, array $siteIds): PlanningVersion
    {
        $this->assertDraft($version);

        if ($version->getScopeSource() === PlanningVersionScopeSource::CONFIRMED) {
            throw new PlanningDraftScopeAlreadyConfirmedException($version->getId());
        }
        if ($version->getScopeSource() !== PlanningVersionScopeSource::RECONSTRUCTED) {
            throw new BadRequestHttpException('Ce brouillon n\'a pas de périmètre reconstruit à confirmer.');
        }
        if ($siteIds === []) {
            throw new BadRequestHttpException('siteIds est requis et ne peut pas être vide.');
        }

        $ids = [];
        foreach ($siteIds as $raw) {
            if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
                throw new BadRequestHttpException('siteIds doit être une liste d\'identifiants numériques.');
            }
            $siteId = (int) $raw;
            if ($this->em->find(Hospital::class, $siteId) === null) {
                throw new BadRequestHttpException(sprintf('Site %d introuvable.', $siteId));
            }
            $ids[$siteId] = $siteId; // de-dup
        }

        $ids = array_values($ids);
        sort($ids);

        $version->setScopeSiteIds($ids);
        $version->setScopeSource(PlanningVersionScopeSource::CONFIRMED);
        $this->em->flush();

        return $version;
    }

    /**
     * D-115bis — a group-scoped draft's own frozen scope, for reopen() only. Never falls
     * back to resolving the SiteGroup's current membership (that would let a later
     * membership change retroactively alter this draft's scope — see PlanningVersion::
     * $scopeSiteIds for why).
     *
     * The migration backfills $scopeSiteIds once for every pre-existing group-scoped
     * DRAFT at deploy time, so this lazy path is normally a no-op for old drafts too. It
     * still exists — and is what tests exercise directly, without needing to simulate
     * migration timing — as a self-healing fallback: reconstructed once here from the
     * version's own persisted DRAFT Missions (never the SiteGroup's current membership)
     * and persisted back, so every later reopen() of the same draft is O(1) again and
     * never re-derives it. Same reconstruction the migration itself performs — safe here
     * specifically because it is scoped to a single already-generated draft's own fixed
     * set of persisted Missions, never used as an ongoing resolution mechanism.
     *
     * The one residual refusal case, explicitly narrower than the old blanket one: a
     * group-scoped draft with zero persisted DRAFT Missions (everything SKIPPED) — there
     * is genuinely nothing to reconstruct its original scope from.
     */
    private function resolveGroupScopeSiteIds(PlanningVersion $version): array
    {
        $snapshot = $version->getScopeSiteIds();
        if ($snapshot !== null && $snapshot !== []) {
            return $snapshot;
        }

        $ids = [];
        foreach ($version->getMissions() as $mission) {
            if ($mission->getStatus() !== MissionStatus::DRAFT) {
                continue;
            }
            $siteId = $mission->getSite()?->getId();
            if ($siteId !== null) {
                $ids[$siteId] = $siteId;
            }
        }

        if (empty($ids)) {
            throw new BadRequestHttpException(
                'La réouverture de ce brouillon multi-sites est impossible : aucune mission n\'y est '
                . 'associée, et son périmètre d\'origine n\'a pas pu être reconstruit (brouillon créé '
                . 'avant D-115bis, sans mission générée à cette époque).',
            );
        }

        $ids = array_values($ids);
        sort($ids);
        $version->setScopeSiteIds($ids);
        // Reconstructed from Missions, exactly like the migration's own backfill — never
        // SNAPSHOT. A site with only SKIPPED occurrences at generate() time would leave no
        // Mission here and silently be missing, so this can never be treated as certain on
        // its own — see PlanningVersionScopeSource and assertScopeConfirmed().
        $version->setScopeSource(PlanningVersionScopeSource::RECONSTRUCTED);
        $this->em->flush();

        return $ids;
    }

    /**
     * CAS C (D-116) — preview()'s line set is built by iterating SurgeonSchedulePost
     * occurrences (see PlanningGeneratorServiceV2::preview()); a one-off addition made
     * via createAdHocMission() has no Post to be re-derived from, so it would
     * silently vanish from every subsequent reopen() — appearing to have been lost —
     * without this step. Appends one line per DRAFT mission of this version that no
     * preview() line already claims (existingMissionId); never touches or duplicates a
     * Post-backed line.
     *
     * D-198 — a mission of a post whose occurrence no longer comes out as a line of its own (its
     * usual surgeon is now absent, the occurrence was cancelled…) keeps its identity, and replaces
     * the « does not take place » line of that same occurrence: one occurrence, one line.
     *
     * @param array<int, array<string, mixed>> &$lines
     */
    private function appendAdHocMissions(PlanningVersion $version, array &$lines): void
    {
        $claimedIds = array_flip(array_filter(array_column($lines, 'existingMissionId')));

        foreach ($version->getMissions() as $mission) {
            if ($mission->getStatus() !== MissionStatus::DRAFT || isset($claimedIds[$mission->getId()])) {
                continue;
            }

            $instrumentist = $mission->getInstrumentist();
            $occurrenceKey = $mission->scheduleOccurrenceKey();
            if ($occurrenceKey !== null) {
                $sameOccurrence = array_filter($lines, static fn (array $l) => ($l['lineKey'] ?? null) === $occurrenceKey);
                if (array_filter($sameOccurrence, static fn (array $l) => $l['status'] !== 'SKIPPED') === []) {
                    $lines = array_diff_key($lines, $sameOccurrence);
                } else {
                    $occurrenceKey = null; // already shown by its line
                }
            }
            $lines[] = [
                'lineKey'                   => $occurrenceKey ?? $mission->getPlanningAdjustment()['key'] ?? 'm' . $mission->getId(),
                'occurrenceDate'            => $occurrenceKey !== null ? $mission->getScheduleOccurrenceDate()?->format('Y-m-d') : null,
                'manual'                    => $mission->isManualPlanningAddition(),
                'existingMissionStatus'     => $mission->getStatus()->value,
                'date'                      => $mission->getStartAt()->format('Y-m-d'),
                // 0 = "no real Post", the same sentinel the editor's own negative-decrementing
                // convention treats as "not a real post" (postId <= 0) — PreviewLineResponse's
                // frozen shape (docs/planning-v2-architecture-freeze.md §B) requires a real int.
                'postId'                    => $occurrenceKey !== null ? (int) $mission->getSchedulePost()?->getId() : 0,
                'surgeonId'                 => $mission->getSurgeon()?->getId(),
                'surgeonName'               => $this->displayName($mission->getSurgeon()),
                'missionType'               => $mission->getType()->value,
                'startTime'                 => $mission->getStartAt()->format('H:i'),
                'endTime'                   => $mission->getEndAt()->format('H:i'),
                'siteId'                    => $mission->getSite()?->getId(),
                'siteName'                  => $mission->getSite()?->getName(),
                'instrumentistId'           => $instrumentist?->getId(),
                'instrumentistName'         => $this->displayName($instrumentist),
                'status'                    => $instrumentist !== null ? 'COVERED' : 'UNCOVERED',
                'existingMissionId'         => $mission->getId(),
                'existingInstrumentistId'   => $instrumentist?->getId(),
                'existingInstrumentistName' => $instrumentist !== null ? $this->displayName($instrumentist) : null,
                'freedFrom'                 => false,
                'surgeonPhotoPath'          => $mission->getSurgeon()?->getProfilePicturePath(),
                'instrumentistPhotoPath'    => $instrumentist?->getProfilePicturePath(),
            ];
        }
        $lines = array_values($lines);
    }

    private function displayName(?User $user): string
    {
        if ($user === null) {
            return '';
        }
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));
        return $name !== '' ? $name : ($user->getEmail() ?? '');
    }

    private function guardInstrumentist(Mission $mission, ?User $candidate, array &$rejected): ?User
    {
        if ($candidate === null) {
            return null;
        }

        // D-196 — under her schedule lock, locking read of her engagements (update()'s transaction).
        $eligibility = $this->em->getConnection()->isTransactionActive()
            ? $this->engagementGuard->evaluateLocked($mission, $candidate)
            : $this->eligibilityService->evaluateForReassignment($mission, $candidate);
        if ($eligibility->eligible) {
            // D-196 — the next lines of this batch are checked against this one too.
            $this->engagementGuard->recordBatchEngagement($mission);

            return $candidate;
        }

        $rejected[] = [
            'missionId'                  => $mission->getId(),
            'date'                       => $mission->getStartAt()?->format('Y-m-d'),
            'requestedInstrumentistId'   => $candidate->getId(),
            'requestedInstrumentistName' => trim(sprintf('%s %s', $candidate->getFirstname() ?? '', $candidate->getLastname() ?? '')) ?: $candidate->getEmail(),
            'reasons'                    => array_map(static fn ($r) => $r->value, $eligibility->reasons),
        ];

        return null;
    }
}
