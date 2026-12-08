<?php

namespace App\Enum;

/**
 * D-195 — which weeks a WEEKLY recurrence is active in. Three explicit, distinct behaviours
 * (plus every week):
 *
 * - ISO_EVEN / ISO_ODD : the ISO 8601 week number of the date (ISO week-year) is even / odd.
 *   Never shifted by a 53-week ISO year: after 2026-W53 (odd), 2027-W01 is odd again, so an
 *   ISO_ODD post works two consecutive weeks — that is the validated business rule.
 * - ALTERNATING : strictly one week on N, counted from RecurrenceRule::anchorDate (interval ≥ 2).
 *   Never re-aligned on ISO numbering.
 * - EVERY_WEEK : interval 1.
 *
 * A WEEKLY rule stored without a pattern (NULL, rows created before D-195 and not yet
 * classified) keeps the historical behaviour exactly: interval 1 → every week, interval ≥ 2 →
 * alternation from the anchor (RecurrenceRule::effectiveWeekPattern()).
 *
 * Stored as VARCHAR(16): adding a case needs no migration.
 */
enum RecurrenceWeekPattern: string
{
    case EVERY_WEEK  = 'EVERY_WEEK';
    case ISO_EVEN    = 'ISO_EVEN';
    case ISO_ODD     = 'ISO_ODD';
    case ALTERNATING = 'ALTERNATING';

    public function isIsoParity(): bool
    {
        return $this === self::ISO_EVEN || $this === self::ISO_ODD;
    }
}
