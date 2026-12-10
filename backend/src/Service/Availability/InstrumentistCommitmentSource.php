<?php

namespace App\Service\Availability;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * D-196 — extension point of InstrumentistCommitmentReader: a non-Mission kind of engagement
 * that blocks an instrumentist's availability globally (all sites, all planning versions).
 * No implementation exists yet; the first planned one is the accepted conditional
 * pre-assignment of a free recurring post (docs/planning-v2-free-posts-spec.md, Batch 04).
 *
 * Contract:
 * - ONE query per call, whatever the number of instrumentists (D-036 budget);
 * - when $locking is true the caller holds InstrumentistScheduleLock in its transaction and
 *   the read MUST be a locking read (FOR SHARE) so it sees the latest committed rows;
 * - never returns a Mission (missions are read by the reader itself).
 */
#[AutoconfigureTag(InstrumentistCommitmentSource::TAG)]
interface InstrumentistCommitmentSource
{
    public const TAG = 'app.instrumentist_commitment_source';

    /**
     * @param int[] $instrumentistIds
     * @return list<InstrumentistCommitment>
     */
    public function commitmentsOverlapping(array $instrumentistIds, \DateTimeImmutable $startAt, \DateTimeImmutable $endAt, bool $locking): array;
}
