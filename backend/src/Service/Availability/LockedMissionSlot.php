<?php

namespace App\Service\Availability;

use App\Enum\MissionStatus;
use App\Enum\MissionType;

/**
 * D-196 — a mission row read under lock (FOR SHARE) by InstrumentistCommitmentReader: the
 * latest committed values, never an identity-map entity that may be stale.
 */
final class LockedMissionSlot
{
    public function __construct(
        public readonly int $id,
        public readonly ?int $surgeonId,
        public readonly ?int $siteId,
        public readonly ?MissionType $type,
        public readonly ?\DateTimeImmutable $startAt,
        public readonly ?\DateTimeImmutable $endAt,
        public readonly MissionStatus $status,
        // D-196 (2026-12-09) — the D-156 multi-room exemption needs the version of a DRAFT.
        public readonly ?int $planningVersionId = null,
    ) {}
}
