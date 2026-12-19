<?php

namespace App\Tests\Unit\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Service\RecurrenceExpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * D-195 / D-197 — the single recurrence engine. D-197 (BL-123): a "one week out of two" rule is
 * a continuous alternation from its anchor, never the ISO week parity — across every year change,
 * the 53-week ISO years 2026 and 2032 included; a legacy ISO_ODD / ISO_EVEN row (D-195) is the
 * alternation of its historical preset (2024-01-01 / 2024-01-08). Every week, monthly, legacy
 * NULL-pattern rules and the validity window are unchanged.
 */
final class RecurrenceExpanderTest extends TestCase
{
    private RecurrenceExpander $x;

    protected function setUp(): void
    {
        $this->x = new RecurrenceExpander();
    }

    private static function weekly(array $weekdays, ?RecurrenceWeekPattern $pattern, int $interval = 1, string $anchor = '2024-01-01'): RecurrenceRule
    {
        return (new RecurrenceRule())
            ->setFrequency(RecurrenceFrequency::WEEKLY)
            ->setWeekdays($weekdays)
            ->setInterval($interval)
            ->setAnchorDate(new \DateTimeImmutable($anchor))
            ->setWeekPattern($pattern);
    }

    /** "Semaines impaires" historical preset (2024-01-01) — the alternation every such post followed until December 2026. */
    private static function odd(array $weekdays): RecurrenceRule
    {
        return self::weekly($weekdays, RecurrenceWeekPattern::ALTERNATING, 2, '2024-01-01');
    }

    /** "Semaines paires" historical preset (2024-01-08). */
    private static function even(array $weekdays): RecurrenceRule
    {
        return self::weekly($weekdays, RecurrenceWeekPattern::ALTERNATING, 2, '2024-01-08');
    }

    /** @return string[] */
    private function dates(RecurrenceRule $rule, string $from, string $to, string $start = '2000-01-01', ?string $end = null): array
    {
        return array_map(
            static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'),
            $this->x->occurrences($rule, new \DateTimeImmutable($start), $end !== null ? new \DateTimeImmutable($end) : null, new \DateTimeImmutable($from), new \DateTimeImmutable($to)),
        );
    }

    /** The engine as it existed before D-195 (PlanningGeneratorServiceV2::weekPhaseMatches). */
    private static function historicalWeekly(RecurrenceRule $rule, \DateTimeImmutable $date): bool
    {
        if (!in_array((int) $date->format('N'), $rule->getWeekdays(), true)) {
            return false;
        }
        $interval = $rule->getInterval();
        if ($interval <= 1) {
            return true;
        }
        $monday = static fn (\DateTimeImmutable $d) => (int) $d->format('N') === 1 ? $d : $d->modify('-' . ((int) $d->format('N') - 1) . ' days');
        $diff  = $monday($date)->diff($monday($rule->getAnchorDate()));
        $weeks = intdiv($diff->days * ($diff->invert ? -1 : 1), 7);
        $mod   = $weeks % $interval;

        return ($mod < 0 ? $mod + $interval : $mod) === 0;
    }

    // ── Incident BL-123 : janvier 2027, dates attendues ──

    public function test_january_2027_dates_of_the_posts_of_the_incident(): void
    {
        // Friday, "impaires" (post 19): 15 and 29 January — not 8 and 22.
        self::assertSame(['2027-01-01', '2027-01-15', '2027-01-29'], $this->dates(self::odd([5]), '2027-01-01', '2027-01-31'));
        // Thursday, "impaires" (posts 12, 13): 14 and 28 — not 7 and 21.
        self::assertSame(['2027-01-14', '2027-01-28'], $this->dates(self::odd([4]), '2027-01-01', '2027-01-31'));
        // Tuesday, "paires" (post 21): 5 and 19 — not 12 and 26.
        self::assertSame(['2027-01-05', '2027-01-19'], $this->dates(self::even([2]), '2027-01-01', '2027-01-31'));
        // The Monday pair: "paires" (post 24) 4 and 18, "impaires" (post 25) 11 and 25.
        self::assertSame(['2027-01-04', '2027-01-18'], $this->dates(self::even([1]), '2027-01-01', '2027-01-31'));
        self::assertSame(['2027-01-11', '2027-01-25'], $this->dates(self::odd([1]), '2027-01-01', '2027-01-31'));
    }

