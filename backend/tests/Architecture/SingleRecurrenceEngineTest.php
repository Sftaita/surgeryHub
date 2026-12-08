<?php

namespace App\Tests\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * D-195 — one recurrence engine. The week-phase alternation and the ISO week parity of a
 * recurrence are computed only by RecurrenceExpander; the historical presets and the canonical
 * ISO storage are known only by RecurrenceWeekPatternClassifier.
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

    public function test_week_phase_and_iso_parity_live_only_in_the_expander(): void
    {
        $offenders = [];
        foreach ($this->sources() as $file => $code) {
            if ($file === 'src/Service/RecurrenceExpander.php') {
                continue;
            }
            if (preg_match('/function\s+(weekPhaseMatches|isOccurrenceActive)\s*\(/', $code) && $file !== 'src/Service/PlanningGeneratorServiceV2.php') {
                $offenders[] = $file . ' (recurrence helper)';
            }
            // ISO week number of a date (parity) — the expander's job.
            if (preg_match("/->format\(\s*['\"]W['\"]\s*\)/", $code)) {
                $offenders[] = $file . ' (ISO week number)';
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
