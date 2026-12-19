<?php

namespace App\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;

/**
 * D-195 — the single recurrence engine of the planning: "is this date an occurrence of this
 * rule, inside this validity window?". Pure (no database, no clock, no service), so it is shared
 * by the V2 generator, the absence resolvers and, later, the free posts (FreeSchedulePost) —
 * never a second implementation of the week / month math elsewhere.
 *
 * Extracted from PlanningGeneratorServiceV2 (isOccurrenceActive / weekPhaseMatches) with the
 * exact same behaviour for MONTHLY rules and for WEEKLY rules without a pattern (legacy rows).
 *
 * D-197 (BL-123) — a WEEKLY rule is every week or a continuous alternation counted in weeks from
 * its anchor; the ISO week number is never used (it inverted the rotations after the 53-week
 * ISO year 2026). A legacy ISO_EVEN / ISO_ODD row (D-195) is the alternation of its historical
 * preset (RecurrenceWeekPatternClassifier::effectiveAnchor()). `active` flags are not this
 * class's concern: callers filter inactive posts themselves, as before.
 */
final class RecurrenceExpander
{
    /**
     * @param \DateTimeImmutable $date date-only (time is ignored)
     */
    public function occursOn(RecurrenceRule $rule, \DateTimeImmutable $startDate, ?\DateTimeImmutable $endDate, \DateTimeImmutable $date): bool
    {
        if ($date < $startDate) {
            return false;
        }
        if ($endDate !== null && $date > $endDate) {
            return false;
        }

        $isoDay = (int) $date->format('N');

        if ($rule->getFrequency() === RecurrenceFrequency::WEEKLY) {
            if (!in_array($isoDay, $rule->getWeekdays(), true)) {
                return false;
            }

            return match ($rule->effectiveWeekPattern()) {
                RecurrenceWeekPattern::EVERY_WEEK  => true,
                RecurrenceWeekPattern::ALTERNATING => self::weekPhaseMatches(
                    $date,
                    RecurrenceWeekPatternClassifier::effectiveAnchor($rule),
                    RecurrenceWeekPatternClassifier::effectiveInterval($rule),
                ),
                // effectiveWeekPattern() never returns an ISO parity (D-197).
                default                            => false,
            };
        }

        // MONTHLY — unchanged.
        $interval   = max(1, $rule->getInterval());
        $anchor     = $rule->getAnchorDate();
        $monthsDiff = ((int) $date->format('Y') - (int) $anchor->format('Y')) * 12
            + ((int) $date->format('n') - (int) $anchor->format('n'));
        $mod = $monthsDiff % $interval;
        if ($mod < 0) {
            $mod += $interval;
        }
        if ($mod !== 0) {
            return false;
        }

        if (!in_array($isoDay, $rule->getWeekdays(), true)) {
            return false;
        }

        // nth-occurrence-of-this-weekday-in-the-month: occurrences of a given weekday are
        // always exactly 7 days apart, so ceil(dayOfMonth / 7) is the correct 1-5 index
        // regardless of what weekday the month starts on (this is NOT "calendar week").
        $nth = (int) ceil(((int) $date->format('j')) / 7);

        return in_array($nth, $rule->getMonthWeeks(), true);
    }

    /**
     * Occurrence dates within [from, to] ∩ [startDate, endDate], ascending, date-only.
     *
     * @return \DateTimeImmutable[]
     */
    public function occurrences(RecurrenceRule $rule, \DateTimeImmutable $startDate, ?\DateTimeImmutable $endDate, \DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $current = $from > $startDate ? $from : $startDate;
        $end     = $endDate !== null && $endDate < $to ? $endDate : $to;

        $dates = [];
        while ($current <= $end) {
            if ($this->occursOn($rule, $startDate, $endDate, $current)) {
                $dates[] = $current;
            }
            $current = $current->modify('+1 day');
        }

        return $dates;
    }

    /**
     * D-197 — the next $count occurrence dates on or after $from, inside the validity window,
     * ascending, date-only. Searches at most $horizonDays days (a rule may have no occurrence
     * left: ended validity, impossible combination).
     *
     * @return \DateTimeImmutable[]
     */
    public function nextOccurrences(RecurrenceRule $rule, \DateTimeImmutable $startDate, ?\DateTimeImmutable $endDate, \DateTimeImmutable $from, int $count, int $horizonDays = 1500): array
    {
        $current = $from > $startDate ? $from : $startDate;
        $limit   = $current->modify('+' . $horizonDays . ' days');
        if ($endDate !== null && $endDate < $limit) {
            $limit = $endDate;
        }

        $dates = [];
        while (count($dates) < $count && $current <= $limit) {
            if ($this->occursOn($rule, $startDate, $endDate, $current)) {
                $dates[] = $current;
            }
            $current = $current->modify('+1 day');
        }

        return $dates;
    }

    /**
     * D-197 — do two reference dates give the same one-week-on-N rotation? (Any two dates of
     * weeks a multiple of N apart: a Friday reference date and the Monday anchor of a historical
     * preset in the same phase are the same rotation.)
     */
    public static function sameAlternationPhase(\DateTimeImmutable $a, \DateTimeImmutable $b, int $interval): bool
    {
        return self::weekPhaseMatches($a, $b, $interval);
    }

    /** Continuous one-week-on-N alternation from the anchor's week (historical engine, unchanged). */
    private static function weekPhaseMatches(\DateTimeImmutable $date, \DateTimeImmutable $anchor, int $interval): bool
    {
        if ($interval <= 1) {
            return true;
        }

        $dateMonday   = self::mondayOf($date);
        $anchorMonday = self::mondayOf($anchor);
        $diff         = $dateMonday->diff($anchorMonday);
        $days         = $diff->days * ($diff->invert ? -1 : 1);
        $weeks        = intdiv($days, 7);

        $mod = $weeks % $interval;
        if ($mod < 0) {
            $mod += $interval;
        }

        return $mod === 0;
    }

    private static function mondayOf(\DateTimeImmutable $date): \DateTimeImmutable
    {
        $isoDay = (int) $date->format('N');

        return $isoDay === 1 ? $date : $date->modify('-' . ($isoDay - 1) . ' days');
    }
}