    public function test_december_2026_to_january_2027_is_continuous(): void
    {
        // The worked December 2026 Fridays (4, 18) then 1, 15, 29 January: always 14 days.
        self::assertSame(
            ['2026-12-04', '2026-12-18', '2027-01-01', '2027-01-15', '2027-01-29', '2027-02-12', '2027-02-26'],
            $this->dates(self::odd([5]), '2026-12-01', '2027-02-28'),
        );
        self::assertSame(
            ['2026-12-07', '2026-12-21', '2027-01-04', '2027-01-18', '2027-02-01', '2027-02-15'],
            $this->dates(self::even([1]), '2026-12-01', '2027-02-28'),
        );
    }

    // ── Lignes ISO héritées de D-195 : lues comme l'alternance continue du préréglage ──

    /** @return iterable<string, array{RecurrenceWeekPattern, string, string}> */
    public static function legacyIsoRows(): iterable
    {
        yield 'ISO_ODD (D-195, ancre 2027-01-04)'  => [RecurrenceWeekPattern::ISO_ODD, '2027-01-04', '2024-01-01'];
        yield 'ISO_EVEN (D-195, ancre 2027-01-11)' => [RecurrenceWeekPattern::ISO_EVEN, '2027-01-11', '2024-01-08'];
        yield 'ISO_ODD, ancre quelconque'          => [RecurrenceWeekPattern::ISO_ODD, '2019-05-15', '2024-01-01'];
    }

    #[DataProvider('legacyIsoRows')]
    public function test_legacy_iso_rows_are_the_continuous_alternation_of_their_preset_every_day_2024_to_2034(RecurrenceWeekPattern $pattern, string $storedAnchor, string $presetAnchor): void
    {
        $legacy = self::weekly([1, 2, 3, 4, 5, 6, 7], $pattern, 2, $storedAnchor);
        $preset = self::weekly([1, 2, 3, 4, 5, 6, 7], RecurrenceWeekPattern::ALTERNATING, 2, $presetAnchor);
        $start  = new \DateTimeImmutable('2000-01-01');
        $days   = 0;
        for ($d = new \DateTimeImmutable('2024-01-01'); $d <= new \DateTimeImmutable('2034-12-31'); $d = $d->modify('+1 day')) {
            self::assertSame($this->x->occursOn($preset, $start, null, $d), $this->x->occursOn($legacy, $start, null, $d), $d->format('Y-m-d'));
            $days++;
        }
        self::assertSame(4018, $days);
        self::assertSame(RecurrenceWeekPattern::ALTERNATING, $legacy->effectiveWeekPattern(), 'never an ISO parity');
    }

    // ── Continuité jusqu'en 2034 (années ISO de 53 semaines 2026 et 2032 comprises) ──

    public function test_alternation_is_continuous_every_weekday_from_2024_to_2034(): void
    {
        foreach ([1, 2, 3, 4, 5] as $weekday) {
            foreach (['odd' => self::odd([$weekday]), 'even' => self::even([$weekday])] as $name => $rule) {
                $dates = $this->dates($rule, '2024-01-01', '2034-12-31');
                self::assertGreaterThan(280, count($dates));
                for ($i = 1, $n = count($dates); $i < $n; $i++) {
                    $gap = (new \DateTimeImmutable($dates[$i - 1]))->diff(new \DateTimeImmutable($dates[$i]))->days;
                    self::assertSame(14, $gap, sprintf('%s day %d: %s → %s', $name, $weekday, $dates[$i - 1], $dates[$i]));
                }
            }
        }
    }

