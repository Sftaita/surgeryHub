<?php

namespace App\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;

/**
 * D-195 — the only place that knows the historical "Semaines paires / impaires" presets and the
 * canonical storage of an ISO parity rule.
 *
 * Historical presets (frontend recurrencePresets.ts before D-195): WEEKLY, interval 2, fixed
 * anchor 2024-01-01 (ISO W01, "impaires") or 2024-01-08 (ISO W02, "paires"). Business decision
 * B00-1 (2026-12-07): a rule built from these presets means ISO parity. A rule with any other
 * anchor is a real alternation and is never reclassified.
 *
 * Canonical storage of an ISO rule (B00-2, rollback compatibility — D-187): interval 2 and an
 * anchor on the Monday of 2027-W01 (odd) / 2027-W02 (even). The ISO engine ignores the anchor;
 * a code version older than D-195, which only knows the alternation, then computes the right
 * dates from 2027-01-04 until 2032-W52 (the next 53-week ISO year is 2032), instead of being
 * wrong from 2027-01-04 with the historical anchors. Its counterpart: that older code would
 * compute 2026 dates wrongly (one week off) — December 2026 is already generated and published
 * (R-01 protects it). Reversal is deterministic: ISO_ODD ↔ 2024-01-01, ISO_EVEN ↔ 2024-01-08.
 */
final class RecurrenceWeekPatternClassifier
{
    public const LEGACY_ODD_ANCHOR  = '2024-01-01';
    public const LEGACY_EVEN_ANCHOR = '2024-01-08';
    public const COMPAT_ODD_ANCHOR  = '2027-01-04';
    public const COMPAT_EVEN_ANCHOR = '2027-01-11';

    /**
     * ISO pattern a legacy (unclassified) rule was built from, or null when the rule is not one
     * of the two historical presets (already classified, MONTHLY, every week, real alternation).
     */
    public function legacyPresetPattern(RecurrenceRule $rule): ?RecurrenceWeekPattern
    {
        if ($rule->getFrequency() !== RecurrenceFrequency::WEEKLY
            || $rule->getWeekPattern() !== null
            || $rule->getInterval() !== 2) {
            return null;
        }

        return match ($rule->getAnchorDate()->format('Y-m-d')) {
            self::LEGACY_ODD_ANCHOR  => RecurrenceWeekPattern::ISO_ODD,
            self::LEGACY_EVEN_ANCHOR => RecurrenceWeekPattern::ISO_EVEN,
            default                  => null,
        };
    }

    /** Interval / anchor stored for an ISO parity rule (see class docblock). */
    public function canonicalAnchor(RecurrenceWeekPattern $pattern): ?\DateTimeImmutable
    {
        return match ($pattern) {
            RecurrenceWeekPattern::ISO_ODD  => new \DateTimeImmutable(self::COMPAT_ODD_ANCHOR),
            RecurrenceWeekPattern::ISO_EVEN => new \DateTimeImmutable(self::COMPAT_EVEN_ANCHOR),
            default                         => null,
        };
    }

    /** Historical anchor restored when an ISO classification is reverted. */
    public function legacyAnchor(RecurrenceWeekPattern $pattern): ?\DateTimeImmutable
    {
        return match ($pattern) {
            RecurrenceWeekPattern::ISO_ODD  => new \DateTimeImmutable(self::LEGACY_ODD_ANCHOR),
            RecurrenceWeekPattern::ISO_EVEN => new \DateTimeImmutable(self::LEGACY_EVEN_ANCHOR),
            default                         => null,
        };
    }

    /** Writes an ISO pattern in its canonical form (interval 2, compatibility anchor). */
    public function applyIso(RecurrenceRule $rule, RecurrenceWeekPattern $pattern): void
    {
        if (!$pattern->isIsoParity()) {
            throw new \InvalidArgumentException('applyIso() expects ISO_EVEN or ISO_ODD.');
        }
        $rule->setWeekPattern($pattern);
        $rule->setInterval(2);
        $rule->setAnchorDate($this->canonicalAnchor($pattern));
    }
}
