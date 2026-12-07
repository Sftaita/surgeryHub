<?php

namespace App\Tests\Unit\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Service\RecurrenceExpander;
use App\Service\RecurrenceWeekPatternClassifier;
use PHPUnit\Framework\TestCase;

/** D-195 — B00-1 (historical presets = ISO parity) and B00-2 (rollback-compatible anchor). */
final class RecurrenceWeekPatternClassifierTest extends TestCase
{
    private static function weekly(int $interval, string $anchor, ?RecurrenceWeekPattern $p = null): RecurrenceRule
    {
        return (new RecurrenceRule())->setFrequency(RecurrenceFrequency::WEEKLY)->setInterval($interval)
            ->setWeekdays([1])->setAnchorDate(new \DateTimeImmutable($anchor))->setWeekPattern($p);
    }

    public function test_only_the_two_historical_presets_are_classified(): void
    {
        $c = new RecurrenceWeekPatternClassifier();
        self::assertSame(RecurrenceWeekPattern::ISO_ODD, $c->legacyPresetPattern(self::weekly(2, '2024-01-01')));
        self::assertSame(RecurrenceWeekPattern::ISO_EVEN, $c->legacyPresetPattern(self::weekly(2, '2024-01-08')));
        // Real alternation (any other anchor), other intervals, already classified, monthly: never.
        self::assertNull($c->legacyPresetPattern(self::weekly(2, '2026-10-19')));
        self::assertNull($c->legacyPresetPattern(self::weekly(3, '2024-01-01')));
        self::assertNull($c->legacyPresetPattern(self::weekly(1, '2024-01-01')));
        self::assertNull($c->legacyPresetPattern(self::weekly(2, '2024-01-01', RecurrenceWeekPattern::ALTERNATING)));
        $monthly = self::weekly(2, '2024-01-01')->setFrequency(RecurrenceFrequency::MONTHLY);
        self::assertNull($c->legacyPresetPattern($monthly));
    }

    public function test_apply_iso_stores_the_canonical_form(): void
    {
        $c = new RecurrenceWeekPatternClassifier();
        $rule = self::weekly(2, '2024-01-01');
        $c->applyIso($rule, RecurrenceWeekPattern::ISO_ODD);
        self::assertSame(RecurrenceWeekPattern::ISO_ODD, $rule->getWeekPattern());
        self::assertSame(2, $rule->getInterval());
        self::assertSame('2027-01-04', $rule->getAnchorDate()->format('Y-m-d'));

        $rule = self::weekly(2, '2024-01-08');
        $c->applyIso($rule, RecurrenceWeekPattern::ISO_EVEN);
        self::assertSame('2027-01-11', $rule->getAnchorDate()->format('Y-m-d'));

        $this->expectException(\InvalidArgumentException::class);
        $c->applyIso($rule, RecurrenceWeekPattern::ALTERNATING);
    }

    public function test_canonical_anchor_makes_pre_d195_code_correct_from_2027_until_2032(): void
    {
        // A code version older than D-195 ignores weekPattern and alternates from the anchor.
        // With the canonical anchor it gives the ISO dates from 2027-01-04 to 2032-12-26 — and is
        // one week off before 2027 (December 2026 is already generated and published).
        $x = new RecurrenceExpander();
        $start = new \DateTimeImmutable('2020-01-01');
        $c = new RecurrenceWeekPatternClassifier();
        foreach ([RecurrenceWeekPattern::ISO_ODD, RecurrenceWeekPattern::ISO_EVEN] as $pattern) {
            $iso = self::weekly(2, '2024-01-01', $pattern);
            $oldCodeView = self::weekly(2, $c->canonicalAnchor($pattern)->format('Y-m-d')); // NULL pattern = old engine
            for ($d = new \DateTimeImmutable('2027-01-04'); $d <= new \DateTimeImmutable('2032-12-26'); $d = $d->modify('+7 days')) {
                self::assertSame($x->occursOn($iso, $start, null, $d), $x->occursOn($oldCodeView, $start, null, $d), $pattern->value . ' ' . $d->format('Y-m-d'));
            }
            $lastWeek2026 = new \DateTimeImmutable('2026-12-28');
            self::assertNotSame($x->occursOn($iso, $start, null, $lastWeek2026), $x->occursOn($oldCodeView, $start, null, $lastWeek2026));
        }
    }

    public function test_revert_anchor_restores_the_historical_preset(): void
    {
        $c = new RecurrenceWeekPatternClassifier();
        self::assertSame('2024-01-01', $c->legacyAnchor(RecurrenceWeekPattern::ISO_ODD)->format('Y-m-d'));
        self::assertSame('2024-01-08', $c->legacyAnchor(RecurrenceWeekPattern::ISO_EVEN)->format('Y-m-d'));
        self::assertNull($c->legacyAnchor(RecurrenceWeekPattern::ALTERNATING));
    }
}
