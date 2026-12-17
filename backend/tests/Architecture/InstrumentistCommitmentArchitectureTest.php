<?php

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * D-196 — guards of Batch 01 (eligibility and assignment safety), read from the PHP source of
 * src/ (comments stripped):
 *
 * 1. an instrumentist's time overlaps are read through InstrumentistCommitmentReader only —
 *    every other query filtering missions by instrumentist AND time is NOMINATIVELY classified
 *    below with its reason (none of them decides availability);
 * 2. no eligibility rule reads the employment type any more (B01-5: the freelancer exemption
 *    is gone everywhere);
 * 3. every service that writes an engagement (assignment history, or the instrumentist of a
 *    draft) goes through the schedule lock / engagement guard (B01: lock + re-read + write in
 *    one transaction).
 */
final class InstrumentistCommitmentArchitectureTest extends TestCase
{
    /** A query string filtering on the instrumentist then on a time window. */
    private const OVERLAP_QUERY = '/instrumentist(?:_id)?\s*(?:=|IN)\s*[:(?][^;]{0,400}?(?:startAt|start_at)\s*<=?\s*[:?]/s';

    /** file => [exact number of such queries, reason] */
    private const OVERLAP_QUERIES = [
        'src/Service/Availability/InstrumentistCommitmentReader.php' => [2, 'THE source of blocking engagements (plain read + locking read)'],
        'src/Service/PlanningConflictDetectionService.php' => [1, 'persistent conflict alerts (surgeon + instrumentist pairs) — instrumentist statuses = InstrumentistCommitmentReader::BLOCKING_MISSION_STATUSES'],
        'src/Service/AbsenceImpactService.php' => [1, 'missions covered by an absence (impact), not availability'],
        'src/Service/InstrumentistServiceManager.php' => [1, "an instrumentist's mission list (profile display), not availability"],
        'src/Service/Prestation/PrestationGroupResolver.php' => [1, 'D-156 multi-room grouping, not availability'],
        'src/Service/PlanningScoreService.php' => [1, 'legacy scoring helper without any caller (dead code, never an eligibility decision)'],
        'src/Notification/RotationCorrectionNotifier.php' => [1, "D-197 — the person's corrected planning of the window, for the recap PDF (display), not availability"],
    ];

    /** Files that decide eligibility / visibility of a mission for an instrumentist. */
    private const ELIGIBILITY_FILES = [
        'src/Service/MissionEligibilityService.php',
        'src/Security/Voter/MissionVoter.php',
        'src/Service/MissionActionsService.php',
        'src/Service/MissionService.php',
        'src/Service/InstrumentistMissionSyncService.php',
        'src/Service/PlanningAlertActionService.php',
        'src/Service/SurgeonSchedulePostService.php',
        'src/Service/PlanningDraftRevalidationService.php',
    ];

    /** Engagement writers => what proves they serialise on the instrumentist. */
    private const ENGAGEMENT_WRITERS = [
        'src/Service/MissionPostDeployService.php' => 'engagementGuard',
        'src/Service/MissionService.php' => 'engagementGuard',
        'src/Service/PlanningDraftService.php' => 'engagementGuard',
        'src/Service/PlanningGeneratorServiceV2.php' => 'engagementGuard',
        'src/Service/PlanningAlertActionService.php' => 'engagementGuard',
        'src/Service/PlanningDeploymentService.php' => 'scheduleLock',
    ];

    public function test_instrumentist_overlaps_are_read_from_the_commitment_reader_only(): void
    {
        $found = [];
        foreach ($this->sources() as $relative => $code) {
            $count = preg_match_all(self::OVERLAP_QUERY, $code);
            if ($count > 0) {
                $found[$relative] = $count;
            }
        }

        $unexpected = array_diff_key($found, self::OVERLAP_QUERIES);
        self::assertSame([], $unexpected, 'Unclassified instrumentist time-overlap query — read InstrumentistCommitmentReader (D-196), or classify the file here with its reason.');
        foreach (self::OVERLAP_QUERIES as $file => [$expected, $reason]) {
            self::assertSame($expected, $found[$file] ?? 0, sprintf('%s: expected %d (%s) — classify the change consciously.', $file, $expected, $reason));
        }
    }

    public function test_no_eligibility_rule_reads_the_employment_type(): void
    {
        $sources = $this->sources();
        foreach (self::ELIGIBILITY_FILES as $file) {
            self::assertArrayHasKey($file, $sources, $file);
            self::assertDoesNotMatchRegularExpression('/EmploymentType|getEmploymentType\(|FREELANCER/', $sources[$file], "$file — B01-5: no employment-type exemption (D-196).");
        }
        foreach ($sources as $file => $code) {
            if (str_starts_with($file, 'src/Service/Availability/')) {
                self::assertDoesNotMatchRegularExpression('/EmploymentType|FREELANCER/', $code, $file);
            }
        }
    }

    public function test_every_engagement_writer_serialises_on_the_instrumentist(): void
    {
        $sources = $this->sources();
        foreach (self::ENGAGEMENT_WRITERS as $file => $marker) {
            self::assertArrayHasKey($file, $sources, $file);
            self::assertStringContainsString($marker, $sources[$file], "$file writes an engagement without the schedule lock (D-196).");
        }
    }

    /** @return array<string, string> relative path => code without comments */
    private function sources(): array
    {
        $root = dirname(__DIR__, 2);
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = 'src/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src/')));
            $code = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }
            $out[$relative] = $code;
        }

        return $out;
    }
}
