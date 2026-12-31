<?php

namespace App\Service;

use App\Service\Availability\InstrumentistEngagementGuard;
use App\Service\Availability\InstrumentistCommitmentReader;
use App\Service\Availability\InstrumentistScheduleLock;
use App\Service\Prestation\MultiRoomConfirmationService;
use App\Service\Prestation\PrestationGrouping;

use App\Activity\Recorder\PlanningActivityRecorder;
use App\Entity\Hospital;
use App\Entity\Mission;
use App\Entity\PlanningOccurrenceException;
use App\Entity\PlanningVersion;
use App\Entity\SiteGroup;
use App\Entity\SurgeonSchedulePost;
use App\Entity\User;
use App\Enum\EligibilityReason;
use App\Enum\MissionStatus;
use App\Enum\MissionType;
use App\Enum\OccurrenceExceptionSource;
use App\Enum\OccurrenceExceptionType;
use App\Enum\PlanningVersionScopeSource;
use App\Enum\PlanningVersionStatus;
use App\Enum\SchedulePrecision;
use App\Exception\PlanningAdjustmentsInvalidException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Planning V2 generator: same preview()/generate() contract and status semantics as
 * PlanningGeneratorService (V1), but reads SurgeonSchedulePost + RecurrenceRule +
 * ShiftPeriodConfig instead of PlanningTemplate/PlanningSlot. V1 is untouched — this
 * is a parallel, independently-selectable implementation (no shared code, no shared
 * state) so legacy PAIR/IMPAIR/TOUTES sites keep working unmodified.
 *
 * Reuses PlanningVersion/Mission exactly as V1 does: generate() wraps created/updated
 * missions in a PlanningVersion DRAFT, with zero changes to either entity.
 */