    public function test_odd_and_even_presets_share_every_week_exactly_once_until_2034(): void
    {
        $start = new \DateTimeImmutable('2000-01-01');
        for ($monday = new \DateTimeImmutable('2024-01-01'); $monday <= new \DateTimeImmutable('2034-12-25'); $monday = $monday->modify('+7 days')) {
            $odd  = $this->x->occursOn(self::odd([1]), $start, null, $monday);
            $even = $this->x->occursOn(self::even([1]), $start, null, $monday);
            self::assertTrue($odd xor $even, $monday->format('Y-m-d'));
        }
    }

    /** @return iterable<string, array{string, string}> last Monday of a year, first Monday of the next */
    public static function yearTransitions(): iterable
    {
        yield '2024→2025 (52)' => ['2024-12-23', '2024-12-30'];
        yield '2025→2026 (52)' => ['2025-12-22', '2025-12-29'];
        yield '2026→2027 (53)' => ['2026-12-28', '2027-01-04'];
        yield '2027→2028 (52)' => ['2027-12-27', '2028-01-03'];
        yield '2031→2032 (52)' => ['2031-12-22', '2031-12-29'];
        yield '2032→2033 (53)' => ['2032-12-27', '2033-01-03'];
        yield '2033→2034 (52)' => ['2033-12-26', '2034-01-02'];
    }

    #[DataProvider('yearTransitions')]
    public function test_consecutive_weeks_always_alternate_across_a_year_change(string $lastMonday, string $firstMonday): void
    {
        $start = new \DateTimeImmutable('2000-01-01');
        $last  = new \DateTimeImmutable($lastMonday);
        $first = new \DateTimeImmutable($firstMonday);
        self::assertSame(7, $last->diff($first)->days);
        foreach ([self::odd([1]), self::even([1])] as $rule) {
            self::assertNotSame(
                $this->x->occursOn($rule, $start, null, $last),
                $this->x->occursOn($rule, $start, null, $first),
                'two consecutive weeks never have the same phase',
            );
        }
    }

    public function test_equivalent_anchors_of_14_and_21_december_2026(): void
    {
        // 2026-12-14 is 154 weeks after 2024-01-01, 2026-12-21 154 weeks after 2024-01-08: same phase.
        $start = new \DateTimeImmutable('2000-01-01');
        $pairs = [[self::odd([1, 2, 3, 4, 5]), self::weekly([1, 2, 3, 4, 5], RecurrenceWeekPattern::ALTERNATING, 2, '2026-12-14')],
                  [self::even([1, 2, 3, 4, 5]), self::weekly([1, 2, 3, 4, 5], RecurrenceWeekPattern::ALTERNATING, 2, '2026-12-21')]];
        foreach ($pairs as [$original, $equivalent]) {
            for ($d = new \DateTimeImmutable('2024-01-01'); $d <= new \DateTimeImmutable('2034-12-31'); $d = $d->modify('+1 day')) {
                self::assertSame($this->x->occursOn($original, $start, null, $d), $this->x->occursOn($equivalent, $start, null, $d), $d->format('Y-m-d'));
            }
        }
    }

    // ── Alternance stricte, autres intervalles ──

    public function test_alternation_stays_strict_across_week_53(): void
    {
        $alt = self::weekly([2], RecurrenceWeekPattern::ALTERNATING, 2, '2026-11-03');
        $dates = $this->dates($alt, '2026-11-01', '2027-03-31');
        self::assertSame('2026-11-03', $dates[0]);
        for ($i = 1, $n = count($dates); $i < $n; $i++) {
            self::assertSame(14, (int) (new \DateTimeImmutable($dates[$i - 1]))->diff(new \DateTimeImmutable($dates[$i]))->days, $dates[$i]);
        }
        self::assertContains('2026-12-29', $dates);
        self::assertContains('2027-01-12', $dates);
        self::assertNotContains('2027-01-05', $dates);
    }

