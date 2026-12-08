<?php

namespace App\Entity;

use App\Enum\RecurrenceFrequency;
use App\Enum\RecurrenceWeekPattern;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ORM\Embeddable]
class RecurrenceRule
{
    #[ORM\Column(enumType: RecurrenceFrequency::class, length: 10)]
    #[Groups(['planning:read'])]
    private RecurrenceFrequency $frequency;

    /** Interval in units of frequency. 1 = every week/month, 2 = every-other. */
    #[ORM\Column(type: 'smallint')]
    #[Groups(['planning:read'])]
    private int $interval = 1;

    /** ISO weekdays (1=Monday..7=Sunday). Required for both WEEKLY and MONTHLY. */
    #[ORM\Column(type: 'json')]
    #[Groups(['planning:read'])]
    private array $weekdays = [];

    /**
     * Reference date of an ALTERNATING (or legacy NULL-pattern, interval ≥ 2) WEEKLY rule: a week
     * W is active iff (weeksBetween(monday(anchorDate), monday(W))) % interval === 0 — strict
     * alternation, which does NOT follow ISO parity across a 53-week ISO year (D-195). Ignored by
     * ISO_EVEN / ISO_ODD rules (kept, normalised, for rollback compatibility — see
     * RecurrenceWeekPatternClassifier). MONTHLY: reference month of the month interval.
     */
    #[ORM\Column(type: 'date_immutable')]
    #[Groups(['planning:read'])]
    private \DateTimeImmutable $anchorDate;

    /**
     * MONTHLY only: occurrence numbers of the month for each selected weekday (1-5, e.g.
     * [2,3] = 2nd and 3rd occurrence of that weekday). Ignored for WEEKLY. A month without
     * an nth occurrence (e.g. no 5th Monday) simply produces no occurrence that month.
     */
    #[ORM\Column(type: 'json')]
    #[Groups(['planning:read'])]
    private array $monthWeeks = [];

    /**
     * D-195 — WEEKLY only: EVERY_WEEK, ISO_EVEN, ISO_ODD or ALTERNATING. NULL = rule created
     * before D-195 and not classified yet: historical behaviour (effectiveWeekPattern()).
     * Always NULL for MONTHLY.
     */
    #[ORM\Column(enumType: RecurrenceWeekPattern::class, length: 16, nullable: true)]
    #[Groups(['planning:read'])]
    private ?RecurrenceWeekPattern $weekPattern = null;

    public function getFrequency(): RecurrenceFrequency { return $this->frequency; }
    public function setFrequency(RecurrenceFrequency $frequency): static { $this->frequency = $frequency; return $this; }

    public function getInterval(): int { return $this->interval; }
    public function setInterval(int $interval): static { $this->interval = $interval; return $this; }

    public function getWeekdays(): array { return $this->weekdays; }
    public function setWeekdays(array $weekdays): static { $this->weekdays = $weekdays; return $this; }

    public function getAnchorDate(): \DateTimeImmutable { return $this->anchorDate; }
    public function setAnchorDate(\DateTimeImmutable $anchorDate): static { $this->anchorDate = $anchorDate; return $this; }

    public function getMonthWeeks(): array { return $this->monthWeeks; }
    public function setMonthWeeks(array $monthWeeks): static { $this->monthWeeks = $monthWeeks; return $this; }

    public function getWeekPattern(): ?RecurrenceWeekPattern { return $this->weekPattern; }
    public function setWeekPattern(?RecurrenceWeekPattern $weekPattern): static { $this->weekPattern = $weekPattern; return $this; }

    /**
     * The behaviour actually applied to a WEEKLY rule (null for MONTHLY): the stored pattern,
     * or — for a legacy unclassified rule — exactly what the engine always did: interval 1 →
     * every week, otherwise alternation from the anchor. Never inferred from the anchor value
     * (classification of the historical presets is an explicit, audited step — D-195).
     */
    public function effectiveWeekPattern(): ?RecurrenceWeekPattern
    {
        if ($this->frequency !== RecurrenceFrequency::WEEKLY) {
            return null;
        }

        return $this->weekPattern ?? ($this->interval <= 1 ? RecurrenceWeekPattern::EVERY_WEEK : RecurrenceWeekPattern::ALTERNATING);
    }
}
