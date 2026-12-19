<?php

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * D-195 — one recurrence engine: the week-phase alternation of a recurrence is computed only by
 * RecurrenceExpander; the historical presets are known only by RecurrenceWeekPatternClassifier.
 * D-197 (BL-123) — the ISO week number is never used to compute a recurrence, anywhere (it
 * inverted the rotations after the 53-week ISO year 2026).
 */
final class SingleRecurrenceEngineTest extends TestCase
{
    /** @return iterable<string, string> relative path => code */
    private function sources(): iterable
    {
        $root = dirname(__DIR__, 2) . '/src';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php') {
                yield 'src/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1)) => (string) file_get_contents($file->getPathname());
            }
        }
    }

    public function test_week_phase_lives_only_in_the_expander_and_iso_week_numbers_nowhere(): void
    {
        $offenders = [];
        foreach ($this->sources() as $file => $code) {
            // D-197 — no ISO week number (parity) anywhere, the expander included.
            if (preg_match("/->format\(\s*['\"]W['\"]\s*\)/", $code)) {
                $offenders[] = $file . ' (ISO week number)';
            }
            if ($file === 'src/Service/RecurrenceExpander.php') {
                continue;
            }
            if (preg_match('/function\s+(weekPhaseMatches|isOccurrenceActive)\s*\(/', $code) && $file !== 'src/Service/PlanningGeneratorServiceV2.php') {
                $offenders[] = $file . ' (recurrence helper)';
            }
        }
        self::assertSame([], $offenders, 'Recurrence math belongs to RecurrenceExpander only.');

        $generator = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Service/PlanningGeneratorServiceV2.php');
        self::assertStringNotContainsString('function weekPhaseMatches', $generator);
        self::assertStringContainsString('$this->recurrence->occursOn(', $generator);
    }

    public function test_historical_preset_anchors_are_known_only_by_the_classifier(): void
    {
        $offenders = [];
        foreach ($this->sources() as $file => $code) {
            if ($file === 'src/Service/RecurrenceWeekPatternClassifier.php') {
                continue;
            }
            if (preg_match("/'2024-01-0[18]'|'2027-01-(04|11)'/", $code)) {
                $offenders[] = $file;
            }
        }
        self::assertSame([], $offenders);
    }
}