    public function test_alternation_every_three_weeks(): void
    {
        $alt = self::weekly([3], RecurrenceWeekPattern::ALTERNATING, 3, '2027-01-06');
        self::assertSame(['2027-01-06', '2027-01-27', '2027-02-17'], $this->dates($alt, '2027-01-01', '2027-02-28'));
    }

    public function test_every_week(): void
    {
        self::assertSame(
            ['2026-12-28', '2027-01-04', '2027-01-11'],
            $this->dates(self::weekly([1], RecurrenceWeekPattern::EVERY_WEEK), '2026-12-27', '2027-01-12'),
        );
    }

    public function test_multi_month_generation_window_spanning_the_year_change(): void
    {
        // A generation window over several months returns exactly the concatenation of the monthly ones.
        $rule = self::odd([2, 4]);
        $months = [];
        foreach ([['2026-11-01', '2026-11-30'], ['2026-12-01', '2026-12-31'], ['2027-01-01', '2027-01-31'], ['2027-02-01', '2027-02-28']] as [$f, $t]) {
            $months = array_merge($months, $this->dates($rule, $f, $t));
        }
        self::assertSame($months, $this->dates($rule, '2026-11-01', '2027-02-28'));
    }

    // ── Règles historiques sans motif : comportement strictement inchangé ──

    public function test_unclassified_rules_behave_exactly_like_the_historical_engine(): void
    {
        $anchors   = ['2024-01-01', '2024-01-08', '2025-06-12', '2026-10-19', '2027-02-03'];
        $intervals = [1, 2, 3, 4];
        $start     = new \DateTimeImmutable('2000-01-01');
        $checked   = 0;
        foreach ($anchors as $anchor) {
            foreach ($intervals as $interval) {
                $rule = self::weekly([1, 3, 5], null, $interval, $anchor);
                for ($d = new \DateTimeImmutable('2025-11-01'); $d <= new \DateTimeImmutable('2028-02-29'); $d = $d->modify('+1 day')) {
                    self::assertSame(self::historicalWeekly($rule, $d), $this->x->occursOn($rule, $start, null, $d), sprintf('%s i=%d %s', $anchor, $interval, $d->format('Y-m-d')));
                    $checked++;
                }
            }
        }
        self::assertSame(17020, $checked); // 5 anchors × 4 intervals × 851 days
    }

    public function test_historical_presets_without_pattern_keep_their_continuous_dates_in_2027(): void
    {
        $legacyOdd = self::weekly([1], null, 2, '2024-01-01');
        self::assertFalse($this->x->occursOn($legacyOdd, new \DateTimeImmutable('2024-01-01'), null, new \DateTimeImmutable('2027-01-04')));
        self::assertTrue($this->x->occursOn($legacyOdd, new \DateTimeImmutable('2024-01-01'), null, new \DateTimeImmutable('2027-01-11')));
    }

    // ── Mensuel : inchangé ──

    public function test_monthly_nth_weekday_unchanged_and_ignores_week_pattern(): void
    {
        $rule = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::MONTHLY)->setInterval(1)
            ->setWeekdays([2])->setMonthWeeks([2])->setAnchorDate(new \DateTimeImmutable('2026-12-01'));
        self::assertNull($rule->effectiveWeekPattern());
        self::assertSame(['2026-12-08', '2027-01-12', '2027-02-09', '2027-03-09'], $this->dates($rule, '2026-12-01', '2027-03-31'));

