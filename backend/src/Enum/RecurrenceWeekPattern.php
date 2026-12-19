<?php

namespace App\Enum;

/**
 * Which weeks a WEEKLY recurrence is active in.
 *
 * D-197 (2026-12-17, BL-123) — cancels decision B00-1 of D-195: an alternation "one week out of
 * two" is ALWAYS continuous, counted in weeks from RecurrenceRule::anchorDate, independent of the
 * ISO 8601 week number and of the change of year (a 53-week ISO year such as 2026 or 2032 never
 * shifts it). Two cases are written from now on, plus every week:
 *
 * - EVERY_WEEK  : interval 1.
 * - ALTERNATING : strictly one week on N (interval ≥ 2) from the anchor's week.
 *
 * ISO_EVEN / ISO_ODD are kept ONLY so that the rows written by D-195 (2026-12-08) still
 * hydrate (D-187: a persisted value is never removed while a row or a rollback target may hold
 * it). They are never written again (SurgeonSchedulePostService refuses them) and are read as
 * what the posts meant before D-195: the historical presets "Semaines impaires" (ISO_ODD) /
 * "Semaines paires" (ISO_EVEN), i.e. the continuous alternation from 2024-01-01 / 2024-01-08
 * (RecurrenceRule::effectiveWeekPattern(), RecurrenceWeekPatternClassifier). The ISO parity is
 * no longer computed anywhere.
 *
 * A WEEKLY rule stored without a pattern (NULL, legacy rows) keeps the historical behaviour:
 * interval 1 → every week, interval ≥ 2 → alternation from the anchor.
 *
 * Stored as VARCHAR(16): adding a case needs no migration.
 */
enum RecurrenceWeekPattern: string
{
    case EVERY_WEEK  = 'EVERY_WEEK';
    /** @deprecated D-197 — legacy D-195 value, read as the continuous alternation from 2024-01-08; never written. */
    case ISO_EVEN    = 'ISO_EVEN';
    /** @deprecated D-197 — legacy D-195 value, read as the continuous alternation from 2024-01-01; never written. */
    case ISO_ODD     = 'ISO_ODD';
    case ALTERNATING = 'ALTERNATING';

    /** D-195 legacy value (ISO_EVEN / ISO_ODD): readable, never writable since D-197. */
    public function isIsoParity(): bool
    {
        return $this === self::ISO_EVEN || $this === self::ISO_ODD;
    }
}
