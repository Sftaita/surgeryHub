<?php

namespace App\Tests\Unit\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Service\RecurrenceExpander;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * D-195 — the single recurrence engine: ISO 8601 parity, strict alternation, every week,
 * monthly, validity window — and the exact historical behaviour for unclassified rules.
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

    // ── Transition décembre 2026 – janvier 2027 (2026 = année ISO de 53 semaines) ──

    public function test_iso_odd_thursday_december_2026_to_march_2027_follows_iso_numbering(): void
    {
        // Same dates as the production impact report (docs/planning-week-parity-iso.md §3.3).
        self::assertSame(
            ['2026-12-03', '2026-12-17', '2026-12-31', '2027-01-07', '2027-01-21', '2027-02-04', '2027-02-18', '2027-03-04', '2027-03-18'],
            $this->dates(self::weekly([4], RecurrenceWeekPattern::ISO_ODD, 2, '2027-01-04'), '2026-12-01', '2027-03-31'),
        );
    }

    public function test_iso_even_monday_december_2026_to_march_2027_follows_iso_numbering(): void
    {
        self::assertSame(
            ['2026-12-07', '2026-12-21', '2027-01-11', '2027-01-25', '2027-02-08', '2027-02-22', '2027-03-08', '2027-03-22'],
            $this->dates(self::weekly([1], RecurrenceWeekPattern::ISO_EVEN, 2, '2027-01-11'), '2026-12-01', '2027-03-31'),
        );
    }

    public function test_two_consecutive_odd_iso_weeks_after_week_53(): void
    {
        // 2026-12-28 = 2026-W53, 2027-01-04 = 2027-W01: both odd, consecutive weeks.
        $odd = self::weekly([1], RecurrenceWeekPattern::ISO_ODD);
        self::assertSame(['2026-12-28', '2027-01-04', '2027-01-18'], $this->dates($odd, '2026-12-22', '2027-01-24'));

        // Even posts: W52 (2026-12-21) then W02 (2027-01-11) — a three-week gap.
        $even = self::weekly([1], RecurrenceWeekPattern::ISO_EVEN);
        self::assertSame(['2026-12-21', '2027-01-11'], $this->dates($even, '2026-12-14', '2027-01-17'));
    }

    public function test_iso_week_belongs_to_the_iso_week_year_not_the_calendar_year(): void
    {
        // Friday 2027-01-01 belongs to 2026-W53 (odd); Monday 2025-12-29 to 2026-W01 (odd);
        // Monday 2029-12-31 to 2030-W01 (odd).
        $friOdd = self::weekly([5], RecurrenceWeekPattern::ISO_ODD);
        self::assertTrue($this->x->occursOn($friOdd, new \DateTimeImmutable('2020-01-01'), null, new \DateTimeImmutable('2027-01-01')));
        $monOdd = self::weekly([1], RecurrenceWeekPattern::ISO_ODD);
        self::assertTrue($this->x->occursOn($monOdd, new \DateTimeImmutable('2020-01-01'), null, new \DateTimeImmutable('2025-12-29')));
        self::assertTrue($this->x->occursOn($monOdd, new \DateTimeImmutable('2020-01-01'), null, new \DateTimeImmutable('2029-12-31')));
    }

    /** @return iterable<string, array{string, string}> last Monday of the ISO year, first Monday of the next */
    public static function isoYearTransitions(): iterable
    {
        // 53-week ISO years.
        yield '2015→2016 (53)' => ['2015-12-28', '2016-01-04'];
        yield '2020→2021 (53)' => ['2020-12-28', '2021-01-04'];
        yield '2026→2027 (53)' => ['2026-12-28', '2027-01-04'];
        yield '2032→2033 (53)' => ['2032-12-27', '2033-01-03'];
        yield '2037→2038 (53)' => ['2037-12-28', '2038-01-04'];
        // 52-week ISO years.
        yield '2024→2025 (52)' => ['2024-12-23', '2024-12-30'];
        yield '2025→2026 (52)' => ['2025-12-22', '2025-12-29'];
        yield '2027→2028 (52)' => ['2027-12-27', '2028-01-03'];
    }

    #[DataProvider('isoYearTransitions')]
    public function test_iso_parity_never_inverts_across_any_iso_year_transition(string $lastMonday, string $firstMonday): void
    {
        $last  = new \DateTimeImmutable($lastMonday);
        $first = new \DateTimeImmutable($firstMonday);
        self::assertSame('01', $first->format('W'));
        $lastWeek = (int) $last->format('W');
        $start = new \DateTimeImmutable('2000-01-01');

        $odd  = self::weekly([1], RecurrenceWeekPattern::ISO_ODD);
        $even = self::weekly([1], RecurrenceWeekPattern::ISO_EVEN);

        // W01 is always odd, whatever the previous year's length.
        self::assertTrue($this->x->occursOn($odd, $start, null, $first));
        self::assertFalse($this->x->occursOn($even, $start, null, $first));
        // The last week keeps its own ISO parity (W53 odd, W52 even).
        self::assertSame($lastWeek % 2 === 1, $this->x->occursOn($odd, $start, null, $last));
        self::assertSame($lastWeek % 2 === 0, $this->x->occursOn($even, $start, null, $last));

        // Every Monday of the 8 weeks around the transition matches its own ISO number.
        for ($d = $last->modify('-21 days'); $d <= $first->modify('+28 days'); $d = $d->modify('+7 days')) {
            $isOdd = ((int) $d->format('W')) % 2 === 1;
            self::assertSame($isOdd, $this->x->occursOn($odd, $start, null, $d), $d->format('Y-m-d'));
            self::assertSame(!$isOdd, $this->x->occursOn($even, $start, null, $d), $d->format('Y-m-d'));
        }
    }

    // ── Alternance stricte ──

    public function test_alternation_stays_strict_across_week_53(): void
    {
        $alt = self::weekly([2], RecurrenceWeekPattern::ALTERNATING, 2, '2026-11-03');
        $dates = $this->dates($alt, '2026-11-01', '2027-03-31');
        self::assertSame('2026-11-03', $dates[0]);
        for ($i = 1, $n = count($dates); $i < $n; $i++) {
            self::assertSame(14, (int) (new \DateTimeImmutable($dates[$i - 1]))->diff(new \DateTimeImmutable($dates[$i]))->days, $dates[$i]);
        }
        // Not re-aligned on ISO parity: 2026-12-29 (W53) then 2027-01-12 (W02).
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

    // ── Règles historiques non classées : comportement strictement inchangé ──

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

    public function test_historical_presets_left_unclassified_still_invert_in_2027(): void
    {
        // Documents why classification is needed: the old "impaires" preset (anchor 2024-01-01)
        // misses 2027-W01 until it is classified ISO_ODD.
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
        // 2nd Tuesday of each month.
        self::assertSame(['2026-12-08', '2027-01-12', '2027-02-09', '2027-03-09'], $this->dates($rule, '2026-12-01', '2027-03-31'));

        $everyOther = (new RecurrenceRule())->setFrequency(RecurrenceFrequency::MONTHLY)->setInterval(2)
            ->setWeekdays([5])->setMonthWeeks([1, 5])->setAnchorDate(new \DateTimeImmutable('2027-01-01'));
        // 1st and 5th Friday, every other month from January 2027.
        self::assertSame(['2027-01-01', '2027-01-29', '2027-03-05'], $this->dates($everyOther, '2027-01-01', '2027-04-30'));
    }

    // ── Fenêtre de validité ──

    public function test_start_and_end_dates_bound_the_occurrences(): void
    {
        $odd = self::weekly([4], RecurrenceWeekPattern::ISO_ODD);
        self::assertSame(['2027-01-07', '2027-01-21'], $this->dates($odd, '2026-12-01', '2027-03-31', '2027-01-01', '2027-01-31'));
        self::assertFalse($this->x->occursOn($odd, new \DateTimeImmutable('2027-01-08'), null, new \DateTimeImmutable('2027-01-07')));
    }

    public function test_unselected_weekday_never_occurs(): void
    {
        $odd = self::weekly([2], RecurrenceWeekPattern::ISO_ODD);
        self::assertFalse($this->x->occursOn($odd, new \DateTimeImmutable('2020-01-01'), null, new \DateTimeImmutable('2027-01-04')));
    }
}