        $everyOther = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::MONTHLY)->setInterval(2)
            ->setWeekdays([5])->setMonthWeeks([1, 5])->setAnchorDate(new \DateTimeImmutable('2027-01-01'));
        self::assertSame(['2027-01-01', '2027-01-29', '2027-03-05'], $this->dates($everyOther, '2027-01-01', '2027-04-30'));
    }

    // ── Fenêtre de validité ──

    public function test_start_and_end_dates_bound_the_occurrences(): void
    {
        $odd = self::weekly([4], RecurrenceWeekPattern::ISO_ODD, 2, '2027-01-04');
        self::assertSame(['2027-01-14', '2027-01-28'], $this->dates($odd, '2026-12-01', '2027-03-31', '2027-01-01', '2027-01-31'));
        self::assertFalse($this->x->occursOn($odd, new \DateTimeImmutable('2027-01-15'), null, new \DateTimeImmutable('2027-01-14')));
    }

    public function test_unselected_weekday_never_occurs(): void
    {
        self::assertFalse($this->x->occursOn(self::even([2]), new \DateTimeImmutable('2020-01-01'), null, new \DateTimeImmutable('2027-01-04')));
    }

    // ── D-197 — aperçu des prochaines occurrences (formulaire des postes) ──

    /** @return string[] */
    private function next(RecurrenceRule $rule, string $from, int $count = 6, string $start = '2000-01-01', ?string $end = null): array
    {
        return array_map(static fn (\DateTimeImmutable $d) => $d->format('Y-m-d'), $this->x->nextOccurrences(
            $rule, new \DateTimeImmutable($start), $end !== null ? new \DateTimeImmutable($end) : null, new \DateTimeImmutable($from), $count,
        ));
    }

    public function test_next_six_occurrences_of_the_specification_example(): void
    {
        // Friday, every other week, reference date Friday 15 January 2027 (spec D-197 §3).
        $rule = self::weekly([5], RecurrenceWeekPattern::ALTERNATING, 2, '2027-01-15');
        self::assertSame(['2027-01-15', '2027-01-29', '2027-02-12', '2027-02-26', '2027-03-12', '2027-03-26'], $this->next($rule, '2027-01-15'));
        // Same rotation seen from 18 December 2026: no reset at the year change.
        self::assertSame(['2026-12-18', '2027-01-01', '2027-01-15', '2027-01-29', '2027-02-12', '2027-02-26'], $this->next($rule, '2026-12-18'));
        // Reference date in the past, validity starting later: the phase of the reference date, from the start date.
        self::assertSame(['2027-01-15', '2027-01-29'], $this->next(self::weekly([5], RecurrenceWeekPattern::ALTERNATING, 2, '2026-01-02'), '2026-12-01', 2, '2027-01-04'));
    }

    public function test_next_occurrences_across_december_2032_january_2033_and_bounded_by_the_end_date(): void
    {
        $rule = self::weekly([3], RecurrenceWeekPattern::ALTERNATING, 2, '2032-12-15');
        self::assertSame(['2032-12-15', '2032-12-29', '2033-01-12', '2033-01-26'], $this->next($rule, '2032-12-14', 4));
        self::assertSame(['2032-12-15', '2032-12-29'], $this->next($rule, '2032-12-14', 6, '2000-01-01', '2033-01-11'));
        self::assertSame([], $this->next($rule, '2033-02-01', 6, '2000-01-01', '2033-01-11'), 'ended validity: nothing left');
        self::assertSame(['2032-12-15', '2032-12-22', '2032-12-29'], $this->next(self::weekly([3], RecurrenceWeekPattern::EVERY_WEEK), '2032-12-15', 3));
    }

    public function test_same_alternation_phase_ignores_the_weekday_and_the_iso_week_number(): void
    {
        // The historical Monday anchor 2024-01-01 and Friday 15 January 2027 are the same rotation.
        self::assertTrue(RecurrenceExpander::sameAlternationPhase(new \DateTimeImmutable('2024-01-01'), new \DateTimeImmutable('2027-01-15'), 2));
        self::assertTrue(RecurrenceExpander::sameAlternationPhase(new \DateTimeImmutable('2026-12-18'), new \DateTimeImmutable('2027-01-15'), 2));
        self::assertFalse(RecurrenceExpander::sameAlternationPhase(new \DateTimeImmutable('2024-01-08'), new \DateTimeImmutable('2027-01-15'), 2));
        self::assertFalse(RecurrenceExpander::sameAlternationPhase(new \DateTimeImmutable('2027-01-08'), new \DateTimeImmutable('2027-01-15'), 2));
    }
}
