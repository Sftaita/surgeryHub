<?php

namespace App\Service\Availability;

use App\Enum\EligibilityReason;

/**
 * D-196 — an engagement of an instrumentist that is NOT a Mission, contributed by an
 * InstrumentistCommitmentSource (extension point; e.g. a future accepted conditional
 * pre-assignment). It blocks the instrumentist's interval [startAt, endAt) on every site,
 * exactly like a mission she is attached to, with the reason its source declares.
 */
final class InstrumentistCommitment
{
    public function __construct(
        public readonly int $instrumentistId,
        public readonly \DateTimeImmutable $startAt,
        public readonly \DateTimeImmutable $endAt,
        public readonly EligibilityReason $reason,
        public readonly string $kind,
        public readonly ?int $referenceId = null,
        public readonly ?string $siteName = null,
    ) {}

    public function overlaps(\DateTimeImmutable $startAt, \DateTimeImmutable $endAt): bool
    {
        return $this->startAt < $endAt && $startAt < $this->endAt;
    }
}
