<?php

namespace App\Tests\Unit\Service;

use App\Entity\RecurrenceRule;
use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use App\Service\RecurrenceExpander;
use App\Service\RecurrenceWeekPatternClassifier;
use PHPUnit\Framework\TestCase;

/**
 * D-197 — the historical presets and the restoration of the D-195 ISO rows into their explicit
 * continuous alternation (ALTERNATING, interval 2, original anchor), date for date identical.
 */
final class RecurrenceWeekPatternClassifierTest extends TestCase
{
    private static function rule(?RecurrenceWeekPattern $pattern, int $interval, string $anchor, RecurrenceFrequency $f = RecurrenceFrequency::WEEKLY): RecurrenceRule
    {
        return (new RecurrenceRule())->setFrequency($f)->setInterval($interval)->setWeekdays([1, 4])
            ->setAnchorDate(new \DateTimeImmutable($anchor))->setWeekPattern($pattern)
            ->setMonthWeeks($f === RecurrenceFrequency::MONTHLY ? [1] : []);
    }

    public function test_effective_anchor_and_interval(): void
    {
        self::assertSame('2024-01-01', RecurrenceWeekPatternClassifier::effectiveAnchor(self::rule(RecurrenceWeekPattern::ISO_ODD, 2, '2027-01-04'))->format('Y-m-d'));
        self::assertSame('2024-01-08', RecurrenceWeekPatternClassifier::effectiveAnchor(self::rule(RecurrenceWeekPattern::ISO_EVEN, 2, '2027-01-11'))->format('Y-m-d'));
        self::assertSame('2026-10-19', RecurrenceWeekPatternClassifier::effectiveAnchor(self::rule(RecurrenceWeekPattern::ALTERNATING, 3, '2026-10-19'))->format('Y-m-d'));
        self::assertSame(2, RecurrenceWeekPatternClassifier::effectiveInterval(self::rule(RecurrenceWeekPattern::ISO_ODD, 5, '2027-01-04')));
        self::assertSame(3, RecurrenceWeekPatternClassifier::effectiveInterval(self::rule(RecurrenceWeekPattern::ALTERNATING, 3, '2026-10-19')));
    }

    public function test_needs_restoration_only_for_iso_rows_and_historical_null_presets(): void
    {
        $c = new RecurrenceWeekPatternClassifier();
        self::assertTrue($c->needsRestoration(self::rule(RecurrenceWeekPattern::ISO_ODD, 2, '2027-01-04')));
        self::assertTrue($c->needsRestoration(self::rule(RecurrenceWeekPattern::ISO_EVEN, 2, '2027-01-11')));
        self::assertTrue($c->needsRestoration(self::rule(null, 2, '2024-01-01')));
        self::assertTrue($c->needsRestoration(self::rule(null, 2, '2024-01-08')));

        self::assertFalse($c->needsRestoration(self::rule(RecurrenceWeekPattern::ALTERNATING, 2, '2024-01-01')), 'already explicit');
        self::assertFalse($c->needsRestoration(self::rule(null, 2, '2026-10-19')), 'real alternation');
        self::assertFalse($c->needsRestoration(self::rule(null, 3, '2024-01-01')), 'other interval');
        self::assertFalse($c->needsRestoration(self::rule(RecurrenceWeekPattern::EVERY_WEEK, 1, '2024-01-01')));
        self::assertFalse($c->needsRestoration(self::rule(null, 2, '2024-01-01', RecurrenceFrequency::MONTHLY)));
    }

    public function test_restored_rule_is_explicit_and_date_for_date_identical(): void
    {
        $c = new RecurrenceWeekPatternClassifier();
        $x = new RecurrenceExpander();
        $start = new \DateTimeImmutable('2000-01-01');
        foreach ([[RecurrenceWeekPattern::ISO_ODD, '2027-01-04', '2024-01-01'], [RecurrenceWeekPattern::ISO_EVEN, '2027-01-11', '2024-01-08'], [null, '2024-01-01', '2024-01-01']] as [$pattern, $stored, $expected]) {
            $legacy = self::rule($pattern, 2, $stored);
            $restored = $c->restoredRule($legacy);
            self::assertNotSame($legacy, $restored, 'a new embeddable instance (Doctrine change set)');
            self::assertSame(RecurrenceWeekPattern::ALTERNATING, $restored->getWeekPattern());
            self::assertSame(2, $restored->getInterval());
            self::assertSame($expected, $restored->getAnchorDate()->format('Y-m-d'));
            self::assertSame([1, 4], $restored->getWeekdays());
            self::assertFalse($c->needsRestoration($restored), 'idempotent');
            for ($d = new \DateTimeImmutable('2026-01-01'); $d <= new \DateTimeImmutable('2033-12-31'); $d = $d->modify('+1 day')) {
                self::assertSame($x->occursOn($legacy, $start, null, $d), $x->occursOn($restored, $start, null, $d), $d->format('Y-m-d'));
            }
        }
    }

    public function test_restored_rule_refuses_a_rule_that_needs_nothing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new RecurrenceWeekPatternClassifier())->restoredRule(self::rule(RecurrenceWeekPattern::ALTERNATING, 2, '2026-10-19'));
    }
}
