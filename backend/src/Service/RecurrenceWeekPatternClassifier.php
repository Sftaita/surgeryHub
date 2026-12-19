<?php

namespace App\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;

/**
 * The only place that knows the historical "Semaines paires / impaires" presets.
 *
 * Historical presets (frontend recurrencePresets.ts before D-195): WEEKLY, interval 2, fixed
 * anchor 2024-01-01 ("impaires") or 2024-01-08 ("paires") — a continuous alternation, which the
 * posts have always followed (generated and worked missions until December 2026 included).
 *
 * D-195 (B00-1, 2026-12-07) had re-read these presets as the ISO 8601 parity and stored them as
 * ISO_ODD / ISO_EVEN with the anchors 2027-01-04 / 2027-01-11: after the 53-week ISO year 2026,
 * that inverted every rotation from January 2027 (BL-123). D-197 (2026-12-17) cancels B00-1:
 *
 * - continuousAnchor(): the anchor a legacy ISO_ODD / ISO_EVEN row is read with — the
 *   historical preset's, whatever anchor D-195 stored;
 * - restoredRule(): the explicit form every such rule is rewritten to (ALTERNATING, interval 2,
 *   historical anchor) — date-for-date identical under D-197, and still correct for a code
 *   version older than D-197 (D-187 rollback: an ALTERNATING rule is the alternation everywhere).
 *
 * The anchors 2024-01-01 and 2024-01-08 are the original ones, read in the activity journal of
 * the D-195 classification (activity_event 5566–5576, 2026-12-08: 2024-01-01 → 2027-01-04 and
 * 2024-01-08 → 2027-01-11). Any anchor in the same phase gives the same dates (e.g. 2026-12-14
 * for "impaires", 154 weeks after 2024-01-01; 2026-12-21 for "paires").
 */
final class RecurrenceWeekPatternClassifier
{
    public const LEGACY_ODD_ANCHOR  = '2024-01-01';
    public const LEGACY_EVEN_ANCHOR = '2024-01-08';
    /** D-195 storage of the ISO rows (reported only: D-197 never reads nor writes them). */
    public const D195_ODD_ANCHOR    = '2027-01-04';
    public const D195_EVEN_ANCHOR   = '2027-01-11';

    /** Historical anchor a legacy ISO_ODD / ISO_EVEN row is read with; null for any other pattern. */
    public static function continuousAnchor(?RecurrenceWeekPattern $pattern): ?\DateTimeImmutable
    {
        return match ($pattern) {
            RecurrenceWeekPattern::ISO_ODD  => new \DateTimeImmutable(self::LEGACY_ODD_ANCHOR),
            RecurrenceWeekPattern::ISO_EVEN => new \DateTimeImmutable(self::LEGACY_EVEN_ANCHOR),
            default                         => null,
        };
    }

    /** Effective anchor of a WEEKLY rule: the historical preset's for a legacy ISO row, else the stored one. */
    public static function effectiveAnchor(RecurrenceRule $rule): \DateTimeImmutable
    {
        return self::continuousAnchor($rule->getWeekPattern()) ?? $rule->getAnchorDate();
    }

    /** Effective interval of a WEEKLY rule: 2 for a legacy ISO row, else the stored one. */
    public static function effectiveInterval(RecurrenceRule $rule): int
    {
        return $rule->getWeekPattern()?->isIsoParity() ? 2 : $rule->getInterval();
    }

    /**
     * True for a rule D-197 rewrites explicitly: a legacy ISO_ODD / ISO_EVEN row, or a NULL-pattern
     * historical preset (interval 2, anchor 2024-01-01 / 2024-01-08) — which D-195's write path
     * would otherwise re-read as an ISO parity on a code rollback.
     */
    public function needsRestoration(RecurrenceRule $rule): bool
    {
        if ($rule->getFrequency() !== RecurrenceFrequency::WEEKLY) {
            return false;
        }
        if ($rule->getWeekPattern()?->isIsoParity()) {
            return true;
        }

        return $rule->getWeekPattern() === null
            && $rule->getInterval() === 2
            && in_array($rule->getAnchorDate()->format('Y-m-d'), [self::LEGACY_ODD_ANCHOR, self::LEGACY_EVEN_ANCHOR], true);
    }

    /**
     * The explicit continuous alternation $rule stands for (a NEW embeddable, so that Doctrine's
     * change set sees every column): ALTERNATING, interval 2, historical anchor. Never changes a
     * single occurrence date under D-197.
     */
    public function restoredRule(RecurrenceRule $rule): RecurrenceRule
    {
        if (!$this->needsRestoration($rule)) {
            throw new \InvalidArgumentException('restoredRule() expects a legacy ISO row or a historical NULL-pattern preset.');
        }
        $restored = clone $rule;
        $restored->setAnchorDate(self::effectiveAnchor($rule));
        $restored->setInterval(2);
        $restored->setWeekPattern(RecurrenceWeekPattern::ALTERNATING);

        return $restored;
    }
}