class PlanningGeneratorServiceV2
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PlanningConflictDetectionService $conflictDetection,
        private readonly MissionEligibilityService $eligibilityService,
        private readonly PlanningActivityRecorder $activity,
        private readonly ?MultiRoomConfirmationService $multiRoom = null,
        // D-196 — always autowired; plain unit tests get the real guard.
        ?InstrumentistEngagementGuard $engagementGuard = null,
        ?RecurrenceExpander $recurrence = null,
    ) {
        $this->engagementGuard = $engagementGuard
            ?? new InstrumentistEngagementGuard($em, $eligibilityService, new InstrumentistScheduleLock($em));
        // D-195 — the single, pure recurrence engine (optional only so that hand-built test
        // instances keep working; the container always injects the shared service).
        $this->recurrence = $recurrence ?? new RecurrenceExpander();
    }

    private readonly InstrumentistEngagementGuard $engagementGuard;

    private readonly RecurrenceExpander $recurrence;

    /**
     * D-156 — what the last preview() did for occurrences matched WITHOUT a stable link (by the
     * times): one entry per such claim, with the other missions that were exactly as close
     * (`ambiguousWith`, empty when the choice was clear). Read by app:mission:link-schedule-posts.
     *
     * @var list<array{postId: int, occurrenceDate: string, missionId: int, ambiguousWith: list<int>}>
     */
    private array $unlinkedClaims = [];

    /** @return list<array{postId: int, occurrenceDate: string, missionId: int, ambiguousWith: list<int>}> */
    public function lastUnlinkedClaims(): array
    {
        return $this->unlinkedClaims;
    }

    /**
     * Preview: returns array of preview lines WITHOUT persisting anything.
     * Exactly one of $siteId / $siteGroupId must be provided, unless $explicitSiteIds is
     * given (D-115bis — reopen() of a group-scoped draft), in which case both are ignored.
     *
     * @param int[]|null $explicitSiteIds
     * @return array<int, array{
     *   date: string, postId: int, surgeonId: int, surgeonName: string,
     *   missionType: string, startTime: string, endTime: string,
     *   siteId: int|null, siteName: string|null,
     *   instrumentistId: int|null, instrumentistName: string|null,
     *   status: string, existingMissionId: int|null,
     *   existingInstrumentistId: int|null, existingInstrumentistName: string|null,
     *   freedFrom: bool
     * }>
     */
    public function preview(string $month, ?int $siteId, ?int $siteGroupId, ?int $surgeonId, ?array $explicitSiteIds = null): array
    {
        [$start, $end] = $this->monthRange($month);
        $siteIds        = $this->resolveSiteIds($siteId, $siteGroupId, $explicitSiteIds);
        $from           = $start->format('Y-m-d');
        $to             = $end->format('Y-m-d');

        // ── Fixed, constant query budget (D-036 carried over to V2) ──────────
        // Query 1: all active posts overlapping the month, for the resolved sites
        $allPosts = $this->loadActivePosts($siteIds, $from, $to, $surgeonId);
        // Query 2: all absences overlapping the month → [userId => [[start,end], ...]]
        $absencesByUser = $this->loadAbsencesMap($from, $to);
        // Query 3: existing missions of the period — those of the sites → claim pool; plus,
        // D-196 (B01-4), every mission WITH an instrumentist on ANY site → her blocking
        // engagements (same single query: the preview no longer misses a conflict on a site
        // outside the generation, nor in another site group or planning version).
        [$existingMissionsPool, $missionsByInstrumentist] = $this->loadExistingMissionsPool($from, $to, $siteIds);
        // Query 4: shift-period hour configs for the resolved sites
        $shiftConfigs = $this->loadShiftPeriodConfigs($siteIds);
        // Query 5: one-off occurrence exceptions for these posts (CANCELLED/MOVED/TIME_OVERRIDE/INSTRUMENTIST_OVERRIDE)
        $postIds              = array_map(static fn (SurgeonSchedulePost $p) => $p->getId(), $allPosts);
        [$exceptionsByOriginal, $exceptionsByTargetDate] = $this->loadOccurrenceExceptions($postIds);
        // (+1 query already spent above, inside resolveSiteIds, only when siteGroupId was given)
        // Query 6 (D-152): active incompatible surgeon–instrumentist pairs of these posts' surgeons
        $blockedPairs = $this->eligibilityService->activeIncompatiblePairs(
            array_map(static fn (SurgeonSchedulePost $p) => (int) $p->getSurgeon()->getId(), $allPosts),
        );

        $claimedMissionIds  = [];
        $this->unlinkedClaims = [];
        $previewAssignments = []; // [instId => [[dateStr, startMins, endMins], ...]]
        $lines              = [];

        $current = $start;
        while ($current <= $end) {
            $isoDay = (int) $current->format('N');
            $dayStr = $current->format('Y-m-d');

            foreach ($allPosts as $post) {
                $naturallyActive = $this->isOccurrenceActive($post, $current, $isoDay);
                $exception       = $exceptionsByOriginal[$post->getId() . '_' . $dayStr] ?? null;

                if ($naturallyActive && $exception === null) {
                    $this->emitOccurrenceLine(
                        $post, $current, $dayStr, $post->getInstrumentist(), null, null,
                        $shiftConfigs, $absencesByUser, $existingMissionsPool, $claimedMissionIds,
                        $previewAssignments, $missionsByInstrumentist, $lines, $blockedPairs,
                    );
                    continue;
                }

                if (!$naturallyActive || $exception === null) {
                    continue;
                }

                // An exception exists for this post's natural occurrence on this date.
                // CANCELLED / MOVED both suppress the natural occurrence entirely — the
                // recurring rule and every other occurrence are untouched either way.
                if ($exception->getType() === OccurrenceExceptionType::CANCELLED) {
                    // D-103 (Lot 3) — a manager's manual cancellation stays silent (pre-
                    // existing behavior, unchanged): they already know why. An automatic
                    // surgeon-absence neutralization instead surfaces explicitly (SKIPPED),
                    // so the line doesn't just vanish without explanation.
                    if ($exception->getSource() === OccurrenceExceptionSource::SURGEON_ABSENCE) {
                        $this->emitSurgeonAbsenceNeutralizedLine($post, $current, $shiftConfigs, $lines);
                    }
                    continue;
                }
                if ($exception->getType() === OccurrenceExceptionType::MOVED) {
                    continue;
                }

                if ($exception->getType() === OccurrenceExceptionType::TIME_OVERRIDE) {
                    $this->emitOccurrenceLine(
                        $post, $current, $dayStr, $post->getInstrumentist(),
                        $exception->getOverrideStartTime(), $exception->getOverrideEndTime(),
                        $shiftConfigs, $absencesByUser, $existingMissionsPool, $claimedMissionIds,
                        $previewAssignments, $missionsByInstrumentist, $lines, $blockedPairs,
                    );
                    continue;
                }

                // INSTRUMENTIST_OVERRIDE
                $this->emitOccurrenceLine(
                    $post, $current, $dayStr, $exception->getOverrideInstrumentist(), null, null,
                    $shiftConfigs, $absencesByUser, $existingMissionsPool, $claimedMissionIds,
                    $previewAssignments, $missionsByInstrumentist, $lines, $blockedPairs,
                );
            }

            // Occurrences MOVED into this date from elsewhere — the post's own recurrence
            // rule would not naturally fire today, but the exception relocates it here.
            foreach ($exceptionsByTargetDate[$dayStr] ?? [] as $exception) {
                $post = $exception->getPost();
                $this->emitOccurrenceLine(
                    $post, $current, $dayStr, $post->getInstrumentist(),
                    $exception->getOverrideStartTime(), $exception->getOverrideEndTime(),
                    $shiftConfigs, $absencesByUser, $existingMissionsPool, $claimedMissionIds,
                    $previewAssignments, $missionsByInstrumentist, $lines, $blockedPairs,
                    $exception->getOccurrenceDate()->format('Y-m-d'),
                );
            }

            $current = $current->modify('+1 day');
        }

        $lines = $this->resolveFreedInstrumentists($lines, $blockedPairs);
        // D-156 — multi-room groups proposed by the posts: to confirm (or reorganise) before
        // deploy. A fresh preview has no draft, hence no confirmation yet; reopen() re-annotates
        // against the draft's own confirmations (MultiRoomConfirmationService).
        PrestationGrouping::annotatePreviewLines($lines);
        foreach ($lines as &$line) {
            $line['multiRoomConfirmation'] = $line['multiRoomGroupKey'] !== null ? 'REQUIRED' : null;
        }
        unset($line);

        return $lines;
    }

    /**
     * Builds a single preview line for one post occurring on one date, applying any
     * per-occurrence instrumentist/time override, then appends it to $lines. Shared by
     * natural occurrences, TIME_OVERRIDE/INSTRUMENTIST_OVERRIDE occurrences, and
     * MOVED-in occurrences — they all become the same kind of line once their effective
     * instrumentist/time is resolved.
     */
    private function emitOccurrenceLine(
        SurgeonSchedulePost $post,
        \DateTimeImmutable $current,
        string $dayStr,
        ?User $effectiveInstrumentist,
        ?\DateTimeImmutable $overrideStartTime,
        ?\DateTimeImmutable $overrideEndTime,
        array $shiftConfigs,
        array $absencesByUser,
        array &$existingMissionsPool,
        array &$claimedMissionIds,
        array &$previewAssignments,
        array $missionsByInstrumentist,
        array &$lines,
        array $blockedPairs = [],
        ?string $occurrenceDate = null,
    ): void {
        $site = $post->getSite();
        // D-156 — identity of this occurrence: its post and ORIGINAL date (a MOVED occurrence
        // keeps the date it was moved from), carried by the line and stored on the mission.
        $occurrenceDate ??= $dayStr;

        if ($overrideStartTime !== null && $overrideEndTime !== null) {
            $startTime = $overrideStartTime;
            $endTime   = $overrideEndTime;
        } else {
            $configKey = $site->getId() . '_' . $post->getPeriod()->value;
            if (!isset($shiftConfigs[$configKey])) {
                throw new \DomainException(sprintf(
                    'Aucune configuration ShiftPeriodConfig pour le site %d / période %s — impossible de générer le poste %d.',
                    $site->getId(),
                    $post->getPeriod()->value,
                    $post->getId(),
                ));
            }
            [$startTime, $endTime] = $shiftConfigs[$configKey];
        }

        $surgeon     = $post->getSurgeon();
        $surgeonName = $this->displayName($surgeon);

        $surgeonAbsent = $this->isAbsentFast($surgeon->getId(), $dayStr, $absencesByUser);
        if ($surgeonAbsent) {
            $lines[] = $this->buildLine(
                $current, $post, $site, $surgeonName, $startTime, $endTime,
                $effectiveInstrumentist, 'SKIPPED', null,
                occurrenceDate: $occurrenceDate,
            );
            return;
        }

        $instrumentistAbsent = $effectiveInstrumentist !== null
            && $this->isAbsentFast($effectiveInstrumentist->getId(), $dayStr, $absencesByUser);
        $slotInstrumentist = $instrumentistAbsent ? null : $effectiveInstrumentist;

        $existingMission = $this->claimMission(
            $existingMissionsPool, $claimedMissionIds,
            $surgeon, $site, $current, $startTime, $slotInstrumentist, $endTime,
            $post, $occurrenceDate,
        );

        // D-125 — a pre-existing Mission that is already published/operational (created
        // manually or from an accepted surgeon request before this month was generated, or
        // surviving from an earlier deploy) is never modified by generate() (R-01: only DRAFT
        // missions are adopted/updated). The line must therefore show that reality — its own
        // instrumentist, times and coverage — instead of pretending the post's default
        // instrumentist will be applied (the former MODIFIED line generate() then silently
        // skipped). Its instrumentist is already in $missionsByInstrumentist, so any other
        // slot wanting the same person is still reported as CONFLICT by hasConflictFast().
        if ($existingMission !== null && self::isOperational($existingMission)) {
            $existingInst = $existingMission->getInstrumentist();
            // D-152 — a published mission still affected to an incompatible pair (its open
            // SURGEON_INCOMPATIBILITY alert is treated in the Alertes tab) is never shown "OK".
            $existingBlocked = $existingInst !== null
                && isset($blockedPairs[$surgeon->getId() . '-' . $existingInst->getId()]);
            $lines[] = $this->buildLine(
                $current, $post, $site, $surgeonName,
                $existingMission->getStartAt() ?? $startTime, $existingMission->getEndAt() ?? $endTime,
                $existingInst, $existingBlocked ? 'CONFLICT' : ($existingInst !== null ? 'COVERED' : 'UNCOVERED'), $existingMission->getId(),
                null, $existingMission->getStatus(),
                $existingBlocked ? EligibilityReason::SURGEON_INCOMPATIBILITY->value : null,
                $occurrenceDate,
            );
            $lines[array_key_last($lines)] = array_merge($lines[array_key_last($lines)], self::missionSlotValues($existingMission, $this->displayName($existingMission->getSurgeon())));
            return;
        }

        $status                       = 'UNCOVERED';
        $existingMissionInstrumentist = null;
        // D-152 — the post's (or override's) instrumentist is incompatible with its surgeon: the
        // line is a CONFLICT tagged SURGEON_INCOMPATIBILITY, never "OK". The instrumentist stays
        // on the line so the post is identifiable and the manager can correct it; generate()
        // never persists the pair (guardInstrumentist() → mission without instrumentist,
        // reported in rejectedAssignments) and the slot is never reserved for her below.
        $blocked = $slotInstrumentist !== null
            && isset($blockedPairs[$surgeon->getId() . '-' . $slotInstrumentist->getId()]);

        if ($blocked) {
            $status = 'CONFLICT';
        } elseif ($existingMission !== null) {
            $existingMissionInstrumentist = $existingMission->getInstrumentist();

            if ($existingMissionInstrumentist === null && $slotInstrumentist === null) {
                $status = 'COVERED';
            } elseif ($existingMissionInstrumentist?->getId() === $slotInstrumentist?->getId()) {
                $status = 'COVERED';
            } else {
                $status = 'MODIFIED';
            }
        } elseif ($slotInstrumentist !== null) {
            $instId        = $slotInstrumentist->getId();
            $slotStartMins = $this->hhmm2mins($startTime->format('H:i'));
            $slotEndMins   = $this->hhmm2mins($endTime->format('H:i'));

            // D-156 — two BLOC slots of the same surgeon on the same site, same day, with the
            // same instrumentist are one multi-room prestation, never a CONFLICT (same rule
            // as PrestationGrouping::isMultiRoomSlot(), for slots not yet missions).
            $isBlock = $post->getType() === MissionType::BLOCK;
            $intraConflict = false;
            foreach ($previewAssignments[$instId] ?? [] as [$aDate, $aStart, $aEnd, $aSurgeonId, $aSiteId, $aBlock]) {
                if ($aDate === $dayStr && $slotStartMins < $aEnd && $slotEndMins > $aStart
                    && !($isBlock && $aBlock && $aSurgeonId === $surgeon->getId() && $aSiteId === $site->getId())) {
                    $intraConflict = true;
                    break;
                }
            }

            if ($intraConflict) {
                $status = 'CONFLICT';
            } else {
                $startAt = $current->setTime((int) $startTime->format('H'), (int) $startTime->format('i'));
                $endAt   = $current->setTime((int) $endTime->format('H'), (int) $endTime->format('i'));
                $hasConflict = $this->hasConflictFast($slotInstrumentist, $startAt, $endAt, $missionsByInstrumentist, $surgeon, $site, $post->getType());

                if ($hasConflict) {
                    $status = 'CONFLICT';
                } else {
                    $status = 'COVERED';
                    $previewAssignments[$instId][] = [$dayStr, $slotStartMins, $slotEndMins, $surgeon->getId(), $site->getId(), $isBlock];
                }
            }
        } else {
            $status = 'UNCOVERED';
        }

        $lines[] = $this->buildLine(
            $current, $post, $site, $surgeonName, $startTime, $endTime,
            $slotInstrumentist, $status, $existingMission?->getId(),
            $status === 'MODIFIED' ? $existingMissionInstrumentist : null,
            $existingMission?->getStatus(),
            $blocked ? EligibilityReason::SURGEON_INCOMPATIBILITY->value : null,
            $occurrenceDate,
        );
        // D-198 — an existing DRAFT mission is shown with ITS surgeon, site and times: they are what
        // is persisted (generate() never rewrites them unasked), and what will be published.
        if ($existingMission !== null && $existingMission->getStatus() === MissionStatus::DRAFT) {
            $lines[array_key_last($lines)] = array_merge($lines[array_key_last($lines)], self::missionSlotValues($existingMission, $this->displayName($existingMission->getSurgeon())));
        }
    }

    /**
     * D-198 — surgeon, site, date and times of a line, read from its mission.
     *
     * @return array<string, mixed>
     */
    public static function missionSlotValues(Mission $mission, string $surgeonName): array
    {
        return [
            'date'             => $mission->getStartAt()->format('Y-m-d'),
            'surgeonId'        => $mission->getSurgeon()->getId(),
            'surgeonName'      => $surgeonName,
            'surgeonPhotoPath' => $mission->getSurgeon()->getProfilePicturePath(),
            'siteId'           => $mission->getSite()->getId(),
            'siteName'         => $mission->getSite()->getName(),
            'startTime'        => $mission->getStartAt()->format('H:i'),
            'endTime'          => $mission->getEndAt()->format('H:i'),
        ];
    }

    /**
     * D-125 — a Mission generate() will never touch: anything past DRAFT except CANCELLED
     * (a cancelled Mission keeps its pre-D-125 preview treatment, unchanged by this lot).
     */
    private static function isOperational(Mission $mission): bool
    {
        return !in_array($mission->getStatus(), [MissionStatus::DRAFT, MissionStatus::CANCELLED, MissionStatus::REJECTED], true);
    }

    /**
     * D-103 (Lot 3) — a Post occurrence neutralized before generation ever ran (no Mission
     * exists yet) surfaces in Preview the same way an absence-driven skip inside the
     * current month's natural computation already does: status SKIPPED, so the manager
     * sees why the slot is missing instead of the line silently disappearing. Unlike the
     * natural-occurrence path, this does NOT re-check isAbsentFast() — the
     * PlanningOccurrenceException itself is the authoritative, already-computed record
     * (it may outlive a later-shortened absence; restoring it is Lot 4's job, this lot
     * only ever surfaces what was decided at the time the absence was created/updated).
     */
    private function emitSurgeonAbsenceNeutralizedLine(
        SurgeonSchedulePost $post,
        \DateTimeImmutable $current,
        array $shiftConfigs,
        array &$lines,
    ): void {
        $site      = $post->getSite();
        $configKey = $site->getId() . '_' . $post->getPeriod()->value;
        if (!isset($shiftConfigs[$configKey])) {
            // No shift config for this site/period — nothing sensible to render; the
            // occurrence stays silently absent from Preview, same as before this lot.
            return;
        }
        [$startTime, $endTime] = $shiftConfigs[$configKey];

        $lines[] = $this->buildLine(
            $current, $post, $site, $this->displayName($post->getSurgeon()), $startTime, $endTime,
            $post->getInstrumentist(), 'SKIPPED', null,
        );
    }

    /**
     * Deterministic SHA-256 fingerprint of the planning inputs for the scope.
     * Runs 3 queries independently of preview(). Used as previewVersion token.
     *
     * @param int[]|null $explicitSiteIds D-115bis — see preview().
     */
    public function computePreviewVersion(string $month, ?int $siteId, ?int $siteGroupId, ?array $explicitSiteIds = null): string
    {
        [$periodStart, $periodEnd] = $this->monthRange($month);
        $siteIds = $this->resolveSiteIds($siteId, $siteGroupId, $explicitSiteIds);
        $from    = $periodStart->format('Y-m-d');
        $to      = $periodEnd->format('Y-m-d');

        $allPosts       = $this->loadActivePosts($siteIds, $from, $to, null);
        $absencesByUser = $this->loadAbsencesMap($from, $to);
        $shiftConfigs   = $this->loadShiftPeriodConfigs($siteIds);

        // D-198 — also covers each post's type, period and instrumentist, and its exceptions.
        return hash('sha256', json_encode([
            $this->hashPreviewInputs($allPosts, $absencesByUser, $shiftConfigs),
            $this->hashOccurrenceInputs($allPosts, $from, $to),
        ], \JSON_THROW_ON_ERROR));
    }

    /**
     * Does $stored (PlanningVersion::previewHash) still describe the current planning inputs?
     * D-198 — a draft generated before the fingerprint was extended carries the former one: it is
     * still compared with the former computation, so no existing draft becomes « divergent » only
     * because the computation changed.
     */
    public function matchesPreviewVersion(string $stored, string $month, ?int $siteId, ?array $explicitSiteIds = null): bool
    {
        if ($stored === $this->computePreviewVersion($month, $siteId, null, $explicitSiteIds)) {
            return true;
        }
        [$periodStart, $periodEnd] = $this->monthRange($month);
        $siteIds = $this->resolveSiteIds($siteId, null, $explicitSiteIds);
        $from    = $periodStart->format('Y-m-d');
        $to      = $periodEnd->format('Y-m-d');

        return $stored === $this->hashPreviewInputs(
            $this->loadActivePosts($siteIds, $from, $to, null),
            $this->loadAbsencesMap($from, $to),
            $this->loadShiftPeriodConfigs($siteIds),
        );
    }

    /**
     * @param SurgeonSchedulePost[] $allPosts
     * @return array<string, list<int|string|null>>
     */
    private function hashOccurrenceInputs(array $allPosts, string $from, string $to): array
    {
        $data = [];
        foreach ($allPosts as $post) {
            $data['p' . $post->getId()] = [$post->getType()->value, $post->getPeriod()->value, $post->getInstrumentist()?->getId()];
        }
        [$byOriginal] = $this->loadOccurrenceExceptions(array_map(static fn (SurgeonSchedulePost $p) => $p->getId(), $allPosts));
        foreach ($byOriginal as $key => $exception) {
            $inMonth = static fn (?\DateTimeImmutable $d) => $d !== null && $d->format('Y-m-d') >= $from && $d->format('Y-m-d') <= $to;
            if (!$inMonth($exception->getOccurrenceDate()) && !$inMonth($exception->getOverrideDate())) {
                continue;
            }
            $data['e' . $key] = [
                $exception->getType()->value,
                $exception->getOverrideDate()?->format('Y-m-d'),
                $exception->getOverrideStartTime()?->format('H:i'),
                $exception->getOverrideEndTime()?->format('H:i'),
                $exception->getOverrideInstrumentist()?->getId(),
            ];
        }
        ksort($data);

        return $data;
    }

    private function hashPreviewInputs(array $allPosts, array $absencesByUser, array $shiftConfigs): string
    {
        $postData = [];
        foreach ($allPosts as $post) {
            $rule       = $post->getRecurrence();
            $weekdays   = $rule->getWeekdays();
            sort($weekdays);
            $monthWeeks = $rule->getMonthWeeks();
            sort($monthWeeks);
            $postData[] = [
                'id'         => $post->getId(),
                'surgeonId'  => $post->getSurgeon()->getId(),
                'siteId'     => $post->getSite()->getId(),
                'startDate'  => $post->getStartDate()->format('Y-m-d'),
                'endDate'    => $post->getEndDate()?->format('Y-m-d'),
                'frequency'  => $rule->getFrequency()->value,
                'interval'   => $rule->getInterval(),
                'anchorDate' => $rule->getAnchorDate()->format('Y-m-d'),
                'weekdays'   => $weekdays,
                'monthWeeks' => $monthWeeks,
            ];
            // D-195 — only when set, so that the fingerprint of an unclassified (legacy) post is
            // unchanged by the new column.
            if ($rule->getWeekPattern() !== null) {
                $postData[array_key_last($postData)]['weekPattern'] = $rule->getWeekPattern()->value;
            }
        }
        usort($postData, static fn (array $a, array $b) => $a['id'] <=> $b['id']);

        $absenceData = [];
        foreach ($absencesByUser as $userId => $ranges) {
            foreach ($ranges as [$s, $e]) {
                $absenceData[] = ['u' => $userId, 's' => $s, 'e' => $e];
            }
        }
        usort($absenceData, static fn (array $a, array $b) => $a['u'] <=> $b['u'] ?: strcmp($a['s'], $b['s']));

        $shiftData = [];
        foreach ($shiftConfigs as $key => [$tStart, $tEnd]) {
            $shiftData[$key] = [
                's' => $tStart instanceof \DateTimeInterface ? $tStart->format('H:i') : (string) $tStart,
                'e' => $tEnd instanceof \DateTimeInterface ? $tEnd->format('H:i') : (string) $tEnd,
            ];
        }
        ksort($shiftData);

        return hash('sha256', json_encode([$postData, $absenceData, $shiftData], \JSON_THROW_ON_ERROR));
    }

    /**
     * Generate: create/update missions and wrap them in a PlanningVersion DRAFT.
     * Reuses PlanningVersion and Mission exactly as V1's generate() does.
     *
     * When $overrideLines is provided (Alternative A — Preview Editor), the caller
     * supplies the final edited lines directly; the internal preview() call is skipped.
     * R-01 (never touch non-DRAFT missions) is enforced in both modes.
     *
     * @return array{versionId: int, created: int, updated: int, skipped: int}
     */
    public function generate(string $month, ?int $siteId, ?int $siteGroupId, ?int $surgeonId, User $generatedBy, ?array $overrideLines = null): array
    {
        if ($overrideLines !== null) {
            $lines = $overrideLines;
        } else {
            $lines = $this->preview($month, $siteId, $siteGroupId, $surgeonId);
        }
        [$start, $end] = $this->monthRange($month);

        $version = new PlanningVersion();
        $version->setPeriodStart($start);
        $version->setPeriodEnd($end);
        $version->setGeneratedBy($generatedBy);
        $version->setStatus(PlanningVersionStatus::DRAFT);
        // CAS D (D-115) — snapshot for divergence detection on reopen, never for blocking.
        $version->setPreviewHash($this->computePreviewVersion($month, $siteId, $siteGroupId));

        // A group-wide version still stores site=null (same "no site filter" bucket V1
        // uses) — but D-115bis now also freezes exactly which sites that meant at this
        // moment, so a later reopen() never depends on the SiteGroup's *current*
        // (mutable) membership. $siteGroup itself is purely informational/display.
        if ($siteId !== null) {
            $version->setSite($this->em->find(Hospital::class, $siteId));
        } elseif ($siteGroupId !== null) {
            $version->setSiteGroup($this->em->find(SiteGroup::class, $siteGroupId));
            $version->setScopeSiteIds($this->resolveSiteIds($siteId, $siteGroupId));
            // Captured live from SiteGroupMembership right above — always exact, never
            // needs a manager's confirmation (contrast PlanningDraftService's legacy
            // RECONSTRUCTED path, built from persisted Missions after the fact).
            $version->setScopeSource(PlanningVersionScopeSource::SNAPSHOT);
        }

        $version->setVersionNumber($this->nextVersionNumber($siteId, $start, $end));

        $this->em->persist($version);

        // H1 (D-126) — the version, its missions and its PLANNING_GENERATED journal entry
        // commit together: a generated version never exists without its trace (nor the
        // reverse). Plain connection-level transaction (not wrapInTransaction()).
        // D-196 — opened BEFORE the lines are built: every instrumentist written on a new or
        // updated DRAFT is locked (InstrumentistScheduleLock) and re-read under that lock in
        // this very transaction (guardInstrumentist()), never checked then written apart.
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            // D-196 — the whole batch's instrumentists locked up front, by ascending id: two
            // batches (or a batch and a single assignment) never wait on each other in a cycle.
            $this->engagementGuard->lock(...array_values(array_filter(array_map(
                static fn (array $l) => isset($l['instrumentistId']) ? (int) $l['instrumentistId'] : null,
                $lines,
            ))));
            // D-196 — two lines of this batch never give one person overlapping missions.
            $this->engagementGuard->beginBatch();

            $created  = 0;
            $updated  = 0;
            $skipped  = 0;
            $rejected = [];
            // D-156 — multi-room confirmations decided in the editor: groups confirmed there
            // (multiRoomConfirmedKey) and missions the manager staffed himself (never asked to
            // confirm a decision he just took). Recorded once the missions exist.
            $confirmedKeys    = [];
            $explicitMissions = [];
            // D-198 — occurrences the manager removed: never recreated by a later save or reopen.
            $version->setRemovedOccurrences(self::removedOccurrenceKeys($lines));
            // D-198 — an existing DRAFT mission taken over by this generation leaves with its removed
            // occurrence, before any check: its instrumentist is free for the other lines. A mission
            // created by hand in Missions is never this planning's to delete (D-156).
            $removedMissions = [];
            foreach ($lines as $line) {
                if (($line['removed'] ?? false) === true && ($line['existingMissionId'] ?? null) !== null) {
                    $mission = $this->em->find(Mission::class, $line['existingMissionId']);
                    if ($mission !== null && $mission->getStatus() === MissionStatus::DRAFT) {
                        $removedMissions[(int) $mission->getId()] = $mission;
                    }
                }
            }
            foreach (PlanningDraftService::manuallyCreatedMissionIds($this->em, array_keys($removedMissions)) as $manualId) {
                unset($removedMissions[$manualId]);
            }
            foreach ($removedMissions as $mission) {
                PlanningDraftService::removeDraftMission($this->em, $mission);
            }
            // D-198 — existing DRAFT missions the manager modified get their new slot before any
            // instrumentist is checked (two lines may exchange theirs).
            foreach ($lines as $line) {
                if (($line['adjusted'] ?? false) && $line['status'] !== 'SKIPPED' && ($line['existingMissionId'] ?? null) !== null) {
                    $mission = $this->em->find(Mission::class, $line['existingMissionId']);
                    if ($mission !== null && $mission->getStatus() === MissionStatus::DRAFT) {
                        $this->applyAdjustedSlot($mission, $line);
                    }
                }
            }
            $this->em->flush();

            foreach ($lines as $line) {
                if (is_string($line['multiRoomConfirmedKey'] ?? null) && $line['status'] !== 'SKIPPED') {
                    $confirmedKeys[$line['multiRoomConfirmedKey']] = true;
                }
                if ($line['status'] === 'SKIPPED') {
                    $skipped++;
                    continue;
                }

                // Override mode: the editor's explicit decision — always sync instrumentist, enforce R-01.
                if ($overrideLines !== null && ($line['existingMissionId'] ?? null) !== null) {
                    $mission = $this->em->find(Mission::class, $line['existingMissionId']);
                    if ($mission === null || $mission->getStatus() !== MissionStatus::DRAFT) {
                        $skipped++;
                        continue;
                    }
                    $mission->setPlanningVersion($version);
                    $this->adoptOccurrenceLink($mission, $line);
                    $newInstrumentist = ($line['instrumentistId'] ?? null) !== null
                        ? $this->em->find(User::class, $line['instrumentistId'])
                        : null;
                    $newInstrumentist = $this->guardInstrumentist($mission, $newInstrumentist, $rejected);
                    self::assertAdjustmentAccepted($line, $newInstrumentist, $rejected);
                    $mission->setInstrumentist($newInstrumentist);
                    if ($newInstrumentist !== null && $this->isExplicitAssignment($line)) {
                        $explicitMissions[] = $mission;
                    }
                    $updated++;
                    continue;
                }

                if ($line['existingMissionId'] !== null && $line['status'] === 'MODIFIED') {
                    $mission = $this->em->find(Mission::class, $line['existingMissionId']);
                    if ($mission !== null) {
                        if ($mission->getStatus() !== MissionStatus::DRAFT) {
                            $skipped++;
                            continue;
                        }
                        $newInstrumentist = $line['instrumentistId'] !== null
                            ? $this->em->find(User::class, $line['instrumentistId'])
                            : null;
                        $newInstrumentist = $this->guardInstrumentist($mission, $newInstrumentist, $rejected);
                        $mission->setInstrumentist($newInstrumentist);
                        $mission->setPlanningVersion($version);
                        $this->adoptOccurrenceLink($mission, $line);
                        $updated++;
                    }
                    continue;
                }

                if ($line['existingMissionId'] !== null) {
                    $mission = $this->em->find(Mission::class, $line['existingMissionId']);
                    if ($mission !== null && $mission->getStatus() === MissionStatus::DRAFT) {
                        $mission->setPlanningVersion($version);
                        $this->adoptOccurrenceLink($mission, $line);

                        if (($line['freedFrom'] ?? false) && $line['instrumentistId'] !== null && $mission->getInstrumentist() === null) {
                            $freed = $this->em->find(User::class, $line['instrumentistId']);
                            $freed = $this->guardInstrumentist($mission, $freed, $rejected);
                            if ($freed !== null) {
                                $mission->setInstrumentist($freed);
                                $updated++;
                                continue;
                            }
                        }
                    }
                    $skipped++;
                    continue;
                }

                $mission = $this->createMissionFromLine($line, $version, $generatedBy, $rejected);
                if ($mission === null) { $skipped++; continue; }

                $this->em->persist($mission);
                if ($mission->getInstrumentist() !== null && $this->isExplicitAssignment($line)) {
                    $explicitMissions[] = $mission;
                }
                $created++;
            }

            $result = [
                'versionId'           => null,
                'created'             => $created,
                'updated'             => $updated,
                'skipped'             => $skipped,
                'rejectedAssignments' => $rejected,
            ];

            $this->em->flush();
            $this->multiRoom?->recordFromSave($version, $confirmedKeys, $explicitMissions, $generatedBy);
            $result['versionId'] = $version->getId();
            $this->activity->generated($version, array_values($lines), $result, $overrideLines !== null, $generatedBy);
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        } finally {
            $this->engagementGuard->endBatch();
        }

        // D-091 — surface cross-site conflicts as PlanningAlert rows right after
        // generation, so the manager sees them in the Alertes tab before ever attempting
        // to deploy (deploy() re-checks and BLOCKS on them regardless — this is visibility,
        // not the enforcement gate). Bulk/pool-based: one extra preload query for the whole
        // version's period, not per-mission, to stay within the fixed-query-budget
        // discipline the rest of this generator already follows.
        // D-198 — alerts only: no manager is notified while a planning is being constructed.
        $this->conflictDetection->syncAlertsForVersion($version, notify: false);

        return $result;
    }

    /**
     * D-101 — Niveau 1 prevention, cas Sophie Collette. overrideLines carries whatever the
     * editor currently holds (the shipped Preview Editor always sends the full line set —
     * previewVersion invalidation only catches a STALE preview, never guarantees the
     * instrumistant on a given line is still compatible with the CURRENT database absences/
     * conflicts). Revalidating here — the one place every instrumentist actually gets
     * persisted onto a Mission by this method — closes every call site at once instead of
     * duplicating the check per branch.
     *
     * Never blocks generate(): an ineligible candidate is silently downgraded to "no
     * instrumentist" (the line stays/becomes UNCOVERED) rather than aborting the whole
     * month, but the rejection itself is never silent — it's recorded in $rejected and
     * returned to the caller so the frontend can surface it to the manager.
     *
     * @param array<int,array<string,mixed>> $rejected
     */
    private function guardInstrumentist(Mission $mission, ?User $candidate, array &$rejected): ?User
    {
        if ($candidate === null) {
            return null;
        }

        // D-196 — inside the writing transaction (generate(), PlanningDraftService::update()):
        // under her schedule lock, locking read of her engagements on every site.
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
            'requestedInstrumentistName' => $this->displayName($candidate),
            'reasons'                    => array_map(static fn ($r) => $r->value, $eligibility->reasons),
        ];

        return null;
    }

    /**
     * Builds one new DRAFT Mission from a preview/override line — extracted so both
     * generate() (a fresh occurrence with no existingMissionId) and PlanningDraftService
     * (CAS D — a line added to an already-persisted draft since it was first generated,
     * e.g. a new SurgeonSchedulePost) create missions the exact same way. Returns null
     * (caller counts as skipped) when the post/surgeon/site referenced by the line can no
     * longer be resolved — never throws, matching generate()'s existing defensive style.
     */
    /**
     * D-156 — the line's instrumentist is the manager's own choice in the editor, not the
     * one its recurring post proposes (an ad-hoc line, postId <= 0, always is).
     *
     * @param array<string, mixed> $line
     */
    public function isExplicitAssignment(array $line): bool
    {
        $instrumentistId = $line['instrumentistId'] ?? null;
        // A "freed" instrumentist is proposed by the generator itself (second pass), not chosen.
        if ($instrumentistId === null || ($line['freedFrom'] ?? false) === true) {
            return false;
        }
        $postId = (int) ($line['postId'] ?? 0);
        if ($postId <= 0) {
            return true;
        }
        $post = $this->em->find(SurgeonSchedulePost::class, $postId);

        return $post === null || $post->getInstrumentist()?->getId() !== (int) $instrumentistId;
    }

    /**
     * D-198 — keys ("postId_Y-m-d") of the occurrences the manager removed from this construction.
     *
     * @param array<int, array<string, mixed>> $lines
     * @return list<string>
     */
    public static function removedOccurrenceKeys(array $lines): array
    {
        $keys = [];
        foreach ($lines as $line) {
            if (($line['removed'] ?? false) === true && (int) ($line['postId'] ?? 0) > 0) {
                $keys[] = self::occurrenceKeyOf($line);
            }
        }

        return $keys;
    }

    /** @param array<string, mixed> $line */
    public static function occurrenceKeyOf(array $line): string
    {
        return $line['postId'] . '_' . self::occurrenceDateOf($line)->format('Y-m-d');
    }

    /**
     * D-198 — writes a line's surgeon, site and times on its DRAFT mission (never on the recurring
     * post). The instrumentist is taken off: the caller gives it back through guardInstrumentist(),
     * checked against the new slot.
     *
     * @param array<string, mixed> $line composed by PlanningConstructionService, never by the client
     */
    public function applyAdjustedSlot(Mission $mission, array $line): void
    {
        $surgeon = $this->em->find(User::class, $line['surgeonId']);
        $site    = $this->em->find(Hospital::class, $line['siteId']);
        if ($surgeon === null || $site === null) {
            throw new PlanningAdjustmentsInvalidException([$line]);
        }
        $mission->setSurgeon($surgeon);
        $mission->setSite($site);
        $this->setLineTimes($mission, $line);
        $mission->setInstrumentist(null);
        $this->setModificationMark($mission, $line);
    }

    /** @param array<string, mixed> $line */
    private function setModificationMark(Mission $mission, array $line): void
    {
        if ($mission->isManualPlanningAddition()) {
            return;
        }
        $mission->setPlanningAdjustment(($line['modified'] ?? false) === true && is_array($line['initial'] ?? null)
            ? ['initial' => array_intersect_key($line['initial'], array_flip(PlanningConstructionService::FIELDS))]
            : null);
    }

    /** @param array<string, mixed> $line */
    private function setLineTimes(Mission $mission, array $line): void
    {
        // Same Brussels wall-clock construction as createMissionFromLine() — see D-066.
        $day = new \DateTimeImmutable($line['date'], new \DateTimeZone(\App\Doctrine\Type\BusinessDateTimeImmutableType::BUSINESS_TIMEZONE));
        [$h1, $m1] = explode(':', $line['startTime']);
        [$h2, $m2] = explode(':', $line['endTime']);
        $mission->setStartAt($day->setTime((int) $h1, (int) $m1));
        $mission->setEndAt($day->setTime((int) $h2, (int) $m2));
    }

    /**
     * D-198 — a person the manager put on a line himself is never silently dropped: when the
     * check under lock refuses her after all (concurrent change), nothing is saved.
     *
     * @param array<string, mixed> $line
     * @param array<int, array<string, mixed>> $rejected
     */
    public static function assertAdjustmentAccepted(array $line, ?User $accepted, array $rejected): void
    {
        if (($line['adjusted'] ?? false) !== true || ($line['instrumentistId'] ?? null) === null || $accepted !== null) {
            return;
        }
        $reasons = ($rejected[array_key_last($rejected)] ?? [])['reasons'] ?? [];
        $line['issues'][] = [
            'code'     => 'INSTRUMENTIST_REFUSED',
            'severity' => PlanningConstructionService::BLOCKING,
            'field'    => 'instrumentistId',
            'message'  => "L'instrumentiste choisi n'est plus disponible pour ce créneau.",
            'reasons'  => $reasons,
        ];
        throw new PlanningAdjustmentsInvalidException([$line]);
    }

    /**
     * CAS C (D-116) / D-198 — a one-off addition of the construction editor, never tied to a
     * SurgeonSchedulePost (never invent a Post for a punctual add), and marked as such so that no
     * recurring post claims it as its own occurrence. The mission stays DRAFT, pre-publication:
     * no AuditEvent, no message — same convention as every other draft line.
     *
     * @param array<string, mixed> $line
     * @param array<int, array<string, mixed>> $rejected
     */
    public function createAdHocMission(array $line, PlanningVersion $version, User $actor, array &$rejected): ?Mission
    {
        $site    = ($line['siteId'] ?? null) !== null ? $this->em->find(Hospital::class, $line['siteId']) : null;
        $surgeon = ($line['surgeonId'] ?? null) !== null ? $this->em->find(User::class, $line['surgeonId']) : null;
        $type    = MissionType::tryFrom((string) ($line['missionType'] ?? ''));
        if ($site === null || $surgeon === null || $type === null) {
            return null;
        }
        $instrumentist = ($line['instrumentistId'] ?? null) !== null
            ? $this->em->find(User::class, $line['instrumentistId'])
            : null;

        $mission = new Mission();
        $mission->setStatus(MissionStatus::DRAFT);
        $mission->setType($type);
        $mission->setSurgeon($surgeon);
        $mission->setSite($site);
        $this->setLineTimes($mission, $line);
        $mission->setSchedulePrecision(SchedulePrecision::EXACT);
        $mission->setCreatedBy($actor);
        $mission->setPlanningVersion($version);
        $key = (string) ($line['lineKey'] ?? '');
        $mission->setPlanningAdjustment(['manual' => true] + (str_starts_with($key, PlanningConstructionService::ADDITION_PREFIX) ? ['key' => $key] : []));
        $accepted = $this->guardInstrumentist($mission, $instrumentist, $rejected);
        self::assertAdjustmentAccepted($line, $accepted, $rejected);
        $mission->setInstrumentist($accepted);

        return $mission;
    }

    public function createMissionFromLine(array $line, PlanningVersion $version, User $actor, array &$rejected): ?Mission
    {
        if ((int) ($line['postId'] ?? 0) <= 0) {
            return $this->createAdHocMission($line, $version, $actor, $rejected);
        }
        $post = $this->em->find(SurgeonSchedulePost::class, $line['postId']);
        if ($post === null) { return null; }

        $surgeon = $this->em->find(User::class, $line['surgeonId']);
        if ($surgeon === null) { return null; }

        $site = $line['siteId'] !== null ? $this->em->find(Hospital::class, $line['siteId']) : null;
        if ($site === null) { return null; }

        $instrumentist = $line['instrumentistId'] !== null
            ? $this->em->find(User::class, $line['instrumentistId'])
            : null;

        // D-066: Mission.startAt/endAt are business_datetime_immutable — the type converts
        // whatever timezone the incoming DateTimeImmutable carries to its true
        // Europe/Brussels wall-clock equivalent before storing. $day must therefore be
        // explicitly Brussels-labeled, or a naive (container-default UTC) construction
        // would get shifted by the DST offset on write.
        $day = new \DateTimeImmutable($line['date'], new \DateTimeZone(\App\Doctrine\Type\BusinessDateTimeImmutableType::BUSINESS_TIMEZONE));
        [$h1, $m1] = explode(':', $line['startTime']);
        [$h2, $m2] = explode(':', $line['endTime']);

        $mission = new Mission();
        $mission->setStatus(MissionStatus::DRAFT);
        $mission->setType($post->getType());
        $mission->setSurgeon($surgeon);
        $mission->setSite($site);
        $mission->setStartAt($day->setTime((int) $h1, (int) $m1));
        $mission->setEndAt($day->setTime((int) $h2, (int) $m2));
        $mission->setSchedulePrecision(SchedulePrecision::EXACT);
        $mission->setCreatedBy($actor);
        $mission->setPlanningVersion($version);
        $mission->linkToScheduleOccurrence($post, self::occurrenceDateOf($line));
        $this->setModificationMark($mission, $line);
        $accepted = $this->guardInstrumentist($mission, $instrumentist, $rejected);
        self::assertAdjustmentAccepted($line, $accepted, $rejected);
        $mission->setInstrumentist($accepted);

        return $mission;
    }

    /**
     * D-156 — a DRAFT mission backed by a post line without a stable link yet (generated before
     * the link existed, or a manual mission adopted by the post) gets the line's occurrence:
     * the association the manager has just worked on becomes its identity, so a later reopen
     * can never move this line onto another room. Never a published mission (R-01), never a
     * mission of another surgeon/site, never an occurrence another live mission already holds.
     *
     * @param array<string, mixed> $line
     */
    public function adoptOccurrenceLink(Mission $mission, array $line): void
    {
        $postId = (int) ($line['postId'] ?? 0);
        if ($postId <= 0 || $mission->getStatus() !== MissionStatus::DRAFT || $mission->getSchedulePost() !== null || $mission->isManualPlanningAddition()) {
            return;
        }
        $post = $this->em->find(SurgeonSchedulePost::class, $postId);
        if ($post === null
            || $post->getSurgeon()?->getId() !== $mission->getSurgeon()?->getId()
            || $post->getSite()?->getId() !== $mission->getSite()?->getId()) {
            return;
        }
        $date = self::occurrenceDateOf($line);
        $taken = (int) $this->em->createQuery(sprintf(
            'SELECT COUNT(m.id) FROM %s m WHERE m.schedulePost = :post AND m.scheduleOccurrenceDate = :date AND m.status <> :cancelled AND m.id <> :id',
            Mission::class,
        ))
            ->setParameter('post', $post)
            ->setParameter('date', $date, \Doctrine\DBAL\Types\Types::DATE_IMMUTABLE)
            ->setParameter('cancelled', MissionStatus::CANCELLED)
            ->setParameter('id', $mission->getId())
            ->getSingleScalarResult();
        if ($taken === 0) {
            $mission->linkToScheduleOccurrence($post, $date);
        }
    }

    /** @param array<string, mixed> $line */
    private static function occurrenceDateOf(array $line): \DateTimeImmutable
    {
        $raw = is_string($line['occurrenceDate'] ?? null) ? $line['occurrenceDate'] : (string) $line['date'];
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);

        return $date !== false ? $date : new \DateTimeImmutable((string) $line['date']);
    }

    // ── Recurrence expansion (in-memory, no DB hits) ────────────────────────

    /**
     * D-103 (Lot 3) — public read-only wrapper around the recurrence engine, for callers
     * that need theoretical occurrence dates of a Post within a range WITHOUT running a
     * full preview() (no absence/mission/conflict resolution — just the pure recurrence
     * rule). D-195: the math lives in RecurrenceExpander, the single recurrence engine —
     * never reimplemented elsewhere.
     *
     * @return \DateTimeImmutable[] ascending, date-only
     */
    public function theoreticalOccurrenceDates(SurgeonSchedulePost $post, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->recurrence->occurrences($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $from, $to);
    }

    /** D-195 — delegates to the shared RecurrenceExpander (ISO parity, alternation, monthly). */
    private function isOccurrenceActive(SurgeonSchedulePost $post, \DateTimeImmutable $date, int $isoDay): bool
    {
        return $this->recurrence->occursOn($post->getRecurrence(), $post->getStartDate(), $post->getEndDate(), $date);
    }

    private function monthRange(string $month): array
    {
        $start = new \DateTimeImmutable($month . '-01');
        $end   = $start->modify('last day of this month');
        return [$start, $end];
    }

    /**
     * D-115bis — $explicitSiteIds bypasses siteId/siteGroupId resolution entirely when
     * given: PlanningDraftService::reopen() passes a group-scoped draft's frozen
     * `PlanningVersion::scopeSiteIds` snapshot here, deliberately never re-resolving the
     * SiteGroup's *current* membership (which is mutable — that would let a later
     * membership change retroactively alter an already-generated draft's scope).
     *
     * @param int[]|null $explicitSiteIds
     * @return int[]
     */
    public function resolveSiteIds(?int $siteId, ?int $siteGroupId, ?array $explicitSiteIds = null): array
    {
        if ($explicitSiteIds !== null) {
            return $explicitSiteIds;
        }
        if ($siteId !== null && $siteGroupId !== null) {
            throw new \InvalidArgumentException('Fournir siteId OU siteGroupId, pas les deux.');
        }
        if ($siteId === null && $siteGroupId === null) {
            throw new \InvalidArgumentException('siteId ou siteGroupId est requis.');
        }

        if ($siteId !== null) {
            return [$siteId];
        }

        // +1 query only in the site-group case.
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(m.site) as siteId
             FROM App\Entity\SiteGroupMembership m
             WHERE m.group = :groupMembersOf'
        )
            ->setParameter('groupMembersOf', $siteGroupId)
            ->getArrayResult();

        return array_map(static fn (array $r) => (int) $r['siteId'], $rows);
    }

    private function hhmm2mins(string $hhmm): int
    {
        [$h, $m] = explode(':', $hhmm);
        return (int) $h * 60 + (int) $m;
    }

    private function displayName(?User $user): string
    {
        if ($user === null) {
            return '';
        }
        $name = trim(($user->getFirstname() ?? '') . ' ' . ($user->getLastname() ?? ''));
        return $name !== '' ? $name : ($user->getEmail() ?? '');
    }

    /** Returns the next version number for a given (site, period) tuple. */
    private function nextVersionNumber(?int $siteId, \DateTimeImmutable $start, \DateTimeImmutable $end): int
    {
        $qb = $this->em->createQueryBuilder()
            ->select('MAX(v.versionNumber)')
            ->from(PlanningVersion::class, 'v')
            ->where('v.periodStart = :from')
            ->andWhere('v.periodEnd = :to')
            ->setParameter('from', $start)
            ->setParameter('to', $end);

        if ($siteId !== null) {
            $qb->andWhere('v.site = :siteId')->setParameter('siteId', $siteId);
        } else {
            $qb->andWhere('v.site IS NULL');
        }

        $max = $qb->getQuery()->getSingleScalarResult();

        return $max !== null ? ((int) $max + 1) : 1;
    }

    // ── Pre-loaders (constant query budget, D-036) ──────────────────────────

    /** @return SurgeonSchedulePost[] */
    private function loadActivePosts(array $siteIds, string $from, string $to, ?int $surgeonId): array
    {
        $dql = 'SELECT p FROM App\Entity\SurgeonSchedulePost p
                WHERE p.active = true
                  AND p.startDate <= :postsTo
                  AND (p.endDate IS NULL OR p.endDate >= :postsFrom)
                  AND p.site IN (:siteIds)';

        if ($surgeonId !== null) {
            $dql .= ' AND p.surgeon = :surgeonId';
        }

        $q = $this->em->createQuery($dql)
            ->setParameter('postsFrom', $from)
            ->setParameter('postsTo', $to)
            ->setParameter('siteIds', $siteIds);

        if ($surgeonId !== null) {
            $q->setParameter('surgeonId', $surgeonId);
        }

        return $q->getResult();
    }

    /** @return array<string, array{0: \DateTimeImmutable, 1: \DateTimeImmutable}> keyed "siteId_period" */
    private function loadShiftPeriodConfigs(array $siteIds): array
    {
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(c.site) as siteId, c.period as period, c.startTime as startTime, c.endTime as endTime
             FROM App\Entity\ShiftPeriodConfig c
             WHERE c.site IN (:shiftConfigSites) AND c.active = true'
        )
            ->setParameter('shiftConfigSites', $siteIds)
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $period = $row['period'] instanceof \App\Enum\ShiftPeriod ? $row['period']->value : $row['period'];
            $start  = $row['startTime'] instanceof \DateTimeInterface ? $row['startTime'] : new \DateTimeImmutable($row['startTime']);
            $end    = $row['endTime'] instanceof \DateTimeInterface ? $row['endTime'] : new \DateTimeImmutable($row['endTime']);
            $map[$row['siteId'] . '_' . $period] = [$start, $end];
        }

        return $map;
    }

    /**
     * Loads every occurrence exception for the given posts — one query regardless of
     * how many exceptions exist. Returns two in-memory indexes:
     *   - byOriginal:   "postId_occurrenceDate" => PlanningOccurrenceException
     *                   (covers CANCELLED/MOVED suppression and TIME_OVERRIDE/INSTRUMENTIST_OVERRIDE)
     *   - byTargetDate: "Y-m-d" => PlanningOccurrenceException[] (MOVED occurrences landing on that date)
     *
     * @param int[] $postIds
     * @return array{0: array<string, PlanningOccurrenceException>, 1: array<string, PlanningOccurrenceException[]>}
     */
    private function loadOccurrenceExceptions(array $postIds): array
    {
        if ($postIds === []) {
            return [[], []];
        }

        $exceptions = $this->em->createQuery(
            'SELECT e FROM App\Entity\PlanningOccurrenceException e
             WHERE e.post IN (:exceptionPostIds)'
        )
            ->setParameter('exceptionPostIds', $postIds)
            ->getResult();

        $byOriginal   = [];
        $byTargetDate = [];

        foreach ($exceptions as $exception) {
            /** @var PlanningOccurrenceException $exception */
            $byOriginal[$exception->getPost()->getId() . '_' . $exception->getOccurrenceDate()->format('Y-m-d')] = $exception;

            if ($exception->getType() === OccurrenceExceptionType::MOVED && $exception->getOverrideDate() !== null) {
                $byTargetDate[$exception->getOverrideDate()->format('Y-m-d')][] = $exception;
            }
        }

        return [$byOriginal, $byTargetDate];
    }

    /** @return array<int, list<array{0: string, 1: string}>> */
    private function loadAbsencesMap(string $from, string $to): array
    {
        $rows = $this->em->createQuery(
            'SELECT IDENTITY(a.user) as userId, a.dateStart as dateStart, a.dateEnd as dateEnd
             FROM App\Entity\Absence a
             WHERE a.dateEnd >= :absencesFrom AND a.dateStart <= :absencesTo'
        )
            ->setParameter('absencesFrom', $from)
            ->setParameter('absencesTo', $to)
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            if (!isset($row['userId'])) {
                continue;
            }
            $userId = (int) $row['userId'];
            $start  = $row['dateStart'] instanceof \DateTimeInterface ? $row['dateStart']->format('Y-m-d') : (string) $row['dateStart'];
            $end    = $row['dateEnd'] instanceof \DateTimeInterface ? $row['dateEnd']->format('Y-m-d') : (string) $row['dateEnd'];
            $map[$userId][] = [$start, $end];
        }

        return $map;
    }

    private function isAbsentFast(?int $userId, string $dayStr, array $absencesByUser): bool
    {
        if ($userId === null) {
            return false;
        }
        foreach ($absencesByUser[$userId] ?? [] as [$start, $end]) {
            if ($dayStr >= $start && $dayStr <= $end) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int, Mission[]> [instrumentistId => Mission[]] */
    private function buildInstrumentistIndex(array $pool): array
    {
        $index = [];
        foreach ($pool as $missions) {
            foreach ($missions as $mission) {
                $instId = $mission->getInstrumentist()?->getId();
                if ($instId !== null) {
                    $index[$instId][] = $mission;
                }
            }
        }
        return $index;
    }

    private function hasConflictFast(User $instrumentist, \DateTimeImmutable $slotStart, \DateTimeImmutable $slotEnd, array $missionsByInstrumentist, User $surgeon, Hospital $site, MissionType $type): bool
    {
        foreach ($missionsByInstrumentist[$instrumentist->getId()] ?? [] as $mission) {
            // D-196 (B01-4) — CANCELLED and REJECTED never block (a cancelled mission used to).
            if (!InstrumentistCommitmentReader::isBlockingStatus($mission->getStatus())) {
                continue;
            }
            if ($mission->getStartAt() < $slotEnd && $mission->getEndAt() > $slotStart
                // D-156 / D-196 Révision 3 — a multi-room overlap is not a conflict only with a
                // DRAFT of a draft being prepared (its group will need the manager's
                // confirmation before deploy) or for a past prestation; never with a published
                // mission (no implicit exemption). No query (no confirmed group for a new line).
                && !(PrestationGrouping::isMultiRoomSlot($mission, $instrumentist, $surgeon, $site, $type, $slotStart, $slotEnd)
                    && (new \App\Service\Prestation\MultiRoomExemption($this->em))->allows($mission, null, $instrumentist, $slotEnd, MissionStatus::DRAFT, $mission->getPlanningVersion()?->getId()))) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{0: array<string, Mission[]>, 1: array<int, Mission[]>} the claim pool keyed
     *         "{surgeonId}_{siteId}_{YYYY-MM-DD}" (sites of the generation only), and the
     *         instrumentist index [instrumentistId => Mission[]] (every site — D-196)
     */
    private function loadExistingMissionsPool(string $from, string $to, array $siteIds): array
    {
        $fromDt = (new \DateTimeImmutable($from))->setTime(0, 0, 0);
        $toDt   = (new \DateTimeImmutable($to))->setTime(23, 59, 59);

        $q = $this->em->createQuery(
            'SELECT m FROM App\Entity\Mission m
             LEFT JOIN m.schedulePost occurrencePost
             WHERE m.startAt >= :poolFrom
               AND m.startAt <= :poolTo
               AND m.status NOT IN (:excluded)
               AND (m.site IN (:poolSiteIds) OR m.instrumentist IS NOT NULL OR occurrencePost.site IN (:poolSiteIds))'
        )
            ->setParameter('poolFrom', $fromDt, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
            ->setParameter('poolTo', $toDt, \Doctrine\DBAL\Types\Types::DATETIME_IMMUTABLE)
            ->setParameter('excluded', [MissionStatus::REJECTED])
            ->setParameter('poolSiteIds', $siteIds);

        /** @var Mission[] $missions */
        $missions = $q->getResult();

        $poolSites = array_flip(array_map('intval', $siteIds));
        $pool      = [];
        foreach ($missions as $mission) {
            // D-198 — by its stable link too, whatever its surgeon, site or times have become.
            if ($mission->scheduleOccurrenceKey() !== null) {
                $pool[self::OCCURRENCE_POOL_PREFIX . $mission->scheduleOccurrenceKey()][] = $mission;
            }
            $surgeon = $mission->getSurgeon();
            $site    = $mission->getSite();
            if ($surgeon === null || $site === null || !isset($poolSites[(int) $site->getId()])) {
                continue;
            }
            $key          = $surgeon->getId() . '_' . $site->getId() . '_' . $mission->getStartAt()->format('Y-m-d');
            $pool[$key][] = $mission;
        }

        // D-196 — the instrumentist index spans every site (not only the generation's).
        return [$pool, $this->buildInstrumentistIndex([$missions])];
    }

    private const OCCURRENCE_POOL_PREFIX = 'occurrence:';

    /**
     * Same multi-room claim priority as V1 (D-035): exact instrumentist match first,
     * then any unclaimed mission within ±30 minutes of the post's start time.
     *
     * D-156 (recette 2026-10-19) — among those, the mission whose start AND end are closest
     * to the post's slot comes first: two rooms of the same surgeon starting at the same time
     * (Journée 07:45–18:00 and Matin 07:45–13:00, same instrumentist) used to be claimed in
     * pool order, so a reopened draft showed the Journée line on the Matin mission — and an
     * edit of that line changed the other room.
     *
     * @param array<string, Mission[]> $pool
     * @param array<int, true>         $claimedIds
     */
    private function claimMission(
        array &$pool,
        array &$claimedIds,
        ?User $surgeon,
        ?Hospital $site,
        \DateTimeImmutable $day,
        \DateTimeImmutable $slotStart,
        ?User $slotInstrumentist,
        ?\DateTimeImmutable $slotEnd = null,
        ?SurgeonSchedulePost $post = null,
        ?string $occurrenceDate = null,
    ): ?Mission {
        if ($surgeon === null || $site === null) {
            return null;
        }

        // D-156 — the occurrence's OWN mission first, by its stable link (post + occurrence
        // date), never by the times: two rooms of the same surgeon, site and identical times
        // are never swapped. A live mission is preferred to a cancelled one of the same
        // occurrence (a cancelled mission keeps its link, its successor carries it too).
        // D-198 — looked up by the link alone: a mission whose surgeon, site or times were
        // changed is still this occurrence, never a reason to propose it a second time.
        if ($post !== null && $occurrenceDate !== null) {
            $occurrenceKey = $post->getId() . '_' . $occurrenceDate;
            $own = array_values(array_filter($pool[self::OCCURRENCE_POOL_PREFIX . $occurrenceKey] ?? [], static fn (Mission $m) => !isset($claimedIds[$m->getId()])));
            usort($own, static fn (Mission $a, Mission $b) => [(int) ($a->getStatus() === MissionStatus::CANCELLED), $a->getId()]
                <=> [(int) ($b->getStatus() === MissionStatus::CANCELLED), $b->getId()]);
            if ($own !== []) {
                $claimedIds[$own[0]->getId()] = true;

                return $own[0];
            }
        }
        // A mission linked to another occurrence is never claimed by this one. Only missions
        // without a link (manual, surgeon request, room takeover, generated before the link
        // existed) fall back to the historical matching by times below.
        // D-198 — a manual addition of the construction editor is nobody's occurrence.
        $key        = $surgeon->getId() . '_' . $site->getId() . '_' . $day->format('Y-m-d');
        $candidates = array_filter($pool[$key] ?? [], static fn (Mission $m) => $m->scheduleOccurrenceKey() === null && !$m->isManualPlanningAddition());
        if ($candidates === []) {
            return null;
        }

        $slotStartMins = $this->hhmm2mins($slotStart->format('H:i'));
        $slotInstId    = $slotInstrumentist?->getId();

        $nearby = array_filter($candidates, function (Mission $m) use ($slotStartMins) {
            $mMins = (int) $m->getStartAt()->format('H') * 60 + (int) $m->getStartAt()->format('i');
            return abs($mMins - $slotStartMins) <= 30;
        });
        if ($slotEnd !== null) {
            $slotEndMins = $this->hhmm2mins($slotEnd->format('H:i'));
            $distance = static fn (Mission $m): int => abs(((int) $m->getStartAt()->format('H') * 60 + (int) $m->getStartAt()->format('i')) - $slotStartMins)
                + abs(((int) $m->getEndAt()->format('H') * 60 + (int) $m->getEndAt()->format('i')) - $slotEndMins);
            // Closest slot first; the same instrumentist only breaks ties (identical times).
            $rank = static fn (Mission $m): array => [$distance($m), (int) ($m->getInstrumentist()?->getId() !== $slotInstId)];
            uasort($nearby, static fn (Mission $a, Mission $b) => $rank($a) <=> $rank($b));
            $free = array_values(array_filter($nearby, static fn (Mission $m) => !isset($claimedIds[$m->getId()])));
            if ($free === []) {
                return null;
            }
            $claimed = $free[0];
            $claimedIds[$claimed->getId()] = true;
            if ($post !== null && $occurrenceDate !== null) {
                $this->unlinkedClaims[] = [
                    'postId'         => (int) $post->getId(),
                    'occurrenceDate' => $occurrenceDate,
                    'missionId'      => (int) $claimed->getId(),
                    'ambiguousWith'  => array_values(array_map(
                        static fn (Mission $m) => (int) $m->getId(),
                        array_filter(array_slice($free, 1), static fn (Mission $m) => $rank($m) === $rank($claimed)),
                    )),
                ];
            }

            return $claimed;
        }

        foreach ($nearby as $mission) {
            if (isset($claimedIds[$mission->getId()])) {
                continue;
            }
            if ($mission->getInstrumentist()?->getId() === $slotInstId) {
                $claimedIds[$mission->getId()] = true;
                return $mission;
            }
        }

        foreach ($nearby as $mission) {
            if (isset($claimedIds[$mission->getId()])) {
                continue;
            }
            $claimedIds[$mission->getId()] = true;
            return $mission;
        }

        return null;
    }

    // ── Second pass: freed-instrumentist auto-assignment (D-034, unchanged conceptually) ──

    /** @param array<string, true> $blockedPairs D-152 — never suggest a freed instrumentist incompatible with the line's surgeon */
    private function resolveFreedInstrumentists(array $lines, array $blockedPairs = []): array
    {
        $freedByDate = [];
        foreach ($lines as $line) {
            if ($line['status'] === 'SKIPPED' && $line['instrumentistId'] !== null) {
                $freedByDate[$line['date']][$line['instrumentistId']] = [
                    $line['instrumentistName'],
                    $line['instrumentistPhotoPath'] ?? null,
                ];
            }
        }
        foreach ($lines as $line) {
            if ($line['status'] !== 'SKIPPED' && $line['instrumentistId'] !== null && ($line['blockedReason'] ?? null) === null) {
                unset($freedByDate[$line['date']][$line['instrumentistId']]);
            }
        }
        if (empty($freedByDate)) {
            return $lines;
        }

        $secondPassAssignments = [];

        foreach ($lines as &$line) {
            // D-125 — a line mirroring an already-published Mission is reality, not a slot to
            // fill: generate() will never touch that Mission, so never suggest an assignment.
            if (($line['existingMissionStatus'] ?? null) !== null && $line['existingMissionStatus'] !== MissionStatus::DRAFT->value) {
                continue;
            }
            $needsInstrumentist = $line['status'] === 'UNCOVERED'
                || ($line['status'] === 'COVERED' && $line['instrumentistId'] === null);
            if (!$needsInstrumentist) {
                continue;
            }

            $date      = $line['date'];
            $available = $freedByDate[$date] ?? [];
            if (empty($available)) {
                continue;
            }

            $lineStart = $this->hhmm2mins($line['startTime']);
            $lineEnd   = $this->hhmm2mins($line['endTime']);

            foreach ($available as $instId => [$freedName, $freedPhotoPath]) {
                if (isset($blockedPairs[$line['surgeonId'] . '-' . $instId])) {
                    continue;
                }
                $hasOverlap = false;
                foreach ($lines as $other) {
                    if (
                        $other['date'] === $date
                        && $other['instrumentistId'] === $instId
                        && $other['status'] !== 'SKIPPED'
                        && ($other['blockedReason'] ?? null) === null
                        && $this->hhmm2mins($other['startTime']) < $lineEnd
                        && $this->hhmm2mins($other['endTime']) > $lineStart
                    ) {
                        $hasOverlap = true;
                        break;
                    }
                }

                if (!$hasOverlap) {
                    foreach ($secondPassAssignments[$instId] ?? [] as [$spDate, $spStart, $spEnd]) {
                        if ($spDate === $date && $spStart < $lineEnd && $spEnd > $lineStart) {
                            $hasOverlap = true;
                            break;
                        }
                    }
                }

                if (!$hasOverlap) {
                    $line['instrumentistId']        = $instId;
                    $line['instrumentistName']      = $freedName;
                    $line['instrumentistPhotoPath'] = $freedPhotoPath;
                    $line['status']                 = 'COVERED';
                    $line['freedFrom']         = true;
                    $secondPassAssignments[$instId][] = [$date, $lineStart, $lineEnd];
                    break;
                }
            }
        }
        unset($line);

        return $lines;
    }

    /**
     * @return array{
     *   date: string, postId: int, surgeonId: int, surgeonName: string,
     *   missionType: string, startTime: string, endTime: string,
     *   siteId: int|null, siteName: string|null,
     *   instrumentistId: int|null, instrumentistName: string|null,
     *   status: string, existingMissionId: int|null,
     *   existingInstrumentistId: int|null, existingInstrumentistName: string|null,
     *   freedFrom: bool, surgeonPhotoPath: string|null, instrumentistPhotoPath: string|null,
     *   existingMissionStatus: string|null, blockedReason: string|null
     * }
     */
    private function buildLine(
        \DateTimeImmutable $day,
        SurgeonSchedulePost $post,
        ?Hospital $site,
        string $surgeonName,
        \DateTimeImmutable $startTime,
        \DateTimeImmutable $endTime,
        ?User $instrumentist,
        string $status,
        ?int $existingMissionId,
        ?User $existingInstrumentist = null,
        ?MissionStatus $existingMissionStatus = null,
        ?string $blockedReason = null,
        ?string $occurrenceDate = null,
    ): array {
        return [
            'date'                      => $day->format('Y-m-d'),
            'postId'                    => $post->getId(),
            // D-198 — stable identity of the line in the construction editor.
            'lineKey'                   => $post->getId() . '_' . ($occurrenceDate ?? $day->format('Y-m-d')),
            // D-156 — the post occurrence this line stands for (original date of a MOVED one):
            // with postId, the stable identity createMissionFromLine() stores on the mission.
            'occurrenceDate'            => $occurrenceDate ?? $day->format('Y-m-d'),
            'surgeonId'                 => $post->getSurgeon()->getId(),
            'surgeonName'               => $surgeonName,
            'missionType'               => $post->getType()->value,
            'startTime'                 => $startTime->format('H:i'),
            'endTime'                   => $endTime->format('H:i'),
            'siteId'                    => $site?->getId(),
            'siteName'                  => $site?->getName(),
            'instrumentistId'           => $instrumentist?->getId(),
            'instrumentistName'         => $this->displayName($instrumentist),
            'status'                    => $status,
            'existingMissionId'         => $existingMissionId,
            'existingInstrumentistId'   => $existingInstrumentist?->getId(),
            'existingInstrumentistName' => $existingInstrumentist !== null ? $this->displayName($existingInstrumentist) : null,
            'freedFrom'                 => false,
            'surgeonPhotoPath'          => $post->getSurgeon()->getProfilePicturePath(),
            'instrumentistPhotoPath'    => $instrumentist?->getProfilePicturePath(),
            // D-125 — lets the editor show (and lock) a line that mirrors a Mission which
            // already exists; anything but DRAFT is never modified by generate() (R-01).
            'existingMissionStatus'     => $existingMissionStatus?->value,
            // D-152 — SURGEON_INCOMPATIBILITY when the line's instrumentist is incompatible with
            // the surgeon (status CONFLICT): shown as « Bloqué — instrumentiste incompatible ».
            'blockedReason'             => $blockedReason,
        ];
    }
}
